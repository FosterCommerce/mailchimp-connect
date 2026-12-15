<?php

namespace fostercommerce\mailchimpconnect\console\controllers;

use craft\console\Controller;
use craft\errors\MutexException;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\jobs\SyncCustomers;
use fostercommerce\mailchimpconnect\jobs\SyncProducts;
use fostercommerce\mailchimpconnect\Plugin;
use yii\console\Exception;
use yii\console\ExitCode;
use yii\validators\DateValidator;

/**
 * Queues full syncs to Mailchimp.
 *
 * @since 1.0.0
 */
class SyncController extends Controller
{
	/**
	 * @var string|null Skip orders placed before this date (`Y-m-d`) in `sync/orders`.
	 */
	public ?string $since = null;

	/**
	 * @var string Whose orders and accounts `sync/orders` and `sync/customers` send: `all` or `audienceContacts`.
	 */
	public string $scope = 'all';

	#[\Override]
	public function beforeAction($action): bool
	{
		if (! Plugin::getInstance()->isStoreSyncEnabled()) {
			throw new Exception('Enable Craft Commerce and add an API key, audience ID and store ID in the plugin settings.');
		}

		if (Plugin::getInstance()->getStore()->getMailchimpStore() === null) {
			throw new Exception('Run mailchimp-connect/store/setup first.');
		}

		return parent::beforeAction($action);
	}

	/**
	 * @return list<string>
	 */
	#[\Override]
	public function options($actionID): array
	{
		$options = parent::options($actionID);

		if ($actionID === 'orders') {
			$options[] = 'since';
		}

		if ($actionID === 'orders' || $actionID === 'customers') {
			$options[] = 'scope';
		}

		return $options;
	}

	/**
	 * Queue a sync of every product.
	 */
	public function actionProducts(): int
	{
		Queue::push(new SyncProducts());
		$this->stdout('Queued the product sync. Run the queue to send it.' . PHP_EOL);

		return ExitCode::OK;
	}

	/**
	 * Queue a sync of completed orders. Pauses Mailchimp automations for the store until it finishes.
	 */
	public function actionOrders(): int
	{
		$backfillScope = $this->backfillScope();

		if (! $backfillScope instanceof BackfillScope) {
			return ExitCode::USAGE;
		}

		if ($this->since !== null && ! (new DateValidator([
			'format' => 'php:Y-m-d',
		]))->validate($this->since)) {
			$this->stderr('Enter --since as YYYY-MM-DD.' . PHP_EOL);

			return ExitCode::USAGE;
		}

		$since = $this->since === null ? null : (DateTimeHelper::toDateTime($this->since, true) ?: null);

		try {
			$isQueued = Plugin::getInstance()->getStore()->startOrderSync($since, $backfillScope);
		} catch (MutexException) {
			$this->stderr('Another Mailchimp sync is running. Try again in a minute.' . PHP_EOL);

			return ExitCode::TEMPFAIL;
		}

		if (! $isQueued) {
			$this->stderr('An order backfill already paused Mailchimp automations. If it stopped before finishing, run mailchimp-connect/store/resume-automations first.' . PHP_EOL);

			return ExitCode::UNAVAILABLE;
		}

		$this->stdout('Queued the order sync. Run the queue to send it.' . PHP_EOL);

		return ExitCode::OK;
	}

	/**
	 * Queue a sync of every non-admin user as a Mailchimp customer, with user group tags.
	 */
	public function actionCustomers(): int
	{
		$backfillScope = $this->backfillScope();

		if (! $backfillScope instanceof BackfillScope) {
			return ExitCode::USAGE;
		}

		Queue::push(new SyncCustomers([
			'scope' => $backfillScope,
		]));
		$this->stdout('Queued the customer sync. Run the queue to send it.' . PHP_EOL);

		return ExitCode::OK;
	}

	/**
	 * Queue a sync of every non-admin user’s user group tags.
	 */
	public function actionTags(): int
	{
		Queue::push(new SyncCustomers([
			'tagsOnly' => true,
		]));
		$this->stdout('Queued the customer tag sync. Run the queue to send it.' . PHP_EOL);

		return ExitCode::OK;
	}

	private function backfillScope(): ?BackfillScope
	{
		$backfillScope = BackfillScope::tryFrom($this->scope);

		if (! $backfillScope instanceof BackfillScope) {
			$this->stderr('Enter --scope as all or audienceContacts.' . PHP_EOL);
		}

		return $backfillScope;
	}
}
