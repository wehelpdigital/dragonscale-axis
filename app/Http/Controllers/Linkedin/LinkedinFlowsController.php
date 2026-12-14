<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\Flows\LinkedinFlowEngine;
use App\Services\Linkedin\Flows\LinkedinFlowGraph;
use App\Services\Linkedin\Flows\LinkedinFlows;
use App\Services\Linkedin\Flows\LinkedinFlowStarters;
use App\Services\Linkedin\LinkedinMerge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * LinkedIn > Flows: AI-powered if/else per person, drawn with the shared flow builder
 * (public/ai-flow). The list of flows (on/off, numbers, ready-made ones to start from), the
 * builder page (save, check, switch on, people in it, a person's timeline) and the review
 * list (AI messages, replies and comments waiting for an OK, the AI's path choices and why,
 * people who need you). The engine is LinkedinFlowEngine (linkedin:run, every minute).
 */
class LinkedinFlowsController extends LinkedinController
{
    // ==================== PAGES ====================

    public function index()
    {
        if (! $this->installed() || ! LinkedinFlows::installed()) {
            return $this->notInstalled('Flows');
        }

        return view('linkedin.flows', ['starters' => LinkedinFlowStarters::list()]);
    }

    public function edit(Request $request)
    {
        if (! $this->installed() || ! LinkedinFlows::installed()) {
            return $this->notInstalled('Flows');
        }
        $flow = $this->owned((int) $request->query('id'));
        if (! $flow) {
            return redirect()->route('linkedin-flows.index')->with('error', 'That flow was not found.');
        }

        return view('linkedin.flow-edit', ['flow' => $flow, 'options' => $this->builderOptions(), 'fields' => LinkedinMerge::FIELDS]);
    }

    public function review()
    {
        if (! $this->installed() || ! LinkedinFlows::installed()) {
            return $this->notInstalled('Flows');
        }

        return view('linkedin.flow-review');
    }

    // ==================== FLOWS ====================

    public function listData()
    {
        try {
            $uid = $this->userId();
            $s = $this->settings();
            $flows = LinkedinFlow::active()->forUser($uid)->orderByDesc('status')->orderByDesc('updated_at')->get();
            $runs = LinkedinFlowRun::where('usersId', $uid)->groupBy('flowId', 'status')->selectRaw('flowId, status, COUNT(*) as n')->get();
            $sent = LinkedinFlowAction::where('usersId', $uid)->whereIn('status', ['done', 'unknown'])->whereIn('kind', ['message', 'ai_reply'])
                ->groupBy('flowId')->selectRaw('flowId, COUNT(*) as n')->pluck('n', 'flowId');
            $list = $flows->map(function (LinkedinFlow $flow) use ($runs, $sent) {
                $mine = $runs->where('flowId', $flow->id);
                $graph = LinkedinFlowGraph::from($flow->graph);

                return [
                    'id' => (int) $flow->id,
                    'name' => (string) $flow->name,
                    'on' => $flow->isOn(),
                    'steps' => count($graph->nodes()),
                    'usesAi' => $graph->usesAi(),
                    'inFlow' => (int) $mine->whereIn('status', LinkedinFlowRun::LIVE)->sum('n'),
                    'needsYou' => (int) $mine->whereIn('status', ['approval', 'needs_you'])->sum('n'),
                    'finished' => (int) $mine->whereIn('status', ['done', 'stopped'])->sum('n'),
                    'sent' => (int) ($sent[$flow->id] ?? 0),
                    'updated' => $flow->updated_at ? $flow->updated_at->diffForHumans() : '',
                    'editUrl' => route('linkedin-flows.edit', ['id' => $flow->id]),
                ];
            })->values()->all();

            return $this->json([
                'flows' => $list,
                'anyOn' => $flows->contains(fn ($f) => $f->isOn()),
                'setup' => $this->setup(),
                'review' => $this->reviewCounts(),
            ]);
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flows list failed: ' . $e->getMessage());

            return $this->fail('Could not load the flows.', 500);
        }
    }

    public function create(Request $request)
    {
        try {
            $key = (string) $request->input('starter', LinkedinFlowStarters::BLANK);
            $starters = LinkedinFlowStarters::list();
            if (! isset($starters[$key])) {
                return $this->fail('Pick one of the ready-made flows.');
            }
            $uid = $this->userId();
            $name = $starters[$key]['name'];
            $taken = LinkedinFlow::active()->forUser($uid)->where('name', 'like', $name . '%')->count();
            $flow = LinkedinFlow::create([
                'usersId' => $uid,
                'name' => $taken > 0 ? $name . ' (' . ($taken + 1) . ')' : $name,
                'status' => 'off',
                'graph' => LinkedinFlowGraph::from(LinkedinFlowStarters::graph($key))->toJson(),
                'replyRule' => 'continue',
                'source' => $key,
                'delete_status' => 'active',
            ]);

            return $this->json(['id' => (int) $flow->id, 'editUrl' => route('linkedin-flows.edit', ['id' => $flow->id])], 'Flow made. It is off until you switch it on.');
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow create failed: ' . $e->getMessage());

            return $this->fail('Could not make the flow.', 500);
        }
    }

    public function get(Request $request)
    {
        try {
            $flow = $this->owned((int) $request->query('id'));
            if (! $flow) {
                return $this->fail('That flow was not found.', 404);
            }
            $graph = LinkedinFlowGraph::from($flow->graph)->validate($this->context());

            return $this->json([
                'flow' => $this->present($flow),
                'graph' => $graph->toArray(),
                'errors' => $graph->errors(),
                'warnings' => $graph->warnings(),
                'stats' => $this->stats($flow, $graph),
                'setup' => $this->setup(),
                'review' => $this->reviewCounts(),
            ]);
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow get failed: ' . $e->getMessage());

            return $this->fail('Could not load the flow.', 500);
        }
    }

    /** Check a flow without saving it. */
    public function check(Request $request)
    {
        $graph = LinkedinFlowGraph::from((string) $request->input('graph', ''))->validate($this->context());

        return $this->json(['valid' => $graph->isValid(), 'errors' => $graph->errors(), 'warnings' => $graph->warnings()],
            $graph->isValid() ? 'No problems found.' : 'Some steps need a fix.');
    }

    public function save(Request $request)
    {
        try {
            $v = Validator::make($request->all(), [
                'id' => 'required|integer|min:1',
                'name' => 'required|string|max:190',
                'graph' => 'required|string|max:1000000',
                'aboutMe' => 'nullable|string|max:6000',
                'replyRule' => 'nullable|in:continue,stop,goto',
                'replyTarget' => 'nullable|string|max:40',
            ], [
                'name.required' => 'Give the flow a name.',
                'graph.required' => 'The flow is empty.',
                'aboutMe.max' => '"About me and my work" can be at most 6,000 characters.',
            ]);
            if ($v->fails()) {
                return $this->invalid($v);
            }
            $flow = $this->owned((int) $request->input('id'));
            if (! $flow) {
                return $this->fail('That flow was not found.', 404);
            }
            $graph = LinkedinFlowGraph::from((string) $request->input('graph'))->validate($this->context());
            $rule = (string) ($request->input('replyRule') ?: 'continue');
            $target = trim((string) $request->input('replyTarget', ''));
            if ($rule === 'goto' && (! $graph->has($target) || ($graph->node($target)['kind'] ?? '') === 'start')) {
                return $this->fail('Pick the step to go to when they reply (under "When they reply at another step").');
            }
            if ($flow->isOn() && ! $graph->isValid()) {
                return $this->fail('The flow is on, so it can only be saved without problems. ' . $graph->firstError(), 422, ['errors' => $graph->errors(), 'warnings' => $graph->warnings()]);
            }
            // People sitting at steps that are no longer there stop (after the admin said OK).
            $orphans = LinkedinFlowRun::where('flowId', $flow->id)->live()->get()->filter(fn ($run) => ! $graph->has($run->currentNodeId));
            if ($orphans->isNotEmpty() && ! $request->boolean('confirm')) {
                return $this->fail($orphans->count() . ' person(s) are at steps you removed. If you save, the flow stops for them.', 409, ['needsConfirm' => true, 'count' => $orphans->count()]);
            }
            $flow->fill([
                'name' => trim((string) $request->input('name')),
                'graph' => $graph->toJson(),
                'aboutMe' => trim((string) $request->input('aboutMe', '')) ?: null,
                'replyRule' => $rule,
                'replyTarget' => $rule === 'goto' ? $target : null,
            ])->save();
            if ($orphans->isNotEmpty()) {
                $engine = new LinkedinFlowEngine($this->settings());
                foreach ($orphans as $run) {
                    $engine->finish($run, 'stopped', 'Its step was removed from the flow.');
                }
            }

            return $this->json([
                'graph' => $graph->toArray(),
                'errors' => $graph->errors(),
                'warnings' => $graph->warnings(),
                'stats' => $this->stats($flow, $graph),
                'flow' => $this->present($flow),
            ], $graph->isValid() ? 'Flow saved.' : 'Saved. Some steps still need a fix before you can switch it on.');
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow save failed: ' . $e->getMessage());

            return $this->fail('Could not save the flow.', 500);
        }
    }

    public function switchFlow(Request $request)
    {
        try {
            $flow = $this->owned((int) $request->input('id'));
            if (! $flow) {
                return $this->fail('That flow was not found.', 404);
            }
            if (! $request->boolean('on')) {
                $flow->update(['status' => 'off']);

                return $this->json(['flow' => $this->present($flow)], 'The flow is off. People in it wait where they are; nobody new goes in.');
            }
            $s = $this->settings();
            if (! $s->agentTokenHash) {
                return $this->fail('Connect the Chrome extension first (LinkedIn > Settings > Chrome extension): flows act through it.');
            }
            $graph = LinkedinFlowGraph::from($flow->graph)->validate($this->context());
            if (! $graph->isValid()) {
                return $this->fail('Fix this first: ' . $graph->firstError(), 422, ['errors' => $graph->errors()]);
            }
            if ($graph->usesAi() && ! $s->hasAi()) {
                return $this->fail('This flow has AI steps. Add an AI provider and key in LinkedIn > Settings > AI first.');
            }
            $flow->fill(['status' => 'on', 'switchedOnAt' => $flow->switchedOnAt ?: \App\Models\LinkedinSetting::now()])->save();
            $notes = ['The flow is on. People its Start step picks go in, a few a day (linkedin:run, every minute).'];
            $kinds = $graph->kinds();
            if (array_intersect($kinds, LinkedinFlowGraph::NEW_EXTENSION) && ! LinkedinFlows::supported($s)) {
                $notes[] = 'Its view / follow / like steps need the extension ' . LinkedinFlows::EXTENSION_VERSION . ': people wait at them until you update it.';
            }
            if (array_intersect($kinds, LinkedinFlowGraph::MESSAGES) && $s->messagesEnabled === false) {
                $notes[] = 'Messages are switched off in Settings > What runs, so its messages and AI replies wait until you switch them on.';
            }
            if ((array_intersect($kinds, ['check_comments', 'reply_comment']) || ! empty(($graph->start()['data'] ?? [])['commenters'])) && ! $s->commentsEnabled) {
                $notes[] = 'Comments on your posts are read only while Comments is on (Settings > What runs).';
            }

            return $this->json(['flow' => $this->present($flow)], implode(' ', $notes));
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow switch failed: ' . $e->getMessage());

            return $this->fail('Could not switch the flow.', 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $flow = $this->owned((int) $request->input('id'));
            if (! $flow) {
                return $this->fail('That flow was not found.', 404);
            }
            $flow->update(['status' => 'off', 'delete_status' => 'deleted']);
            $engine = new LinkedinFlowEngine($this->settings());
            $stopped = 0;
            foreach (LinkedinFlowRun::where('flowId', $flow->id)->live()->get() as $run) {
                $engine->finish($run, 'stopped', 'The flow was deleted.');
                $stopped++;
            }

            return $this->json(null, 'Flow deleted.' . ($stopped ? ' It stopped for ' . $stopped . ' person(s).' : ''));
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow delete failed: ' . $e->getMessage());

            return $this->fail('Could not delete the flow.', 500);
        }
    }

    // ==================== PEOPLE ====================

    public function runs(Request $request)
    {
        try {
            $flow = $this->owned((int) $request->query('id'));
            if (! $flow) {
                return $this->fail('That flow was not found.', 404);
            }
            $graph = LinkedinFlowGraph::from($flow->graph);
            $status = (string) $request->query('status', 'live');
            $q = LinkedinFlowRun::where('flowId', $flow->id)->where('usersId', $this->userId());
            $status === 'live' ? $q->live() : ($status === 'finished' ? $q->whereIn('status', ['done', 'stopped']) : $q->whereIn('status', ['approval', 'needs_you']));
            $runs = $q->orderByDesc('updated_at')->limit(200)->get();

            return $this->json(['runs' => $runs->map(fn (LinkedinFlowRun $r) => [
                'id' => (int) $r->id,
                'name' => $r->name ?: 'LinkedIn member',
                'headline' => Str::limit((string) $r->headline, 90),
                'url' => $r->linkedinUrl(),
                'source' => ['campaign' => 'Campaign', 'contact' => 'Connection', 'commenter' => 'Commenter'][$r->source] ?? $r->source,
                'status' => $r->status,
                'statusLabel' => LinkedinFlowRun::STATUSES[$r->status] ?? $r->status,
                'step' => $r->isLive() ? $graph->label($r->currentNodeId) : ($r->endReason ?: ''),
                'nodeId' => $r->currentNodeId,
                'note' => $r->note,
                'stage' => $r->stage,
                'next' => $r->isLive() && $r->nextAt ? $r->nextAt->format('M j, g:i A') : null,
                'started' => $r->startedAt?->format('M j, g:i A'),
            ])->values()->all()]);
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow runs failed: ' . $e->getMessage());

            return $this->fail('Could not load the people.', 500);
        }
    }

    public function timeline(Request $request)
    {
        $run = LinkedinFlowRun::where('usersId', $this->userId())->find((int) $request->query('run'));
        if (! $run) {
            return $this->fail('That person was not found.', 404);
        }
        $flow = LinkedinFlow::find($run->flowId);
        $graph = LinkedinFlowGraph::from($flow?->graph);
        $events = LinkedinFlowEvent::where('runId', $run->id)->orderBy('id')->limit(400)->get();

        return $this->json([
            'run' => ['id' => (int) $run->id, 'name' => $run->name, 'headline' => $run->headline, 'url' => $run->linkedinUrl(), 'status' => $run->status,
                'statusLabel' => LinkedinFlowRun::STATUSES[$run->status] ?? $run->status, 'note' => $run->note, 'stage' => $run->stage,
                'step' => $run->isLive() ? $graph->label($run->currentNodeId) : $run->endReason, 'flow' => $flow?->name],
            'events' => $events->map(fn (LinkedinFlowEvent $e) => [
                'at' => $e->created_at?->format('M j, g:i A'),
                'type' => $e->type,
                'step' => $e->nodeId && $graph->has($e->nodeId) ? $graph->label($e->nodeId) : null,
                'summary' => $e->summary,
                'text' => ($e->detail ?? [])['text'] ?? null,
                'reason' => ($e->detail ?? [])['reason'] ?? null,
            ])->values()->all(),
        ]);
    }

    /** stop | retry | skip (a person's run, from the people list or the review page). */
    public function runAction(Request $request)
    {
        $run = LinkedinFlowRun::where('usersId', $this->userId())->find((int) $request->input('run'));
        if (! $run || ! $run->isLive()) {
            return $this->fail('That person is not in a flow any more.', 404);
        }
        $engine = new LinkedinFlowEngine($this->settings());
        $do = (string) $request->input('do');
        if ($do === 'stop') {
            $engine->finish($run, 'stopped', 'Stopped by you.');

            return $this->json(null, 'Stopped for ' . ($run->name ?: 'this person') . '.');
        }
        if ($do === 'retry') {
            $run->fill(['status' => 'active', 'attempts' => 0, 'note' => null, 'nextAt' => \App\Models\LinkedinSetting::now()])->save();
            $engine->event($run, 'step', 'You pressed Retry.');

            return $this->json(null, 'It tries again within a minute.');
        }
        if ($do === 'skip') {
            $flow = LinkedinFlow::find($run->flowId);
            $graph = LinkedinFlowGraph::from($flow?->graph);
            $node = $graph->node($run->currentNodeId);
            if (! $node || in_array($node['kind'], LinkedinFlowGraph::BRANCHING, true)) {
                return $this->fail('A step with paths cannot be skipped: Retry it, or stop the flow for them.');
            }
            LinkedinFlowAction::where('runId', $run->id)->whereIn('status', ['approval', 'ready'])->update(['status' => 'skipped', 'note' => 'Skipped by you', 'doneAt' => \App\Models\LinkedinSetting::now()]);
            $next = $graph->next($node['id']);
            if ($next === null) {
                $engine->finish($run, 'done', 'You skipped the last step.');
            } else {
                $run->fill(['status' => 'active', 'currentNodeId' => $next, 'currentKind' => $graph->node($next)['kind'], 'nodeEnteredAt' => \App\Models\LinkedinSetting::now(),
                    'visits' => (int) $run->visits + 1, 'waitUntil' => null, 'attempts' => 0, 'note' => null, 'nextAt' => \App\Models\LinkedinSetting::now()])->save();
                $engine->event($run, 'skipped', 'You skipped ' . $graph->label($node['id']) . '.');
            }

            return $this->json(null, 'Skipped.');
        }

        return $this->fail('Unknown action.');
    }

    // ==================== REVIEW ====================

    public function reviewData()
    {
        try {
            $uid = $this->userId();
            $flows = LinkedinFlow::where('usersId', $uid)->get()->keyBy('id');
            $graphs = [];
            $graphOf = function ($flowId) use ($flows, &$graphs) {
                return $graphs[$flowId] ??= LinkedinFlowGraph::from($flows[$flowId]->graph ?? null);
            };
            $actions = LinkedinFlowAction::where('usersId', $uid)->where('status', 'approval')->orderBy('id')->limit(100)->get();
            $runs = LinkedinFlowRun::whereIn('id', $actions->pluck('runId'))->get()->keyBy('id');
            $approvals = $actions->map(function (LinkedinFlowAction $a) use ($runs, $flows, $graphOf) {
                $run = $runs[$a->runId] ?? null;
                $why = LinkedinFlowEvent::where('runId', $a->runId)->where('type', 'branch')->where('kind', 'decision')->orderByDesc('id')->first();
                $comment = $a->commentId ? LinkedinComment::find($a->commentId) : null;

                return [
                    'id' => (int) $a->id,
                    'kind' => $a->kind,
                    'kindLabel' => LinkedinFlowAction::KINDS[$a->kind] ?? $a->kind,
                    'text' => (string) $a->text,
                    'max' => in_array($a->kind, ['comment_post', 'reply_comment'], true) ? 1250 : 8000,
                    'flow' => $flows[$a->flowId]->name ?? '',
                    'flowUrl' => route('linkedin-flows.edit', ['id' => $a->flowId]),
                    'step' => $graphOf($a->flowId)->label($a->nodeId),
                    'runId' => (int) $a->runId,
                    'name' => $run->name ?? 'LinkedIn member',
                    'headline' => Str::limit((string) ($run->headline ?? ''), 100),
                    'url' => $run ? $run->linkedinUrl() : null,
                    'theirReply' => in_array($a->kind, ['ai_reply'], true) ? (string) ($run->replyText ?? '') : null,
                    'theirPost' => $a->kind === 'comment_post' ? Str::limit((string) ($run->postText ?? ''), 600) : null,
                    'theirComment' => $comment ? Str::limit((string) $comment->body, 600) : null,
                    'choice' => $why && $a->kind === 'ai_reply' ? $why->summary : null,
                    'at' => $a->created_at?->format('M j, g:i A'),
                ];
            })->values()->all();
            $needs = LinkedinFlowRun::where('usersId', $uid)->where('status', 'needs_you')->orderByDesc('updated_at')->limit(100)->get();
            $needsYou = $needs->map(fn (LinkedinFlowRun $r) => [
                'runId' => (int) $r->id,
                'name' => $r->name ?: 'LinkedIn member',
                'url' => $r->linkedinUrl(),
                'flow' => $flows[$r->flowId]->name ?? '',
                'flowUrl' => route('linkedin-flows.edit', ['id' => $r->flowId]),
                'step' => $graphOf($r->flowId)->label($r->currentNodeId),
                'note' => (string) $r->note,
            ])->values()->all();
            $choices = LinkedinFlowEvent::where('usersId', $uid)->where('type', 'branch')->where('kind', 'decision')->orderByDesc('id')->limit(30)->get();
            $names = LinkedinFlowRun::whereIn('id', $choices->pluck('runId'))->pluck('name', 'id');
            $notices = LinkedinFlowEvent::where('usersId', $uid)->where('type', 'notice')->whereNull('seenAt')->orderByDesc('id')->limit(50)->get();
            $noticeNames = LinkedinFlowRun::whereIn('id', $notices->pluck('runId'))->pluck('name', 'id');

            return $this->json([
                'approvals' => $approvals,
                'needsYou' => $needsYou,
                'choices' => $choices->map(fn (LinkedinFlowEvent $e) => [
                    'runId' => (int) $e->runId, 'name' => $names[$e->runId] ?? 'LinkedIn member', 'flow' => $flows[$e->flowId]->name ?? '',
                    'summary' => $e->summary, 'at' => $e->created_at?->format('M j, g:i A'),
                ])->values()->all(),
                'notices' => $notices->map(fn (LinkedinFlowEvent $e) => [
                    'id' => (int) $e->id, 'runId' => (int) $e->runId, 'name' => $noticeNames[$e->runId] ?? '', 'flow' => $flows[$e->flowId]->name ?? '',
                    'summary' => $e->summary, 'at' => $e->created_at?->format('M j, g:i A'),
                ])->values()->all(),
                'messagesOff' => $this->settings()->messagesEnabled === false,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Linkedin] flow review failed: ' . $e->getMessage());

            return $this->fail('Could not load the review list.', 500);
        }
    }

    /** approve (with the words as edited) | skip | save (keep editing later). */
    public function action(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'do' => 'required|in:approve,skip,save',
            'text' => 'nullable|string|max:8000',
        ], ['text.max' => 'That is longer than LinkedIn takes.']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $a = LinkedinFlowAction::where('usersId', $this->userId())->find((int) $request->input('id'));
        if (! $a || $a->status !== 'approval') {
            return $this->fail('That is not waiting for your OK any more.', 404);
        }
        $run = LinkedinFlowRun::find($a->runId);
        $engine = new LinkedinFlowEngine($this->settings());
        $now = \App\Models\LinkedinSetting::now();
        $text = trim((string) $request->input('text', $a->text));
        $max = in_array($a->kind, ['comment_post', 'reply_comment'], true) ? 1250 : 8000;
        if (mb_strlen($text) > $max) {
            return $this->fail('That is longer than LinkedIn takes (' . number_format($max) . ' characters).');
        }
        $do = (string) $request->input('do');
        if ($do === 'save') {
            $a->update(['text' => $text]);

            return $this->json(null, 'Saved.');
        }
        if ($do === 'approve') {
            if ($text === '') {
                return $this->fail('Write something first, or press Skip.');
            }
            $a->update(['text' => $text, 'status' => 'ready', 'approvedAt' => $now, 'dueAt' => $now]);
            if ($run) {
                $engine->event($run, 'approval', 'You said OK' . ($text !== '' ? '' : ''), ['text' => $text]);
            }
        } else {
            $a->update(['status' => 'skipped', 'doneAt' => $now, 'note' => 'Skipped by you']);
            $run && $engine->event($run, 'skipped', 'You skipped it: nothing was sent.');
        }
        if ($run && $run->status === 'approval') {
            $run->fill(['status' => 'active', 'nextAt' => $now])->save();
        }

        return $this->json(null, $do === 'approve'
            ? ($a->kind === 'comment_post' ? 'OK. It goes out at one of today\'s comment times.' : ($this->settings()->messagesEnabled === false && in_array($a->kind, ['message', 'ai_reply'], true)
                ? 'OK. Messages are switched off in Settings > What runs, so it waits until you switch them on.' : 'OK. It goes out at the next step of the extension.'))
            : 'Skipped. The flow goes on for them.');
    }

    public function seen(Request $request)
    {
        LinkedinFlowEvent::where('usersId', $this->userId())->where('type', 'notice')->whereNull('seenAt')
            ->when($request->filled('id'), fn ($q) => $q->where('id', (int) $request->input('id')))
            ->update(['seenAt' => \App\Models\LinkedinSetting::now()]);

        return $this->json(null, 'Marked as seen.');
    }

    // ==================== HELPERS ====================

    private function owned(int $id): ?LinkedinFlow
    {
        return $id > 0 ? LinkedinFlow::active()->forUser($this->userId())->find($id) : null;
    }

    private function present(LinkedinFlow $flow): array
    {
        return [
            'id' => (int) $flow->id,
            'name' => (string) $flow->name,
            'on' => $flow->isOn(),
            'aboutMe' => (string) $flow->aboutMe,
            'replyRule' => (string) ($flow->replyRule ?: 'continue'),
            'replyTarget' => (string) $flow->replyTarget,
        ];
    }

    private function context(): array
    {
        $templates = LinkedinTemplate::active()->forUser($this->userId())->pluck('name', 'id')->all();

        return ['templates' => $templates, 'version' => (string) ($this->settings()->agentVersion ?? '')];
    }

    /** What the flows depend on, in plain words for the pages. */
    private function setup(): array
    {
        $s = $this->settings();

        return [
            'extension' => (bool) $s->agentTokenHash,
            'version' => (string) $s->agentVersion,
            'needVersion' => LinkedinFlows::EXTENSION_VERSION,
            'newSteps' => LinkedinFlows::supported($s),
            'ai' => $s->hasAi(),
            'messages' => $s->messagesEnabled !== false,
            'comments' => (bool) $s->commentsEnabled,
            'engage' => (bool) $s->engageEnabled,
            'outreach' => (bool) $s->outreachEnabled,
        ];
    }

    private function reviewCounts(): array
    {
        $uid = $this->userId();

        return [
            'approvals' => LinkedinFlowAction::where('usersId', $uid)->where('status', 'approval')->count(),
            'needsYou' => LinkedinFlowRun::where('usersId', $uid)->where('status', 'needs_you')->count(),
            'notices' => LinkedinFlowEvent::where('usersId', $uid)->where('type', 'notice')->whereNull('seenAt')->count(),
        ];
    }

    /** The builder's options: campaigns, saved messages and notes, merge fields. */
    private function builderOptions(): array
    {
        $uid = $this->userId();

        return [
            'campaigns' => LinkedinCampaign::active()->forUser($uid)->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (int) $c->id, 'label' => (string) $c->name])->values()->all(),
            'messages' => LinkedinTemplate::active()->forUser($uid)->where('kind', 'message')->orderBy('name')->get(['id', 'name'])->map(fn ($t) => ['value' => (int) $t->id, 'label' => (string) $t->name])->values()->all(),
            'notes' => LinkedinTemplate::active()->forUser($uid)->where('kind', 'invite_note')->orderBy('name')->get(['id', 'name'])->map(fn ($t) => ['value' => (int) $t->id, 'label' => (string) $t->name])->values()->all(),
            'tokens' => collect(LinkedinMerge::FIELDS)->map(fn ($label, $key) => ['label' => $label, 'value' => '{' . $key . '}'])->values()->all(),
            'needVersion' => LinkedinFlows::EXTENSION_VERSION,
        ];
    }

    /** Numbers on the builder's steps: people here now, passed, and per path. */
    private function stats(LinkedinFlow $flow, LinkedinFlowGraph $graph): array
    {
        $here = LinkedinFlowRun::where('flowId', $flow->id)->live()->groupBy('currentNodeId')->selectRaw('currentNodeId, COUNT(*) as n')->pluck('n', 'currentNodeId');
        $reached = LinkedinFlowEvent::where('flowId', $flow->id)->whereIn('type', ['step', 'enter'])->groupBy('nodeId')->selectRaw('nodeId, COUNT(*) as n')->pluck('n', 'nodeId');
        $sent = LinkedinFlowEvent::where('flowId', $flow->id)->whereIn('type', ['sent', 'done'])->groupBy('nodeId')->selectRaw('nodeId, COUNT(*) as n')->pluck('n', 'nodeId');
        $branches = LinkedinFlowEvent::where('flowId', $flow->id)->where('type', 'branch')->groupBy('nodeId', 'branch')->selectRaw('nodeId, branch, COUNT(*) as n')->get();
        $out = [];
        foreach ($graph->nodes() as $id => $node) {
            $bits = [];
            if (($reached[$id] ?? 0) > 0) {
                $bits[] = $reached[$id] . ' reached';
            }
            if (($sent[$id] ?? 0) > 0 && in_array($node['kind'], LinkedinFlowGraph::ACTIONS, true)) {
                $bits[] = $sent[$id] . ' done';
            }
            if (($here[$id] ?? 0) > 0) {
                $bits[] = $here[$id] . ' here now';
            }
            $entry = [];
            if ($bits) {
                $entry['text'] = implode(' · ', $bits);
            }
            $per = $branches->where('nodeId', $id)->pluck('n', 'branch')->map(fn ($n) => (int) $n)->all();
            if ($per) {
                $entry['branches'] = $per;
            }
            if ($entry) {
                $out[$id] = $entry;
            }
        }

        return ['nodes' => $out];
    }
}
