<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * One admin's LinkedIn module settings: the Chrome extension's key, the safety
 * limits and active hours, and the AI provider. Secrets (AI key; the li*
 * client secret and access token of the posting removed on 2026-12-02) are
 * encrypted with APP_KEY and hidden from arrays; the extension key itself is
 * never stored, only its sha256.
 */
class LinkedinSetting extends BaseModel
{
    protected $table = 'linkedin_settings';

    public const TZ = 'Asia/Manila';

    public const AI_PROVIDERS = ['claude' => 'Claude (Anthropic)', 'openai' => 'GPT (OpenAI)', 'gemini' => 'Gemini (Google)'];

    public const AI_DEFAULT_MODELS = ['claude' => 'claude-sonnet-5-5', 'openai' => 'gpt-4o-mini', 'gemini' => 'gemini-2.5-flash'];

    /** Whether Engage comments bring in, lightly, how the admin's work helps (engageMention). */
    public const ENGAGE_MENTIONS = [
        'always' => 'In every comment',
        'fits' => 'Only when the post is about something I help with',
        'off' => 'Never',
    ];

    public const AGENT_STATES = [
        'unknown' => 'Not connected yet',
        'ok' => 'Working',
        'logged_out' => 'LinkedIn is signed out in Chrome',
        'challenge' => 'LinkedIn asked for a security check',
        'error' => 'Last step failed',
    ];

    /** Limits a value may be set to on the Settings page: [min, max]. */
    public const LIMIT_RANGES = [
        'dailyInviteLimit' => [0, 40],
        'weeklyInviteLimit' => [0, 200],
        'dailyMessageLimit' => [0, 100],
        'dailyReplyLimit' => [0, 100],
        'dailySearchLimit' => [0, 40],
        'dailyWithdrawLimit' => [0, 40],
        'minDelaySeconds' => [45, 3600],
        'maxDelaySeconds' => [60, 7200],
        'withdrawAfterDays' => [0, 90],
        'connectionsCheckMinutes' => [20, 1440],
        'repliesCheckMinutes' => [20, 1440],
        'postsCheckMinutes' => [10, 1440],
        'commentLookbackDays' => [1, 60],
        'dailyCommentMin' => [0, 15],
        'dailyCommentMax' => [0, 20],
        'dailyPostChecks' => [0, 80],
        'engageMaxPostAgeDays' => [1, 30],
        'dayOffChance' => [0, 50],
    ];

    protected $fillable = [
        'usersId', 'agentTokenHash', 'agentTokenHint', 'agentLastSeenAt', 'agentVersion', 'agentState', 'agentMessage', 'agentCommentSeen',
        'meProfileId', 'mePublicId', 'meFirstName', 'meLastName', 'meHeadline', 'mePictureUrl', 'meSyncedAt',
        'outreachEnabled', 'messagesEnabled', 'commentsEnabled', 'commentsEnabledAt', 'commentsAiAll',
        'dailyInviteLimit', 'weeklyInviteLimit', 'dailyMessageLimit', 'dailyReplyLimit', 'dailySearchLimit', 'dailyWithdrawLimit',
        'minDelaySeconds', 'maxDelaySeconds', 'activeDays', 'activeFrom', 'activeTo', 'withdrawAfterDays',
        'connectionsCheckMinutes', 'repliesCheckMinutes', 'postsCheckMinutes', 'commentLookbackDays',
        'engageEnabled', 'dailyCommentMin', 'dailyCommentMax', 'dailyPostChecks', 'engageMaxPostAgeDays', 'engageApproval', 'engageLike',
        'engageInstructions', 'engageServices', 'engageMention', 'engageContacts', 'engageReplies', 'contactsStart', 'contactsSyncedAt', 'dayOffChance', 'dailyPlan',
        'nextActionAt', 'pausedUntil', 'pauseReason', 'invitesPausedUntil', 'notesBlockedUntil',
        'lastConnectionsCheckAt', 'lastRepliesCheckAt', 'lastPostsSyncAt', 'flowRepliesCheckAt',
        'myFollowers', 'myConnections', 'myStatsAt', 'myStatsTriedAt', 'myStatsNote', 'flowsConvertedAt',
        'liClientId', 'liClientSecret', 'liAccessToken', 'liTokenExpiresAt', 'liMemberId', 'liMemberName', 'liConnectedAt', 'liApiVersion',
        'aiProvider', 'aiApiKey', 'aiModel', 'aiVoice',
        'delete_status',
    ];

    protected $hidden = ['agentTokenHash', 'liClientSecret', 'liAccessToken', 'aiApiKey'];

    protected $casts = [
        'outreachEnabled' => 'boolean',
        'messagesEnabled' => 'boolean',
        'commentsEnabled' => 'boolean',
        'commentsAiAll' => 'boolean',
        'engageEnabled' => 'boolean',
        'engageLike' => 'boolean',
        'engageContacts' => 'boolean',
        'engageReplies' => 'boolean',
        'contactsSyncedAt' => 'datetime',
        'dailyPlan' => 'array',
        // what the extension saw of a comment posted by hand (LinkedinAgentController::seen)
        'agentCommentSeen' => 'array',
        'agentLastSeenAt' => 'datetime',
        'meSyncedAt' => 'datetime',
        'commentsEnabledAt' => 'datetime',
        'nextActionAt' => 'datetime',
        'pausedUntil' => 'datetime',
        'invitesPausedUntil' => 'datetime',
        'notesBlockedUntil' => 'datetime',
        'lastConnectionsCheckAt' => 'datetime',
        'lastRepliesCheckAt' => 'datetime',
        'lastPostsSyncAt' => 'datetime',
        'flowRepliesCheckAt' => 'datetime',
        'myFollowers' => 'integer',
        'myConnections' => 'integer',
        'myStatsAt' => 'datetime',
        'flowsConvertedAt' => 'datetime',
        'myStatsTriedAt' => 'datetime',
        'liTokenExpiresAt' => 'datetime',
        'liConnectedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** The admin's settings row, made with the defaults the first time. */
    public static function forAdmin(int $userId): self
    {
        $setting = static::active()->forUser($userId)->first();
        if ($setting) {
            return $setting;
        }

        return static::create(['usersId' => $userId, 'delete_status' => 'active'])->refresh();
    }

    /** "Now" in Philippine time, which every date in this module is written in. */
    public static function now(): Carbon
    {
        return Carbon::now(self::TZ);
    }

    // ------------------------------------------------------------------
    // Secrets (encrypted at rest, null when this server cannot read them)
    // ------------------------------------------------------------------

    public function setLiClientSecretAttribute($value): void
    {
        $this->attributes['liClientSecret'] = self::seal($value);
    }

    public function getLiClientSecretAttribute($value): ?string
    {
        return self::open($value);
    }

    public function setLiAccessTokenAttribute($value): void
    {
        $this->attributes['liAccessToken'] = self::seal($value);
    }

    public function getLiAccessTokenAttribute($value): ?string
    {
        return self::open($value);
    }

    public function setAiApiKeyAttribute($value): void
    {
        $this->attributes['aiApiKey'] = self::seal($value);
    }

    public function getAiApiKeyAttribute($value): ?string
    {
        return self::open($value);
    }

    private static function seal($value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;

        return ($value === null || $value === '') ? null : Crypt::encryptString((string) $value);
    }

    private static function open($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // The extension's key
    // ------------------------------------------------------------------

    /** Makes a new key, keeps only its hash, and returns it (shown once). */
    public function issueAgentToken(): string
    {
        $token = 'lia_' . Str::random(40);
        $this->forceFill([
            'agentTokenHash' => hash('sha256', $token),
            'agentTokenHint' => substr($token, -4),
        ])->save();

        return $token;
    }

    public static function findByAgentToken(string $token): ?self
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return static::active()->where('agentTokenHash', hash('sha256', $token))->first();
    }

    /** The extension asked for work in the last three minutes. */
    public function agentOnline(): bool
    {
        return $this->agentLastSeenAt !== null && $this->agentLastSeenAt->gt(self::now()->subMinutes(3));
    }

    // ------------------------------------------------------------------
    // Active hours
    // ------------------------------------------------------------------

    /** @return int[] ISO weekdays, 1 = Monday */
    public function activeDayList(): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $this->activeDays)), fn ($d) => $d >= 1 && $d <= 7)));
        sort($days);

        return $days;
    }

    private function minutesOf(string $hhmm, int $fallback): int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return $fallback;
        }

        return min(1439, ((int) $m[1]) * 60 + (int) $m[2]);
    }

    public function withinActiveHours(?Carbon $at = null): bool
    {
        $at = ($at ?? self::now())->copy()->timezone(self::TZ);
        if (! in_array((int) $at->isoWeekday(), $this->activeDayList(), true)) {
            return false;
        }
        $minute = $at->hour * 60 + $at->minute;
        $from = $this->minutesOf((string) $this->activeFrom, 510);
        $to = $this->minutesOf((string) $this->activeTo, 1080);

        return $from <= $to ? ($minute >= $from && $minute < $to) : ($minute >= $from || $minute < $to);
    }

    /** When the next active window opens (null when no day is active). */
    public function nextActiveStart(?Carbon $at = null): ?Carbon
    {
        $at = ($at ?? self::now())->copy()->timezone(self::TZ);
        $days = $this->activeDayList();
        if ($days === []) {
            return null;
        }
        $from = $this->minutesOf((string) $this->activeFrom, 510);
        for ($d = 0; $d <= 7; $d++) {
            $day = $at->copy()->startOfDay()->addDays($d);
            if (! in_array((int) $day->isoWeekday(), $days, true)) {
                continue;
            }
            $start = $day->copy()->addMinutes($from);
            if ($start->gt($at)) {
                return $start;
            }
        }

        return null;
    }

    /** "Mon–Fri", "Mon, Wed, Sat" ... */
    public function activeDaysLabel(): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $days = $this->activeDayList();
        if ($days === [1, 2, 3, 4, 5, 6, 7]) {
            return 'every day';
        }
        if (count($days) > 2 && $days === range($days[0], end($days))) {
            return $names[$days[0]] . '–' . $names[end($days)];
        }

        return implode(', ', array_map(fn ($d) => $names[$d], $days));
    }

    /** Seconds until the next active window opens (0 when inside one). */
    public function secondsUntilActive(?Carbon $at = null): int
    {
        $at = ($at ?? self::now())->copy()->timezone(self::TZ)->second(0);
        if ($this->withinActiveHours($at)) {
            return 0;
        }
        if ($this->activeDayList() === []) {
            return 86400;
        }
        $probe = $at->copy();
        for ($i = 0; $i < 8 * 24 * 4; $i++) {
            $probe->addMinutes(15);
            if ($this->withinActiveHours($probe)) {
                return max(60, $at->diffInSeconds($probe));
            }
        }

        return 86400;
    }

    // ------------------------------------------------------------------
    // AI
    // ------------------------------------------------------------------

    public function hasAi(): bool
    {
        return isset(self::AI_PROVIDERS[(string) $this->aiProvider]) && $this->aiApiKey !== null;
    }

    public function aiModelName(): string
    {
        $model = trim((string) $this->aiModel);

        return $model !== '' ? $model : (self::AI_DEFAULT_MODELS[(string) $this->aiProvider] ?? '');
    }

    /**
     * always | fits | off. Off when nothing says what the admin offers: neither
     * engageServices nor "About you and how you write" (aiVoice).
     */
    public function engageMentionMode(): string
    {
        $mode = (string) $this->engageMention;
        if (! isset(self::ENGAGE_MENTIONS[$mode]) || (trim((string) $this->engageServices) === '' && trim((string) $this->aiVoice) === '')) {
            return 'off';
        }

        return $mode;
    }

    /**
     * (2026-12-31) The comments manager: the AI writes a reply for every new comment no rule
     * answers, for the admin to approve. On unless switched off on LinkedIn > Comments.
     */
    public function aiWritesEveryReply(): bool
    {
        return LinkedinComment::managerReady() && $this->commentsAiAll !== false;
    }

    public function myName(): string
    {
        return trim(trim((string) $this->meFirstName) . ' ' . trim((string) $this->meLastName))
            ?: (string) $this->liMemberName;
    }

    /** A random pause between two write steps, from the admin's range. */
    public function randomDelay(): int
    {
        $min = max(45, (int) $this->minDelaySeconds);
        $max = max($min, (int) $this->maxDelaySeconds);

        return random_int($min, $max);
    }
}
