<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
use App\Modules\SeoManager\Services\Desktop\Schedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * SEO Manager > Settings, one row per admin: the Google service account (encrypted), the
 * Claude key (encrypted) and model, the Ubersuggest connection (encrypted), the extension key
 * (only its sha256 is kept) and the checks' settings. Secrets are in $hidden and never sent to the browser.
 */
class SeoSetting extends BaseModel
{
    protected $table = 'seo_settings';

    const MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2', 'claude-haiku-5-5'];
    const DEFAULT_MODEL = 'claude-opus-5-5';
    const EFFORTS = ['low', 'medium', 'high'];

    protected $fillable = [
        'usersId', 'googleEmail', 'aiModel', 'aiEffort', 'extTokenHint', 'extSeenAt', 'extVersion',
        'extJobsOn', 'dailyAnalyze', 'crawlLimit', 'autoResearch', 'researchDays', 'delete_status',
        'appTokenHint', 'appPairedAt', 'appSeenAt', 'appVersion', 'appMachine', 'appSites', 'autoFix', 'fixDays', 'fixTime', 'fixRequestedAt',
        'fixWhenReady', 'readyNew', 'autoAnalyze', 'analyzeDays', 'analyzeTime', 'lastAutoAnalyzeAt', 'growth', 'autoApprove',
    ];

    protected $hidden = ['googleCredentials', 'aiKey', 'extTokenHash', 'psiKey', 'ubAuth', 'appTokenHash'];

    /** The desktop app fixes on Tuesday and Friday at 10:00, DS AXIS analyzes on Monday and Thursday at 6:00, unless Settings say otherwise. */
    const FIX_DAYS = [2, 5];
    const FIX_TIME = '10:00';
    const ANALYZE_DAYS = [1, 4];
    const ANALYZE_TIME = '06:00';

    /**
     * Content growth (Services\Growth), once a week: on, the weekday (1 = Monday) and time (Manila), the good
     * keywords to collect, the articles to write, the least searches a month and the most SEO difficulty a
     * keyword may have, the Ubersuggest searches and research rounds one week may spend.
     */
    const GROWTH = ['on' => true, 'day' => 1, 'time' => '07:00', 'keywords' => 30, 'articles' => 2, 'answers' => 3, 'minVolume' => 50, 'maxSd' => 40, 'lookups' => 12, 'rounds' => 4, 'refits' => 10];

    protected $casts = [
        'extSeenAt' => 'datetime',
        'ubConnectedAt' => 'datetime',
        'extJobsOn' => 'boolean',
        'dailyAnalyze' => 'boolean',
        'crawlLimit' => 'integer',
        'autoResearch' => 'boolean',
        'researchDays' => 'integer',
        'appPairedAt' => 'datetime',
        'appSeenAt' => 'datetime',
        'appSites' => 'array',
        'autoFix' => 'boolean',
        'fixRequestedAt' => 'datetime',
        'fixWhenReady' => 'boolean',   // the app fixes a batch as soon as it is ready too (DesktopApp::readyNow, 2026-12-31)
        'readyNew' => 'boolean',
        'autoApprove' => 'boolean',   // the autopilot puts Claude's titles / descriptions on the pages DS AXIS keeps (Services\AutoApprove)
        'autoAnalyze' => 'boolean',
        'lastAutoAnalyzeAt' => 'datetime',
        'growth' => 'array',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** The content growth settings, each one known and sound. */
    public function growth(): array
    {
        $g = array_replace(self::GROWTH, array_intersect_key((array) ($this->growth ?? []), self::GROWTH));
        $int = fn ($v, $lo, $hi, $d) => is_numeric($v) ? max($lo, min($hi, (int) $v)) : $d;

        return [
            'on' => (bool) $g['on'], 'day' => $int($g['day'], 1, 7, 1), 'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $g['time']) ? $g['time'] : '07:00',
            'keywords' => $int($g['keywords'], 5, 100, 30), 'articles' => $int($g['articles'], 0, 10, 2), 'answers' => $int($g['answers'], 0, 10, 3), 'minVolume' => $int($g['minVolume'], 0, 100000, 50),
            'maxSd' => $int($g['maxSd'], 1, 100, 40), 'lookups' => $int($g['lookups'], 1, 60, 12), 'rounds' => $int($g['rounds'], 1, 8, 4),
            'refits' => $int($g['refits'], 0, 50, 10),   // anee.io's posts rewritten a day to lead to anee.io (Growth\AneeRefit)
        ];
    }

    public static function for(int $userId): self
    {
        return static::active()->forUser($userId)->first()
            ?? static::create(['usersId' => $userId, 'aiEffort' => 'medium', 'extJobsOn' => true, 'dailyAnalyze' => true, 'crawlLimit' => 30, 'autoResearch' => true, 'researchDays' => 7, 'readyNew' => true, 'delete_status' => 'active'])->refresh();   // refresh: the columns' own defaults (autoApprove, …) read back
    }

    // ---- Google service account ----

    /** The service account JSON as an array, or null (none saved, or it no longer decrypts). */
    public function google(): ?array
    {
        $raw = self::open($this->attributes['googleCredentials'] ?? null);
        $j = $raw ? json_decode($raw, true) : null;

        return is_array($j) && !empty($j['client_email']) && !empty($j['private_key']) ? $j : null;
    }

    public function setGoogle(?array $json): void
    {
        $this->attributes['googleCredentials'] = $json ? Crypt::encryptString(json_encode($json, JSON_UNESCAPED_SLASHES)) : null;
        $this->googleEmail = $json['client_email'] ?? null;
    }

    // ---- Claude ----

    public function aiKey(): ?string
    {
        return self::open($this->attributes['aiKey'] ?? null);
    }

    public function setAiKey(?string $key): void
    {
        $key = trim((string) $key);
        $this->attributes['aiKey'] = $key !== '' ? Crypt::encryptString($key) : null;
    }

    public function model(): string
    {
        return in_array($this->aiModel, self::MODELS, true) ? $this->aiModel : self::DEFAULT_MODEL;
    }

    public function effort(): string
    {
        return in_array($this->aiEffort, self::EFFORTS, true) ? $this->aiEffort : 'medium';
    }

    // ---- PageSpeed Insights ----

    public function psiKey(): ?string
    {
        return self::open($this->attributes['psiKey'] ?? null);
    }

    public function setPsiKey(?string $key): void
    {
        $key = trim((string) $key);
        $this->attributes['psiKey'] = $key !== '' ? Crypt::encryptString($key) : null;
    }

    // ---- Ubersuggest (Services\UbConnect) ----

    /** The connection: clientId, accessToken, refreshToken, expiresAt; null when there is none. */
    public function ub(): ?array
    {
        $a = json_decode((string) self::open($this->attributes['ubAuth'] ?? null), true);

        return is_array($a) && !empty($a['accessToken']) && !empty($a['clientId']) ? $a : null;
    }

    public function setUb(?array $auth): void
    {
        $this->attributes['ubAuth'] = $auth ? Crypt::encryptString(json_encode($auth)) : null;
    }

    /** What the pages show about it (never the tokens). */
    public function ubStatus(): array
    {
        return [
            'connected' => $this->ub() !== null,
            'email' => $this->ubEmail,
            'since' => $this->ubConnectedAt ? $this->ubConnectedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'problem' => $this->ub() ? null : $this->ubError,
        ];
    }

    /** Days between automatic Ubersuggest research of a site (3-60, 7 when unset). */
    public function researchEvery(): int
    {
        $d = (int) ($this->researchDays ?: 7);

        return max(3, min(60, $d));
    }

    // ---- the desktop app (Services\Desktop) ----
    // These read the stored value itself: $this->fixDays would look for a relation called like the method.

    public function fixDays(): array
    {
        return Schedule::days($this->attributes['fixDays'] ?? null, self::FIX_DAYS);
    }

    public function fixTime(): string
    {
        return Schedule::time($this->attributes['fixTime'] ?? null, self::FIX_TIME);
    }

    public function analyzeDays(): array
    {
        return Schedule::days($this->attributes['analyzeDays'] ?? null, self::ANALYZE_DAYS);
    }

    public function analyzeTime(): string
    {
        return Schedule::time($this->attributes['analyzeTime'] ?? null, self::ANALYZE_TIME);
    }

    /** A new key for the app (the old one stops working). Only its sha256 is kept. */
    public function issueAppToken(): string
    {
        $token = 'seoapp_' . Str::random(40);
        $this->forceFill(['appTokenHash' => hash('sha256', $token), 'appTokenHint' => substr($token, 0, 11), 'appPairedAt' => Carbon::now()])->save();

        return $token;
    }

    public static function findByAppToken(string $token): ?self
    {
        if (!preg_match('/^seoapp_[A-Za-z0-9]{20,}$/', $token)) {
            return null;
        }

        return static::active()->where('appTokenHash', hash('sha256', $token))->first();
    }

    public function appStatus(): array
    {
        $seen = $this->appSeenAt;

        return [
            'paired' => !empty($this->attributes['appTokenHash']),
            'hint' => $this->appTokenHint ? $this->appTokenHint . '…' : null,
            'seenAt' => $seen ? $seen->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'online' => $seen && $seen->gt(Carbon::now()->subMinutes(12)),   // it asks every 5 minutes
            'version' => $this->appVersion,
            'machine' => $this->appMachine,
            'folders' => array_values(array_map('intval', (array) ($this->appSites ?: []))),
        ];
    }

    // ---- the extension key ----

    public function issueExtToken(): string
    {
        $token = 'seo_' . Str::random(40);
        $this->forceFill([
            'extTokenHash' => hash('sha256', $token),
            'extTokenHint' => substr($token, 0, 8),
        ])->save();

        return $token;
    }

    public static function findByExtToken(string $token): ?self
    {
        if (!preg_match('/^seo_[A-Za-z0-9]{20,}$/', $token)) {
            return null;
        }

        return static::active()->where('extTokenHash', hash('sha256', $token))->first();
    }

    public function extPaired(): bool
    {
        return !empty($this->attributes['extTokenHash']);
    }

    public function extStatus(): array
    {
        $seen = $this->extSeenAt;

        return [
            'paired' => $this->extPaired(),
            'hint' => $this->extTokenHint ? $this->extTokenHint . '…' : null,
            'seenAt' => $seen ? $seen->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'online' => $seen && $seen->gt(Carbon::now()->subMinutes(3)),
            'version' => $this->extVersion,
        ];
    }

    private static function open($value): ?string
    {
        if (empty($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
