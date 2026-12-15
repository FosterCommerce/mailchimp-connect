<?php

namespace fostercommerce\mailchimpconnect\console\controllers;

use craft\console\Controller;
use craft\errors\MutexException;
use fostercommerce\mailchimpconnect\Plugin;
use yii\console\Exception;
use yii\console\ExitCode;

/**
 * Sets up the Mailchimp store and resumes its automations.
 *
 * @since 1.0.0
 */
class StoreController extends Controller
{
	#[\Override]
	public function beforeAction($action): bool
	{
		if (! Plugin::getInstance()->isStoreSyncEnabled()) {
			throw new Exception('Enable Craft Commerce and add an API key, audience ID and store ID in the plugin settings.');
		}

		return parent::beforeAction($action);
	}

	/**
	 * Create the Mailchimp store, or update its name, domain and currency.
	 */
	public function actionSetup(): int
	{
		if (! Plugin::getInstance()->getStore()->setUp()) {
			$this->stderr('This Mailchimp store uses another audience. To change the audience, enter a new Store ID, then set up the store.' . PHP_EOL);

			return ExitCode::DATAERR;
		}

		$this->stdout('The Mailchimp store is set up.' . PHP_EOL);

		return ExitCode::OK;
	}

	/**
	 * Resume Mailchimp automations after an order sync stopped before finishing.
	 */
	public function actionResumeAutomations(): int
	{
		try {
			Plugin::getInstance()->getStore()->resumeAutomations();
		} catch (MutexException) {
			$this->stderr('Another Mailchimp sync is running. Try again in a minute.' . PHP_EOL);

			return ExitCode::TEMPFAIL;
		}

		$this->stdout('Mailchimp automations resumed.' . PHP_EOL);

		return ExitCode::OK;
	}
}
