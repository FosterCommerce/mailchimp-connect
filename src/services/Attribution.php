<?php

namespace fostercommerce\mailchimpconnect\services;

use craft\commerce\elements\Order;
use craft\web\View;
use fostercommerce\mailchimpconnect\exceptions\RejectedException;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\records\OrderCampaign;
use GuzzleHttp\Exception\GuzzleException;
use yii\base\Component;
use yii\web\CookieCollection;

/**
 * Saves the Mailchimp campaign a customer arrived from onto their cart.
 *
 * @since 1.0.0
 */
class Attribution extends Component
{
	public const string CAMPAIGN_COOKIE = 'mailchimp_connect_campaign';

	public const string LANDING_COOKIE = 'mailchimp_connect_landing';

	// Seconds a campaign click counts toward a later order
	private const int ATTRIBUTION_WINDOW = 2592000;

	// Seconds a campaign’s audience check is reused
	private const int CAMPAIGN_CHECK_DURATION = 86400;

	/**
	 * Register the script that copies `mc_cid` and the landing URL into cookies.
	 *
	 * Set the cookies in the browser, so the plugin records clicks on pages served from a static cache.
	 */
	public function registerCaptureScript(View $view): void
	{
		$campaignCookie = self::CAMPAIGN_COOKIE;
		$landingCookie = self::LANDING_COOKIE;
		$maxAge = self::ATTRIBUTION_WINDOW;

		$view->registerJs(<<<JS
(() => {
	const campaignId = new URLSearchParams(window.location.search).get('mc_cid');
	if (!campaignId) {
		return;
	}
	const attributes = '; path=/; max-age={$maxAge}; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
	document.cookie = '{$campaignCookie}=' + encodeURIComponent(campaignId) + attributes;
	document.cookie = '{$landingCookie}=' + encodeURIComponent(window.location.href) + attributes;
})();
JS, View::POS_HEAD);
	}

	/**
	 * Save the campaign cookies onto the cart, replacing an earlier campaign.
	 */
	public function rememberForCart(Order $cart, CookieCollection $cookies, CookieCollection $responseCookies): void
	{
		// Skip a campaign this response expires, since request cookies keep their value until the next request
		if ($responseCookies->get(self::CAMPAIGN_COOKIE)?->expire === 1) {
			return;
		}

		$campaignId = $cookies->getValue(self::CAMPAIGN_COOKIE);

		// Accept only a campaign ID’s shape, since the browser writes the cookie
		if (! is_string($campaignId) || preg_match('/^[A-Za-z0-9]{1,50}$/', $campaignId) !== 1) {
			return;
		}

		$landingSite = $cookies->getValue(self::LANDING_COOKIE);

		if (! is_string($landingSite) || strlen($landingSite) > 255 || preg_match('#^https?://#', $landingSite) !== 1 || filter_var($landingSite, FILTER_VALIDATE_URL) === false) {
			$landingSite = null;
		}

		$orderCampaign = OrderCampaign::findOne([
			'orderId' => $cart->id,
		]) ?? new OrderCampaign([
			'orderId' => $cart->id,
		]);

		if ($orderCampaign->campaignId === $campaignId && $orderCampaign->landingSite === $landingSite) {
			return;
		}

		$orderCampaign->campaignId = $campaignId;
		$orderCampaign->landingSite = $landingSite;
		$orderCampaign->save(false);
	}

	/**
	 * Expire the campaign cookies when the browser’s cart is a completed order.
	 */
	public function forgetCampaignForCompletedCart(CookieCollection $requestCookies, ?string $cartNumber, CookieCollection $responseCookies): void
	{
		if ($cartNumber !== null && $requestCookies->has(self::CAMPAIGN_COOKIE) && Order::find()->number($cartNumber)->isCompleted()->exists()) {
			$this->forgetCampaign($responseCookies);
		}
	}

	/**
	 * Expire the campaign cookies in the browser.
	 */
	public function forgetCampaign(CookieCollection $responseCookies): void
	{
		$responseCookies->remove(self::CAMPAIGN_COOKIE);
		$responseCookies->remove(self::LANDING_COOKIE);
	}

	/**
	 * Campaign and landing page for the order, when the campaign is in the audience.
	 *
	 * @return array{campaign_id?: string, landing_site?: string}
	 * @throws GuzzleException
	 */
	public function buildCampaignPayload(Order $order): array
	{
		if (! Plugin::getInstance()->getSettings()->trackCampaigns) {
			return [];
		}

		$orderCampaign = OrderCampaign::findOne([
			'orderId' => $order->id,
		]);

		// Leave out an unknown campaign, since Mailchimp rejects the whole order for one
		if (! $orderCampaign instanceof OrderCampaign || ! $this->isAudienceCampaign($orderCampaign->campaignId)) {
			return [];
		}

		return array_filter([
			'campaign_id' => $orderCampaign->campaignId,
			'landing_site' => $orderCampaign->landingSite,
		]);
	}

	/**
	 * @throws GuzzleException
	 */
	private function isAudienceCampaign(string $campaignId): bool
	{
		$cache = Plugin::getInstance()->getCache();

		// Cache strings, since a cached false reads as a miss
		return $cache->getOrSet('mailchimp-connect:campaign:' . $campaignId, static function () use ($campaignId): string {
			$api = Plugin::getInstance()->getApi();

			try {
				$campaign = $api->get('campaigns/' . rawurlencode($campaignId), [
					'fields' => 'recipients.list_id',
				]);
			} catch (RejectedException) {
				// Treat a rejected lookup as an unknown campaign, so the order still syncs
				return 'no';
			}

			$listId = is_array($campaign['recipients'] ?? null) ? ($campaign['recipients']['list_id'] ?? null) : null;

			return $listId === Plugin::getInstance()->getSettings()->getAudienceId() ? 'yes' : 'no';
		}, self::CAMPAIGN_CHECK_DURATION) === 'yes';
	}
}
