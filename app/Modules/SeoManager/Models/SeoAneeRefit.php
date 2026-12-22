<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One of anee.io's posts, read against "anee.io is the answer" (Services\Growth\AneeRefit): it leads to anee.io
 * already (ok), or anee.io's writer rewrites it (queued, writing) and DS AXIS saves it with Undo (done).
 */
class SeoAneeRefit extends BaseModel
{
    const WAITING = 'waiting';   // to be read (again)
    const OK = 'ok';             // it leads to anee.io and gives no ready answer
    const QUEUED = 'queued';     // to be rewritten (the day's number was reached, or a try again)
    const WRITING = 'writing';   // anee.io's writer has it
    const DONE = 'done';         // rewritten and saved, with Undo
    const FAILED = 'failed';     // the rewrites did not pass: left as it is
    const UNDONE = 'undone';     // the admin undid it: never rewritten by itself again
    const GONE = 'gone';         // not on the website any more

    protected $table = 'seo_anee_refits';

    protected $fillable = [
        'usersId', 'siteId', 'pageId', 'url', 'title', 'state', 'problems', 'direct', 'tool', 'pageV', 'jobId', 'tries', 'polls',
        'changeId', 'itemId', 'error', 'judgedAt', 'startedAt', 'doneAt', 'delete_status',
    ];

    protected $casts = [
        'problems' => 'array',
        'direct' => 'array',
        'judgedAt' => 'datetime',
        'startedAt' => 'datetime',
        'doneAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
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
