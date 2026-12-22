<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * An article idea of the content growth, and the article written from it (Services\Growth): its keywords,
 * the questions it answers, the page as written in its website's own shape (format: anee = anee.io's
 * page blocks, tg = TouristGuide.ph's blog post, article = any other site, for the desktop app),
 * the SEO / readability / answer-engine checks, and where it went.
 */
class SeoContent extends BaseModel
{
    protected $table = 'seo_contents';

    const IDEA = 'idea';
    const WRITING = 'writing';
    const WRITTEN = 'written';
    const PUBLISHED = 'published';   // on the website (DS AXIS put it there)
    const PLACED = 'placed';         // the desktop app put it in the website's code
    const FAILED = 'failed';
    const SKIPPED = 'skipped';
    const UNDONE = 'undone';

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'itemId', 'batchId', 'status', 'format', 'kind', 'focusKeyword', 'volume', 'keywords', 'questions', 'angle', 'priority',
        'title', 'slug', 'page', 'checks', 'score', 'sources', 'job', 'target', 'pageRef', 'changeId', 'tries', 'error', 'writtenAt', 'publishedAt', 'delete_status',
    ];

    protected $casts = [
        'keywords' => 'array',
        'questions' => 'array',
        'page' => 'array',
        'checks' => 'array',
        'sources' => 'array',
        'job' => 'array',
        'volume' => 'integer',
        'priority' => 'integer',
        'score' => 'integer',
        'tries' => 'integer',
        'writtenAt' => 'datetime',
        'publishedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
