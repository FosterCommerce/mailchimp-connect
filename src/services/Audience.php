<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;

/**
 * Mailchimp audience service.
 *
 * @since 1.0.0
 */
class Audience extends Component
{
	/**
	 * Subscribe an email to the audience, as pending when the audience uses double opt-in.
	 *
	 * @return bool Whether the contact is subscribed or pending.
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function subscribe(string $email): bool
	{
		$currentStatus = $this->getMember($email)['status'] ?? '';

		if ($currentStatus === 'subscribed') {
			return true;
		}

		$doubleOptIn = $this->isDoubleOptIn();

		// Skip a contact who isn’t new or transactional, since any visitor can post an email
		if (! $doubleOptIn && ! in_array($currentStatus, ['', 'transactional'], true)) {
			Craft::warning("Skipped a newsletter subscription for a contact with status {$currentStatus}, since the audience doesn’t use double opt-in.", 'mailchimp-connect');

			return false;
		}

		$status = $doubleOptIn ? 'pending' : 'subscribed';

		try {
			// Skip merge field validation, since the audience can require fields a signup doesn’t collect
			$api = Plugin::getInstance()->getApi();
			$api->put($api->memberPath($email) . '?skip_merge_validation=true', [
				'email_address' => $email,
				'status_if_new' => $status,
				'status' => $status,
			]);
		} catch (RejectedException $rejectedException) {
			Craft::warning("Mailchimp rejected a newsletter subscription: {$rejectedException->getMessage()}", 'mailchimp-connect');

			return false;
		}

		return true;
	}

	/**
	 * The audience member for an email, or null when it isn’t in the audience.
	 *
	 * @return array{status: string, webId: int}|null
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function getMember(string $email, ?float $timeout = null): ?array
	{
		$api = Plugin::getInstance()->getApi();
		$member = $api->get($api->memberPath($email), [
			'fields' => 'status,web_id',
		], $timeout);

		if ($member === null) {
			return null;
		}

		return [
			'status' => is_string($member['status'] ?? null) ? $member['status'] : '',
			'webId' => is_int($member['web_id'] ?? null) ? $member['web_id'] : 0,
		];
	}

	/**
	 * Whether the audience uses double opt-in, which the plugin’s API signups apply themselves.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	private function isDoubleOptIn(): bool
	{
		$api = Plugin::getInstance()->getApi();

		return ($api->get('lists/' . rawurlencode(Plugin::getInstance()->getSettings()->getAudienceId()), [
			'fields' => 'double_optin',
		])['double_optin'] ?? false) === true;
	}
}
