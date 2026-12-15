<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\i18n\Translation;
use fostercommerce\mailchimpconnect\Plugin;

/**
 * Upserts or removes one cart in Mailchimp.
 *
 * @since 1.0.0
 */
class SyncCart extends MailchimpJob
{
	public int $orderId;

	#[\Override]
	public function execute($queue): void
	{
		Plugin::getInstance()->releaseQueued('cart:' . $this->orderId);
		Plugin::getInstance()->getCarts()->sync($this->orderId);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.syncCart', [
			'id' => $this->orderId,
		]);
	}
}
