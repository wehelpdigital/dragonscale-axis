<?php

namespace App\Modules\SeoManager\Services\SiteTags;

use App\Modules\SeoManager\Models\SeoSite;

/**
 * Where one website keeps what its pages carry: the analytics tags, the ad networks' pixels and the codes that prove to
 * Google Search Console, Bing and the others that the site is ours. Each website keeps them in its own place, so each
 * has its own store (SiteTags::for picks it). The page draws whatever groups() returns.
 */
abstract class SiteTagStore
{
    public function __construct(protected SeoSite $site)
    {
    }

    /** null when the settings can be reached from here, else why not. */
    public function unavailable(): ?string
    {
        return null;
    }

    /**
     * The boxes, by group.
     *
     * @return list<array{key: string, title: string, icon: string, fields: list<array{key: string, label: string, type: string, help: string, placeholder: string, value: mixed}>}>
     */
    abstract public function groups(): array;

    /** @return list<array{kind: string, text: string}> lines above the boxes: where they are kept, what reads them */
    abstract public function about(): array;

    /**
     * Keep the boxes. Throws SiteTagError when something cannot be kept (nothing is written then).
     *
     * @return list<string> words about what was kept but deserves a look
     */
    abstract public function save(array $in): array;

    /**
     * What the live home page should carry now: [label, 'meta', meta name, content] or [label, 'text', text in the page].
     *
     * @return list<array>
     */
    abstract public function expected(): array;

    /** @return list<array{label: string, state: string, detail: string}> more the live site can say about itself */
    public function liveExtra(): array
    {
        return [];
    }

    // ------------------------------------------------------------------ helpers for the stores

    protected static function field(string $key, string $label, string $type, string $help, $value, string $placeholder = ''): array
    {
        return compact('key', 'label', 'type', 'help', 'placeholder', 'value');
    }

    /** Codes from a box that holds one code, several (commas or spaces), or pasted <meta> tags. */
    public static function codes(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        if (stripos($raw, '<meta') !== false) {
            preg_match_all('~\bcontent\s*=\s*(["\'])(.*?)\1~is', $raw, $m);
            $parts = $m[2];
        } else {
            $parts = preg_split('~[\s,;]+~', $raw);
        }
        $out = [];
        foreach ($parts as $p) {
            $p = trim(html_entity_decode((string) $p, ENT_QUOTES));
            if ($p !== '') {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }

    public static function isCode(string $code): bool
    {
        return (bool) preg_match('~^[A-Za-z0-9_\-+/=.:]{4,200}$~', $code);
    }
}
