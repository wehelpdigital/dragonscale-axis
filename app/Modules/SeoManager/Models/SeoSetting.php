<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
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
    ];

    protected $hidden = ['googleCredentials', 'aiKey', 'extTokenHash', 'psiKey', 'ubAuth'];

    protected $casts = [
        'extSeenAt' => 'datetime',
        'ubConnectedAt' => 'datetime',
        'extJobsOn' => 'boolean',
        'dailyAnalyze' => 'boolean',
        'crawlLimit' => 'integer',
        'autoResearch' => 'boolean',
        'researchDays' => 'integer',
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

    public static function for(int $userId): self
    {
        return static::active()->forUser($userId)->first()
            ?? static::create(['usersId' => $userId, 'aiEffort' => 'medium', 'extJobsOn' => true, 'dailyAnalyze' => true, 'crawlLimit' => 30, 'autoResearch' => true, 'researchDays' => 7, 'delete_status' => 'active']);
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
