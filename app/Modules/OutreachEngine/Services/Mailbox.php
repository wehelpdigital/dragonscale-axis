<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Carbon\Carbon;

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

    public function cap(): int
    {
        return $this->settings->effectiveDailyCap();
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

    /** For the pages: no secrets. */
    public function present(): array
    {
        $settings = $this->settings;

        return [
            'key' => $this->key,
            'companyId' => $this->companyId(),
            'name' => $this->company ? (string) $this->company->name : 'Main mailbox',
            'color' => $this->company ? $this->company->badgeColor() : '#74788d',
            'address' => $this->address(),
            'label' => $this->label(),
            'smtp' => $this->smtpReady(),
            'imap' => $this->imapReady(),
            'cap' => $this->cap(),
            'fullCap' => min((int) $settings->dailySendCap, OutreachSetting::MAX_DAILY_SEND_CAP),
            'slowStart' => (bool) $settings->warmupEnabled,
            'slowStartDay' => $settings->slowStartDay(),
            'slowStartFullDay' => $settings->slowStartFullDay(),
            'slowStartBegun' => !empty($settings->warmupStartedOn),
        ];
    }
}
