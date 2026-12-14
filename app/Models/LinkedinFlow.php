<?php

namespace App\Models;

/**
 * A LinkedIn flow (LinkedIn > Flows): an AI-powered if/else the admin draws with the shared
 * flow builder, per person. Its steps are the JSON in `graph` (LinkedinFlowGraph). Off until
 * the admin switches it on; then people its Start step picks go in, a few a day.
 *
 * kind: people (a person goes through the steps; the Start may find them with a LinkedIn
 * search, whose search record is a linkedin_campaigns row with flowId) | posts (the one
 * "Comment on people's posts" flow: Engage's settings in linkedin_settings, pool-based, no
 * per-person runs; see LinkedinPostsFlow).
 */
class LinkedinFlow extends BaseModel
{
    protected $table = 'linkedin_flows';

    protected $fillable = ['usersId', 'name', 'status', 'graph', 'aboutMe', 'replyRule', 'replyTarget', 'source', 'switchedOnAt', 'kind', 'delete_status'];

    protected $casts = [
        'switchedOnAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeOn($query)
    {
        return $query->where('status', 'on');
    }

    public function isOn(): bool
    {
        return $this->status === 'on';
    }

    public function scopePeople($query)
    {
        return $query->where(fn ($q) => $q->where('kind', 'people')->orWhereNull('kind'));
    }

    public function scopePosts($query)
    {
        return $query->where('kind', 'posts');
    }

    public function isPosts(): bool
    {
        return $this->kind === 'posts';
    }
}
