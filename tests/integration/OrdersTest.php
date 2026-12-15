<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use Craft;
use craft\commerce\elements\Variant;
use craft\commerce\models\Discount;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\Plugin as Commerce;
use craft\errors\MutexException;
use craft\models\UserGroup;
use DateTime;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\records\OrderCampaign;
use fostercommerce\mailchimpconnect\tests\Support\CommerceTestCase;
use GuzzleHttp\Exception\ServerException;

final class OrdersTest extends CommerceTestCase
{
	public function testThePayloadMatchesTheOrder(): void
	{
		$order = $this->completedOrder();

		$payload = Plugin::getInstance()->getOrders()->buildPayload($order);

		self::assertSame((string) $order, $payload['id']);
		self::assertSame($order->getTotalPrice(), $payload['order_total']);
		self::assertSame($order->getTotalTax(), $payload['tax_total']);
		self::assertSame($order->getTotalShippingCost(), $payload['shipping_total']);
		self::assertSame($order->dateOrdered?->format(DATE_ATOM), $payload['processed_at_foreign']);
		self::assertIsArray($payload['customer']);
		self::assertSame($order->getEmail(), $payload['customer']['email_address']);
		self::assertSame(md5(mb_strtolower((string) $order->getEmail())), $payload['customer']['id']);
		self::assertFalse($payload['customer']['opt_in_status']);
		self::assertArrayNotHasKey('campaign_id', $payload);

		self::assertIsArray($payload['lines']);
		self::assertCount(count($order->getLineItems()), $payload['lines']);

		foreach ($order->getLineItems() as $index => $lineItem) {
			/** @var Variant $variant */
			$variant = $lineItem->getPurchasable();
			self::assertSame([
				'id' => (string) $lineItem->id,
				'quantity' => $lineItem->qty,
				'price' => $lineItem->getSalePrice(),
				'discount' => abs($lineItem->getDiscount()),
				'product_id' => (string) $variant->getProductId(),
				'product_variant_id' => (string) $variant->id,
			], $payload['lines'][$index]);
		}
	}

	public function testOrderStatusSettingsSetCancelledAndShipped(): void
	{
		$order = $this->completedOrder();
		$statusUid = (string) $order->getOrderStatus()?->uid;
		$settings = Plugin::getInstance()->getSettings();

		$settings->shippedOrderStatusUids = [$statusUid];
		$shippedPayload = Plugin::getInstance()->getOrders()->buildPayload($order);
		self::assertSame('shipped', $shippedPayload['fulfillment_status']);

		$settings->cancelledOrderStatusUids = [$statusUid];
		$cancelledPayload = Plugin::getInstance()->getOrders()->buildPayload($order);
		self::assertSame('cancelled', $cancelledPayload['financial_status']);
		self::assertSame(0, $cancelledPayload['order_total']);
		self::assertSame(0, $cancelledPayload['tax_total']);
		self::assertArrayHasKey('cancelled_at_foreign', $cancelledPayload);
	}

	public function testACommercePercentageCouponIsSentAsAPercentPromo(): void
	{
		$order = $this->completedOrder();
		$order->couponCode = 'SPRING';
		$order->setAdjustments([
			$this->couponAdjustment(-4.5, [
				'requireCouponCode' => true,
				'percentDiscount' => -0.1,
				'baseDiscount' => 0,
				'perItemDiscount' => 0,
			]),
			$this->couponAdjustment(-1.25, [
				'requireCouponCode' => true,
				'percentDiscount' => -0.1,
				'baseDiscount' => 0,
				'perItemDiscount' => 0,
			]),
		]);

		self::assertSame([[
			'code' => 'SPRING',
			'amount_discounted' => 5.75,
			'type' => 'percentage',
		]], Plugin::getInstance()->getOrders()->buildPayload($order)['promos'] ?? null);
	}

	public function testAnAdvancedDiscountsFlatCouponWithAnAutomaticDiscountIsSentAsFixed(): void
	{
		$order = $this->completedOrder();
		$order->couponCode = 'TENOFF';
		$order->setAdjustments([
			$this->couponAdjustment(-10, [
				'advancedDiscountId' => 3,
				'discountType' => 'flatAmount',
				'requireCouponCode' => true,
				'couponCode' => 'TENOFF',
			]),
			$this->couponAdjustment(-2, [
				'advancedDiscountId' => 4,
				'discountType' => 'percentage',
				'requireCouponCode' => false,
			]),
		]);

		self::assertSame([[
			'code' => 'TENOFF',
			'amount_discounted' => 10.0,
			'type' => 'fixed',
		]], Plugin::getInstance()->getOrders()->buildPayload($order)['promos'] ?? null);
	}

	public function testACanceledOrderSendsNoPromo(): void
	{
		$order = $this->completedOrder();
		Plugin::getInstance()->getSettings()->cancelledOrderStatusUids = [(string) $order->getOrderStatus()?->uid];
		$order->couponCode = 'SPRING';
		$order->setAdjustments([
			$this->couponAdjustment(-4.5, [
				'requireCouponCode' => true,
				'percentDiscount' => -0.1,
				'baseDiscount' => 0,
				'perItemDiscount' => 0,
			]),
		]);

		self::assertSame([], Plugin::getInstance()->getOrders()->buildPayload($order)['promos']);
	}

	public function testACommerceFlatCouponIsSentAsFixed(): void
	{
		$order = $this->completedOrder();
		$order->couponCode = 'FIVEOFF';
		$order->setAdjustments([
			$this->couponAdjustment(-5, [
				'requireCouponCode' => true,
				'percentDiscount' => -0.1,
				'baseDiscount' => -5,
				'perItemDiscount' => 0,
			]),
		]);

		$promos = Plugin::getInstance()->getOrders()->buildPayload($order)['promos'] ?? null;
		self::assertIsArray($promos);
		self::assertIsArray($promos[0]);
		self::assertSame('fixed', $promos[0]['type']);
	}

	public function testAnOrderFromBeforeCommerce52LooksUpItsDiscount(): void
	{
		$order = $this->completedOrder();
		$couponDiscount = new Discount([
			'name' => 'Legacy coupon',
			'storeId' => $order->storeId,
			'requireCouponCode' => true,
			'percentDiscount' => -0.1,
		]);
		self::assertTrue(Commerce::getInstance()?->getDiscounts()->saveDiscount($couponDiscount, false), 'The test discount did not save.');

		$order->couponCode = 'LEGACY';
		$order->setAdjustments([
			$this->couponAdjustment(-3, [
				'discountUseId' => $couponDiscount->id,
				'percentDiscount' => -0.1,
				'baseDiscount' => 0,
				'perItemDiscount' => 0,
			]),
			$this->couponAdjustment(-1, [
				'discountUseId' => 999999999,
			]),
		]);

		self::assertSame([[
			'code' => 'LEGACY',
			'amount_discounted' => 3.0,
			'type' => 'percentage',
		]], Plugin::getInstance()->getOrders()->buildPayload($order)['promos'] ?? null);
	}

	public function testACouponCodeWithoutACouponDiscountSendsNoPromo(): void
	{
		$order = $this->completedOrder();
		$order->couponCode = 'EXPIRED';
		$order->setAdjustments([
			$this->couponAdjustment(-2, [
				'requireCouponCode' => false,
			]),
		]);

		self::assertSame([], Plugin::getInstance()->getOrders()->buildPayload($order)['promos'] ?? null);
	}

	public function testTheCampaignIsSentWhenItBelongsToTheAudience(): void
	{
		$order = $this->completedOrder();
		$campaignId = 'c' . bin2hex(random_bytes(4));
		$this->saveCampaign((int) $order->id, $campaignId);
		$this->respond('GET', "#/campaigns/{$campaignId}$#", 200, [
			'recipients' => [
				'list_id' => self::AUDIENCE_ID,
			],
		]);

		$payload = Plugin::getInstance()->getOrders()->buildPayload($order);

		self::assertSame($campaignId, $payload['campaign_id']);
		self::assertSame('https://shop.test/?mc_cid=' . $campaignId, $payload['landing_site']);
	}

	public function testARejectedCampaignLookupLeavesTheCampaignOut(): void
	{
		$order = $this->completedOrder();
		$campaignId = 'c' . bin2hex(random_bytes(4));
		$this->saveCampaign((int) $order->id, $campaignId);
		$this->respond('GET', "#/campaigns/{$campaignId}$#", 400);

		$payload = Plugin::getInstance()->getOrders()->buildPayload($order);

		self::assertArrayNotHasKey('campaign_id', $payload);
	}

	public function testABackfillSkipsAnOrderWhoseContactLookupIsRejected(): void
	{
		$order = $this->completedOrder();
		$this->respond('GET', '#/members/#', 400);

		Plugin::getInstance()->getOrders()->backfill($order, BackfillScope::AudienceContacts);
		self::assertSame([], $this->requestsTo('PUT', '#/orders/#'));
	}

	public function testACampaignFromAnotherAudienceIsLeftOut(): void
	{
		$order = $this->completedOrder();
		$campaignId = 'c' . bin2hex(random_bytes(4));
		$this->saveCampaign((int) $order->id, $campaignId);
		$this->respond('GET', "#/campaigns/{$campaignId}$#", 200, [
			'recipients' => [
				'list_id' => 'another-audience',
			],
		]);

		$payload = Plugin::getInstance()->getOrders()->buildPayload($order);
		Plugin::getInstance()->getOrders()->buildPayload($order);

		self::assertArrayNotHasKey('campaign_id', $payload);
		self::assertCount(1, $this->requestsTo('GET', "#/campaigns/{$campaignId}$#"), 'The campaign lookup was not cached.');
	}

	public function testTheOrderBackfillSkipsCustomersMissingFromTheAudience(): void
	{
		$order = $this->completedOrder();
		$this->respond('GET', '#/members/#', 404);

		Plugin::getInstance()->getOrders()->backfill($order, BackfillScope::AudienceContacts);
		self::assertSame([], $this->requestsTo('PUT', '#/orders/#'));
	}

	public function testTheOrderBackfillSendsPendingContacts(): void
	{
		$order = $this->completedOrder();
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'pending',
		]);

		Plugin::getInstance()->getOrders()->backfill($order, BackfillScope::AudienceContacts);
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
	}

	public function testTheOrderBackfillSkipsOrdersBeforeItsDate(): void
	{
		$order = $this->completedOrder();
		self::assertInstanceOf(DateTime::class, $order->dateOrdered);
		$orders = Plugin::getInstance()->getOrders();

		self::assertFalse($orders->backfillQuery((clone $order->dateOrdered)->modify('+1 day'))->id($order->id)->exists());
		self::assertTrue($orders->backfillQuery((clone $order->dateOrdered)->modify('-1 day'))->id($order->id)->exists());
	}

	public function testALiveSyncSendsAnOldOrder(): void
	{
		$order = $this->completedOrder();

		self::assertTrue(Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order));
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
	}

	public function testADeletedOrderIsRemovedFromMailchimp(): void
	{
		self::assertTrue(Plugin::getInstance()->getOrders()->sync(999999999, 'ABC1234'));
		self::assertCount(1, $this->requestsTo('DELETE', '#/orders/ABC1234$#'));
	}

	public function testSyncSendsTheOrderAndRemovesItsCart(): void
	{
		$order = $this->completedOrder();

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(1, $this->requestsTo('PUT', '#' . preg_quote($this->storePath('/orders/' . $order), '#') . '$#'));
		self::assertCount(1, $this->requestsTo('DELETE', '#' . preg_quote($this->storePath('/carts/' . $order->id), '#') . '$#'));
	}

	public function testARejectedOrderIsSkippedWithoutThrowing(): void
	{
		$order = $this->completedOrder();
		$this->respond('PUT', '#/orders/#', 400, [
			'detail' => 'Invalid email',
		]);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/' . $order->id . '$#'), 'The cart was not removed.');
	}

	public function testTheCustomerIsTaggedByUserGroup(): void
	{
		$order = $this->completedOrder();
		$customer = $order->getCustomer();
		$group = Craft::$app->getUserGroups()->getAllGroups()[0] ?? null;

		if (! $group instanceof UserGroup || ! $customer instanceof \craft\elements\User) {
			self::markTestSkipped('This site has no user groups or the order has no customer.');
		}

		Plugin::getInstance()->getSettings()->customerTagUserGroupUids = [(string) $group->uid];

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		$tagRequests = $this->requestsTo('POST', '#/members/' . md5(mb_strtolower((string) $order->getEmail())) . '/tags$#');
		self::assertCount(1, $tagRequests);
		self::assertSame([
			[
				'name' => $group->name,
				'status' => $customer->isInGroup($group) ? 'active' : 'inactive',
			],
		], $tagRequests[0]['body']['tags']);
	}

	public function testAnOrderRejectedForAMissingProductIsResentWithItsProducts(): void
	{
		$order = $this->completedOrder();
		$orderPath = '#/orders/' . preg_quote((string) $order, '#') . '$#';
		$this->respond('PUT', $orderPath, 400, [
			'detail' => 'A product with the provided ID does not exist in the account for this list.',
		]);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(2, $this->requestsTo('PUT', $orderPath));
		/** @var Variant $variant */
		$variant = $order->getLineItems()[0]->getPurchasable();
		self::assertCount(2, $this->requestsTo('PUT', '#/products/' . $variant->getProductId() . '$#'), 'The product was not resent.');
	}

	public function testRejectedTagsDoNotFailTheOrder(): void
	{
		$order = $this->completedOrder();
		$group = Craft::$app->getUserGroups()->getAllGroups()[0] ?? null;

		if (! $group instanceof UserGroup || ! $order->getCustomer() instanceof \craft\elements\User) {
			self::markTestSkipped('This site has no user groups or the order has no customer.');
		}

		Plugin::getInstance()->getSettings()->customerTagUserGroupUids = [(string) $group->uid];
		$this->respond('POST', '#/tags$#', 400, [
			'detail' => 'Invalid tag',
		]);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'), 'The order was resent after the tag rejection.');
	}

	public function testOrderEmailsSendANewPaidOrderAsPendingFirst(): void
	{
		$order = $this->completedOrder(isPaid: true);
		$order->dateOrdered = new \DateTime();
		Craft::$app->getElements()->saveElement($order, false);
		$this->respond('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#', 404);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		$puts = $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#');
		self::assertSame(['pending', 'paid'], array_column(array_column($puts, 'body'), 'financial_status'));
	}

	public function testOrderEmailsSkipAnOldOrderMailchimpHasNotSeen(): void
	{
		$order = $this->completedOrder(isPaid: true);
		$order->dateOrdered = new \DateTime('-2 days');
		Craft::$app->getElements()->saveElement($order, false);
		$this->respond('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#', 404);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
	}

	public function testTheNewOrderWindowSettingWidensOrderEmails(): void
	{
		Plugin::getInstance()->getSettings()->newOrderWindowHours = 72;
		$order = $this->completedOrder(isPaid: true);
		$order->dateOrdered = new \DateTime('-2 days');
		Craft::$app->getElements()->saveElement($order, false);
		$this->respond('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#', 404);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		$puts = $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#');
		self::assertSame(['pending', 'paid'], array_column(array_column($puts, 'body'), 'financial_status'));
		self::assertSame([], $this->requestsTo('PATCH', '#' . preg_quote($this->storePath(), '#') . '$#'));
	}

	public function testOrderEmailsSendAnExistingOrderOnce(): void
	{
		$order = $this->completedOrder(isPaid: true);
		$order->dateOrdered = new \DateTime();
		Craft::$app->getElements()->saveElement($order, false);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);

		self::assertCount(1, $this->requestsTo('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
	}

	public function testABackfillSendsNoOrderEmails(): void
	{
		$this->respond('GET', '#/orders/[^/]+$#', 404);

		Plugin::getInstance()->getOrders()->backfill($this->completedOrder(), BackfillScope::All);

		self::assertSame([], $this->requestsTo('GET', '#/orders/[^/]+$#'));
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/[^/]+$#'), 'The backfill sent a pending copy first.');
	}

	public function testTheCampaignIsLeftOutWithCampaignTrackingOff(): void
	{
		$order = $this->completedOrder();
		$this->saveCampaign((int) $order->id, 'a1b2c3d4e5');
		Plugin::getInstance()->getSettings()->trackCampaigns = false;

		self::assertArrayNotHasKey('campaign_id', Plugin::getInstance()->getOrders()->buildPayload($order));
	}

	public function testOrderStatusesFromAnotherStoreAreRefused(): void
	{
		$settings = Plugin::getInstance()->getSettings();
		$settings->shippedOrderStatusUids = ['not-a-status-in-this-store'];

		self::assertFalse($settings->validate(['shippedOrderStatusUids']));

		$settings->shippedOrderStatusUids = [(string) $this->completedOrder()->getOrderStatus()?->uid];

		self::assertTrue($settings->validate(['shippedOrderStatusUids']));
	}

	public function testASlashInTheReferenceIsSentAsADivisionSlash(): void
	{
		$order = $this->completedOrder();
		$order->reference = 'ORD/2026/1';

		self::assertSame("ORD\u{2215}2026\u{2215}1", Plugin::getInstance()->getOrders()->mailchimpId($order));
	}

	public function testAChangedReferenceMovesTheMailchimpOrderWithoutEmails(): void
	{
		$order = $this->completedOrder(isPaid: true);

		self::assertTrue(Plugin::getInstance()->getOrders()->sync((int) $order->id, 'OLD-REFERENCE'));

		self::assertCount(1, $this->requestsTo('DELETE', '#/orders/OLD-REFERENCE$#'));
		self::assertSame([], $this->requestsTo('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#'), 'The move checked for a new order.');
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/' . preg_quote((string) $order, '#') . '$#'));
	}

	public function testTheSavedMailchimpIdIsReadBeforeTheSave(): void
	{
		$order = $this->completedOrder();
		$savedReference = (string) $order;
		$order->reference = 'EDITED-1';

		self::assertSame($savedReference, Plugin::getInstance()->getOrders()->savedMailchimpId($order));
	}

	public function testALockedOrderSyncIsRetriedAndABackfillSkipsIt(): void
	{
		$order = $this->completedOrder();
		$mutex = Craft::$app->getMutex();
		$lockName = 'mailchimp-connect:sync-order:' . $order->id;
		self::assertTrue($mutex->acquire($lockName));

		try {
			Plugin::getInstance()->getOrders()->backfill($order, BackfillScope::All);
			self::assertSame([], $this->requestsTo('PUT', '#/orders/#'));

			$this->expectException(MutexException::class);
			Plugin::getInstance()->getOrders()->sync((int) $order->id, (string) $order);
		} finally {
			$mutex->release($lockName);
		}
	}

	public function testASyncAfterTwoMovesDeletesBothOldReferences(): void
	{
		$order = $this->completedOrder();
		$firstMailchimpId = Plugin::getInstance()->getOrders()->mailchimpId($order);

		foreach (['MIDDLE-REFERENCE', 'FINAL-REFERENCE'] as $reference) {
			$order->reference = $reference;
			Craft::$app->getElements()->saveElement($order, false);
		}

		Plugin::getInstance()->getOrders()->sync((int) $order->id, 'FINAL-REFERENCE');

		self::assertCount(1, $this->requestsTo('DELETE', '#/orders/' . preg_quote(rawurlencode($firstMailchimpId), '#') . '$#'));
		self::assertCount(1, $this->requestsTo('DELETE', '#/orders/MIDDLE-REFERENCE$#'));
	}

	public function testAMovePausesAutomationsWhileItSendsTheOrder(): void
	{
		$order = $this->completedOrder();
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE');

		self::assertSame(['pause', 'send', 'resume'], $this->moveSteps());
	}

	public function testAMoveResumesAutomationsWhenTheSendFails(): void
	{
		$order = $this->completedOrder();
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);
		$this->respond('PUT', '#/orders/MOVED-REFERENCE$#', 500);

		try {
			Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE');
			self::fail('The send should throw.');
		} catch (ServerException) {
			self::assertSame(['pause', 'send', 'resume'], $this->moveSteps());
		}
	}

	public function testAMoveDuringABackfillLeavesAutomationsPaused(): void
	{
		$order = $this->completedOrder();
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'is_syncing' => true,
		]);
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE');

		self::assertSame([], $this->requestsTo('PATCH', '#' . preg_quote($this->storePath(), '#') . '$#'));
		self::assertCount(1, $this->requestsTo('PUT', '#/orders/MOVED-REFERENCE$#'));
	}

	public function testAMoveIsRefusedWhileAnotherSyncHoldsThePauseLock(): void
	{
		$order = $this->completedOrder();
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);
		$mutex = Craft::$app->getMutex();
		self::assertTrue($mutex->acquire('mailchimp-connect:syncing-flag'));

		try {
			$this->expectException(MutexException::class);
			Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE', lockTimeout: 0);
		} finally {
			$mutex->release('mailchimp-connect:syncing-flag');
		}
	}

	public function testAMoveResumesThePauseAFailedResumeLeft(): void
	{
		Plugin::getInstance()->getCache()->set('mailchimp-connect:send-pause', true);
		$this->respond('GET', '#' . preg_quote($this->storePath(), '#') . '$#', 200, [
			'is_syncing' => true,
		]);
		$order = $this->completedOrder();
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);

		Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE');

		self::assertSame(['pause', 'send', 'resume'], $this->moveSteps());
		self::assertFalse(Plugin::getInstance()->getCache()->get('mailchimp-connect:send-pause'));
	}

	public function testABackfillStartClearsTheMarkAFailedMoveLeft(): void
	{
		$order = $this->completedOrder();
		$order->reference = 'MOVED-REFERENCE';
		Craft::$app->getElements()->saveElement($order, false);
		$this->respond('PATCH', '#' . preg_quote($this->storePath(), '#') . '$#', 503);

		try {
			Plugin::getInstance()->getOrders()->sync((int) $order->id, 'MOVED-REFERENCE');
			self::fail('The pause should throw.');
		} catch (ServerException) {
		}

		self::assertTrue(Plugin::getInstance()->getCache()->get('mailchimp-connect:send-pause'));

		$this->respond('PATCH', '#' . preg_quote($this->storePath(), '#') . '$#', 200);
		self::assertTrue(Plugin::getInstance()->getStore()->startOrderSync(null, BackfillScope::All));
		self::assertFalse(Plugin::getInstance()->getCache()->get('mailchimp-connect:send-pause'));
	}

	/**
	 * @return list<string>
	 */
	private function moveSteps(): array
	{
		$steps = [];

		foreach ($this->requests as $request) {
			if ($request['method'] === 'PATCH' && $request['path'] === $this->storePath()) {
				$steps[] = $request['body']['is_syncing'] === true ? 'pause' : 'resume';
			} elseif ($request['method'] === 'PUT' && str_ends_with((string) $request['path'], '/orders/MOVED-REFERENCE')) {
				$steps[] = 'send';
			}
		}

		return $steps;
	}

	private function saveCampaign(int $orderId, string $campaignId): void
	{
		$orderCampaign = new OrderCampaign([
			'orderId' => $orderId,
			'campaignId' => $campaignId,
			'landingSite' => 'https://shop.test/?mc_cid=' . $campaignId,
		]);
		$orderCampaign->save(false);
	}

	/**
	 * @param array<string, mixed> $sourceSnapshot
	 */
	private function couponAdjustment(float $amount, array $sourceSnapshot): OrderAdjustment
	{
		return new OrderAdjustment([
			'type' => 'discount',
			'name' => 'Coupon',
			'amount' => $amount,
			'sourceSnapshot' => $sourceSnapshot,
		]);
	}
}
