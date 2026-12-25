<?php

namespace App\Models;

/** Facebook > Marketplace manager: one Marketplace chat with a buyer, and where it is in its reply flow. */
class FbmThread extends BaseModel
{
    protected $table = 'fbm_threads';

    public const STATUSES = ['open' => 'Open', 'needs_you' => 'Needs you', 'closed' => 'Closed', 'ignored' => 'Ignored'];

    protected $fillable = ['usersId', 'threadKey', 'threadUrl', 'buyerName', 'role', 'listingId', 'listingTitle', 'snippet', 'lastMessageAt',
        'unread', 'needsRead', 'readAt', 'stepAt', 'readTries', 'status', 'handoffReason', 'label', 'flowId', 'runStatus', 'stepId',
        'stepSince', 'nextAt', 'tries', 'outcome', 'context', 'trail', 'delete_status',
        // there before the manager (2026-12-23): read quietly once; the buyer's last message may wait for an answer
        'importedAt', 'importRead', 'unanswered',
        // 2026-12-24: whose the chat's last message is (them / me), and a buyer's new message not opened here yet (Inbox > Unread)
        'lastFrom', 'unseen',
        // 2026-12-24: in the Inbox since (a flow's "Show in my inbox", a hand-over, you answering); the buyer's profile and what it shows
        'shownAt', 'buyerProfileUrl', 'buyerFbId', 'buyerInfo', 'buyerInfoAt', 'buyerTries', 'buyerStepAt',
        // 2026-12-25: archived (not followed any more: out of the Inbox, never read again or answered), or null
        'archivedAt'];

    protected $casts = [
        'usersId' => 'integer',
        'listingId' => 'integer',
        'flowId' => 'integer',
        'unread' => 'boolean',
        'unseen' => 'boolean',
        'needsRead' => 'boolean',
        'readTries' => 'integer',
        'tries' => 'integer',
        'lastMessageAt' => 'datetime',
        'readAt' => 'datetime',
        'stepAt' => 'datetime',
        'stepSince' => 'datetime',
        'nextAt' => 'datetime',
        'context' => 'array',
        'trail' => 'array',
        'importedAt' => 'datetime',
        'importRead' => 'boolean',
        'unanswered' => 'boolean',
        'shownAt' => 'datetime',
        'buyerInfo' => 'array',
        'buyerInfoAt' => 'datetime',
        'buyerTries' => 'integer',
        'buyerStepAt' => 'datetime',
        'archivedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function listing()
    {
        return $this->belongsTo(FbmListing::class, 'listingId');
    }

    public function messages()
    {
        return $this->hasMany(FbmMessage::class, 'threadId');
    }

    /** Adds a line to the chat's flow timeline (the last 60 are kept). */
    public function note(string $text, ?string $stepId = null): void
    {
        $trail = (array) ($this->trail ?? []);
        $trail[] = ['at' => now()->format('Y-m-d H:i:s'), 'step' => $stepId, 'text' => mb_substr($text, 0, 300)];
        $this->trail = array_slice($trail, -60);
    }

    public function firstName(): string
    {
        $n = trim((string) $this->buyerName);

        return $n !== '' ? (preg_split('/\s+/', $n)[0] ?? $n) : '';
    }
}
