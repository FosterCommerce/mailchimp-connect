<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use craft\commerce\elements\Order;
use fostercommerce\fostercheckout\events\NewsletterSubscribeEvent;
use fostercommerce\fostercheckout\services\Checkout;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\tests\Support\TestCase;

final class AudienceAndStoreTest extends TestCase
{
	public function testASubscriptionSubscribesANewContact(): void
	{
		self::assertTrue(Plugin::getInstance()->getAudience()->subscribe('Reader@FosterCommerce.com'));

		$puts = $this->requestsTo('PUT', '#/lists/' . self::AUDIENCE_ID . '/members/' . md5('reader@fostercommerce.com') . '$#');
		self::assertCount(1, $puts);
		self::assertSame([
			'email_address' => 'Reader@FosterCommerce.com',
			'status_if_new' => 'subscribed',
			'status' => 'subscribed',
		], $puts[0]['body']);
	}

	public function testDoubleOptInSendsAConfirmationFirst(): void
	{
		$this->respond('GET', '#/lists/' . self::AUDIENCE_ID . '$#', 200, [
			'double_optin' => true,
		]);

		$this->respond('GET', '#/members/#', 404);

		Plugin::getInstance()->getAudience()->subscribe('reader@fostercommerce.com');

		$puts = $this->requestsTo('PUT', '#/members/#');
		self::assertCount(1, $puts);
		self::assertSame('pending', $puts[0]['body']['status']);
	}

	public function testDoubleOptInLeavesASubscribedContactAlone(): void
	{
		$this->respond('GET', '#/lists/' . self::AUDIENCE_ID . '$#', 200, [
			'double_optin' => true,
		]);
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'subscribed',
		]);

		self::assertTrue(Plugin::getInstance()->getAudience()->subscribe('reader@fostercommerce.com'));
		self::assertSame([], $this->requestsTo('PUT', '#/members/#'));
	}

	public function testAnUnsubscribedContactIsLeftAloneWithoutDoubleOptIn(): void
	{
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'unsubscribed',
		]);

		self::assertFalse(Plugin::getInstance()->getAudience()->subscribe('reader@fostercommerce.com'));
		self::assertSame([], $this->requestsTo('PUT', '#/members/#'));
	}

	public function testDoubleOptInAsksAnUnsubscribedContactToConfirm(): void
	{
		$this->respond('GET', '#/lists/' . self::AUDIENCE_ID . '$#', 200, [
			'double_optin' => true,
		]);
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'unsubscribed',
		]);

		self::assertTrue(Plugin::getInstance()->getAudience()->subscribe('reader@fostercommerce.com'));
		self::assertSame('pending', $this->requestsTo('PUT', '#/members/#')[0]['body']['status']);
	}

	public function testARefusedSubscriptionReturnsFalse(): void
	{
		$this->respond('PUT', '#/members/#', 400, [
			'detail' => 'reader@fostercommerce.com is in a compliance state due to unsubscribe.',
		]);

		self::assertFalse(Plugin::getInstance()->getAudience()->subscribe('reader@fostercommerce.com'));
	}

	public function testTheCheckoutNewsletterEventIsHandled(): void
	{
		if (! class_exists(Checkout::class)) {
			self::markTestSkipped('Foster Checkout is not installed on this site.');
		}

		$event = new NewsletterSubscribeEvent([
			'order' => new Order(),
			'email' => 'reader@fostercommerce.com',
			'listId' => 'checkout-list',
		]);
		(new Checkout())->trigger(Checkout::EVENT_NEWSLETTER_SUBSCRIBE, $event);

		self::assertTrue($event->handled);
	}

	public function testTheStoreReportsAPausedSync(): void
	{
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'is_syncing' => true,
		]);

		self::assertTrue(Plugin::getInstance()->getStore()->isSyncing());
	}

	public function testSetUpCreatesAMissingStoreOnTheAudience(): void
	{
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 404);

		Plugin::getInstance()->getStore()->setUp();

		$posts = $this->requestsTo('POST', '#/ecommerce/stores$#');
		self::assertCount(1, $posts);
		self::assertSame(Plugin::getInstance()->getSettings()->storeId, $posts[0]['body']['id']);
		self::assertSame(self::AUDIENCE_ID, $posts[0]['body']['list_id']);
		self::assertSame('Craft Commerce', $posts[0]['body']['platform']);
		self::assertSame((string) Plugin::getInstance()->getStore()->getCommerceStore()->getCurrency()?->getCode(), $posts[0]['body']['currency_code']);
	}

	public function testSetUpUpdatesAnExistingStore(): void
	{
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'id' => 'existing',
			'list_id' => self::AUDIENCE_ID,
		]);

		self::assertTrue(Plugin::getInstance()->getStore()->setUp());

		self::assertSame([], $this->requestsTo('POST', '#/ecommerce/stores$#'));
		$patches = $this->requestsTo('PATCH', '#' . preg_quote($this->storePath(), '#') . '$#');
		self::assertCount(1, $patches);
		self::assertArrayNotHasKey('list_id', $patches[0]['body']);
	}

	public function testAnAudienceTheStoreDoesNotUseIsRefused(): void
	{
		$settings = Plugin::getInstance()->getSettings();
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'list_id' => 'another-audience',
		]);

		self::assertFalse($settings->validate(['audienceId']));

		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'list_id' => $settings->getAudienceId(),
		]);

		self::assertTrue($settings->validate(['audienceId']));
	}

	public function testTheAudienceCheckPassesWithoutAStoreOrDuringAnOutage(): void
	{
		$settings = Plugin::getInstance()->getSettings();
		$settings->audienceId = 'another-audience';
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 404);

		self::assertTrue($settings->validate(['audienceId']));

		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 503);

		self::assertTrue($settings->validate(['audienceId']));
	}

	public function testTheAudienceCheckSkipsAMalformedApiKey(): void
	{
		$settings = Plugin::getInstance()->getSettings();
		$settings->apiKey = 'abc-evil.example/#';

		self::assertFalse($settings->validate());
		self::assertSame([], $this->requestsTo('GET', '#.#'));
	}

	public function testSetUpRefusesAStoreOnAnotherAudience(): void
	{
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'id' => 'existing',
			'list_id' => 'another-audience',
		]);

		self::assertFalse(Plugin::getInstance()->getStore()->setUp());
		self::assertSame([], $this->requestsTo('PATCH', '#.#'));
	}

	public function testAnOrderBackfillWontStartWhileAutomationsArePaused(): void
	{
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'is_syncing' => true,
		]);

		self::assertFalse(Plugin::getInstance()->getStore()->startOrderSync(null, BackfillScope::All));
		self::assertSame([], $this->requestsTo('PATCH', '#.#'));
	}
}
