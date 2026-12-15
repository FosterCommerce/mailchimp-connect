<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\tests\Support\CommerceTestCase;

final class CartsTest extends CommerceTestCase
{
	public function testANewCartIsCreatedAfterTheUpdateFindsNone(): void
	{
		$cart = $this->savedCart();
		$this->respond('PATCH', '#/carts/' . $cart->id . '$#', 404);

		Plugin::getInstance()->getCarts()->sync((int) $cart->id);

		$posts = $this->requestsTo('POST', '#' . preg_quote($this->storePath('/carts'), '#') . '$#');
		self::assertCount(1, $posts);
		$body = $posts[0]['body'];
		self::assertSame((string) $cart->id, $body['id']);
		self::assertIsString($body['checkout_url']);
		self::assertStringContainsString('number=' . $cart->number, $body['checkout_url']);
		self::assertSame($cart->getTotalPrice(), $body['order_total']);
		self::assertIsArray($body['lines']);
		self::assertCount(1, $body['lines']);
		self::assertIsArray($body['lines'][0]);
		self::assertSame(2, $body['lines'][0]['quantity']);
	}

	public function testAnExistingCartIsUpdatedInPlace(): void
	{
		$cart = $this->savedCart();

		Plugin::getInstance()->getCarts()->sync((int) $cart->id);

		self::assertCount(1, $this->requestsTo('PATCH', '#/carts/' . $cart->id . '$#'));
		self::assertSame([], $this->requestsTo('POST', '#/carts$#'));
	}

	public function testAnEmptiedCartIsDeleted(): void
	{
		$cart = $this->savedCart();
		$cart->setLineItems([]);
		\Craft::$app->getElements()->saveElement($cart, false);

		Plugin::getInstance()->getCarts()->sync((int) $cart->id);

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/' . $cart->id . '$#'));
		self::assertSame([], $this->requestsTo('PATCH', '#/carts/#'));
	}

	public function testACartWithoutAnEmailIsDeleted(): void
	{
		$cart = $this->savedCart();
		$cart->setCustomer(null);
		\Craft::$app->getElements()->saveElement($cart, false);

		Plugin::getInstance()->getCarts()->sync((int) $cart->id);

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/' . $cart->id . '$#'));
		self::assertSame([], $this->requestsTo('PATCH', '#/carts/#'));
	}

	public function testCartsAreDeletedWhenCartSyncIsOff(): void
	{
		$cart = $this->savedCart();
		Plugin::getInstance()->getSettings()->syncCarts = false;

		Plugin::getInstance()->getCarts()->sync((int) $cart->id);

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/' . $cart->id . '$#'));
	}

	public function testACompletedOrderRemovesItsCart(): void
	{
		$order = $this->completedOrder();

		Plugin::getInstance()->getCarts()->sync((int) $order->id);

		self::assertCount(1, $this->requestsTo('DELETE', '#/carts/' . $order->id . '$#'));
	}
}
