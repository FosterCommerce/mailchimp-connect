<?php

namespace fostercommerce\mailchimpconnect\models;

use Craft;
use craft\base\Model;
use craft\behaviors\EnvAttributeParserBehavior;
use craft\commerce\models\Store as CommerceStore;
use craft\commerce\Plugin as Commerce;
use craft\helpers\App;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\services\Api;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Mailchimp Connect settings.
 *
 * @since 1.0.0
 */
class Settings extends Model
{
	/**
	 * @var string Mailchimp API key, ending in the data center such as `-us17`.
	 */
	public string $apiKey = '';

	/**
	 * @var string ID of the Mailchimp audience the store and newsletter signups use.
	 */
	public string $audienceId = '';

	/**
	 * @var string ID of the Mailchimp store. Use a different ID per environment.
	 */
	public string $storeId = '';

	/**
	 * @var string|null UID of the Commerce store to sync. Null uses the primary store.
	 */
	public ?string $commerceStoreUid = null;

	public bool $syncCarts = true;

	/**
	 * @var string|null UID of an assets field on variants or products for the product image.
	 */
	public ?string $productImageFieldUid = null;

	/**
	 * @var list<string> UIDs of user groups whose names are tagged on a customer’s audience contact.
	 */
	public array $customerTagUserGroupUids = [];

	/**
	 * @var list<string> UIDs of order statuses sent as fulfillment status `shipped`.
	 */
	public array $shippedOrderStatusUids = [];

	/**
	 * @var list<string> UIDs of order statuses sent as financial status `cancelled`.
	 */
	public array $cancelledOrderStatusUids = [];

	/**
	 * @var int Hours after placement that the plugin sends a paid order Mailchimp doesn’t have as pending first.
	 */
	public int $newOrderWindowHours = 24;

	/**
	 * @var bool Whether to save the campaign from Mailchimp email links onto carts and send it with orders.
	 */
	public bool $trackCampaigns = true;

	public function getApiKey(): string
	{
		return (string) App::parseEnv($this->apiKey);
	}

	public function getAudienceId(): string
	{
		return (string) App::parseEnv($this->audienceId);
	}

	public function getStoreId(): string
	{
		return (string) App::parseEnv($this->storeId);
	}

	/**
	 * Whether the API key and audience are set.
	 */
	public function isConfigured(): bool
	{
		return $this->getApiKey() !== '' && $this->getAudienceId() !== '';
	}

	/**
	 * Whether the API key, audience and store ID are all set.
	 */
	public function isStoreConfigured(): bool
	{
		return $this->isConfigured() && $this->getStoreId() !== '';
	}

	/**
	 * Refuse order statuses from another Commerce store, since the sync compares statuses only on the synced store’s orders.
	 */
	public function validateOrderStatusUids(string $attribute): void
	{
		$commerce = Commerce::getInstance();

		if (! $commerce instanceof Commerce) {
			return;
		}

		$storeStatusUids = $commerce->getOrderStatuses()->getAllOrderStatuses($this->getCommerceStore()?->id)->pluck('uid')->all();
		/** @var list<string> $statusUids */
		$statusUids = $this->{$attribute};

		if (array_diff($statusUids, $storeStatusUids) !== []) {
			$this->addError($attribute, Craft::t('mailchimp-connect', 'settings.orderStatusesOtherStore'));
		}
	}

	/**
	 * Refuse an audience other than the Mailchimp store’s, since the store’s audience is set when the store is created.
	 */
	public function validateStoreAudience(string $attribute): void
	{
		if ($this->hasErrors() || ! Plugin::getInstance()->isStoreSyncEnabled()) {
			return;
		}

		$api = Plugin::getInstance()->getApi();

		try {
			$mailchimpStore = $api->get($api->storePath(), [
				'fields' => 'list_id',
			], Api::LOOKUP_TIMEOUT);
		} catch (GuzzleException|RejectedException $exception) {
			// Save without the check, so a Mailchimp outage doesn’t block settings changes
			Craft::warning("Couldn’t check the Mailchimp store’s audience: {$exception->getMessage()}", 'mailchimp-connect');

			return;
		}

		if ($mailchimpStore !== null && ($mailchimpStore['list_id'] ?? null) !== $this->getAudienceId()) {
			$this->addError($attribute, Craft::t('mailchimp-connect', 'settings.audienceIdOtherStore'));
		}
	}

	/**
	 * The synced Commerce store: the one chosen in the settings, or the primary store when the setting is blank.
	 */
	public function getCommerceStore(): ?CommerceStore
	{
		$commerce = Commerce::getInstance();

		if (! $commerce instanceof Commerce) {
			return null;
		}

		$stores = $commerce->getStores();

		return $this->commerceStoreUid === null || $this->commerceStoreUid === '' ? $stores->getPrimaryStore() : $stores->getStoreByUid($this->commerceStoreUid);
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	protected function defineBehaviors(): array
	{
		return [
			'parser' => [
				'class' => EnvAttributeParserBehavior::class,
				'attributes' => ['apiKey', 'audienceId', 'storeId'],
			],
		];
	}

	/**
	 * @return array<int, mixed>
	 */
	#[\Override]
	protected function defineRules(): array
	{
		return [
			[['apiKey', 'audienceId'],
				'required'],
			[['shippedOrderStatusUids', 'cancelledOrderStatusUids'],
				'validateOrderStatusUids'],
			[['newOrderWindowHours'],
				'integer',
				'min' => 1],
			[['storeId'],
				'match',
				'pattern' => '/^[A-Za-z0-9_-]+$/',
				'message' => Craft::t('mailchimp-connect', 'settings.storeIdInvalid')],
			[['apiKey'],
				'match',
				'pattern' => '/-[a-z]+\d+$/',
				'message' => Craft::t('mailchimp-connect', 'settings.apiKeyInvalid')],
			// Check the store’s audience last, since the lookup needs a validly formatted API key
			[['audienceId'],
				'validateStoreAudience'],
		];
	}
}
