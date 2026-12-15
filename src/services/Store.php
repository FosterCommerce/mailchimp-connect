<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\commerce\models\Store as CommerceStore;
use craft\commerce\Plugin as Commerce;
use craft\errors\MutexException;
use craft\helpers\Queue;
use craft\models\Site;
use DateTime;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\jobs\SyncOrders;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Mailchimp store service.
 *
 * @since 1.0.0
 */
class Store extends Component
{
	private const string SYNCING_FLAG_LOCK = 'mailchimp-connect:syncing-flag';

	// Seconds to wait for another pause, resume or backfill start
	private const int SYNCING_FLAG_LOCK_TIMEOUT = 15;

	// Marks a pause the plugin set for an order move, so a retry resumes the pause
	private const string SEND_PAUSE_CACHE_KEY = 'mailchimp-connect:send-pause';

	/**
	 * Create the Mailchimp store, or update its name, domain and currency.
	 *
	 * @return bool False when the Mailchimp store uses another audience.
	 * @throws RejectedException
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function setUp(): bool
	{
		$api = Plugin::getInstance()->getApi();
		$settings = Plugin::getInstance()->getSettings();
		$details = [
			'name' => $this->getSite()->getName(),
			'platform' => 'Craft Commerce',
			'domain' => (string) parse_url($this->getSite()->getBaseUrl() ?? '', PHP_URL_HOST),
			'currency_code' => (string) $this->getCommerceStore()->getCurrency()?->getCode(),
		];

		$mailchimpStore = $this->getMailchimpStore();

		if ($mailchimpStore === null) {
			$api->post('ecommerce/stores', [
				'id' => $settings->getStoreId(),
				'list_id' => $settings->getAudienceId(),
			] + $details);

			return true;
		}

		// Refuse an audience changed outside the settings form, such as in `.env`
		if (($mailchimpStore['list_id'] ?? null) !== $settings->getAudienceId()) {
			return false;
		}

		$api->patch($api->storePath(), $details);

		return true;
	}

	/**
	 * The Commerce store the plugin syncs.
	 *
	 * @throws InvalidConfigException
	 */
	public function getCommerceStore(): CommerceStore
	{
		$settings = Plugin::getInstance()->getSettings();

		return $settings->getCommerceStore() ?? throw new InvalidConfigException("No Commerce store has the UID “{$settings->commerceStoreUid}”.");
	}

	/**
	 * The site product URLs and images come from.
	 *
	 * @throws InvalidConfigException
	 */
	public function getSite(): Site
	{
		$commerceStore = $this->getCommerceStore();
		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$site = $commerce->getStores()->getAllSitesForStore($commerceStore)->first();

		if (! $site instanceof Site) {
			throw new InvalidConfigException("The “{$commerceStore->handle}” Commerce store has no site.");
		}

		return $site;
	}

	/**
	 * The Mailchimp store, or null before it’s set up.
	 *
	 * @return array<string, mixed>|null
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function getMailchimpStore(): ?array
	{
		return Plugin::getInstance()->getApi()->get(Plugin::getInstance()->getApi()->storePath());
	}

	/**
	 * Count a resource, such as `products`, in the Mailchimp store.
	 *
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function countMailchimpRecords(string $resource): int
	{
		$api = Plugin::getInstance()->getApi();
		$page = $api->get($api->storePath('/' . $resource), [
			'fields' => 'total_items',
			'count' => 1,
		]);

		return is_int($page['total_items'] ?? null) ? $page['total_items'] : 0;
	}

	/**
	 * Pause automations and queue the order backfill, unless a backfill already paused them.
	 *
	 * @param DateTime|null $since Earliest order date for this run.
	 * @return bool False when a backfill already paused automations.
	 * @throws MutexException
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function startOrderSync(?DateTime $since, BackfillScope $backfillScope): bool
	{
		$mutex = Craft::$app->getMutex();

		// Lock the check and the flag together, so two runs can’t both start
		if (! $mutex->acquire(self::SYNCING_FLAG_LOCK, self::SYNCING_FLAG_LOCK_TIMEOUT)) {
			throw new MutexException(self::SYNCING_FLAG_LOCK, 'Another Mailchimp sync holds the pause lock.');
		}

		try {
			if ($this->isSyncing()) {
				return false;
			}

			$this->setSyncing(true);
			// Clear a mark a failed move left, so a move during the backfill doesn’t resume the backfill’s pause
			Plugin::getInstance()->getCache()->delete(self::SEND_PAUSE_CACHE_KEY);
			Queue::push(new SyncOrders([
				'since' => $since?->format(DATE_ATOM),
				'scope' => $backfillScope,
			]));
		} finally {
			$mutex->release(self::SYNCING_FLAG_LOCK);
		}

		return true;
	}

	/**
	 * Run a send with the store’s automations paused, so Mailchimp doesn’t send emails for the sent order.
	 *
	 * @param callable(): bool $send
	 * @param int $lockTimeout Seconds to wait for the pause lock.
	 * @throws MutexException
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function whilePaused(callable $send, int $lockTimeout): bool
	{
		$mutex = Craft::$app->getMutex();

		// Lock the flag for the whole send, so another send or a backfill start can’t resume or reuse the pause
		if (! $mutex->acquire(self::SYNCING_FLAG_LOCK, $lockTimeout)) {
			throw new MutexException(self::SYNCING_FLAG_LOCK, 'Another Mailchimp sync holds the pause lock.');
		}

		try {
			$cache = Plugin::getInstance()->getCache();
			// Resume a pause from an earlier failed move, and leave a backfill’s pause for the backfill to resume
			$isPausedHere = $cache->get(self::SEND_PAUSE_CACHE_KEY) !== false || ! $this->isSyncing();

			if ($isPausedHere) {
				$cache->set(self::SEND_PAUSE_CACHE_KEY, true, 0);
				$this->setSyncing(true);
			}

			try {
				return $send();
			} finally {
				if ($isPausedHere) {
					$this->resumeAfterSend();
				}
			}
		} finally {
			$mutex->release(self::SYNCING_FLAG_LOCK);
		}
	}

	/**
	 * Resume the store’s automations.
	 *
	 * @throws MutexException
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function resumeAutomations(): void
	{
		$mutex = Craft::$app->getMutex();

		if (! $mutex->acquire(self::SYNCING_FLAG_LOCK, self::SYNCING_FLAG_LOCK_TIMEOUT)) {
			throw new MutexException(self::SYNCING_FLAG_LOCK, 'Another Mailchimp sync holds the pause lock.');
		}

		try {
			$this->setSyncing(false);
			Plugin::getInstance()->getCache()->delete(self::SEND_PAUSE_CACHE_KEY);
		} finally {
			$mutex->release(self::SYNCING_FLAG_LOCK);
		}
	}

	/**
	 * Whether an order sync paused the store’s automations.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function isSyncing(): bool
	{
		$api = Plugin::getInstance()->getApi();

		return ($api->get($api->storePath(), [
			'fields' => 'is_syncing',
		])['is_syncing'] ?? false) === true;
	}

	/**
	 * Turn the store’s syncing flag, which pauses its automations, on or off.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function setSyncing(bool $isSyncing): void
	{
		$api = Plugin::getInstance()->getApi();
		$api->patch($api->storePath(), [
			'is_syncing' => $isSyncing,
		]);
	}

	/**
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	private function resumeAfterSend(): void
	{
		try {
			$this->setSyncing(false);
		} catch (GuzzleException|RejectedException $exception) {
			$storeId = Plugin::getInstance()->getSettings()->getStoreId();
			// Log the failure, since the store’s automation emails stop until a retry or Resume automations
			Craft::error("Couldn’t resume automations for Mailchimp store {$storeId} after an order move: {$exception->getMessage()}", 'mailchimp-connect');

			throw $exception;
		}

		Plugin::getInstance()->getCache()->delete(self::SEND_PAUSE_CACHE_KEY);
	}
}
