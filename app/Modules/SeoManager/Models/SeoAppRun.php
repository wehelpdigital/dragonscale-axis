<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One run of the "DS AXIS Desktop" app on the admin's computer (Services\Desktop\DesktopApp): it
 * fixed what was ready in the action plan with the local Claude, pushed the sites' code, and wrote
 * what it did. stats: {texts, fixed, notPossible, failed, held, person, pushed}; log: its lines.
 */
class SeoAppRun extends BaseModel
{
    protected $table = 'seo_app_runs';

    const RUNNING = 'running';
    const DONE = 'done';
    const FAILED = 'failed';
    const STOPPED = 'stopped';

    const STATS = ['texts' => 0, 'pages' => 0, 'fixed' => 0, 'notPossible' => 0, 'failed' => 0, 'held' => 0, 'person' => 0, 'pushed' => 0];

    protected $fillable = [
        'usersId', 'trigger', 'status', 'machine', 'appVersion', 'startedAt', 'beatAt', 'finishedAt', 'stats', 'log', 'error', 'delete_status',
    ];

    protected $casts = [
        'stats' => 'array',
        'startedAt' => 'datetime',
        'beatAt' => 'datetime',
        'finishedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** One more of a kind: fixed, texts, pushed... */
    public function count(string $key, int $n = 1): void
    {
        $s = ($this->stats ?: []) + self::STATS;
        $s[$key] = (int) ($s[$key] ?? 0) + $n;
        $this->stats = $s;
        $this->save();
    }

    /** Lines the app sent, kept to the last 200 KB. */
    public function addLines(array $lines): void
    {
        $lines = array_values(array_filter(array_map(fn ($l) => mb_substr(trim((string) $l), 0, 2000), $lines), fn ($l) => $l !== ''));
        if (!$lines) {
            return;
        }
        $log = ltrim((string) $this->log . "\n" . implode("\n", $lines), "\n");
        if (strlen($log) > 200000) {
            $log = '…' . mb_strcut($log, strlen($log) - 199000);   // never through the middle of a letter
        }
        $this->log = $log;
    }

    public function toBrief(bool $withLog = false): array
    {
        $fmt = fn ($d) => $d ? $d->timezone('Asia/Manila')->format('Y-m-d H:i') : null;

        return [
            'id' => $this->id,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'machine' => $this->machine,
            'version' => $this->appVersion,
            'startedAt' => $fmt($this->startedAt),
            'finishedAt' => $fmt($this->finishedAt),
            'minutes' => $this->startedAt ? (int) round((($this->finishedAt ?: $this->beatAt ?: $this->startedAt)->getTimestamp() - $this->startedAt->getTimestamp()) / 60) : 0,
            'stats' => ($this->stats ?: []) + self::STATS,
            'error' => $this->error,
        ] + ($withLog ? ['log' => (string) $this->log] : []);
    }
}
