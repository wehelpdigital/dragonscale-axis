<?php

namespace App\Modules\SeoManager\Services\Fixers;

use App\Modules\SeoManager\Models\SeoSite;

/**
 * Where DS AXIS can really change a site's page: a "fixer" finds the row behind a public
 * address and reads / writes its SEO title or meta description. Two sites keep their
 * pages in databases this app writes to: TouristGuide.ph (rg_* through RgDb) and anee.io
 * (as_site_pages, shared); since 2027-01-02 a WordPress site with the DS AXIS SEO Connector
 * plugin is changed through the plugin (WordPressFixer). Every other site's fixes are done by hand.
 *
 * A target is ['fixer', 'table', 'id', 'column', 'label', 'url'].
 */
abstract class Fixer
{
    const FIELDS = ['title', 'description'];

    /** The fixer for a site, or null when DS AXIS cannot edit its pages. */
    public static function for(SeoSite $site): ?self
    {
        return match ($site->businessKey) {
            'touristguideph' => new TouristGuideFixer(),
            'anee' => new AneeFixer(),
            // (2027-01-02) any other site that is a WordPress site with the DS AXIS SEO Connector
            default => WordPressFixer::forSite($site),
        };
    }

    /** By the key saved on an issue ("touristguideph.rg_seo_pages" -> the TouristGuide.ph fixer). */
    public static function byKey(?string $key): ?self
    {
        $site = strtok((string) $key, '.');

        return match ($site) {
            'touristguideph' => new TouristGuideFixer(),
            'anee' => new AneeFixer(),
            'wordpress' => WordPressFixer::fromKey((string) $key),
            default => null,
        };
    }

    /** The row behind $url for $field ('title' | 'description'), or null. */
    abstract public function locate(string $url, string $field): ?array;

    abstract public function read(array $target): ?string;

    abstract public function write(array $target, ?string $value, string $who): void;

    /** The longest value the column takes. */
    abstract public function maxLength(string $field): int;

    /** "/blog/x/" -> "blog/x" */
    protected static function path(string $url): string
    {
        return trim((string) parse_url($url, PHP_URL_PATH), '/');
    }
}
