<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinMyStat;
use App\Models\LinkedinSetting;
use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's own LinkedIn follower and connection counts, for Studio > Page growth
 * (2026-12-14: "linkedin follower count are not tracked down").
 *
 * Why the extension: LinkedIn's API gives a member's follower count only through
 * GET /rest/memberFollowersCount?q=me, which needs r_member_profileAnalytics (the Community
 * Management API, for approved apps). Studio's LinkedIn sign-in (openid, profile, email,
 * w_member_social) cannot read it. So the LinkedIn extension (1.8.0) reads it once a day from
 * the admin's own signed-in LinkedIn (task read_my_stats: LinkedIn's own web API first, the
 * profile page as a fallback), inside the active hours, like every other step.
 *
 * Each read: linkedin_settings.myFollowers / myConnections / myStatsAt, a linkedin_my_stats
 * row for the day, and today's studio_account_stats row (followers) of every Studio "linkedin"
 * account of the same admin (the LinkedIn profile is shared by every company), so Page growth
 * keeps a history from the first read on (nothing before it can be had).
 */
final class LinkedinMyStats
{
    /** A failed read is tried again after this many hours (the same day). */
    public const RETRY_HOURS = 3;

    public static function installed(): bool
    {
        try {
            return Schema::hasTable('linkedin_my_stats') && Schema::hasTable('linkedin_settings') && Schema::hasColumn('linkedin_settings', 'myStatsAt');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether today's read is due (asked inside the active hours by LinkedinPlanner). */
    public static function due(LinkedinSetting $s, Carbon $now): bool
    {
        if (! LinkedinFlows::supported($s) || ! $s->meProfileId || ! self::installed()) {
            return false;
        }
        $today = $now->copy()->startOfDay();
        if ($s->myStatsAt && $s->myStatsAt->gte($today)) {
            return false;
        }

        return ! $s->myStatsTriedAt || $s->myStatsTriedAt->lt($now->copy()->subHours(self::RETRY_HOURS));
    }

    /** The extension's read: kept, and given to Studio > Page growth. */
    public static function store(LinkedinSetting $s, array $r, Carbon $now): void
    {
        $followers = self::count($r['followers'] ?? null);
        $connections = self::count($r['connections'] ?? null);
        if ($followers === null && $connections === null) {
            self::failed($s, 'LinkedIn showed no follower or connection count.', $now);

            return;
        }
        $s->forceFill([
            'myFollowers' => $followers ?? $s->myFollowers,
            'myConnections' => $connections ?? $s->myConnections,
            'myStatsAt' => $now,
            'myStatsNote' => null,
        ])->save();
        $via = in_array($r['via'] ?? null, ['api', 'page'], true) ? $r['via'] : null;
        $row = LinkedinMyStat::where('usersId', $s->usersId)->whereDate('statDate', $now->toDateString())->first()
            ?? new LinkedinMyStat(['usersId' => $s->usersId, 'statDate' => $now->toDateString(), 'delete_status' => 'active']);
        $row->fill(['followers' => $followers ?? $row->followers, 'connections' => $connections ?? $row->connections, 'via' => $via, 'readAt' => $now]);
        $row->save();
        self::toStudio($s, $followers, $now);
    }

    public static function failed(LinkedinSetting $s, string $why, Carbon $now): void
    {
        $s->forceFill(['myStatsTriedAt' => $now, 'myStatsNote' => mb_substr($why, 0, 300)])->save();
    }

    /** Today's Page growth row of each of the admin's Studio LinkedIn profiles. */
    public static function toStudio(LinkedinSetting $s, ?int $followers, Carbon $now): int
    {
        if ($followers === null || ! self::studioInstalled()) {
            return 0;
        }
        $n = 0;
        foreach (StudioAccount::active()->where('platform', 'linkedin')->get() as $a) {
            $mine = self::settingFor($a);
            if (! $mine || (int) $mine->id !== (int) $s->id) {
                continue;
            }
            $row = StudioAccountStat::where('accountId', $a->id)->whereDate('statDate', $now->toDateString())->first()
                ?? new StudioAccountStat(['accountId' => $a->id, 'statDate' => $now->toDateString()]);
            $row->fill(['usersId' => $a->usersId, 'brandId' => $a->brandId, 'platform' => 'linkedin', 'followers' => $followers,
                'note' => null, 'readAt' => $now, 'attempts' => 0, 'nextTryAt' => null, 'delete_status' => 'active']);
            $row->save();
            $n++;
        }

        return $n;
    }

    /**
     * What Page growth reads for a Studio "linkedin" account (StudioAccountStats::read):
     * [values, note], from the extension's latest read.
     */
    public static function forStudio(StudioAccount $a, Carbon $now): array
    {
        if (! self::installed()) {
            return [[], 'The LinkedIn module is not set up here, so there is no follower count yet. It comes from LinkedIn > Settings > Chrome extension (version ' . LinkedinFlows::EXTENSION_VERSION . ').'];
        }
        $s = self::settingFor($a);
        if (! $s || ! $s->agentTokenHash) {
            return [[], 'Your follower count is read by the LinkedIn module\'s Chrome extension: connect it in LinkedIn > Settings (version ' . LinkedinFlows::EXTENSION_VERSION . ').'];
        }
        if (! LinkedinFlows::supported($s)) {
            return [[], 'Needs the LinkedIn extension ' . LinkedinFlows::EXTENSION_VERSION . ' (connected: ' . ($s->agentVersion ?: 'none') . '): download it in LinkedIn > Settings and reload it in Chrome.'];
        }
        if ($s->myStatsAt && $s->myStatsAt->isSameDay($now) && $s->myFollowers !== null) {
            return [['followers' => (int) $s->myFollowers], null];
        }

        return [[], 'Read once a day by the LinkedIn extension in your active hours; today\'s count comes in then.'
            . ($s->myStatsNote ? ' Last try: ' . $s->myStatsNote : '')];
    }

    /**
     * The LinkedIn settings the account's numbers come from: its admin's, else the only one with the
     * extension; (2026-12-31: each admin's LinkedIn profile is their own) never someone else's once
     * more than one admin has a LinkedIn profile in Studio.
     */
    public static function settingFor(StudioAccount $a): ?LinkedinSetting
    {
        $own = LinkedinSetting::active()->where('usersId', $a->usersId)->first();
        if ($own && $own->agentTokenHash) {
            return $own;
        }
        if (StudioAccount::active()->where('platform', 'linkedin')->whereNotNull('usersId')->distinct()->count('usersId') > 1) {
            return $own;
        }
        $withAgent = LinkedinSetting::active()->whereNotNull('agentTokenHash')->limit(2)->get();

        return $withAgent->count() === 1 ? $withAgent->first() : $own;
    }

    private static function studioInstalled(): bool
    {
        try {
            return Schema::hasTable('studio_accounts') && Schema::hasTable('studio_account_stats');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function count($v): ?int
    {
        if (is_numeric($v) && (int) $v >= 0 && (int) $v < 1000000000) {
            return (int) $v;
        }

        return null;
    }
}
