<?php

namespace fostercommerce\mailchimpconnect\exceptions;

use yii\base\Exception;

/**
 * Thrown on a 400 response, which a retry of the same record gets again.
 *
 * @since 1.0.0
 */
class RejectedException extends Exception
{
	#[\Override]
	public function getName(): string
	{
		return 'Mailchimp rejected the record';
	}
}
