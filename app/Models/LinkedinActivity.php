<?php

namespace App\Models;

/**
 * One thing the LinkedIn module did or saw. The reports are counts of these
 * per day, so every step writes exactly one row (see LinkedinActivity::log).
 */
class LinkedinActivity extends BaseModel
{
    protected $table = 'linkedin_activity';

    public const TYPES = [
        'search' => 'Search page read',
        'invite_sent' => 'Connect request sent',
        'invite_accepted' => 'Connect request accepted',
        'invite_withdrawn' => 'Connect request withdrawn',
        'message_sent' => 'Message sent',
        'followup_sent' => 'Follow-up sent',
        'reply_received' => 'Reply received',
        'comment_found' => 'Comment found',
        'comment_replied' => 'Comment replied to',
        'comment_dm_sent' => 'Message sent to a commenter',
        'post_commented' => 'Commented on a prospect\'s post',
        'engage_reply_found' => 'Reply to your comment found',
        'engage_replied' => 'Answered a reply to your comment',
        'profile_viewed' => 'Viewed a profile (LinkedIn flow)',
        'profile_followed' => 'Followed someone (LinkedIn flow)',
        'post_liked' => 'Liked a post (LinkedIn flow)',
        'post_published' => 'Post published',
        'post_failed' => 'Post failed',
        'paused' => 'Paused',
        'error' => 'Error',
    ];

    public const ICONS = [
        'search' => 'bx-search', 'invite_sent' => 'bx-user-plus', 'invite_accepted' => 'bx-user-check', 'invite_withdrawn' => 'bx-user-minus',
        'message_sent' => 'bx-message-square-dots', 'followup_sent' => 'bx-message-square-add', 'reply_received' => 'bx-message-rounded-check',
        'comment_found' => 'bx-comment', 'comment_replied' => 'bx-comment-check', 'comment_dm_sent' => 'bx-send', 'post_commented' => 'bx-conversation',
        'engage_reply_found' => 'bx-message-rounded-dots', 'engage_replied' => 'bx-message-rounded-check',
        'profile_viewed' => 'bx-show', 'profile_followed' => 'bx-user-voice', 'post_liked' => 'bx-like',
        'post_published' => 'bx-news', 'post_failed' => 'bx-error', 'paused' => 'bx-pause-circle', 'error' => 'bx-error-circle',
    ];

    protected $fillable = ['usersId', 'type', 'campaignId', 'prospectId', 'postId', 'commentId', 'summary', 'meta', 'occurredAt', 'delete_status'];

    protected $casts = [
        'meta' => 'array',
        'occurredAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function log(int $userId, string $type, string $summary, array $links = [], ?array $meta = null): self
    {
        return static::create(array_merge([
            'usersId' => $userId,
            'type' => $type,
            'summary' => mb_substr($summary, 0, 255),
            'meta' => $meta,
            'occurredAt' => LinkedinSetting::now(),
            'delete_status' => 'active',
        ], array_intersect_key($links, array_flip(['campaignId', 'prospectId', 'postId', 'commentId']))));
    }

    /** How many of these types happened since a moment. */
    public static function countSince(int $userId, array $types, \DateTimeInterface $since): int
    {
        return static::active()->forUser($userId)->whereIn('type', $types)->where('occurredAt', '>=', $since)->count();
    }
}
