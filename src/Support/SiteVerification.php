<?php

namespace Pine\Commerce\Support;

/**
 * Settings › SEO › "Site verification codes": the lines staff paste from Google Search Console, Google Merchant
 * Center, Bing, Pinterest or Facebook, turned into <meta> tags for the <head> of every page.
 *
 * A line may be the whole tag Google gives (`<meta name="google-site-verification" content="…">`), or just the code,
 * which is taken as a Google code. Anything else is ignored, so nothing but a verification meta tag can reach the page.
 */
class SiteVerification
{
    public const DEFAULT_NAME = 'google-site-verification';

    /** @return list<array{name: string, content: string}> */
    public static function tags(?string $raw): array
    {
        $tags = [];
        foreach (preg_split('/\R+/', (string) $raw) ?: [] as $line) {
            if ($tag = self::parse($line)) {
                $tags[$tag['name'].'='.$tag['content']] = $tag;
            }
        }

        return array_values($tags);
    }

    /** @return array{name: string, content: string}|null */
    public static function parse(string $line): ?array
    {
        $line = trim(html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($line === '') {
            return null;
        }
        if (preg_match('/^<meta\b[^>]*>$/i', $line)) {
            $attributes = [];
            preg_match_all('/\b(name|content)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>\/]+))/i', $line, $m, PREG_SET_ORDER);
            foreach ($m as $attr) {
                $attributes[strtolower($attr[1])] = trim($attr[2] !== '' ? $attr[2] : ($attr[3] !== '' ? $attr[3] : ($attr[4] ?? '')));
            }
            $name = strtolower($attributes['name'] ?? '');
            $content = $attributes['content'] ?? '';
            if (preg_match('/^[a-z][a-z0-9_.:-]{1,60}$/', $name) && preg_match('/^[A-Za-z0-9_=:\/.+-]{4,200}$/', $content)
                && (str_contains($name, 'verif') || str_contains($name, 'validat') || str_contains($name, 'domain'))) {
                return ['name' => $name, 'content' => $content];
            }

            return null;
        }
        // "google-site-verification=CODE" (as a DNS TXT record) or the bare code
        if (preg_match('/^([a-z][a-z0-9_.-]{1,60})\s*[=:]\s*([A-Za-z0-9_=:\/.+-]{4,200})$/i', $line, $m) && str_contains(strtolower($m[1]), 'verif')) {
            return ['name' => strtolower($m[1]), 'content' => $m[2]];
        }
        if (preg_match('/^[A-Za-z0-9_-]{16,100}$/', $line)) {
            return ['name' => self::DEFAULT_NAME, 'content' => $line];
        }

        return null;
    }
}
