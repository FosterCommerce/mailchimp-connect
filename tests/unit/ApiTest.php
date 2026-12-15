<?php

namespace fostercommerce\mailchimpconnect\tests\unit;

use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\tests\Support\TestCase;
use GuzzleHttp\Exception\ServerException;

final class ApiTest extends TestCase
{
	public function testAMissingResourceIsNull(): void
	{
		$this->respond('GET', '#/lists/x$#', 404, [
			'title' => 'Resource Not Found',
		]);

		self::assertNull(Plugin::getInstance()->getApi()->get('lists/x'));
	}

	public function testARejectionCarriesTheDetailAndFieldErrors(): void
	{
		$this->respond('PUT', '#/orders/1$#', 400, [
			'detail' => 'The resource submitted could not be validated.',
			'instance' => 'abc-123',
			'errors' => [
				[
					'field' => 'customer.email_address',
					'message' => 'This email address looks fake or invalid.',
				],
			],
		]);

		$this->expectException(RejectedException::class);
		$this->expectExceptionMessage('The resource submitted could not be validated. customer.email_address: This email address looks fake or invalid. (Mailchimp request abc-123)');

		Plugin::getInstance()->getApi()->put('orders/1', []);
	}

	public function testAServerErrorIsThrown(): void
	{
		$this->respond('PUT', '#/orders/1$#', 503);

		$this->expectException(ServerException::class);

		Plugin::getInstance()->getApi()->put('orders/1', []);
	}

	public function testDeletingAMissingResourceSucceeds(): void
	{
		$this->respond('DELETE', '#/carts/9$#', 404);

		Plugin::getInstance()->getApi()->delete('carts/9');

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/9$#'));
	}

	public function testAMemberIsKeyedByTheLowercasedEmailHash(): void
	{
		self::assertSame(
			'lists/' . self::AUDIENCE_ID . '/members/' . md5('buyer@fostercommerce.com'),
			Plugin::getInstance()->getApi()->memberPath(' Buyer@FosterCommerce.com '),
		);
	}

	public function testAdminLinksUseTheDataCenterFromTheKey(): void
	{
		Plugin::getInstance()->getSettings()->apiKey = 'abc123-us17';

		self::assertSame(
			'https://us17.admin.mailchimp.com/lists/members/view?id=42',
			Plugin::getInstance()->getApi()->adminUrl('lists/members/view', [
				'id' => 42,
			]),
		);
	}
}
