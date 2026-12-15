<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\queue\BaseJob;
use yii\queue\RetryableJobInterface;

/**
 * Base for jobs that call Mailchimp.
 *
 * @since 1.0.0
 */
abstract class MailchimpJob extends BaseJob implements RetryableJobInterface
{
	use RetriesMailchimpErrors;
}
