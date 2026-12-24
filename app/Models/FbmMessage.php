<?php

namespace App\Models;

/** Facebook > Marketplace manager: one message of a Marketplace chat (the buyer's, read; or ours, sent by the extension). */
class FbmMessage extends BaseModel
{
    protected $table = 'fbm_messages';

    protected $fillable = ['usersId', 'threadId', 'direction', 'body', 'fingerprint', 'status', 'author', 'stepId', 'dueAt', 'stepAt',
        'sentAt', 'tries', 'error', 'delete_status', 'imported',
        // 2026-12-24: when it was sent, as Facebook's line for it says (FbmChatLines); photos sent with ours (Sharer 1.16.0)
        'facebookAt', 'photos'];

    protected $casts = [
        'usersId' => 'integer',
        'threadId' => 'integer',
        'tries' => 'integer',
        'dueAt' => 'datetime',
        'stepAt' => 'datetime',
        'sentAt' => 'datetime',
        'facebookAt' => 'datetime',
        'imported' => 'boolean',
        'photos' => 'array',
    ];

    /** How many photos go (or went) with it. */
    public function photoCount(): int
    {
        return count(array_filter((array) ($this->photos ?? []), fn ($p) => is_array($p) && ! empty($p['path'])));
    }

    /** Its words as a line for the trail and the AI: with its photos ("(+ 2 photos)"), or only them. */
    public function shown(int $max = 0): string
    {
        $body = trim((string) $this->body);
        $body = $max > 0 ? mb_substr($body, 0, $max) : $body;
        $n = $this->photoCount();
        if ($n === 0) {
            return $body;
        }
        $photos = $n . ' photo' . ($n === 1 ? '' : 's');

        return $body === '' ? '(' . $photos . ')' : $body . ' (+ ' . $photos . ')';
    }

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
