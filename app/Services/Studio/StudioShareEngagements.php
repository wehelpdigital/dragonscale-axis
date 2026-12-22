<?php

namespace App\Services\Studio;

use App\Models\StudioShareEngagement;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Who is behind a group or profile share's numbers (2026-12-23). The user: "in the group
 * campaign, it says 2 interactions ... it says 2 comments but no way to see those
 * comments (of course we need to see those as well) and so on".
 *
 * The Sharer extension (AGENT, 1.11.0) reads, with a share's numbers (post_metrics, 1, 3
 * and 7 days after it went out, or when the admin asks): the comments under it
 * (commentList: who, the words, when Facebook said, the comment's own link, whether it is
 * a reply or has a photo), the kinds of reactions (reactionKinds: {like: 3, love: 1}), and
 * the people in Facebook's own "who reacted" and "who shared" lists (reactorList,
 * sharerList). keep() stores them in studio_share_engagements, one row per comment or
 * person per share; a later read updates the row. Only facebook.com links are kept.
 */
class StudioShareEngagements
{
    /**
     * The Sharer extension version that reads the comments and the people (1.11.0), of the post
     * itself only (1.11.1, 2026-12-23: 1.11.0 could keep another post's comments).
     */
    public const AGENT = '1.11.1';

    public const COMMENTS_MAX = 100;

    public const PEOPLE_MAX = 60;

    public const TEXT_MAX = 3000;

    public const KINDS = ['like' => 'Like', 'love' => 'Love', 'care' => 'Care', 'haha' => 'Haha', 'wow' => 'Wow', 'sad' => 'Sad', 'angry' => 'Angry'];

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = Schema::hasTable('studio_share_engagements');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether a read's result carries the comments and people (an extension of AGENT or later). */
    public static function hasDetails(array $result): bool
    {
        return array_key_exists('commentList', $result) || array_key_exists('reactorList', $result) || array_key_exists('sharerList', $result);
    }

    /** {like: 3, love: 1}: the kinds of reactions Facebook showed, or null. */
    public static function kinds($raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $out = [];
        foreach (self::KINDS as $k => $label) {
            if (isset($raw[$k]) && is_numeric($raw[$k]) && (int) $raw[$k] > 0) {
                $out[$k] = min(10000000, (int) $raw[$k]);
            }
        }

        return $out ?: null;
    }

    /**
     * Keeps the comments and people of one read. Returns [comments, people] kept.
     *
     * @param  string  $type  group | profile
     */
    public static function keep(int $uid, string $type, int $shareId, array $result, ?Carbon $now = null): array
    {
        if (! self::installed()) {
            return [0, 0];
        }
        $now = $now ?: Carbon::now('Asia/Manila');
        $rows = [];
        foreach (array_slice(array_values((array) ($result['commentList'] ?? [])), 0, self::COMMENTS_MAX) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $name = self::line($c['name'] ?? '', 190);
            $text = self::words($c['text'] ?? '');
            $media = ! empty($c['media']);
            if ($name === '' || ($text === '' && ! $media)) {
                continue;
            }
            $id = preg_match('/^\d{3,30}$/', (string) ($c['id'] ?? '')) ? (string) $c['id'] : null;
            $key = self::personKey($c['key'] ?? null);
            $rows[] = [
                'kind' => 'comment',
                'itemKey' => $id ? 'c' . $id : 'h' . sha1(mb_strtolower($name) . '|' . $text . '|' . ($media ? 'm' : '')),
                'personKey' => $key,
                'name' => $name,
                'profileUrl' => self::fbUrl($c['url'] ?? null) ?: ($key ? self::profileUrl($key) : null),
                'text' => $text !== '' ? $text : null,
                'isReply' => ! empty($c['reply']),
                'hasMedia' => $media,
                'likes' => isset($c['likes']) && is_numeric($c['likes']) ? max(0, min(10000000, (int) $c['likes'])) : null,
                'whenText' => self::line($c['when'] ?? '', 40) ?: null,
                'url' => self::fbUrl($c['link'] ?? null),
            ];
        }
        foreach (['reactorList' => 'reaction', 'sharerList' => 'share'] as $field => $kind) {
            foreach (array_slice(array_values((array) ($result[$field] ?? [])), 0, self::PEOPLE_MAX) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $name = self::line($p['name'] ?? '', 190);
                if ($name === '') {
                    continue;
                }
                $key = self::personKey($p['key'] ?? null);
                $reaction = is_string($p['reaction'] ?? null) && isset(self::KINDS[$p['reaction']]) ? $p['reaction'] : null;
                $rows[] = [
                    'kind' => $kind,
                    'itemKey' => $key ? 'p' . $key : 'h' . sha1(mb_strtolower($name)),
                    'personKey' => $key,
                    'name' => $name,
                    'profileUrl' => self::fbUrl($p['url'] ?? null) ?: ($key ? self::profileUrl($key) : null),
                    'reaction' => $reaction,
                ];
            }
        }

        $have = StudioShareEngagement::where('shareType', $type)->where('shareId', $shareId)->get()->keyBy(fn ($e) => $e->kind . ':' . $e->itemKey);
        $counts = ['comment' => 0, 'people' => 0];
        $done = [];
        foreach ($rows as $r) {
            $k = $r['kind'] . ':' . $r['itemKey'];
            if (isset($done[$k])) {
                continue;
            }
            $done[$k] = true;
            $old = $have->get($k);
            if ($old) {
                // a later read: newer words and counts, a link it lacked; the reaction once known stays
                $old->update(array_filter($r, fn ($v) => $v !== null) + ['lastSeenAt' => $now, 'delete_status' => 'active']);
            } else {
                StudioShareEngagement::create($r + ['usersId' => $uid, 'shareType' => $type, 'shareId' => $shareId,
                    'firstSeenAt' => $now, 'lastSeenAt' => $now, 'delete_status' => 'active']);
            }
            $counts[$r['kind'] === 'comment' ? 'comment' : 'people']++;
        }

        return [$counts['comment'], $counts['people']];
    }

    /** The kept rows of some shares, by share id. */
    public static function forShares(string $type, array $shareIds, array $kinds = StudioShareEngagement::KINDS): Collection
    {
        if (! self::installed() || ! $shareIds) {
            return collect();
        }

        return StudioShareEngagement::active()->where('shareType', $type)->whereIn('shareId', $shareIds)->whereIn('kind', $kinds)
            ->orderBy('firstSeenAt')->orderBy('id')->get()->groupBy('shareId');
    }

    /** How many comments / people are kept for some shares: [shareId => [comment => n, reaction => n, share => n]]. */
    public static function counts(string $type, array $shareIds): array
    {
        if (! self::installed() || ! $shareIds) {
            return [];
        }
        $out = [];
        $rows = StudioShareEngagement::active()->where('shareType', $type)->whereIn('shareId', $shareIds)
            ->selectRaw('shareId, kind, count(*) as n')->groupBy('shareId', 'kind')->get();
        foreach ($rows as $r) {
            $out[(int) $r->shareId][$r->kind] = (int) $r->n;
        }

        return $out;
    }

    /** One comment or person for the page. */
    public static function view(StudioShareEngagement $e): array
    {
        return [
            'id' => $e->id,
            'kind' => $e->kind,
            'name' => $e->name,
            'profileUrl' => $e->profileUrl,
            'reaction' => $e->reaction,
            'reactionLabel' => $e->reaction ? (self::KINDS[$e->reaction] ?? null) : null,
            'text' => $e->text,
            'isReply' => (bool) $e->isReply,
            'hasMedia' => (bool) $e->hasMedia,
            'likes' => $e->likes,
            'whenText' => $e->whenText,
            'url' => $e->url,
            'seenAt' => optional($e->firstSeenAt)->format('M j, g:i A'),
        ];
    }

    // ------------------------------------------------------------------

    /** A Facebook address made safe to show: https://www.facebook.com/<path> with only the ids that matter. */
    public static function fbUrl($url): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2000) {
            return null;
        }
        $p = parse_url($url);
        if (! $p || ! in_array(strtolower($p['scheme'] ?? ''), ['https', 'http'], true)
            || ! preg_match('/(^|\.)facebook\.com$/i', (string) ($p['host'] ?? ''))) {
            return null;
        }
        $path = preg_replace('#[^A-Za-z0-9._~/%-]#', '', (string) ($p['path'] ?? '/'));
        $keep = [];
        parse_str((string) ($p['query'] ?? ''), $q);
        foreach (['id', 'story_fbid', 'comment_id', 'reply_comment_id'] as $k) {
            if (isset($q[$k]) && is_string($q[$k]) && preg_match('/^[A-Za-z0-9_]{1,40}$/', $q[$k])) {
                $keep[$k] = $q[$k];
            }
        }
        $out = 'https://www.facebook.com' . ($path !== '' && $path[0] === '/' ? $path : '/' . $path) . ($keep ? '?' . http_build_query($keep) : '');

        return mb_substr($out, 0, 500);
    }

    public static function personKey($k): ?string
    {
        return is_string($k) && preg_match('/^[A-Za-z0-9.]{1,60}$/', $k) ? $k : null;
    }

    private static function profileUrl(string $key): string
    {
        return ctype_digit($key) ? 'https://www.facebook.com/profile.php?id=' . $key : 'https://www.facebook.com/' . $key;
    }

    /** One line of plain text. */
    private static function line($s, int $max): string
    {
        $s = is_scalar($s) ? (string) $s : '';
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';

        return trim(mb_substr(preg_replace('/\s+/u', ' ', $s) ?? '', 0, $max));
    }

    /** A comment's words: line breaks kept, at most two in a row. */
    private static function words($s): string
    {
        $s = is_scalar($s) ? (string) $s : '';
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $s) ?? '';
        $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? '';

        return trim(mb_substr($s, 0, self::TEXT_MAX));
    }
}
