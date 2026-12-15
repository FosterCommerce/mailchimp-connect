<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\i18n\Translation;
use fostercommerce\mailchimpconnect\Plugin;

/**
 * Subscribes an email to a Mailchimp audience.
 *
 * @since 1.0.0
 */
class Subscribe extends MailchimpJob
{
	public string $email;

	#[\Override]
	public function execute($queue): void
	{
		Plugin::getInstance()->getAudience()->subscribe($this->email);
	}

	#[\Override]
	protected function defaultDescription(): ?string
	{
		return Translation::prep('mailchimp-connect', 'jobs.subscribe');
	}
}
