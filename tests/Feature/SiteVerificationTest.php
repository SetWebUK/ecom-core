<?php

namespace Pine\Commerce\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Pine\Commerce\Import\Adapters\GoogleListingsAds;
use Pine\Commerce\Import\AdapterRegistry;
use Pine\Commerce\Import\ImportContext;
use Pine\Commerce\Import\RenderedSite\RenderedSource;
use Pine\Commerce\Import\Source\SiteProfile;
use Pine\Commerce\Import\Source\WordPressSource;
use Pine\Commerce\Models\Setting;
use Pine\Commerce\Support\SiteVerification;
use Pine\Commerce\Tests\Concerns\InstallsNeutralStore;
use Pine\Commerce\Tests\Import\WpFixture;
use Pine\Commerce\Tests\TestCase;

/**
 * Admin › Settings › SEO & tracking › "Site verification codes": Google Search Console / Merchant Center / Bing tags on
 * every page, so a shop that moves from WordPress keeps its Merchant Center claim and its Shopping ads.
 */
class SiteVerificationTest extends TestCase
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

    public function test_tags_codes_and_dns_style_lines_become_meta_tags_and_nothing_else_does(): void
    {
        $tags = SiteVerification::tags(implode("\n", [
            '<meta name="google-site-verification" content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM" />',
            "  <META NAME='msvalidate.01' CONTENT='1234567890ABCDEF1234567890ABCDEF'>",
            '&lt;meta name="p:domain_verify" content="a1b2c3d4e5f6"&gt;',
            'google-site-verification=qTRMZknEUt3OXFgvK1wmynfLLR1xIea0TYWFAZCNL9Y',
            'w-xHBYCzOvWVYhsLDp1MVKhAWOPl4HZcOQkmR4fJNkU',
            '',
            '<meta name="google-site-verification" content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM">',
            '<script>alert(1)</script>',
            '<meta http-equiv="refresh" content="0;url=https://evil.test">',
            '<meta name="description" content="not a verification">',
            '<meta name="google-site-verification" content="x" onload="alert(1)">',
            'just some words',
        ]));

        $this->assertSame([
            ['name' => 'google-site-verification', 'content' => '6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM'],
            ['name' => 'msvalidate.01', 'content' => '1234567890ABCDEF1234567890ABCDEF'],
            ['name' => 'p:domain_verify', 'content' => 'a1b2c3d4e5f6'],
            ['name' => 'google-site-verification', 'content' => 'qTRMZknEUt3OXFgvK1wmynfLLR1xIea0TYWFAZCNL9Y'],
            ['name' => 'google-site-verification', 'content' => 'w-xHBYCzOvWVYhsLDp1MVKhAWOPl4HZcOQkmR4fJNkU'],
        ], $tags, 'the duplicate is dropped; scripts, redirects and other meta tags never get through');
        $this->assertSame([], SiteVerification::tags(null));
    }

    public function test_the_tags_are_in_the_head_of_every_page_and_the_setting_is_saved_from_admin(): void
    {
        $this->get('/')->assertOk()->assertDontSee('google-site-verification');

        $this->actingAs($this->neutralAdmin());
        $this->put(route('admin.settings.update', 'seo'), [
            'seo__site_verification' => "<meta name=\"google-site-verification\" content=\"6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM\" />\r\n-TNoD8F5vAGPqqZU6qfgoc13PA6LN5zRiT87lORRgGc",
        ])->assertSessionHasNoErrors();
        Setting::flushMemo();
        Cache::forget('settings.all');
        auth()->logout();

        $html = $this->get('/')->assertOk()->getContent();
        $head = substr($html, 0, strpos($html, '</head>'));
        $this->assertStringContainsString('<meta name="google-site-verification" content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM">', $head);
        $this->assertStringContainsString('<meta name="google-site-verification" content="-TNoD8F5vAGPqqZU6qfgoc13PA6LN5zRiT87lORRgGc">', $head);
        $this->assertSame(2, substr_count($html, 'google-site-verification'));

        $product = $this->get(route('shop'))->assertOk()->getContent();
        $this->assertStringContainsString('content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM"', $product, 'on every page that uses the shop layout, not only the home page');
    }

    public function test_the_importer_carries_the_merchant_center_tag_over_from_google_for_woocommerce(): void
    {
        $db = WpFixture::boot();
        WpFixture::option('gla_site_verification', ['verified' => 'yes', 'meta_tag' => '<meta name="google-site-verification" content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM" />']);
        $wp = new WordPressSource(WpFixture::CONNECTION);
        $registry = new AdapterRegistry;
        $adapter = new GoogleListingsAds;

        $this->assertTrue($registry->detect($adapter, new SiteProfile(activePlugins: []), $wp), 'detected from the option alone');
        $this->assertTrue($registry->detect($adapter, new SiteProfile(activePlugins: ['google-listings-and-ads/google-listings-and-ads.php']), new WordPressSource(WpFixture::CONNECTION)));

        $ctx = (new ImportContext(null, $wp, new SiteProfile(siteUrl: 'https://shop.test', activePlugins: []), $registry, new RenderedSource([]), []))->boot();
        $this->assertSame(['seo.site_verification' => '<meta name="google-site-verification" content="6fABM8evNTHUk1El5mNLZNWBqPasjZ6MhdXQBVGTJXM">'], $adapter->settings($ctx));

        WpFixture::option('gla_site_verification', ['verified' => 'no']);
        $this->assertSame([], $adapter->settings((new ImportContext(null, new WordPressSource(WpFixture::CONNECTION), new SiteProfile(activePlugins: []), new AdapterRegistry, new RenderedSource([]), []))->boot()));
    }
}
