<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Schema;

/**
 * Small shared answers about LinkedIn flows, for the planner, the results, the daily plan,
 * Engage and the pages: is any flow on, which people are in a live flow, can the connected
 * extension do the new steps.
 *
 * How flows and campaigns share people: a campaign keeps finding people (its search) as
 * today. A flow whose Start picks campaign people takes them one by one (Start's "a day");
 * such a person's linkedin_prospects.flowRunId is set and stays set, and from then on the
 * campaign's own connect requests, welcome messages, follow-ups and withdrawals leave them
 * alone (the flow does those, its own way). Engage does not comment on anyone in a live
 * flow. With every flow off nothing changes: flows are off until switched on.
 */
final class LinkedinFlows
{
    /** The extension that can view a profile, follow, like a post and read my follower count. */
    public const EXTENSION_VERSION = '1.8.0';

    /** At most this many of each a day, from all flows together (on top of the random pause after each). */
    public const VIEWS_A_DAY = 40;

    public const FOLLOWS_A_DAY = 15;

    public const LIKES_A_DAY = 30;

    /** A flow's LinkedIn step that failed this many times is given up (the person then needs you). */
    public const MAX_RETRIES = 3;

    public static function installed(): bool
    {
        static $ok = null;
        if ($ok === null || ! $ok) {
            $ok = Schema::hasTable('linkedin_flows') && Schema::hasTable('linkedin_flow_runs') && Schema::hasTable('linkedin_flow_actions');
        }

        return $ok;
    }

    /** Whether any of the admin's flows is switched on. */
    public static function anyOn(int $userId): bool
    {
        return self::installed() && LinkedinFlow::active()->forUser($userId)->on()->exists();
    }

    /** Whether the connected extension can do the steps 1.8.0 brought (view, follow, like, my numbers). */
    public static function supported(LinkedinSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::EXTENSION_VERSION, '>=');
    }

    /** The profile ids of people in a live flow run (a sub-select for whereNotIn). */
    public static function liveProfileIds(int $userId)
    {
        return LinkedinFlowRun::where('usersId', $userId)->whereNotNull('activeKey')->select('profileId');
    }

    /** A query without the people in a live flow run (Engage leaves them to their flow). */
    public static function withoutLive($query, int $userId, string $column = 'profileId')
    {
        return self::installed() ? $query->whereNotIn($column, self::liveProfileIds($userId)) : $query;
    }

    public static function isLive(int $userId, ?string $profileId): bool
    {
        return $profileId !== null && $profileId !== '' && self::installed()
            && LinkedinFlowRun::where('activeKey', LinkedinFlowRun::key($userId, $profileId))->exists();
    }

    /** Whether this person was ever in a flow (they never go in again). */
    public static function wasIn(int $userId, string $profileId): bool
    {
        return LinkedinFlowRun::where('usersId', $userId)->where('profileId', $profileId)->exists();
    }

    /** The kinds of step used by the flows that are on. */
    public static function kindsOn(int $userId): array
    {
        if (! self::installed()) {
            return [];
        }
        $kinds = [];
        foreach (LinkedinFlow::active()->forUser($userId)->on()->pluck('graph') as $graph) {
            $kinds = array_merge($kinds, LinkedinFlowGraph::from($graph)->kinds());
        }

        return array_values(array_unique($kinds));
    }

    /**
     * What the flows that are on need from today's random plan (LinkedinDailyPlan): connect
     * request times (a "Send a connect request" step) and comment times ("Comment on their
     * recent post"), even with Outreach or Engage switched off.
     *
     * @return array{invites: bool, comments: bool}
     */
    public static function planNeeds(int $userId): array
    {
        $kinds = self::kindsOn($userId);

        return ['invites' => in_array('connect', $kinds, true), 'comments' => in_array('comment_post', $kinds, true)];
    }

    /** What a person's message steps wait for while "Messages" is off (Settings > What runs). */
    public static function messagesNote(): string
    {
        return 'Messages are switched off in LinkedIn > Settings > What runs, so flow messages and AI replies wait until you switch them on.';
    }
}
