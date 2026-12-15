<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\i18n\Translation;
use fostercommerce\mailchimpconnect\Plugin;

/**
 * Upserts one completed order in Mailchimp and removes its cart, or deletes a deleted order.
 *
 * @since 1.0.0
 */
class SyncOrder extends MailchimpJob
{
	public int $orderId;

	public string $mailchimpOrderId;

	#[\Override]
	public function execute($queue): void
	{
		Plugin::getInstance()->releaseQueued('order:' . $this->orderId);
		Plugin::getInstance()->getOrders()->sync($this->orderId, $this->mailchimpOrderId);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.syncOrder', [
			'id' => $this->orderId,
		]);
	}
}
