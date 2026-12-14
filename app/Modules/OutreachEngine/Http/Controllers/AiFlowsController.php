<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Flows\FlowAi;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\Flows\FlowStats;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Flows\FlowThread;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\TemplateRenderService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > AI Flows: the list of flows, the builder (public/ai-flow/ai-flow-builder.js
 * with Lead Finder's step kinds), the leads in a flow with their timelines, and Review
 * (AI emails waiting for the owner's OK, leads that need a decision, "Notify me" notices).
 */
class AiFlowsController extends Controller
{
    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    // ==================== PAGES ====================

    public function index()
    {
        return view('outreach::ai-flows', [
            'starters' => FlowStarters::list(),
        ]);
    }

    public function edit(Request $request)
    {
        $flow = $this->ownedFlow((int) $request->query('id'));

        if (!$flow) {
            return redirect()->route('outreach.aiflows')->with('error', 'That flow was not found.');
        }

        $userId = (int) Auth::id();

        return view('outreach::ai-flow-edit', [
            'flow' => $flow,
            'options' => $this->builderOptions($userId),
            'placeholders' => OutreachEmailTemplate::PLACEHOLDERS,
        ]);
    }

    public function review()
    {
        return view('outreach::ai-flow-review');
    }

    // ==================== FLOWS ====================

    public function listData()
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->forUser($userId);
            $flows = OutreachFlow::query()->active()->forUser($userId)->orderByDesc('status')->orderByDesc('updated_at')->get();

            $runs = OutreachFlowRun::query()->active()->forUser($userId)
                ->groupBy('flowId', 'status')->selectRaw('flowId, status, COUNT(*) as n')->get();
            $sent = OutreachEmailLog::query()->active()->forUser($userId)->whereNotNull('flowId')->sent()
                ->groupBy('flowId')->selectRaw('flowId, COUNT(*) as n')->pluck('n', 'flowId');

            $list = $flows->map(function (OutreachFlow $flow) use ($runs, $sent) {
                $mine = $runs->where('flowId', $flow->id);
                $graph = FlowGraph::from($flow->graph);

                return [
                    'id' => (int) $flow->id,
                    'name' => (string) $flow->name,
                    'on' => $flow->isOn(),
                    'steps' => count($graph->nodes()),
                    'usesAi' => $graph->usesAi(),
                    'inFlow' => (int) $mine->whereIn('status', OutreachFlowRun::LIVE_STATUSES)->sum('n'),
                    'needsYou' => (int) $mine->whereIn('status', [OutreachFlowRun::STATUS_APPROVAL, OutreachFlowRun::STATUS_NEEDS_YOU])->sum('n'),
                    'finished' => (int) $mine->whereIn('status', [OutreachFlowRun::STATUS_DONE, OutreachFlowRun::STATUS_STOPPED])->sum('n'),
                    'sent' => (int) ($sent[$flow->id] ?? 0),
                    'updated' => $flow->updated_at ? $flow->updated_at->diffForHumans() : '',
                    'editUrl' => route('outreach.aiflows.edit', ['id' => $flow->id]),
                ];
            })->values()->all();

            $sequence = (new OutreachDecisionService($settings))->sequence();

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'flows' => $list,
                'anyOn' => $flows->contains(function ($flow) {
                    return $flow->isOn();
                }),
                'sending' => (bool) $settings->outreachEnabled,
                'setup' => [
                    'saved' => (bool) $settings->exists,
                    'smtp' => $settings->smtpConfigured(),
                    'imap' => $settings->imapConfigured(),
                    'ai' => $settings->hasLlm(),
                ],
                'sequence' => [
                    'emails' => $sequence->count(),
                    'inProgress' => $this->oldSequenceInProgress($userId),
                ],
                'review' => $this->reviewCounts($userId),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flows list failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the flows.'], 500);
        }
    }

    public function create(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $key = (string) $request->input('starter', FlowStarters::BLANK);
            $starters = FlowStarters::list();

            if (!isset($starters[$key])) {
                return response()->json(['success' => false, 'message' => 'Pick one of the ready-made flows.'], 422);
            }

            $settings = $this->resolver->forUser($userId);
            $sequence = (new OutreachDecisionService($settings))->sequence();

            if ($key === FlowStarters::SEQUENCE) {
                if ($sequence->isEmpty()) {
                    return response()->json(['success' => false, 'message' => 'There are no Email Flow emails to copy yet. Pick another one.'], 422);
                }

                $graph = FlowStarters::fromSequence($sequence->map(function ($t) {
                    return ['id' => (int) $t->id, 'name' => (string) $t->name, 'waitDays' => max(1, (int) $t->waitDays)];
                })->all(), max(1, (int) ($settings->noReplyAfterDays ?? 14)));
            } else {
                $first = $sequence->first();
                $email1 = $first && trim((string) $first->subjectTemplate) !== '' ? ['templateId' => (int) $first->id] : null;
                $graph = FlowStarters::graph($key, $email1);
            }

            $name = $starters[$key]['name'];
            $taken = OutreachFlow::query()->active()->forUser($userId)->where('name', 'like', $name . '%')->count();

            $flow = OutreachFlow::create([
                'usersId' => $userId,
                'name' => $taken > 0 ? $name . ' (' . ($taken + 1) . ')' : $name,
                'status' => OutreachFlow::STATUS_OFF,
                'graph' => FlowGraph::from($graph)->toJson(),
                'replyRule' => OutreachFlow::REPLY_STOP,
                'source' => $key,
                'delete_status' => 'active',
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Flow made. It is off until you switch it on.',
                'data' => ['id' => (int) $flow->id, 'editUrl' => route('outreach.aiflows.edit', ['id' => $flow->id])],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow create failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not make the flow.'], 500);
        }
    }

    public function get(Request $request)
    {
        try {
            $flow = $this->ownedFlow((int) $request->query('id'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }

            $graph = FlowGraph::from($flow->graph)->validate($this->validationContext((int) $flow->usersId));

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'flow' => $this->presentFlow($flow),
                'graph' => $graph->toArray(),
                'errors' => $graph->errors(),
                'warnings' => $graph->warnings(),
                'stats' => FlowStats::forFlow($flow, $graph),
                'review' => $this->reviewCounts((int) $flow->usersId),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow get failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the flow.'], 500);
        }
    }

    /** Check a flow without saving it. */
    public function check(Request $request)
    {
        $graph = FlowGraph::from((string) $request->input('graph', ''))->validate($this->validationContext((int) Auth::id()));

        return response()->json(['success' => true, 'message' => $graph->isValid() ? 'No problems found.' : 'Some steps need a fix.', 'data' => [
            'valid' => $graph->isValid(),
            'errors' => $graph->errors(),
            'warnings' => $graph->warnings(),
        ]]);
    }

    public function save(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id' => 'required|integer|min:1',
                'name' => 'required|string|max:190',
                'graph' => 'required|string|max:1000000',
                'aboutOffer' => 'nullable|string|max:6000',
                'replyRule' => 'nullable|in:stop,goto',
                'replyTarget' => 'nullable|string|max:40',
            ], [
                'name.required' => 'Give the flow a name.',
                'graph.required' => 'The flow is empty.',
                'aboutOffer.max' => '"About your offer" can be at most 6,000 characters.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $flow = $this->ownedFlow((int) $request->input('id'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }

            $userId = (int) Auth::id();
            $graph = FlowGraph::from((string) $request->input('graph'))->validate($this->validationContext($userId));
            $replyRule = (string) $request->input('replyRule', OutreachFlow::REPLY_STOP) ?: OutreachFlow::REPLY_STOP;
            $replyTarget = trim((string) $request->input('replyTarget', ''));

            if ($replyRule === OutreachFlow::REPLY_GOTO && (!$graph->has($replyTarget) || ($graph->node($replyTarget)['kind'] ?? '') === 'start')) {
                return response()->json(['success' => false, 'message' => 'Pick the step to go to when they reply (under "When they reply at another step").'], 422);
            }

            if ($flow->isOn() && !$graph->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'The flow is on, so it can only be saved without problems. ' . $graph->firstError(),
                    'data' => ['errors' => $graph->errors(), 'warnings' => $graph->warnings()],
                ], 422);
            }

            // Leads sitting at steps that are no longer there stop (after the owner said OK).
            $orphans = OutreachFlowRun::query()->active()->forUser($userId)->where('flowId', $flow->id)->live()->get()
                ->filter(function ($run) use ($graph) {
                    return !$graph->has($run->currentNodeId);
                });

            if ($orphans->isNotEmpty() && !$request->boolean('confirm')) {
                return response()->json([
                    'success' => false,
                    'message' => $orphans->count() . ' lead(s) are at steps you removed. If you save, the flow stops for them.',
                    'data' => ['needsConfirm' => true, 'count' => $orphans->count()],
                ], 409);
            }

            $flow->name = trim((string) $request->input('name'));
            $flow->graph = $graph->toJson();
            $flow->aboutOffer = trim((string) $request->input('aboutOffer', '')) ?: null;
            $flow->replyRule = $replyRule;
            $flow->replyTarget = $replyRule === OutreachFlow::REPLY_GOTO ? $replyTarget : null;
            $flow->save();

            if ($orphans->isNotEmpty()) {
                $engine = new FlowEngine($this->resolver->forUser($userId));
                foreach ($orphans as $run) {
                    $engine->withLock('outreach-flow-run:' . $run->id, function () use ($engine, $run) {
                        $run = $run->fresh();
                        if ($run && $run->isLive()) {
                            $engine->finish($run, OutreachFlowRun::STATUS_STOPPED, 'Its step was removed from the flow.');
                        }
                    }, 5);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $graph->isValid() ? 'Flow saved.' : 'Saved. Some steps still need a fix before you can switch it on.',
                'data' => [
                    'graph' => $graph->toArray(),
                    'errors' => $graph->errors(),
                    'warnings' => $graph->warnings(),
                    'stats' => FlowStats::forFlow($flow, $graph),
                    'flow' => $this->presentFlow($flow),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow save failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not save the flow.'], 500);
        }
    }

    public function switchFlow(Request $request)
    {
        try {
            $flow = $this->ownedFlow((int) $request->input('id'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }

            $userId = (int) Auth::id();
            $on = $request->boolean('on');

            if (!$on) {
                $flow->update(['status' => OutreachFlow::STATUS_OFF]);

                return response()->json(['success' => true, 'message' => 'The flow is off. Leads in it wait where they are; nobody new goes in.', 'data' => ['flow' => $this->presentFlow($flow)]]);
            }

            $settings = $this->resolver->forUser($userId);

            if (!$settings->exists || !$settings->smtpConfigured()) {
                return response()->json(['success' => false, 'message' => 'Add your sending email (SMTP) in Lead Finder > Settings first.'], 422);
            }

            $graph = FlowGraph::from($flow->graph)->validate($this->validationContext($userId));

            if (!$graph->isValid()) {
                return response()->json(['success' => false, 'message' => 'Fix this first: ' . $graph->firstError(), 'data' => ['errors' => $graph->errors()]], 422);
            }

            if ($graph->usesAi() && !$settings->hasLlm()) {
                return response()->json(['success' => false, 'message' => 'This flow has AI steps. Add an AI provider and key in Lead Finder > Settings first.'], 422);
            }

            $wasAnyOn = OutreachFlow::anyOn($userId);
            $flow->status = OutreachFlow::STATUS_ON;
            $flow->switchedOnAt = $flow->switchedOnAt ?: Carbon::now('Asia/Manila');
            $flow->save();

            $notes = ['The flow is on. New leads go into it.'];

            if (!$wasAnyOn) {
                $inProgress = $this->oldSequenceInProgress($userId);
                if ($inProgress > 0) {
                    $notes[] = $inProgress . ' lead(s) already in your Email Flow emails finish their follow-ups there.';
                }
            }

            if (!$settings->outreachEnabled) {
                $notes[] = 'Automatic sending is off, so nothing goes out until you switch it on.';
            }

            if (!$settings->imapConfigured()) {
                $notes[] = 'Add your inbox (IMAP) in Settings, or replies will not reach the flow.';
            }

            return response()->json(['success' => true, 'message' => implode(' ', $notes), 'data' => ['flow' => $this->presentFlow($flow)]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow switch failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not switch the flow.'], 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $flow = $this->ownedFlow((int) $request->input('id'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }

            $userId = (int) Auth::id();
            $flow->update(['status' => OutreachFlow::STATUS_OFF, 'delete_status' => 'deleted']);

            $engine = new FlowEngine($this->resolver->forUser($userId));
            $stopped = 0;

            foreach (OutreachFlowRun::query()->active()->forUser($userId)->where('flowId', $flow->id)->live()->get() as $run) {
                $engine->withLock('outreach-flow-run:' . $run->id, function () use ($engine, $run, &$stopped) {
                    $run = $run->fresh();
                    if ($run && $run->isLive()) {
                        $engine->finish($run, OutreachFlowRun::STATUS_STOPPED, 'The flow was deleted.');
                        $stopped++;
                    }
                }, 5);
            }

            return response()->json(['success' => true, 'message' => 'Flow deleted.' . ($stopped ? ' It stopped for ' . $stopped . ' lead(s).' : '')]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow delete failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not delete the flow.'], 500);
        }
    }

    /**
     * "Try it" in the step editor: what the AI would do with a sample, or how a written
     * email looks for a sample business. Uses the real AI (it costs a little).
     */
    public function tryStep(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $kind = (string) $request->input('kind');
            $data = (array) json_decode((string) $request->input('data', '{}'), true);
            $sampleReply = trim((string) $request->input('sampleReply', ''));
            $about = trim((string) $request->input('aboutOffer', ''));
            $settings = $this->resolver->forUser($userId);

            $graph = FlowGraph::from(['steps' => [['id' => 'try', 'kind' => $kind, 'data' => $data]]]);
            $node = $graph->node('try');

            if (!$node) {
                return response()->json(['success' => false, 'message' => 'This step cannot be tried.'], 422);
            }

            $data = (array) $node['data'];
            $lead = (new TemplateRenderService($settings))->sampleLead();
            $reply = null;

            if ($sampleReply !== '') {
                $reply = new OutreachInboundMessage([
                    'subject' => 'Re: Quick question about ' . $lead->businessName,
                    'bodyText' => $sampleReply,
                ]);
            }

            if ($kind === 'send' && $data['mode'] !== 'ai') {
                $renderer = new TemplateRenderService($settings);

                if ($data['mode'] === 'template') {
                    $template = OutreachEmailTemplate::query()->active()->forUser($userId)->where('id', (int) $data['templateId'])->first();

                    if (!$template) {
                        return response()->json(['success' => false, 'message' => 'Pick a saved template first.'], 422);
                    }

                    $subject = $renderer->renderSubject((string) $template->subjectTemplate, $lead);
                    $text = FlowText::toPlain($renderer->render((string) $template->bodyTemplate, $lead));
                } else {
                    $subject = $renderer->renderSubject((string) $data['subject'], $lead);
                    $text = FlowText::toPlain($renderer->render(FlowText::toHtml((string) $data['body']), $lead));
                }

                return response()->json(['success' => true, 'message' => 'Preview for a sample business.', 'data' => [
                    'title' => 'How it looks for "' . $lead->businessName . '"',
                    'subject' => $subject,
                    'text' => $text,
                ]]);
            }

            if (!$settings->hasLlm()) {
                return response()->json(['success' => false, 'message' => 'Add an AI provider and key in Lead Finder > Settings first.'], 422);
            }

            $ai = new FlowAi($settings);

            if ($kind === 'decision') {
                if ($sampleReply === '') {
                    return response()->json(['success' => false, 'message' => 'Write a sample reply to test with.'], 422);
                }

                $branches = [];
                foreach ($data['branches'] as $branch) {
                    $branches[$branch['key']] = $branch['label'] . ($branch['description'] !== '' ? ' - ' . $branch['description'] : '');
                }
                $branches[FlowGraph::OTHER_BRANCH] = FlowGraph::OTHER_LABEL . ' - none of the other choices fits.';

                if (FlowText::looksLikeOptOut($sampleReply)) {
                    return response()->json(['success' => true, 'message' => 'Tried.', 'data' => [
                        'title' => 'They asked to stop',
                        'text' => 'This reply asks to stop getting emails. The flow always puts such an address on the do-not-email list and stops, whatever the choices say.',
                    ]]);
                }

                $result = $ai->decide((string) $data['instruction'], $branches, $lead, $reply, [], $about);

                if (!$result['ok']) {
                    return response()->json(['success' => false, 'message' => $this->aiProblem($result)], 422);
                }

                $label = FlowGraph::branchDefs('decision', $data)[$result['branch']] ?? FlowGraph::OTHER_LABEL;

                return response()->json(['success' => true, 'message' => 'Tried.', 'data' => [
                    'title' => $result['optOut'] ? 'They asked to stop' : 'The AI picks "' . $label . '"',
                    'text' => $result['reason'] . ($result['optOut'] ? "\n\nThe address would go on the do-not-email list." : ''),
                ]]);
            }

            if ($kind === 'ai_reply') {
                $result = $ai->writeReply($data, $lead, $reply, [], $about);

                if (!$result['ok']) {
                    return response()->json(['success' => false, 'message' => $this->aiProblem($result)], 422);
                }

                return response()->json(['success' => true, 'message' => 'Tried.', 'data' => [
                    'title' => 'The AI would answer',
                    'text' => $result['text'],
                ]]);
            }

            if ($kind === 'send') {
                $result = $ai->writeEmail($data, $lead, [], $about, ($data['thread'] ?? 'reply') === 'reply' && $request->boolean('followUp'));

                if (!$result['ok']) {
                    return response()->json(['success' => false, 'message' => $this->aiProblem($result)], 422);
                }

                return response()->json(['success' => true, 'message' => 'Tried.', 'data' => [
                    'title' => 'The AI would write',
                    'subject' => $result['subject'],
                    'text' => $result['text'],
                ]]);
            }

            return response()->json(['success' => false, 'message' => 'This step cannot be tried.'], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow try failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not try it.'], 500);
        }
    }

    // ==================== LEADS IN A FLOW ====================

    public function runs(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $flow = $this->ownedFlow((int) $request->query('id'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }

            $graph = FlowGraph::from($flow->graph);
            $show = (string) $request->query('show', 'live');
            $query = OutreachFlowRun::query()->active()->forUser($userId)->where('flowId', $flow->id);

            if ($show === 'live') {
                $query->live();
            } elseif ($show === 'you') {
                $query->whereIn('status', [OutreachFlowRun::STATUS_APPROVAL, OutreachFlowRun::STATUS_NEEDS_YOU]);
            } elseif ($show === 'done') {
                $query->whereIn('status', [OutreachFlowRun::STATUS_DONE, OutreachFlowRun::STATUS_STOPPED]);
            }

            $runs = $query->orderByDesc('updated_at')->orderByDesc('id')->limit(200)->get();
            $leads = OutreachLead::query()->forUser($userId)->whereIn('id', $runs->pluck('leadId')->all())->get()->keyBy('id');
            $labels = OutreachFlowRun::statusLabels();

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'runs' => $runs->map(function (OutreachFlowRun $run) use ($leads, $graph, $labels) {
                    $lead = $leads[$run->leadId] ?? null;

                    return [
                        'id' => (int) $run->id,
                        'lead' => $lead ? (trim((string) $lead->businessName) ?: (string) $lead->email) : 'Deleted lead',
                        'email' => $lead ? (string) $lead->email : '',
                        'stage' => $lead ? (string) $lead->flowStage : '',
                        'step' => $run->isLive() ? $graph->label($run->currentNodeId) : '',
                        'status' => $run->status,
                        'statusLabel' => $labels[$run->status] ?? $run->status,
                        'note' => (string) ($run->isLive() ? $run->note : $run->endReason),
                        'sent' => (int) $run->sentCount,
                        'when' => $run->updated_at ? $run->updated_at->diffForHumans() : '',
                    ];
                })->values()->all(),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow runs failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the leads.'], 500);
        }
    }

    public function timeline(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $run = OutreachFlowRun::query()->active()->forUser($userId)->where('id', (int) $request->query('runId'))->first();

            if (!$run) {
                return response()->json(['success' => false, 'message' => 'Not found.'], 404);
            }

            $flow = OutreachFlow::query()->forUser($userId)->find($run->flowId);
            $graph = FlowGraph::from($flow ? $flow->graph : null);
            $lead = OutreachLead::query()->forUser($userId)->find($run->leadId);
            $labels = OutreachFlowRun::statusLabels();

            $events = OutreachFlowEvent::query()->forUser($userId)->where('runId', $run->id)->orderBy('id')->limit(500)->get();

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'run' => [
                    'id' => (int) $run->id,
                    'flow' => $flow ? (string) $flow->name : 'Deleted flow',
                    'flowUrl' => $flow ? route('outreach.aiflows.edit', ['id' => $flow->id]) : null,
                    'status' => $run->status,
                    'statusLabel' => $labels[$run->status] ?? $run->status,
                    'step' => $run->isLive() ? $graph->label($run->currentNodeId) : '',
                    'note' => (string) ($run->isLive() ? $run->note : $run->endReason),
                    'live' => $run->isLive(),
                    'atDecision' => $run->isLive() && ($graph->node($run->currentNodeId)['kind'] ?? '') === 'decision',
                    'branches' => $run->isLive() && $graph->has($run->currentNodeId) ? $graph->branchLabels($run->currentNodeId) : (object) [],
                ],
                'lead' => $lead ? [
                    'name' => (string) $lead->businessName,
                    'email' => (string) $lead->email,
                    'place' => (string) $lead->display_location,
                    'stage' => (string) $lead->flowStage,
                    'interest' => (string) $lead->interestStatus,
                ] : null,
                'events' => $events->map(function (OutreachFlowEvent $event) use ($graph) {
                    $detail = $event->detailArray();
                    $known = $event->nodeId && $graph->has($event->nodeId);
                    // "Moved to a step" lines carry the step's name at that time; show today's
                    // number so they match the builder after steps were added or moved.
                    $isStep = $event->type === OutreachFlowEvent::TYPE_STEP && $known;

                    return [
                        'type' => $event->type,
                        'summary' => $isStep ? $graph->label($event->nodeId) : (string) $event->summary,
                        'step' => $known && !$isStep ? 'Step ' . $graph->number($event->nodeId) : '',
                        'kind' => (string) $event->kind,
                        'branch' => (string) $event->branch,
                        'ai' => !empty($detail['ai']),
                        'text' => isset($detail['text']) ? (string) $detail['text'] : '',
                        'at' => $event->created_at ? $event->created_at->format('D j M, g:i A') : '',
                    ];
                })->values()->all(),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow timeline failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the timeline.'], 500);
        }
    }

    /** stop | retry | branch (key) */
    public function runAction(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $run = OutreachFlowRun::query()->active()->forUser($userId)->where('id', (int) $request->input('runId'))->first();

            if (!$run) {
                return response()->json(['success' => false, 'message' => 'Not found.'], 404);
            }

            $engine = new FlowEngine($this->resolver->forUser($userId));
            $action = (string) $request->input('action');

            if ($action === 'stop') {
                $result = $engine->stop($run);
            } elseif ($action === 'retry') {
                $result = $engine->retry($run);
            } elseif ($action === 'branch') {
                $result = $engine->pickBranch($run, (string) $request->input('branch'));
            } else {
                return response()->json(['success' => false, 'message' => 'Unknown action.'], 422);
            }

            return response()->json(['success' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow run action failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not do that.'], 500);
        }
    }

    // ==================== REVIEW ====================

    public function reviewData()
    {
        try {
            $userId = (int) Auth::id();
            $flows = OutreachFlow::query()->forUser($userId)->get()->keyBy('id');
            $graphs = [];
            $graphOf = function ($flowId) use ($flows, &$graphs) {
                if (!isset($graphs[$flowId])) {
                    $graphs[$flowId] = FlowGraph::from(isset($flows[$flowId]) ? $flows[$flowId]->graph : null);
                }

                return $graphs[$flowId];
            };

            $drafts = OutreachFlowDraft::query()->active()->forUser($userId)->where('status', OutreachFlowDraft::STATUS_APPROVAL)
                ->orderBy('created_at')->orderBy('id')->limit(100)->get();
            $needs = OutreachFlowRun::query()->active()->forUser($userId)->where('status', OutreachFlowRun::STATUS_NEEDS_YOU)
                ->orderBy('updated_at')->limit(100)->get();

            $leadIds = $drafts->pluck('leadId')->merge($needs->pluck('leadId'))->unique()->all();
            $leads = OutreachLead::query()->forUser($userId)->whereIn('id', $leadIds)->get()->keyBy('id');
            $replies = OutreachInboundMessage::query()->forUser($userId)->whereIn('id', $drafts->pluck('replyToId')->filter()->all())->get()->keyBy('id');

            $approvals = $drafts->map(function (OutreachFlowDraft $draft) use ($leads, $replies, $flows, $graphOf) {
                $lead = $leads[$draft->leadId] ?? null;
                $reply = $draft->replyToId ? ($replies[$draft->replyToId] ?? null) : null;
                $flow = $flows[$draft->flowId] ?? null;
                $replyText = $reply ? (trim((string) $reply->bodyText) !== '' ? (string) $reply->bodyText : FlowText::toPlain((string) $reply->bodyHtml)) : '';

                return [
                    'id' => (int) $draft->id,
                    'runId' => (int) $draft->runId,
                    'kind' => $draft->kind,
                    'purpose' => $draft->purpose,
                    'lead' => $lead ? (trim((string) $lead->businessName) ?: (string) $lead->email) : 'Deleted lead',
                    'email' => $lead ? (string) $lead->email : '',
                    'flow' => $flow ? (string) $flow->name : '',
                    'flowOn' => $flow ? $flow->isOn() : false,
                    'step' => $graphOf($draft->flowId)->label($draft->nodeId),
                    'reply' => $reply ? [
                        'subject' => (string) $reply->subject,
                        'text' => FlowText::clip(FlowText::newPart($replyText), 4000),
                        'when' => $reply->receivedAt ? Carbon::parse($reply->receivedAt)->diffForHumans() : '',
                    ] : null,
                    'choice' => $draft->branchLabel ? ['label' => (string) $draft->branchLabel, 'reason' => (string) $draft->branchReason] : null,
                    'subject' => $draft->threadMode === 'new' ? (string) $draft->subject : FlowText::replySubject((string) ($reply ? $reply->subject : $draft->subject)),
                    'subjectEditable' => $draft->threadMode === 'new',
                    'text' => $draft->bodyText !== null && $draft->bodyText !== '' ? (string) $draft->bodyText : FlowText::toPlain((string) $draft->body),
                    'aiWritten' => (bool) $draft->aiWritten,
                    'written' => $draft->created_at ? $draft->created_at->diffForHumans() : '',
                ];
            })->values()->all();

            $needsYou = $needs->map(function (OutreachFlowRun $run) use ($leads, $flows, $graphOf) {
                $lead = $leads[$run->leadId] ?? null;
                $graph = $graphOf($run->flowId);
                $node = $graph->node($run->currentNodeId);

                return [
                    'runId' => (int) $run->id,
                    'lead' => $lead ? (trim((string) $lead->businessName) ?: (string) $lead->email) : 'Deleted lead',
                    'email' => $lead ? (string) $lead->email : '',
                    'flow' => isset($flows[$run->flowId]) ? (string) $flows[$run->flowId]->name : '',
                    'step' => $graph->label($run->currentNodeId),
                    'note' => (string) $run->note,
                    'branches' => $node && $node['kind'] === 'decision' ? $graph->branchLabels($node['id']) : (object) [],
                ];
            })->values()->all();

            $notices = OutreachFlowEvent::query()->active()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_NOTIFY)
                ->orderByRaw('CASE WHEN seenAt IS NULL THEN 0 ELSE 1 END')->orderByDesc('id')->limit(60)->get()
                ->map(function (OutreachFlowEvent $event) use ($flows) {
                    return [
                        'id' => (int) $event->id,
                        'runId' => (int) $event->runId,
                        'text' => (string) $event->summary,
                        'flow' => isset($flows[$event->flowId]) ? (string) $flows[$event->flowId]->name : '',
                        'seen' => $event->seenAt !== null,
                        'when' => $event->created_at ? $event->created_at->diffForHumans() : '',
                    ];
                })->values()->all();

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'approvals' => $approvals,
                'needsYou' => $needsYou,
                'notices' => $notices,
                'counts' => $this->reviewCounts($userId),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow review failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the review list.'], 500);
        }
    }

    /** send | skip | rewrite */
    public function draftAction(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id' => 'required|integer|min:1',
                'action' => 'required|in:send,skip,rewrite',
                'subject' => 'nullable|string|max:500',
                'text' => 'nullable|string|max:20000',
                'note' => 'nullable|string|max:1000',
            ], [
                'text.max' => 'The email is too long.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
            }

            $userId = (int) Auth::id();
            $draft = OutreachFlowDraft::query()->active()->forUser($userId)->where('id', (int) $request->input('id'))->first();

            if (!$draft) {
                return response()->json(['success' => false, 'message' => 'Not found.'], 404);
            }

            $engine = new FlowEngine($this->resolver->forUser($userId));
            $action = (string) $request->input('action');

            if ($action === 'send') {
                if (trim((string) $request->input('text', '')) === '') {
                    return response()->json(['success' => false, 'message' => 'The email is empty.'], 422);
                }

                $result = $engine->approve($draft, $request->input('subject'), (string) $request->input('text'));
            } elseif ($action === 'skip') {
                $result = $engine->skip($draft);
            } else {
                $result = $engine->rewrite($draft, trim((string) $request->input('note', '')));
            }

            return response()->json([
                'success' => $result['ok'],
                'message' => $result['message'],
                'data' => array_intersect_key($result, array_flip(['bodyText', 'subject'])),
            ], $result['ok'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] AI flow draft action failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not do that.'], 500);
        }
    }

    public function noticesSeen(Request $request)
    {
        $userId = (int) Auth::id();
        $query = OutreachFlowEvent::query()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_NOTIFY)->whereNull('seenAt');

        if (!$request->boolean('all')) {
            $query->whereIn('id', array_map('intval', (array) $request->input('ids', [])));
        }

        $query->update(['seenAt' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s')]);

        return response()->json(['success' => true, 'message' => 'Marked as seen.']);
    }

    // ==================== INTERNALS ====================

    protected function ownedFlow(int $id): ?OutreachFlow
    {
        if ($id <= 0) {
            return null;
        }

        return OutreachFlow::query()->active()->forUser((int) Auth::id())->where('id', $id)->first();
    }

    protected function presentFlow(OutreachFlow $flow): array
    {
        return [
            'id' => (int) $flow->id,
            'name' => (string) $flow->name,
            'on' => $flow->isOn(),
            'aboutOffer' => (string) $flow->aboutOffer,
            'replyRule' => (string) ($flow->replyRule ?: OutreachFlow::REPLY_STOP),
            'replyTarget' => (string) $flow->replyTarget,
            'updated' => $flow->updated_at ? $flow->updated_at->diffForHumans() : '',
        ];
    }

    protected function validationContext(int $userId): array
    {
        $templates = [];

        foreach (OutreachEmailTemplate::query()->active()->forUser($userId)->get(['id', 'subjectTemplate']) as $template) {
            $templates[(int) $template->id] = ['subject' => (string) $template->subjectTemplate];
        }

        // An empty list must still mean "no template exists" to the check.
        return ['templates' => $templates ?: [0 => ['subject' => '']]];
    }

    /** Templates, categories and batches the builder's dropdowns offer. */
    protected function builderOptions(int $userId): array
    {
        $templates = OutreachEmailTemplate::query()->active()->forUser($userId)->ordered()->get(['id', 'name', 'subjectTemplate', 'isActive'])
            ->map(function ($t) {
                return [
                    'value' => (int) $t->id,
                    'label' => (string) $t->name . (trim((string) $t->subjectTemplate) !== '' ? ' — ' . mb_substr((string) $t->subjectTemplate, 0, 60) : ' (no subject)'),
                    'subject' => (string) $t->subjectTemplate,
                ];
            })->values()->all();

        $categories = OutreachLead::query()->active()->forUser($userId)->hasEmail()
            ->selectRaw("COALESCE(NULLIF(aiCategory, ''), category) as cat, COUNT(*) as n")
            ->groupBy('cat')->orderByDesc('n')->limit(80)->get()
            ->filter(function ($row) {
                return trim((string) $row->cat) !== '';
            })->map(function ($row) {
                return ['value' => (string) $row->cat, 'label' => (string) $row->cat . ' (' . (int) $row->n . ')'];
            })->values()->all();

        $batches = OutreachBatch::query()->where('usersId', $userId)->where('delete_status', 'active')
            ->orderByDesc('id')->limit(80)->get(['batchId', 'name', 'regionLabel', 'businessType'])
            ->map(function ($b) {
                $label = trim((string) $b->name) ?: trim((string) $b->businessType . ' ' . $b->regionLabel);

                return ['value' => (string) $b->batchId, 'label' => $label !== '' ? $label : (string) $b->batchId];
            })->values()->all();

        return compact('templates', 'categories', 'batches');
    }

    protected function reviewCounts(int $userId): array
    {
        return [
            'approvals' => OutreachFlowDraft::query()->active()->forUser($userId)->where('status', OutreachFlowDraft::STATUS_APPROVAL)->count(),
            'needsYou' => OutreachFlowRun::query()->active()->forUser($userId)->where('status', OutreachFlowRun::STATUS_NEEDS_YOU)->count(),
            'notices' => OutreachFlowEvent::query()->active()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_NOTIFY)->whereNull('seenAt')->count(),
        ];
    }

    /** People in the old sequence who still have follow-ups ahead (not in any flow). */
    protected function oldSequenceInProgress(int $userId): int
    {
        return OutreachLead::query()->active()->forUser($userId)
            ->where('outreachStatus', OutreachLead::OUTREACH_CONTACTED)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'outreach_leads.id');
            })->count();
    }

    protected function aiProblem(array $result): string
    {
        if (!empty($result['capped'])) {
            return 'The AI spending limit for this month is reached (Lead Finder > Settings > Spending).';
        }

        return 'The AI could not answer: ' . FlowText::clip((string) ($result['error'] ?? 'no answer'), 240);
    }
}
