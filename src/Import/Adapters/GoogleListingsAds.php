<?php

namespace Pine\Commerce\Import\Adapters;

use Pine\Commerce\Import\Contracts\SettingsProvider;
use Pine\Commerce\Import\ImportContext;
use Pine\Commerce\Import\Source\SiteProfile;
use Pine\Commerce\Import\Source\WordPressSource;
use Pine\Commerce\Support\SiteVerification;

/**
 * Google for WooCommerce / Google Listings & Ads (option gla_site_verification) → settings seo.site_verification,
 * so the Merchant Center keeps its claim on the site (and Shopping ads keep running) after the move.
 */
class GoogleListingsAds extends AbstractAdapter implements SettingsProvider
{
    public function key(): string
    {
        return 'google-listings-ads';
    }

    public function label(): string
    {
        return 'Google for WooCommerce (Merchant Center site verification)';
    }

    public function detect(SiteProfile $site, WordPressSource $wp): bool
    {
        return $site->hasPlugin('google-listings-and-ads/*') || $wp->option('gla_site_verification') !== null;
    }

    public function settings(ImportContext $ctx): array
    {
        $gla = (array) $ctx->wp->option('gla_site_verification', []);
        $tag = SiteVerification::parse((string) ($gla['meta_tag'] ?? ''));

        return $tag ? ['seo.site_verification' => '<meta name="'.$tag['name'].'" content="'.$tag['content'].'">'] : [];
    }
}
