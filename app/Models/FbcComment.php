<?php

namespace App\Models;

/**
 * Facebook > Comments manager: one comment on one of the admin's posts (read from Facebook's
 * professional dashboard by the Sharer extension), its post, the AI's reply and how it went.
 */
class FbcComment extends BaseModel
{
    protected $table = 'fbc_comments';

    /** What each status is called on the page. */
    public const STATUSES = [
        'new' => 'Found',
        'context' => 'Reading its post',
        'drafting' => 'The AI is writing',
        'review' => 'To approve',
        'queued' => 'Approved, waits for its time',
        'replying' => 'Being written on Facebook',
        'done' => 'Replied',
        'answered' => 'You had answered on Facebook',
        'skipped' => 'Skipped',
        'unsure' => 'Check Facebook',
        'failed' => 'Could not reply',
    ];

    /** The page's tabs: which statuses each shows. */
    public const TABS = [
        'review' => ['new', 'context', 'drafting', 'review'],
        'queued' => ['queued', 'replying', 'unsure', 'failed'],
        'done' => ['done', 'answered'],
        'skipped' => ['skipped'],
    ];

    protected $fillable = ['usersId', 'commentKey', 'fbCommentId', 'commentUrl', 'postUrl', 'postKey', 'postText', 'postAuthor', 'authorName', 'authorKey', 'authorUrl',
        'text', 'hasMedia', 'whenText', 'foundAt', 'thread', 'contextAt', 'contextStepAt', 'contextTries', 'status', 'draft', 'aiWhy', 'aiSkip', 'aiNote', 'draftTries',
        'draftedAt', 'reply', 'edited', 'approvedAt', 'stepAt', 'tries', 'replyVia', 'repliedAt', 'replyUrl', 'skippedAt', 'lastError', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'hasMedia' => 'boolean',
        'foundAt' => 'datetime',
        'thread' => 'array',
        'contextAt' => 'datetime',
        'contextStepAt' => 'datetime',
        'contextTries' => 'integer',
        'aiSkip' => 'boolean',
        'draftTries' => 'integer',
        'draftedAt' => 'datetime',
        'edited' => 'boolean',
        'approvedAt' => 'datetime',
        'stepAt' => 'datetime',
        'tries' => 'integer',
        'repliedAt' => 'datetime',
        'skippedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** The commenter's first name ("there" when none is known). */
    public function firstName(): string
    {
        $name = trim((string) $this->authorName);

        return $name !== '' ? (string) preg_split('/\s+/u', $name)[0] : '';
    }
}
