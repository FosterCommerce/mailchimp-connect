<?php

namespace fostercommerce\mailchimpconnect\controllers;

use Craft;
use craft\errors\MutexException;
use craft\filters\UtilityAccess;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue;
use craft\web\Controller;
use fostercommerce\mailchimpconnect\enums\BackfillScope;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\filters\StoreSyncEnabled;
use fostercommerce\mailchimpconnect\jobs\SyncCustomers;
use fostercommerce\mailchimpconnect\jobs\SyncProducts;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\utilities\Sync as SyncUtility;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * Actions for the Mailchimp Connect utility.
 *
 * @since 1.0.0
 */
class UtilityController extends Controller
{
	/**
	 * @return array<int|string, mixed>
	 */
	#[\Override]
	public function behaviors(): array
	{
		return array_merge(parent::behaviors(), [
			[
				'class' => UtilityAccess::class,
				'utility' => SyncUtility::class,
			],
			StoreSyncEnabled::class,
		]);
	}

	#[\Override]
	public function beforeAction($action): bool
	{
		if (! parent::beforeAction($action)) {
			return false;
		}

		$this->requireCpRequest();
		$this->requirePostRequest();

		return true;
	}

	public function actionSetUpStore(): ?Response
	{
		return $this->callMailchimp(static fn (): ?string => Plugin::getInstance()->getStore()->setUp() ? null : 'settings.audienceIdOtherStore', 'utility.storeSetUp');
	}

	public function actionSyncProducts(): ?Response
	{
		Queue::push(new SyncProducts());

		return $this->asSuccess(Craft::t('mailchimp-connect', 'utility.productsQueued'));
	}

	public function actionSyncOrders(): ?Response
	{
		$sinceParam = $this->request->getBodyParam('since');
		$since = is_array($sinceParam) && ($sinceParam['date'] ?? '') !== '' ? DateTimeHelper::toDateTime($sinceParam) : null;

		// Refuse an unreadable date, since a blank one sends every order
		if ($since === false) {
			return $this->asFailure(Craft::t('mailchimp-connect', 'utility.sinceInvalid'));
		}

		$backfillScope = $this->backfillScope();

		return $this->callMailchimp(static fn (): ?string => Plugin::getInstance()->getStore()->startOrderSync($since, $backfillScope) ? null : 'utility.syncAlreadyRunning', 'utility.ordersQueued');
	}

	public function actionSyncCustomers(): ?Response
	{
		Queue::push(new SyncCustomers([
			'scope' => $this->backfillScope(),
		]));

		return $this->asSuccess(Craft::t('mailchimp-connect', 'utility.customersQueued'));
	}

	public function actionSyncTags(): ?Response
	{
		Queue::push(new SyncCustomers([
			'tagsOnly' => true,
		]));

		return $this->asSuccess(Craft::t('mailchimp-connect', 'utility.tagsQueued'));
	}

	public function actionResumeAutomations(): ?Response
	{
		return $this->callMailchimp(static function (): ?string {
			Plugin::getInstance()->getStore()->resumeAutomations();

			return null;
		}, 'utility.automationsResumed');
	}

	/**
	 * @throws BadRequestHttpException
	 */
	private function backfillScope(): BackfillScope
	{
		$scopeParam = $this->request->getRequiredBodyParam('scope');

		return (is_string($scopeParam) ? BackfillScope::tryFrom($scopeParam) : null) ?? throw new BadRequestHttpException(Craft::t('mailchimp-connect', 'utility.scopeInvalid'));
	}

	/**
	 * Show Mailchimp’s error, or the callable’s failure message, on the utility instead of the error page.
	 *
	 * @param callable(): ?string $call Returns a failure message key, or null on success.
	 */
	private function callMailchimp(callable $call, string $successMessageKey): ?Response
	{
		try {
			$failureMessageKey = $call();
		} catch (MutexException) {
			return $this->asFailure(Craft::t('mailchimp-connect', 'syncRunning'));
		} catch (GuzzleException|RejectedException|InvalidConfigException $exception) {
			return $this->asFailure(Craft::t('mailchimp-connect', 'utility.connectionError', [
				'message' => $exception->getMessage(),
			]));
		}

		if ($failureMessageKey !== null) {
			return $this->asFailure(Craft::t('mailchimp-connect', $failureMessageKey));
		}

		return $this->asSuccess(Craft::t('mailchimp-connect', $successMessageKey));
	}
}
