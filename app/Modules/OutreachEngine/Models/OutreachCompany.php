<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use App\Modules\OutreachEngine\Support\Businesses;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * One of our businesses Lead Finder emails for (John Tugare, TouristGuide.ph, ...).
 * businessKey names it in config/outreach.php 'businesses', which gives its name, website
 * and colour; a row typed in before 2026-12-17 that matched none has a NULL key until it
 * is edited.
 *
 * It sends from its own mailbox (SMTP to send, IMAP to read the replies, its own slow
 * start) or, with mailboxMode = main, from the main mailbox in Settings > SMTP / IMAP.
 * A flow picks the company it emails for (outreach_flows.companyId); searches (batches)
 * are tagged with one or more companies, by its auto-tag rule or by hand.
 *
 * Passwords are encrypted with the app key, in $hidden, and never sent to the browser.
 */
class OutreachCompany extends BaseModel
{
    protected $table = 'outreach_companies';

    const MAILBOX_OWN = 'own';
    const MAILBOX_MAIN = 'main';

    const TAG_ALL = 'all';
    const TAG_WORDS = 'words';
    const TAG_OFF = 'off';

    /** Colours offered for a company's badge (all readable with white text). */
    const COLORS = ['#556ee6', '#34c38f', '#f46a6a', '#7c5cdb', '#e83e8c', '#0f9d8a', '#d9822b', '#343a40'];

    protected $fillable = [
        'usersId', 'businessKey', 'name', 'website', 'color', 'autoTag', 'autoTagWords', 'mailboxMode',
        'fromName', 'fromEmail',
        'smtpHost', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption',
        'imapHost', 'imapPort', 'imapUsername', 'imapPassword', 'imapEncryption', 'imapFolder',
        'dailySendCap', 'warmupEnabled', 'warmupStartCap', 'warmupIncrementPerDay', 'warmupStartedOn',
        'signature', 'smtpTestStatus', 'smtpTestError', 'smtpTestedAt', 'imapTestStatus', 'imapTestError', 'imapTestedAt',
        'lastFetchAt', 'lastFetchError', 'sortOrder', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'smtpPort' => 'integer',
        'imapPort' => 'integer',
        'dailySendCap' => 'integer',
        'warmupEnabled' => 'boolean',
        'warmupStartCap' => 'integer',
        'warmupIncrementPerDay' => 'integer',
        'warmupStartedOn' => 'date',
        'sortOrder' => 'integer',
        'smtpTestedAt' => 'datetime:Y-m-d H:i:s',
        'imapTestedAt' => 'datetime:Y-m-d H:i:s',
        'lastFetchAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = ['smtpPassword', 'imapPassword'];

    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('outreach_companies');
            } catch (\Throwable $e) {
                self::$tableExists = false;
            }
        }

        return self::$tableExists;
    }

    // ==================== SCOPES ====================

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sortOrder')->orderBy('name')->orderBy('id');
    }

    // ==================== BUSINESS ====================

    public function business(): ?array
    {
        return Businesses::get($this->businessKey);
    }

    /** Take the name, website and colour from its business. True when one of them changed. */
    public function followBusiness(): bool
    {
        $business = $this->business();

        if (!$business) {
            return false;
        }

        $this->name = $business['name'];
        $this->website = $business['website'];
        $this->color = $business['color'];

        return $this->isDirty(['name', 'website', 'color']);
    }

    // ==================== SECRETS ====================

    public function setSmtpPasswordAttribute($value)
    {
        $this->attributes['smtpPassword'] = !empty($value) ? Crypt::encryptString($value) : null;
    }

    public function getSmtpPasswordAttribute($value)
    {
        return $this->decryptOrNull($value);
    }

    public function setImapPasswordAttribute($value)
    {
        $this->attributes['imapPassword'] = !empty($value) ? Crypt::encryptString($value) : null;
    }

    public function getImapPasswordAttribute($value)
    {
        return $this->decryptOrNull($value);
    }

    protected function decryptOrNull($value)
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Exception $e) {
            return null;
        }
    }

    /** The stored (encrypted) value of a password column, for copying into a mailbox view. */
    public function rawSecret(string $column): ?string
    {
        return $this->attributes[$column] ?? null;
    }

    // ==================== MAILBOX ====================

    public function usesMainMailbox(): bool
    {
        return $this->mailboxMode === self::MAILBOX_MAIN;
    }

    /** 'main', or 'c{id}' for a company with its own mailbox. Emails and replies are counted per key. */
    public function mailboxKey(): string
    {
        return $this->usesMainMailbox() || !$this->id ? 'main' : 'c' . $this->id;
    }

    public function smtpConfigured(): bool
    {
        return !empty($this->smtpHost) && !empty($this->smtpPort) && !empty($this->smtpUsername)
            && !empty($this->smtpPassword) && !empty($this->fromEmail);
    }

    public function imapConfigured(): bool
    {
        return !empty($this->imapHost) && !empty($this->imapPort) && !empty($this->imapUsername) && !empty($this->imapPassword);
    }

    /** Today's ceiling for its own mailbox: the slow start, never over its daily limit or the hard 50. */
    public function effectiveDailyCap(): int
    {
        $cap = (int) $this->dailySendCap;

        if ($this->warmupEnabled) {
            $cap = min($cap, (int) $this->warmupStartCap + (int) $this->warmupIncrementPerDay * ($this->slowStartDay() - 1));
        }

        return max(1, min($cap, OutreachSetting::MAX_DAILY_SEND_CAP));
    }

    public function slowStartDay(): int
    {
        if (empty($this->warmupStartedOn)) {
            return 1;
        }

        $start = Carbon::parse($this->warmupStartedOn)->startOfDay();

        return 1 + max(0, (int) $start->diffInDays(Carbon::now('Asia/Manila')->startOfDay(), false));
    }

    public function slowStartFullDay(): int
    {
        $gap = min((int) $this->dailySendCap, OutreachSetting::MAX_DAILY_SEND_CAP) - (int) $this->warmupStartCap;

        if (!$this->warmupEnabled || $gap <= 0 || (int) $this->warmupIncrementPerDay <= 0) {
            return 1;
        }

        return 1 + (int) ceil($gap / (int) $this->warmupIncrementPerDay);
    }

    // ==================== AUTO-TAG ====================

    /** @return string[] the auto-tag words, lower case */
    public function tagWords(): array
    {
        $words = [];

        foreach (preg_split('/[\r\n,;]+/', (string) $this->autoTagWords) as $word) {
            $word = mb_strtolower(trim($word));
            if ($word !== '' && mb_strlen($word) <= 60) {
                $words[$word] = true;
            }
        }

        return array_slice(array_keys($words), 0, 100);
    }

    /** Does a new search with this business type and name belong to this company? */
    public function matchesSearch(string $businessType, string $name = ''): bool
    {
        if ($this->autoTag === self::TAG_ALL) {
            return true;
        }

        if ($this->autoTag !== self::TAG_WORDS) {
            return false;
        }

        $haystack = ' ' . mb_strtolower(preg_replace('/[^\pL\pN]+/u', ' ', $businessType . ' ' . $name)) . ' ';

        foreach ($this->tagWords() as $word) {
            $needle = trim(preg_replace('/[^\pL\pN]+/u', ' ', $word));

            if ($needle === '') {
                continue;
            }

            // whole words, and a plural "s" (resort -> resorts)
            if (preg_match('/\s' . preg_quote($needle, '/') . '(s|es)?\s/u', $haystack)) {
                return true;
            }
        }

        return false;
    }

    public function tagRuleText(): string
    {
        if ($this->autoTag === self::TAG_ALL) {
            return 'Every new search';
        }

        if ($this->autoTag === self::TAG_WORDS && $this->tagWords()) {
            return 'Searches for: ' . implode(', ', array_slice($this->tagWords(), 0, 8)) . (count($this->tagWords()) > 8 ? ', ...' : '');
        }

        return 'Only when you tag them';
    }

    public function badgeColor(): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', (string) $this->color) ? (string) $this->color : self::COLORS[((int) $this->id) % count(self::COLORS)];
    }
}
