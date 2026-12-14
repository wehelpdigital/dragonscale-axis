<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinContact;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinMerge;
use App\Services\Linkedin\LinkedinWelcomeMessages;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Moves people through the LinkedIn flows that are on (linkedin:run, every minute).
 *
 * Each tick: new people go in (each flow's Start: who, and at most how many a day), then every
 * person whose time has come is moved on, step by step (at most MAX_HOPS steps a tick). Steps
 * that do something on LinkedIn never do it here: they leave one linkedin_flow_actions row per
 * visit (unique), which LinkedinFlowPlanner hands to the extension inside the usual limits,
 * daily plan, pauses and active hours; the person waits at the step until it is settled
 * (LinkedinFlowResults wakes them). AI steps (messages, decisions, replies, comments) are
 * written here, a few a tick, and wait for the admin's OK unless the step says "send by itself".
 *
 * A person's run: active (moving or waiting) | approval (a step waits for your OK) |
 * needs_you (it could not go on alone: see its note) | done | stopped.
 */
class LinkedinFlowEngine
{
    /** Steps one person may take in one tick (a loop with no waiting stops here). */
    public const MAX_HOPS = 25;

    /** Moves in one person's whole run: past this the run stops (a loop that never ends). */
    public const MAX_VISITS = 300;

    public const RUNS_PER_TICK = 60;

    /** AI texts written in one tick (the rest next minute). */
    public const AI_PER_TICK = 8;

    /** A waiting person is looked at again at least this often (replies, accepts and done steps wake them sooner). */
    public const RECHECK_MINUTES = 30;

    /** A search flow's people in before their connect request, at least (else a day's connect requests). */
    public const SEARCH_AHEAD = 5;

    /** A LinkedIn step handed out with no word back for this long is settled (a write as "may have gone out"). */
    public const LEASE_LOST_MINUTES = 60;

    private LinkedinSetting $s;

    private Carbon $now;

    private int $aiCalls = 0;

    /** @var array<int, ?LinkedinFlow> */
    private array $flows = [];

    /** @var array<int, LinkedinFlowGraph> */
    private array $graphs = [];

    private ?LinkedinFlowAi $ai = null;

    public function __construct(LinkedinSetting $s, ?Carbon $now = null)
    {
        $this->s = $s;
        $this->now = $now ?? LinkedinSetting::now();
    }

    /** linkedin:run: every admin with a flow on. @return array{entered: int, moved: int} */
    public static function tickAll(): array
    {
        $total = ['entered' => 0, 'moved' => 0];
        if (! LinkedinFlows::installed()) {
            return $total;
        }
        foreach (LinkedinFlow::active()->on()->people()->distinct()->pluck('usersId') as $userId) {
            try {
                $out = (new self(LinkedinSetting::forAdmin((int) $userId)))->tick();
                $total['entered'] += $out['entered'];
                $total['moved'] += $out['moved'];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $total;
    }

    /** @return array{entered: int, moved: int} */
    public function tick(): array
    {
        if (! LinkedinFlows::installed()) {
            return ['entered' => 0, 'moved' => 0];
        }
        $this->settleLost();
        // The comment flow (kind posts) has no people in it: Engage's pipeline works it (LinkedinPostsFlow).
        $flows = LinkedinFlow::active()->forUser($this->s->usersId)->on()->people()->get();
        $entered = 0;
        foreach ($flows as $flow) {
            $this->flows[$flow->id] = $flow;
            $entered += $this->enrol($flow);
        }
        $moved = 0;
        if ($flows->isNotEmpty()) {
            $runs = LinkedinFlowRun::active()->forUser($this->s->usersId)->where('status', 'active')->whereIn('flowId', $flows->pluck('id'))
                ->where(fn ($q) => $q->whereNull('nextAt')->orWhere('nextAt', '<=', $this->now))
                ->orderByRaw('CASE WHEN nextAt IS NULL THEN 0 ELSE 1 END')->orderBy('nextAt')->limit(self::RUNS_PER_TICK)->get();
            foreach ($runs as $run) {
                $this->advance($run);
                $moved++;
            }
        }

        return ['entered' => $entered, 'moved' => $moved];
    }

    // ==================================================================
    // Going in
    // ==================================================================

    /** People in through the flow's Start: who it picks, at most "a day" of them a day. */
    public function enrol(LinkedinFlow $flow): int
    {
        $graph = $this->graph($flow);
        $start = $graph->start();
        if (! $start) {
            return 0;
        }
        $d = (array) $start['data'];
        $made = 0;
        // People the flow's LinkedIn search found: just in time, a little ahead of the connect requests.
        if (! empty($d['search']) && ! empty($d['searchId'])) {
            foreach ($this->searchPeople($flow, $d) as $c) {
                if ($this->enter($flow, $graph, $c)) {
                    $made++;
                }
            }
        }
        if (empty($d['campaigns']) && empty($d['contacts']) && empty($d['commenters'])) {
            return $made;
        }
        $today = LinkedinFlowRun::where('flowId', $flow->id)->where('source', '!=', 'search')->where('startedAt', '>=', $this->now->copy()->startOfDay())->count();
        $left = (int) ($d['perDay'] ?? 10) - $today;
        if ($left <= 0) {
            return $made;
        }
        foreach ($this->candidates($d, $left * 3 + 5) as $c) {
            if ($made >= $left) {
                break;
            }
            if ($this->enter($flow, $graph, $c)) {
                $made++;
            }
        }

        return $made;
    }

    /**
     * The search's people who go in now (the campaigns' pace): found and not contacted yet, in
     * the order found, while fewer than SEARCH_AHEAD (or a day's connect requests) of this flow's
     * search people are still before their request. Someone who does not fit the Start's words,
     * or is (or was) in another flow, is set aside (skipped) so the search keeps finding people.
     *
     * @return array<int, array>
     */
    private function searchPeople(LinkedinFlow $flow, array $d): array
    {
        $uid = $this->s->usersId;
        $before = LinkedinFlowRun::where('flowId', $flow->id)->whereNotNull('activeKey')->where('source', 'search')
            ->whereNull('invitedAt')->whereNull('connectedAt')->count();
        $room = max(self::SEARCH_AHEAD, (int) $this->s->dailyInviteLimit) - $before;
        if ($room <= 0) {
            return [];
        }
        $words = self::wordList((string) ($d['words'] ?? ''));
        $exclude = self::wordList((string) ($d['exclude'] ?? ''));
        $out = [];
        $people = LinkedinProspect::active()->forUser($uid)->where('campaignId', (int) $d['searchId'])->where('status', 'new')
            ->whereNull('flowRunId')->unlocked()->orderBy('id')->limit($room * 2)->get();
        foreach ($people as $p) {
            if (count($out) >= $room) {
                break;
            }
            $head = mb_strtolower((string) $p->headline);
            $all = mb_strtolower(trim($p->displayName() . ' ' . $p->headline));
            $why = null;
            foreach ($exclude as $w) {
                if (str_contains($all, $w)) {
                    $why = 'Has "' . $w . '" (the flow\'s Start leaves them out)';
                }
            }
            if (! $why && $words !== [] && ! collect($words)->contains(fn ($w) => str_contains($head, $w))) {
                $why = 'Their headline has none of the Start\'s words';
            }
            if (! $why && ((string) $p->profileId === '' || (string) $p->profileId === (string) $this->s->meProfileId)) {
                $why = 'Not someone to contact';
            }
            if (! $why && LinkedinFlows::wasIn($uid, (string) $p->profileId)) {
                $why = 'Already in a LinkedIn flow (or was before)';
            }
            if ($why) {
                $p->update(['status' => 'skipped', 'statusNote' => Str::limit($why, 250, '')]);
                continue;
            }
            $out[] = ['source' => 'search', 'profileId' => (string) $p->profileId, 'publicId' => $p->publicId, 'name' => $p->displayName(),
                'headline' => $p->headline, 'prospectId' => $p->id, 'connectedAt' => null, 'note' => 'found by the flow\'s LinkedIn search'];
        }

        return $out;
    }

    /** @return array<int, array> people the Start step picks, not in any flow before */
    private function candidates(array $d, int $limit): array
    {
        $uid = $this->s->usersId;
        $ever = LinkedinFlowRun::where('usersId', $uid)->select('profileId');
        $me = (string) $this->s->meProfileId;
        $words = self::wordList((string) ($d['words'] ?? ''));
        $exclude = self::wordList((string) ($d['exclude'] ?? ''));
        $fits = function (?string $name, ?string $headline) use ($words, $exclude) {
            $head = mb_strtolower((string) $headline);
            $all = mb_strtolower(trim($name . ' ' . $headline));
            foreach ($exclude as $w) {
                if (str_contains($all, $w)) {
                    return false;
                }
            }
            if ($words === []) {
                return true;
            }
            foreach ($words as $w) {
                if (str_contains($head, $w)) {
                    return true;
                }
            }

            return false;
        };
        $out = [];
        $seen = [];
        $add = function (array $c) use (&$out, &$seen, $me, $fits) {
            if ($c['profileId'] === '' || $c['profileId'] === $me || isset($seen[$c['profileId']]) || ! $fits($c['name'], $c['headline'])) {
                return;
            }
            $seen[$c['profileId']] = true;
            $out[] = $c;
        };

        if (! empty($d['campaigns'])) {
            $stages = ['new' => ['new'], 'connected' => ['connected'], 'both' => ['new', 'connected']][$d['stage'] ?? 'new'] ?? ['new'];
            $campaignIds = array_map('intval', (array) ($d['campaignIds'] ?? []));
            $q = LinkedinProspect::active()->forUser($uid)->whereNull('flowRunId')->whereIn('status', $stages)->unlocked()
                ->whereNotIn('profileId', $ever)
                // only searches no flow owns (a search flow takes its own people, at its own pace)
                ->whereIn('campaignId', LinkedinCampaign::active()->forUser($uid)->whereNull('flowId')
                    ->when($campaignIds !== [], fn ($q) => $q->whereIn('id', $campaignIds))->select('id'));
            foreach ($q->orderBy('id')->limit($limit)->get() as $p) {
                $add(['source' => 'campaign', 'profileId' => (string) $p->profileId, 'publicId' => $p->publicId, 'name' => $p->displayName(),
                    'headline' => $p->headline, 'prospectId' => $p->id, 'connectedAt' => $p->status === 'connected' ? ($p->connectedAt ?? $this->now) : null,
                    'note' => 'from campaign people']);
            }
        }
        if (count($out) < $limit && ! empty($d['contacts'])) {
            $q = LinkedinContact::active()->forUser($uid)->unlocked()->whereNotIn('profileId', $ever)->orderByDesc('connectedAt')->orderByDesc('id');
            foreach ($q->limit($limit)->get() as $c) {
                $add(['source' => 'contact', 'profileId' => (string) $c->profileId, 'publicId' => $c->publicId, 'name' => $c->displayName(),
                    'headline' => $c->headline, 'contactId' => $c->id, 'connectedAt' => $c->connectedAt ?? $this->now, 'note' => 'one of your connections']);
            }
        }
        if (count($out) < $limit && ! empty($d['commenters'])) {
            $since = $this->now->copy()->subDays((int) ($d['commenterDays'] ?? 14));
            $q = LinkedinComment::active()->forUser($uid)->whereNotNull('authorProfileId')->where('authorProfileId', '!=', $me)
                ->where('commentedAt', '>=', $since)->whereNotIn('authorProfileId', $ever)->orderByDesc('commentedAt');
            foreach ($q->limit($limit * 2)->get() as $c) {
                $add(['source' => 'commenter', 'profileId' => (string) $c->authorProfileId, 'publicId' => $c->authorPublicId, 'name' => $c->authorName,
                    'headline' => $c->authorHeadline, 'commentId' => $c->id, 'connectedAt' => in_array((string) $c->authorDistance, ['1st', 'F', 'DISTANCE_1'], true) ? $this->now : null,
                    'note' => 'commented on your post']);
            }
        }

        return $out;
    }

    private static function wordList(string $text): array
    {
        return array_values(array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), preg_split('/[,\n;]+/u', $text) ?: []), fn ($w) => $w !== ''));
    }

    private function enter(LinkedinFlow $flow, LinkedinFlowGraph $graph, array $c): bool
    {
        $start = $graph->start();
        try {
            $run = LinkedinFlowRun::create([
                'usersId' => $this->s->usersId,
                'flowId' => $flow->id,
                'profileId' => $c['profileId'],
                'activeKey' => LinkedinFlowRun::key($this->s->usersId, $c['profileId']),
                'source' => $c['source'],
                'prospectId' => $c['prospectId'] ?? null,
                'contactId' => $c['contactId'] ?? null,
                'commentId' => $c['commentId'] ?? null,
                'publicId' => $c['publicId'] ? mb_substr((string) $c['publicId'], 0, 120) : null,
                'name' => $c['name'] ? mb_substr((string) $c['name'], 0, 200) : null,
                'headline' => $c['headline'] ? mb_substr((string) $c['headline'], 0, 500) : null,
                'connectedAt' => $c['connectedAt'] ?? null,
                'status' => 'active',
                'currentNodeId' => $start['id'],
                'currentKind' => 'start',
                'nodeEnteredAt' => $this->now,
                'nextAt' => $this->now,
                'visits' => 1,
                'startedAt' => $this->now,
                'delete_status' => 'active',
            ]);
        } catch (QueryException $e) {
            // Already in a live flow (activeKey is unique): never in two at once.
            return false;
        }
        if (! empty($c['prospectId'])) {
            LinkedinProspect::where('id', $c['prospectId'])->update(['flowRunId' => $run->id, 'statusNote' => Str::limit('In LinkedIn flow "' . $flow->name . '"', 250, '')]);
        }
        $this->event($run, 'enter', 'Went in (' . $c['note'] . ')', [], $start);

        return true;
    }

    // ==================================================================
    // Moving on
    // ==================================================================

    public function advance(LinkedinFlowRun $run): void
    {
        $flow = $this->flow($run->flowId);
        if (! $flow || ! $flow->isOn() || $run->status !== 'active') {
            return;
        }
        $graph = $this->graph($flow);
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            if ($run->status !== 'active') {
                return;
            }
            $node = $graph->node($run->currentNodeId);
            if (! $node) {
                $this->finish($run, 'stopped', 'The step this person was at was taken out of the flow.');

                return;
            }
            try {
                $out = $this->step($run, $flow, $graph, $node);
            } catch (\Throwable $e) {
                report($e);
                $this->needsYou($run, $node, 'Something went wrong at this step: ' . Str::limit($e->getMessage(), 200));

                return;
            }
            switch ($out[0]) {
                case 'wait':
                    $run->nextAt = $out[1] ?? $this->now->copy()->addMinutes(self::RECHECK_MINUTES);
                    $run->save();

                    return;
                case 'approval':
                    $run->status = 'approval';
                    $run->nextAt = null;
                    $run->save();

                    return;
                case 'needs_you':
                    $this->needsYou($run, $node, $out[1]);

                    return;
                case 'end':
                    $this->finish($run, 'done', $out[1]);

                    return;
                case 'next':
                    $to = $graph->next($node['id']);
                    if ($to === null) {
                        $this->finish($run, 'done', 'Reached the end of the flow.');

                        return;
                    }
                    $this->moveTo($run, $graph, $to);
                    break;
                case 'branch':
                    $labels = $graph->branchLabels($node['id']);
                    $label = $labels[$out[1]] ?? $out[1];
                    $this->event($run, 'branch', '→ ' . $label . (! empty($out[2]) ? ': ' . $out[2] : ''), array_filter(['reason' => $out[2] ?? null, 'choice' => $out[1]]), $node, $out[1]);
                    $to = $graph->branchFirst($node['id'], $out[1]);
                    if ($to === null) {
                        $this->finish($run, 'done', 'Reached the end of the "' . $label . '" path.');

                        return;
                    }
                    $this->moveTo($run, $graph, $to);
                    break;
                case 'goto':
                    $this->moveTo($run, $graph, $out[1]);
                    break;
            }
            if ($run->visits > self::MAX_VISITS) {
                $this->needsYou($run, $graph->node($run->currentNodeId) ?? $node, 'This person went round the flow ' . self::MAX_VISITS . ' times, so it stopped. Check the "Go to" steps.');

                return;
            }
        }
        $run->nextAt = $this->now;
        $run->save();
    }

    /**
     * One step for one person: what happens now.
     *
     * @return array ['wait', ?Carbon] | ['next'] | ['branch', key, ?reason] | ['goto', id] | ['end', reason] | ['needs_you', why] | ['approval']
     */
    private function step(LinkedinFlowRun $run, LinkedinFlow $flow, LinkedinFlowGraph $graph, array $node): array
    {
        $d = (array) $node['data'];
        switch ($node['kind']) {
            case 'start':
                return ['next'];

            case 'view_profile':
            case 'follow':
                if (! LinkedinFlows::supported($this->s)) {
                    return $this->needsExtension($run);
                }

                return $this->simpleAction($run, $flow, $node, $node['kind'], []);

            case 'like_post':
                if (! LinkedinFlows::supported($this->s)) {
                    return $this->needsExtension($run);
                }
                $post = $this->ensurePost($run, $flow, $node, $d);
                if ($post !== 'ok') {
                    return $post === 'none' ? $this->skip($run, $node, 'No post of theirs from the last ' . LinkedinFlowGraph::days((int) $d['lookbackDays']) . ', so nothing was liked.') : $post;
                }

                return $this->simpleAction($run, $flow, $node, 'like_post', ['activityUrn' => $run->postUrn]);

            case 'comment_post':
                return $this->commentStep($run, $flow, $node, $d);

            case 'connect':
                return $this->connectStep($run, $flow, $node, $d);

            case 'wait':
                if (! $run->waitUntil) {
                    $run->waitUntil = $this->waitEnd($d);
                    $run->save();
                    $this->event($run, 'wait', 'Waits until ' . $run->waitUntil->format('D, M j g:i A'), [], $node);
                }

                return $this->now->gte($run->waitUntil) ? ['next'] : ['wait', $run->waitUntil->copy()];

            case 'wait_accept':
                return $this->waitAccept($run, $flow, $node, $d);

            case 'is_connected':
                if ($this->connected($run)) {
                    return ['branch', 'yes', null];
                }

                return ['branch', 'no', null];

            case 'message':
                return $this->messageStep($run, $flow, $node, $d);

            case 'wait_reply':
                if ($run->replyPending) {
                    $run->replyPending = false;
                    $run->save();

                    return ['branch', 'replied', null];
                }
                $deadline = $this->later($run->nodeEnteredAt ?? $this->now, (int) $d['amount'], (string) $d['unit'], ! empty($d['weekdaysOnly']));
                if ($this->now->gte($deadline)) {
                    return ['branch', 'no_reply', null];
                }

                return ['wait', $deadline->min($this->now->copy()->addMinutes(self::RECHECK_MINUTES))];

            case 'decision':
                return $this->decisionStep($run, $flow, $node, $d);

            case 'ai_reply':
                return $this->aiReplyStep($run, $flow, $node, $d);

            case 'check_comments':
                $since = ($run->nodeEnteredAt ?? $this->now)->copy()->subDays((int) $d['lookbackDays']);
                $c = LinkedinComment::active()->forUser($this->s->usersId)->where('authorProfileId', $run->profileId)
                    ->where(fn ($q) => $q->where('commentedAt', '>=', $since)->orWhere(fn ($w) => $w->whereNull('commentedAt')->where('created_at', '>=', $since)))
                    ->orderByDesc('commentedAt')->first();
                if ($c) {
                    $run->commentId = $c->id;
                    $run->save();

                    return ['branch', 'commented', null];
                }
                $deadline = ($run->nodeEnteredAt ?? $this->now)->copy()->addDays((int) $d['days']);
                if ($this->now->gte($deadline)) {
                    return ['branch', 'not_yet', null];
                }
                $this->note($run, $this->s->commentsEnabled ? null : 'Comments on your posts are read only while Comments is on (LinkedIn > Settings > What runs).');

                return ['wait', $deadline->min($this->now->copy()->addHours(2))];

            case 'reply_comment':
                return $this->replyCommentStep($run, $flow, $node, $d);

            case 'comment_answered':
                $e = $run->engagementId ? LinkedinEngagement::find($run->engagementId) : null;
                if (! $e || $e->status !== 'commented') {
                    return ['branch', 'no_reply', 'There is no comment of yours on their post to look under.'];
                }
                $answered = LinkedinEngageReply::active()->where('engagementId', $e->id)->where('authorProfileId', $run->profileId)->exists();
                if ($answered) {
                    return ['branch', 'replied', null];
                }
                $deadline = ($run->nodeEnteredAt ?? $this->now)->copy()->addDays((int) $d['days']);
                if ($this->now->gte($deadline)) {
                    return ['branch', 'no_reply', null];
                }

                return ['wait', $deadline->min($this->now->copy()->addHours(3))];

            case 'notify':
                $text = trim((string) $d['message']) !== '' ? trim((string) $d['message']) : ($run->name ?: 'Someone') . ' reached ' . $graph->label($node['id']) . '.';
                if (trim((string) $d['stage']) !== '') {
                    $run->stage = mb_substr(trim((string) $d['stage']), 0, 60);
                    $run->save();
                }
                $this->event($run, ! empty($d['notify']) ? 'notice' : 'done', $text . ($run->stage ? ' (stage: ' . $run->stage . ')' : ''), [], $node);

                return ['next'];

            case 'end':
                return ['end', trim((string) $d['outcome']) !== '' ? trim((string) $d['outcome']) : 'Reached End.'];

            case 'goto':
                $target = (string) $d['target'];
                if (! $graph->has($target)) {
                    return ['needs_you', 'The "Go to" step points at a step that is no longer in the flow.'];
                }

                return ['goto', $target];
        }

        return ['needs_you', 'This step is not known.'];
    }

    // ------------------------------------------------------------------
    // Steps that do something on LinkedIn
    // ------------------------------------------------------------------

    /** View, follow, like: one action, then on (whatever LinkedIn said). */
    private function simpleAction(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, string $kind, array $attrs): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            $a = $this->makeAction($run, $flow, $node, $kind, $attrs);
        }
        if (! $a->isSettled()) {
            return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
        }
        if ($a->status === 'failed') {
            $this->event($run, 'error', LinkedinFlowAction::KINDS[$kind] . ' could not be done' . ($a->lastError ? ': ' . Str::limit($a->lastError, 200) : '') . '. Moving on.', [], $node);
        }

        return ['next'];
    }

    private function connectStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            if ($this->connected($run)) {
                $run->connectedAt ??= $this->now;
                $run->save();

                return $this->skip($run, $node, 'Already connected: no request needed.');
            }
            $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
            if ($run->invitedAt || ($p && in_array($p->status, ['invited'], true))) {
                $run->invitedAt ??= $p?->invitedAt ?? $this->now;
                $run->save();

                return $this->skip($run, $node, 'A connect request to them is already waiting.');
            }
            $note = '';
            $why = null;
            $notesBlocked = $this->s->notesBlockedUntil && $this->s->notesBlockedUntil->gt($this->now);
            if ($d['note'] !== 'none' && $notesBlocked && ($d['withoutNote'] ?? 'send') === 'wait') {
                // As the campaigns did without "send without a note": requests wait while LinkedIn takes no notes.
                $this->note($run, 'LinkedIn takes no notes on connect requests until ' . $this->s->notesBlockedUntil->format('M j, g:i A') . ', so this request waits (as this step is set).');

                return ['wait', $this->s->notesBlockedUntil->copy()->min($this->now->copy()->addHours(2))];
            }
            $this->note($run, null);
            if ($notesBlocked) {
                // No note now: none is written (nor paid for).
            } elseif ($d['note'] === 'template') {
                $body = $this->templateBody($d['templateId']);
                if ($body === null) {
                    return ['needs_you', 'The saved connect note this step uses was deleted. Pick another one in the flow.'];
                }
                $note = LinkedinMerge::fit(LinkedinMerge::render($body, $this->flowAi()->fields($run)), 300);
            } elseif ($d['note'] === 'ai' && $p && $p->status === 'new' && trim((string) $p->inviteNote) !== '') {
                // Written ahead for them before campaigns moved to Flows: used as it is.
                $note = LinkedinMerge::fit(trim((string) $p->inviteNote), 300);
            } elseif ($d['note'] === 'ai') {
                if (! $this->aiBudget()) {
                    return ['wait', $this->now->copy()->addMinute()];
                }
                try {
                    $note = $this->flowAi()->inviteNote($run);
                } catch (\Throwable $e) {
                    $why = 'The AI could not write the note (' . Str::limit(LinkedinFlowAi::fail($e), 150) . '), so it goes without one.';
                }
            }
            $a = $this->makeAction($run, $flow, $node, 'connect', ['text' => $note !== '' ? $note : null, 'aiWritten' => $d['note'] === 'ai' && $note !== '', 'note' => $why]);
            if ($why) {
                $this->event($run, 'notice', $why, [], $node);
            }
        }
        if (! $a->isSettled()) {
            return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
        }
        if ($a->status === 'failed') {
            return ['needs_you', 'The connect request could not be sent: ' . Str::limit((string) $a->lastError, 200)];
        }

        return ['next'];
    }

    private function waitAccept(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        if ($this->connected($run)) {
            $run->connectedAt ??= $this->now;
            $run->save();

            return ['branch', 'accepted', null];
        }
        $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
        $invited = $run->invitedAt ?? (($p && in_array($p->status, ['invited', 'withdrawn'], true)) ? $p->invitedAt : null);
        if (! $invited) {
            return ['branch', 'not_accepted', 'No connect request was sent to them.'];
        }
        $deadline = ($run->nodeEnteredAt ?? $this->now)->copy()->addDays((int) $d['days']);
        if ($this->now->lt($deadline)) {
            return ['wait', $deadline->min($this->now->copy()->addHours(2))];
        }
        if (! empty($d['withdraw']) && ! ($p && $p->status === 'withdrawn')) {
            $a = $this->action($run, $node) ?? $this->makeAction($run, $flow, $node, 'withdraw', []);
            if (! $a->isSettled()) {
                return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
            }
            if ($this->connected($run)) {
                return ['branch', 'accepted', 'They accepted just before it was withdrawn.'];
            }
        }

        return ['branch', 'not_accepted', null];
    }

    private function messageStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            if ($run->replyPending) {
                return $this->skip($run, $node, 'They wrote to you, so this message was not sent.');
            }
            if (! $this->connected($run)) {
                return $this->skip($run, $node, 'Not a 1st-degree connection, so no message was sent.');
            }
            if (! empty($d['onlyAfterSent']) && ! $run->lastSentAt) {
                return $this->skip($run, $node, 'No earlier message of this flow went out to them, so this follow-up was not sent either.');
            }
            $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
            if ($p && $p->messagedAt && ! $run->lastSentAt) {
                // Messaged before this flow had them (a campaign's message still on its way when campaigns moved to Flows): never a second first message.
                $run->fill(['lastSentAt' => $p->messagedAt, 'sentCount' => max(1, (int) $run->sentCount), 'conversationUrn' => $run->conversationUrn ?: $p->conversationUrn])->save();

                return $this->skip($run, $node, 'They already got a message on ' . $p->messagedAt->format('M j') . ', before this flow, so this one was not sent.');
            }
            if ($this->s->messagesEnabled === false) {
                // As the campaigns: nothing is written while Messages is off (the admin is changing the
                // wording), so it goes out with the newest template, text or instructions once it is back on.
                $this->note($run, LinkedinFlows::messagesNote());

                return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
            }
            $ai = false;
            if ($d['mode'] === 'welcome') {
                $accepted = $run->connectedAt ?? $run->nodeEnteredAt ?? $this->now;
                if ($accepted->lt($this->now->copy()->subDays(LinkedinWelcomeMessages::WINDOW_DAYS))) {
                    return $this->skip($run, $node, 'They accepted more than ' . LinkedinWelcomeMessages::WINDOW_DAYS . ' days ago: a thank-you this late reads oddly, so none was sent.');
                }
                [$ok, $text] = $this->aiWrite($run, $node, fn () => $this->flowAi()->welcome($run));
                if (! $ok) {
                    return $text;
                }
                $text = LinkedinMerge::fit(trim((string) $text), 8000);
                $ai = true;
            } elseif ($d['mode'] === 'write') {
                $text = LinkedinMerge::fit(LinkedinMerge::render((string) $d['text'], $this->flowAi()->fields($run)), 8000);
            } elseif ($d['mode'] === 'template') {
                $body = $this->templateBody($d['templateId']);
                if ($body === null) {
                    return ['needs_you', 'The saved message this step uses was deleted. Pick another one in the flow.'];
                }
                $text = LinkedinMerge::fit(LinkedinMerge::render($body, $this->flowAi()->fields($run)), 8000);
            } else {
                [$ok, $text] = $this->aiWrite($run, $node, fn () => $this->flowAi()->message($run, $flow, (string) $d['instruction']));
                if (! $ok) {
                    return $text;
                }
                $ai = true;
            }
            if (trim($text) === '') {
                return $this->skip($run, $node, 'The message came out empty, so nothing was sent.');
            }
            $wait = $ai && $d['approval'] !== 'auto';
            // "Wait before sending": written now, sent that many hours after they got here.
            $due = (int) ($d['delayHours'] ?? 0) > 0 ? ($run->nodeEnteredAt ?? $this->now)->copy()->addHours((int) $d['delayHours']) : $this->now->copy();
            $a = $this->makeAction($run, $flow, $node, 'message', ['text' => $text, 'aiWritten' => $ai, 'status' => $wait ? 'approval' : 'ready', 'dueAt' => $due]);
            if ($wait) {
                $this->event($run, 'approval', 'An AI message waits for your OK (LinkedIn > Flows > Review).', ['text' => $text], $node);

                return ['approval'];
            }
            if ($due->gt($this->now)) {
                $this->event($run, 'wait', 'Message written; it goes out after ' . $due->format('M j, g:i A') . '.', ['text' => $text], $node);
            }
        }

        return $this->afterSend($run, $node, $a);
    }

    private function aiReplyStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            if (trim((string) $run->replyText) === '') {
                return $this->skip($run, $node, 'There is no reply of theirs to answer.');
            }
            [$ok, $text] = $this->aiWrite($run, $node, fn () => $this->flowAi()->reply($run, $flow, (string) $d['instruction'], (string) $d['facts']));
            if (! $ok) {
                return $text;
            }
            if ($text === LinkedinFlowAi::SKIP) {
                $this->makeAction($run, $flow, $node, 'ai_reply', ['status' => 'skipped', 'aiWritten' => true, 'note' => 'The AI did not answer this reply']);

                return ['needs_you', 'The AI chose not to answer their reply (spam, hostile or sensitive). Read it and answer them on LinkedIn yourself.'];
            }
            $run->replyPending = false;
            $run->save();
            $wait = $d['approval'] !== 'auto';
            $delay = random_int(min((int) $d['delayMin'], (int) $d['delayMax']), max((int) $d['delayMin'], (int) $d['delayMax']));
            $a = $this->makeAction($run, $flow, $node, 'ai_reply', ['text' => $text, 'aiWritten' => true, 'status' => $wait ? 'approval' : 'ready',
                'dueAt' => $wait ? null : $this->now->copy()->addMinutes($delay)]);
            if ($wait) {
                $this->event($run, 'approval', 'An AI reply waits for your OK (LinkedIn > Flows > Review).', ['text' => $text], $node);

                return ['approval'];
            }
            $this->event($run, 'wait', 'AI reply written; it goes out around ' . $a->dueAt->format('g:i A') . ', like a person answering.', ['text' => $text], $node);
        }

        return $this->afterSend($run, $node, $a);
    }

    /** A message or AI reply: waiting for its OK, for its time and the limits, or sent. */
    private function afterSend(LinkedinFlowRun $run, array $node, LinkedinFlowAction $a): array
    {
        if ($a->status === 'approval') {
            return ['approval'];
        }
        if (! $a->isSettled()) {
            $this->note($run, $this->s->messagesEnabled === false ? LinkedinFlows::messagesNote() : null);

            return ['wait', ($a->dueAt && $a->dueAt->gt($this->now) ? $a->dueAt->copy() : $this->now->copy()->addMinutes(self::RECHECK_MINUTES))];
        }
        $this->note($run, null);
        if ($a->status === 'failed') {
            return ['needs_you', 'The message could not be sent: ' . Str::limit((string) $a->lastError, 200)];
        }

        return ['next'];
    }

    private function decisionStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        if (trim((string) $run->replyText) === '') {
            return ['branch', LinkedinFlowGraph::OTHER_BRANCH, 'There was no reply to read.'];
        }
        $choices = [];
        foreach ((array) $d['branches'] as $b) {
            $choices[$b['key']] = ['label' => (string) $b['label'], 'description' => (string) ($b['description'] ?? '')];
        }
        [$ok, $picked] = $this->aiWrite($run, $node, fn () => $this->flowAi()->decide($run, $flow, (string) $d['instruction'], $choices));
        if (! $ok) {
            return $picked;
        }
        [$key, $reason] = $picked;

        return ['branch', $key, $reason];
    }

    private function commentStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            $post = $this->ensurePost($run, $flow, $node, $d);
            if ($post !== 'ok') {
                return $post === 'none' ? $this->skip($run, $node, 'No post of theirs from the last ' . LinkedinFlowGraph::days((int) $d['lookbackDays']) . ', so no comment.') : $post;
            }
            $old = LinkedinEngagement::where('usersId', $this->s->usersId)->where('activityUrn', $run->postUrn)->first();
            if ($old && in_array($old->status, ['commented'], true)) {
                $run->engagementId = $old->id;
                $run->save();

                return $this->skip($run, $node, 'You already commented on their latest post.');
            }
            [$ok, $text] = $this->aiWrite($run, $node, fn () => $this->flowAi()->comment($run, (string) $d['instruction']));
            if (! $ok) {
                return $text;
            }
            if ($text === LinkedinAi::SKIP || $text === LinkedinAi::NOFIT) {
                $this->makeAction($run, $flow, $node, 'comment_post', ['status' => 'skipped', 'aiWritten' => true, 'activityUrn' => $run->postUrn, 'note' => 'The AI chose not to comment']);

                return $this->skip($run, $node, 'The AI chose not to comment on their post (sensitive, a job ad, or nothing worth adding).');
            }
            $wait = $d['approval'] !== 'auto';
            $a = $this->makeAction($run, $flow, $node, 'comment_post', ['text' => $text, 'aiWritten' => true, 'activityUrn' => $run->postUrn, 'status' => $wait ? 'approval' : 'ready']);
            if ($wait) {
                $this->event($run, 'approval', 'An AI comment on their post waits for your OK (LinkedIn > Flows > Review).', ['text' => $text], $node);

                return ['approval'];
            }
        }
        if ($a->status === 'approval') {
            return ['approval'];
        }
        if ($a->status === 'ready') {
            // Goes out like an Engage comment: at one of today's planned comment times.
            $e = $this->engagementFor($run, $a, ! empty($d['like']));
            if (! $e) {
                $a->update(['status' => 'skipped', 'note' => 'You already commented on this post', 'doneAt' => $this->now]);

                return $this->skip($run, $node, 'You already commented on this post.');
            }
            $a->update(['status' => 'leased', 'leasedAt' => $this->now, 'engagementId' => $e->id]);
        }
        if ($a->status === 'leased') {
            $e = LinkedinEngagement::find($a->engagementId);
            $status = $e?->status;
            if ($status === 'commented') {
                $a->update(['status' => 'done', 'doneAt' => $this->now, 'note' => $e->lastError ? Str::limit($e->lastError, 250, '') : null]);
                $run->engagementId = $e->id;
                $run->save();
                $this->event($run, 'sent', 'Commented on their post' . ($e->liked ? ' (and liked it)' : ''), ['text' => $e->commentText, 'post' => $e->postUrl], $node);

                return ['next'];
            }
            if (! $e || in_array($status, ['skipped', 'failed'], true)) {
                $a->update(['status' => $status === 'failed' ? 'failed' : 'skipped', 'doneAt' => $this->now, 'lastError' => $e ? Str::limit((string) ($e->lastError ?: $e->statusNote), 480, '') : 'The comment was deleted']);
                $this->event($run, 'skipped', 'The comment did not go out' . ($e && ($e->statusNote || $e->lastError) ? ': ' . Str::limit((string) ($e->statusNote ?: $e->lastError), 200) : '.'), [], $node);

                return ['next'];
            }
            return ['wait', $this->now->copy()->addMinutes(15)];
        }

        return ['next'];
    }

    /** The comment as an Engage comment (status queued), marked as the flow's. */
    private function engagementFor(LinkedinFlowRun $run, LinkedinFlowAction $a, bool $like): ?LinkedinEngagement
    {
        $e = LinkedinEngagement::where('usersId', $this->s->usersId)->where('activityUrn', $a->activityUrn)->first();
        if ($e && $e->status === 'commented') {
            return null;
        }
        $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
        $fields = [
            'status' => 'queued',
            'statusNote' => Str::limit('From LinkedIn flow "' . ($this->flow($run->flowId)?->name ?? '') . '"', 250, ''),
            'commentText' => $a->text,
            'likeIt' => $like,
            'flowRunId' => $run->id,
            'attempts' => 0,
            'lastError' => null,
        ];
        if ($e) {
            $e->update($fields);

            return $e;
        }
        try {
            return LinkedinEngagement::create($fields + [
                'usersId' => $this->s->usersId,
                'campaignId' => $p?->campaignId,
                'prospectId' => $p?->id,
                'contactId' => $run->contactId,
                'activityUrn' => $a->activityUrn,
                'postUrl' => 'https://www.linkedin.com/feed/update/' . $a->activityUrn . '/',
                'postText' => $run->postText,
                'postedAt' => $run->postAt,
                'authorName' => $run->name,
                'authorHeadline' => $run->headline,
                'delete_status' => 'active',
            ]);
        } catch (QueryException $ex) {
            return null;
        }
    }

    private function replyCommentStep(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d): array
    {
        $a = $this->action($run, $node);
        if (! $a) {
            $c = $run->commentId ? LinkedinComment::find($run->commentId) : null;
            if (! $c || $c->authorProfileId !== $run->profileId) {
                $c = LinkedinComment::active()->forUser($this->s->usersId)->where('authorProfileId', $run->profileId)
                    ->where('commentedAt', '>=', $this->now->copy()->subDays(60))->orderByDesc('commentedAt')->first();
            }
            if (! $c) {
                return $this->skip($run, $node, 'No comment of theirs on your posts to answer.');
            }
            if (in_array($c->status, ['replied'], true) || $c->repliedAt) {
                return $this->skip($run, $node, 'Their comment was answered already.');
            }
            $run->commentId = $c->id;
            $run->save();
            [$ok, $text] = $this->aiWrite($run, $node, fn () => $this->flowAi()->commentReply($c, (string) $d['instruction']));
            if (! $ok) {
                return $text;
            }
            $wait = $d['approval'] !== 'auto';
            $a = $this->makeAction($run, $flow, $node, 'reply_comment', ['text' => $text, 'aiWritten' => true, 'commentId' => $c->id, 'status' => $wait ? 'approval' : 'ready']);
            if ($wait) {
                $this->event($run, 'approval', 'An AI reply to their comment waits for your OK (LinkedIn > Flows > Review).', ['text' => $text, 'comment' => $c->body], $node);

                return ['approval'];
            }
        }
        if ($a->status === 'approval') {
            return ['approval'];
        }
        $c = LinkedinComment::find($a->commentId);
        if ($a->status === 'ready') {
            if (! $c || in_array($c->status, ['replied'], true)) {
                $a->update(['status' => 'skipped', 'doneAt' => $this->now, 'note' => 'Their comment was answered already']);

                return $this->skip($run, $node, 'Their comment was answered already.');
            }
            // Goes out like a Comments reply (the next step, inside the daily reply limit).
            $c->update(['replyText' => $a->text, 'likeIt' => ! empty($d['like']), 'status' => 'queued', 'attempts' => 0, 'lastError' => null,
                'statusNote' => Str::limit('From LinkedIn flow "' . $flow->name . '"', 250, '')]);
            $a->update(['status' => 'leased', 'leasedAt' => $this->now]);
        }
        if ($a->status === 'leased') {
            if ($c && $c->status === 'replied') {
                $a->update(['status' => 'done', 'doneAt' => $this->now]);
                $this->event($run, 'sent', 'Replied to their comment on your post', ['text' => $a->text, 'comment' => $c->body], $node);

                return ['next'];
            }
            if (! $c || in_array($c->status, ['skipped', 'failed'], true)) {
                $a->update(['status' => $c && $c->status === 'failed' ? 'failed' : 'skipped', 'doneAt' => $this->now, 'lastError' => $c ? Str::limit((string) $c->lastError, 480, '') : 'The comment is gone']);
                $this->event($run, 'skipped', 'The reply to their comment did not go out' . ($c && $c->lastError ? ': ' . Str::limit($c->lastError, 200) : '.'), [], $node);

                return ['next'];
            }

            return ['wait', $this->now->copy()->addMinutes(10)];
        }

        return ['next'];
    }

    /**
     * Their recent post, for a like or a comment: known already, or looked for now (one read,
     * again a day later while the step's "wait for a post" lasts). 'ok' | 'none' | a step answer.
     */
    private function ensurePost(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, array $d)
    {
        $since = $this->now->copy()->subDays((int) ($d['lookbackDays'] ?? 14));
        if ($run->postUrn && $run->postAt && $run->postAt->gte($since)) {
            return 'ok';
        }
        $suffix = '-f' . (int) $run->finds;
        $find = $this->action($run, $node, $suffix);
        if (! $find) {
            $this->makeAction($run, $flow, $node, 'find_post', ['note' => (string) (int) ($d['lookbackDays'] ?? 14)], $suffix);

            return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
        }
        if (! $find->isSettled()) {
            return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
        }
        if ($run->postUrn && $run->postAt && $run->postAt->gte($since)) {
            return 'ok';
        }
        // None yet: look again tomorrow while the step waits for a post.
        $until = ($run->nodeEnteredAt ?? $this->now)->copy()->addDays((int) ($d['waitDays'] ?? 0));
        if ($this->now->lt($until)) {
            $next = ($find->doneAt ?? $this->now)->copy()->addDay();
            if ($this->now->gte($next)) {
                $run->finds = (int) $run->finds + 1;
                $run->save();

                return ['wait', $this->now->copy()];
            }

            return ['wait', $next->min($until)];
        }

        return 'none';
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Whether they are a 1st-degree connection, as far as DS AXIS knows. */
    public function connected(LinkedinFlowRun $run): bool
    {
        if ($run->connectedAt || $run->source === 'contact') {
            return true;
        }
        if ($run->prospectId) {
            $p = LinkedinProspect::find($run->prospectId);
            if ($p && (in_array($p->status, ['connected', 'messaged', 'followed_up', 'replied'], true) || $p->networkDistance === 'F' || ($p->connectedAt && $p->status !== 'new'))) {
                return true;
            }
        }

        return LinkedinContact::active()->forUser($this->s->usersId)->where('profileId', $run->profileId)->exists();
    }

    /**
     * An AI answer for a step: [true, the answer], or [false, a step answer] when it cannot be
     * written now (no AI set up, enough written this tick, an error: tried again a few times).
     */
    private function aiWrite(LinkedinFlowRun $run, array $node, \Closure $write): array
    {
        if (! $this->flowAi()->available()) {
            return [false, ['needs_you', 'This step needs the AI: set up the provider and key in LinkedIn > Settings > AI, then press Retry.']];
        }
        if (! $this->aiBudget()) {
            return [false, ['wait', $this->now->copy()->addMinute()]];
        }
        try {
            $out = $write();
            $run->attempts = 0;

            return [true, $out];
        } catch (\Throwable $e) {
            $run->attempts = (int) $run->attempts + 1;
            $run->save();
            $why = LinkedinFlowAi::fail($e);
            if ($run->attempts >= LinkedinFlows::MAX_RETRIES) {
                return [false, ['needs_you', 'The AI could not write this step after ' . LinkedinFlows::MAX_RETRIES . ' tries: ' . Str::limit($why, 200)]];
            }
            $this->event($run, 'error', 'The AI could not write it (' . Str::limit($why, 160) . '); trying again in a few minutes.', [], $node);

            return [false, ['wait', $this->now->copy()->addMinutes(5 * $run->attempts)]];
        }
    }

    private function aiBudget(): bool
    {
        if ($this->aiCalls >= self::AI_PER_TICK) {
            return false;
        }
        $this->aiCalls++;

        return true;
    }

    private function flowAi(): LinkedinFlowAi
    {
        return $this->ai ??= new LinkedinFlowAi($this->s);
    }

    private function templateBody($id): ?string
    {
        if (! $id) {
            return null;
        }
        $body = LinkedinTemplate::active()->forUser($this->s->usersId)->where('id', (int) $id)->value('body');

        return trim((string) $body) !== '' ? (string) $body : null;
    }

    private function needsExtension(LinkedinFlowRun $run): array
    {
        $this->note($run, 'This step needs the LinkedIn extension ' . LinkedinFlows::EXTENSION_VERSION . ' (connected: ' . ($this->s->agentVersion ?: 'none')
            . '). Download it in LinkedIn > Settings and reload it in Chrome; this person waits here until then.');

        return ['wait', $this->now->copy()->addMinutes(self::RECHECK_MINUTES)];
    }

    /** A step that does nothing for this person: said in their timeline, then on. */
    private function skip(LinkedinFlowRun $run, array $node, string $why): array
    {
        $this->event($run, 'skipped', $why, [], $node);

        return ['next'];
    }

    private function note(LinkedinFlowRun $run, ?string $note): void
    {
        if ($run->note !== $note) {
            $run->note = $note !== null ? mb_substr($note, 0, 500) : null;
            $run->save();
        }
    }

    public function action(LinkedinFlowRun $run, array $node, string $suffix = ''): ?LinkedinFlowAction
    {
        return LinkedinFlowAction::where('visitKey', self::visitKey($run, $node['id'], $suffix))->first();
    }

    public static function visitKey(LinkedinFlowRun $run, string $nodeId, string $suffix = ''): string
    {
        return $run->id . '-' . $nodeId . '-' . (int) $run->visits . $suffix;
    }

    private function makeAction(LinkedinFlowRun $run, LinkedinFlow $flow, array $node, string $kind, array $attrs, string $suffix = ''): LinkedinFlowAction
    {
        $key = self::visitKey($run, $node['id'], $suffix);
        try {
            return LinkedinFlowAction::create(array_merge([
                'usersId' => $this->s->usersId,
                'flowId' => $flow->id,
                'runId' => $run->id,
                'nodeId' => $node['id'],
                'visitKey' => $key,
                'kind' => $kind,
                'status' => 'ready',
                'dueAt' => $this->now,
                'delete_status' => 'active',
            ], $attrs));
        } catch (QueryException $e) {
            return LinkedinFlowAction::where('visitKey', $key)->firstOrFail();
        }
    }

    private function moveTo(LinkedinFlowRun $run, LinkedinFlowGraph $graph, string $id): void
    {
        $node = $graph->node($id);
        $run->fill([
            'currentNodeId' => $id,
            'currentKind' => $node['kind'] ?? null,
            'nodeEnteredAt' => $this->now,
            'waitUntil' => null,
            'attempts' => 0,
            'finds' => 0,
            'note' => null,
            'visits' => (int) $run->visits + 1,
            'nextAt' => $this->now,
        ]);
        $run->save();
        $this->event($run, 'step', $graph->label($id), [], $node);
    }

    public function finish(LinkedinFlowRun $run, string $status, string $reason): void
    {
        $run->fill(['status' => $status, 'activeKey' => null, 'finishedAt' => $this->now, 'endReason' => mb_substr($reason, 0, 255), 'nextAt' => null]);
        $run->save();
        LinkedinFlowAction::where('runId', $run->id)->whereIn('status', ['approval', 'ready'])
            ->update(['status' => 'cancelled', 'note' => 'The flow ended for this person', 'doneAt' => $this->now]);
        $this->event($run, 'end', ($status === 'stopped' ? 'Stopped: ' : 'Finished: ') . $reason);
    }

    public function needsYou(LinkedinFlowRun $run, ?array $node, string $why): void
    {
        $run->fill(['status' => 'needs_you', 'note' => mb_substr($why, 0, 500), 'nextAt' => null]);
        $run->save();
        $this->event($run, 'notice', 'Needs you: ' . $why, [], $node);
    }

    public function event(LinkedinFlowRun $run, string $type, string $summary, array $detail = [], ?array $node = null, ?string $branch = null): LinkedinFlowEvent
    {
        return LinkedinFlowEvent::create([
            'usersId' => $run->usersId,
            'flowId' => $run->flowId,
            'runId' => $run->id,
            'nodeId' => $node['id'] ?? $run->currentNodeId,
            'kind' => $node['kind'] ?? $run->currentKind,
            'type' => $type,
            'branch' => $branch,
            'summary' => mb_substr($summary, 0, 500),
            'detail' => $detail !== [] ? array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 4000) : $v, $detail) : null,
            'delete_status' => 'active',
        ]);
    }

    /** When a Wait step ends: a random time in its range, on a weekday and inside the active hours when asked. */
    private function waitEnd(array $d): Carbon
    {
        $unit = (string) $d['unit'];
        $min = (int) $d['min'];
        $max = max($min, (int) $d['max']);
        $minutes = ['minutes' => 1, 'hours' => 60, 'days' => 1440][$unit] ?? 1440;
        $at = $this->now->copy()->addSeconds(random_int($min * $minutes * 60, $max * $minutes * 60));
        if (! empty($d['weekdaysOnly'])) {
            while ($at->isWeekend()) {
                $at->addDay();
            }
        }
        if (! empty($d['activeHours']) && ! $this->s->withinActiveHours($at)) {
            $next = $this->s->nextActiveStart($at);
            if ($next) {
                $at = $next->copy()->addMinutes(random_int(5, 50));
            }
        }

        return $at;
    }

    /** $from plus an amount of minutes / hours / days (weekdays only: Saturdays and Sundays not counted). */
    private function later(Carbon $from, int $amount, string $unit, bool $weekdaysOnly): Carbon
    {
        $at = $from->copy();
        if ($weekdaysOnly && $unit === 'days') {
            for ($n = $amount; $n > 0;) {
                $at->addDay();
                if (! $at->isWeekend()) {
                    $n--;
                }
            }

            return $at;
        }
        $at = match ($unit) {
            'minutes' => $at->addMinutes($amount),
            'hours' => $at->addHours($amount),
            default => $at->addDays($amount),
        };
        if ($weekdaysOnly) {
            while ($at->isWeekend()) {
                $at->addDay();
            }
        }

        return $at;
    }

    public function flow(int $id): ?LinkedinFlow
    {
        if (! array_key_exists($id, $this->flows)) {
            $this->flows[$id] = LinkedinFlow::active()->forUser($this->s->usersId)->find($id);
        }

        return $this->flows[$id];
    }

    public function graph(LinkedinFlow $flow): LinkedinFlowGraph
    {
        return $this->graphs[$flow->id] ??= LinkedinFlowGraph::from($flow->graph);
    }

    // ------------------------------------------------------------------
    // Things that happen to people from outside a tick
    // ------------------------------------------------------------------

    /**
     * Their reply came in (the flows' check_replies, or a message the extension did not send
     * because they had answered): kept on the run, and the run woken. A message not sent yet is
     * cancelled (nobody gets a nudge after answering); an AI reply not sent yet is written again
     * for the newest words. At a step that does not answer replies, the flow's reply rule decides:
     * go on (the next "Wait for a reply" sees it), stop, or go to a step.
     */
    public function onReply(LinkedinFlowRun $run, string $text, ?Carbon $at, ?string $conversationUrn = null): void
    {
        $run->fill([
            'replyText' => mb_substr(trim($text), 0, 5000),
            'replyAt' => $at ?? $this->now,
            'replyPending' => true,
            'conversationUrn' => $conversationUrn ?: $run->conversationUrn,
            'nextAt' => $this->now,
        ]);
        $run->save();
        $this->event($run, 'reply', 'They replied: "' . Str::limit(str_replace("\n", ' ', trim($text)), 160) . '"', ['text' => mb_substr(trim($text), 0, 4000)]);
        if ($run->prospectId) {
            $p = LinkedinProspect::find($run->prospectId);
            if ($p) {
                $p->update(['status' => 'replied', 'repliedAt' => $at ?? $this->now, 'replyText' => mb_substr(trim($text), 0, 5000), 'conversationUrn' => $p->conversationUrn ?: $conversationUrn]);
                \App\Models\LinkedinActivity::log($this->s->usersId, 'reply_received', $p->displayName() . ' replied to your message', ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);
            }
        } else {
            \App\Models\LinkedinActivity::log($this->s->usersId, 'reply_received', ($run->name ?: 'Someone') . ' replied to your message (LinkedIn flow)');
        }
        // Unsent messages: never a nudge after they answered.
        $unsent = LinkedinFlowAction::where('runId', $run->id)->whereIn('kind', ['message', 'ai_reply'])->whereIn('status', ['approval', 'ready'])->get();
        foreach ($unsent as $a) {
            $a->update(['status' => 'cancelled', 'doneAt' => $this->now, 'note' => $a->kind === 'ai_reply' ? 'They wrote again before it went out' : 'They replied before it went out']);
            $this->event($run, 'skipped', $a->kind === 'ai_reply' ? 'They wrote again before the AI reply went out: it is written again for their newest words.' : 'They replied, so the message waiting to go out was not sent.');
        }
        $flow = $this->flow($run->flowId);
        if (! $flow || ! $run->isLive()) {
            return;
        }
        $graph = $this->graph($flow);
        if ($run->status === 'approval' && $unsent->isNotEmpty()) {
            $run->status = 'active';
            $run->save();
        }
        if ($run->currentKind === 'ai_reply' && $unsent->where('kind', 'ai_reply')->isNotEmpty()) {
            // Written again for the newest words: the same step, a new visit.
            $this->moveTo($run, $graph, $run->currentNodeId);

            return;
        }
        if (in_array($run->currentKind, ['wait_reply', 'decision', 'ai_reply'], true) || $run->status !== 'active') {
            return;
        }
        $rule = (string) ($flow->replyRule ?: 'continue');
        if ($rule === 'stop') {
            $this->finish($run, 'done', 'They replied, so the flow stopped here. Answer them on LinkedIn.');
            $this->event($run, 'notice', ($run->name ?: 'Someone') . ' replied: the flow stopped for them. Answer them on LinkedIn.');
        } elseif ($rule === 'goto' && $graph->has((string) $flow->replyTarget)) {
            $this->moveTo($run, $graph, (string) $flow->replyTarget);
        }
    }

    /**
     * An AI message not sent yet is dropped and written again for its step (Messages switched
     * back on: the newest instructions). The time they got to the step is kept, so a "wait
     * before sending" still counts from then.
     */
    public function rewriteMessage(LinkedinFlowAction $a): void
    {
        if (! in_array($a->status, ['ready', 'approval'], true)) {
            return;
        }
        $a->update(['status' => 'cancelled', 'doneAt' => $this->now, 'note' => 'Written again after Messages was switched back on']);
        $run = LinkedinFlowRun::find($a->runId);
        $flow = $run ? $this->flow($run->flowId) : null;
        if (! $run || ! $flow || ! $run->isLive() || $run->currentNodeId !== $a->nodeId) {
            return;
        }
        $entered = $run->nodeEnteredAt;
        $run->status = 'active';
        $this->moveTo($run, $this->graph($flow), $run->currentNodeId);
        $run->nodeEnteredAt = $entered;
        $run->save();
    }

    /** They are seen connected (the connections list): kept, and a person waiting for it woken. */
    public function onConnected(LinkedinFlowRun $run, ?Carbon $at): void
    {
        if ($run->connectedAt) {
            return;
        }
        $run->connectedAt = $at ?? $this->now;
        if ($run->currentKind === 'wait_accept' && $run->status === 'active') {
            $run->nextAt = $this->now;
        }
        $run->save();
        $this->event($run, 'done', 'They accepted your connect request');
    }

    /** Steps handed out with no word back for a long time: a write is taken as "may have gone out" (never again), a read is tried again. */
    private function settleLost(): void
    {
        $old = LinkedinFlowAction::where('usersId', $this->s->usersId)->where('status', 'leased')->whereNotNull('taskId')
            ->where('leasedAt', '<', $this->now->copy()->subMinutes(self::LEASE_LOST_MINUTES))->limit(50)->get();
        foreach ($old as $a) {
            $task = LinkedinAgentTask::find($a->taskId);
            if ($task && $task->status === 'leased') {
                continue;
            }
            (new LinkedinFlowResults($this->s, $this->now))->lost($a);
        }
    }
}
