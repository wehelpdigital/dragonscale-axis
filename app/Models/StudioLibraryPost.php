<?php

namespace App\Models;

/**
 * A post in the Post library: a small project for one company under one
 * pillar. It holds the words that go on the picture, the thinking behind the
 * post, its sources and its photo; its files (studio_library_files) are the
 * versions for each platform, each with its own caption. Per admin.
 *
 * photo (JSON): where the photo comes from (provider, url, pageUrl, title,
 * creator, license, licenseVersion, licenseUrl, credit, attribution) and
 * status pending | ready | failed (+ error, tries) while it is fetched into
 * the library (StudioPostLibrary::fetchPhotos).
 */
class StudioLibraryPost extends BaseModel
{
    protected $table = 'studio_library_posts';

    protected $fillable = [
        'usersId', 'brandId', 'pillarId', 'title', 'template', 'words', 'thinking', 'sources', 'alt', 'photoMediaId',
        'photo', 'source', 'seedKey', 'occasion', 'timesScheduled', 'lastScheduledAt', 'delete_status',
        'format', // 2026-12-14: "picture" (a drawn picture per platform) or "words" (words only)
        'custom', // 2026-12-18: the admin wrote it ("Custom"): its captions are in the AI writer's library (StudioVoice)
    ];

    protected $casts = [
        'usersId' => 'integer',
        'brandId' => 'integer',
        'pillarId' => 'integer',
        'photoMediaId' => 'integer',
        'timesScheduled' => 'integer',
        'words' => 'array',
        'custom' => 'boolean',
        'sources' => 'array',
        'photo' => 'array',
        'lastScheduledAt' => 'datetime',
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

    public function pillar()
    {
        return $this->belongsTo(StudioPostPillar::class, 'pillarId');
    }

    public function photoMedia()
    {
        return $this->belongsTo(StudioMedia::class, 'photoMediaId');
    }

    /** Its photo files, one per platform (the reel's files are reels()). */
    public function files()
    {
        return $this->hasMany(StudioLibraryFile::class, 'postId')->where('delete_status', 'active')->where('kind', 'photo')->orderBy('sortOrder')->orderBy('id');
    }

    /** 2026-12-09: its reel, one file per platform that takes it (the same video, each with its own caption). */
    public function reels()
    {
        return $this->hasMany(StudioLibraryFile::class, 'postId')->where('delete_status', 'active')->where('kind', 'reel')->orderBy('sortOrder')->orderBy('id');
    }

    public function photoStatus(): string
    {
        if ($this->photoMediaId) {
            return 'ready';
        }

        return (string) (((array) $this->photo)['status'] ?? 'none');
    }
}
