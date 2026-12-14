<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Schema;

/**
 * Small shared answers about LinkedIn flows, for the planner, the results, the daily plan,
 * Engage and the pages: is any flow on, which people are in a live flow, can the connected
 * extension do the new steps.
 *
 * Since 2026-12-15 every LinkedIn process lives in Flows. A people flow's Start may find people
 * with a LinkedIn people search: its search record is a linkedin_campaigns row with flowId
 * (syncSearch keeps it in step with the Start step, running while the flow is on), so the
 * planner's search step is the campaigns' one, unchanged; a found person goes in at the
 * campaigns' pace and gets linkedin_prospects.flowRunId. Engage is the one "posts" flow
 * (LinkedinPostsFlow): its settings stay in linkedin_settings and engageEnabled follows the
 * flow's switch (syncEngage). Engage comments on a search flow's people at the stage the Start
 * says (engageMode on the search record), and on nobody else who is in a live flow.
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
            // (kind came with the 2026-12-15 move of Campaigns and Engage into Flows)
            $ok = Schema::hasTable('linkedin_flows') && Schema::hasTable('linkedin_flow_runs') && Schema::hasTable('linkedin_flow_actions')
                && Schema::hasColumn('linkedin_flows', 'kind');
        }

        return $ok;
    }

    /** Whether any of the admin's flows is switched on. */
    public static function anyOn(int $userId): bool
    {
        return self::installed() && LinkedinFlow::active()->forUser($userId)->on()->exists();
    }

    /** Whether any of the admin's people flows is switched on (finding people, connect requests, messages). */
    public static function peopleOn(int $userId): bool
    {
        return self::installed() && LinkedinFlow::active()->forUser($userId)->people()->on()->exists();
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

    /**
     * The profile ids the comment flow leaves alone: people in a live run of a flow whose Start
     * does not hand comments to it (a search flow's "Comment on their posts" setting does).
     */
    public static function leftToFlows(int $userId)
    {
        return LinkedinFlowRun::where('usersId', $userId)->whereNotNull('activeKey')
            ->whereNotIn('flowId', LinkedinCampaign::where('usersId', $userId)->whereNotNull('flowId')->where('engageMode', '!=', 'off')->select('flowId'))
            ->select('profileId');
    }

    /** Whether the comment flow leaves this person to their flow (see leftToFlows). */
    public static function isLeftToFlow(int $userId, ?string $profileId): bool
    {
        if ($profileId === null || $profileId === '' || ! self::installed()) {
            return false;
        }
        $run = LinkedinFlowRun::where('activeKey', LinkedinFlowRun::key($userId, $profileId))->first(['flowId']);

        return $run !== null && ! LinkedinCampaign::where('usersId', $userId)->where('flowId', $run->flowId)->where('engageMode', '!=', 'off')->exists();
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
        foreach (LinkedinFlow::active()->forUser($userId)->on()->people()->pluck('graph') as $graph) {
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

    /**
     * Keeps a people flow's search record (linkedin_campaigns, flowId) in step with its Start
     * step: made when the Start first has a search that can be read, its search and settings
     * copied on every save (a changed search starts again from its first page), running only
     * while the flow is on and searching. Returns the graph with the record's id in the Start.
     */
    public static function syncSearch(LinkedinFlow $flow, ?LinkedinFlowGraph $graph = null): LinkedinFlowGraph
    {
        $graph ??= LinkedinFlowGraph::from($flow->graph);
        if ($flow->isPosts()) {
            return $graph;
        }
        $start = $graph->start();
        $d = (array) ($start['data'] ?? []);
        $record = LinkedinCampaign::where('usersId', $flow->usersId)->where('flowId', $flow->id)->orderBy('id')->first();
        $searching = ! empty($d['search']) && LinkedinFlowGraph::searchProblem($d) === null;
        $deleted = $flow->delete_status !== 'active';
        if (! $record && (! $searching || $deleted)) {
            return $graph;
        }
        if (! $record) {
            $record = new LinkedinCampaign(['usersId' => $flow->usersId, 'flowId' => $flow->id, 'status' => 'paused', 'engageMode' => 'off',
                'maxProspects' => 500, 'nextSearchPage' => 1, 'searchExhausted' => false, 'delete_status' => 'active']);
        }
        if ($searching) {
            $url = LinkedinFlowGraph::searchUrl($d);
            $changed = $record->exists && $record->searchUrl !== $url;
            $builder = ($d['searchMode'] ?? 'builder') === 'builder';
            $record->fill([
                'name' => mb_substr((string) $flow->name, 0, 150),
                'searchUrl' => $url,
                'searchKeywords' => $builder ? (trim((string) ($d['searchKeywords'] ?? '')) ?: null) : null,
                'searchTitle' => $builder ? (trim((string) ($d['searchTitle'] ?? '')) ?: null) : null,
                'searchNetwork' => implode(',', (array) ($d['searchNetwork'] ?? ['S', 'O'])),
                'excludeKeywords' => trim((string) ($d['exclude'] ?? '')) ?: null,
                'maxProspects' => (int) ($d['maxProspects'] ?? 500),
                'engageMode' => (string) ($d['engageMode'] ?? 'off'),
                'engageWhileOff' => ! empty($d['engageWhileOff']),
                'notes' => trim((string) ($d['searchNotes'] ?? '')) ?: null,
            ]);
            if (! $record->exists || $changed) {
                $record->fill(['nextSearchPage' => 1, 'searchExhausted' => false]);
            }
        }
        if ($deleted) {
            $record->fill(['status' => 'done', 'delete_status' => 'deleted']);
        } else {
            $on = $flow->isOn() && $searching;
            if ($on && $record->status !== 'active' && $record->searchExhausted && ! LinkedinProspect::where('campaignId', $record->id)->where('status', 'new')->exists()) {
                // Switched back on after it ran out: one more look (as the campaigns' Start did).
                $record->searchExhausted = false;
            }
            $record->status = $on ? 'active' : 'paused';
        }
        $record->save();
        if ($deleted) {
            // People not reached yet go with it; anyone already contacted stays in Prospects (and is never invited twice).
            LinkedinProspect::active()->where('usersId', $flow->usersId)->where('campaignId', $record->id)->where('status', 'new')->whereNull('flowRunId')
                ->update(['delete_status' => 'deleted']);
        }
        if ((int) ($d['searchId'] ?? 0) !== (int) $record->id && $start) {
            $raw = $graph->toArray();
            $raw['steps'][0]['data']['searchId'] = (int) $record->id;
            $graph = LinkedinFlowGraph::from($raw);
            $flow->graph = $graph->toJson();
            $flow->save();
        }

        return $graph;
    }

    /** Engage runs while the comment flow is on: linkedin_settings.engageEnabled follows its switch. */
    public static function syncEngage(int $userId): void
    {
        if (! self::installed()) {
            return;
        }
        $on = LinkedinFlow::active()->forUser($userId)->posts()->on()->exists();
        LinkedinSetting::active()->forUser($userId)->where(fn ($q) => $q->where('engageEnabled', ! $on)->orWhereNull('engageEnabled'))->update(['engageEnabled' => $on]);
    }

    /** The admin's comment flow ("Comment on people's posts"), if there is one. */
    public static function postsFlow(int $userId): ?LinkedinFlow
    {
        return self::installed() ? LinkedinFlow::active()->forUser($userId)->posts()->orderBy('id')->first() : null;
    }

    /**
     * Messages switched back on: AI messages written before and not sent yet are written again
     * with the newest instructions (the campaigns did the same with their welcome drafts), and
     * everyone waiting at a message step is looked at again at once.
     */
    public static function rewriteAiMessages(LinkedinSetting $s): int
    {
        if (! self::installed()) {
            return 0;
        }
        $engine = new LinkedinFlowEngine($s);
        $n = 0;
        foreach (\App\Models\LinkedinFlowAction::where('usersId', $s->usersId)->where('kind', 'message')->where('aiWritten', true)
            ->whereIn('status', ['ready', 'approval'])->limit(500)->get() as $a) {
            $engine->rewriteMessage($a);
            $n++;
        }
        LinkedinFlowRun::where('usersId', $s->usersId)->where('status', 'active')->whereIn('currentKind', ['message', 'ai_reply'])
            ->where('nextAt', '>', LinkedinSetting::now())->update(['nextAt' => LinkedinSetting::now()]);

        return $n;
    }

    /** What a person's message steps wait for while "Messages" is off (Settings > What runs). */
    public static function messagesNote(): string
    {
        return 'Messages are switched off in LinkedIn > Settings > What runs, so flow messages and AI replies wait until you switch them on.';
    }
}
