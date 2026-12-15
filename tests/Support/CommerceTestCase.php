<?php

namespace fostercommerce\mailchimpconnect\tests\Support;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\enums\LineItemType;
use craft\commerce\Plugin as Commerce;
use fostercommerce\mailchimpconnect\Plugin;

/**
 * Base for tests that read the site’s Commerce orders and variants.
 */
abstract class CommerceTestCase extends TestCase
{
	/**
	 * A completed order in the synced store whose line items are all variants, optionally paid in full.
	 */
	protected function completedOrder(bool $isPaid = false): Order
	{
		$orders = Order::find()
			->isCompleted()
			->isPaid($isPaid ?: null)
			->storeId(Plugin::getInstance()->getStore()->getCommerceStore()->id)
			->email(['not', '*@example.com'])
			->orderBy([
				'elements.id' => SORT_DESC,
			])
			->limit(50)
			->all();

		foreach ($orders as $order) {
			$lineItems = $order->getLineItems();

			if ($lineItems !== [] && array_filter($lineItems, static fn ($lineItem): bool => $lineItem->type === LineItemType::Custom || ! $lineItem->getPurchasable() instanceof Variant) === []) {
				return $order;
			}
		}

		self::markTestSkipped('This site has no completed order made only of variants.');
	}

	/**
	 * A saved cart with one line item for an available variant.
	 */
	protected function savedCart(string $email = 'cart-test@fostercommerce.com'): Order
	{
		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$variant = Variant::find()->siteId(Plugin::getInstance()->getStore()->getSite()->id)->one();

		if (! $variant instanceof Variant) {
			self::markTestSkipped('This site has no variants.');
		}

		$cart = new Order([
			'number' => $commerce->getCarts()->generateCartNumber(),
			'storeId' => Plugin::getInstance()->getStore()->getCommerceStore()->id,
		]);
		$cart->setCustomer(Craft::$app->getUsers()->ensureUserByEmail($email));
		$cart->addLineItem($commerce->getLineItems()->create($cart, [
			'purchasableId' => $variant->id,
			'qty' => 2,
		]));

		self::assertTrue(Craft::$app->getElements()->saveElement($cart, false), 'The test cart did not save.');

		return $cart;
	}
}
