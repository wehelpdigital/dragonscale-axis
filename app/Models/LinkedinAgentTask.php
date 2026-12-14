<?php

namespace App\Models;

/**
 * One step handed to the Chrome extension. It is "leased" until the
 * extension reports back; a lease nobody reports within LEASE_MINUTES
 * expires and its prospect or comment is free again.
 */
class LinkedinAgentTask extends BaseModel
{
    protected $table = 'linkedin_agent_tasks';

    public const LEASE_MINUTES = 8;

    /** Steps that change something on LinkedIn (paced with the admin's delay). */
    public const WRITE_TYPES = ['invite', 'message', 'reply_comment', 'withdraw', 'comment_post', 'engage_reply', 'view_profile', 'follow', 'like_post'];

    public const TYPES = [
        'whoami' => 'Read my profile',
        'search' => 'Read a search page',
        'invite' => 'Send a connect request',
        'check_connections' => 'Check new connections',
        'message' => 'Send a message',
        'check_replies' => 'Check for replies',
        'withdraw' => 'Withdraw a connect request',
        'sync_posts' => 'Read my recent posts',
        'fetch_comments' => 'Read a post\'s comments',
        'reply_comment' => 'Reply to a comment',
        'fetch_profile_posts' => 'Read a person\'s recent posts',
        'comment_post' => 'Comment on a person\'s post',
        'read_contacts' => 'Read my connections',
        'read_feed' => 'Read my LinkedIn feed',
        'engage_replies' => 'Look for replies to my comment',
        'engage_reply' => 'Answer a reply to my comment',
        // extension 1.8.0 (LinkedIn flows, Page growth)
        'view_profile' => 'View a person\'s profile',
        'follow' => 'Follow a person',
        'like_post' => 'Like a person\'s post',
        'read_my_stats' => 'Read my followers and connections',
    ];

    protected $fillable = ['usersId', 'type', 'subjectType', 'subjectId', 'payload', 'status', 'leasedAt', 'finishedAt', 'result', 'errorCode', 'error', 'delete_status'];

    protected $casts = [
        'payload' => 'array',
        'result' => 'array',
        'leasedAt' => 'datetime',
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

    public function isWrite(): bool
    {
        return in_array($this->type, self::WRITE_TYPES, true);
    }
}
