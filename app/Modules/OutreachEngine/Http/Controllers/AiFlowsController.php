<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Flows\EmailFlowConversion;
use App\Modules\OutreachEngine\Services\Flows\FlowAi;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowReport;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\Flows\FlowStats;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Flows\FlowThread;
use App\Modules\OutreachEngine\Services\Flows\NextSend;
use App\Modules\OutreachEngine\Services\Flows\SendTime;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\TemplateRenderService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > Flows: the list of flows, the builder (public/ai-flow/ai-flow-builder.js
 * with Lead Finder's step kinds), the leads in a flow with their timelines, and Review
 * (AI emails waiting for the owner's OK, leads that need a decision, "Notify me" notices).
 * Flows are every email Lead Finder sends; the old Email Flow is the flow "Email Flow".
 * The sending card, pipeline and spam check around the list are FlowController's.
 */
class AiFlowsController extends Controller
{
    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    // ==================== PAGES ====================

    public function index(Request $request)
    {
        return view('outreach::ai-flows', [
            'starters' => FlowStarters::list(),
            // ?tab=reports opens the Reports tab directly, ?tab=health the Sender health tab
            'tab' => in_array($request->query('tab'), ['reports', 'health'], true) ? $request->query('tab') : 'flows',
            'healthHolds' => $this->healthHolds((int) Auth::id()),
        ]);
    }

    /** The mailboxes Sender health slowed down or paused (a line above the flows). */
    protected function healthHolds(int $userId): array
    {
        $out = [];

        try {
            foreach ((new Mailboxes($this->resolver->forUser($userId)))->all() as $key => $mailbox) {
                $limit = SenderHealth::limitFor($userId, $key);
                if ($limit['action'] !== 'none' && $mailbox->address() !== '') {
                    $out[] = ['name' => $mailbox->company ? (string) $mailbox->company->name : 'Main mailbox', 'address' => $mailbox->address(),
                        'action' => $limit['action'], 'label' => SenderHealth::actionLabel($limit['action']), 'why' => $limit['why']];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Sender health holds could not be read: ' . $e->getMessage());
        }

        return $out;
    }

    public function edit(Request $request)
    {
        $flow = $this->ownedFlow((int) $request->query('id'));

        if (!$flow) {
            return redirect()->route('outreach.aiflows')->with('error', 'That flow was not found.');
        }

        $userId = (int) Auth::id();
        $settings = $this->resolver->forUser($userId);
        $sendTime = new SendTime($settings);

        return view('outreach::ai-flow-edit', [
            'flow' => $flow,
            'sendDaysLabel' => $settings->send_days_label,
            'sendWindowLabel' => $settings->send_window_label,
            'readingTimes' => array_values($sendTime->windows()),
            'readingFit' => $sendTime->perWindow(),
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
            // Sent, also the ones that bounced later: what the flow's own page and the list behind the number count.
            $sent = OutreachEmailLog::query()->active()->forUser($userId)->whereNotNull('flowId')
                ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
                ->groupBy('flowId')->selectRaw('flowId, COUNT(*) as n')->pluck('n', 'flowId');
            $opened = OutreachEmailLog::query()->active()->forUser($userId)->whereNotNull('flowId')->sent()->whereNotNull('openedAt')
                ->groupBy('flowId')->selectRaw('flowId, COUNT(*) as n')->pluck('n', 'flowId');
            // the leads who replied (as the flow's own page counts them; the list behind it has each reply)
            $replied = OutreachFlowEvent::query()->active()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_REPLY)->where('flowId', '>', 0)
                ->groupBy('flowId')->selectRaw('flowId, COUNT(DISTINCT runId) as n')->pluck('n', 'flowId');

            $boxes = new Mailboxes($settings);
            $engine = new FlowEngine($settings);

            $list = $flows->map(function (OutreachFlow $flow) use ($runs, $sent, $opened, $replied, $boxes, $engine) {
                $mine = $runs->where('flowId', $flow->id);
                $graph = FlowGraph::from($flow->graph);
                $start = $graph->start();
                $company = $flow->companyId ? $boxes->company((int) $flow->companyId) : null;
                $mailbox = $boxes->forFlow($flow);

                return [
                    'id' => (int) $flow->id,
                    'name' => (string) $flow->name,
                    'on' => $flow->isOn(),
                    'company' => $company && $company->delete_status === 'active'
                        ? ['id' => (int) $company->id, 'name' => (string) $company->name, 'color' => $company->badgeColor()]
                        : null,
                    'mailbox' => ['key' => $mailbox->key, 'label' => $mailbox->label(), 'ready' => $mailbox->smtpReady()],
                    'newLeads' => $start ? !array_key_exists('newLeads', (array) $start['data']) || !empty($start['data']['newLeads']) : true,
                    // how many leads its Start would let in now, and why none can (2026-12-17)
                    'canEnter' => $engine->canEnter($flow),
                    'emailFlow' => $flow->source === EmailFlowConversion::SOURCE,
                    'weekends' => $flow->weekendRule(),
                    'weekendsLabel' => $flow->weekendsLabel(),
                    'sendTimes' => $flow->sendTimesRule(),
                    'sendTimesLabel' => $flow->sendTimesLabel(),
                    'steps' => count($graph->nodes()),
                    'usesAi' => $graph->usesAi(),
                    'inFlow' => (int) $mine->whereIn('status', OutreachFlowRun::LIVE_STATUSES)->sum('n'),
                    'needsYou' => (int) $mine->whereIn('status', [OutreachFlowRun::STATUS_APPROVAL, OutreachFlowRun::STATUS_NEEDS_YOU])->sum('n'),
                    'finished' => (int) $mine->whereIn('status', [OutreachFlowRun::STATUS_DONE, OutreachFlowRun::STATUS_STOPPED])->sum('n'),
                    'sent' => (int) ($sent[$flow->id] ?? 0),
                    'opened' => (int) ($opened[$flow->id] ?? 0),
                    'replied' => (int) ($replied[$flow->id] ?? 0),
                    'updated' => $flow->updated_at ? $flow->updated_at->diffForHumans() : '',
                    'editUrl' => route('outreach.aiflows.edit', ['id' => $flow->id]),
                ];
            })->values()->all();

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
                'review' => $this->reviewCounts($userId),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flows list failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the flows.'], 500);
        }
    }

    /**
     * The Reports tab: every number behind its tiles and charts, for a period
     * (range = 7 | 30 | 90 | all) and all flows or one flow (flowId).
     */
    public function reportData(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'range' => 'nullable|in:' . implode(',', FlowReport::RANGES),
            'flowId' => 'nullable|integer|min:0',
        ], [
            'range.in' => 'Pick 7, 30 or 90 days, or All.',
            'flowId.integer' => 'That flow was not found.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $userId = (int) Auth::id();
        $flow = null;

        if ((int) $request->query('flowId', 0) > 0) {
            $flow = $this->ownedFlow((int) $request->query('flowId'));

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
            }
        }

        try {
            $report = new FlowReport($userId, (string) $request->query('range', '30'), $flow, $this->resolver->forUser($userId));

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => $report->build()]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flows report failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the report.'], 500);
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
                    return response()->json(['success' => false, 'message' => 'There are no switched-on templates yet (Lead Finder > Templates). Pick another one.'], 422);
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
            Log::error('[OutreachEngine] Flow create failed: ' . $e->getMessage());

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
            Log::error('[OutreachEngine] Flow get failed: ' . $e->getMessage());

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
                'companyId' => 'nullable|integer',
                'weekends' => 'nullable|in:' . implode(',', OutreachFlow::WEEKEND_CHOICES),
                'sendTimes' => 'nullable|in:' . implode(',', OutreachFlow::SEND_TIME_CHOICES),
            ], [
                'weekends.in' => 'Pick what the flow does on weekends.',
                'sendTimes.in' => 'Pick when the flow\'s emails go out.',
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

            // The company it emails for decides the mailbox it sends from.
            $companyId = $request->has('companyId') ? ((int) $request->input('companyId') ?: null) : $flow->companyId;
            if ($companyId && !(OutreachCompany::tableExists() && OutreachCompany::query()->active()->forUser($userId)->where('id', $companyId)->exists())) {
                return response()->json(['success' => false, 'message' => 'That company was not found. Pick another in "Company (sends from)".'], 422);
            }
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

            // Another company means another mailbox: the leads already emailed get the
            // rest of the flow from a new address, and their replies to it come into the
            // new mailbox. Said once, before it happens.
            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $oldBox = $boxes->forCompanyId($flow->companyId ? (int) $flow->companyId : null);
            $newBox = $boxes->forCompanyId($companyId);
            if ($oldBox->key !== $newBox->key && !$request->boolean('confirm')) {
                $emailed = OutreachFlowRun::query()->active()->forUser($userId)->where('flowId', $flow->id)->live()->where('sentCount', '>', 0)->count();
                if ($emailed > 0) {
                    return response()->json([
                        'success' => false,
                        'message' => $emailed . ' lead(s) in this flow were already emailed from ' . $oldBox->label() . '. If you save, their next emails come from '
                            . $newBox->label() . ', in a new conversation.',
                        'data' => ['needsConfirm' => true, 'count' => $emailed, 'title' => 'Send from another mailbox?', 'okText' => 'Save and switch'],
                    ], 409);
                }
            }

            $flow->name = trim((string) $request->input('name'));
            $flow->graph = $graph->toJson();
            $flow->aboutOffer = trim((string) $request->input('aboutOffer', '')) ?: null;
            $flow->replyRule = $replyRule;
            $flow->replyTarget = $replyRule === OutreachFlow::REPLY_GOTO ? $replyTarget : null;
            $flow->companyId = $companyId;
            if ($request->filled('weekends')) {
                $flow->weekends = (string) $request->input('weekends');
            }
            if ($request->filled('sendTimes')) {
                $flow->sendTimes = (string) $request->input('sendTimes');
            }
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

            $start = $graph->start();
            $companyOnly = $start && !empty($start['data']['companyBatches']);

            return response()->json([
                'success' => true,
                'message' => ($graph->isValid() ? 'Flow saved.' : 'Saved. Some steps still need a fix before you can switch it on.')
                    . ($companyOnly && !$companyId ? ' Its Start takes only its company\'s searches, but no company is picked: pick one, or no lead goes in.' : ''),
                'data' => [
                    'graph' => $graph->toArray(),
                    'errors' => $graph->errors(),
                    'warnings' => $graph->warnings(),
                    'stats' => FlowStats::forFlow($flow, $graph),
                    'flow' => $this->presentFlow($flow),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow save failed: ' . $e->getMessage());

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
            $mailbox = (new Mailboxes($settings))->forFlow($flow);

            if (!$settings->exists || !$mailbox->smtpReady()) {
                return response()->json(['success' => false, 'message' => $mailbox->isMain()
                    ? 'Add your sending email (SMTP) in Mailbox > Settings first.'
                    : 'This flow sends from ' . $mailbox->label() . '. Add its sending details in Mailbox > Settings > Company mailboxes first.'], 422);
            }

            $graph = FlowGraph::from($flow->graph)->validate($this->validationContext($userId));

            if (!$graph->isValid()) {
                return response()->json(['success' => false, 'message' => 'Fix this first: ' . $graph->firstError(), 'data' => ['errors' => $graph->errors()]], 422);
            }

            $start = $graph->start();
            if ($start && !empty($start['data']['companyBatches']) && !$flow->companyId) {
                return response()->json(['success' => false, 'message' => 'Its Start takes only its company\'s searches, but the flow has no company. Pick one in the flow\'s settings.'], 422);
            }

            if ($graph->usesAi() && !$settings->hasLlm()) {
                return response()->json(['success' => false, 'message' => 'This flow has AI steps. Add an AI provider and key in Lead Finder > Settings first.'], 422);
            }

            $flow->status = OutreachFlow::STATUS_ON;
            $flow->switchedOnAt = $flow->switchedOnAt ?: Carbon::now('Asia/Manila');
            $flow->save();

            $start = $graph->start();
            $newLeads = !$start || !array_key_exists('newLeads', (array) $start['data']) || !empty($start['data']['newLeads']);
            $notes = [$newLeads ? 'The flow is on. New leads go into it.' : 'The flow is on. Only the leads already in it carry on (its Start lets no new leads in).'];

            if ($newLeads) {
                $enter = (new FlowEngine($settings))->canEnter($flow);
                if ($enter['count'] === 0 && $enter['why']) {
                    $notes = ['The flow is on, but no lead can go in yet. ' . $enter['why']];
                }
            }

            if (!$settings->outreachEnabled) {
                $notes[] = 'Automatic sending is off, so nothing goes out until you switch it on (top of the Flows page).';
            }

            if (!$mailbox->imapReady()) {
                $notes[] = $mailbox->isMain()
                    ? 'Add your inbox (IMAP) in Settings, or replies will not reach the flow.'
                    : 'Add ' . $mailbox->label() . '\'s IMAP in Mailbox > Settings > Company mailboxes, or replies will not reach the flow.';
            }

            if (!$mailbox->isMain()) {
                $notes[] = 'It sends from ' . $mailbox->address() . ', today up to ' . $mailbox->cap() . ' emails (its slow start).';
            }

            return response()->json(['success' => true, 'message' => implode(' ', $notes), 'data' => ['flow' => $this->presentFlow($flow)]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow switch failed: ' . $e->getMessage());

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
            Log::error('[OutreachEngine] Flow delete failed: ' . $e->getMessage());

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
                    $html = FlowText::linkify($renderer->render((string) $template->bodyTemplate, $lead));
                } else {
                    $subject = $renderer->renderSubject((string) $data['subject'], $lead);
                    $html = FlowText::linkify($renderer->render(FlowText::toHtml((string) $data['body']), $lead));
                }

                // html: the email as it goes out, its addresses as links (the builder shows
                // only simple tags and links of it); text: the same as plain text.
                return response()->json(['success' => true, 'message' => 'Preview for a sample business.', 'data' => [
                    'title' => 'How it looks for "' . $lead->businessName . '"',
                    'subject' => $subject,
                    'text' => FlowText::toPlain($html),
                    'html' => $html,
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
                    'html' => FlowText::linkify(FlowText::toHtml($result['text'])),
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
                    'html' => FlowText::linkify(FlowText::toHtml($result['text'])),
                ]]);
            }

            return response()->json(['success' => false, 'message' => 'This step cannot be tried.'], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow try failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not try it.'], 500);
        }
    }

    // ==================== A TEMPLATE FROM A SEND STEP ====================

    /** One saved template, for the "Edit this template" window of a Send step. */
    public function templateGet(Request $request)
    {
        $template = OutreachEmailTemplate::query()->active()->forUser((int) Auth::id())->where('id', (int) $request->query('id'))->first();

        if (!$template) {
            return response()->json(['success' => false, 'message' => 'That template was not found.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
            'id' => (int) $template->id,
            'name' => (string) $template->name,
            'subjectTemplate' => (string) $template->subjectTemplate,
            'bodyTemplate' => (string) $template->bodyTemplate,
            'isActive' => (bool) $template->isActive,
            'firstEmail' => $this->templateIsFirstEmail((int) Auth::id(), (int) $template->id),
        ]]);
    }

    /**
     * Save a template from the builder (what the old Email Flow page's "Edit" did). A
     * follow-up's subject may stay empty (it goes as "Re: " + the first email's subject);
     * a template some flow sends as a first email needs one.
     */
    public function templateSave(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'id' => 'required|integer|min:1',
                'name' => 'required|string|max:190',
                'subjectTemplate' => 'nullable|string|max:500',
                'bodyTemplate' => 'required|string|max:200000',
                'isActive' => 'nullable|boolean',
            ], [
                'name.required' => 'Give the template a name.',
                'bodyTemplate.required' => 'Write the email first.',
                'subjectTemplate.max' => 'The subject line is too long - keep it under 500 characters.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $userId = (int) Auth::id();
            $template = OutreachEmailTemplate::query()->active()->forUser($userId)->where('id', (int) $request->input('id'))->first();

            if (!$template) {
                return response()->json(['success' => false, 'message' => 'That template was not found.'], 404);
            }

            $subject = trim((string) $request->input('subjectTemplate', ''));

            if ($subject === '' && $this->templateIsFirstEmail($userId, (int) $template->id)) {
                return response()->json(['success' => false, 'message' => 'A flow sends this as a first email, so it needs a subject line.'], 422);
            }

            if (trim(strip_tags((string) $request->input('bodyTemplate'))) === '') {
                return response()->json(['success' => false, 'message' => 'Write the email first.'], 422);
            }

            $template->name = trim((string) $request->input('name'));
            $template->subjectTemplate = $subject;
            $template->bodyTemplate = (string) $request->input('bodyTemplate');

            if ($request->has('isActive')) {
                $template->isActive = $request->boolean('isActive');
            }

            $template->save();

            return response()->json([
                'success' => true,
                'message' => 'Template saved. Every flow that uses it sends the new words.',
                'data' => ['template' => $this->templateOption($template)],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Template save from a flow failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not save the template.'], 500);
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
            // (2026-12-25) one step's "N here" on the canvas: the leads at that step now, as FlowStats counts them
            $nodeId = substr(trim((string) $request->query('nodeId', '')), 0, 64);
            $query = OutreachFlowRun::query()->active()->forUser($userId)->where('flowId', $flow->id);

            if ($nodeId !== '') {
                $query->live()->where('currentNodeId', $nodeId);
            } elseif ($show === 'live') {
                $query->live();
            } elseif ($show === 'you') {
                $query->whereIn('status', [OutreachFlowRun::STATUS_APPROVAL, OutreachFlowRun::STATUS_NEEDS_YOU]);
            } elseif ($show === 'done') {
                $query->whereIn('status', [OutreachFlowRun::STATUS_DONE, OutreachFlowRun::STATUS_STOPPED]);
            }

            $total = (clone $query)->count();
            $runs = $query->orderByDesc('updated_at')->orderByDesc('id')->limit(200)->get();
            $leads = OutreachLead::query()->forUser($userId)->whereIn('id', $runs->pluck('leadId')->all())->get()->keyBy('id');
            $labels = OutreachFlowRun::statusLabels();
            // Per lead: how many of its emails were opened (the open tracker), and when last.
            $opens = $runs->isEmpty() ? collect() : OutreachEmailLog::query()->active()->forUser($userId)
                ->whereIn('flowRunId', $runs->pluck('id')->all())->whereNotNull('openedAt')
                ->groupBy('flowRunId')->selectRaw('flowRunId, COUNT(*) as n, MAX(lastOpenedAt) as last')
                ->get()->keyBy('flowRunId');
            // When each lead's next email is expected to go out (2026-12-18): the sender's own
            // rules played forward (NextSend). An estimate never stops the list from loading.
            try {
                $next = (new NextSend($this->resolver->forUser($userId)))->forRuns($flow, $runs, $leads);
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] Next email times failed: ' . $e->getMessage());
                $next = [];
            }

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'total' => $total,
                'step' => $nodeId !== '' ? ['id' => $nodeId, 'label' => $graph->node($nodeId) ? $graph->label($nodeId) : 'A removed step'] : null,
                'runs' => $runs->map(function (OutreachFlowRun $run) use ($leads, $graph, $labels, $opens, $next) {
                    $open = $opens[$run->id] ?? null;
                    $lead = $leads[$run->leadId] ?? null;
                    $handed = $run->status === OutreachFlowRun::STATUS_DONE && $run->currentKind === 'handoff';

                    return [
                        'id' => (int) $run->id,
                        'lead' => $lead ? (trim((string) $lead->businessName) ?: (string) $lead->email) : 'Deleted lead',
                        'email' => $lead ? (string) $lead->email : '',
                        'place' => $lead ? (string) $lead->display_location : '',
                        'stage' => $lead ? (string) $lead->flowStage : '',
                        'step' => $run->isLive() ? $graph->label($run->currentNodeId) : '',
                        'status' => $run->status,
                        'statusLabel' => $handed ? 'Handed to you' : ($labels[$run->status] ?? $run->status),
                        'handed' => $handed,
                        'inboxUrl' => $handed || ($run->status === OutreachFlowRun::STATUS_STOPPED && $lead) ? route('mailbox.index', ['lead' => $run->leadId]) : null,
                        'note' => (string) ($run->isLive() ? $run->note : $run->endReason),
                        'sent' => (int) $run->sentCount,
                        'opened' => $open ? (int) $open->n : 0,
                        'openedWhen' => $open && $open->last ? Carbon::parse($open->last)->diffForHumans() : '',
                        'when' => $run->updated_at ? $run->updated_at->diffForHumans() : '',
                        'next' => $next[$run->id] ?? null,
                    ];
                })->values()->all(),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow runs failed: ' . $e->getMessage());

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
            // (2026-12-25) "Move to another step": the steps it can go to, and why it cannot when it cannot
            $moveWhy = $flow ? (new FlowEngine($this->resolver->forUser($userId)))->whyNotMove($run, $flow) : 'The flow was deleted.';
            $lastReply = OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $run->leadId)->inbound()
                ->when($flow, fn ($q) => $q->where('mailbox', (new Mailboxes($this->resolver->forUser($userId)))->forFlow($flow)->key))
                ->where('isBounce', false)->orderByDesc('id')->first();
            // How often each sent email was opened (the open tracker), shown on its "Sent" line.
            $sentIds = $events->where('type', OutreachFlowEvent::TYPE_SENT)->pluck('emailLogId')->filter()->all();
            $opens = $sentIds ? OutreachEmailLog::query()->forUser($userId)->whereIn('id', $sentIds)->pluck('openCount', 'id') : collect();

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'run' => [
                    'id' => (int) $run->id,
                    'flow' => $flow ? (string) $flow->name : 'Deleted flow',
                    'flowUrl' => $flow ? route('outreach.aiflows.edit', ['id' => $flow->id]) : null,
                    'status' => $run->status,
                    'statusLabel' => $run->status === OutreachFlowRun::STATUS_DONE && $run->currentKind === 'handoff' ? 'Handed to you' : ($labels[$run->status] ?? $run->status),
                    'step' => $run->isLive() ? $graph->label($run->currentNodeId) : '',
                    'note' => (string) ($run->isLive() ? $run->note : $run->endReason),
                    'live' => $run->isLive(),
                    // Finished: the conversation carries on (or can) in the Inbox.
                    'inboxUrl' => !$run->isLive() && $lead ? route('mailbox.index', ['lead' => $run->leadId]) : null,
                    'atDecision' => $run->isLive() && ($graph->node($run->currentNodeId)['kind'] ?? '') === 'decision',
                    'branches' => $run->isLive() && $graph->has($run->currentNodeId) ? $graph->branchLabels($run->currentNodeId) : (object) [],
                    'canMove' => $moveWhy === null,
                    'moveWhy' => (string) $moveWhy,
                ],
                'steps' => $flow ? $this->moveSteps($graph, $run) : [],
                'lastReply' => $lastReply ? [
                    'text' => FlowText::clip(preg_replace('/\s+/', ' ', FlowText::newPart(trim((string) $lastReply->bodyText) !== '' ? (string) $lastReply->bodyText : FlowText::toPlain((string) $lastReply->bodyHtml))), 300),
                    'at' => Carbon::parse($lastReply->receivedAt ?: $lastReply->created_at)->diffForHumans(),
                ] : null,
                'lead' => $lead ? [
                    'name' => (string) $lead->businessName,
                    'email' => (string) $lead->email,
                    'place' => (string) $lead->display_location,
                    'stage' => (string) $lead->flowStage,
                    'interest' => (string) $lead->interestStatus,
                ] : null,
                'events' => $events->map(function (OutreachFlowEvent $event) use ($graph, $opens) {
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
                        'opens' => $event->type === OutreachFlowEvent::TYPE_SENT && $event->emailLogId ? (int) ($opens[$event->emailLogId] ?? 0) : 0,
                        'at' => $event->created_at ? $event->created_at->format('D j M, g:i A') : '',
                    ];
                })->values()->all(),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow timeline failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the timeline.'], 500);
        }
    }

    /** The steps a lead can be moved to (every one but Start), in step order, with the paths each sits on. */
    protected function moveSteps(FlowGraph $graph, OutreachFlowRun $run): array
    {
        $out = [];

        foreach ($graph->nodes() as $id => $node) {
            if ($node['kind'] === 'start') {
                continue;
            }
            $data = (array) ($node['data'] ?? []);
            $out[] = [
                'id' => (string) $id,
                'number' => $graph->number($id),
                'kind' => (string) $node['kind'],
                'kindLabel' => FlowGraph::KIND_LABELS[$node['kind']] ?? $node['kind'],
                'title' => $graph->title($node),
                'label' => $graph->label($id),
                'path' => $graph->pathOf($id),
                'here' => $run->isLive() && $run->currentNodeId === $id,
                'approval' => $node['kind'] === 'ai_reply' ? (($data['approval'] ?? 'approve') !== 'auto') : null,
                'target' => $node['kind'] === 'goto' && $graph->has((string) ($data['target'] ?? '')) ? $graph->label((string) $data['target']) : null,
            ];
        }

        return $out;
    }

    /** stop | retry | branch (key) | move (nodeId) */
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
            } elseif ($action === 'move') {
                $result = $engine->moveToStep($run, mb_substr((string) $request->input('nodeId'), 0, 64));
            } else {
                return response()->json(['success' => false, 'message' => 'Unknown action.'], 422);
            }

            return response()->json(['success' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow run action failed: ' . $e->getMessage());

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
            Log::error('[OutreachEngine] Flow review failed: ' . $e->getMessage());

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
            Log::error('[OutreachEngine] Flow draft action failed: ' . $e->getMessage());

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
            'companyId' => $flow->companyId ? (int) $flow->companyId : null,
            'weekends' => $flow->weekendRule(),
            'weekendsLabel' => $flow->weekendsLabel(),
            'sendTimes' => $flow->sendTimesRule(),
            'sendTimesLabel' => $flow->sendTimesLabel(),
            'updated' => $flow->updated_at ? $flow->updated_at->diffForHumans() : '',
        ];
    }

    protected function validationContext(int $userId): array
    {
        $templates = [];

        foreach (OutreachEmailTemplate::query()->active()->forUser($userId)->get(['id', 'subjectTemplate', 'isActive']) as $template) {
            $templates[(int) $template->id] = ['subject' => (string) $template->subjectTemplate, 'off' => !$template->isActive];
        }

        // An empty list must still mean "no template exists" to the check.
        return ['templates' => $templates ?: [0 => ['subject' => '']]];
    }

    /** Templates, categories and batches the builder's dropdowns offer. */
    protected function builderOptions(int $userId): array
    {
        $templates = OutreachEmailTemplate::query()->active()->forUser($userId)->ordered()->get(['id', 'name', 'subjectTemplate', 'isActive'])
            ->map(function ($t) {
                return $this->templateOption($t);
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

        $boxes = new Mailboxes($this->resolver->forUser($userId));
        $main = $boxes->main();
        $companies = $boxes->companies()->map(function (OutreachCompany $c) use ($boxes) {
            $mailbox = $boxes->forCompanyId((int) $c->id);

            return ['value' => (int) $c->id, 'label' => (string) $c->name, 'color' => $c->badgeColor(),
                'mailbox' => $mailbox->label(), 'ready' => $mailbox->smtpReady(), 'capToday' => $mailbox->cap()];
        })->values()->all();
        $mainMailbox = ['mailbox' => $main->label(), 'ready' => $main->smtpReady(), 'capToday' => $main->cap()];

        return compact('templates', 'categories', 'batches', 'companies', 'mainMailbox');
    }

    protected function reviewCounts(int $userId): array
    {
        return [
            'approvals' => OutreachFlowDraft::query()->active()->forUser($userId)->where('status', OutreachFlowDraft::STATUS_APPROVAL)->count(),
            'needsYou' => OutreachFlowRun::query()->active()->forUser($userId)->where('status', OutreachFlowRun::STATUS_NEEDS_YOU)->count(),
            'notices' => OutreachFlowEvent::query()->active()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_NOTIFY)->whereNull('seenAt')->count(),
        ];
    }

    /** A template as the builder's dropdown shows it. */
    protected function templateOption(OutreachEmailTemplate $t): array
    {
        $subject = trim((string) $t->subjectTemplate);

        return [
            'value' => (int) $t->id,
            'label' => (string) $t->name . ($subject !== '' ? ' — ' . mb_substr($subject, 0, 60) : ' (no subject)') . ($t->isActive ? '' : ' (switched off)'),
            'name' => (string) $t->name,
            'subject' => (string) $t->subjectTemplate,
            'off' => !$t->isActive,
        ];
    }

    /** Does any flow send this template as a first email (no email above it, or a new thread)? */
    protected function templateIsFirstEmail(int $userId, int $templateId): bool
    {
        foreach (OutreachFlow::query()->active()->forUser($userId)->get(['id', 'graph']) as $flow) {
            $graph = FlowGraph::from($flow->graph);

            foreach ($graph->nodes() as $id => $node) {
                $data = (array) $node['data'];

                if ($node['kind'] === 'send' && ($data['mode'] ?? '') === 'template' && (int) ($data['templateId'] ?? 0) === $templateId
                    && (!$graph->hasSendAbove($id) || ($data['thread'] ?? 'reply') === 'new')) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function aiProblem(array $result): string
    {
        if (!empty($result['capped'])) {
            return 'The AI spending limit for this month is reached (Lead Finder > Settings > Spending).';
        }

        return 'The AI could not answer: ' . FlowText::clip((string) ($result['error'] ?? 'no answer'), 240);
    }
}
