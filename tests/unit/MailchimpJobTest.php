<?php

namespace fostercommerce\mailchimpconnect\tests\unit;

use fostercommerce\mailchimpconnect\jobs\SyncOrder;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailchimpJobTest extends TestCase
{
	public function testRateLimitsAndOutagesAreRetried(): void
	{
		$job = new SyncOrder([
			'orderId' => 1,
			'mailchimpOrderId' => 'ABC1234',
		]);
		$request = new Request('PUT', 'orders/1');

		self::assertTrue($job->canRetry(1, new ClientException('Too many', $request, new Response(429))));
		self::assertTrue($job->canRetry(1, new ServerException('Down', $request, new Response(503))));
		self::assertFalse($job->canRetry(5, new ServerException('Down', $request, new Response(503))));
		self::assertFalse($job->canRetry(1, new ClientException('Unauthorized', $request, new Response(401))));
		self::assertFalse($job->canRetry(1, new RuntimeException('Bug')));
	}
}
