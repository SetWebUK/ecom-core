<?php

namespace Pine\Commerce\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Pine\Commerce\Models\Setting;
use Pine\Commerce\Tests\Concerns\InstallsNeutralStore;
use Pine\Commerce\Tests\TestCase;

/**
 * Admin › Settings › SEO & tracking: the Meta Pixel (after marketing consent) and the Google Ads purchase conversion,
 * on every storefront page and the order-received page, never on the checkout where card details are entered.
 */
class MarketingTagsTest extends TestCase
{
    use InstallsNeutralStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNeutralStore();
    }

    protected function tearDown(): void
    {
        $this->tearDownNeutralStore();
        parent::tearDown();
    }

    protected function tags(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::set($key, $value, 'seo');
        }
        Cache::forget('settings.all');
        Setting::flushMemo();
    }

    public function test_nothing_loads_until_an_id_is_set(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();

        $this->assertStringNotContainsString('fbevents.js', $html);
        $this->assertStringNotContainsString('googletagmanager.com', $html);
        $this->assertStringNotContainsString('data-cookie-banner', $html, 'auto banner: no tracking, no banner');
    }

    public function test_the_pixel_and_google_ads_load_on_shop_pages_behind_consent(): void
    {
        [$product] = $this->catalogue();
        $this->tags(['tracking.meta_pixel_id' => '3917378625191016', 'tracking.google_ads_conversion' => 'AW-11320443036/I0ySCO_R-7kbEJyBgZYq']);

        $html = $this->get($product->url)->assertOk()->getContent();

        $this->assertStringContainsString("fbq('init', '3917378625191016')", $html);
        $this->assertStringContainsString("indexOf('marketing') > -1) { w.storeStartMarketing(); }", $html, 'the pixel waits for marketing consent');
        $this->assertStringContainsString('"page":"product"', $html, 'the product view comes from the page’s tracking data');
        $this->assertStringContainsString('gtag/js?id=AW-11320443036', $html);
        $this->assertStringContainsString("storeGtag('config', 'AW-11320443036');", $html);
        $this->assertStringNotContainsString('I0ySCO_R-7kbEJyBgZYq', $html, 'the conversion label is only used for purchases');
        $this->assertStringContainsString('data-cookie-banner', $html, 'auto banner: shown once marketing tags are set');
    }

    public function test_several_pixels_each_get_every_event(): void
    {
        [$product] = $this->catalogue();
        $this->tags(['tracking.meta_pixel_id' => '3917378625191016, 1069103762220062,3917378625191016']);

        $html = $this->get($product->url)->assertOk()->getContent();

        $first = strpos($html, "fbq('init', '3917378625191016');");
        $second = strpos($html, "fbq('init', '1069103762220062');");
        $pageView = strpos($html, "fbq('track', 'PageView');");
        $this->assertNotFalse($first, 'the first pixel is started');
        $this->assertNotFalse($second, 'the second pixel (e.g. an agency\'s) is started');
        $this->assertTrue($first < $second && $second < $pageView, 'both pixels are started before the page view, so fbq(\'track\') sends it to both');
        $this->assertSame(1, substr_count($html, "fbq('init', '3917378625191016');"), 'a repeated ID is started once');
        $this->assertSame(1, substr_count($html, "fbq('track', 'PageView');"), 'one page view, which Meta sends to every started pixel');
        $this->assertSame(1, substr_count($html, 'fbevents.js'), 'the library loads once');
    }

    public function test_purchases_are_sent_from_the_order_received_page_but_nothing_loads_on_the_checkout(): void
    {
        [$product, , $order] = $this->catalogue();
        $this->tags(['tracking.gtm_id' => 'GTM-PW4MPNTM', 'tracking.ga4_id' => 'G-S8HFLB54V4', 'tracking.meta_pixel_id' => '3917378625191016, 1069103762220062',
            'tracking.google_ads_conversion' => 'AW-11320443036/I0ySCO_R-7kbEJyBgZYq, AW-11509923982/B62QCICKkPoZEI6BrvAq']);

        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1], ['Accept' => 'application/json'])->assertOk();
        $checkout = $this->get(route('checkout'))->assertOk()->getContent();
        foreach (['googletagmanager.com', 'fbevents.js', 'GTM-PW4MPNTM'] as $needle) {
            $this->assertStringNotContainsString($needle, $checkout);
        }

        $this->actingAs(\Pine\Commerce\Commerce::userModel()::query()->findOrFail($order->user_id));
        $html = $this->get(route('checkout.thankyou', ['order' => $order->number, 'key' => $order->order_key]))->assertOk()->getContent();

        $this->assertStringContainsString("'dataLayer','GTM-PW4MPNTM'", $html);
        $this->assertStringContainsString('ns.html?id=GTM-PW4MPNTM', $html);
        $this->assertStringContainsString('"page":"purchase","transaction_id":"'.$order->number.'"', $html);
        $this->assertStringContainsString('ga4 = "G-S8HFLB54V4"', $html);
        $this->assertStringContainsString('conversions = ["AW-11320443036\/I0ySCO_R-7kbEJyBgZYq","AW-11509923982\/B62QCICKkPoZEI6BrvAq"]', $html, 'every account (e.g. an agency\'s) counts the sale');
        $this->assertStringContainsString("storeGtag('config', 'G-S8HFLB54V4'); storeGtag('config', 'AW-11320443036'); storeGtag('config', 'AW-11509923982');", $html);
        $this->assertStringContainsString("fbq('track', 'Purchase', p, { eventID: 'order-' + T.transaction_id });", $html);
        $this->assertStringContainsString("fbq('init', '3917378625191016');", $html, 'the sale reaches every pixel');
        $this->assertStringContainsString("fbq('init', '1069103762220062');", $html);
    }

    public function test_the_settings_reject_ids_in_the_wrong_format(): void
    {
        $this->actingAs($this->neutralAdmin());

        $this->put(route('admin.settings.update', 'seo'), ['tracking__meta_pixel_id' => 'fb-123', 'tracking__google_ads_conversion' => 'AW-11320443036'])
            ->assertSessionHasErrors(['tracking__meta_pixel_id', 'tracking__google_ads_conversion']);

        $this->put(route('admin.settings.update', 'seo'), ['tracking__google_ads_conversion' => 'AW-11320443036/I0ySCO_R-7kbEJyBgZYq; AW-1'])
            ->assertSessionHasErrors(['tracking__google_ads_conversion']);

        foreach (['3917378625191016; 1069103762220062', '3917378625191016,', '3917378625191016, fb-1', '39173786251910161069103762220062'] as $wrong) {
            $this->put(route('admin.settings.update', 'seo'), ['tracking__meta_pixel_id' => $wrong])->assertSessionHasErrors(['tracking__meta_pixel_id'], 'rejected: '.$wrong);
        }

        $this->put(route('admin.settings.update', 'seo'), ['tracking__meta_pixel_id' => '3917378625191016, 1069103762220062'])->assertSessionHasNoErrors();
        Setting::flushMemo();
        $this->assertSame('3917378625191016, 1069103762220062', setting('tracking.meta_pixel_id'), 'several pixels, comma-separated');

        $this->put(route('admin.settings.update', 'seo'), ['tracking__meta_pixel_id' => ' 3917378625191016 ', 'tracking__google_ads_conversion' => 'AW-11320443036/I0ySCO_R-7kbEJyBgZYq,AW-11509923982/B62QCICKkPoZEI6BrvAq'])
            ->assertSessionHasNoErrors();
        Setting::flushMemo();
        $this->assertSame('3917378625191016', setting('tracking.meta_pixel_id'));
        $this->assertSame('AW-11320443036/I0ySCO_R-7kbEJyBgZYq,AW-11509923982/B62QCICKkPoZEI6BrvAq', setting('tracking.google_ads_conversion'));
    }
}
