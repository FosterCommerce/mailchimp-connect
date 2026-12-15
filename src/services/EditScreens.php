<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\Html;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\records\OrderCampaign;
use fostercommerce\mailchimpconnect\web\assets\sync\SyncAsset;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Mailchimp details and sync buttons for user, order and product edit screens.
 *
 * @since 1.0.0
 */
class EditScreens extends Component
{
	public const string OUTAGE_CACHE_KEY = 'mailchimp-connect:edit-screens-outage';

	// Seconds the screens skip lookups after one fails, so an outage doesn’t slow each page
	private const int OUTAGE_DURATION = 300;

	/**
	 * The contact’s audience status, linked to their Mailchimp profile.
	 */
	public function memberHtml(string $email): string
	{
		if ($this->isOutage()) {
			return Html::encode(Craft::t('mailchimp-connect', 'editScreens.unavailable'));
		}

		try {
			$member = Plugin::getInstance()->getAudience()->getMember($email, Api::LOOKUP_TIMEOUT);
		} catch (GuzzleException|RejectedException $exception) {
			$this->recordLookupFailure($exception, 'a Mailchimp contact');

			return Html::encode(Craft::t('mailchimp-connect', 'editScreens.unavailable'));
		}

		if ($member === null) {
			return Html::encode(Craft::t('mailchimp-connect', 'editScreens.notInAudience'));
		}

		return Html::a(Html::encode(Craft::t('mailchimp-connect', 'editScreens.status.' . $member['status'])), Plugin::getInstance()->getApi()->adminUrl('lists/members/view', [
			'id' => $member['webId'],
		]), [
			'target' => '_blank',
			'rel' => 'noopener',
		]);
	}

	/**
	 * Contact, sync and campaign rows for an order’s sidebar.
	 */
	public function orderHtml(Order $order): string
	{
		$email = $order->getEmail();
		$isSyncedOrder = $order->isCompleted && Plugin::getInstance()->isStoreSyncEnabled() && $this->isSyncedStore($order);

		// Wrap each row in a closure, because the metadata helper calls a value naming a PHP function, such as a `time` campaign ID
		return Cp::metadataHtml([
			Craft::t('mailchimp-connect', 'editScreens.contact') => fn (): string|false => $email !== null && $email !== '' ? $this->memberHtml($email) : false,
			Craft::t('mailchimp-connect', 'editScreens.orderSent') => fn (): string|false => $isSyncedOrder ? $this->orderSentHtml($order) : false,
			Craft::t('mailchimp-connect', 'editScreens.campaign') => fn (): string|false => $this->campaignHtml($order),
			Craft::t('mailchimp-connect', 'editScreens.sync') => fn (): string|false => $isSyncedOrder ? $this->syncButtonHtml($order) : false,
		]);
	}

	/**
	 * An action menu item that syncs the user or product now, for people who can edit it.
	 *
	 * @return array{icon: string, label: string, action: string, params: array{elementId: int|null, siteId: int|null}}|null
	 */
	public function syncMenuItem(User|Product $element): ?array
	{
		if (! $this->canSync($element)) {
			return null;
		}

		return [
			'icon' => 'arrows-rotate',
			'label' => Craft::t('mailchimp-connect', 'editScreens.syncButton'),
			'action' => 'mailchimp-connect/edit-screens/sync',
			'params' => [
				// Sync the saved element, since the edit screen can show a draft
				'elementId' => $element->getCanonicalId(),
				'siteId' => $element->siteId,
			],
		];
	}

	private function syncButtonHtml(Order $order): string|false
	{
		if (! $this->canSync($order)) {
			return false;
		}

		Craft::$app->getView()->registerAssetBundle(SyncAsset::class);

		return Html::button(Html::encode(Craft::t('mailchimp-connect', 'editScreens.syncButton')), [
			'class' => ['btn', 'small', 'mailchimp-connect-sync'],
			'data' => [
				'element-id' => $order->id,
				'site-id' => $order->siteId,
			],
		]);
	}

	private function canSync(ElementInterface $element): bool
	{
		if (! Plugin::getInstance()->isStoreSyncEnabled() || $element->getIsUnpublishedDraft() || ! Craft::$app->getElements()->canSaveCanonical($element)) {
			return false;
		}

		// Leave out products outside the synced store, since the sync loads products from its site
		return ! $element instanceof Product || Product::find()->id($element->getCanonicalId())->siteId(Plugin::getInstance()->getStore()->getSite()->id)->status(null)->exists();
	}

	private function isSyncedStore(Order $order): bool
	{
		try {
			return $order->storeId === Plugin::getInstance()->getStore()->getCommerceStore()->id;
		} catch (InvalidConfigException $invalidConfigException) {
			// Hide the sync rows, so a deleted Commerce store doesn’t break order edit pages
			Craft::warning($invalidConfigException->getMessage(), 'mailchimp-connect');

			return false;
		}
	}

	private function orderSentHtml(Order $order): string
	{
		if ($this->isOutage()) {
			return Html::encode(Craft::t('mailchimp-connect', 'editScreens.unavailable'));
		}

		$api = Plugin::getInstance()->getApi();

		try {
			$mailchimpOrder = $api->get($api->storePath('/orders/' . rawurlencode(Plugin::getInstance()->getOrders()->mailchimpId($order))), [
				'fields' => 'id',
			], Api::LOOKUP_TIMEOUT);
		} catch (GuzzleException|RejectedException $exception) {
			$this->recordLookupFailure($exception, "Mailchimp order {$order->id}");

			return Html::encode(Craft::t('mailchimp-connect', 'editScreens.unavailable'));
		}

		return Html::encode(Craft::t('app', $mailchimpOrder === null ? 'No' : 'Yes'));
	}

	private function campaignHtml(Order $order): string|false
	{
		$orderCampaign = OrderCampaign::findOne([
			'orderId' => $order->id,
		]);

		if (! $orderCampaign instanceof OrderCampaign) {
			return false;
		}

		if ($this->isOutage()) {
			return Html::encode($orderCampaign->campaignId);
		}

		$api = Plugin::getInstance()->getApi();

		try {
			$campaign = $api->get('campaigns/' . rawurlencode($orderCampaign->campaignId), [
				'fields' => 'web_id,settings.title',
			], Api::LOOKUP_TIMEOUT);
		} catch (GuzzleException|RejectedException $exception) {
			$this->recordLookupFailure($exception, "Mailchimp campaign {$orderCampaign->campaignId}");

			$campaign = null;
		}

		/** @var array{web_id?: int, settings?: array{title?: string}}|null $campaign */
		$title = $campaign['settings']['title'] ?? '';

		if ($title === '' || ! isset($campaign['web_id'])) {
			return Html::encode($orderCampaign->campaignId);
		}

		return Html::a(Html::encode($title), $api->adminUrl('reports/summary', [
			'id' => $campaign['web_id'],
		]), [
			'target' => '_blank',
			'rel' => 'noopener',
		]);
	}

	private function isOutage(): bool
	{
		return Plugin::getInstance()->getCache()->get(self::OUTAGE_CACHE_KEY) !== false;
	}

	private function recordLookupFailure(GuzzleException|RejectedException $exception, string $subject): void
	{
		Craft::warning("Couldn’t look up {$subject}: {$exception->getMessage()}", 'mailchimp-connect');

		// Pause lookups only when Mailchimp can’t be reached, not for one rejected request
		if ($exception instanceof GuzzleException) {
			Plugin::getInstance()->getCache()->set(self::OUTAGE_CACHE_KEY, true, self::OUTAGE_DURATION);
		}
	}
}
