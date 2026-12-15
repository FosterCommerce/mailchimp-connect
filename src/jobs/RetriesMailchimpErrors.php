<?php

namespace fostercommerce\mailchimpconnect\jobs;

use craft\errors\MutexException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;

/**
 * Retries a job after a Mailchimp rate limit, outage or timeout, or a locked order.
 *
 * @since 1.0.0
 */
trait RetriesMailchimpErrors
{
	public function getTtr(): int
	{
		// Seconds a run may take, which also delays each retry
		return 300;
	}

	public function canRetry($attempt, $error): bool
	{
		$isTemporary = $error instanceof MutexException
			|| $error instanceof ServerException
			|| $error instanceof ConnectException
			|| ($error instanceof ClientException && $error->getResponse()->getStatusCode() === 429);

		return $isTemporary && $attempt < 5;
	}
}
