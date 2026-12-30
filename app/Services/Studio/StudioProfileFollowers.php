<?php

namespace App\Services\Studio;

use App\Models\FbfSelfStat;
use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioShareSetting;
use App\Services\FbFriends\FbFriends;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Studio > Page growth for the Facebook profile itself (2026-12-31, the user: "cant we use the
 * extension to check these"). Facebook has no API for a profile's followers, so the Sharer
 * extension reads them once a day on the profile (the friend finder's friend_self step, task
 * fm-<userId>, kept in fbf_self_stats), with the friend finder off too: then StudioGroupShares
 * hands the step out itself, inside the sharing hours. Each read becomes today's
 * studio_account_stats row of every "My Facebook profile" account of the admin (one profile for
 * every company: Page growth counts it once in its totals). Nothing before the first read can be had.
 */
final class StudioProfileFollowers
{
    public const PLATFORM = 'fbprofile';

    /** A read that brought no count is asked again after this many hours (the same day). */
    public const RETRY_HOURS = 3;

    public static function installed(): bool
    {
        return FbFriends::installed() && StudioAccountStats::installed();
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The admin's "My Facebook profile" accounts, of the companies that post there. */
    public static function accounts(int $uid)
    {
        return StudioAccount::active()->where('platform', self::PLATFORM)->where('usersId', $uid)->with('brand')->get()
            ->filter(fn (StudioAccount $a) => ! $a->brand || $a->brand->usesPlatform(self::PLATFORM))->values();
    }

    /**
     * Today's read, when the friend finder has no work (it reads the profile itself then, in its own
     * pace): inside the sharing hours, a few minutes after any other step, never while the friend
     * finder is paused by a Facebook limit. Null when it is not due.
     */
    public static function task(StudioShareSetting $ss, Carbon $now): ?array
    {
        if (! self::installed() || ! FbFriends::agentCan($ss) || FbFriends::hasWork($ss) || ! $ss->inWindow($now)) {
            return null;
        }
        $uid = (int) $ss->usersId;
        if (self::accounts($uid)->isEmpty()) {
            return null;
        }
        $f = FbFriends::settings($uid);
        if (($f->pausedUntil && $f->pausedUntil->gt($now))
            || FbfSelfStat::forUser($uid)->where('day', $now->format('Y-m-d'))->whereNotNull('followers')->exists()
            || ($f->selfCheckedAt && $f->selfCheckedAt->gt($now->copy()->subHours(self::RETRY_HOURS)))) {
            return null;
        }
        $last = (int) Cache::get(StudioGroupShares::key($ss, 'last'), 0);
        if ($last && $last + StudioGroupShares::READ_GAP_MINUTES * 60 > $now->getTimestamp()) {
            return null;
        }
        $f->forceFill(['selfCheckedAt' => $now])->save();

        return ['task' => ['id' => 'fm-' . $uid, 'type' => 'friend_self', 'url' => StudioGroupShares::PROFILE_URL], 'wait' => 60,
            'message' => 'Reading your profile\'s followers for Page growth'];
    }

    /** What Page growth reads for the account (StudioAccountStats::read): [values, note]. */
    public static function forStudio(StudioAccount $a, Carbon $now): array
    {
        if (self::installed()) {
            $row = FbfSelfStat::forUser($a->usersId)->where('day', $now->format('Y-m-d'))->first();
            if ($row && $row->followers !== null) {
                return [['followers' => (int) $row->followers], null];
            }
        }

        return [[], 'Facebook has no API for a profile\'s followers: the Sharer extension reads them on your profile once a day, in your sharing hours (version '
            . FbFriends::MIN_AGENT . ' or newer). Today\'s count comes in then.'];
    }

    /** The extension's read (FbFriends::reportSelf): today's Page growth row of each of the admin's profile accounts. */
    public static function store(int $uid, ?int $followers, Carbon $now): int
    {
        if ($followers === null || ! StudioAccountStats::installed()) {
            return 0;
        }
        $n = 0;
        foreach (self::accounts($uid) as $a) {
            $row = StudioAccountStat::where('accountId', $a->id)->whereDate('statDate', $now->toDateString())->first()
                ?? new StudioAccountStat(['accountId' => $a->id, 'statDate' => $now->toDateString()]);
            $row->fill(['usersId' => $a->usersId, 'brandId' => $a->brandId, 'platform' => self::PLATFORM, 'followers' => $followers,
                'note' => null, 'readAt' => $now, 'attempts' => 0, 'nextTryAt' => null, 'delete_status' => 'active']);
            $row->save();
            $n++;
        }

        return $n;
    }
}
