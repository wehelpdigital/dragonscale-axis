<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinMerge;
use App\Services\Linkedin\LinkedinWelcomeMessages;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Moves LinkedIn > Campaigns and Engage into Flows (2026-12-15), once per admin (the migration
 * 2026_12_14_170200 runs it; linkedin:run finishes anything left over). Nothing is dropped and
 * nobody gets a second connect request, message, comment or reply because of the move:
 *
 *  - every campaign (not deleted) becomes a people flow with the same settings and the same
 *    on/off (on = the campaign was running and Outreach was on); the campaign row stays as the
 *    flow's search record (flowId), its search carrying on from the page it was at;
 *  - its people carry on at the matching step (linkedin_prospects.flowRunId set):
 *      found, not invited    no run yet: the flow's Start takes them at the campaigns' pace
 *                            (one whose request was on its way waits at the connect step,
 *                            which sees the request went out)
 *      invited               "Wait until they accept", counted from their invite
 *      accepted              the welcome message (counted from accepting; the AI's draft kept),
 *                            or finished when the campaign had none (or the AI's was too late)
 *      messaged              waiting for a reply, then the follow-up
 *      followed up           waiting for a reply after the follow-up
 *      replied / withdrawn   finished
 *    (a person already live in another flow is left there);
 *  - Engage's settings become the comment flow (LinkedinPostsFlow), on when Engage was on.
 * Engagements and the reply watches under them are not touched: the Engage pipeline goes on.
 */
final class LinkedinFlowConversion
{
    private Carbon $now;

    private array $live = [];

    public function __construct(private LinkedinSetting $s)
    {
        $this->now = LinkedinSetting::now();
    }

    /** @return array{admins: int, flows: int, people: int} */
    public static function run(): array
    {
        $total = ['admins' => 0, 'flows' => 0, 'people' => 0];
        if (! self::ready()) {
            return $total;
        }
        $ids = LinkedinSetting::active()->whereNull('flowsConvertedAt')->pluck('usersId')
            ->merge(LinkedinCampaign::active()->whereNull('flowId')->pluck('usersId'))
            ->map(fn ($id) => (int) $id)->unique()->values();
        foreach ($ids as $userId) {
            try {
                $out = DB::transaction(fn () => (new self(LinkedinSetting::forAdmin($userId)))->convert());
                $total['admins']++;
                $total['flows'] += $out['flows'];
                $total['people'] += $out['people'];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $total;
    }

    /** Whether anything is left to move (cheap; linkedin:run asks every minute). */
    public static function needed(): bool
    {
        return self::ready() && (LinkedinSetting::active()->whereNull('flowsConvertedAt')->exists()
            || LinkedinCampaign::active()->whereNull('flowId')->exists());
    }

    private static function ready(): bool
    {
        static $ok = null;

        return $ok ??= Schema::hasTable('linkedin_flows') && Schema::hasColumn('linkedin_flows', 'kind')
            && Schema::hasColumn('linkedin_campaigns', 'flowId') && Schema::hasColumn('linkedin_campaigns', 'engageWhileOff')
            && Schema::hasColumn('linkedin_settings', 'flowsConvertedAt');
    }

    /** @return array{flows: int, people: int} */
    public function convert(): array
    {
        $uid = (int) $this->s->usersId;
        $this->live = LinkedinFlowRun::where('usersId', $uid)->whereNotNull('activeKey')->pluck('profileId')->flip()->all();
        $flows = 0;
        $people = 0;
        foreach (LinkedinCampaign::active()->forUser($uid)->whereNull('flowId')->orderBy('id')->get() as $campaign) {
            $people += $this->campaign($campaign);
            $flows++;
        }
        if (! $this->s->flowsConvertedAt) {
            LinkedinPostsFlow::make($this->s, (bool) $this->s->engageEnabled);
            $flows++;
            $this->s->flowsConvertedAt = $this->now;
            $this->s->save();
        }

        return ['flows' => $flows, 'people' => $people];
    }

    // ------------------------------------------------------------------

    private function campaign(LinkedinCampaign $c): int
    {
        $on = $c->status === 'active' && (bool) $this->s->outreachEnabled;
        // Running while Outreach was off: Engage still commented on its people, so the comment flow goes on doing so.
        $keepComments = $c->status === 'active' && ! $on && ($c->engageMode ?: 'off') !== 'off';
        $plan = $this->plan($c, $keepComments);
        $flow = LinkedinFlow::create([
            'usersId' => $c->usersId,
            'name' => mb_substr(trim((string) $c->name) ?: 'LinkedIn search', 0, 190),
            'kind' => 'people',
            'status' => $on ? 'on' : 'off',
            'graph' => LinkedinFlowGraph::from($plan['graph'])->toJson(),
            'replyRule' => 'continue',
            'source' => 'campaign',
            'switchedOnAt' => $on ? $this->now : null,
            'delete_status' => 'active',
        ]);
        // The campaign row is the flow's search record from now on: running only while the flow is on.
        $c->update(['flowId' => $flow->id, 'status' => $on ? 'active' : ($c->status === 'done' ? 'done' : 'paused'), 'engageWhileOff' => $keepComments]);

        $moved = 0;
        $people = LinkedinProspect::active()->forUser($c->usersId)->where('campaignId', $c->id)->whereNull('flowRunId')
            ->whereIn('status', ['new', 'invited', 'withdrawn', 'connected', 'messaged', 'followed_up', 'replied'])->orderBy('id')->get();
        foreach ($people as $p) {
            $moved += $this->person($flow, $c, $plan, $p) ? 1 : 0;
        }

        return $moved;
    }

    /**
     * The campaign's steps as a flow, and where its people go in it.
     *
     * @return array{graph: array, welcome: ?array, followup: bool}
     */
    private function plan(LinkedinCampaign $c, bool $keepComments = false): array
    {
        $uid = (int) $c->usersId;
        $template = fn ($id) => $id && LinkedinTemplate::active()->forUser($uid)->where('id', (int) $id)->exists() ? (int) $id : null;

        $network = array_values(array_intersect(['F', 'S', 'O'], array_map('trim', explode(',', (string) ($c->searchNetwork ?: 'S,O')))));
        $builder = (trim((string) $c->searchKeywords) !== '' || trim((string) $c->searchTitle) !== '')
            && LinkedinCampaign::buildSearchUrl($c->searchKeywords, $c->searchTitle, $network ?: ['S', 'O']) === (string) $c->searchUrl;
        $start = [
            'search' => true, 'searchId' => (int) $c->id, 'searchMode' => $builder ? 'builder' : 'url',
            'searchKeywords' => (string) $c->searchKeywords, 'searchTitle' => (string) $c->searchTitle, 'searchNetwork' => $network ?: ['S', 'O'],
            'searchUrl' => (string) $c->searchUrl, 'maxProspects' => max(1, (int) $c->maxProspects), 'engageMode' => (string) ($c->engageMode ?: 'off'),
            'engageWhileOff' => $keepComments,
            'searchNotes' => (string) $c->notes, 'exclude' => (string) $c->excludeKeywords,
            'campaigns' => false, 'contacts' => false, 'commenters' => false, 'perDay' => 10,
        ];
        $connect = $c->inviteAi ? ['note' => 'ai'] : (($t = $template($c->inviteTemplateId)) ? ['note' => 'template', 'templateId' => $t] : ['note' => 'none']);
        $connect['withoutNote'] = $c->sendWithoutNote === false ? 'wait' : 'send';
        $withdrawDays = (int) $this->s->withdrawAfterDays;
        $accept = ['days' => $withdrawDays >= 1 ? min(90, $withdrawDays) : 90, 'withdraw' => $withdrawDays >= 1];

        $welcome = null;
        if ($c->messageAi) {
            $welcome = ['mode' => 'welcome', 'approval' => 'auto', 'delayHours' => max(0, (int) $c->messageDelayHours)];
        } elseif ($t = $template($c->messageTemplateId)) {
            $welcome = ['mode' => 'template', 'templateId' => $t, 'approval' => 'auto', 'delayHours' => max(0, (int) $c->messageDelayHours)];
        }
        $followup = $welcome && ($t = $template($c->followupTemplateId))
            ? ['mode' => 'template', 'templateId' => $t, 'approval' => 'auto', 'onlyAfterSent' => true] : null;

        $end = fn (string $id, string $outcome) => ['id' => $id, 'kind' => 'end', 'data' => ['outcome' => $outcome]];
        $replyWait = fn (string $id, int $days, array $replied, array $none) => ['id' => $id, 'kind' => 'wait_reply', 'data' => ['amount' => $days, 'unit' => 'days'],
            'branches' => [['key' => 'replied', 'steps' => $replied], ['key' => 'no_reply', 'steps' => $none]]];
        if (! $welcome) {
            $accepted = [$end('e1', 'Accepted')];
        } elseif ($followup) {
            $accepted = [
                ['id' => 'm1', 'kind' => 'message', 'data' => $welcome],
                $replyWait('r1', max(1, (int) $c->followupDelayDays), [$end('e2', 'Replied')], [
                    ['id' => 'm2', 'kind' => 'message', 'data' => $followup],
                    $replyWait('r2', 30, [$end('e3', 'Replied')], [$end('e4', 'No reply')]),
                ]),
            ];
        } else {
            $accepted = [
                ['id' => 'm1', 'kind' => 'message', 'data' => $welcome],
                $replyWait('r1', 30, [$end('e2', 'Replied')], [$end('e4', 'No reply')]),
            ];
        }

        return [
            'graph' => ['version' => LinkedinFlowGraph::VERSION, 'steps' => [
                ['id' => 's1', 'kind' => 'start', 'data' => $start],
                ['id' => 'c1', 'kind' => 'connect', 'data' => $connect],
                ['id' => 'a1', 'kind' => 'wait_accept', 'data' => $accept, 'branches' => [
                    ['key' => 'accepted', 'steps' => $accepted],
                    ['key' => 'not_accepted', 'steps' => [$end('e5', 'Did not accept')]],
                ]],
            ]],
            'welcome' => $welcome,
            'followup' => $followup !== null,
        ];
    }

    /** One of the campaign's people, carried on at the matching step. */
    private function person(LinkedinFlow $flow, LinkedinCampaign $c, array $plan, LinkedinProspect $p): bool
    {
        $profileId = (string) $p->profileId;
        if ($profileId === '' || isset($this->live[$profileId])) {
            return false;   // in another flow already: it stays there
        }
        $at = fn ($v) => $v instanceof Carbon ? $v->copy() : null;
        $locked = $p->lockedUntil && $p->lockedUntil->gt($this->now) ? $p->lockedUntil->copy()->addMinute() : null;
        $node = null;
        $entered = null;
        $finish = null;
        $fields = ['invitedAt' => $at($p->invitedAt), 'connectedAt' => $at($p->connectedAt), 'conversationUrn' => $p->conversationUrn];
        $was = '';
        switch ($p->status) {
            case 'new':
                $inviting = $locked && \App\Models\LinkedinAgentTask::where('usersId', $p->usersId)->where('type', 'invite')->where('subjectType', 'prospect')
                    ->where('subjectId', $p->id)->where('status', 'leased')->exists();
                if (! $inviting) {
                    return false;   // the Start takes them when their turn comes (a lock from reading their posts just runs out)
                }
                // Their connect request was on its way: the connect step sees whether it went out.
                [$node, $entered, $was] = ['c1', $this->now, 'found by the search, connect request on its way'];
                break;
            case 'invited':
                [$node, $entered, $was] = ['a1', $at($p->invitedAt) ?? $this->now, 'connect request sent ' . $this->day($p->invitedAt)];
                break;
            case 'withdrawn':
                [$finish, $was] = ['Connect request withdrawn (before flows)', 'connect request withdrawn'];
                break;
            case 'connected':
                $was = 'accepted ' . $this->day($p->connectedAt);
                $late = ($plan['welcome']['mode'] ?? '') === 'welcome' && $p->connectedAt
                    && $p->connectedAt->lt($this->now->copy()->subDays(LinkedinWelcomeMessages::WINDOW_DAYS));
                if (! $plan['welcome'] || $late) {
                    $finish = 'Accepted (no message to send)';
                } else {
                    [$node, $entered] = ['m1', $at($p->connectedAt) ?? $this->now];
                }
                break;
            case 'messaged':
            case 'followed_up':
                $fields['lastSentAt'] = $at($p->followedUpAt) ?? $at($p->messagedAt) ?? $this->now;
                $fields['sentCount'] = $p->followedUpAt ? 2 : 1;
                $fields['connectedAt'] ??= $at($p->messagedAt);
                if ($p->followedUpAt && $plan['followup']) {
                    [$node, $entered, $was] = ['r2', $at($p->followedUpAt), 'followed up ' . $this->day($p->followedUpAt)];
                } else {
                    [$node, $entered, $was] = ['r1', $at($p->messagedAt) ?? $this->now, 'messaged ' . $this->day($p->messagedAt)];
                }
                break;
            case 'replied':
                [$finish, $was] = ['They replied (before flows)', 'replied ' . $this->day($p->repliedAt)];
                $fields['replyText'] = $p->replyText ? mb_substr((string) $p->replyText, 0, 5000) : null;
                $fields['replyAt'] = $at($p->repliedAt);
                break;
            default:
                return false;
        }
        $graph = LinkedinFlowGraph::from($flow->graph);
        $kind = $node ? ($graph->node($node)['kind'] ?? null) : null;
        if ($node && ! $kind) {
            // Messaged, but the campaign has no welcome message any more: nothing left to send them.
            [$node, $finish] = [null, 'Messaged (before flows); this flow sends them nothing more'];
        }
        $run = LinkedinFlowRun::create(array_merge([
            'usersId' => $p->usersId,
            'flowId' => $flow->id,
            'profileId' => $profileId,
            'activeKey' => $finish ? null : LinkedinFlowRun::key((int) $p->usersId, $profileId),
            'source' => 'search',
            'prospectId' => $p->id,
            'publicId' => $p->publicId ? mb_substr((string) $p->publicId, 0, 120) : null,
            'name' => mb_substr($p->displayName(), 0, 200),
            'headline' => $p->headline ? mb_substr((string) $p->headline, 0, 500) : null,
            'status' => $finish ? 'done' : 'active',
            'currentNodeId' => $node ?? 'e5',
            'currentKind' => $kind ?? 'end',
            'nodeEnteredAt' => $entered ?? $this->now,
            'nextAt' => $finish ? null : ($locked ?? $this->now),
            'visits' => 1,
            'startedAt' => $at($p->invitedAt) ?? $at($p->created_at) ?? $this->now,
            'finishedAt' => $finish ? $this->now : null,
            'endReason' => $finish,
            'delete_status' => 'active',
        ], array_filter($fields, fn ($v) => $v !== null)));
        if (! $finish) {
            $this->live[$profileId] = true;
        }
        $p->update(['flowRunId' => $run->id, 'statusNote' => Str::limit('In LinkedIn flow "' . $flow->name . '"', 250, '')]);
        LinkedinFlowEvent::create([
            'usersId' => $run->usersId, 'flowId' => $flow->id, 'runId' => $run->id, 'nodeId' => $run->currentNodeId, 'kind' => $run->currentKind,
            'type' => $finish ? 'end' : 'enter',
            'summary' => mb_substr('Moved here from the campaign "' . $c->name . '" (' . $was . ')' . ($finish ? ': ' . $finish : ''), 0, 500),
            'delete_status' => 'active',
        ]);

        // The AI's welcome written ahead for them is kept: it goes out after the same wait.
        if ($node === 'm1' && ($plan['welcome']['mode'] ?? '') === 'welcome' && trim((string) $p->welcomeDraft) !== '') {
            LinkedinFlowAction::create([
                'usersId' => $run->usersId, 'flowId' => $flow->id, 'runId' => $run->id, 'nodeId' => 'm1',
                'visitKey' => LinkedinFlowEngine::visitKey($run, 'm1'), 'kind' => 'message', 'status' => 'ready',
                'text' => LinkedinMerge::fit(trim((string) $p->welcomeDraft), 8000), 'aiWritten' => true,
                'dueAt' => ($entered ?? $this->now)->copy()->addHours((int) ($plan['welcome']['delayHours'] ?? 0)),
                'note' => 'Written for them before campaigns moved to Flows', 'delete_status' => 'active',
            ]);
        }

        return true;
    }

    private function day($at): string
    {
        return $at instanceof Carbon ? $at->format('M j') : 'earlier';
    }
}
