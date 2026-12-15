<?php

namespace fostercommerce\mailchimpconnect\tests\integration;

use craft\web\View;
use fostercommerce\mailchimpconnect\Plugin;
use fostercommerce\mailchimpconnect\records\OrderCampaign;
use fostercommerce\mailchimpconnect\services\Attribution;
use fostercommerce\mailchimpconnect\tests\Support\CommerceTestCase;
use yii\web\Cookie;
use yii\web\CookieCollection;

final class AttributionTest extends CommerceTestCase
{
	public function testTheCampaignCookiesAreSavedOntoTheCart(): void
	{
		$cart = $this->savedCart();

		Plugin::getInstance()->getAttribution()->rememberForCart($cart, $this->cookies('a1b2c3d4e5', 'https://shop.test/candles?mc_cid=a1b2c3d4e5'), new CookieCollection());

		$orderCampaign = OrderCampaign::findOne([
			'orderId' => $cart->id,
		]);
		self::assertInstanceOf(OrderCampaign::class, $orderCampaign);
		self::assertSame('a1b2c3d4e5', $orderCampaign->campaignId);
		self::assertSame('https://shop.test/candles?mc_cid=a1b2c3d4e5', $orderCampaign->landingSite);
	}

	public function testALaterCampaignReplacesTheEarlierOne(): void
	{
		$cart = $this->savedCart();
		$attribution = Plugin::getInstance()->getAttribution();

		$attribution->rememberForCart($cart, $this->cookies('first00001', null), new CookieCollection());
		$attribution->rememberForCart($cart, $this->cookies('second0002', null), new CookieCollection());

		self::assertSame('second0002', OrderCampaign::findOne([
			'orderId' => $cart->id,
		])?->campaignId);
	}

	public function testACampaignCookieOfTheWrongShapeIsIgnored(): void
	{
		$cart = $this->savedCart();

		Plugin::getInstance()->getAttribution()->rememberForCart($cart, $this->cookies("x'); drop table--", null), new CookieCollection());

		self::assertNull(OrderCampaign::findOne([
			'orderId' => $cart->id,
		]));
	}

	public function testALandingCookieThatIsNotAWebUrlIsDropped(): void
	{
		$cart = $this->savedCart();

		Plugin::getInstance()->getAttribution()->rememberForCart($cart, $this->cookies('a1b2c3d4e5', 'javascript:alert(1)'), new CookieCollection());

		$orderCampaign = OrderCampaign::findOne([
			'orderId' => $cart->id,
		]);
		self::assertInstanceOf(OrderCampaign::class, $orderCampaign);
		self::assertSame('a1b2c3d4e5', $orderCampaign->campaignId);
		self::assertNull($orderCampaign->landingSite);
	}

	public function testTheCaptureScriptWritesBothCookies(): void
	{
		$view = new View();

		Plugin::getInstance()->getAttribution()->registerCaptureScript($view);

		$script = implode("\n", $view->js[View::POS_HEAD] ?? []);
		self::assertStringContainsString("get('mc_cid')", $script);
		self::assertStringContainsString(Attribution::CAMPAIGN_COOKIE . '=', $script);
		self::assertStringContainsString(Attribution::LANDING_COOKIE . '=', $script);
		self::assertStringContainsString('max-age=2592000', $script);
	}

	public function testACompletedCartClearsTheCampaignCookies(): void
	{
		$order = $this->completedOrder();
		$responseCookies = new CookieCollection();

		Plugin::getInstance()->getAttribution()->forgetCampaignForCompletedCart($this->cookies('a1b2c3d4e5', null), (string) $order->number, $responseCookies);

		self::assertSame(1, $responseCookies->get(Attribution::CAMPAIGN_COOKIE)?->expire);
	}

	public function testTheNextCartInTheSameRequestSkipsTheExpiredCampaign(): void
	{
		$order = $this->completedOrder();
		$cookies = $this->cookies('a1b2c3d4e5', null);
		$attribution = Plugin::getInstance()->getAttribution();
		$responseCookies = new CookieCollection();
		$attribution->forgetCampaignForCompletedCart($cookies, (string) $order->number, $responseCookies);
		$cart = $this->savedCart();

		$attribution->rememberForCart($cart, $cookies, $responseCookies);

		self::assertNull(OrderCampaign::findOne([
			'orderId' => $cart->id,
		]));
	}

	public function testAnOpenCartKeepsTheCampaignCookies(): void
	{
		$responseCookies = new CookieCollection();

		Plugin::getInstance()->getAttribution()->forgetCampaignForCompletedCart($this->cookies('a1b2c3d4e5', null), (string) $this->savedCart()->number, $responseCookies);

		self::assertSame(0, $responseCookies->count);
	}

	private function cookies(string $campaignId, ?string $landingSite): CookieCollection
	{
		$cookies = new CookieCollection();
		$cookies->add(new Cookie([
			'name' => Attribution::CAMPAIGN_COOKIE,
			'value' => $campaignId,
		]));

		if ($landingSite !== null) {
			$cookies->add(new Cookie([
				'name' => Attribution::LANDING_COOKIE,
				'value' => $landingSite,
			]));
		}

		return $cookies;
	}
}
