<?php

namespace App\Models;

/**
 * A Facebook Group a company targets. The admin's personal Facebook must be a
 * member: the "DS AXIS Facebook Sharer" extension checks it (membership) and
 * shares the company's Page posts into it, one group at a time.
 */
class StudioFbGroup extends BaseModel
{
    protected $table = 'studio_fb_groups';

    public const MEMBERSHIP = ['unknown' => 'Not checked yet', 'member' => 'Joined', 'not_member' => 'Not joined', 'requested' => 'Join requested'];

    protected $fillable = [
        'usersId', 'brandId', 'name', 'url', 'fbGroupId', 'notes', 'status', 'membership', 'needsApproval', 'privacy',
        'memberCount', 'checkedAt', 'checkError', 'lastSharedAt', 'sharesCount', 'sortOrder', 'delete_status',
        // found and joined by the extension (2026-12-08, StudioGroupFinder)
        'source', 'searchId', 'postsWeek', 'joinStatus', 'joinStartedAt', 'joinRequestedAt', 'joinAttempts', 'joinError', 'joinAnswers', 'unjoinableAt',
        // the Group finder batch that found it or joins it (2026-12-27)
        'finderBatchId',
        // ranked by how well sharing to it works (2026-12-15, StudioGroupRank)
        'rankMode', 'rankScore', 'rankApproval', 'rankInteraction', 'rankPos', 'rankStanding', 'rankStats', 'rankAt', 'rankResetAt',
        'restedAt', 'restedUntil', 'restReason',
    ];

    /** The admin's say over the ranking (2026-12-15). */
    public const RANK_MODES = ['auto' => 'Let Studio decide', 'always' => 'Always include', 'never' => 'Never share'];

    /** How joining a found group went (null: added by hand). */
    public const JOIN = [
        'queued' => 'Waiting to join', 'joining' => 'Joining now', 'unsure' => 'Joined? Checking', 'requested' => 'Join requested',
        'joined' => 'Joined', 'skipped' => 'Not joined', 'failed' => 'Could not join', 'unjoinable' => 'Unjoinable',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'needsApproval' => 'boolean',
        'memberCount' => 'integer',
        'checkedAt' => 'datetime',
        'lastSharedAt' => 'datetime',
        'sharesCount' => 'integer',
        'sortOrder' => 'integer',
        'searchId' => 'integer',
        'finderBatchId' => 'integer',
        'postsWeek' => 'integer',
        'joinStartedAt' => 'datetime',
        'joinRequestedAt' => 'datetime',
        'joinAttempts' => 'integer',
        'joinAnswers' => 'array',
        'unjoinableAt' => 'datetime',
        'rankScore' => 'float',
        'rankApproval' => 'float',
        'rankInteraction' => 'float',
        'rankPos' => 'integer',
        'rankStats' => 'array',
        'rankAt' => 'datetime',
        'rankResetAt' => 'datetime',
        'restedAt' => 'datetime',
        'restedUntil' => 'datetime',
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

    public function search()
    {
        return $this->belongsTo(StudioGroupSearch::class, 'searchId');
    }

    public function finderBatch()
    {
        return $this->belongsTo(StudioGroupFinderBatch::class, 'finderBatchId');
    }

    public function shares()
    {
        return $this->hasMany(StudioGroupShare::class, 'groupId');
    }

    /** The group's id or slug from a facebook.com/groups/... address, or null. */
    public static function idFromUrl(string $url): ?string
    {
        return preg_match('~facebook\.com/groups/([A-Za-z0-9._-]+)~i', $url, $m) ? $m[1] : null;
    }

    /** A clean https://www.facebook.com/groups/{id}/ address, or null when it is not a group link. */
    public static function cleanUrl(string $url): ?string
    {
        $id = self::idFromUrl(trim($url));

        return $id ? 'https://www.facebook.com/groups/' . $id . '/' : null;
    }
}
