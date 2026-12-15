<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use Craft;
use craft\elements\User;
use craft\models\UserGroup;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\tests\Support\CommerceTestCase;

final class CustomersTest extends CommerceTestCase
{
	public function testTheCustomerBackfillSendsUsersAsTransactionalCustomers(): void
	{
		$user = $this->nonAdminUser();

		Plugin::getInstance()->getCustomers()->syncUser($user, false, BackfillScope::All);

		$puts = $this->requestsTo('PUT', '#/customers/' . md5(mb_strtolower((string) $user->email)) . '$#');
		self::assertCount(1, $puts);
		self::assertSame($user->email, $puts[0]['body']['email_address']);
		self::assertFalse($puts[0]['body']['opt_in_status']);
	}

	public function testATagsOnlyBackfillSendsNoCustomers(): void
	{
		$user = $this->nonAdminUser();
		$group = $this->userGroup();
		Plugin::getInstance()->getSettings()->customerTagUserGroupUids = [(string) $group->uid];

		Plugin::getInstance()->getCustomers()->syncUser($user, true, BackfillScope::All);

		self::assertSame([], $this->requestsTo('PUT', '#/customers/#'));
		self::assertCount(1, $this->requestsTo('POST', '#/members/' . md5(mb_strtolower((string) $user->email)) . '/tags$#'));
	}

	public function testAUserOutsideTheAudienceIsSkippedForTags(): void
	{
		$user = $this->nonAdminUser();
		$group = $this->userGroup();
		Plugin::getInstance()->getSettings()->customerTagUserGroupUids = [(string) $group->uid];
		$this->respond('POST', '#/tags$#', 404);

		Plugin::getInstance()->getCustomers()->tag($user, (string) $user->email);

		self::assertCount(1, $this->requestsTo('POST', '#/tags$#'));
	}

	public function testTheCustomerBackfillSkipsUnsubscribedContacts(): void
	{
		$user = $this->nonAdminUser();
		$this->respond('GET', '#/members/#', 200, [
			'status' => 'unsubscribed',
		]);

		Plugin::getInstance()->getCustomers()->syncUser($user, false, BackfillScope::AudienceContacts);

		self::assertSame([], $this->requestsTo('PUT', '#/customers/#'));
	}

	public function testTheCustomerBackfillLeavesOutBlankNames(): void
	{
		$user = $this->nonAdminUser();
		$user->firstName = null;
		$user->lastName = '';
		Craft::$app->getElements()->saveElement($user, false);

		Plugin::getInstance()->getCustomers()->syncUser($user, false, BackfillScope::All);

		$puts = $this->requestsTo('PUT', '#/customers/#');
		self::assertCount(1, $puts);
		self::assertArrayNotHasKey('first_name', $puts[0]['body']);
		self::assertArrayNotHasKey('last_name', $puts[0]['body']);
	}

	private function nonAdminUser(): User
	{
		$user = User::find()->admin(false)->status(null)->email(['not', ''])->one();

		if (! $user instanceof User) {
			self::markTestSkipped('This site has no non-admin users.');
		}

		return $user;
	}

	private function userGroup(): UserGroup
	{
		$group = Craft::$app->getUserGroups()->getAllGroups()[0] ?? null;

		if (! $group instanceof UserGroup) {
			self::markTestSkipped('This site has no user groups.');
		}

		return $group;
	}
}
