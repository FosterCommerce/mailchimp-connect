<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\base\Batchable;
use craft\db\QueryBatcher;
use craft\elements\User;
use craft\i18n\Translation;
use craft\queue\BaseBatchedJob;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Upserts users other than admins as Mailchimp customers, or only their tags.
 *
 * @since 1.0.0
 */
class SyncCustomers extends BaseBatchedJob implements RetryableJobInterface
{
	use RetriesMailchimpErrors;

	public bool $tagsOnly = false;

	/**
	 * @var BackfillScope Whose accounts this run sends.
	 */
	public BackfillScope $scope = BackfillScope::All;

	#[\Override]
	protected function loadData(): Batchable
	{
		return new QueryBatcher(Plugin::getInstance()->getCustomers()->backfillQuery());
	}

	/**
	 * @param User $item
	 */
	#[\Override]
	protected function processItem(mixed $item): void
	{
		Plugin::getInstance()->getCustomers()->syncUser($item, $this->tagsOnly, $this->scope);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', $this->tagsOnly ? 'jobs.syncTags' : 'jobs.syncCustomers');
	}
}
