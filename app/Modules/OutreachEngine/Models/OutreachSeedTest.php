<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * One spam check: an email sent to the owner's own test inboxes, and where each copy
 * landed (Inbox, Spam, or not arrived). The check only reads - see SeedCheckService.
 * mailbox: the mailbox it was sent from ('main' or 'c{companyId}'; null = main, before
 * 2026-12-24); auto: Sender health started it by itself (Services\Health\InboxTests).
 *
 * results is a JSON list, one entry per test inbox:
 *   ['email' => ..., 'messageId' => ..., 'result' => 'waiting'|'inbox'|'spam'|'missing'|'error',
 *    'detail' => ?string, 'checkedAt' => ?string]
 */
class OutreachSeedTest extends BaseModel
{
    protected $table = 'outreach_seed_tests';

    const STATUS_CHECKING = 'checking';
    const STATUS_DONE = 'done';
    const STATUS_FAILED = 'failed';

    const RESULT_WAITING = 'waiting';
    const RESULT_INBOX = 'inbox';
    const RESULT_SPAM = 'spam';
    const RESULT_MISSING = 'missing';
    const RESULT_ERROR = 'error';

    protected $fillable = [
        'usersId',
        'mailbox',
        'auto',
        'templateId',
        'subject',
        'status',
        'results',
        'error',
        'sentAt',
        'finishedAt',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'auto' => 'boolean',
        'templateId' => 'integer',
        'results' => 'array',
        'sentAt' => 'datetime:Y-m-d H:i:s',
        'finishedAt' => 'datetime:Y-m-d H:i:s',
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

    /**
     * Browser-safe summary: no passwords ever live here, but keep the shape explicit.
     */
    public function present(): array
    {
        $results = is_array($this->results) ? $this->results : [];

        return [
            'id' => (int) $this->id,
            'status' => (string) $this->status,
            'subject' => (string) $this->subject,
            'error' => $this->error,
            'sentAt' => $this->sentAt ? $this->sentAt->format('Y-m-d H:i') : null,
            'results' => array_map(function ($row) {
                return [
                    'email' => (string) ($row['email'] ?? ''),
                    'result' => (string) ($row['result'] ?? self::RESULT_WAITING),
                    'detail' => $row['detail'] ?? null,
                ];
            }, $results),
            'inbox' => count(array_filter($results, fn ($r) => ($r['result'] ?? '') === self::RESULT_INBOX)),
            'total' => count($results),
        ];
    }
}
