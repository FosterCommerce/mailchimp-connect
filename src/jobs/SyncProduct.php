<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\i18n\Translation;
use fostercommerce\mailchimpconnect\Plugin;

/**
 * Upserts one product in Mailchimp.
 *
 * @since 1.0.0
 */
class SyncProduct extends MailchimpJob
{
	public int $productId;

	#[\Override]
	public function execute($queue): void
	{
		Plugin::getInstance()->releaseQueued('product:' . $this->productId);
		Plugin::getInstance()->getProducts()->sync($this->productId);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.syncProduct', [
			'id' => $this->productId,
		]);
	}
}
