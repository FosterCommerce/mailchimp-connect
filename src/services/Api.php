<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;

/**
 * Mailchimp Marketing API client.
 *
 * @since 1.0.0
 */
class Api extends Component
{
	// Seconds a lookup for a page waits, so a slow API doesn’t stall the page
	public const float LOOKUP_TIMEOUT = 5;

	/**
	 * @var Client|null Guzzle client. Built from the settings when null.
	 */
	public ?Client $client = null;

	/**
	 * Get a resource, or null when it’s missing.
	 *
	 * @param array<string, scalar> $query
	 * @param float|null $timeout Seconds, replacing the client’s 30.
	 * @return array<string, mixed>|null
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function get(string $path, array $query = [], ?float $timeout = null): ?array
	{
		return $this->send('GET', $path, array_filter([
			'query' => $query,
			'timeout' => $timeout,
		], static fn ($option): bool => $option !== null), allowMissing: true);
	}

	/**
	 * Create or replace a resource.
	 *
	 * @param array<string, mixed> $body
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function put(string $path, array $body): void
	{
		$this->send('PUT', $path, [
			'json' => $body,
		]);
	}

	/**
	 * Create a resource.
	 *
	 * @param array<string, mixed> $body
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function post(string $path, array $body): void
	{
		$this->send('POST', $path, [
			'json' => $body,
		]);
	}

	/**
	 * Update a resource, or return null when it’s missing.
	 *
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|null
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function patch(string $path, array $body): ?array
	{
		return $this->send('PATCH', $path, [
			'json' => $body,
		], allowMissing: true);
	}

	/**
	 * Delete a resource. A resource that’s already gone counts as deleted.
	 *
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	public function delete(string $path): void
	{
		$this->send('DELETE', $path, [], allowMissing: true);
	}

	/**
	 * Path of the configured store, or of a resource in it.
	 */
	public function storePath(string $resourcePath = ''): string
	{
		return 'ecommerce/stores/' . rawurlencode(Plugin::getInstance()->getSettings()->getStoreId()) . $resourcePath;
	}

	/**
	 * Path of an audience member.
	 */
	public function memberPath(string $email): string
	{
		return 'lists/' . rawurlencode(Plugin::getInstance()->getSettings()->getAudienceId()) . '/members/' . $this->subscriberHash($email);
	}

	/**
	 * MD5 of the trimmed, lowercased email, for audience member and store customer IDs.
	 */
	public function subscriberHash(string $email): string
	{
		return md5(mb_strtolower(trim($email)));
	}

	/**
	 * Mailchimp web app URL for the account the API key belongs to.
	 *
	 * @param array<string, scalar> $query
	 */
	public function adminUrl(string $path, array $query = []): string
	{
		return UrlHelper::urlWithParams("https://{$this->getDataCenter()}.admin.mailchimp.com/{$path}", $query);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>|null
	 * @throws RejectedException
	 * @throws GuzzleException
	 */
	private function send(string $method, string $path, array $options, bool $allowMissing = false): ?array
	{
		try {
			$response = $this->getClient()->request($method, $path, $options);
		} catch (ClientException $clientException) {
			$statusCode = $clientException->getResponse()->getStatusCode();

			if ($statusCode === 404 && $allowMissing) {
				return null;
			}

			if ($statusCode === 400) {
				throw new RejectedException($this->describeError((string) $clientException->getResponse()->getBody()), 0, $clientException);
			}

			throw $clientException;
		}

		$body = (string) $response->getBody();

		if ($body === '') {
			return null;
		}

		/** @var array<string, mixed> $decoded */
		$decoded = Json::decode($body);

		return $decoded;
	}

	/**
	 * Mailchimp’s detail line, each field error and the request ID, for logs.
	 */
	private function describeError(string $responseBody): string
	{
		$error = Json::decodeIfJson($responseBody);

		if (! is_array($error)) {
			return $responseBody;
		}

		$messages = [is_string($error['detail'] ?? null) ? $error['detail'] : 'Bad request'];

		foreach (is_array($error['errors'] ?? null) ? $error['errors'] : [] as $fieldError) {
			if (is_array($fieldError)) {
				$messages[] = sprintf('%s: %s', is_string($fieldError['field'] ?? null) ? $fieldError['field'] : '', is_string($fieldError['message'] ?? null) ? $fieldError['message'] : '');
			}
		}

		// Add the request ID, which Mailchimp support can trace
		if (is_string($error['instance'] ?? null)) {
			$messages[] = "(Mailchimp request {$error['instance']})";
		}

		return implode(' ', $messages);
	}

	private function getClient(): Client
	{
		return $this->client ??= Craft::createGuzzleClient([
			'base_uri' => "https://{$this->getDataCenter()}.api.mailchimp.com/3.0/",
			'auth' => ['mailchimp-connect', Plugin::getInstance()->getSettings()->getApiKey()],
			'timeout' => 30,
		]);
	}

	private function getDataCenter(): string
	{
		$apiKey = Plugin::getInstance()->getSettings()->getApiKey();

		return substr($apiKey, (int) strrpos($apiKey, '-') + 1);
	}
}
