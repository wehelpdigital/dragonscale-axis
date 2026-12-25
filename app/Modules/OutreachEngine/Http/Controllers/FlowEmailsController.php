<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Flows\FlowThread;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OpenTracker;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > Flows: the emails behind the "N emails sent" and "N opened" numbers (2026-12-21,
 * the user: "when i click like the 13 sent button show the emails that has been sent and where it
 * is sent so that I can see how it looks with a button to test send the same email to a custom
 * email address. also for the number of opened when clicked show who are those who opened it").
 *
 * The list counts what the numbers count: sent and bounced emails (sentAt set) for "sent", sent
 * emails whose open tracker picture loaded for "opened". One email is its kept copy (bodyUsed:
 * exactly what went out, with the links and the unsubscribe footer, without the tracker picture).
 * A test copy goes from the same mailbox to an address the admin types and writes nothing: no log
 * (so no daily limit, slow start or count), no lead, run or event change; its unsubscribe link and
 * open picture carry a new id that no send has, so they do nothing.
 *
 * Replies (2026-12-22, the user: "do the same for events like replied so that we can see what
 * the client replied"): kind=replied lists the replies that came into the flow (its reply events
 * that keep the message), at one step (nodeId) or down one path of a step (nodeId + branch: the
 * leads that went that way, with the reply that sent them). One reply is the words they wrote,
 * the whole email under it, the email they answered and what the flow did with it. Reading it
 * here changes nothing (not even "read" in the Inbox).
 */
class FlowEmailsController extends Controller
{
    const PER_PAGE = 25;

    protected SettingsResolver $resolver;

    /** FlowGraph per flow id, read once a request. */
    protected array $graphs = [];

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /** GET /outreach-ai-flow-emails?kind=sent|opened|replied&flowId=&nodeId=&branch=&q=&page= (flowId 0 or none = every flow) */
    public function index(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $validator = Validator::make($request->query(), [
                'kind' => 'nullable|in:sent,opened,replied',
                'flowId' => 'nullable|integer|min:0',
                'nodeId' => 'nullable|string|max:60',
                'branch' => 'nullable|string|max:60',
                'q' => 'nullable|string|max:100',
                'page' => 'nullable|integer|min:1|max:100000',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => 'Those filters are not valid.'], 422);
            }

            $flow = null;
            $flowId = (int) $request->query('flowId', 0);

            if ($flowId > 0) {
                $flow = OutreachFlow::query()->active()->forUser($userId)->where('id', $flowId)->first();

                if (!$flow) {
                    return response()->json(['success' => false, 'message' => 'That flow was not found.'], 404);
                }
            }

            $kind = (string) ($request->query('kind') ?: 'sent');
            $nodeId = trim((string) $request->query('nodeId', ''));
            $term = trim((string) $request->query('q', ''));

            $base = $this->sentQuery($userId, $flow);
            $opened = (clone $base)->where('status', OutreachEmailLog::STATUS_SENT)->whereNotNull('openedAt');
            $replies = $this->replyQuery($userId, $flow);
            $counts = ['sent' => (clone $base)->count(), 'opened' => (clone $opened)->count(), 'replied' => (clone $replies)->count()];

            if ($kind === 'replied') {
                return $this->replies($request, $userId, $flow, $counts, $nodeId, $term);
            }

            $query = $kind === 'opened' ? clone $opened : clone $base;

            if ($flow && $nodeId !== '') {
                $query->where('flowNodeId', $nodeId);
            }

            if ($term !== '') {
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
                $query->where(function ($w) use ($like, $userId) {
                    $w->whereRaw("subjectUsed LIKE ? ESCAPE '!'", [$like])
                        ->orWhereIn('leadId', OutreachLead::query()->forUser($userId)->where(function ($l) use ($like) {
                            $l->whereRaw("businessName LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]);
                        })->select('id'));
                });
            }

            $total = (clone $query)->count();
            $pages = max(1, (int) ceil($total / self::PER_PAGE));
            $page = min(max(1, (int) $request->query('page', 1)), $pages);

            if ($kind === 'opened') {
                $query->orderByDesc('openedAt');
            } else {
                $query->orderByDesc('sentAt');
            }

            // Not the bodies: a page of the list never needs them.
            $logs = $query->orderByDesc('id')->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get([
                'id', 'leadId', 'subjectUsed', 'status', 'sentAt', 'openedAt', 'lastOpenedAt', 'openCount', 'openTracked',
                'isFollowUp', 'aiRephrased', 'flowId', 'flowNodeId', 'mailbox', 'bouncedAt',
            ]);

            $present = $this->presenter($userId, $logs);

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'kind' => $kind,
                'flow' => $flow ? ['id' => (int) $flow->id, 'name' => (string) $flow->name] : null,
                'counts' => $counts,
                'steps' => $flow ? $this->steps($flow) : [],
                'replySteps' => $flow ? $this->replySteps($userId, $flow) : [],
                'branch' => null,
                'rows' => $logs->map($present)->values()->all(),
                'page' => $page,
                'pages' => $pages,
                'total' => $total,
                'perPage' => self::PER_PAGE,
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow emails list failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the emails.'], 500);
        }
    }

    /** GET /outreach-ai-flow-email?id= : one email as it went out. */
    public function show(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $log = $this->find($userId, (int) $request->query('id'));

            if (!$log) {
                return response()->json(['success' => false, 'message' => 'That email was not found.'], 404);
            }

            $row = ($this->presenter($userId, collect([$log])))($log);
            $html = (string) $log->bodyUsed;

            // The copy shown here keeps the look, but its unsubscribe link is a dead one: opening
            // it from this page can never unsubscribe the lead.
            if ($log->trackingId) {
                $html = str_ireplace((string) $log->trackingId, str_repeat('0', 32), $html);
            }

            $user = Auth::user();
            // Its words as plain text: shown when the copy cannot be drawn in the browser, and
            // "words" says whether it had any besides the unsubscribe line.
            $text = (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', FlowText::toPlain($html));

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'email' => $row + [
                    'html' => $html,
                    'kept' => trim($html) !== '',
                    'text' => FlowText::clip($text, 20000),
                    // (no-break spaces from an empty editor paragraph are not words)
                    'words' => (string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', FlowThread::withoutFooter($text)) !== '',
                ],
                'you' => $user ? (string) $user->email : '',
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow email failed to load: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the email.'], 500);
        }
    }

    /** GET /outreach-ai-flow-reply?id= (an incoming message's id): what the lead wrote, as it came in. */
    public function reply(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $id = (int) $request->query('id');
            $message = $id > 0 ? OutreachInboundMessage::query()->active()->forUser($userId)->inbound()->where('id', $id)->first() : null;

            if (!$message) {
                return response()->json(['success' => false, 'message' => 'That reply was not found.'], 404);
            }

            $lead = $message->leadId ? OutreachLead::query()->forUser($userId)->where('id', $message->leadId)->first() : null;
            $event = OutreachFlowEvent::query()->active()->forUser($userId)->where('type', OutreachFlowEvent::TYPE_REPLY)
                ->where('inboundId', $message->id)->orderBy('id')->first();
            $flow = $event && $event->flowId ? OutreachFlow::query()->forUser($userId)->where('id', $event->flowId)->first(['id', 'name', 'graph']) : null;
            $run = $event && $event->runId ? OutreachFlowRun::query()->active()->forUser($userId)->where('id', $event->runId)->first() : null;
            $full = $this->plain($message);
            $words = FlowText::newPart($full);
            $answered = $this->answered($userId, $message, $event);
            $box = (new Mailboxes($this->resolver->forUser($userId)))->byKey($message->mailbox ?: 'main');
            $name = trim((string) $message->senderName);

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => ['reply' => [
                'id' => (int) $message->id,
                'lead' => $lead ? [
                    'id' => (int) $lead->id,
                    'name' => (string) ($lead->businessName ?: 'No name'),
                    'place' => (string) $lead->display_location,
                    'deleted' => $lead->delete_status !== 'active',
                ] : null,
                'from' => $name !== '' ? $name . ' <' . (string) $message->senderEmail . '>' : (string) $message->senderEmail,
                'to' => $box ? $box->label() : 'A mailbox no longer set up',
                'at' => self::when($message->receivedAt ?: $message->created_at),
                'subject' => (string) $message->subject,
                'text' => FlowText::clip($words, 20000),
                'full' => FlowText::clip($full, 50000),
                'more' => trim($full) !== trim($words),
                'flow' => $flow ? ['id' => (int) $flow->id, 'name' => (string) $flow->name] : null,
                'step' => $event ? $this->stepLabel($flow, (string) $event->nodeId) : '',
                'outcome' => $event ? ($this->outcomes($userId, collect([$event]))[(int) $event->id] ?? '') : '',
                'runId' => $run ? (int) $run->id : null,
                'now' => $run ? $this->whereNow($run, $flow) : '',
                'answered' => $answered ? ['id' => (int) $answered->id, 'subject' => (string) $answered->subjectUsed, 'sentAt' => self::when($answered->sentAt)] : null,
                'inbox' => $lead ? route('mailbox.index', ['lead' => (int) $lead->id]) : route('mailbox.index'),
            ]]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow reply failed to load: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the reply.'], 500);
        }
    }

    /** POST /outreach-ai-flow-email-test {id, to}: the same email, once, to an address the admin types. */
    public function test(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $validator = Validator::make($request->all(), [
                'id' => 'required|integer|min:1',
                'to' => 'required|email|max:190',
            ], [
                'id.required' => 'Pick the email to send.',
                'to.required' => 'Type the address to send the test to.',
                'to.email' => 'That is not an email address.',
                'to.max' => 'That address is too long.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $log = $this->find($userId, (int) $request->input('id'));

            if (!$log) {
                return response()->json(['success' => false, 'message' => 'That email was not found.'], 404);
            }

            if (trim((string) $log->bodyUsed) === '') {
                return response()->json(['success' => false, 'message' => 'No copy of this email was kept, so there is nothing to send.'], 422);
            }

            $to = strtolower(trim((string) $request->input('to')));
            $mailbox = (new Mailboxes($this->resolver->forUser($userId)))->byKey($log->mailbox ?: 'main');

            // a company removed since (its details are kept for its old emails): not a mailbox to send from
            if (!$mailbox || ($mailbox->company && $mailbox->company->delete_status !== 'active')) {
                return response()->json(['success' => false, 'message' => 'The mailbox this email went from is not set up any more, so the test cannot go from it.'], 422);
            }

            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);

            if (!$mailbox->smtpReady() || !$mailer->isConfigured()) {
                return response()->json(['success' => false, 'message' => $mailbox->label() . ' cannot send yet. Add its SMTP details in Mailbox > Settings'
                    . ($mailbox->isMain() ? ' > Sending.' : ' > Company mailboxes.')], 422);
            }

            if (OutreachSuppression::blocks($userId, $to)) {
                return response()->json(['success' => false, 'message' => $to . ' is on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).'], 422);
            }

            // A test is for your own address: never a business the flows write to.
            $lead = OutreachLead::query()->active()->forUser($userId)->whereRaw('LOWER(email) = ?', [$to])
                ->where(function ($q) {
                    $q->whereNull('emailSource')->orWhere('emailSource', '!=', 'inbox');
                })->first();

            if ($lead) {
                return response()->json(['success' => false, 'message' => $to . ' is the address of ' . ($lead->businessName ?: 'a lead')
                    . '. A test goes to your own address, never to a business.'], 422);
            }

            // A new id no send has: the test's unsubscribe link and open picture record nothing.
            $id = UnsubscribeService::newTrackingId();
            $unsubscribe = new UnsubscribeService();
            $url = $unsubscribe->url($mailbox->settings, $id);
            $body = (string) $log->bodyUsed;

            if ($log->trackingId) {
                $body = str_ireplace((string) $log->trackingId, $id, $body);
            }

            if ($log->openTracked) {
                $body = OpenTracker::apply($body, OpenTracker::url($mailbox->settings, $id));
            }

            $subject = mb_substr('[Test] ' . (trim((string) $log->subjectUsed) ?: '(no subject)'), 0, 500);
            $sent = $mailer->send($to, '', $subject, $body, null, [], $unsubscribe->headers($mailbox->settings, $url));

            if (empty($sent['success'])) {
                $why = trim((string) ($sent['error'] ?? ''));

                return response()->json(['success' => false, 'message' => 'Not sent: ' . ($why !== '' ? mb_substr($why, 0, 250) : 'the mail server did not take it.')
                    . ' Check the sending details of ' . $mailbox->label() . ', then try again.'], 422);
            }

            Log::info('[OutreachEngine] A test copy of flow email #' . $log->id . ' was sent from ' . $mailbox->key . '.');

            return response()->json(['success' => true, 'message' => 'Test sent to ' . $to . ' from ' . $mailbox->label()
                . '. It is not counted as a send and changes nothing for the lead or the flow.', 'data' => [
                'to' => $to,
                'from' => $mailbox->label(),
                'subject' => $subject,
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Test send failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not send the test.'], 500);
        }
    }

    // ==================== helpers ====================

    /** The emails the "emails sent" numbers count: sent or bounced after sending. */
    protected function sentQuery(int $userId, ?OutreachFlow $flow)
    {
        $query = OutreachEmailLog::query()->active()->forUser($userId)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt');

        return $flow ? $query->where('flowId', $flow->id) : $query;
    }

    protected function find(int $userId, int $id): ?OutreachEmailLog
    {
        return $id > 0 ? $this->sentQuery($userId, null)->where('id', $id)->first() : null;
    }

    /**
     * The replies list: the flow's reply events that keep the message, the newest first; with
     * nodeId the ones that came in at that step; with nodeId + branch the leads that went down
     * that path of the step, each with the reply that sent them there.
     */
    protected function replies(Request $request, int $userId, ?OutreachFlow $flow, array $counts, string $nodeId, string $term)
    {
        $branch = trim((string) $request->query('branch', ''));
        $byPath = $flow && $nodeId !== '' && $branch !== '';

        if ($byPath) {
            $query = OutreachFlowEvent::query()->active()->forUser($userId)->where('flowId', $flow->id)
                ->where('type', OutreachFlowEvent::TYPE_BRANCH)->where('nodeId', $nodeId)->where('branch', $branch);
        } else {
            $query = $this->replyQuery($userId, $flow);
            if ($flow && $nodeId !== '') {
                $query->where('nodeId', $nodeId);
            }
        }

        if ($term !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            $query->where(function ($w) use ($like, $userId) {
                $w->whereIn('leadId', OutreachLead::query()->forUser($userId)->where(function ($l) use ($like) {
                    $l->whereRaw("businessName LIKE ? ESCAPE '!'", [$like])->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]);
                })->select('id'))
                    ->orWhereIn('inboundId', OutreachInboundMessage::query()->forUser($userId)->where(function ($m) use ($like) {
                        $m->whereRaw("subject LIKE ? ESCAPE '!'", [$like])->orWhereRaw("bodyText LIKE ? ESCAPE '!'", [$like]);
                    })->select('id'));
            });
        }

        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);
        $events = $query->orderByDesc('id')->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        // A path's event keeps the reply when the AI chose it; "They replied." and a choice
        // you made do not: theirs is the newest reply of that lead's run before it.
        $replyOf = [];
        foreach ($events as $e) {
            $replyOf[(int) $e->id] = $e->inboundId ? (int) $e->inboundId : null;
            if (!$e->inboundId && $e->runId) {
                $replyOf[(int) $e->id] = (int) OutreachFlowEvent::query()->forUser($userId)->where('runId', $e->runId)
                    ->where('type', OutreachFlowEvent::TYPE_REPLY)->whereNotNull('inboundId')->where('id', '<', $e->id)
                    ->orderByDesc('id')->value('inboundId') ?: null;
            }
        }

        $messages = OutreachInboundMessage::query()->forUser($userId)->whereIn('id', array_values(array_filter($replyOf)))
            ->get(['id', 'leadId', 'senderEmail', 'senderName', 'subject', 'bodyText', 'bodyHtml', 'receivedAt', 'created_at'])->keyBy('id');
        $leads = OutreachLead::query()->forUser($userId)->whereIn('id', $events->pluck('leadId')->filter()->unique()->values())->get()->keyBy('id');
        $flows = OutreachFlow::query()->forUser($userId)->whereIn('id', $events->pluck('flowId')->filter()->unique()->values())->get(['id', 'name', 'graph'])->keyBy('id');
        $outcomes = $byPath ? [] : $this->outcomes($userId, $events);
        // (2026-12-25) where each lead is now, and its run for "Move to another step"
        $runs = OutreachFlowRun::query()->forUser($userId)->whereIn('id', $events->pluck('runId')->filter()->unique()->values())->get()->keyBy('id');
        $label = '';

        if ($byPath) {
            $graph = FlowGraph::from($flow->graph);
            $label = $graph->has($nodeId) ? $graph->label($nodeId) . ' → ' . ($graph->branchLabels($nodeId)[$branch] ?? $branch) : 'A step since removed';
        }

        $rows = $events->map(function (OutreachFlowEvent $e) use ($replyOf, $messages, $leads, $flows, $outcomes, $byPath, $runs) {
            $m = $replyOf[(int) $e->id] ? ($messages[$replyOf[(int) $e->id]] ?? null) : null;
            $lead = $leads[$e->leadId] ?? null;
            $f = $e->flowId ? ($flows[$e->flowId] ?? null) : null;

            return [
                'id' => (int) $e->id,
                'replyId' => $m ? (int) $m->id : null,
                'lead' => $lead ? [
                    'id' => (int) $lead->id,
                    'name' => (string) ($lead->businessName ?: 'No name'),
                    'place' => (string) $lead->display_location,
                    'deleted' => $lead->delete_status !== 'active',
                ] : null,
                'from' => $m ? (string) $m->senderEmail : ($lead ? (string) $lead->email : ''),
                'flow' => $e->flowId ? ['id' => (int) $e->flowId, 'name' => $f ? (string) $f->name : 'A deleted flow'] : null,
                // a path's leads: the step is the one at the top of the list, not where the reply came in
                'step' => $byPath ? '' : $this->stepLabel($f, (string) $e->nodeId),
                'subject' => $m ? (string) $m->subject : '',
                'text' => $m ? FlowText::clip(FlowText::newPart($this->plain($m)), 400) : '',
                'at' => self::when($m ? ($m->receivedAt ?: $m->created_at) : $e->created_at),
                'outcome' => $byPath ? (string) $e->summary : ($outcomes[(int) $e->id] ?? ''),
                'runId' => $e->runId && isset($runs[$e->runId]) ? (int) $e->runId : null,
                'now' => $e->runId && isset($runs[$e->runId]) ? $this->whereNow($runs[$e->runId], $f) : '',
            ];
        })->values()->all();

        return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
            'kind' => 'replied',
            'flow' => $flow ? ['id' => (int) $flow->id, 'name' => (string) $flow->name] : null,
            'counts' => $counts,
            'leads' => (clone $this->replyQuery($userId, $flow))->distinct()->count('runId'),
            'steps' => $flow ? $this->steps($flow) : [],
            'replySteps' => $flow ? $this->replySteps($userId, $flow) : [],
            'branch' => $byPath ? ['nodeId' => $nodeId, 'key' => $branch, 'label' => $label] : null,
            'rows' => $rows,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'perPage' => self::PER_PAGE,
        ]]);
    }

    /** The replies the "Replied" numbers stand for: reply events that keep the message. */
    protected function replyQuery(int $userId, ?OutreachFlow $flow)
    {
        $query = OutreachFlowEvent::query()->active()->forUser($userId)
            ->where('type', OutreachFlowEvent::TYPE_REPLY)->whereNotNull('inboundId');

        return $flow ? $query->where('flowId', $flow->id) : $query->where('flowId', '>', 0);
    }

    /**
     * What the flow did with each reply: the first thing after it in that lead's run (the path
     * the AI chose, where it went, that it stopped), before their next reply.
     *
     * @return array<int, string> reply event id => summary
     */
    protected function outcomes(int $userId, $events): array
    {
        $runs = $events->pluck('runId')->filter()->unique()->values();
        if ($runs->isEmpty()) {
            return [];
        }

        $after = OutreachFlowEvent::query()->forUser($userId)->whereIn('runId', $runs)->where('id', '>', (int) $events->min('id'))
            ->whereIn('type', [OutreachFlowEvent::TYPE_REPLY, OutreachFlowEvent::TYPE_BRANCH, OutreachFlowEvent::TYPE_BLOCKED,
                OutreachFlowEvent::TYPE_NOTIFY, OutreachFlowEvent::TYPE_END, OutreachFlowEvent::TYPE_DRAFT])
            ->orderBy('id')->get(['id', 'runId', 'type', 'summary', 'inboundId'])->groupBy('runId');

        $out = [];
        foreach ($events as $e) {
            $plain = '';
            foreach ($after[$e->runId] ?? [] as $next) {
                if ((int) $next->id <= (int) $e->id) {
                    continue;
                }
                if ($next->type === OutreachFlowEvent::TYPE_REPLY && $next->inboundId) {
                    break;   // their next reply: what follows is about that one
                }
                // "They replied." (a Wait for a reply step taking the Replied path) says nothing new
                if (trim((string) $next->summary) === 'They replied.') {
                    $plain = $plain ?: 'They replied.';
                    continue;
                }
                $plain = (string) $next->summary;
                break;
            }
            $out[(int) $e->id] = $plain;
        }

        return $out;
    }

    /** The flow email the reply answered: the one its In-Reply-To names, else the newest sent to them before it. */
    protected function answered(int $userId, OutreachInboundMessage $message, ?OutreachFlowEvent $event): ?OutreachEmailLog
    {
        if (!$message->leadId) {
            return null;
        }

        $query = $this->sentQuery($userId, null)->where('leadId', $message->leadId);
        $reply = trim((string) $message->inReplyTo, " <>\t\r\n");

        if ($reply !== '') {
            $named = (clone $query)->where(function ($q) use ($reply) {
                $q->where('messageId', $reply)->orWhere('messageId', '<' . $reply . '>');
            })->orderByDesc('id')->first();
            if ($named) {
                return $named;
            }
        }

        if ($event && $event->flowId) {
            $query->where('flowId', $event->flowId);
        }

        return $query->where('sentAt', '<=', $message->receivedAt ?: $message->created_at ?: now())->orderByDesc('sentAt')->orderByDesc('id')->first();
    }

    /** The steps replies came in at, for the step filter of the replies. */
    protected function replySteps(int $userId, OutreachFlow $flow): array
    {
        $graph = FlowGraph::from($flow->graph);
        $steps = [];
        $ids = $this->replyQuery($userId, $flow)->whereNotNull('nodeId')->distinct()->pluck('nodeId')->all();

        foreach ($graph->nodes() as $id => $node) {
            if (in_array((string) $id, array_map('strval', $ids), true)) {
                $steps[] = ['id' => (string) $id, 'label' => $graph->label($id)];
            }
        }
        if (count($steps) < count($ids)) {
            // came in at steps removed since: still a choice, under one name
            foreach ($ids as $id) {
                if (!$graph->has((string) $id)) {
                    $steps[] = ['id' => (string) $id, 'label' => 'A step since removed'];
                }
            }
        }

        return $steps;
    }

    protected function stepLabel(?OutreachFlow $flow, string $nodeId): string
    {
        if (!$flow || $nodeId === '') {
            return '';
        }
        $graph = $this->graphs[(int) $flow->id] ??= FlowGraph::from($flow->graph);

        return $graph->has($nodeId) ? $graph->label($nodeId) : 'A step since removed';
    }

    /** Where the lead is in its flow now: "Now at Step 7 · AI reply", or how its run ended. */
    protected function whereNow(OutreachFlowRun $run, ?OutreachFlow $flow): string
    {
        if ($run->isLive()) {
            return 'Now at ' . ($flow ? $this->stepLabel($flow, (string) $run->currentNodeId) : 'a step');
        }

        return 'Ended: ' . (trim((string) $run->endReason) ?: ($run->status === OutreachFlowRun::STATUS_DONE ? 'reached the end.' : 'stopped.'));
    }

    /** The reply as plain text, as the Inbox shows it. */
    protected function plain(OutreachInboundMessage $message): string
    {
        return trim((string) $message->bodyText) !== '' ? trim((string) $message->bodyText) : trim(FlowText::toPlain((string) $message->bodyHtml));
    }

    /** The flow's email steps, for the step filter. */
    protected function steps(OutreachFlow $flow): array
    {
        $graph = FlowGraph::from($flow->graph);
        $steps = [];

        foreach ($graph->nodes() as $id => $node) {
            if (in_array($node['kind'] ?? '', ['send', 'ai_reply'], true)) {
                $steps[] = ['id' => (string) $id, 'label' => $graph->label($id)];
            }
        }

        return $steps;
    }

    /** fn (OutreachEmailLog) => the row the page shows; leads, flows and mailboxes looked up once. */
    protected function presenter(int $userId, $logs): callable
    {
        $leads = OutreachLead::query()->forUser($userId)->whereIn('id', $logs->pluck('leadId')->filter()->unique()->values())->get()->keyBy('id');
        $flows = OutreachFlow::query()->forUser($userId)->whereIn('id', $logs->pluck('flowId')->filter()->unique()->values())->get(['id', 'name', 'graph', 'delete_status'])->keyBy('id');
        $graphs = [];
        $boxes = new Mailboxes($this->resolver->forUser($userId));
        $from = [];

        return function (OutreachEmailLog $log) use ($leads, $flows, &$graphs, $boxes, &$from) {
            $lead = $leads[$log->leadId] ?? null;
            $flow = $log->flowId ? ($flows[$log->flowId] ?? null) : null;
            $step = '';

            if ($flow && $log->flowNodeId) {
                $graphs[$flow->id] = $graphs[$flow->id] ?? FlowGraph::from($flow->graph);
                $step = $graphs[$flow->id]->has($log->flowNodeId) ? $graphs[$flow->id]->label($log->flowNodeId) : 'A step since removed';
            }

            $key = $log->mailbox ?: 'main';
            if (!array_key_exists($key, $from)) {
                $box = $boxes->byKey($key);
                $from[$key] = !$box ? 'A mailbox no longer set up'
                    : $box->label() . ($box->company && $box->company->delete_status !== 'active' ? ' (company removed)' : '');
            }

            $opens = (int) $log->openCount;

            return [
                'id' => (int) $log->id,
                'lead' => $lead ? [
                    'id' => (int) $lead->id,
                    'name' => (string) ($lead->businessName ?: 'No name'),
                    'place' => (string) $lead->display_location,
                    'deleted' => $lead->delete_status !== 'active',
                ] : null,
                'to' => $lead ? (string) $lead->email : '',
                'flow' => $log->flowId ? ['id' => (int) $log->flowId, 'name' => $flow ? (string) $flow->name : 'A deleted flow'] : null,
                'step' => $step,
                'followUp' => (bool) $log->isFollowUp,
                'ai' => (bool) $log->aiRephrased,
                'subject' => (string) $log->subjectUsed,
                'from' => $from[$key],
                'status' => (string) $log->status,
                'sentAt' => self::when($log->sentAt),
                'tracked' => (bool) $log->openTracked,
                'opened' => $log->openedAt ? [
                    'count' => max(1, $opens),
                    'first' => self::when($log->openedAt),
                    'last' => self::when($log->lastOpenedAt ?: $log->openedAt),
                ] : null,
            ];
        };
    }

    /** "Dec 19, 2026, 8:40 AM" (Manila), or ''. */
    protected static function when($value): string
    {
        if (!$value) {
            return '';
        }

        try {
            $at = $value instanceof Carbon ? $value->copy() : Carbon::parse((string) $value, 'Asia/Manila');

            return $at->format('M j, Y, g:i A');
        } catch (\Throwable $e) {
            return '';
        }
    }
}
