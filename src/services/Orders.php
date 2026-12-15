<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\db\OrderQuery;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\db\Query;
use craft\elements\Address;
use craft\elements\User;
use craft\errors\MutexException;
use DateTime;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Sends completed Commerce orders, and their customers, to the Mailchimp store.
 *
 * @since 1.0.0
 */
class Orders extends Component
{
	// Seconds a sync waits for another sync of the same order
	private const int ORDER_LOCK_TIMEOUT = 15;

	/**
	 * The order’s ID in Mailchimp: its reference, or its short number without one.
	 */
	public function mailchimpId(Order $order): string
	{
		return $this->formatMailchimpId((string) $order);
	}

	/**
	 * Keep the Mailchimp IDs an order moves from until a sync deletes them.
	 *
	 * @internal
	 */
	public function recordMove(int $orderId, string $mailchimpOrderId): void
	{
		// Keep every ID, since a failed sync may not have deleted them
		$movedFromIds = array_values(array_unique([...$this->movedFromIds($orderId), $mailchimpOrderId]));
		Plugin::getInstance()->getCache()->set($this->moveCacheKey($orderId), $movedFromIds, 0);
	}

	/**
	 * The order’s Mailchimp ID from its saved reference, or null when the saved order isn’t completed.
	 */
	public function savedMailchimpId(Order $order): ?string
	{
		/** @var array{reference: string|null, isCompleted: int|bool}|false $savedOrder */
		$savedOrder = (new Query())
			->select(['reference', 'isCompleted'])
			->from(CommerceTable::ORDERS)
			->where([
				'id' => $order->id,
			])
			->one();

		if ($savedOrder === false || ! $savedOrder['isCompleted']) {
			return null;
		}

		return $this->formatMailchimpId($savedOrder['reference'] ?: $order->getShortNumber());
	}

	/**
	 * The order’s Mailchimp payload.
	 *
	 * @return array<string, mixed>
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function buildPayload(Order $order): array
	{
		$isCancelled = $this->isOrderStatusIn($order, Plugin::getInstance()->getSettings()->cancelledOrderStatusUids);
		$refundedAmount = $this->refundedAmount($order);

		// Zero a canceled order’s totals so its revenue isn’t counted
		return array_filter([
			'id' => $this->mailchimpId($order),
			'customer' => $this->buildCustomerPayload($order),
			'financial_status' => $this->financialStatus($order, $isCancelled, $refundedAmount),
			'fulfillment_status' => $this->isOrderStatusIn($order, Plugin::getInstance()->getSettings()->shippedOrderStatusUids) ? 'shipped' : null,
			'currency_code' => (string) $order->currency,
			'order_total' => $isCancelled ? 0 : (float) $order->getTeller()->subtract($order->getTotalPrice(), $refundedAmount),
			'discount_total' => $isCancelled ? 0 : abs($order->getTotalDiscount()),
			'tax_total' => $isCancelled ? 0 : $order->getTotalTax(),
			'shipping_total' => $isCancelled ? 0 : $order->getTotalShippingCost(),
			'processed_at_foreign' => $order->dateOrdered?->format(DATE_ATOM),
			'updated_at_foreign' => $order->dateUpdated?->format(DATE_ATOM),
			'cancelled_at_foreign' => $isCancelled ? $order->dateUpdated?->format(DATE_ATOM) : null,
			'lines' => $this->buildLinesPayload($order),
			'promos' => $isCancelled ? [] : $this->buildPromosPayload($order),
		] + Plugin::getInstance()->getAttribution()->buildCampaignPayload($order), static fn (mixed $value): bool => $value !== null);
	}

	/**
	 * The order’s customer payload, with opt-in false so Mailchimp doesn’t change an existing contact’s status.
	 *
	 * @return array<string, mixed>
	 */
	public function buildCustomerPayload(Order $order): array
	{
		$address = $order->getBillingAddress() ?? $order->getShippingAddress();
		$customer = $order->getCustomer();

		return array_filter([
			// Key the customer by email, since Mailchimp refuses an email change on an existing customer
			'id' => Plugin::getInstance()->getApi()->subscriberHash((string) $order->getEmail()),
			'email_address' => $order->getEmail(),
			'opt_in_status' => false,
			'first_name' => $address?->firstName ?? $customer?->firstName,
			'last_name' => $address?->lastName ?? $customer?->lastName,
			'company' => $address?->organization,
			'address' => $address instanceof Address ? array_filter([
				'address1' => $address->addressLine1,
				'address2' => $address->addressLine2,
				'city' => $address->locality,
				'province_code' => $address->administrativeArea,
				'postal_code' => $address->postalCode,
				'country_code' => $address->countryCode,
			]) : null,
		], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
	}

	/**
	 * Lines for an order or cart payload, upserting each line’s product first.
	 *
	 * @return list<array<string, mixed>>
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function buildLinesPayload(Order $order): array
	{
		$products = Plugin::getInstance()->getProducts();

		$lines = [];
		foreach ($order->getLineItems() as $lineItem) {
			$lines[] = [
				'id' => (string) $lineItem->id,
				'quantity' => $lineItem->qty,
				'price' => $lineItem->getSalePrice(),
				'discount' => abs($lineItem->getDiscount()),
			] + $products->ensureForLineItem($lineItem);
		}

		return $lines;
	}

	/**
	 * Upsert a completed order and remove its customer’s carts, or remove a deleted order, in Mailchimp.
	 *
	 * @param string $mailchimpOrderId The order’s Mailchimp ID when the sync was requested.
	 * @param int $lockTimeout Seconds to wait for another sync of the order, or of the store’s automation pause.
	 * @return bool Whether Mailchimp now matches the order.
	 * @throws MutexException
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 * @throws RejectedException
	 */
	public function sync(int $orderId, string $mailchimpOrderId, int $lockTimeout = self::ORDER_LOCK_TIMEOUT): bool
	{
		$mutex = Craft::$app->getMutex();
		$lockName = $this->orderLockName($orderId);

		// Lock the order, so two syncs can’t send it under an old reference or both send it as pending first
		if (! $mutex->acquire($lockName, $lockTimeout)) {
			throw new MutexException($lockName, "Another sync of order {$orderId} is running.");
		}

		try {
			return $this->syncLocked($orderId, $mailchimpOrderId, $lockTimeout);
		} finally {
			$mutex->release($lockName);
		}
	}

	/**
	 * Completed orders the backfill sends, in ID order.
	 *
	 * @param DateTime|null $since Earliest order date for this run.
	 * @throws InvalidConfigException
	 */
	public function backfillQuery(?DateTime $since): OrderQuery
	{
		$orderQuery = Order::find()
			->isCompleted()
			->storeId(Plugin::getInstance()->getStore()->getCommerceStore()->id)
			->status(null)
			->orderBy([
				'elements.id' => SORT_ASC,
			]);

		if ($since instanceof DateTime) {
			$orderQuery->dateOrdered('>= ' . $since->format(DATE_ATOM));
		}

		return $orderQuery;
	}

	/**
	 * Upsert the order without order emails, when its customer is in the backfill scope.
	 *
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function backfill(Order $order, BackfillScope $backfillScope): void
	{
		try {
			$isInScope = Plugin::getInstance()->getCustomers()->isInBackfillScope((string) $order->getEmail(), $backfillScope);
		} catch (RejectedException $rejectedException) {
			// Skip the order, since a rethrow would stop the backfill with automations paused
			Craft::warning("Mailchimp rejected the contact lookup for order {$order->id}: {$rejectedException->getMessage()}", 'mailchimp-connect');

			return;
		}

		if (! $isInScope) {
			return;
		}

		$mutex = Craft::$app->getMutex();
		$lockName = $this->orderLockName((int) $order->id);

		// Skip an order whose lock another sync holds, since that sync sends the order’s current reference
		if (! $mutex->acquire($lockName)) {
			return;
		}

		try {
			$this->put($order, skipOrderEmails: true);
		} finally {
			$mutex->release($lockName);
		}
	}

	/**
	 * The order’s coupon code, with the amount and type of the Commerce or Advanced Discounts discounts requiring it.
	 *
	 * @return list<array{code: string, amount_discounted: float, type: 'fixed'|'percentage'}> Empty clears promos sent earlier.
	 */
	private function buildPromosPayload(Order $order): array
	{
		if ($order->couponCode === null || $order->couponCode === '') {
			return [];
		}

		$couponAdjustments = array_filter(
			$order->getAdjustments() ?? [],
			fn (OrderAdjustment $adjustment): bool => $this->isCouponDiscount($adjustment, $order),
		);

		if ($couponAdjustments === []) {
			return [];
		}

		$amounts = array_map(static fn (OrderAdjustment $adjustment): float => abs($adjustment->amount), $couponAdjustments);
		$fixedAdjustments = array_filter($couponAdjustments, fn (OrderAdjustment $adjustment): bool => ! $this->isPercentageDiscount($adjustment));

		return [[
			'code' => $order->couponCode,
			'amount_discounted' => (float) $order->getTeller()->sum(...$amounts),
			'type' => $fixedAdjustments === [] ? 'percentage' : 'fixed',
		]];
	}

	/**
	 * Upsert the order and tag its customer, logging a rejection.
	 *
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	private function put(Order $order, bool $skipOrderEmails): bool
	{
		$orderPath = Plugin::getInstance()->getApi()->storePath('/orders/' . rawurlencode($this->mailchimpId($order)));
		$skipOrderEmails = $skipOrderEmails || ! $this->isNew($order);

		try {
			$this->sendOrder($orderPath, $this->buildPayload($order), $skipOrderEmails);
		} catch (RejectedException) {
			// Resend the products once, since Mailchimp rejects an order whose product was deleted there
			Plugin::getInstance()->getProducts()->forgetForOrder($order);

			try {
				$this->sendOrder($orderPath, $this->buildPayload($order), $skipOrderEmails);
			} catch (RejectedException $rejectedException) {
				// Skip the order, since a resend gets the same 400 and would stop a backfill
				Craft::warning("Mailchimp rejected order {$order->id}: {$rejectedException->getMessage()}", 'mailchimp-connect');

				return false;
			}
		}

		$customer = $order->getCustomer();

		try {
			if ($customer instanceof User) {
				Plugin::getInstance()->getCustomers()->tag($customer, (string) $order->getEmail());
			}
		} catch (RejectedException $rejectedException) {
			Craft::warning("Mailchimp rejected the tags for order {$order->id}’s customer: {$rejectedException->getMessage()}", 'mailchimp-connect');
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	private function sendOrder(string $orderPath, array $payload, bool $skipOrderEmails): void
	{
		$api = Plugin::getInstance()->getApi();

		// Send a new paid order as pending first, so Mailchimp can send its confirmation as well as its invoice
		if (! $skipOrderEmails
			&& $payload['financial_status'] === 'paid'
			&& $api->get($orderPath, [
				'fields' => 'id',
			]) === null) {
			$api->put($orderPath, [
				'financial_status' => 'pending',
			] + $payload);
		}

		$api->put($orderPath, $payload);
	}

	/**
	 * Whether the order was placed within the new order window, so the plugin sends it pending first.
	 */
	private function isNew(Order $order): bool
	{
		return $order->dateOrdered instanceof DateTime && $order->dateOrdered->getTimestamp() > time() - Plugin::getInstance()->getSettings()->newOrderWindowHours * 3600;
	}

	/**
	 * Whether the adjustment is a discount that required the order’s coupon code.
	 */
	private function isCouponDiscount(OrderAdjustment $adjustment, Order $order): bool
	{
		$snapshot = $adjustment->sourceSnapshot;

		if (array_key_exists('requireCouponCode', $snapshot)) {
			return $snapshot['requireCouponCode'] === true;
		}

		// Look up the discount for orders from before Commerce 5.2, whose snapshots lack the flag
		$discountId = $snapshot['discountUseId'] ?? null;

		if (! is_numeric($discountId)) {
			return false;
		}

		try {
			/** @var Commerce $commerce */
			$commerce = Commerce::getInstance();
			$discount = $commerce->getDiscounts()->getDiscountById((int) $discountId, $order->storeId);
		} catch (InvalidConfigException $invalidConfigException) {
			// Skip a discount whose saved conditions can’t be built, so the order still syncs
			Craft::warning("Couldn’t look up discount {$discountId} for order {$order->id}: {$invalidConfigException->getMessage()}", 'mailchimp-connect');

			return false;
		}

		return $discount?->requireCouponCode === true;
	}

	/**
	 * Whether the discount is a percentage only, with no flat or per-item amount.
	 */
	private function isPercentageDiscount(OrderAdjustment $adjustment): bool
	{
		$snapshot = $adjustment->sourceSnapshot;

		// Use the discount type, since Advanced Discounts snapshots lack Commerce’s amount fields
		if (isset($snapshot['advancedDiscountId'])) {
			return $snapshot['discountType'] === 'percentage';
		}

		return (float) ($snapshot['percentDiscount'] ?? 0) !== 0.0
			&& (float) ($snapshot['baseDiscount'] ?? 0) === 0.0
			&& (float) ($snapshot['perItemDiscount'] ?? 0) === 0.0;
	}

	private function financialStatus(Order $order, bool $isCancelled, string $refundedAmount): string
	{
		if ($isCancelled) {
			return 'cancelled';
		}

		if ($order->getTeller()->greaterThan($refundedAmount, 0)) {
			return $order->getTotalPaid() <= 0 ? 'refunded' : 'partially_refunded';
		}

		return match ($order->getPaidStatus()) {
			Order::PAID_STATUS_PAID, Order::PAID_STATUS_OVERPAID => 'paid',
			Order::PAID_STATUS_PARTIAL => 'partially_paid',
			default => 'pending',
		};
	}

	/**
	 * Sum of successful refunds, as a decimal string.
	 */
	private function refundedAmount(Order $order): string
	{
		$refundAmounts = [];
		foreach ($order->getTransactions() as $transaction) {
			if ($transaction->type === TransactionRecord::TYPE_REFUND && $transaction->status === TransactionRecord::STATUS_SUCCESS) {
				$refundAmounts[] = $transaction->amount;
			}
		}

		return $order->getTeller()->sum(0, ...$refundAmounts);
	}

	/**
	 * @param list<string> $statusUids
	 */
	private function isOrderStatusIn(Order $order, array $statusUids): bool
	{
		return in_array($order->getOrderStatus()?->uid, $statusUids, true);
	}

	/**
	 * @throws MutexException
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 * @throws RejectedException
	 */
	private function syncLocked(int $orderId, string $mailchimpOrderId, int $lockTimeout): bool
	{
		$api = Plugin::getInstance()->getApi();
		$movedFromIds = $this->movedFromIds($orderId);
		$knownMailchimpIds = array_unique([...$movedFromIds, $mailchimpOrderId]);
		$order = Order::find()->id($orderId)->status(null)->one();

		// Delete a deleted order from Mailchimp, so its reports don’t count the revenue
		if (! $order instanceof Order) {
			foreach ($knownMailchimpIds as $knownMailchimpId) {
				$api->delete($api->storePath('/orders/' . rawurlencode($knownMailchimpId)));
			}

			$this->forgetMove($orderId, $movedFromIds);

			return true;
		}

		if (! $order->isCompleted || $order->storeId !== Plugin::getInstance()->getStore()->getCommerceStore()->id) {
			$this->forgetMove($orderId, $movedFromIds);

			return false;
		}

		if (Plugin::getInstance()->getSettings()->syncCarts) {
			Plugin::getInstance()->getCarts()->deleteForCustomer($order);
		}

		$oldMailchimpIds = array_diff($knownMailchimpIds, [$this->mailchimpId($order)]);
		$isMoved = $oldMailchimpIds !== [];
		$send = function () use ($api, $oldMailchimpIds, $order, $isMoved): bool {
			// Delete the order under its old references, so the store doesn’t count the order twice
			foreach ($oldMailchimpIds as $oldMailchimpId) {
				$api->delete($api->storePath('/orders/' . rawurlencode($oldMailchimpId)));
			}

			return $this->put($order, skipOrderEmails: $isMoved);
		};

		// Pause automations for a move, so Mailchimp doesn’t resend the order’s status email
		$isSynced = $isMoved ? Plugin::getInstance()->getStore()->whilePaused($send, $lockTimeout) : $send();

		$this->forgetMove($orderId, $movedFromIds);

		return $isSynced;
	}

	/**
	 * @return list<string>
	 */
	private function movedFromIds(int $orderId): array
	{
		/** @var list<string>|false $movedFromIds */
		$movedFromIds = Plugin::getInstance()->getCache()->get($this->moveCacheKey($orderId));

		return $movedFromIds ?: [];
	}

	/**
	 * @param list<string> $syncedMovedFromIds
	 */
	private function forgetMove(int $orderId, array $syncedMovedFromIds): void
	{
		// Keep IDs a save recorded during the sync, since this sync didn’t delete them
		$remainingMovedFromIds = array_values(array_diff($this->movedFromIds($orderId), $syncedMovedFromIds));

		if ($remainingMovedFromIds === []) {
			Plugin::getInstance()->getCache()->delete($this->moveCacheKey($orderId));

			return;
		}

		Plugin::getInstance()->getCache()->set($this->moveCacheKey($orderId), $remainingMovedFromIds, 0);
	}

	private function moveCacheKey(int $orderId): string
	{
		return 'mailchimp-connect:moved-order:' . $orderId;
	}

	private function orderLockName(int $orderId): string
	{
		return 'mailchimp-connect:sync-order:' . $orderId;
	}

	private function formatMailchimpId(string $orderNumber): string
	{
		// Send slashes as division slashes, since Mailchimp’s API refuses an encoded slash in a path
		return str_replace('/', "\u{2215}", $orderNumber);
	}
}
