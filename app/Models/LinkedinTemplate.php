<?php

namespace App\Models;

/**
 * A saved message with merge fields ({first_name}, {company|your team}, ...)
 * and optional variations ({Hi|Hello}). See App\Services\Linkedin\LinkedinMerge.
 */
class LinkedinTemplate extends BaseModel
{
    protected $table = 'linkedin_templates';

    public const KINDS = [
        'invite_note' => 'Connect note',
        'message' => 'Message',
        'comment_reply' => 'Comment reply',
        'post_comment' => 'Comment on their post',
    ];

    /** Longest text LinkedIn takes for each kind. */
    public const MAX_LENGTH = [
        'invite_note' => 300,
        'message' => 8000,
        'comment_reply' => 1250,
        'post_comment' => 1250,
    ];

    protected $fillable = ['usersId', 'name', 'kind', 'body', 'delete_status'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeKind($query, string $kind)
    {
        return $query->where('kind', $kind);
    }
}
