<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * One user's calls to one paid API (and, for the AI, one model and one purpose) on one Manila day.
 *
 * Written only by ApiUsageService::record() (an atomic upsert that adds to the
 * day's row) and by the backfill migration (isEstimate rows). Read by the
 * dashboard's cost card through ApiUsageService::summary().
 */
class OutreachApiUsage extends BaseModel
{
    protected $table = 'outreach_api_usage';

    protected $fillable = [
        'usersId',
        'usageDate',
        'api',
        'model',
        'purpose',
        'isEstimate',
        'calls',
        'inputTokens',
        'outputTokens',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'usageDate' => 'date:Y-m-d',
        'isEstimate' => 'boolean',
        'calls' => 'integer',
        'inputTokens' => 'integer',
        'outputTokens' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    const API_PLACES = 'places_text_search';
    const API_CUSTOM_SEARCH = 'custom_search';
    const API_LLM = 'llm';
    const API_EMAIL_VERIFY = 'email_verify';
    const API_AI_WEB_SEARCH = 'ai_web_search';

    /** What an AI call was for: the research of leads online has a budget of its own, '' is all other work. */
    const PURPOSE_RESEARCH = 'research';

    /** Which spending limit each API counts against. */
    const GOOGLE_APIS = [self::API_PLACES, self::API_CUSTOM_SEARCH];
    const AI_APIS = [self::API_LLM, self::API_AI_WEB_SEARCH];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
