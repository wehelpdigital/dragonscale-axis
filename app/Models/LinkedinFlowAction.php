<?php

namespace App\Models;

/**
 * One LinkedIn step a flow wants done for one person (view their profile, follow, like or
 * comment on their post, connect, message, AI reply, reply to their comment on my post):
 * approval (waits for the admin) | ready (waits for its time and the limits) | leased (handed
 * to the extension, or to Engage / Comments) | done | unknown (LinkedIn's answer was lost:
 * most likely done, never sent again) | skipped | failed | cancelled.
 * visitKey is unique: one row per visit of a step, so nothing is ever made (or sent) twice.
 */
class LinkedinFlowAction extends BaseModel
{
    protected $table = 'linkedin_flow_actions';

    /** Steps that change something on LinkedIn: never repeated once handed out. */
    public const WRITES = ['view_profile', 'follow', 'like_post', 'comment_post', 'connect', 'withdraw', 'message', 'ai_reply', 'reply_comment'];

    /** Finished one way or another. */
    public const SETTLED = ['done', 'unknown', 'skipped', 'failed', 'cancelled'];

    public const KINDS = [
        'view_profile' => 'View their profile',
        'follow' => 'Follow them',
        'find_post' => 'Look for their recent post',
        'like_post' => 'Like their post',
        'comment_post' => 'Comment on their post',
        'connect' => 'Connect request',
        'withdraw' => 'Withdraw the connect request',
        'message' => 'Message',
        'ai_reply' => 'AI reply',
        'reply_comment' => 'Reply to their comment',
    ];

    protected $fillable = [
        'usersId', 'flowId', 'runId', 'nodeId', 'visitKey', 'kind', 'status', 'text', 'aiWritten', 'reason', 'activityUrn',
        'engagementId', 'commentId', 'taskId', 'dueAt', 'leasedAt', 'approvedAt', 'doneAt', 'attempts', 'lastError', 'note', 'delete_status',
    ];

    protected $casts = [
        'aiWritten' => 'boolean',
        'dueAt' => 'datetime',
        'leasedAt' => 'datetime',
        'approvedAt' => 'datetime',
        'doneAt' => 'datetime',
        'attempts' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function isSettled(): bool
    {
        return in_array($this->status, self::SETTLED, true);
    }

    public function isWrite(): bool
    {
        return in_array($this->kind, self::WRITES, true);
    }
}
