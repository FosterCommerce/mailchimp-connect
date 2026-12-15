<?php

namespace fostercommerce\mailchimpconnect\tests\Support;

use Craft;
use craft\helpers\Json;
use fostercommerce\mailchimpconnect\models\Settings;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\RequestInterface;
use yii\caching\ArrayCache;
use yii\db\Transaction;
use yii\queue\sync\Queue as SyncQueue;

/**
 * Base for tests with a fake Mailchimp handler. Database writes are rolled back.
 */
abstract class TestCase extends BaseTestCase
{
	protected const string AUDIENCE_ID = 'test-audience';

	/**
	 * Requests the code sent, oldest first.
	 *
	 * @var list<array{method: string, path: string, body: array<string, mixed>}>
	 */
	protected array $requests = [];

	/**
	 * Responses by `METHOD path-regex`. Unmatched requests get 200 with an empty object.
	 *
	 * @var array<string, Response>
	 */
	private array $responses = [];

	private ?Settings $originalSettings = null;

	private ?Transaction $transaction = null;

	#[\Override]
	protected function setUp(): void
	{
		parent::setUp();

		$plugin = Plugin::getInstance();
		$this->originalSettings = clone $plugin->getSettings();

		$settings = $plugin->getSettings();
		$settings->apiKey = 'test-key-us1';
		$settings->audienceId = self::AUDIENCE_ID;
		$settings->storeId = 'test-store';
		$settings->syncCarts = true;
		$settings->productImageFieldUid = null;
		$settings->customerTagUserGroupUids = [];
		$settings->shippedOrderStatusUids = [];
		$settings->cancelledOrderStatusUids = [];
		$settings->newOrderWindowHours = 24;

		// Keep jobs and cache entries in memory, since the rollback runs pushOnce callbacks
		Craft::$app->set('queue', SyncQueue::class);
		Craft::$app->set('cache', ArrayCache::class);

		$plugin->getApi()->client = new Client([
			'handler' => HandlerStack::create(fn (RequestInterface $request): \GuzzleHttp\Promise\PromiseInterface => $this->handle($request)),
			'base_uri' => 'https://us1.api.mailchimp.com/3.0/',
		]);

		$this->transaction = Craft::$app->getDb()->beginTransaction();
	}

	#[\Override]
	protected function tearDown(): void
	{
		$this->transaction?->rollBack();
		$this->transaction = null;

		$plugin = Plugin::getInstance();
		$plugin->getApi()->client = null;

		if ($this->originalSettings instanceof Settings) {
			$plugin->getSettings()->setAttributes($this->originalSettings->getAttributes(), false);
		}

		parent::tearDown();
	}

	/**
	 * Answer requests matching `METHOD path-regex` with a status and JSON body.
	 *
	 * @param array<string, mixed> $body
	 */
	protected function respond(string $method, string $pathPattern, int $status, array $body = []): void
	{
		$this->responses[$method . ' ' . $pathPattern] = new Response($status, [
			'Content-Type' => 'application/json',
		], Json::encode($body === [] ? new \stdClass() : $body));
	}

	/**
	 * @return list<array{method: string, path: string, body: array<string, mixed>}>
	 */
	protected function requestsTo(string $method, string $pathPattern): array
	{
		return array_values(array_filter(
			$this->requests,
			static fn (array $request): bool => $request['method'] === $method && preg_match($pathPattern, $request['path']) === 1,
		));
	}

	protected function storePath(string $resourcePath = ''): string
	{
		return '/3.0/ecommerce/stores/' . Plugin::getInstance()->getSettings()->storeId . $resourcePath;
	}

	private function handle(RequestInterface $request): \GuzzleHttp\Promise\PromiseInterface
	{
		$body = (string) $request->getBody();
		/** @var array<string, mixed> $decodedBody */
		$decodedBody = $body === '' ? [] : Json::decode($body);

		$this->requests[] = [
			'method' => $request->getMethod(),
			'path' => $request->getUri()->getPath(),
			'body' => $decodedBody,
		];

		foreach ($this->responses as $key => $response) {
			[$method, $pathPattern] = explode(' ', $key, 2);

			if ($method === $request->getMethod() && preg_match($pathPattern, $request->getUri()->getPath()) === 1) {
				return \GuzzleHttp\Promise\Create::promiseFor($response);
			}
		}

		return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [
			'Content-Type' => 'application/json',
		], '{}'));
	}
}
