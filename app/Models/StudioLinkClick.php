<?php

namespace App\Models;

/** One click on a short link. No raw IP is kept (ipHash), bots are flagged (isBot). */
class StudioLinkClick extends BaseModel
{
    protected $table = 'studio_link_clicks';

    public $timestamps = false;

    protected $fillable = ['linkId', 'clickedAt', 'ipHash', 'country', 'device', 'os', 'browser', 'referrerHost', 'isBot', 'isUnique'];

    protected $casts = ['linkId' => 'integer', 'clickedAt' => 'datetime', 'isBot' => 'boolean', 'isUnique' => 'boolean'];

    public function link()
    {
        return $this->belongsTo(StudioShortLink::class, 'linkId');
    }
}
