<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use craft\commerce\elements\Product;
use craft\elements\User;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\records\OrderCampaign;
use fostercommerce\mailchimpconnect\tests\Support\CommerceTestCase;

final class EditScreensTest extends CommerceTestCase
{
	public function testAContactLinksToTheirMailchimpProfile(): void
	{
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'transactional',
			'web_id' => 42,
		]);

		self::assertSame(
			'<a href="https://us1.admin.mailchimp.com/lists/members/view?id=42" rel="noopener" target="_blank">Transactional</a>',
			Plugin::getInstance()->getEditScreens()->memberHtml('reader@fostercommerce.com'),
		);
	}

	public function testAContactOutsideTheAudienceSaysSo(): void
	{
		$this->respond('GET', '#/members/#', 404);

		self::assertSame('Not in the audience', Plugin::getInstance()->getEditScreens()->memberHtml('reader@fostercommerce.com'));
	}

	public function testAnUnreachableApiLeavesThePageWorking(): void
	{
		$this->respond('GET', '#/members/#', 503);

		self::assertSame('Couldn’t load from Mailchimp', Plugin::getInstance()->getEditScreens()->memberHtml('reader@fostercommerce.com'));
	}

	public function testAFailedLookupSkipsLookupsOnTheNextPage(): void
	{
		$this->respond('GET', '#/members/#', 503);
		Plugin::getInstance()->getEditScreens()->memberHtml('reader@fostercommerce.com');
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'subscribed',
			'web_id' => 42,
		]);

		self::assertSame('Couldn’t load from Mailchimp', Plugin::getInstance()->getEditScreens()->memberHtml('reader@fostercommerce.com'));
		self::assertCount(1, $this->requestsTo('GET', '#/members/#'));
	}

	public function testAnOrderShowsWhetherItWasSentAndItsCampaign(): void
	{
		$order = $this->completedOrder();
		(new OrderCampaign([
			'orderId' => $order->id,
			'campaignId' => 'a1b2c3d4e5',
		]))->save(false);
		$this->respond('GET', '#/orders/' . preg_quote((string) $order, '#') . '$#', 404);
		$this->respond('GET', '#/campaigns/a1b2c3d4e5$#', 200, [
			'web_id' => 77,
			'settings' => [
				'title' => 'Spring <Sale>',
			],
		]);

		$html = Plugin::getInstance()->getEditScreens()->orderHtml($order);

		self::assertMatchesRegularExpression('#<dt class="heading">Sent to Mailchimp</dt>\s*<dd class="value">No</dd>#', $html);
		self::assertStringContainsString('<a href="https://us1.admin.mailchimp.com/reports/summary?id=77" rel="noopener" target="_blank">Spring &lt;Sale&gt;</a>', $html);
	}

	public function testAnOrderLeavesOutTheSentRowWithoutTheStoreSync(): void
	{
		$order = $this->completedOrder();
		Plugin::getInstance()->getSettings()->storeId = '';
		$this->respond('GET', '#/members/#', 404);

		$html = Plugin::getInstance()->getEditScreens()->orderHtml($order);

		self::assertStringNotContainsString('Sent to Mailchimp', $html);
		self::assertSame([], $this->requestsTo('GET', '#/ecommerce/#'));
	}

	public function testTheSyncMenuItemNeedsTheStoreSync(): void
	{
		$product = Product::find()->one();
		self::assertInstanceOf(Product::class, $product);
		Plugin::getInstance()->getSettings()->storeId = '';

		self::assertNull(Plugin::getInstance()->getEditScreens()->syncMenuItem($product));
	}

	public function testTheSyncMenuItemNeedsPermissionToEdit(): void
	{
		$product = Product::find()->one();
		self::assertInstanceOf(Product::class, $product);
		\Craft::$app->getUser()->setIdentity(null);

		self::assertNull(Plugin::getInstance()->getEditScreens()->syncMenuItem($product));
	}

	public function testTheOrderSyncButtonNeedsPermissionToEdit(): void
	{
		$order = $this->completedOrder();
		\Craft::$app->getUser()->setIdentity(null);

		self::assertStringNotContainsString('mailchimp-connect-sync', Plugin::getInstance()->getEditScreens()->orderHtml($order));
	}

	public function testTheSyncMenuItemOnADraftSyncsTheSavedProduct(): void
	{
		$product = Product::find()->one();
		self::assertInstanceOf(Product::class, $product);
		$admin = User::find()->admin()->one();
		self::assertInstanceOf(User::class, $admin);
		\Craft::$app->getUser()->setIdentity($admin);
		$draft = \Craft::$app->getDrafts()->createDraft($product, (int) $admin->id, provisional: true);

		try {
			self::assertSame($product->id, Plugin::getInstance()->getEditScreens()->syncMenuItem($draft)['params']['elementId'] ?? null);
		} finally {
			\Craft::$app->getElements()->deleteElement($draft, true);
		}
	}

	public function testTheSyncMenuItemOnADraftNeedsPermissionToSaveTheProduct(): void
	{
		$product = Product::find()->one();
		self::assertInstanceOf(Product::class, $product);
		$viewer = User::find()->admin(false)->one();
		self::assertInstanceOf(User::class, $viewer);
		$permissions = \Craft::$app->getUserPermissions();
		$originalPermissions = $permissions->getPermissionsByUserId((int) $viewer->id);
		$permissions->saveUserPermissions((int) $viewer->id, ['accessCp', 'commerce-viewProductType:' . $product->getType()->uid]);
		\Craft::$app->getUser()->setIdentity($viewer);
		$draft = \Craft::$app->getDrafts()->createDraft($product, (int) $viewer->id, provisional: true);

		try {
			self::assertNull(Plugin::getInstance()->getEditScreens()->syncMenuItem($draft));
		} finally {
			\Craft::$app->getElements()->deleteElement($draft, true);
			$permissions->saveUserPermissions((int) $viewer->id, $originalPermissions);
		}
	}

	public function testAnOrderWithoutACampaignLeavesTheRowOut(): void
	{
		$order = $this->completedOrder();

		self::assertStringNotContainsString('Mailchimp campaign', Plugin::getInstance()->getEditScreens()->orderHtml($order));
	}

	public function testACampaignIdNamingAPhpFunctionIsShownAsText(): void
	{
		$order = $this->completedOrder();
		(new OrderCampaign([
			'orderId' => $order->id,
			'campaignId' => 'time',
		]))->save(false);
		$this->respond('GET', '#/campaigns/time$#', 404);

		self::assertStringContainsString('>time<', Plugin::getInstance()->getEditScreens()->orderHtml($order));
	}
}
