<?php

namespace App\Services\Studio;

use App\Models\StudioSwipe;
use App\Models\StudioSwipeCategory;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The swipe file (2026-12-16): posts the admin saved from any social site with
 * the "DS AXIS Swipe File" Chrome extension (a Save button on each post, its
 * right-click menu, Alt+Shift+S, or its toolbar button), or by hand on Studio >
 * Swipe file, each with a screenshot of how it looked, its words, where it came
 * from, a category and a note.
 *
 * One save per post: a post saved again (the same cleaned address, or the same
 * words when the address could not be read) updates the first save.
 */
final class StudioSwipes
{
    /** Where a save can come from; "web" is any other site (the right-click menu, the toolbar button). */
    public const PLATFORMS = [
        'facebook' => ['label' => 'Facebook', 'icon' => 'bxl-facebook-circle', 'color' => '#1877f2'],
        'instagram' => ['label' => 'Instagram', 'icon' => 'bxl-instagram', 'color' => '#e1306c'],
        'linkedin' => ['label' => 'LinkedIn', 'icon' => 'bxl-linkedin-square', 'color' => '#0a66c2'],
        'x' => ['label' => 'X', 'icon' => 'bx-x-logo', 'color' => '#111111'],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bxl-tiktok', 'color' => '#111111'],
        'youtube' => ['label' => 'YouTube', 'icon' => 'bxl-youtube', 'color' => '#ff0000'],
        'reddit' => ['label' => 'Reddit', 'icon' => 'bxl-reddit', 'color' => '#ff4500'],
        'pinterest' => ['label' => 'Pinterest', 'icon' => 'bxl-pinterest', 'color' => '#e60023'],
        'threads' => ['label' => 'Threads', 'icon' => 'bx-at', 'color' => '#111111'],
        'web' => ['label' => 'Web page', 'icon' => 'bx-globe', 'color' => '#475569'],
    ];

    public const MEDIA_TYPES = ['text', 'image', 'photos', 'video', 'link'];

    public const FROM = ['button', 'menu', 'popup', 'shortcut', 'page'];

    /** The figures a save may carry, as the page showed them ("1.2K"). */
    public const STATS = ['likes', 'comments', 'shares', 'reposts', 'views', 'saves', 'score'];

    /** The most bytes a screenshot may have. */
    public const SHOT_MAX = 6 * 1024 * 1024;

    /** Query parameters that only say where a click came from: dropped, so the same post is the same address. */
    private const TRACKING = [
        'fbclid', 'gclid', 'mibextid', 'rdid', 'share_url', 'igsh', 'igshid', 'img_index', 'si', 'feature', 'ref', 'ref_src', 'ref_url',
        'src', 's', 't', 'pp', 'ab_channel', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_name',
        'trk', 'trackingId', 'lipi', 'midToken', 'midSig', 'trkEmail', 'eid', 'is_from_webapp', 'sender_device', 'web_id', 'share_app_id',
        'share_link_id', 'tt_from', 'u_code', 'user_id', 'sec_uid', 'checksum', 'refer', 'enter_from', 'embed_source', 'rid', 'sh',
        'invite_code', 'context', 'mweb_cta', 'mweb_cta_url', 'm', 'rr',
    ];

    /** On Facebook only these parameters name the post; everything else is tracking (__cft__, __tn__, ...). */
    private const FACEBOOK_KEEP = ['story_fbid', 'id', 'fbid', 'v', 'set', 'multi_permalinks'];

    public static function installed(): bool
    {
        return Schema::hasTable('studio_swipes') && Schema::hasTable('studio_swipe_categories') && Schema::hasTable('studio_swipe_settings');
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** "https://www.facebook.com/x/posts/1?__cft__=..#y" -> "https://www.facebook.com/x/posts/1"; null for anything not http(s). */
    public static function cleanUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (preg_match('/(^|\.)facebook\.com$/', $host)) {
            $host = 'www.facebook.com';
        } elseif (in_array($host, ['twitter.com', 'www.twitter.com', 'mobile.twitter.com', 'www.x.com', 'mobile.x.com'], true)) {
            $host = 'x.com';
        } elseif (in_array($host, ['instagram.com', 'm.instagram.com'], true)) {
            $host = 'www.instagram.com';
        } elseif (in_array($host, ['youtube.com', 'm.youtube.com'], true)) {
            $host = 'www.youtube.com';
        } elseif (in_array($host, ['reddit.com', 'old.reddit.com', 'new.reddit.com', 'np.reddit.com', 'm.reddit.com'], true)) {
            $host = 'www.reddit.com';
        } elseif (in_array($host, ['linkedin.com', 'm.linkedin.com'], true)) {
            $host = 'www.linkedin.com';
        } elseif ($host === 'threads.net' || $host === 'www.threads.com' || $host === 'threads.com') {
            $host = 'www.threads.net';
        }

        $query = [];
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $query);
            $isFacebook = $host === 'www.facebook.com';
            foreach (array_keys($query) as $k) {
                $name = (string) $k;
                if ($isFacebook ? ! in_array($name, self::FACEBOOK_KEEP, true) : (in_array($name, self::TRACKING, true) || str_starts_with($name, 'utm_') || str_starts_with($name, '__'))) {
                    unset($query[$k]);
                }
            }
            ksort($query);
        }
        $path = $parts['path'] ?? '/';
        $path = $path === '' ? '/' : $path;
        $out = strtolower($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path
            . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');

        return mb_substr($out, 0, 1000);
    }

    /** The one-save-per-post key: the cleaned address, or else the words. */
    public static function keyOf(?string $cleanUrl, ?string $text): ?string
    {
        if ($cleanUrl) {
            return hash('sha256', 'url:' . rtrim(strtolower($cleanUrl), '/'));
        }
        $words = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $text)));
        if (mb_strlen($words) < 20) {
            return null;
        }

        return hash('sha256', 'text:' . mb_substr($words, 0, 500));
    }

    /** The admin's categories with how many saves each holds, in their order. */
    public static function categories(int $userId): array
    {
        $counts = StudioSwipe::active()->forUser($userId)->whereNotNull('categoryId')
            ->selectRaw('categoryId, COUNT(*) as n')->groupBy('categoryId')->pluck('n', 'categoryId');

        return StudioSwipeCategory::active()->forUser($userId)->ordered()->get()
            ->map(fn ($c) => $c->toBrief((int) ($counts[$c->id] ?? 0)))->values()->all();
    }

    /** The admin's category named $name (any case), made when there is none. */
    public static function category(int $userId, string $name): StudioSwipeCategory
    {
        $name = Str::limit(trim(preg_replace('/\s+/u', ' ', $name)), 60, '');
        $existing = StudioSwipeCategory::active()->forUser($userId)->get()
            ->first(fn ($c) => mb_strtolower($c->name) === mb_strtolower($name));
        if ($existing) {
            return $existing;
        }
        $n = StudioSwipeCategory::forUser($userId)->count();

        return StudioSwipeCategory::create([
            'usersId' => $userId,
            'name' => $name,
            'color' => StudioSwipeCategory::COLORS[$n % count(StudioSwipeCategory::COLORS)],
            'sortOrder' => (int) StudioSwipeCategory::active()->forUser($userId)->max('sortOrder') + 1,
            'delete_status' => 'active',
        ]);
    }

    /** The admin's own category with this id, or null. */
    public static function ownCategory(int $userId, $id): ?StudioSwipeCategory
    {
        return $id ? StudioSwipeCategory::active()->forUser($userId)->where('id', (int) $id)->first() : null;
    }

    /**
     * Saves one post (or updates its earlier save). $in: platform, url, pageUrl,
     * authorName, authorUrl, title, text, note, mediaType, mediaUrl, postedAt,
     * stats, categoryId, newCategory (validated by the caller). $shot: the
     * screenshot's bytes. Returns [the save, true when it was saved before].
     */
    public static function save(int $userId, array $in, ?string $shot, string $from): array
    {
        $platform = array_key_exists((string) ($in['platform'] ?? ''), self::PLATFORMS) ? (string) $in['platform'] : 'web';
        $url = self::cleanUrl($in['url'] ?? null);
        $text = self::words($in['text'] ?? null, 20000);
        $key = self::keyOf($url, $text);

        $category = null;
        if (filled($in['newCategory'] ?? null)) {
            $category = self::category($userId, (string) $in['newCategory']);
        } elseif (filled($in['categoryId'] ?? null)) {
            $category = self::ownCategory($userId, $in['categoryId']);
        }

        $swipe = $key ? StudioSwipe::active()->forUser($userId)->where('urlKey', $key)->first() : null;
        $before = (bool) $swipe;
        $swipe = $swipe ?: new StudioSwipe(['usersId' => $userId, 'delete_status' => 'active']);

        $fill = [
            'platform' => $platform,
            'url' => $url,
            'urlKey' => $key,
            'pageUrl' => self::cleanUrl($in['pageUrl'] ?? null),
            'authorName' => self::words($in['authorName'] ?? null, 190, true),
            'authorUrl' => self::cleanUrl($in['authorUrl'] ?? null),
            'title' => self::words($in['title'] ?? null, 300, true),
            'text' => $text,
            'mediaType' => in_array($in['mediaType'] ?? null, self::MEDIA_TYPES, true) ? $in['mediaType'] : null,
            'mediaUrl' => self::cleanMediaUrl($in['mediaUrl'] ?? null),
            'postedAt' => self::when($in['postedAt'] ?? null),
            'stats' => self::stats($in['stats'] ?? null) ?: null,
            'savedFrom' => in_array($from, self::FROM, true) ? $from : 'button',
        ];
        if ($before) {
            // a second save keeps what the first one read and this one could not
            $fill = array_filter($fill, fn ($v) => $v !== null && $v !== '');
            unset($fill['savedFrom']);
        }
        $swipe->fill($fill);
        $swipe->categoryId = $category ? $category->id : null;
        if (array_key_exists('note', $in)) {
            $swipe->note = self::words($in['note'], 5000);
        }

        if ($shot !== null && ($size = @getimagesizefromstring($shot)) && in_array($size[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$size[2]];
            $path = StudioStorage::newPath($userId, $ext, 'swipes');
            StudioStorage::putBytes($path, $shot, image_type_to_mime_type($size[2]));
            $old = $swipe->shotPath;
            $swipe->shotPath = $path;
            $swipe->shotWidth = min(65535, (int) $size[0]);
            $swipe->shotHeight = min(65535, (int) $size[1]);
            if ($old && $old !== $path) {
                StudioStorage::delete($old);
            }
        }
        if ($before) {
            $swipe->updated_at = self::now();
        }
        $swipe->save();
        $swipe->setRelation('category', $category);

        return [$swipe, $before];
    }

    /** Removes a save (and its screenshot). */
    public static function remove(StudioSwipe $swipe): void
    {
        StudioStorage::delete($swipe->shotPath);
        $swipe->forceFill(['delete_status' => 'deleted', 'shotPath' => null, 'urlKey' => null])->save();
    }

    /** Which of these addresses are saved already: [address as given => {id, categoryId, category, note}]. */
    public static function savedOf(int $userId, array $urls): array
    {
        $keys = [];
        foreach (array_slice(array_values(array_filter($urls, 'is_string')), 0, 60) as $u) {
            if ($k = self::keyOf(self::cleanUrl($u), null)) {
                $keys[$k][] = $u;
            }
        }
        if (! $keys) {
            return [];
        }
        $out = [];
        $rows = StudioSwipe::active()->forUser($userId)->whereIn('urlKey', array_keys($keys))->with('category')->get();
        foreach ($rows as $row) {
            foreach ($keys[$row->urlKey] ?? [] as $u) {
                $out[$u] = [
                    'id' => (int) $row->id,
                    'categoryId' => $row->categoryId ? (int) $row->categoryId : null,
                    'category' => $row->category && $row->category->delete_status === 'active' ? $row->category->name : null,
                    'note' => (string) $row->note,
                ];
            }
        }

        return $out;
    }

    /** The AI post maker's prompt for "Make a post like this" (StudioMakeController, ?swipe=). */
    public static function brief(StudioSwipe $swipe): string
    {
        $where = (self::PLATFORMS[$swipe->platform]['label'] ?? 'the web') . ($swipe->authorName ? ' (by ' . $swipe->authorName . ')' : '');
        $words = trim((string) ($swipe->title ? $swipe->title . "\n" : '') . (string) $swipe->text);
        $out = 'Make a post inspired by one I saved from ' . $where . '. Keep what makes it work (the hook, the format, the flow), '
            . 'but write it for our company, about our own topic, in our own words. Do not copy it.';
        if ($words !== '') {
            $out .= "\n\nThe post:\n" . Str::limit($words, 1400);
        }
        if (trim((string) $swipe->note) !== '') {
            $out .= "\n\nWhy I saved it: " . Str::limit(trim((string) $swipe->note), 300);
        }

        return Str::limit($out, 2000, '');
    }

    // ------------------------------------------------------------------

    private static function words($value, int $max, bool $oneLine = false): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $s = str_replace(["\r\n", "\r"], "\n", (string) $value);
        $s = preg_replace('/[^\P{C}\n\t]/u', '', $s) ?? '';
        $s = $oneLine ? preg_replace('/\s+/u', ' ', $s) : preg_replace("/\n{3,}/", "\n\n", $s);
        $s = trim((string) $s);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function cleanMediaUrl($url): ?string
    {
        $url = trim((string) $url);

        return preg_match('#^https://#i', $url) ? mb_substr($url, 0, 1500) : null;
    }

    /** An ISO time or a time in ms since 1970, in Manila; null when unreadable or not plausible. */
    private static function when($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $at = is_numeric($value) ? Carbon::createFromTimestampMs((int) $value) : Carbon::parse((string) $value);
        } catch (\Throwable $e) {
            return null;
        }
        $at = $at->timezone('Asia/Manila');
        if ($at->year < 2004 || $at->gt(self::now()->addDay())) {
            return null;
        }

        return $at;
    }

    private static function stats($value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach (self::STATS as $k) {
            $v = $value[$k] ?? null;
            if ((is_string($v) || is_numeric($v)) && ($v = trim((string) $v)) !== '' && preg_match('/\d/', $v)) {
                $out[$k] = mb_substr($v, 0, 20);
            }
        }

        return $out;
    }
}
