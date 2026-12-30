<?php

namespace App\Services\Studio;

use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use Carbon\Carbon;

/**
 * 2026-12-30, the user: "not all posts that i have are counted correctly and being updated because
 * my latest posts are not really there". The posts on John Tugare's own Facebook profile go out
 * through the Sharer extension, and Facebook has no API for a profile's posts, so Studio > Results
 * had no numbers for them ("this platform gives Studio no numbers"). The extension reads them now
 * on the post's own page, with the post_metrics step the profile and group shares already use
 * (task id pm-tN, StudioGroupShares::metricsTask): 3 hours after the post went out, then on the
 * share settings' metrics days (1, 3 and 7), inside the sharing hours and the day's reads.
 * 2026-12-31, the user: "cant we use the extension to check these". A post whose own link the
 * extension could not read when it posted it (it links to facebook.com/me, its id is ext-N) is
 * looked for down the profile by its words (extension StudioGroupShares::FIND_AGENT, task.find),
 * read there, and keeps the link the extension finds for it. Only one with too few words to be
 * found by cannot be read: it says so.
 */
class StudioProfilePostReads
{
    public const PLATFORM = 'fbprofile';

    /** The first read, this long after the post went out. */
    public const FIRST_HOURS = 3;

    /** At most this many posts are asked for again by "Refresh numbers" (the reads share READS_PER_DAY). */
    public const ASK_MAX = 10;

    public const WAITING = 'Its numbers are read on Facebook by the Sharer extension (3 hours after it went out, then on the days set for reading numbers).';

    public const FINDING = 'Its own link was not read when it was posted, so the Sharer extension looks for it on your profile by its words (3 hours after it went out, then on the days set for reading numbers).';

    public const NO_LINK = 'The extension could not read this post\'s own link when it posted it, and it has too few words to be found on your profile by them, so its numbers cannot be read.';

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The post's own address on Facebook, or null when the extension did not get it. */
    public static function address(StudioPostTarget $t): ?string
    {
        if (str_starts_with((string) $t->externalId, 'ext-')) {
            return null;
        }

        return StudioGroupShares::permalink($t->externalUrl);
    }

    /** The admin's live profile posts of the last StudioInsights::DAYS days. */
    private static function live(int $uid, Carbon $now)
    {
        return StudioPostTarget::active()->where('platform', self::PLATFORM)->where('status', 'published')
            ->whereIn('postId', StudioPost::select('id')->where('usersId', $uid)->where('delete_status', 'active'))
            ->where('publishedAt', '>=', $now->copy()->subDays(StudioInsights::DAYS));
    }

    /** The ones read by their own link (it was read when they went out). */
    private static function withLink($q)
    {
        return $q->where('externalId', 'not like', 'ext-%')->where('externalUrl', 'like', 'https://%facebook.com/%');
    }

    /** (2026-12-31) No link of its own, but words enough to be found on the profile by them. */
    public static function findable(StudioPostTarget $t): bool
    {
        return ! self::address($t) && StudioGroupShares::findable($t->captionText());
    }

    /** It can be read: by its own link, or looked for by its words. */
    public static function readable(StudioPostTarget $t): bool
    {
        return self::address($t) !== null || self::findable($t);
    }

    /**
     * The next one due to be read (its time may still be ahead), after planning the first read of
     * the posts that went out since the last look. $find false (an older extension): only the ones
     * with their own link.
     */
    public static function next(StudioShareSetting $s, Carbon $now, bool $find = true): ?StudioPostTarget
    {
        $uid = (int) $s->usersId;
        foreach (self::live($uid, $now)->whereNull('metricsNextAt')->whereNull('metricsAt')->whereNull('metricsNote')->orderBy('id')->limit(20)->get() as $t) {
            if (! self::readable($t)) {
                $t->forceFill(['metricsNote' => self::NO_LINK])->save();
                continue;
            }
            $first = $t->publishedAt->copy()->addHours(self::FIRST_HOURS);
            $t->forceFill(['metricsNextAt' => $first->gt($now) ? $first : $now, 'metricsNote' => self::address($t) ? self::WAITING : self::FINDING])->save();
        }

        return self::live($uid, $now)->whereNotNull('metricsNextAt')->when(! $find, fn ($q) => self::withLink($q))
            ->orderBy('metricsNextAt')->orderBy('id')->first();
    }

    /** Posts to look for whose read is due (they wait for the newer extension). */
    public static function findsWaiting(int $uid, Carbon $now): bool
    {
        return self::live($uid, $now)->where('metricsNextAt', '<=', $now)
            ->where(fn ($q) => $q->where('externalId', 'like', 'ext-%')->orWhere('externalUrl', 'not like', 'https://%facebook.com/%')->orWhereNull('externalUrl'))
            ->exists();
    }

    /**
     * The step for the extension. `who` false: only the numbers (no list of who reacted or commented).
     * (2026-12-31) No link of its own: your profile is opened and the post looked for by its words.
     */
    public static function task(StudioPostTarget $t): array
    {
        $link = self::address($t);
        $task = ['id' => 'pm-t' . $t->id, 'type' => 'post_metrics', 'url' => (string) ($link ?: StudioGroupShares::PROFILE_URL), 'kind' => 'profile',
            'match' => StudioGroupShares::matchOf($t->captionText()), 'who' => false];

        return $link ? $task : $task + ['find' => true, 'depth' => StudioGroupShares::profileDepth((int) optional($t->post)->usersId, $t->publishedAt)];
    }

    /** The link the extension found for a post it looked for: a post on a profile no other post or share has, else null. */
    public static function foundLink(StudioPostTarget $t, $value): ?string
    {
        $u = StudioGroupShares::permalink($value);
        if (! $u || ! preg_match(StudioGroupShares::PROFILE_POST, $u) || str_starts_with(StudioExtensionPosts::externalIdOf($u, $t), 'ext-')) {
            return null;
        }
        $taken = StudioPostTarget::whereIn('platform', [self::PLATFORM, 'facebook'])->where('id', '!=', $t->id)->where('externalUrl', $u)->exists()
            || StudioProfileShare::where('permalink', $u)->exists();

        return $taken ? null : $u;
    }

    /**
     * When it is read next: the first of its read times (3 hours, then the metrics days after it
     * went out) after $after, or null when they are all past.
     */
    public static function nextRead(StudioPostTarget $t, StudioShareSetting $s, Carbon $after): ?Carbon
    {
        $base = $t->publishedAt ? $t->publishedAt->copy() : null;
        if (! $base) {
            return null;
        }
        $times = [$base->copy()->addHours(self::FIRST_HOURS)];
        foreach (StudioGroupShares::cfg($s)['metricsDays'] ?: [1, 3, 7] as $d) {
            $times[] = $base->copy()->addDays($d);
        }
        foreach ($times as $at) {
            if ($at->gt($after) && $at->lte($base->copy()->addDays(StudioInsights::DAYS))) {
                return $at;
            }
        }

        return null;
    }

    /** What the extension read (or why it could not). */
    public static function report(StudioShareSetting $s, StudioPostTarget $t, bool $ok, string $code, string $said, array $result): string
    {
        $now = self::now();
        $lookedFor = ! self::address($t);
        if (! $ok) {
            $gone = in_array($code, ['not_found', 'post_missing'], true);
            $next = $gone ? null : self::nextRead($t, $s, $now->copy()->addHours(6));
            $again = $next ? ' It ' . ($lookedFor ? 'looks' : 'tries') . ' again ' . $next->format('M j') . '.'
                : ($lookedFor ? ' "Refresh numbers" on Results asks for one more look.' : '');
            $note = $gone ? 'Facebook says this post is not there any more (deleted, or not visible to you), so its numbers are no longer read.'
                : ($code === 'not_found_here' ? 'The extension looked for it on your profile by its words and did not find it.'
                    : 'The extension could not read its numbers' . ($said !== '' ? ': ' . rtrim($said, '.') : '') . '.') . $again;
            $t->forceFill(['metricsNextAt' => $next, 'metricsNote' => mb_substr($note, 0, 300)])->save();

            return $said !== '' ? $said : ($gone ? 'The post is gone.' : 'The numbers could not be read.');
        }
        $num = fn ($v) => is_numeric($v) ? max(0, (int) $v) : null;
        // the same names as the platforms' numbers (StudioInsights): Facebook's reactions are kept as likes
        $read = ['likes' => $num($result['reactions'] ?? null), 'comments' => $num($result['comments'] ?? null),
            'shares' => $num($result['shares'] ?? null), 'views' => $num($result['views'] ?? null)];
        // (2026-12-31) found by its words: the link it has now, so the next reads open the post itself
        $link = $lookedFor ? self::foundLink($t, $result['permalink'] ?? null) : null;
        if ($link) {
            $t->forceFill(['externalUrl' => $link, 'externalId' => StudioExtensionPosts::externalIdOf($link, $t)])->save();
        }
        if (count(array_filter($read, fn ($v) => $v !== null)) === 0) {
            // found, its numbers not shown there: read on its own page at the next turn
            $next = $link ? $now : self::nextRead($t, $s, $now->copy()->addHours(6));
            $t->forceFill(['metricsNextAt' => $next, 'metricsNote' => $link ? self::WAITING : 'It was found on your profile, but its numbers did not show.'])->save();

            return $link ? 'Found it by its words; its numbers are read on its own page next.' : 'It was found, but its numbers did not show.';
        }
        $old = is_array($t->metrics) ? $t->metrics : [];
        $t->forceFill([
            // a number Facebook did not show this time keeps its last value
            'metrics' => array_merge($old, array_filter($read, fn ($v) => $v !== null)),
            'metricsAt' => $now,
            'metricsNote' => null,
            'metricsNextAt' => self::nextRead($t, $s, $now->copy()->addHour()),
        ])->save();

        return 'Numbers read: ' . ($read['likes'] ?? '–') . ' reactions, ' . ($read['comments'] ?? '–') . ' comments.';
    }

    /**
     * "Refresh numbers" on Studio > Results: the profile posts of the last $days not read in the
     * last 12 hours are read at the extension's next turns (ASK_MAX at most, newest first).
     * Returns how many wait for the extension now.
     */
    public static function ask(int $uid, int $days): int
    {
        $now = self::now();
        $list = self::live($uid, $now)->where('publishedAt', '>=', $now->copy()->subDays(min($days, StudioInsights::DAYS)))
            ->where(fn ($q) => $q->whereNull('metricsAt')->orWhere('metricsAt', '<', $now->copy()->subHours(12)))
            ->orderByDesc('publishedAt')->limit(100)->get()
            ->filter(fn (StudioPostTarget $t) => self::readable($t))->take(self::ASK_MAX);
        foreach ($list as $t) {
            if (! $t->metricsNextAt || $t->metricsNextAt->gt($now)) {
                $t->forceFill(['metricsNextAt' => $now])->save();
            }
        }

        return $list->count();
    }
}
