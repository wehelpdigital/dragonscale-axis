<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\EmailVerifierService;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > Flows, the parts around the list of flows: the sending card (the
 * automatic sending switch, today's count, slow start, the next email), the pipeline
 * from a map pin to a reply (with the Reoon "Check the email" step), the spam check
 * against the owner's own test inboxes, and the latest activity.
 *
 * The old Email Flow page (GET /outreach-flow) became the flow "Email Flow"; its URL
 * now opens Flows.
 */
class FlowController extends Controller
{
    /** @var SettingsResolver */
    protected $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /** The old Email Flow page: everything it did is on the Flows page now. */
    public function index()
    {
        return redirect()->route('outreach.aiflows');
    }

    /**
     * The sending card, the pipeline, the spam check and the activity, polled every few seconds.
     */
    public function data()
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->forUser($userId);
            // The card's numbers are the main mailbox's; each company's own mailbox has its
            // own daily limit and slow start, listed under 'mailboxes'.
            $decision = new OutreachDecisionService($settings, 'main');
            $window = $decision->evaluateWindow();
            $mailboxes = new Mailboxes($settings);
            $boxes = $mailboxes->all();

            $flows = OutreachFlow::tablesExist() ? OutreachFlow::query()->active()->forUser($userId)->orderBy('id')->get() : collect();
            $onFlows = $flows->filter(function (OutreachFlow $flow) {
                return $flow->isOn();
            });
            // the mailboxes the switched-on flows send from, not only the main one (2026-12-17)
            $ready = $mailboxes->readiness($onFlows);
            $spam = $this->spamCheckEmail($userId, $settings);

            $lastTest = OutreachSeedTest::query()->active()->forUser($userId)->orderByDesc('id')->first();

            return response()->json([
                'success' => true,
                'message' => 'Loaded.',
                'data' => [
                    'counts' => $this->counts($userId, $decision),
                    'mailboxes' => count($boxes) > 1 ? array_values(array_map(function (Mailbox $m) {
                        return $m->present() + ['sentToday' => $m->sentToday()];
                    }, $boxes)) : [],
                    'status' => [
                        'enabled' => (bool) $settings->outreachEnabled,
                        'allowed' => (bool) $window['allowed'],
                        'reason' => (string) $window['reason'],
                        'sentToday' => (int) $window['sentToday'],
                        'cap' => (int) $window['cap'],
                        'fullCap' => min((int) $settings->dailySendCap, OutreachSetting::MAX_DAILY_SEND_CAP),
                        'slowStart' => (bool) $settings->warmupEnabled,
                        'slowStartDay' => $settings->slowStartDay(),
                        'slowStartFullDay' => $settings->slowStartFullDay(),
                        'slowStartBegun' => !empty($settings->warmupStartedOn),
                        'nextAt' => $window['nextEligibleAt'] instanceof Carbon
                            ? $window['nextEligibleAt']->format('D g:i A')
                            : null,
                        'hours' => (string) ($settings->send_window_label ?? ''),
                        'days' => (string) ($settings->send_days_label ?? ''),
                    ],
                    'setup' => [
                        'saved' => (bool) $settings->exists,
                        'smtp' => $ready['smtp'],
                        'imap' => $ready['imap'],
                        'noSmtp' => $ready['noSmtp'],
                        'noImap' => $ready['noImap'],
                        'ai' => $settings->hasLlm(),
                        'aiNeeded' => $onFlows->contains(function (OutreachFlow $flow) {
                            return FlowGraph::from($flow->graph)->usesAi();
                        }),
                        'flows' => $flows->count(),
                        'flowsOn' => $onFlows->count(),
                        'fromEmail' => (string) ($settings->smtpFromEmail ?? ''),
                        'spamEmail' => $spam ? $spam['label'] : null,
                        'seeds' => array_map(function ($seed) {
                            return ['email' => $seed['email'], 'host' => $seed['host'], 'port' => $seed['port']];
                        }, $settings->seedInboxList()),
                    ],
                    'verify' => $this->verifyState($userId, $settings),
                    'activity' => $this->activity($userId),
                    'lastTest' => $lastTest ? $lastTest->present() : null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flows page data failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the sending details.'], 500);
        }
    }

    /**
     * Automatic sending on/off (outreachEnabled): the one switch every flow sends under.
     */
    public function sending(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $enable = $request->boolean('enabled');
            $settings = $this->resolver->requireForUser($userId);

            // Any mailbox that can send will do: the main one or a company's own (2026-12-17,
            // the user: "the one in the company for cold email + ai replies is already set").
            $mailboxes = new Mailboxes($settings);

            if ($enable && !$mailboxes->anyCanSend()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Add a sending email (SMTP) first: the main one in Mailbox > Settings, or a company\'s own in Mailbox > Settings > Company mailboxes.',
                ], 422);
            }

            $settings->outreachEnabled = $enable;
            $settings->save();

            $notes = [$enable ? 'Automatic sending is on.' : 'Automatic sending is off. Nothing more will be sent.'];

            if ($enable && !OutreachFlow::anyOn($userId)) {
                $notes[] = 'No flow is on yet, so nothing goes out until you switch one on.';
            }

            if ($enable) {
                $ready = $mailboxes->readiness(OutreachFlow::query()->active()->forUser($userId)->on()->get());

                if ($ready['noSmtp']) {
                    $notes[] = 'Flows that send from ' . implode(', ', $ready['noSmtp']) . ' send nothing until its sending email (SMTP) is set.';
                }

                if ($ready['noImap']) {
                    $notes[] = 'Add the inbox (IMAP) of ' . implode(', ', $ready['noImap']) . ' in Settings, so replies stop the follow-ups.';
                }
            }

            return response()->json(['success' => true, 'message' => implode(' ', $notes)]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sending switch failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not change automatic sending.'], 500);
        }
    }

    /**
     * Save the test inboxes for the spam check. A blank password keeps the saved one.
     */
    public function seedsSave(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'seeds' => 'nullable|array|max:' . SeedCheckService::MAX_SEEDS,
                'seeds.*.email' => 'required|email|max:255',
                'seeds.*.password' => 'nullable|string|max:255',
                'seeds.*.host' => 'nullable|string|max:255',
                'seeds.*.port' => 'nullable|integer|min:1|max:65535',
            ], [
                'seeds.max' => 'Up to ' . SeedCheckService::MAX_SEEDS . ' test inboxes.',
                'seeds.*.email.required' => 'Each test inbox needs an email address.',
                'seeds.*.email.email' => 'One of the test inbox addresses is not a valid email.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $settings = $this->resolver->requireForUser($userId);
            $existing = [];
            foreach ($settings->seedInboxList() as $seed) {
                $existing[strtolower($seed['email'])] = $seed;
            }

            $list = [];
            foreach ((array) $request->input('seeds', []) as $row) {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $password = preg_replace('/\s+/', '', (string) ($row['password'] ?? ''));

                if ($password === '') {
                    $password = $existing[$email]['password'] ?? '';
                }

                if ($password === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Add the app password for ' . $email . '.',
                    ], 422);
                }

                $host = trim((string) ($row['host'] ?? '')) ?: 'imap.gmail.com';
                $list[$email] = [
                    'email' => $email,
                    'password' => $password,
                    'host' => $host,
                    'port' => (int) ($row['port'] ?? 0) ?: 993,
                    'encryption' => 'ssl',
                ];
            }

            $settings->setSeedInboxList(array_values($list));
            $settings->save();

            return response()->json(['success' => true, 'message' => 'Test inboxes saved.']);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Saving test inboxes failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not save the test inboxes.'], 500);
        }
    }

    public function seedTestStart(Request $request, SeedCheckService $service)
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->requireForUser($userId);

            if ($request->filled('templateId')) {
                $test = $service->start($settings, (int) $request->input('templateId'));
            } else {
                // the first email of the first switched-on flow (else of any flow, else the
                // first switched-on template): what new leads really get
                $email = $this->spamCheckEmail($userId, $settings);
                $test = $service->start($settings, $email ? $email['templateId'] : null, $email);
            }

            return response()->json([
                'success' => true,
                'message' => 'Test email sent. Checking where it lands...',
                'data' => $test->present(),
            ]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Spam check start failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not run the spam check.'], 500);
        }
    }

    public function seedTestStatus(Request $request, SeedCheckService $service)
    {
        try {
            $userId = (int) Auth::id();
            $test = OutreachSeedTest::query()->active()->forUser($userId)
                ->where('id', (int) $request->query('id'))->first();

            if (!$test) {
                return response()->json(['success' => false, 'message' => 'Spam check not found.'], 404);
            }

            $test = $service->check($test, $this->resolver->forUser($userId));

            return response()->json(['success' => true, 'message' => 'Checked.', 'data' => $test->present()]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Spam check status failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not check the test inboxes.'], 500);
        }
    }

    // ==================== INTERNALS ====================

    /**
     * The "Check the email" step (Reoon): is it running, what is waiting, what
     * was held back and why, and the credits left.
     */
    protected function verifyState(int $userId, OutreachSetting $settings): array
    {
        $verifier = new EmailVerifierService($settings);
        $leads = OutreachLead::query()->active()->forUser($userId)->hasEmail();

        $held = (clone $leads)->where('verificationStatus', OutreachLead::VERIFY_VERIFIED)->where('isEmailValid', false)
            ->selectRaw('verificationResult as result, COUNT(*) as n')->groupBy('verificationResult')->pluck('n', 'result')
            ->map(function ($n) {
                return (int) $n;
            })->sortDesc()->all();

        $balance = $verifier->apiKey() !== '' ? $verifier->balance() : null;
        $pause = $verifier->pauseInfo();

        return [
            'enabled' => $verifier->verificationEnabled(),
            'configured' => $verifier->isConfigured(),
            'keySource' => $verifier->keySource(),
            'mode' => $verifier->mode(),
            'waiting' => (clone $leads)->needsVerification()->count(),
            'held' => $held,
            'heldTotal' => array_sum($held),
            'failed' => (clone $leads)->where('verificationStatus', OutreachLead::VERIFY_FAILED)->count(),
            // what Reoon said lately when a check did not go through (shown under "Details")
            'problems' => (clone $leads)->whereNotNull('verificationError')->where('verificationError', '!=', '')
                ->whereIn('verificationStatus', [OutreachLead::VERIFY_PENDING, OutreachLead::VERIFY_PROCESSING, OutreachLead::VERIFY_FAILED])
                ->selectRaw('verificationError as error, COUNT(*) as n')->groupBy('verificationError')->orderByDesc('n')->limit(5)->get()
                ->map(function ($row) {
                    return ['error' => mb_substr((string) $row->error, 0, 300), 'n' => (int) $row->n];
                })->all(),
            'credits' => $balance && $balance['ok'] ? $balance['total'] : null,
            'creditsError' => $balance && !$balance['ok'] ? $balance['error'] : null,
            'paused' => $pause ? $pause['reason'] : null,
            'pausedUntil' => $pause ? Carbon::parse($pause['until'])->timezone('Asia/Manila')->format('g:i A') : null,
            'lastCheckedAt' => optional((clone $leads)->whereNotNull('verifiedAt')->max('verifiedAt'), function ($at) {
                return Carbon::parse($at)->timezone('Asia/Manila')->diffForHumans();
            }),
        ];
    }

    /**
     * Head counts for every box and exit of the pipeline.
     */
    protected function counts(int $userId, OutreachDecisionService $decision): array
    {
        $leads = OutreachLead::query()->active()->forUser($userId);
        $requireVerified = $decision->requiresVerifiedEmail();
        $flowTables = OutreachFlow::tablesExist();

        // never emailed, never in a flow: what a flow's Start can let in next
        $ready = (clone $leads)->hasEmail()
            ->whereIn('outreachStatus', [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED])
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_email_logs')
                    ->whereColumn('outreach_email_logs.leadId', 'outreach_leads.id')
                    ->whereIn('outreach_email_logs.status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
                    ->where('outreach_email_logs.delete_status', 'active');
            })
            ->when($flowTables, function ($query) {
                $query->whereNotExists(function ($q) {
                    $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'outreach_leads.id');
                });
            });

        if ($requireVerified) {
            $ready->where('isEmailValid', true);
        }

        $suppressed = OutreachSuppression::query()->active()->forUser($userId)->blocking()
            ->pluck('email')->map(function ($email) {
                return strtolower((string) $email);
            })->unique()->values()->all();

        $readyCount = (clone $ready)->count();

        if (!empty($suppressed)) {
            $readyCount -= (clone $ready)->whereIn('email', $suppressed)->count();
        }

        $live = $flowTables ? OutreachFlowRun::query()->active()->forUser($userId)->live() : null;

        $unread = OutreachInboundMessage::query()->active()->forUser($userId)->inbound()->unread()
            ->fromPeople($userId)->whereNotNull('leadId')->count();

        $sent = OutreachEmailLog::query()->active()->forUser($userId)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt');

        return [
            'leads' => (clone $leads)->count(),
            'withEmail' => (clone $leads)->hasEmail()->count(),
            'checked' => (clone $leads)->hasEmail()->where('isEmailValid', true)->count(),
            'requireVerified' => $requireVerified,
            'ready' => max(0, $readyCount),
            'inFlows' => $live ? (clone $live)->count() : 0,
            'waitingFirst' => $live ? (clone $live)->where('sentCount', 0)->count() : 0,
            'sentTotal' => (clone $sent)->count(),
            'emailed' => (int) (clone $sent)->distinct()->count('leadId'),
            'replied' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_REPLIED)->count(),
            'interested' => (clone $leads)->where('interestStatus', 'interested')->count(),
            'unread' => $unread,
            'bounced' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_BOUNCED)->count(),
            'unsubscribed' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_UNSUBSCRIBED)->count(),
            'failed' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_FAILED)->count(),
            // emailed, never answered, and no flow has anything more for them
            'noReply' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_CONTACTED)
                ->when($flowTables, function ($query) {
                    $query->whereNotExists(function ($q) {
                        $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.activeLeadId', 'outreach_leads.id');
                    });
                })->count(),
        ];
    }

    /**
     * What the spam check sends: the first email of the first switched-on flow (else of
     * any flow), as a template or as written in the flow; else the first switched-on
     * template. Null when there is nothing to send (an AI-written Email 1 differs per lead).
     *
     * @return array{templateId: ?int, subject: string, body: string, label: string}|null
     */
    protected function spamCheckEmail(int $userId, OutreachSetting $settings): ?array
    {
        if (OutreachFlow::tablesExist()) {
            $flows = OutreachFlow::query()->active()->forUser($userId)
                ->orderByRaw("CASE WHEN status = 'on' THEN 0 ELSE 1 END")->orderBy('id')->get();

            foreach ($flows as $flow) {
                $graph = FlowGraph::from($flow->graph);
                $first = $graph->mainSends()[0] ?? null;
                $data = $first ? (array) ($graph->node($first['id'])['data'] ?? []) : [];

                if (($data['mode'] ?? '') === 'template' && !empty($data['templateId'])) {
                    $template = OutreachEmailTemplate::query()->active()->forUser($userId)->where('id', (int) $data['templateId'])->first();

                    if ($template && trim((string) $template->subjectTemplate) !== '') {
                        return [
                            'templateId' => (int) $template->id,
                            'subject' => (string) $template->subjectTemplate,
                            'body' => (string) $template->bodyTemplate,
                            'label' => 'Email 1 of "' . $flow->name . '" (template "' . $template->name . '")',
                        ];
                    }
                }

                if (($data['mode'] ?? '') === 'write' && trim((string) ($data['subject'] ?? '')) !== '' && trim((string) ($data['body'] ?? '')) !== '') {
                    return [
                        'templateId' => null,
                        'subject' => (string) $data['subject'],
                        'body' => FlowText::toHtml((string) $data['body']),
                        'label' => 'Email 1 of "' . $flow->name . '"',
                    ];
                }
            }
        }

        $template = (new OutreachDecisionService($settings))->sequence()->first(function ($t) {
            return trim((string) $t->subjectTemplate) !== '';
        });

        return $template ? [
            'templateId' => (int) $template->id,
            'subject' => (string) $template->subjectTemplate,
            'body' => (string) $template->bodyTemplate,
            'label' => 'the template "' . $template->name . '"',
        ] : null;
    }

    /**
     * The latest things that happened: emails out, replies in.
     */
    protected function activity(int $userId): array
    {
        $sent = OutreachEmailLog::query()->active()->forUser($userId)->sent()->whereNotNull('sentAt')
            ->orderByDesc('sentAt')->orderByDesc('id')->limit(12)->get(['id', 'leadId', 'isFollowUp', 'sentAt']);

        $replies = OutreachInboundMessage::query()->active()->forUser($userId)->inbound()
            ->fromPeople($userId)->whereNotNull('leadId')
            ->orderByDesc('receivedAt')->orderByDesc('id')->limit(12)->get(['id', 'leadId', 'receivedAt']);

        $names = OutreachLead::query()->forUser($userId)
            ->whereIn('id', $sent->pluck('leadId')->merge($replies->pluck('leadId'))->unique()->all())
            ->pluck('businessName', 'id');

        $events = [];

        foreach ($sent as $log) {
            $events[] = [
                'type' => $log->isFollowUp ? 'followup' : 'email1',
                'name' => (string) ($names[$log->leadId] ?? 'A business'),
                'at' => Carbon::parse($log->sentAt),
            ];
        }

        foreach ($replies as $reply) {
            if (empty($reply->receivedAt)) {
                continue;
            }

            $events[] = [
                'type' => 'reply',
                'name' => (string) ($names[$reply->leadId] ?? 'A business'),
                'at' => Carbon::parse($reply->receivedAt),
            ];
        }

        usort($events, function ($a, $b) {
            return $b['at']->timestamp <=> $a['at']->timestamp;
        });

        return array_map(function ($event) {
            return [
                'type' => $event['type'],
                'name' => $event['name'],
                'when' => $event['at']->diffForHumans(),
            ];
        }, array_slice($events, 0, 12));
    }
}
