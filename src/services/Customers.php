<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\elements\db\UserQuery;
use craft\elements\User;
use craft\models\UserGroup;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;

/**
 * Sends Craft users to the Mailchimp store as customers, with their user group tags.
 *
 * @since 1.0.0
 */
class Customers extends Component
{
	/**
	 * Whether the backfills send this email’s orders and account.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function isInBackfillScope(string $email, BackfillScope $backfillScope): bool
	{
		if ($backfillScope === BackfillScope::All) {
			return true;
		}

		$status = Plugin::getInstance()->getAudience()->getMember($email)['status'] ?? null;

		return in_array($status, ['subscribed', 'pending', 'transactional'], true);
	}

	/**
	 * Users the customer backfill sends, in ID order.
	 *
	 * @return UserQuery<int, User>
	 */
	public function backfillQuery(): UserQuery
	{
		return User::find()
			->status(null)
			->admin(false)
			->orderBy([
				'elements.id' => SORT_ASC,
			]);
	}

	/**
	 * Upsert the user as a customer with their tags, or only their tags.
	 *
	 * @return bool Whether Mailchimp accepted the customer and tags.
	 * @throws GuzzleException
	 */
	public function syncUser(User $user, bool $tagsOnly = false, BackfillScope $backfillScope = BackfillScope::All): bool
	{
		$api = Plugin::getInstance()->getApi();
		$email = (string) $user->email;

		try {
			if (! $tagsOnly && $this->isInBackfillScope($email, $backfillScope)) {
				$customerId = $api->subscriberHash($email);
				// Leave out blank names, which would replace names sent with the customer’s orders
				$api->put($api->storePath('/customers/' . $customerId), array_filter([
					'id' => $customerId,
					'email_address' => $email,
					'opt_in_status' => false,
					'first_name' => $user->firstName,
					'last_name' => $user->lastName,
				], static fn (mixed $value): bool => $value !== null && $value !== ''));
			}

			$this->tag($user, $email);
		} catch (RejectedException $rejectedException) {
			// Skip the user, since a resend gets the same 400 and would stop the backfill
			Craft::warning("Mailchimp rejected user {$user->id}: {$rejectedException->getMessage()}", 'mailchimp-connect');

			return false;
		}

		return true;
	}

	/**
	 * Set the contact’s tag for each configured user group by membership.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function tag(User $user, string $email): void
	{
		$tags = [];
		foreach (Plugin::getInstance()->getSettings()->customerTagUserGroupUids as $groupUid) {
			$group = Craft::$app->getUserGroups()->getGroupByUid($groupUid);

			if ($group instanceof UserGroup) {
				$tags[] = [
					'name' => $group->name,
					'status' => $user->isInGroup($group) ? 'active' : 'inactive',
				];
			}
		}

		if ($tags === []) {
			return;
		}

		$api = Plugin::getInstance()->getApi();

		try {
			$api->post($api->memberPath($email) . '/tags', [
				'tags' => $tags,
			]);
		} catch (ClientException $clientException) {
			// Skip users who aren’t in the audience, since a tag needs a contact
			if ($clientException->getResponse()->getStatusCode() !== 404) {
				throw $clientException;
			}
		}
	}
}
