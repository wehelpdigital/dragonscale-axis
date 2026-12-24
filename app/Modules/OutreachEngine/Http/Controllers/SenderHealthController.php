<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachSenderHealth;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Health\InboxTests;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Lead Finder > Flows > Sender health (2026-12-24): each mailbox's score out of 100 day by day,
 * what makes it up (inbox tests, setup, blocklists, its results, the receivers' DMARC reports,
 * the emails' words), what moved it, and what the flows do about it (slow down, pause). The
 * reading itself is Services\Health\SenderHealth; outreach:sender-health reads it by itself.
 */
class SenderHealthController extends Controller
{
    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /** Every mailbox's card, the settings, the test inboxes. A mailbox never read is read now. */
    public function data(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->forUser($userId);

            if (!OutreachSenderHealth::tableExists()) {
                return response()->json(['success' => false, 'message' => 'Sender health is being set up: try again in a minute.'], 503);
            }

            $health = new SenderHealth($settings);
            $mailboxes = $this->mailboxes($settings);

            if ($settings->exists) {
                foreach ($mailboxes as $key => $mailbox) {
                    $read = OutreachSenderHealth::query()->active()->forUser($userId)->where('mailbox', $key)->exists();
                    if (!$read) {
                        @set_time_limit(120);
                        $health->refresh($mailbox);
                    }
                }
            }

            return response()->json(['success' => true, 'message' => 'Read.', 'data' => $this->payload($settings, $health, $mailboxes)]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender health data failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not read the sender health.', 'error' => $e->getMessage()], 500);
        }
    }

    /** Check now: read one mailbox (or all) again, the DNS, blocklists and spam score too. */
    public function check(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->requireForUser($userId);
            $health = new SenderHealth($settings);
            $mailboxes = $this->mailboxes($settings);
            $key = trim((string) $request->input('mailbox'));

            if ($key !== '' && !isset($mailboxes[$key])) {
                return response()->json(['success' => false, 'message' => 'That mailbox was not found.'], 404);
            }

            @set_time_limit(180);
            foreach ($key !== '' ? [$key => $mailboxes[$key]] : $mailboxes as $mailbox) {
                $health->refresh($mailbox, true);
            }

            return response()->json(['success' => true, 'message' => $key !== '' ? 'Read again.' : 'Every mailbox was read again.',
                'data' => $this->payload($settings, $health, $mailboxes)]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender health check failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not read the sender health.', 'error' => $e->getMessage()], 500);
        }
    }

    /** Slow down by itself, inbox tests by themselves (how often), the Spamhaus key. */
    public function settings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'autoSlow' => 'nullable|boolean',
            'autoTests' => 'nullable|boolean',
            'testsPerWeek' => 'nullable|integer|min:1|max:7',
            'spamhausKey' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]{10,64}$/'],
            'clearSpamhausKey' => 'nullable|boolean',
        ], [
            'testsPerWeek.min' => 'Test at least once a week.',
            'testsPerWeek.max' => 'Test at most once a day.',
            'spamhausKey.regex' => 'A Spamhaus key is letters and numbers only (the one Spamhaus emailed you, about 26 of them).',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->requireForUser($userId);
            $options = $settings->healthOptions();

            foreach (['autoSlow', 'autoTests'] as $flag) {
                if ($request->has($flag)) {
                    $options[$flag] = $request->boolean($flag);
                }
            }
            if ($request->filled('testsPerWeek')) {
                $options['testsPerWeek'] = (int) $request->input('testsPerWeek');
            }
            $settings->setHealthOptions($options);

            $keyChanged = false;
            if ($request->boolean('clearSpamhausKey')) {
                $settings->setSpamhausKey(null);
                $keyChanged = true;
            } elseif (trim((string) $request->input('spamhausKey')) !== '') {
                $settings->setSpamhausKey(trim((string) $request->input('spamhausKey')));
                $keyChanged = true;
            }
            $settings->save();

            // the action follows the switch at once; a new key asks the blocklists again
            $health = new SenderHealth($settings);
            @set_time_limit(180);
            $health->refreshAll($keyChanged);

            return response()->json(['success' => true, 'message' => 'Saved.', 'data' => $this->payload($settings, $health, $this->mailboxes($settings))]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender health settings failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not save.', 'error' => $e->getMessage()], 500);
        }
    }

    /** "Send at full pace anyway" for a day, or back to what Sender health decides. */
    public function resume(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->requireForUser($userId);
            $mailboxes = $this->mailboxes($settings);
            $mailbox = $mailboxes[trim((string) $request->input('mailbox'))] ?? null;

            if (!$mailbox) {
                return response()->json(['success' => false, 'message' => 'That mailbox was not found.'], 404);
            }

            $health = new SenderHealth($settings);

            if ($request->boolean('stop')) {
                $health->stopResume($mailbox);
                $message = 'Back to Sender health\'s pace.';
            } else {
                if (!$health->resume($mailbox)) {
                    return response()->json(['success' => false, 'message' => 'This mailbox was not read yet.'], 422);
                }
                $message = 'It sends at its full pace for the next ' . SenderHealth::RESUME_HOURS . ' hours.';
            }

            return response()->json(['success' => true, 'message' => $message, 'data' => $this->payload($settings, $health, $mailboxes)]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender health resume failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not change it.', 'error' => $e->getMessage()], 500);
        }
    }

    /** Test now: the mailbox's first email to the test inboxes (the result comes in a few minutes). */
    public function test(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $settings = $this->resolver->requireForUser($userId);
            $mailboxes = $this->mailboxes($settings);
            $mailbox = $mailboxes[trim((string) $request->input('mailbox'))] ?? null;

            if (!$mailbox) {
                return response()->json(['success' => false, 'message' => 'That mailbox was not found.'], 404);
            }

            if (!$settings->seedInboxList()) {
                return response()->json(['success' => false, 'message' => 'Add a test inbox first: on the Flows tab, Spam check > Test inboxes.'], 422);
            }

            $test = (new InboxTests($settings))->start($mailbox, false);

            return response()->json(['success' => true, 'message' => 'Test email sent from ' . $mailbox->address() . '. Where it landed shows here in a few minutes.',
                'data' => ['test' => $test->present()]]);
        } catch (OutreachException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender health test failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not send the test email.', 'error' => $e->getMessage()], 500);
        }
    }

    // ==================== INTERNALS ====================

    /** @return array<string, Mailbox> the mailboxes with an address */
    protected function mailboxes(OutreachSetting $settings): array
    {
        return array_filter((new Mailboxes($settings))->all(), function (Mailbox $m) {
            return $m->address() !== '';
        });
    }

    protected function payload(OutreachSetting $settings, SenderHealth $health, array $mailboxes): array
    {
        $tests = new InboxTests($settings);
        $now = Carbon::now('Asia/Manila');
        $cards = [];

        foreach ($mailboxes as $mailbox) {
            $card = $health->present($mailbox);
            $last = $tests->lastTest($mailbox);
            $card['lastTest'] = $last ? $last->present() + ['when' => $last->sentAt ? $last->sentAt->format('M j, g:i A') : null] : null;
            $card['testing'] = $last && $last->status === 'checking';
            $card['nextTest'] = $settings->healthOptions()['autoTests'] ? $tests->due($mailbox, $now) : null;
            $cards[] = $card;
        }

        $seeds = $settings->seedInboxList();

        return [
            'cards' => $cards,
            'options' => $settings->healthOptions(),
            'spamhausKeySet' => $settings->spamhausKey() !== '',
            'seeds' => ['count' => count($seeds), 'names' => array_values(array_unique(array_map(function ($s) {
                return SenderHealth::seedName((string) ($s['email'] ?? ''));
            }, $seeds)))],
            'weights' => SenderHealth::WEIGHTS,
        ];
    }
}
