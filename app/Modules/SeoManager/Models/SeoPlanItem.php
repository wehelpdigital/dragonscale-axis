<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Plans\TaskGroups;
use Carbon\Carbon;

/**
 * One thing to do in a batch of the action plan. status is what the admin says (todo, done,
 * skipped); checkState is what DS AXIS saw when it looked (Services\Plans\PlanChecks), first
 * right after "Mark done" and then again and again. taskGroup: the kind of work (TaskGroups).
 * aiNote: the admin's own instruction for the AI on this one (PlanNotes); note: what they said when they marked it done or skipped it.
 * agentState / agentNote: what the desktop app did with it (fixed | not_possible | failed | held | person).
 * acctState / acctNote / acctSteps: what DS AXIS did with it in the admin's accounts (Services\Accounts\AccountWork).
 */
class SeoPlanItem extends BaseModel
{
    protected $table = 'seo_plan_items';

    const TODO = 'todo';
    const DONE = 'done';
    const SKIPPED = 'skipped';

    const WAITING = 'waiting';   // marked done, not looked at yet
    const OK = 'ok';             // the change is there
    const CHANGED = 'changed';   // the page did change, but a machine cannot tell if it is exactly this
    const MISSING = 'missing';   // marked done, but the change is not there (yet)
    const BACK = 'back';         // it was there and the problem came back
    const UNSEEN = 'unseen';     // nothing DS AXIS can look at: it counts as the admin says

    const AREAS = ['technical', 'content', 'links', 'schema', 'social', 'search', 'visitors', 'keywords', 'goals'];
    const IMPACT = ['high' => 0, 'medium' => 1, 'low' => 2];
    const EFFORT = ['small' => 0, 'medium' => 1, 'large' => 2];

    protected $fillable = [
        'usersId', 'planId', 'batchId', 'siteId', 'itemOrder', 'taskGroup', 'title', 'area', 'what', 'why', 'url', 'keyword', 'impact', 'effort',
        'issueIds', 'sources', 'writtenBy', 'checkRule', 'before', 'status', 'doneAt', 'doneBy', 'resultUrl', 'note', 'aiNote',
        'agentState', 'agentNote', 'agentAt', 'agentTries', 'agentCommit', 'acctState', 'acctNote', 'acctSteps', 'acctAt', 'acctTries',
        'checkState', 'checkNote', 'checkDetails', 'checks', 'checkedAt', 'confirmedAt', 'nextCheckAt', 'history', 'delete_status',
    ];

    protected $casts = [
        'itemOrder' => 'integer',
        'issueIds' => 'array',
        'sources' => 'array',
        'checkRule' => 'array',
        'before' => 'array',
        'checkDetails' => 'array',
        'history' => 'array',
        'checks' => 'integer',
        'doneAt' => 'datetime',
        'checkedAt' => 'datetime',
        'confirmedAt' => 'datetime',
        'nextCheckAt' => 'datetime',
        'agentAt' => 'datetime',
        'agentTries' => 'integer',
        'acctSteps' => 'array',
        'acctAt' => 'datetime',
        'acctTries' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** What "Mark done" asks for: the address of the new page, or of the page that links to us. */
    public function asks(): ?string
    {
        return ['new_page' => 'page', 'link_from' => 'link'][$this->checkRule['type'] ?? ''] ?? null;
    }

    /** Its task group, also when none was saved. */
    public function group(): string
    {
        return TaskGroups::valid($this->taskGroup) ? $this->taskGroup : TaskGroups::of([], $this->area, $this->checkRule['type'] ?? null);
    }

    public function toBrief(?SeoSite $site = null): array
    {
        $fmt = fn ($d) => $d ? $d->timezone('Asia/Manila')->format('Y-m-d H:i') : null;

        return [
            'id' => $this->id,
            'batchId' => (int) $this->batchId,
            'siteId' => (int) $this->siteId,
            'site' => $site ? $site->name : null,
            'title' => $this->title,
            'group' => $this->group(),
            'area' => $this->area,
            'what' => $this->what,
            'why' => $this->why,
            'url' => $this->url,
            'keyword' => $this->keyword,
            'impact' => $this->impact,
            'effort' => $this->effort,
            'issueIds' => array_map('intval', $this->issueIds ?: []),
            'sources' => $this->sources ?: [],
            'writtenBy' => $this->writtenBy,
            'own' => $this->writtenBy === 'you',   // the admin's own thing (PlanOwn): it can be edited and removed
            'fromAxis' => $this->writtenBy === AccountWork::BY,   // website work DS AXIS found doing a setting in the accounts (AccountWork::handOver)
            'addedAt' => $this->planId ? null : $fmt($this->created_at),   // found after the analysis (PlanIntake)
            'asks' => $this->asks(),
            'status' => $this->status,
            'doneAt' => $fmt($this->doneAt),
            'doneBy' => $this->doneBy,
            'resultUrl' => $this->resultUrl,
            'note' => $this->note,
            'aiNote' => $this->aiNote,
            'agent' => $this->agentState ? [   // what the desktop app did with it (Services\Desktop\DesktopApp)
                'state' => $this->agentState, 'note' => $this->agentNote, 'at' => $fmt($this->agentAt), 'tries' => (int) $this->agentTries, 'commit' => $this->agentCommit,
            ] : null,
            'acct' => $this->acctState ? [   // what DS AXIS did in the admin's accounts (Services\Accounts\AccountWork)
                'state' => $this->acctState, 'note' => $this->acctNote, 'steps' => (array) ($this->acctSteps['steps'] ?? []), 'open' => (array) ($this->acctSteps['open'] ?? []),
                'found' => (array) ($this->acctSteps['found'] ?? []), 'website' => (array) ($this->acctSteps['website'] ?? []), 'at' => $fmt($this->acctAt), 'tries' => (int) $this->acctTries,
            ] : null,
            'acctAbout' => AccountWork::ready() && $this->status === self::TODO ? AccountWork::about($this) : [],
            'check' => [
                'state' => $this->checkState,
                'note' => $this->checkNote,
                'details' => $this->checkDetails ?: [],
                'times' => (int) $this->checks,
                'at' => $fmt($this->checkedAt),
                'confirmedAt' => $fmt($this->confirmedAt),
                'next' => $this->nextCheckAt ? ($this->nextCheckAt->lte(Carbon::now()) ? 'soon' : $this->nextCheckAt->timezone('Asia/Manila')->format('Y-m-d')) : null,
                'history' => $this->history ?: [],
            ],
        ];
    }
}
