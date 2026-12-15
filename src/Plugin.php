<?php

namespace fostercommerce\mailchimpconnect;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\events\InventoryMovementEvent;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\events\RefundTransactionEvent;
use craft\commerce\events\UpdateInventoryLevelEvent;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Inventory;
use craft\commerce\services\OrderHistories;
use craft\commerce\services\Payments;
use craft\elements\User;
use craft\events\DefineMenuItemsEvent;
use craft\events\DefineMetadataEvent;
use craft\events\ModelEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\TemplateEvent;
use craft\fields\Assets as AssetsField;
use craft\helpers\ArrayHelper;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use craft\queue\BaseJob;
use craft\services\Utilities;
use craft\web\Request as WebRequest;
use craft\web\Response as WebResponse;
use craft\web\View;
use fostercommerce\fostercheckout\events\NewsletterSubscribeEvent;
use fostercommerce\fostercheckout\services\Checkout;
use fostercommerce\mailchimpconnect\jobs\Subscribe;
use fostercommerce\mailchimpconnect\jobs\SyncCart;
use fostercommerce\mailchimpconnect\jobs\SyncOrder;
use fostercommerce\mailchimpconnect\jobs\SyncProduct;
use fostercommerce\mailchimpconnect\models\Settings;
use fostercommerce\mailchimpconnect\services\Api;
use fostercommerce\mailchimpconnect\services\Attribution;
use fostercommerce\mailchimpconnect\services\Audience;
use fostercommerce\mailchimpconnect\services\Carts;
use fostercommerce\mailchimpconnect\services\Customers;
use fostercommerce\mailchimpconnect\services\EditScreens;
use fostercommerce\mailchimpconnect\services\Orders;
use fostercommerce\mailchimpconnect\services\Products;
use fostercommerce\mailchimpconnect\services\Store;
use fostercommerce\mailchimpconnect\utilities\Sync as SyncUtility;
use yii\base\Event;
use yii\caching\CacheInterface;

/**
 * Mailchimp Connect plugin.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 *
 * @since 1.0.0
 */
class Plugin extends BasePlugin
{
	// Seconds to delay a cart sync, so a burst of saves sends one update
	private const int CART_SYNC_DELAY = 60;

	// Seconds before a queued-job marker expires, in case its job never runs
	private const int QUEUED_MARKER_DURATION = 600;

	public bool $hasCpSettings = true;

	public string $schemaVersion = '1.0.0';

	/**
	 * @var array<int, string> Mailchimp IDs of orders being saved, by order ID, read before the save.
	 */
	private array $savedMailchimpOrderIds = [];

	/**
	 * @return array<non-empty-string, mixed>
	 */
	#[\Override]
	public static function config(): array
	{
		return [
			'components' => [
				'api' => Api::class,
				'attribution' => Attribution::class,
				'audience' => Audience::class,
				'carts' => Carts::class,
				'customers' => Customers::class,
				'editScreens' => EditScreens::class,
				'orders' => Orders::class,
				'products' => Products::class,
				'store' => Store::class,
			],
		];
	}

	#[\Override]
	public function init(): void
	{
		parent::init();

		if ($this->isCommerceEnabled()) {
			Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, static function (RegisterComponentTypesEvent $event): void {
				$event->types[] = SyncUtility::class;
			});
		}

		if (! $this->getSettings()->isConfigured()) {
			return;
		}

		$this->registerEditScreens();
		$this->registerNewsletterEvents();

		if ($this->isStoreSyncEnabled()) {
			$this->registerProductEvents();
			$this->registerOrderEvents();
			$this->registerStorefrontEvents();
		}
	}

	/**
	 * Whether Commerce is enabled, since the store sync is optional.
	 */
	public function isCommerceEnabled(): bool
	{
		return Craft::$app->getPlugins()->isPluginEnabled('commerce');
	}

	/**
	 * Whether products, orders and carts sync to a Mailchimp store.
	 */
	public function isStoreSyncEnabled(): bool
	{
		return $this->isCommerceEnabled() && $this->getSettings()->isStoreConfigured();
	}

	public function getApi(): Api
	{
		/** @var Api $api */
		$api = $this->get('api');

		return $api;
	}

	public function getAttribution(): Attribution
	{
		/** @var Attribution $attribution */
		$attribution = $this->get('attribution');

		return $attribution;
	}

	public function getAudience(): Audience
	{
		/** @var Audience $audience */
		$audience = $this->get('audience');

		return $audience;
	}

	public function getCarts(): Carts
	{
		/** @var Carts $carts */
		$carts = $this->get('carts');

		return $carts;
	}

	public function getCustomers(): Customers
	{
		/** @var Customers $customers */
		$customers = $this->get('customers');

		return $customers;
	}

	public function getEditScreens(): EditScreens
	{
		/** @var EditScreens $editScreens */
		$editScreens = $this->get('editScreens');

		return $editScreens;
	}

	public function getOrders(): Orders
	{
		/** @var Orders $orders */
		$orders = $this->get('orders');

		return $orders;
	}

	public function getProducts(): Products
	{
		/** @var Products $products */
		$products = $this->get('products');

		return $products;
	}

	public function getStore(): Store
	{
		/** @var Store $store */
		$store = $this->get('store');

		return $store;
	}

	/**
	 * Push a job unless one with the same key is already waiting.
	 *
	 * @internal
	 */
	public function pushOnce(string $key, BaseJob $job, int $delay = 0): void
	{
		// Push the job after the transaction, so a rollback can’t remove the job and keep its marker
		Craft::$app->getDb()->onAfterTransaction(function () use ($key, $job, $delay): void {
			if ($this->getCache()->add($this->queuedCacheKey($key), true, self::QUEUED_MARKER_DURATION)) {
				Queue::push($job, delay: $delay);
			}
		});
	}

	/**
	 * Let later saves queue another job for the key. Call before loading the element.
	 *
	 * @internal
	 */
	public function releaseQueued(string $key): void
	{
		$this->getCache()->delete($this->queuedCacheKey($key));
	}

	/**
	 * @internal
	 */
	public function getCache(): CacheInterface
	{
		/** @var CacheInterface $cache */
		$cache = Craft::$app->getCache();

		return $cache;
	}

	#[\Override]
	protected function createSettingsModel(): ?Model
	{
		return new Settings();
	}

	#[\Override]
	protected function settingsHtml(): ?string
	{
		$variables = [
			'settings' => $this->getSettings(),
			'commerceEnabled' => $this->isCommerceEnabled(),
		];

		if ($this->isCommerceEnabled()) {
			/** @var Commerce $commerce */
			$commerce = Commerce::getInstance();
			$stores = $commerce->getStores();

			$variables += [
				'storeOptions' => ArrayHelper::map($stores->getAllStores()->all(), 'uid', 'name'),
				'assetFieldOptions' => ArrayHelper::map(Craft::$app->getFields()->getFieldsByType(AssetsField::class), 'uid', 'name'),
				'userGroupOptions' => ArrayHelper::map(Craft::$app->getUserGroups()->getAllGroups(), 'uid', 'name'),
				'orderStatusOptions' => ArrayHelper::map($commerce->getOrderStatuses()->getAllOrderStatuses($this->getSettings()->getCommerceStore()?->id)->all(), 'uid', 'name'),
			];
		}

		return Craft::$app->getView()->renderTemplate('mailchimp-connect/_settings', $variables);
	}

	private function registerProductEvents(): void
	{
		$queueProductSync = function (ModelEvent|Event $event): void {
			/** @var Product|Variant $element */
			$element = $event->sender;

			if (ElementHelper::isDraftOrRevision($element) || $element->propagating) {
				return;
			}

			$this->queueProductSync($element instanceof Variant ? $element->getProductId() : $element->id);
		};

		Event::on(Product::class, Element::EVENT_AFTER_SAVE, $queueProductSync);
		Event::on(Product::class, Element::EVENT_AFTER_RESTORE, $queueProductSync);
		Event::on(Variant::class, Element::EVENT_AFTER_SAVE, $queueProductSync);
		Event::on(Product::class, Element::EVENT_AFTER_DELETE, $queueProductSync);
		Event::on(Variant::class, Element::EVENT_AFTER_DELETE, $queueProductSync);

		// Resend stock changes, since Commerce updates inventory without saving the variant
		$queueInventorySync = function (UpdateInventoryLevelEvent|InventoryMovementEvent $event): void {
			$inventoryItem = $event instanceof UpdateInventoryLevelEvent
				? $event->updateInventoryLevel->getInventoryItem()
				: $event->inventoryMovement->getInventoryItem();
			$variant = $inventoryItem?->getPurchasable();

			if ($variant instanceof Variant) {
				$this->queueProductSync($variant->getProductId());
			}
		};
		Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL, $queueInventorySync);
		Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT, $queueInventorySync);
	}

	private function registerOrderEvents(): void
	{
		// Read the saved reference, so the sync can delete the Mailchimp order under the old reference
		Event::on(Order::class, Element::EVENT_BEFORE_SAVE, function (ModelEvent $event): void {
			/** @var Order $order */
			$order = $event->sender;
			$orderId = $order->id;

			if ($orderId === null || ! $order->isCompleted) {
				return;
			}

			$savedMailchimpId = $this->getOrders()->savedMailchimpId($order);

			if ($savedMailchimpId !== null) {
				$this->savedMailchimpOrderIds[$orderId] = $savedMailchimpId;
			}
		});

		// Resend a completed order after each save, and remove a deleted order
		$queueCompletedOrderSync = function (ModelEvent|Event $event): void {
			/** @var Order $order */
			$order = $event->sender;

			if ($order->isCompleted) {
				$this->queueOrderSync($order);
			}
		};
		Event::on(Order::class, Element::EVENT_AFTER_SAVE, $queueCompletedOrderSync);
		Event::on(Order::class, Element::EVENT_AFTER_DELETE, $queueCompletedOrderSync);
		Event::on(Order::class, Element::EVENT_AFTER_RESTORE, $queueCompletedOrderSync);

		Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, function (Event $event): void {
			/** @var Order $order */
			$order = $event->sender;
			$this->queueOrderSync($order);
		});

		// Resend the order when a payment is captured after completion, to update its pending status
		Event::on(Order::class, Order::EVENT_AFTER_ORDER_PAID, function (Event $event): void {
			/** @var Order $order */
			$order = $event->sender;
			$this->queueOrderSync($order);
		});

		Event::on(OrderHistories::class, OrderHistories::EVENT_ORDER_STATUS_CHANGE, function (OrderStatusEvent $event): void {
			$this->queueOrderSync($event->order);
		});

		Event::on(Payments::class, Payments::EVENT_AFTER_REFUND_TRANSACTION, function (RefundTransactionEvent $event): void {
			/** @var Order $order */
			$order = $event->refundTransaction->getOrder();
			$this->queueOrderSync($order);
		});
	}

	private function registerStorefrontEvents(): void
	{
		// Skip CP and console requests, which have no storefront page, campaign cookies or abandoned carts
		if (! Craft::$app->getRequest()->getIsSiteRequest()) {
			return;
		}

		$settings = $this->getSettings();

		if ($settings->trackCampaigns) {
			Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, function (TemplateEvent $event): void {
				if ($event->templateMode === View::TEMPLATE_MODE_SITE) {
					/** @var View $view */
					$view = $event->sender;
					$this->getAttribution()->registerCaptureScript($view);
				}
			});

			// Clear the campaign cookies after a purchase in the browser
			Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, function (): void {
				/** @var WebResponse $response */
				$response = Craft::$app->getResponse();
				$this->getAttribution()->forgetCampaign($response->getRawCookies());
			});

			// Expire the campaign cookies once a gateway webhook has completed the browser’s cart
			Craft::$app->onInit(function (): void {
				/** @var WebRequest $request */
				$request = Craft::$app->getRequest();
				/** @var WebResponse $response */
				$response = Craft::$app->getResponse();
				/** @var Commerce $commerce */
				$commerce = Commerce::getInstance();
				$cartNumber = $request->getCookies()->getValue($commerce->getCarts()->cartCookie['name']);
				$this->getAttribution()->forgetCampaignForCompletedCart($request->getRawCookies(), is_string($cartNumber) ? $cartNumber : null, $response->getRawCookies());
			});
		}

		Event::on(Order::class, Element::EVENT_AFTER_SAVE, function (ModelEvent $event) use ($settings): void {
			/** @var Order $cart */
			$cart = $event->sender;

			if ($cart->isCompleted) {
				return;
			}

			if ($settings->trackCampaigns) {
				/** @var WebRequest $request */
				$request = Craft::$app->getRequest();
				/** @var WebResponse $response */
				$response = Craft::$app->getResponse();
				$this->getAttribution()->rememberForCart($cart, $request->getRawCookies(), $response->getRawCookies());
			}

			if ($settings->syncCarts && $cart->getEmail() !== null) {
				$this->pushOnce('cart:' . $cart->id, new SyncCart([
					'orderId' => $cart->id,
				]), self::CART_SYNC_DELAY);
			}
		});
	}

	private function registerEditScreens(): void
	{
		if (! Craft::$app->getRequest()->getIsCpRequest()) {
			return;
		}

		Event::on(User::class, Element::EVENT_DEFINE_METADATA, function (DefineMetadataEvent $event): void {
			/** @var User $user */
			$user = $event->sender;

			if ($user->email !== null && $user->email !== '') {
				$event->metadata[Craft::t('mailchimp-connect', 'editScreens.contact')] = fn (): string => $this->getEditScreens()->memberHtml((string) $user->email);
			}
		});

		$addSyncMenuItem = function (DefineMenuItemsEvent $event): void {
			/** @var User|Product $element */
			$element = $event->sender;

			if ($element instanceof User && ($element->email === null || $element->email === '')) {
				return;
			}

			$menuItem = $this->getEditScreens()->syncMenuItem($element);

			if ($menuItem !== null) {
				$event->items[] = $menuItem;
			}
		};
		Event::on(User::class, Element::EVENT_DEFINE_ACTION_MENU_ITEMS, $addSyncMenuItem);

		if ($this->isCommerceEnabled()) {
			Event::on(Product::class, Element::EVENT_DEFINE_ACTION_MENU_ITEMS, $addSyncMenuItem);

			Craft::$app->getView()->hook('cp.commerce.order.edit.details', function (array &$context): string {
				/** @var Order $order */
				$order = $context['order'];

				return $this->getEditScreens()->orderHtml($order);
			});
		}
	}

	private function registerNewsletterEvents(): void
	{
		if (class_exists(Checkout::class)) {
			Event::on(Checkout::class, Checkout::EVENT_NEWSLETTER_SUBSCRIBE, static function (NewsletterSubscribeEvent $event): void {
				Queue::push(new Subscribe([
					'email' => $event->email,
				]));
				$event->handled = true;
			});
		}
	}

	private function queueProductSync(?int $productId): void
	{
		if ($productId !== null) {
			$this->pushOnce('product:' . $productId, new SyncProduct([
				'productId' => $productId,
			]));
		}
	}

	private function queueOrderSync(Order $order): void
	{
		$currentMailchimpId = $this->getOrders()->mailchimpId($order);
		$mailchimpOrderId = $this->savedMailchimpOrderIds[$order->id] ?? $currentMailchimpId;

		if ($mailchimpOrderId !== $currentMailchimpId) {
			$this->getOrders()->recordMove((int) $order->id, $mailchimpOrderId);
		}

		$this->pushOnce('order:' . $order->id, new SyncOrder([
			'orderId' => $order->id,
			'mailchimpOrderId' => $mailchimpOrderId,
		]));
		unset($this->savedMailchimpOrderIds[$order->id]);
	}

	private function queuedCacheKey(string $key): string
	{
		return 'mailchimp-connect:queued:' . $key;
	}
}
