<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * One admin's "Share to my Facebook profile" settings, and the key of the
 * "DS AXIS Facebook Sharer" Chrome extension that does the sharing in their
 * own signed-in Facebook tab (only the key's sha256 is kept).
 */
class StudioShareSetting extends BaseModel
{
    protected $table = 'studio_share_settings';

    protected $fillable = [
        'usersId', 'enabled', 'reviewFirst', 'brandIds', 'delayMin', 'delayMax', 'dayStart', 'dayEnd', 'dailyMax', 'voice', 'activeSince',
        'agentTokenHash', 'agentTokenHint', 'agentSeenAt', 'agentVersion', 'agentState', 'agentMessage',
        'testUrl', 'testRequestedAt', 'testStartedAt', 'testResult', 'delete_status',
        // Facebook Groups (2026-12-04)
        'groupsEnabled', 'groupsDailyMax', 'groupsGapDays', 'groupsReviewFirst', 'groupsLink', 'groupsMinGapMinutes', 'metricsDays',
        // 2026-12-15: the part of each day's group shares that goes to groups still being tested (StudioGroupRank)
        'groupsExplorePct',
        // Finding and joining groups (2026-12-08)
        'joinEnabled', 'joinDailyMax', 'joinSearchesPerDay', 'joinGapMin', 'joinGapMax', 'joinMinMembers', 'joinMaxMembers', 'joinPrivacy',
        'joinMinPostsWeek', 'joinSkipWords', 'joinAnswer', 'joinAbout', 'joinNextAt',
    ];

    protected $hidden = ['agentTokenHash'];

    protected $casts = [
        'usersId' => 'integer',
        'enabled' => 'boolean',
        'groupsEnabled' => 'boolean',
        'groupsDailyMax' => 'integer',
        'groupsGapDays' => 'integer',
        'groupsReviewFirst' => 'boolean',
        'groupsLink' => 'boolean',
        'groupsMinGapMinutes' => 'integer',
        'groupsExplorePct' => 'integer',
        'joinEnabled' => 'boolean',
        'joinDailyMax' => 'integer',
        'joinSearchesPerDay' => 'integer',
        'joinGapMin' => 'integer',
        'joinGapMax' => 'integer',
        'joinMinMembers' => 'integer',
        'joinMaxMembers' => 'integer',
        'joinMinPostsWeek' => 'integer',
        'joinAnswer' => 'boolean',
        'joinNextAt' => 'datetime',
        'reviewFirst' => 'boolean',
        'brandIds' => 'array',
        'delayMin' => 'integer',
        'delayMax' => 'integer',
        'dailyMax' => 'integer',
        'activeSince' => 'datetime',
        'agentSeenAt' => 'datetime',
        'testRequestedAt' => 'datetime',
        'testStartedAt' => 'datetime',
        'testResult' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The admin's row, made with the defaults the first time. */
    public static function for(int $userId): self
    {
        // group shares go out without asking (the user's choice of 2026-12-08); profile shares still ask first;
        // no tracked link in group shares (2026-12-08: the Page post itself is shared, with its photo)
        return static::active()->forUser($userId)->first()
            ?? static::create(['usersId' => $userId, 'groupsReviewFirst' => false, 'groupsLink' => false, 'delete_status' => 'active']);
    }

    public function issueAgentToken(): string
    {
        $token = 'fbs_' . Str::random(40);
        $this->forceFill([
            'agentTokenHash' => hash('sha256', $token),
            'agentTokenHint' => substr($token, -4),
            // posts from before the extension was set up are not shared
            'activeSince' => $this->activeSince ?? self::now(),
        ])->save();

        return $token;
    }

    public static function findByAgentToken(string $token): ?self
    {
        $token = trim($token);
        if ($token === '' || ! str_starts_with($token, 'fbs_')) {
            return null;
        }

        return static::active()->where('agentTokenHash', hash('sha256', $token))->first();
    }

    public function paired(): bool
    {
        return $this->agentTokenHash !== null;
    }

    /** The extension asked for work in the last three minutes. */
    public function agentOnline(): bool
    {
        return $this->agentSeenAt !== null && $this->agentSeenAt->gt(self::now()->subMinutes(3));
    }

    /** True when $brandId's Page posts are shared (no list = every company). */
    public function sharesBrand(?int $brandId): bool
    {
        $ids = $this->brandIds;
        if (! is_array($ids)) {
            return true;
        }

        return $brandId !== null && in_array($brandId, array_map('intval', $ids), true);
    }

    /** [start, end] of today's sharing hours, for $at's day. */
    public function window(Carbon $at): array
    {
        $day = $at->copy()->timezone('Asia/Manila');
        [$sh, $sm] = array_map('intval', explode(':', $this->dayStart ?: '08:00') + [0, 0]);
        [$eh, $em] = array_map('intval', explode(':', $this->dayEnd ?: '21:00') + [0, 0]);
        $start = $day->copy()->setTime($sh, $sm);
        $end = $day->copy()->setTime($eh, $em);
        if ($end->lte($start)) {
            $end = $start->copy()->addHours(1);
        }

        return [$start, $end];
    }

    public function inWindow(Carbon $at): bool
    {
        [$start, $end] = $this->window($at);

        return $at->gte($start) && $at->lt($end);
    }
}
