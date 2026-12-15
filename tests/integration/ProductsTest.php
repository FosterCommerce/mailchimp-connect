<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use craft\commerce\elements\Product;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\tests\Support\TestCase;

final class ProductsTest extends TestCase
{
	public function testACustomLineItemGetsItsOwnStubProduct(): void
	{
		$lineItem = new LineItem([
			'id' => 555000111,
			'type' => LineItemType::Custom,
			'description' => 'Gift wrap',
			'sku' => 'WRAP-1',
		]);
		$lineItem->setPrice(4);

		$ids = Plugin::getInstance()->getProducts()->ensureForLineItem($lineItem);

		self::assertSame('custom-line-555000111', $ids['product_id']);
		self::assertCount(1, $this->requestsTo('PUT', '#/products/custom-line-555000111$#'));
	}

	public function testThePayloadListsEveryVariant(): void
	{
		$product = $this->liveProduct();

		$payload = Plugin::getInstance()->getProducts()->buildPayload($product);

		self::assertSame((string) $product->id, $payload['id']);
		self::assertSame($product->title, $payload['title']);
		self::assertSame($product->getUrl(), $payload['url']);
		self::assertIsArray($payload['variants']);
		self::assertCount(count($product->getVariants(true)), $payload['variants']);

		foreach ($payload['variants'] as $variantPayload) {
			self::assertIsArray($variantPayload);
			self::assertSame('visible', $variantPayload['visibility']);
		}
	}

	public function testADisabledProductHidesItsVariants(): void
	{
		$product = $this->liveProduct();
		$product->enabled = false;

		$payload = Plugin::getInstance()->getProducts()->buildPayload($product);

		self::assertIsArray($payload['variants']);
		self::assertSame(['hidden'], array_values(array_unique(array_column($payload['variants'], 'visibility'))));
	}

	public function testALineItemWithoutAVariantGetsAHiddenStubProductOnce(): void
	{
		$lineItem = new LineItem([
			'purchasableId' => 987654321,
			'description' => 'Retired Candle',
			'sku' => 'RETIRED-1',
		]);
		$lineItem->setPrice(12.5);

		$products = Plugin::getInstance()->getProducts();

		$ids = $products->ensureForLineItem($lineItem);
		$products->ensureForLineItem($lineItem);

		self::assertSame([
			'product_id' => 'purchasable-987654321',
			'product_variant_id' => 'purchasable-987654321',
		], $ids);

		$puts = $this->requestsTo('PUT', '#/products/purchasable-987654321$#');
		self::assertCount(1, $puts);
		self::assertSame('Retired Candle', $puts[0]['body']['title']);
		self::assertSame([
			[
				'id' => 'purchasable-987654321',
				'title' => 'Retired Candle',
				'sku' => 'RETIRED-1',
				'price' => 12.5,
				'visibility' => 'hidden',
			],
		], $puts[0]['body']['variants']);
	}

	public function testARejectedProductIsSkippedWithoutThrowing(): void
	{
		$product = $this->liveProduct();
		$this->respond('PUT', '#/products/' . $product->id . '$#', 400, [
			'detail' => 'Invalid',
		]);

		Plugin::getInstance()->getProducts()->sync((int) $product->id);

		self::assertSame([], $this->requestsTo('GET', '#/variants$#'), 'A rejected product was treated as sent.');
	}

	public function testVariantsRemovedInCraftAreDeleted(): void
	{
		$product = $this->liveProduct();
		$this->respond('GET', '#/products/' . $product->id . '/variants$#', 200, [
			'variants' => [
				[
					'id' => 'removed-variant',
				],
				[
					'id' => (string) $product->getVariants(true)[0]->id,
				],
			],
		]);

		Plugin::getInstance()->getProducts()->sync((int) $product->id);

		self::assertCount(1, $this->requestsTo('DELETE', '#/variants/#'));
		self::assertCount(1, $this->requestsTo('DELETE', '#/products/' . $product->id . '/variants/removed-variant$#'));
	}

	public function testAProductGoneFromCraftIsDeleted(): void
	{
		Plugin::getInstance()->getProducts()->sync(987654321);
		self::assertCount(1, $this->requestsTo('DELETE', '#/products/987654321$#'));
	}

	private function liveProduct(): Product
	{
		$product = Product::find()
			->siteId(Plugin::getInstance()->getStore()->getSite()->id)
			->status(Product::STATUS_LIVE)
			->one();

		if (! $product instanceof Product) {
			self::markTestSkipped('This site has no live products.');
		}

		return $product;
	}
}
