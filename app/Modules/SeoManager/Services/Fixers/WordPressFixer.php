<?php

namespace App\Modules\SeoManager\Services\Fixers;

use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Illuminate\Support\Facades\Cache;

/**
 * (2027-01-02) A WordPress website with the "DS AXIS SEO Connector" plugin (resources/wordpress,
 * CONTRACT.md; connected on Veterinary Dentistry > WordPress sites, vd_wp_sites role "main"): its
 * pages' SEO title and meta description are read and written through the plugin, in whichever
 * SEO plugin the site uses (Yoast, Rank Math, All in One SEO, SEOPress, or the connector's own).
 * WordPress keeps a revision of every change; Undo in the action plan writes the old value back.
 *
 * The site is found by its address: a SEO Manager site whose host is a connected WordPress site's.
 * The fixer key saved on an issue is "wordpress.<vd_wp_sites id>".
 */
class WordPressFixer extends Fixer
{
    const COLUMNS = ['title' => 'seo_title', 'description' => 'seo_description'];

    /** content_get answers are kept this long (a check reads many pages; a write forgets its page). */
    const CACHE_SECONDS = 600;

    private array $pages = [];

    public function __construct(private VdWpSite $wp)
    {
    }

    /** The connected WordPress site behind a SEO Manager site, or null. */
    public static function forSite(SeoSite $site): ?self
    {
        if (!class_exists(VdWpSite::class)) {
            return null;
        }
        $host = self::host((string) ($site->host ?: $site->url));
        if ($host === '') {
            return null;
        }
        try {
            $wp = self::sites()->get()->first(fn (VdWpSite $w) => self::host((string) $w->url) === $host);
        } catch (\Throwable $e) {
            return null;
        }

        return $wp ? new self($wp) : null;
    }

    /** "wordpress.12" -> the fixer of WordPress site 12 (while it is connected). */
    public static function fromKey(string $key): ?self
    {
        if (!class_exists(VdWpSite::class) || !preg_match('/^wordpress\.(\d+)$/', $key, $m)) {
            return null;
        }
        $wp = self::sites()->whereKey((int) $m[1])->first();

        return $wp ? new self($wp) : null;
    }

    /** The connected main websites (the SEO Connector). */
    private static function sites()
    {
        return VdWpSite::active()->role('main')->where('status', 'connected');
    }

    public function key(): string
    {
        return 'wordpress.' . $this->wp->id;
    }

    public function locate(string $url, string $field): ?array
    {
        if (!isset(self::COLUMNS[$field]) || self::host($url) !== self::host((string) $this->wp->url)) {
            return null;
        }
        $page = $this->page(['url' => $url]);
        if (!$page || empty($page['id'])) {
            return null;
        }

        return [
            'fixer' => $this->key(), 'table' => 'wordpress', 'id' => (int) $page['id'], 'column' => self::COLUMNS[$field],
            'label' => ucfirst((string) ($page['type'] ?? 'page')) . ' #' . (int) $page['id'] . ' on ' . $this->wp->name, 'url' => $url,
        ];
    }

    public function read(array $target): ?string
    {
        $page = $this->page(['id' => (int) $target['id']]);
        if (!$page) {
            return null;
        }

        return (string) ($page[$target['column']] ?? '');
    }

    public function write(array $target, ?string $value, string $who): void
    {
        $field = $target['column'] === 'seo_title' ? 'title' : 'description';
        $value = $value === null || trim($value) === '' ? '' : mb_substr(trim($value), 0, $this->maxLength($field));
        $this->forget((int) $target['id']);
        Cache::forget('seo-wp-page:' . $this->wp->id . ':' . md5('url:' . ($target['url'] ?? '')));
        try {
            WpClient::for($this->wp)->call('content_update', [
                'id' => (int) $target['id'],
                'changes' => [$target['column'] => $value],
                'expect_modified' => null,
                'note' => mb_substr('SEO Manager: the ' . $field . ' (' . $who . ')', 0, 190),
            ]);
        } catch (WpError $e) {
            throw new \RuntimeException('WordPress did not take the change: ' . $e->getMessage());
        } finally {
            $this->forget((int) $target['id']);
        }
    }

    public function maxLength(string $field): int
    {
        return $field === 'title' ? 120 : 320;
    }

    /** One page's fields from the plugin (content_get), kept a few minutes; null when the plugin has no such page. */
    private function page(array $by): ?array
    {
        $k = isset($by['id']) ? 'id:' . $by['id'] : 'url:' . $by['url'];
        if (array_key_exists($k, $this->pages)) {
            return $this->pages[$k];
        }
        $cacheKey = 'seo-wp-page:' . $this->wp->id . ':' . md5($k);
        $page = Cache::get($cacheKey);
        if (!is_array($page)) {
            try {
                $page = (array) WpClient::for($this->wp)->call('content_get', $by, 20);
            } catch (WpError $e) {
                // not_found: no such page; anything else: this check treats the page as one to fix by hand
                return $this->pages[$k] = null;
            }
            Cache::put($cacheKey, $page, self::CACHE_SECONDS);
            if (!empty($page['id'])) {
                Cache::put('seo-wp-page:' . $this->wp->id . ':' . md5('id:' . $page['id']), $page, self::CACHE_SECONDS);
            }
        }

        return $this->pages[$k] = $page;
    }

    private function forget(int $id): void
    {
        $this->pages = array_filter($this->pages, fn ($p) => !is_array($p) || (int) ($p['id'] ?? 0) !== $id);
        Cache::forget('seo-wp-page:' . $this->wp->id . ':' . md5('id:' . $id));
        // the same page by its address: read again next time
        foreach (array_keys($this->pages) as $k) {
            if (str_starts_with($k, 'url:')) {
                unset($this->pages[$k]);
            }
        }
    }

    private static function host(string $url): string
    {
        $h = strtolower((string) (parse_url(str_contains($url, '://') ? $url : 'https://' . $url, PHP_URL_HOST) ?: ''));

        return preg_replace('/^www\./', '', $h);
    }
}
