<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use App\Models\User;

/** Who did what (a ticket's timeline; ticketId null: done from the Keap explorer or the access checker). */
class VdSupportEvent extends BaseModel
{
    protected $table = 'vd_support_events';

    protected $fillable = ['ticketId', 'kind', 'message', 'data', 'usersId', 'delete_status'];

    protected $casts = [
        'data' => 'array',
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

    public function user()
    {
        return $this->belongsTo(User::class, 'usersId');
    }

    public static function log(?int $ticketId, string $kind, string $message, array $data = [], ?int $by = null): self
    {
        return self::create(['ticketId' => $ticketId, 'kind' => mb_substr($kind, 0, 20), 'message' => mb_substr($message, 0, 1000),
            'data' => $data ?: null, 'usersId' => $by, 'delete_status' => 'active']);
    }
}
