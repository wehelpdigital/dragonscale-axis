<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * Something people ask or say about a site's topics: Google's suggestions, Search Console searches, and
 * what they ask AI assistants (ChatGPT, Gemini, Perplexity, Google's AI answers). useAs says where it is
 * answered: an article (contentId), its own answer page (contentId, kind answer), a section added to a page
 * the site has (pageUrl; itemId once it is a thing in the action plan), or not at all (skip).
 */
class SeoGrowthQuestion extends BaseModel
{
    const ARTICLE = 'article';
    const ANSWER = 'answer';
    const PAGE = 'page';
    const SKIP = 'skip';

    protected $table = 'seo_growth_questions';

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'hash', 'text', 'kind', 'source', 'keyword', 'contentId', 'useAs', 'pageUrl', 'itemId', 'delete_status',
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
