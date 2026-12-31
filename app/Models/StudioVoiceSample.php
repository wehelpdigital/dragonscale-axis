<?php

namespace App\Models;

/**
 * One post the admin wrote themselves, kept for the AI writer to learn from
 * (2026-12-18, the "Custom" button; App\Services\Studio\StudioVoice).
 * source: post (a Scheduler post tagged Custom), library (a Post library post
 * tagged Custom), manual (pasted on Studio > My writing) or (2026-12-29) comment:
 * a reply to a comment the admin wrote or changed in Facebook > Comments manager,
 * with the comment it answered (and its post) in context; since 2026-12-31 also one
 * approved on LinkedIn > Comments (platform linkedin).
 */
class StudioVoiceSample extends BaseModel
{
    protected $table = 'studio_voice_samples';

    public const SOURCES = [
        'post' => 'Scheduler post',
        'library' => 'Post library',
        'manual' => 'Added here',
        'comment' => 'Comment reply',
    ];

    protected $fillable = ['usersId', 'brandId', 'platform', 'text', 'context', 'textHash', 'source', 'sourceId', 'words', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'brandId' => 'integer',
        'sourceId' => 'integer',
        'words' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }
}
