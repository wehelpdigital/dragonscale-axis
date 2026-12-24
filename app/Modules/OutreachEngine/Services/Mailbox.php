<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One sending mailbox: the main one (Settings > SMTP / IMAP) or a company's own.
 *
 * key is what emails and replies are stored under ('main' or 'c{companyId}'); the daily
 * limit, the slow start and the gap between emails count per key. settings is what the
 * mailer and the IMAP reader run on (a MailboxSettings view for a company).
 */
class Mailbox
{
    public string $key;

    public OutreachSetting $settings;

    /** The company whose own mailbox this is (null for the main one). */
    public ?OutreachCompany $company;

    /** The account's real settings row. */
    public OutreachSetting $base;

    public function __construct(string $key, OutreachSetting $settings, ?OutreachCompany $company, OutreachSetting $base)
    {
        $this->key = $key;
        $this->settings = $settings;
        $this->company = $company;
        $this->base = $base;
    }

    public function isMain(): bool
    {
        return $this->key === 'main';
    }

    public function companyId(): ?int
    {
        return $this->company ? (int) $this->company->id : null;
    }

    public function address(): string
    {
        return mb_strtolower(trim((string) $this->settings->smtpFromEmail));
    }

    public function fromName(): string
    {
        return trim((string) $this->settings->smtpFromName);
    }

    public function label(): string
    {
        $name = $this->company ? (string) $this->company->name : 'Main mailbox';

        return $this->address() !== '' ? $name . ' <' . $this->address() . '>' : $name . ' (not set up)';
    }

    public function smtpReady(): bool
    {
        return $this->settings->smtpConfigured();
    }

    public function imapReady(): bool
    {
        return $this->settings->imapConfigured();
    }

    /** Stored IMAP UIDs carry the mailbox, so two mailboxes' UID 5 never collide. */
    public function uidPrefix(): string
    {
        return $this->isMain() ? '' : $this->key . ':';
    }

    /**
     * Today's limit: the slow start's, with Sender health's slow-down (3/4 or half of it; 0 while it
     * is paused, so no new lead goes into its flows: Flows > Sender health, 2026-12-24).
     */
    public function cap(): int
    {
        return SenderHealth::cap((int) $this->base->usersId, $this->key, $this->settings->effectiveDailyCap());
    }

    public function sentToday(): int
    {
        return OutreachEmailLog::query()->active()->forUser((int) $this->base->usersId)->sent()
            ->where('mailbox', $this->key)
            ->whereDate('sentAt', Carbon::now('Asia/Manila')->toDateString())
            ->count();
    }

    /** The slow start counts from the first email that really went out of this mailbox. */
    public function markFirstSend(Carbon $now): void
    {
        if ($this->company) {
            if ($this->company->warmupEnabled && empty($this->company->warmupStartedOn)) {
                $this->company->warmupStartedOn = $now->toDateString();
                $this->company->save();
                $this->settings->setAttribute('warmupStartedOn', $now->toDateString());
            }

            return;
        }

        if ($this->base->warmupEnabled && empty($this->base->warmupStartedOn) && $this->base->exists) {
            $this->base->warmupStartedOn = $now->toDateString();
            $this->base->save();
        }
    }

    /**
     * Note a reply check of this mailbox (the automatic check, every minute, or "Check for replies"): a
     * company's on its row, the main one's in the cache (2026-12-17: the Inbox shows when
     * each mailbox was last read and why it could not be).
     */
    public function recordCheck(?string $error): void
    {
        $error = $error !== null && trim($error) !== '' ? mb_substr(trim($error), 0, 250) : null;
        $now = Carbon::now('Asia/Manila');

        try {
            if ($this->company) {
                $this->company->forceFill(['lastFetchAt' => $now, 'lastFetchError' => $error])->save();

                return;
            }

            Cache::put($this->checkKey(), ['at' => $now->format('Y-m-d H:i:s'), 'error' => $error], 60 * 60 * 24 * 14);
        } catch (\Throwable $e) {
            // the check itself worked; only its note is lost
        }
    }

    /** The last reply check: ['at' => ?Carbon, 'error' => ?string]. */
    public function lastCheck(): array
    {
        if ($this->company) {
            return [
                'at' => $this->company->lastFetchAt ? Carbon::parse($this->company->lastFetchAt)->timezone('Asia/Manila') : null,
                'error' => $this->company->lastFetchError ?: null,
            ];
        }

        try {
            $seen = Cache::get($this->checkKey());
        } catch (\Throwable $e) {
            $seen = null;
        }

        return [
            'at' => is_array($seen) && !empty($seen['at']) ? Carbon::parse($seen['at'], 'Asia/Manila') : null,
            'error' => is_array($seen) ? ($seen['error'] ?? null) : null,
        ];
    }

    protected function checkKey(): string
    {
        return 'outreach-imap-check:' . (int) $this->base->usersId . ':' . $this->key;
    }

    /** For the pages: no secrets. */
    public function present(): array
    {
        $settings = $this->settings;
        $check = $this->lastCheck();

        return [
            'key' => $this->key,
            'companyId' => $this->companyId(),
            'name' => $this->company ? (string) $this->company->name : 'Main mailbox',
            'color' => $this->company ? $this->company->badgeColor() : '#74788d',
            'address' => $this->address(),
            'label' => $this->label(),
            'smtp' => $this->smtpReady(),
            'imap' => $this->imapReady(),
            // its last reply check: when, and what went wrong (a refused sign-in, ...)
            'checkedAt' => $check['at'] ? $check['at']->format('M j, g:i A') : null,
            'checkError' => $check['error'],
            'cap' => $this->cap(),
            'fullCap' => min((int) $settings->dailySendCap, OutreachSetting::MAX_DAILY_SEND_CAP),
            'slowStart' => (bool) $settings->warmupEnabled,
            'slowStartDay' => $settings->slowStartDay(),
            'slowStartFullDay' => $settings->slowStartFullDay(),
            'slowStartBegun' => !empty($settings->warmupStartedOn),
        ];
    }
}
