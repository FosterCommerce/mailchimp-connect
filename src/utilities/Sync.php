<?php

namespace fostercommerce\mailchimpconnect\utilities;

use Craft;
use craft\base\Utility;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\helpers\ArrayHelper;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\InvalidConfigException;

/**
 * Mailchimp Connect utility.
 *
 * @since 1.0.0
 */
class Sync extends Utility
{
	#[\Override]
	public static function displayName(): string
	{
		return Craft::t('mailchimp-connect', 'utility.name');
	}

	#[\Override]
	public static function id(): string
	{
		return 'mailchimp-connect';
	}

	#[\Override]
	public static function icon(): ?string
	{
		return Craft::getAlias('@fostercommerce/mailchimpconnect/icon-mask.svg') ?: null;
	}

	#[\Override]
	public static function contentHtml(): string
	{
		$plugin = Plugin::getInstance();
		$variables = [
			'isConfigured' => $plugin->getSettings()->isStoreConfigured(),
		];

		if ($variables['isConfigured']) {
			$variables += self::storeVariables();
		}

		return Craft::$app->getView()->renderTemplate('mailchimp-connect/_utility', $variables);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function storeVariables(): array
	{
		$store = Plugin::getInstance()->getStore();

		try {
			$mailchimpStore = $store->getMailchimpStore();

			if ($mailchimpStore === null) {
				return [
					'mailchimpStore' => null,
				];
			}

			$commerceStoreId = $store->getCommerceStore()->id;

			return [
				'mailchimpStore' => $mailchimpStore,
				'scopeOptions' => ArrayHelper::map(BackfillScope::cases(), 'value', static fn (BackfillScope $backfillScope): string => Craft::t('mailchimp-connect', 'utility.scope.' . $backfillScope->value)),
				'counts' => [
					[
						'label' => Craft::t('mailchimp-connect', 'utility.products'),
						'craft' => Product::find()->status(null)->siteId($store->getSite()->id)->count(),
						'mailchimp' => $store->countMailchimpRecords('products'),
					],
					[
						'label' => Craft::t('mailchimp-connect', 'utility.orders'),
						'craft' => Order::find()->isCompleted()->storeId($commerceStoreId)->status(null)->count(),
						'mailchimp' => $store->countMailchimpRecords('orders'),
					],
					[
						'label' => Craft::t('mailchimp-connect', 'utility.customers'),
						'craft' => null,
						'mailchimp' => $store->countMailchimpRecords('customers'),
					],
					[
						'label' => Craft::t('mailchimp-connect', 'utility.carts'),
						'craft' => null,
						'mailchimp' => $store->countMailchimpRecords('carts'),
					],
				],
			];
		} catch (GuzzleException|RejectedException|InvalidConfigException $exception) {
			// Show the error in the utility instead of failing the page
			return [
				'connectionError' => $exception->getMessage(),
			];
		}
	}
}
