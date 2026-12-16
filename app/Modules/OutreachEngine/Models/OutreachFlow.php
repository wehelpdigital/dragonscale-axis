<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder > Flows: one email flow the owner built (Start, Send email, Wait, Wait for
 * a reply, AI decision, AI reply, Notify me / mark, Go to, End). The steps live in `graph`
 * as JSON; App\Modules\OutreachEngine\Services\Flows\FlowGraph reads and checks it.
 *
 * Flows send every Lead Finder email. source "email_flow" is the old Email Flow sequence,
 * moved into a flow by migration 2026_12_14_160020 (EmailFlowConversion).
 */
class OutreachFlow extends BaseModel
{
    protected $table = 'outreach_flows';

    const STATUS_OFF = 'off';
    const STATUS_ON = 'on';

    const REPLY_STOP = 'stop';
    const REPLY_GOTO = 'goto';

    protected $fillable = [
        'usersId',
        'name',
        'status',
        'graph',
        'aboutOffer',
        'replyRule',
        'replyTarget',
        'source',
        'switchedOnAt',
        // The company it emails for (its sender); null = the main mailbox
        'companyId',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'companyId' => 'integer',
        'switchedOnAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tablesExist = null;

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
        return $query->where('status', self::STATUS_ON);
    }

    public function isOn(): bool
    {
        return $this->status === self::STATUS_ON;
    }

    /** The flow JSON as an array (never null). */
    public function graphArray(): array
    {
        $decoded = json_decode((string) $this->graph, true);

        return is_array($decoded) ? $decoded : ['version' => 1, 'steps' => []];
    }

    /**
     * Are the flow tables there? A deploy runs migrations, but the send loop must never
     * crash on a database that has not caught up yet.
     */
    public static function tablesExist(): bool
    {
        if (self::$tablesExist === null) {
            try {
                self::$tablesExist = Schema::hasTable('outreach_flows') && Schema::hasTable('outreach_flow_runs');
            } catch (\Throwable $e) {
                self::$tablesExist = false;
            }
        }

        return self::$tablesExist;
    }

    /**
     * Does this account have at least one flow switched on?
     */
    public static function anyOn(int $userId): bool
    {
        if (!self::tablesExist()) {
            return false;
        }

        return static::query()->active()->forUser($userId)->on()->exists();
    }
}
