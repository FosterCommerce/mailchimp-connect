<?php

namespace fostercommerce\mailchimpconnect\services;

use Craft;
use craft\base\Element;
use craft\base\FieldInterface;
use craft\commerce\elements\db\ProductQuery;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use craft\elements\Asset;
use craft\elements\db\AssetQuery;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Sends Commerce products to the Mailchimp store.
 *
 * @since 1.0.0
 */
class Products extends Component
{
	private const string STUB_PREFIX = 'purchasable-';

	private const string CUSTOM_STUB_PREFIX = 'custom-line-';

	// Seconds before an order or cart upserts a line’s product again
	private const int PRESENT_DURATION = 86400;

	/**
	 * The product’s Mailchimp payload, with every variant.
	 *
	 * @return array<string, mixed>
	 * @throws InvalidConfigException
	 */
	public function buildPayload(Product $product): array
	{
		$isProductLive = $product->getStatus() === Product::STATUS_LIVE;

		$variants = [];
		foreach ($product->getVariants(true) as $variant) {
			$variants[] = $this->buildVariantPayload($variant, $product, $isProductLive);
		}

		return array_filter([
			'id' => (string) $product->id,
			'title' => (string) $product->title,
			'url' => $product->getUrl(),
			'type' => $product->getType()->name,
			'image_url' => $this->imageUrl($product),
			'published_at_foreign' => $product->postDate?->format(DATE_ATOM),
			'variants' => $variants,
		], static fn (mixed $value): bool => $value !== null);
	}

	/**
	 * Upsert a product, or delete it when it’s gone from Craft.
	 *
	 * @return bool Whether Mailchimp now matches the product.
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 * @throws RejectedException
	 */
	public function sync(int $productId): bool
	{
		$product = Product::find()
			->id($productId)
			->siteId(Plugin::getInstance()->getStore()->getSite()->id)
			->status(null)
			->one();

		if (! $product instanceof Product) {
			$api = Plugin::getInstance()->getApi();
			$api->delete($api->storePath('/products/' . $productId));
			Plugin::getInstance()->getCache()->delete($this->presentCacheKey((string) $productId));

			return true;
		}

		return $this->upsert($product);
	}

	/**
	 * Products the backfill sends, in ID order.
	 *
	 * @return ProductQuery<int, Product>
	 */
	public function backfillQuery(): ProductQuery
	{
		return Product::find()
			->siteId(Plugin::getInstance()->getStore()->getSite()->id)
			->status(null)
			->orderBy([
				'elements.id' => SORT_ASC,
			]);
	}

	/**
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function upsert(Product $product): bool
	{
		return $this->put($this->buildPayload($product));
	}

	/**
	 * Upsert a line item’s product, since Mailchimp rejects an order or cart with a missing product.
	 *
	 * @return array{product_id: string, product_variant_id: string}
	 * @throws GuzzleException
	 * @throws InvalidConfigException
	 */
	public function ensureForLineItem(LineItem $lineItem): array
	{
		[$productId, $variantId, $product] = $this->resolveLineItem($lineItem);

		if (Plugin::getInstance()->getCache()->get($this->presentCacheKey($productId)) === false) {
			$this->put($product !== null ? $this->buildPayload($product) : $this->buildStubPayload($lineItem, $productId));
		}

		return [
			'product_id' => $productId,
			'product_variant_id' => $variantId,
		];
	}

	/**
	 * Upsert the order’s products again on their next use, in case they were deleted in Mailchimp.
	 */
	public function forgetForOrder(Order $order): void
	{
		foreach ($order->getLineItems() as $lineItem) {
			Plugin::getInstance()->getCache()->delete($this->presentCacheKey($this->resolveLineItem($lineItem)[0]));
		}
	}

	/**
	 * Upsert a product payload, logging a rejection instead of throwing.
	 *
	 * @param array<string, mixed> $payload
	 * @throws GuzzleException
	 */
	private function put(array $payload): bool
	{
		$api = Plugin::getInstance()->getApi();
		/** @var string $productId */
		$productId = $payload['id'];

		try {
			$api->put($api->storePath('/products/' . rawurlencode($productId)), $payload);
			$this->deleteRemovedVariants($productId, $payload);
		} catch (RejectedException $rejectedException) {
			// Skip the product, since a resend gets the same 400 and would stop a full sync
			Craft::warning("Mailchimp rejected product {$productId}: {$rejectedException->getMessage()}", 'mailchimp-connect');

			return false;
		}

		Plugin::getInstance()->getCache()->set($this->presentCacheKey($productId), true, self::PRESENT_DURATION);

		return true;
	}

	/**
	 * @return array<string, mixed>
	 * @throws InvalidConfigException
	 */
	private function buildVariantPayload(Variant $variant, Product $product, bool $isProductLive): array
	{
		$isVisible = $isProductLive && $variant->enabled && $variant->getEnabledForSite();

		return array_filter([
			'id' => (string) $variant->id,
			'title' => (string) $variant->title,
			'sku' => $variant->getSku(),
			'price' => $variant->getSalePrice() ?? 0.0,
			'url' => $variant->getUrl(),
			'image_url' => $this->imageUrl($variant) ?? $this->imageUrl($product),
			'inventory_quantity' => $variant->inventoryTracked ? $variant->getStock() : null,
			'visibility' => $isVisible ? 'visible' : 'hidden',
		], static fn (mixed $value): bool => $value !== null);
	}

	/**
	 * Delete variants missing from the payload, since Mailchimp’s product upsert doesn’t delete them.
	 *
	 * @param array<string, mixed> $payload
	 * @throws GuzzleException
	 * @throws RejectedException
	 */
	private function deleteRemovedVariants(string $productId, array $payload): void
	{
		$api = Plugin::getInstance()->getApi();
		$productPath = $api->storePath('/products/' . rawurlencode($productId));
		/** @var list<array{id: string}> $variantPayloads */
		$variantPayloads = $payload['variants'] ?? [];
		$sentIds = array_column($variantPayloads, 'id');

		$response = $api->get($productPath . '/variants', [
			'fields' => 'variants.id',
			'count' => 1000,
		]);
		/** @var list<array{id: string}> $mailchimpVariants */
		$mailchimpVariants = $response['variants'] ?? [];

		foreach (array_diff(array_column($mailchimpVariants, 'id'), $sentIds) as $removedId) {
			$api->delete($productPath . '/variants/' . rawurlencode($removedId));
		}
	}

	/**
	 * Mailchimp product and variant IDs and the Craft product for a line item, using a stub product without a variant.
	 *
	 * @return array{string, string, Product|null}
	 */
	private function resolveLineItem(LineItem $lineItem): array
	{
		// Key custom lines by line item, since they have no purchasable
		if ($lineItem->type === LineItemType::Custom) {
			$stubId = self::CUSTOM_STUB_PREFIX . $lineItem->id;

			return [$stubId, $stubId, null];
		}

		$purchasable = $lineItem->getPurchasable();
		$product = $purchasable instanceof Variant ? $purchasable->getOwner() : null;

		if ($purchasable instanceof Variant && $product instanceof Product) {
			return [(string) $product->id, (string) $purchasable->id, $product];
		}

		$stubId = self::STUB_PREFIX . $lineItem->purchasableId;

		return [$stubId, $stubId, null];
	}

	/**
	 * A hidden product for a line item without a variant.
	 *
	 * @return array<string, mixed>
	 */
	private function buildStubPayload(LineItem $lineItem, string $productId): array
	{
		return [
			'id' => $productId,
			'title' => $lineItem->getDescription(),
			'variants' => [
				[
					'id' => $productId,
					'title' => $lineItem->getDescription(),
					'sku' => $lineItem->getSku(),
					'price' => $lineItem->getSalePrice(),
					'visibility' => 'hidden',
				],
			],
		];
	}

	/**
	 * URL of the image field’s first asset, or null without the field.
	 */
	private function imageUrl(Element $element): ?string
	{
		$fieldUid = Plugin::getInstance()->getSettings()->productImageFieldUid;
		$field = $fieldUid === null || $fieldUid === '' ? null : $element->getFieldLayout()?->getFieldByUid($fieldUid);

		if (! $field instanceof FieldInterface) {
			return null;
		}

		$assetQuery = $element->getFieldValue((string) $field->handle);
		$asset = $assetQuery instanceof AssetQuery ? $assetQuery->one() : null;

		return $asset instanceof Asset ? $asset->getUrl() : null;
	}

	private function presentCacheKey(string $productId): string
	{
		return 'mailchimp-connect:product:' . Plugin::getInstance()->getSettings()->getStoreId() . ':' . $productId;
	}
}
