<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\base\Batchable;
use craft\commerce\elements\Product;
use craft\db\QueryBatcher;
use craft\i18n\Translation;
use craft\queue\BaseBatchedJob;
use fostercommerce\mailchimpconnect\Plugin;
use yii\queue\RetryableJobInterface;

/**
 * Upserts every product in Mailchimp.
 *
 * @since 1.0.0
 */
class SyncProducts extends BaseBatchedJob implements RetryableJobInterface
{
	use RetriesMailchimpErrors;

	#[\Override]
	protected function loadData(): Batchable
	{
		return new QueryBatcher(Plugin::getInstance()->getProducts()->backfillQuery());
	}

	/**
	 * @param Product $item
	 */
	#[\Override]
	protected function processItem(mixed $item): void
	{
		Plugin::getInstance()->getProducts()->upsert($item);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.syncProducts');
	}
}
