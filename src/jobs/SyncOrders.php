<?php

namespace fostercommerce\mailchimpconnect\jobs;

use Craft;
use craft\base\Batchable;
use craft\commerce\elements\Order;
use craft\db\QueryBatcher;
use craft\errors\MutexException;
use craft\i18n\Translation;
use craft\queue\BaseBatchedJob;
use DateTime;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Upserts completed orders in Mailchimp, then resumes automations.
 *
 * @since 1.0.0
 */
class SyncOrders extends BaseBatchedJob implements RetryableJobInterface
{
	use RetriesMailchimpErrors;

	/**
	 * @var string|null Earliest order date (ISO 8601) for this run.
	 */
	public ?string $since = null;

	/**
	 * @var BackfillScope Whose orders this run sends.
	 */
	public BackfillScope $scope = BackfillScope::All;

	#[\Override]
	protected function loadData(): Batchable
	{
		return new QueryBatcher(Plugin::getInstance()->getOrders()->backfillQuery($this->since === null ? null : new DateTime($this->since)));
	}

	/**
	 * @param Order $item
	 */
	#[\Override]
	protected function processItem(mixed $item): void
	{
		Plugin::getInstance()->getOrders()->backfill($item, $this->scope);
	}

	#[\Override]
	protected function after(): void
	{
		try {
			Plugin::getInstance()->getStore()->resumeAutomations();
		} catch (MutexException) {
			// Log the failure, since the store’s automation emails stop until Resume automations
			Craft::error('Couldn’t resume Mailchimp automations after the order backfill, since an order move held the pause lock. Click Resume automations.', 'mailchimp-connect');
		}
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.syncOrders');
	}
}
