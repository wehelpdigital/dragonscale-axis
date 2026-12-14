<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An outreach campaign: a LinkedIn people search to work through, the connect
 * note, the message sent once they accept, and an optional follow-up.
 */
class LinkedinCampaign extends BaseModel
{
    protected $table = 'linkedin_campaigns';

    public const STATUSES = ['draft' => 'Draft', 'active' => 'Running', 'paused' => 'Paused', 'done' => 'Finished'];

    public const STATUS_BADGES = ['draft' => 'bg-light text-dark', 'active' => 'bg-success', 'paused' => 'bg-warning text-dark', 'done' => 'bg-secondary'];

    /** Whose posts get comments (Engage). */
    public const ENGAGE_MODES = [
        'off' => 'Don\'t comment on their posts',
        'before' => 'Before connecting (warm them up)',
        'after' => 'Once connected',
        'both' => 'Before and after connecting',
    ];

    /** The prospect statuses each Engage mode covers. */
    public const ENGAGE_STATUSES = [
        'before' => ['new', 'invited'],
        'after' => ['connected', 'messaged', 'followed_up', 'replied'],
        'both' => ['new', 'invited', 'connected', 'messaged', 'followed_up', 'replied'],
    ];

    /** LinkedIn's network filter: F = 1st, S = 2nd, O = 3rd and beyond. */
    public const NETWORKS = ['S' => '2nd', 'O' => '3rd+', 'F' => '1st'];

    protected $fillable = [
        'usersId', 'name', 'status', 'searchUrl', 'searchKeywords', 'searchTitle', 'searchNetwork', 'excludeKeywords',
        'maxProspects', 'nextSearchPage', 'searchExhausted', 'lastSearchedAt',
        'inviteTemplateId', 'inviteAi', 'sendWithoutNote', 'messageTemplateId', 'messageAi', 'messageDelayHours', 'followupTemplateId', 'followupDelayDays',
        'engageMode', 'engageWhileOff', 'lastInviteAt', 'notes', 'flowId', 'delete_status',
    ];

    protected $casts = [
        'maxProspects' => 'integer',
        'nextSearchPage' => 'integer',
        'searchExhausted' => 'boolean',
        'sendWithoutNote' => 'boolean',
        'inviteAi' => 'boolean',
        'messageAi' => 'boolean',
        'messageDelayHours' => 'integer',
        'followupDelayDays' => 'integer',
        'lastSearchedAt' => 'datetime',
        'lastInviteAt' => 'datetime',
        'engageWhileOff' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeRunning($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Searches whose people the comment flow comments on (each at its engageMode's stage): its
     * flow is on, or it is off with "Keep commenting while this flow is off" (engageWhileOff).
     */
    public function scopeCommentable($query)
    {
        return $query->where('engageMode', '!=', 'off')
            ->where(fn ($q) => $q->where('status', 'active')->orWhere(fn ($w) => $w->where('status', 'paused')->where('engageWhileOff', true)));
    }

    public function prospects(): HasMany
    {
        return $this->hasMany(LinkedinProspect::class, 'campaignId')->where('delete_status', 'active');
    }

    public function inviteTemplate(): BelongsTo
    {
        return $this->belongsTo(LinkedinTemplate::class, 'inviteTemplateId');
    }

    public function messageTemplate(): BelongsTo
    {
        return $this->belongsTo(LinkedinTemplate::class, 'messageTemplateId');
    }

    public function followupTemplate(): BelongsTo
    {
        return $this->belongsTo(LinkedinTemplate::class, 'followupTemplateId');
    }

    /** @return string[] lower-case words or phrases that skip a person found by the search */
    public function excludeList(): array
    {
        return array_values(array_filter(array_map(fn ($w) => mb_strtolower(trim($w)), preg_split('/[,\n]+/', (string) $this->excludeKeywords) ?: [])));
    }

    /**
     * A LinkedIn people-search address from the simple fields. Locations,
     * industries and the like are set on LinkedIn itself and the address pasted.
     */
    public static function buildSearchUrl(?string $keywords, ?string $title, array $network): string
    {
        $params = [];
        if (trim((string) $keywords) !== '') {
            $params['keywords'] = trim((string) $keywords);
        }
        if (trim((string) $title) !== '') {
            $params['titleFreeText'] = trim((string) $title);
        }
        $network = array_values(array_intersect(['F', 'S', 'O'], $network));
        if ($network !== []) {
            $params['network'] = '[' . implode(',', array_map(fn ($n) => '"' . $n . '"', $network)) . ']';
        }
        $params['origin'] = 'FACETED_SEARCH';

        return 'https://www.linkedin.com/search/results/people/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** Whether an address is a regular LinkedIn people search (Sales Navigator searches are not supported by the extension). */
    public static function isSearchUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        if ($host !== 'linkedin.com' && ! str_ends_with($host, '.linkedin.com')) {
            return false;
        }
        $path = rtrim(strtolower($parts['path'] ?? ''), '/');

        return str_starts_with($path, '/search/results/people');
    }
}
