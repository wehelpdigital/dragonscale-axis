<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\EmailVerifierService;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > Email Flow: the whole funnel on one page, animated, from finding a
 * business to the moment it replies and a person takes over in the inbox.
 *
 * It is also where the automation is set up: the email sequence (Email 1 plus
 * follow-ups, each a template with its own wait), the on/off switch for automatic
 * sending, and the read-only spam check against the owner's own test inboxes.
 */
class FlowController extends Controller
{
    /** @var SettingsResolver */
    protected $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    public function index()
    {
        return view('outreach::flow', [
            'placeholders' => OutreachEmailTemplate::PLACEHOLDERS,
        ]);
    }

    /**
     * Everything the flow chart draws, polled every few seconds.
     */
    public function data()
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->forUser($userId);
            $decision = new OutreachDecisionService($settings);
            $sequence = $decision->sequence();
            $window = $decision->evaluateWindow();

            $lastTest = OutreachSeedTest::query()->active()->forUser($userId)->orderByDesc('id')->first();

            return response()->json([
                'success' => true,
                'message' => 'Flow loaded.',
                'data' => [
                    'counts' => $this->counts($userId, $settings, $sequence),
                    'steps' => $this->steps($userId, $sequence),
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
                        'noReplyAfterDays' => max(1, (int) ($settings->noReplyAfterDays ?? 14)),
                    ],
                    'setup' => [
                        'saved' => (bool) $settings->exists,
                        'smtp' => $settings->smtpConfigured(),
                        'imap' => $settings->imapConfigured(),
                        'fromEmail' => (string) ($settings->smtpFromEmail ?? ''),
                        'hasEmail1' => $sequence->isNotEmpty(),
                        'aiFlowOn' => OutreachFlow::tablesExist() && OutreachFlow::anyOn($userId),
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
            Log::error('[OutreachEngine] Flow data failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not load the flow.'], 500);
        }
    }

    /**
     * Automatic sending on/off (outreachEnabled).
     */
    public function sending(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $enable = $request->boolean('enabled');
            $settings = $this->resolver->requireForUser($userId);

            if ($enable) {
                if (!$settings->smtpConfigured()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Add your sending email (SMTP) in Lead Finder > Settings first.',
                    ], 422);
                }

                $first = (new OutreachDecisionService($settings))->sequence()->first();
                $flowOn = OutreachFlow::anyOn($userId);   // an AI flow brings its own emails

                if (!$first && !$flowOn) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Write Email 1 first, then switch sending on.',
                    ], 422);
                }

                if ($first && !$flowOn && trim((string) $first->subjectTemplate) === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Email 1 needs a subject line. Edit it below.',
                    ], 422);
                }
            }

            $settings->outreachEnabled = $enable;
            $settings->save();

            return response()->json([
                'success' => true,
                'message' => $enable
                    ? 'Automatic sending is on.' . ($settings->imapConfigured() ? '' : ' Add your inbox (IMAP) in Settings so replies stop the follow-ups.')
                    : 'Automatic sending is off. Nothing more will be sent.',
            ]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow sending switch failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not change automatic sending.'], 500);
        }
    }

    /**
     * Create or edit one email in the sequence. A new one is added at the end.
     */
    public function stepSave(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'id' => 'nullable|integer|min:1',
                'name' => 'nullable|string|max:190',
                'subjectTemplate' => 'nullable|string|max:500',
                'bodyTemplate' => 'required|string|max:200000',
                'waitDays' => 'nullable|integer|min:1|max:60',
                'isActive' => 'nullable|boolean',
            ], [
                'bodyTemplate.required' => 'Write the email first.',
                'waitDays.min' => 'A follow-up waits at least 1 day.',
                'waitDays.max' => 'A follow-up waits at most 60 days.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $settings = $this->resolver->forUser($userId);
            $sequence = (new OutreachDecisionService($settings))->sequence();
            $template = null;

            if ($request->filled('id')) {
                $template = OutreachEmailTemplate::query()->active()->forUser($userId)
                    ->where('id', (int) $request->input('id'))->first();

                if (!$template) {
                    return response()->json(['success' => false, 'message' => 'That email was not found.'], 404);
                }
            }

            // Email 1 = the first switched-on template; a brand-new step is a follow-up
            // unless there is no Email 1 yet.
            $isFirst = $template
                ? ($sequence->isEmpty() || (int) $sequence->first()->id === (int) $template->id)
                : $sequence->isEmpty();

            $subject = trim((string) $request->input('subjectTemplate', ''));

            if ($isFirst && $subject === '') {
                return response()->json(['success' => false, 'message' => 'Email 1 needs a subject line.'], 422);
            }

            if ($subject === '') {
                // Follow-ups go out as "Re: <Email 1 subject>", so their own subject is
                // unused. Left blank on purpose: if this ever becomes Email 1, the send
                // loop refuses a blank subject instead of mailing a placeholder.
                $subject = $template ? (string) $template->subjectTemplate : '';
            }

            $name = trim((string) $request->input('name', ''));

            if (!$template) {
                $highest = (int) OutreachEmailTemplate::query()->active()->forUser($userId)->max('sendOrder');
                $template = new OutreachEmailTemplate([
                    'usersId' => $userId,
                    'sendOrder' => $highest + 1,
                    'timesUsed' => 0,
                    'delete_status' => 'active',
                ]);

                if ($name === '') {
                    $name = $isFirst ? 'Email 1' : 'Follow-up ' . $sequence->count();
                }
            }

            $template->name = $name !== '' ? $name : (string) $template->name;
            $template->subjectTemplate = $subject;
            $template->bodyTemplate = (string) $request->input('bodyTemplate');
            $template->waitDays = $request->filled('waitDays') ? (int) $request->input('waitDays') : ((int) $template->waitDays ?: 3);
            $template->isActive = $request->has('isActive') ? $request->boolean('isActive') : true;
            $template->save();

            return response()->json([
                'success' => true,
                'message' => 'Email saved.',
                'data' => ['id' => (int) $template->id],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow step save failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not save the email.'], 500);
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
            $templateId = $request->filled('templateId') ? (int) $request->input('templateId') : null;

            $test = $service->start($settings, $templateId);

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
     * Head counts for every box and exit on the chart.
     */
    protected function counts(int $userId, OutreachSetting $settings, Collection $sequence): array
    {
        $leads = OutreachLead::query()->active()->forUser($userId);

        $requireVerified = (bool) ($settings->verificationEnabled ?? true) && (bool) ($settings->requireVerifiedEmail ?? true);

        $ready = (clone $leads)->hasEmail()
            ->whereIn('outreachStatus', [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED]);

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

        // How far each contacted person has got: emails received and the last one's time.
        // AI flow emails are counted on the AI Flows page, not in this sequence's funnel.
        $perLead = OutreachEmailLog::query()->active()->forUser($userId)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
            ->when(OutreachFlow::tablesExist(), function ($query) {
                $query->whereNull('flowRunId');
            })
            ->groupBy('leadId')
            ->selectRaw('leadId, COUNT(*) as emails, MAX(sentAt) as lastSent')
            ->get();

        $statuses = $perLead->isEmpty()
            ? collect()
            : OutreachLead::query()->forUser($userId)->whereIn('id', $perLead->pluck('leadId')->all())
                ->pluck('outreachStatus', 'id');

        $stepCount = max(1, $sequence->count());
        $reached = array_fill(1, $stepCount, 0);
        $waitingAfter = array_fill(1, $stepCount, 0);
        $noReply = 0;
        $noReplyCutoff = Carbon::now('Asia/Manila')->subDays(max(1, (int) ($settings->noReplyAfterDays ?? 14)));

        foreach ($perLead as $row) {
            $emails = (int) $row->emails;
            $status = $statuses[$row->leadId] ?? null;

            for ($k = 1; $k <= min($emails, $stepCount); $k++) {
                $reached[$k]++;
            }

            if ($status !== OutreachLead::OUTREACH_CONTACTED) {
                continue;
            }

            if ($emails >= $stepCount && $row->lastSent && Carbon::parse($row->lastSent)->lessThanOrEqualTo($noReplyCutoff)) {
                $noReply++;
            } else {
                $waitingAfter[min($emails, $stepCount)]++;
            }
        }

        $unread = OutreachInboundMessage::query()->active()->forUser($userId)->inbound()->unread()
            ->where('isBounce', false)->whereNotNull('leadId')->count();

        return [
            'leads' => (clone $leads)->count(),
            'withEmail' => (clone $leads)->hasEmail()->count(),
            'checked' => (clone $leads)->hasEmail()->where('isEmailValid', true)->count(),
            'requireVerified' => $requireVerified,
            'ready' => max(0, $readyCount),
            'reached' => array_values($reached),
            'waitingAfter' => array_values($waitingAfter),
            'replied' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_REPLIED)->count(),
            'interested' => (clone $leads)->where('interestStatus', 'interested')->count(),
            'unread' => $unread,
            'bounced' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_BOUNCED)->count(),
            'unsubscribed' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_UNSUBSCRIBED)->count(),
            'failed' => (clone $leads)->where('outreachStatus', OutreachLead::OUTREACH_FAILED)->count(),
            'noReply' => $noReply,
            'sentTotal' => (int) $perLead->sum('emails'),
        ];
    }

    /**
     * Every saved email, in sequence order, for the editor (switched-off ones included).
     */
    protected function steps(int $userId, Collection $sequence): array
    {
        $enabledIds = $sequence->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $all = OutreachEmailTemplate::query()->active()->forUser($userId)->ordered()->get();

        return $all->map(function (OutreachEmailTemplate $template) use ($enabledIds) {
            $position = array_search((int) $template->id, $enabledIds, true);

            return [
                'id' => (int) $template->id,
                'name' => (string) $template->name,
                'subjectTemplate' => (string) $template->subjectTemplate,
                'bodyTemplate' => (string) $template->bodyTemplate,
                'waitDays' => max(1, (int) $template->waitDays),
                'isActive' => (bool) $template->isActive,
                'step' => $position === false ? null : $position + 1,
                'timesUsed' => (int) $template->timesUsed,
            ];
        })->values()->all();
    }

    /**
     * The latest things that happened: emails out, replies in.
     */
    protected function activity(int $userId): array
    {
        $sent = OutreachEmailLog::query()->active()->forUser($userId)->sent()->whereNotNull('sentAt')
            ->orderByDesc('sentAt')->orderByDesc('id')->limit(12)->get(['id', 'leadId', 'isFollowUp', 'sentAt']);

        $replies = OutreachInboundMessage::query()->active()->forUser($userId)->inbound()
            ->where('isBounce', false)->whereNotNull('leadId')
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
