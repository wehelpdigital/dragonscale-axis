<?php

namespace App\Models;

/**
 * Facebook > Friend finder: one person found active in a group, and the friend
 * request's whole life (FbFriends):
 *
 *   found → looking → looked → scored: queued (score high enough) or skipped
 *   queued → requesting → requested → accepted | cancelled (no answer in X days) | declined
 *   requesting that never reported → unsure (their profile is checked) ; failed after tries
 */
class FbfPerson extends BaseModel
{
    protected $table = 'fbf_people';

    public const STATUSES = [
        'found' => 'Found', 'looking' => 'Reading profile', 'looked' => 'Waiting for the AI', 'skipped' => 'Not asked',
        'queued' => 'To ask', 'requesting' => 'Asking now', 'requested' => 'Request sent', 'unsure' => 'Checking',
        'accepted' => 'Friends', 'cancelled' => 'Cancelled', 'declined' => 'Declined', 'failed' => 'Could not ask',
    ];

    public const STATUS_CLASS = [
        'found' => 'bg-light text-dark', 'looking' => 'bg-info text-white', 'looked' => 'bg-info text-white', 'skipped' => 'bg-secondary',
        'queued' => 'bg-primary', 'requesting' => 'bg-primary', 'requested' => 'bg-warning text-dark', 'unsure' => 'bg-warning text-dark',
        'accepted' => 'bg-success', 'cancelled' => 'bg-dark text-white', 'declined' => 'bg-danger', 'failed' => 'bg-danger',
    ];

    /** Why someone gets no request (skipCode): how the pages group them. */
    public const SKIP_CODES = [
        'relation' => 'Already connected, or only Follow shows',
        'pro' => 'Not a professional account',
        'reach' => 'Too few followers or friends',
        'posts' => 'Not active enough',
        'unread' => 'Facebook did not show it',
        'score' => 'AI score too low',
        'missing' => 'Profile not available',
        'admin' => 'Left out by you',
        'self' => 'Your own profile',
    ];

    protected $fillable = [
        'usersId', 'industryId', 'batchId', 'groupId', 'friendId', 'mutualFriends', 'hint', 'postsWeek', 'weeksPosted', 'lastPostAt', 'topics',
        'skipCode', 'adoptedFrom', 'fbKey', 'profileUrl', 'name', 'postsSeen', 'commentsSeen', 'seenText', 'seenAt',
        'followers', 'friendsCount', 'creator', 'category', 'bio', 'work', 'location', 'recentPosts', 'avgEngagement', 'relation',
        'status', 'skipReason', 'score', 'scoreInfluence', 'scoreFit', 'scoreReason', 'scoredAt', 'lookedAt', 'stepAt',
        'requestedAt', 'nextCheckAt', 'checkedAt', 'checks', 'acceptedAt', 'cancelledAt', 'endedAt', 'attempts', 'lastError', 'delete_status',
    ];

    protected $casts = [
        'industryId' => 'integer',
        'batchId' => 'integer',
        'groupId' => 'integer',
        'friendId' => 'integer',
        'mutualFriends' => 'integer',
        'hint' => 'integer',
        'postsWeek' => 'float',
        'weeksPosted' => 'integer',
        'lastPostAt' => 'datetime',
        'topics' => 'array',
        'adoptedFrom' => 'integer',
        'postsSeen' => 'integer',
        'commentsSeen' => 'integer',
        'seenAt' => 'datetime',
        'followers' => 'integer',
        'friendsCount' => 'integer',
        'creator' => 'boolean',
        'recentPosts' => 'array',
        'avgEngagement' => 'float',
        'score' => 'integer',
        'scoreInfluence' => 'integer',
        'scoreFit' => 'integer',
        'scoredAt' => 'datetime',
        'lookedAt' => 'datetime',
        'stepAt' => 'datetime',
        'requestedAt' => 'datetime',
        'nextCheckAt' => 'datetime',
        'checkedAt' => 'datetime',
        'checks' => 'integer',
        'acceptedAt' => 'datetime',
        'cancelledAt' => 'datetime',
        'endedAt' => 'datetime',
        'attempts' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function industry()
    {
        return $this->belongsTo(FbfIndustry::class, 'industryId');
    }

    public function batch()
    {
        return $this->belongsTo(FbfBatch::class, 'batchId');
    }

    public function group()
    {
        return $this->belongsTo(StudioFbGroup::class, 'groupId');
    }

    /** The admin's friend whose friends list they were in. */
    public function friend()
    {
        return $this->belongsTo(FbfFriend::class, 'friendId');
    }
}
