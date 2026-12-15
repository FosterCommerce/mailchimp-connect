<?php

namespace fostercommerce\mailchimpconnect\tests\unit;

use fostercommerce\mailchimpconnect\models\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
	public function testAnEmptyCheckboxSelectIsReadAsNoUids(): void
	{
		$settings = new Settings();
		$settings->setAttributes([
			'customerTagUserGroupUids' => '',
			'shippedOrderStatusUids' => ['shipped'],
			'cancelledOrderStatusUids' => '',
		], false);

		self::assertSame([], $settings->customerTagUserGroupUids);
		self::assertSame(['shipped'], $settings->shippedOrderStatusUids);
		self::assertSame([], $settings->cancelledOrderStatusUids);
	}

	public function testTheStoreNeedsAStoreIdOnTopOfKeyAndAudience(): void
	{
		$settings = new Settings([
			'apiKey' => 'abc-us1',
		]);
		self::assertFalse($settings->isConfigured());

		$settings->audienceId = 'list';
		self::assertTrue($settings->isConfigured());
		self::assertFalse($settings->isStoreConfigured());

		$settings->storeId = 'store';
		self::assertTrue($settings->isStoreConfigured());
	}

	public function testTheStoreIdRejectsSpaces(): void
	{
		$settings = new Settings([
			'storeId' => 'my store',
		]);

		self::assertFalse($settings->validate(['storeId']));
	}

	public function testTheApiKeyNeedsADataCenter(): void
	{
		$settings = new Settings([
			'apiKey' => 'abc123',
		]);
		self::assertFalse($settings->validate(['apiKey']));

		$settings->apiKey = 'abc123-us17';
		self::assertTrue($settings->validate(['apiKey']));
	}
}
