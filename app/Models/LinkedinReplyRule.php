<?php

namespace App\Models;

/**
 * How a comment on the admin's posts is answered. Rules are tried in
 * priority order (lowest first); the first that matches decides the reply,
 * whether it waits for approval, whether the comment is liked, and the
 * optional direct message to commenters who are 1st-degree connections.
 */
class LinkedinReplyRule extends BaseModel
{
    protected $table = 'linkedin_reply_rules';

    public const MATCH_TYPES = ['any' => 'Any comment', 'keywords' => 'Comment contains a keyword'];

    public const REPLY_MODES = ['template' => 'Saved reply', 'ai' => 'Written by AI'];

    public const APPROVALS = ['review' => 'Hold for my approval', 'auto' => 'Send automatically'];

    protected $fillable = [
        'usersId', 'name', 'isActive', 'priority', 'matchType', 'keywords', 'replyMode', 'replyBody', 'aiInstructions',
        'approval', 'likeComment', 'dmBody', 'delete_status',
    ];

    protected $casts = [
        'isActive' => 'boolean',
        'priority' => 'integer',
        'likeComment' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeEnabled($query)
    {
        return $query->where('isActive', true);
    }

    /** @return string[] lower-case keywords */
    public function keywordList(): array
    {
        return array_values(array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), preg_split('/[,\n]+/', (string) $this->keywords) ?: [])));
    }

    /** Whether this rule answers a comment with this text. */
    public function matches(string $comment): bool
    {
        if (! $this->isActive) {
            return false;
        }
        if ($this->matchType !== 'keywords') {
            return true;
        }
        $text = ' ' . mb_strtolower(preg_replace('/\s+/u', ' ', $comment)) . ' ';
        foreach ($this->keywordList() as $word) {
            // Whole words: "guide" matches "Guide please" but not "guidelines".
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $text)) {
                return true;
            }
        }

        return false;
    }
}
