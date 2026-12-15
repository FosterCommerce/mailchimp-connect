<?php

namespace fostercommerce\mailchimpconnect\controllers;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\elements\User;
use craft\errors\MutexException;
use craft\web\Controller;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\filters\StoreSyncEnabled;
use fostercommerce\mailchimpconnect\Plugin;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Syncs an order, user or product from its edit screen.
 *
 * @since 1.0.0
 */
class EditScreensController extends Controller
{
	#[\Override]
	public function behaviors(): array
	{
		return array_merge(parent::behaviors(), [
			StoreSyncEnabled::class,
		]);
	}

	/**
	 * @throws BadRequestHttpException
	 */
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

	/**
	 * @throws BadRequestHttpException
	 * @throws ForbiddenHttpException
	 * @throws NotFoundHttpException
	 */
	public function actionSync(): ?Response
	{
		$elementIdParam = $this->request->getRequiredBodyParam('elementId');
		$siteIdParam = $this->request->getBodyParam('siteId');
		$elementId = is_numeric($elementIdParam) ? (int) $elementIdParam : 0;
		$siteId = is_numeric($siteIdParam) ? (int) $siteIdParam : null;
		$elementType = Craft::$app->getElements()->getElementTypeById($elementId);
		$element = $elementType !== null ? Craft::$app->getElements()->getElementById($elementId, $elementType, $siteId) : null;

		if ($element === null) {
			throw new NotFoundHttpException(Craft::t('mailchimp-connect', 'editScreens.elementNotFound'));
		}

		if (! Craft::$app->getElements()->canSave($element)) {
			throw new ForbiddenHttpException(Craft::t('mailchimp-connect', 'editScreens.notAuthorized'));
		}

		try {
			$isSynced = match (true) {
				$element instanceof Order => Plugin::getInstance()->getOrders()->sync($elementId, Plugin::getInstance()->getOrders()->mailchimpId($element), lockTimeout: 0),
				$element instanceof User => Plugin::getInstance()->getCustomers()->syncUser($element),
				$element instanceof Product => Plugin::getInstance()->getProducts()->sync($elementId),
				default => throw new BadRequestHttpException(Craft::t('mailchimp-connect', 'editScreens.unsupportedElement')),
			};
		} catch (RejectedException $rejectedException) {
			// Keep Mailchimp’s rejection reasons in the log, off edit screens
			Craft::warning("Mailchimp rejected the sync of element {$elementId}: {$rejectedException->getMessage()}", 'mailchimp-connect');

			return $this->asFailure(Craft::t('mailchimp-connect', 'editScreens.notSynced'));
		} catch (MutexException) {
			return $this->asFailure(Craft::t('mailchimp-connect', 'syncRunning'));
		} catch (GuzzleException|InvalidConfigException $exception) {
			return $this->asFailure(Craft::t('mailchimp-connect', 'utility.connectionError', [
				'message' => $exception->getMessage(),
			]));
		}

		return $isSynced
			? $this->asSuccess(Craft::t('mailchimp-connect', 'editScreens.synced'))
			: $this->asFailure(Craft::t('mailchimp-connect', 'editScreens.notSynced'));
	}
}
