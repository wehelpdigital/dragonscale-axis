<?php

namespace App\Modules\SeoManager\Services\Desktop\Content;

use App\Modules\SeoManager\Models\SeoPageChange;
use App\Support\RgDb;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * TouristGuide.ph's blog posts (rg_blog_posts, on the Resort Guru connection), for the articles the
 * content growth writes (Services\Growth): a new post is added as published, kept with what it was
 * (SeoPageChange, store "tgblog"), and Undo makes it a draft again. The live site shows it after its
 * next database sync (rg:cloud-sync-db on the site).
 *
 * Only reachable by its key (ContentStore::byKey): ContentStore::for gives TouristGuide.ph no store, so
 * the desktop app keeps changing that site's code, not its posts.
 */
final class TgBlogPosts extends ContentStore
{
    const LIVE = 'https://touristguide.ph';
    const FIELDS = ['title', 'subtitle', 'slug', 'excerpt', 'tldr', 'content_html', 'cover_path', 'meta_title', 'meta_description', 'tags', 'wwww_json'];
    const MAX = ['title' => 255, 'subtitle' => 300, 'slug' => 190, 'excerpt' => 500, 'tldr' => 1500, 'cover_path' => 500, 'meta_title' => 255, 'meta_description' => 500, 'tags' => 500];

    public static function ready(): bool
    {
        try {
            return RgDb::schema()->hasTable('rg_blog_posts');
        } catch (\Throwable) {
            return false;
        }
    }

    public function key(): string
    {
        return 'tgblog';
    }

    public function repoFolder(): ?string
    {
        return null;
    }

    public function find(string $url): ?int
    {
        if (!preg_match('#^/?blog/([a-z0-9]+(?:-[a-z0-9]+)*)/?$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
            return null;
        }
        $id = RgDb::table('rg_blog_posts')->where('slug', $m[1])->where('status', 'published')->value('id');

        return $id ? (int) $id : null;
    }

    public function file(int $id): ?string
    {
        $slug = RgDb::table('rg_blog_posts')->where('id', $id)->value('slug');

        return $slug ? 'blog/' . $slug . '.json' : null;
    }

    public function pages(int $after, ?string $since, int $n): array
    {
        return ['pages' => [], 'gone' => [], 'next' => null];   // the desktop app does not edit these
    }

    public static function url(string $slug): string
    {
        return self::LIVE . '/blog/' . $slug;
    }

    /** A new post only ($id null): the content growth adds, it does not rewrite posts people wrote. */
    public function save(string $file, string $json, ?int $id, ?string $v, string $who, bool $dry = false): array
    {
        if ($id) {
            throw new ContentError([$file . ': DS AXIS only adds new blog posts on TouristGuide.ph.']);
        }
        $in = json_decode($json, true);
        if (!is_array($in)) {
            throw new ContentError([$file . ' is not valid JSON.']);
        }
        $p = $this->clean($file, $in);
        $out = ['id' => 0, 'url' => self::url($p['slug']), 'title' => $p['title'], 'isNew' => true, 'before' => null, 'after' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'v' => self::version($p)];
        if ($dry) {
            return $out;
        }
        $now = now();
        $extra = array_filter(['published_at' => $now, 'author_id' => $in['authorId'] ?? null], fn ($v, $f) => $v !== null && RgDb::schema()->hasColumn('rg_blog_posts', $f), ARRAY_FILTER_USE_BOTH);
        $set = array_intersect_key($p, array_flip($this->columns())) + ['status' => 'published'] + $extra + ['created_at' => $now, 'updated_at' => $now];
        $out['id'] = (int) RgDb::table('rg_blog_posts')->insertGetId($set);
        $back = RgDb::table('rg_blog_posts')->where('id', $out['id'])->first();
        if (!$back || self::version(self::shape($back)) !== self::version(array_intersect_key($p, array_flip($this->columns())))) {
            RgDb::table('rg_blog_posts')->where('id', $out['id'])->delete();
            throw new RuntimeException($file . ' did not read back as it was written. Nothing was added.');
        }

        return $out;
    }

    private function columns(): array
    {
        static $have = null;

        return $have ??= array_values(array_filter(self::FIELDS, fn ($f) => RgDb::schema()->hasColumn('rg_blog_posts', $f)));
    }

    private function clean(string $file, array $in): array
    {
        $bad = [];
        $p = [];
        foreach (self::FIELDS as $f) {
            $v = $in[$f] ?? null;
            $p[$f] = $f === 'wwww_json' ? ($v ? json_encode($v, JSON_UNESCAPED_UNICODE) : null) : (is_scalar($v) ? trim((string) $v) : null);
            if (isset(self::MAX[$f]) && mb_strlen((string) $p[$f]) > self::MAX[$f]) {
                $bad[] = $f . ' has ' . mb_strlen((string) $p[$f]) . ' characters, at most ' . self::MAX[$f] . '.';
            }
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $p['slug'])) {
            $bad[] = 'The slug must be small letters, numbers and single dashes.';
        } elseif (RgDb::table('rg_blog_posts')->where('slug', $p['slug'])->exists()) {
            $bad[] = 'The address /blog/' . $p['slug'] . ' is taken. Use another slug.';
        }
        foreach (['title', 'excerpt', 'content_html', 'meta_title', 'meta_description'] as $f) {
            if ((string) $p[$f] === '') {
                $bad[] = $f . ' is empty.';
            }
        }
        if (preg_match('#<\s*(script|iframe|object|embed|form|style)\b|\son\w+\s*=|javascript:#i', (string) $p['content_html'], $m)) {
            $bad[] = 'The text has something a blog post may not have (' . $m[0] . ').';
        }
        if ($bad) {
            throw new ContentError(array_map(fn ($x) => $file . ': ' . $x, $bad));
        }
        $p['slug'] = Str::lower($p['slug']);

        return $p;
    }

    private static function shape(object $r): array
    {
        $p = [];
        foreach (self::FIELDS as $f) {
            if (property_exists($r, $f)) {
                $p[$f] = $r->$f === null ? null : (string) $r->$f;
            }
        }

        return $p;
    }

    private static function version(array $p): string
    {
        ksort($p);
        // (2026-12-24) wwww_json is a JSON column: MySQL keeps it its own way (a space after each ":" and ",", its keys
        // in its own order), so it is compared as what it says. Every post DS AXIS added was refused as "did not read back".
        if (isset($p['wwww_json']) && is_array($j = json_decode((string) $p['wwww_json'], true))) {
            $p['wwww_json'] = json_encode(self::sorted($j), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return sha1((string) json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $p), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sorted(array $a): array
    {
        if (!array_is_list($a)) {
            ksort($a);
        }

        return array_map(fn ($v) => is_array($v) ? self::sorted($v) : $v, $a);
    }

    /**
     * A new post DS AXIS wrote, made to fit before it is saved (2026-12-24): an address that is taken
     * another, an empty Google title / description / first paragraph filled from the others, texts cut
     * to what fits. [the post, what was changed]
     */
    public function fit(array $p): array
    {
        $did = [];
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $slug = $str($p['slug'] ?? '');
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) && RgDb::table('rg_blog_posts')->where('slug', $slug)->exists()) {
            $base = mb_substr($slug, 0, 180);
            for ($i = 2; $i < 60 && RgDb::table('rg_blog_posts')->where('slug', $base . '-' . $i)->exists(); $i++) {
            }
            $p['slug'] = $base . '-' . $i;
            $did[] = 'a free address (/blog/' . $p['slug'] . ')';
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($p['content_html'] ?? ''))));
        $fill = ['title' => [$str($p['title'] ?? ''), $str($p['meta_title'] ?? '')], 'meta_title' => [$str($p['meta_title'] ?? ''), $str($p['title'] ?? '')],
            'excerpt' => [$str($p['excerpt'] ?? ''), $str($p['meta_description'] ?? ''), $text], 'meta_description' => [$str($p['meta_description'] ?? ''), $str($p['excerpt'] ?? ''), $text]];
        foreach ($fill as $f => $from) {
            $v = (string) (array_values(array_filter($from, 'strlen'))[0] ?? '');
            if ($v !== $str($p[$f] ?? '')) {
                $did['words'] = 'an empty title, Google title, description or first paragraph filled in';
            }
            $p[$f] = $v;
        }
        foreach (self::MAX as $f => $max) {
            if ($f !== 'slug' && is_scalar($p[$f] ?? null) && mb_strlen(trim((string) $p[$f])) > $max) {
                $p[$f] = AneePages::cutWords(trim((string) $p[$f]), $max);
                $did['long'] = 'texts cut to what fits';
            }
        }

        return [$p, array_values($did)];
    }

    public function undo(SeoPageChange $change, string $who): void
    {
        $row = RgDb::table('rg_blog_posts')->where('id', $change->pageId)->first();
        if (!$row) {
            throw new RuntimeException('This blog post is not there any more.');
        }
        $after = (array) json_decode((string) $change->after, true);
        $now = self::shape($row);
        if (self::version(array_intersect_key($now, $after)) !== self::version(array_intersect_key($after, $now))) {
            throw new RuntimeException('The post was changed since; undoing would lose that change. Edit it in TouristGuide.ph > Blog.');
        }
        RgDb::table('rg_blog_posts')->where('id', $row->id)->update(['status' => 'draft', 'updated_at' => now()]);   // a draft, not deleted: nothing written is lost
    }

    public function diff(SeoPageChange $change): array
    {
        $b = (array) json_decode((string) $change->after, true);
        $out = [];
        foreach (['title' => 'Heading', 'meta_title' => 'Google title', 'meta_description' => 'Google description', 'excerpt' => 'First paragraph', 'cover_path' => 'Main picture'] as $f => $label) {
            if (($b[$f] ?? null) !== null) {
                $out[] = ['what' => $label, 'before' => null, 'after' => $b[$f]];
            }
        }

        return $out;
    }
}
