<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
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
 */
class FlowEmailsController extends Controller
{
    const PER_PAGE = 25;

    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /** GET /outreach-ai-flow-emails?kind=sent|opened&flowId=&nodeId=&q=&page= (flowId 0 or none = every flow) */
    public function index(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $validator = Validator::make($request->query(), [
                'kind' => 'nullable|in:sent,opened',
                'flowId' => 'nullable|integer|min:0',
                'nodeId' => 'nullable|string|max:60',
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
            $counts = ['sent' => (clone $base)->count(), 'opened' => (clone $opened)->count()];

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

            return response()->json(['success' => true, 'message' => 'Loaded.', 'data' => [
                'email' => $row + [
                    'html' => $html,
                    'kept' => $html !== '',
                ],
                'you' => $user ? (string) $user->email : '',
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow email failed to load: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the email.'], 500);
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
                return response()->json(['success' => false, 'message' => $mailbox->label() . ' cannot send yet. Add its SMTP details in Lead Finder > Settings'
                    . ($mailbox->isMain() ? ' > SMTP.' : ' > Companies.')], 422);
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
