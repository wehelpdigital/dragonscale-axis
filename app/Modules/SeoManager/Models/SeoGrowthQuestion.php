<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * Something people ask or say about a site's topics: Google's suggestions, Search Console searches, and
 * what they ask AI assistants (ChatGPT, Gemini, Perplexity, Google's AI answers). Articles answer them.
 */
class SeoGrowthQuestion extends BaseModel
{
    protected $table = 'seo_growth_questions';

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'hash', 'text', 'kind', 'source', 'keyword', 'contentId', 'delete_status',
    ];

    protected $casts = [
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function hashOf(string $text): string
    {
        return sha1(mb_strtolower(trim(preg_replace('/[\s?!.]+/u', ' ', $text))));
    }
}
