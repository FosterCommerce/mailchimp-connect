<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\commerce\elements\Order;
use craft\helpers\Db;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Sends Commerce carts to the Mailchimp store for abandoned cart emails.
 *
 * @since 1.0.0
 */
class Carts extends Component
{
	/**
	 * The cart’s Mailchimp payload.
	 *
	 * @return array<string, mixed>
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function buildPayload(Order $cart): array
	{
		$orders = Plugin::getInstance()->getOrders();

		return array_filter([
			'id' => (string) $cart->id,
			'customer' => $orders->buildCustomerPayload($cart),
			'campaign_id' => Plugin::getInstance()->getAttribution()->buildCampaignPayload($cart)['campaign_id'] ?? null,
			'checkout_url' => $cart->getLoadCartUrl(),
			'currency_code' => (string) $cart->currency,
			'order_total' => $cart->getTotalPrice(),
			'tax_total' => $cart->getTotalTax(),
			'lines' => $orders->buildLinesPayload($cart),
		], static fn (mixed $value): bool => $value !== null);
	}

	/**
	 * Upsert the cart, or delete it from Mailchimp when it no longer qualifies.
	 *
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function sync(int $orderId): void
	{
		$cart = Order::find()->id($orderId)->status(null)->one();

		try {
			if (! $cart instanceof Order || ! $this->isSyncable($cart)) {
				$this->delete($orderId);

				return;
			}

			$api = Plugin::getInstance()->getApi();
			$payload = $this->buildPayload($cart);

			if ($api->patch($api->storePath('/carts/' . $orderId), $payload) === null) {
				$api->post($api->storePath('/carts'), $payload);
			}
		} catch (RejectedException $rejectedException) {
			// Skip the cart, since a resend gets the same 400
			Craft::warning("Mailchimp rejected cart {$orderId}: {$rejectedException->getMessage()}", 'mailchimp-connect');
		}
	}

	/**
	 * Delete the order’s cart and the customer’s other carts, so a purchase stops their abandoned cart emails.
	 *
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	public function deleteForCustomer(Order $order): void
	{
		$cartIds = Order::find()
			->isCompleted(false)
			->email(Db::escapeParam((string) $order->getEmail()))
			->storeId($order->storeId)
			->status(null)
			->ids();

		foreach ([$order->id, ...$cartIds] as $cartId) {
			$this->delete((int) $cartId);
		}
	}

	/**
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	private function delete(int $orderId): void
	{
		$api = Plugin::getInstance()->getApi();
		$api->delete($api->storePath('/carts/' . $orderId));
	}

	/**
	 * @throws InvalidConfigException
	 */
	private function isSyncable(Order $cart): bool
	{
		return Plugin::getInstance()->getSettings()->syncCarts
			&& ! $cart->isCompleted
			&& $cart->storeId === Plugin::getInstance()->getStore()->getCommerceStore()->id
			&& (string) $cart->getEmail() !== ''
			&& $cart->getLineItems() !== [];
	}
}
