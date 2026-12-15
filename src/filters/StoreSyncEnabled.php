<?php

namespace fostercommerce\mailchimpconnect\filters;

use Craft;
use fostercommerce\mailchimpconnect\Plugin;
use yii\base\ActionFilter;
use yii\web\BadRequestHttpException;

/**
 * Refuses control panel actions until the store sync is configured.
 *
 * @since 1.0.0
 */
class StoreSyncEnabled extends ActionFilter
{
	/**
	 * @throws BadRequestHttpException
	 */
	#[\Override]
	public function beforeAction($action): bool
	{
		if (! Plugin::getInstance()->isStoreSyncEnabled()) {
			throw new BadRequestHttpException(Craft::t('mailchimp-connect', 'utility.notConfiguredError'));
		}

		return true;
	}
}
