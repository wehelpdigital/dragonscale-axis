<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Carbon\Carbon;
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

    // What the flow does on Saturday and Sunday, Philippine time (2026-12-17)
    const WEEKENDS_RUN = 'run';         // every day (emails still only on Settings > Sending's days)
    const WEEKENDS_NO_SEND = 'nosend';  // no emails on weekends; the rest goes on
    const WEEKENDS_PAUSE = 'pause';     // nothing at all on weekends

    const WEEKEND_CHOICES = [self::WEEKENDS_RUN, self::WEEKENDS_NO_SEND, self::WEEKENDS_PAUSE];

    // When its first emails and follow-ups go out (2026-12-17; see Services/Flows/SendTime)
    const SEND_READING = 'reading';     // in each lead's reading time, picked by the system (default)
    const SEND_HOURS = 'hours';         // any time in Settings > Sending's hours (as before)

    const SEND_TIME_CHOICES = [self::SEND_READING, self::SEND_HOURS];

    protected $fillable = [
        'usersId',
        'name',
        'status',
        'graph',
        'aboutOffer',
        'replyRule',
        'replyTarget',
        'weekends',
        'sendTimes',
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

    /** run | nosend | pause (an older row, or anything else, is run). */
    public function weekendRule(): string
    {
        return in_array($this->weekends, self::WEEKEND_CHOICES, true) ? $this->weekends : self::WEEKENDS_RUN;
    }

    /** Saturday or Sunday in the Philippines. */
    public static function isWeekend(?Carbon $at = null): bool
    {
        return ($at ? $at->copy() : Carbon::now())->timezone('Asia/Manila')->isWeekend();
    }

    /** The whole flow rests now: nobody goes in, no step runs. */
    public function pausedAt(?Carbon $at = null): bool
    {
        return $this->weekendRule() === self::WEEKENDS_PAUSE && self::isWeekend($at);
    }

    /** Its emails wait now (they go out from Monday). */
    public function holdsEmailsAt(?Carbon $at = null): bool
    {
        return $this->weekendRule() !== self::WEEKENDS_RUN && self::isWeekend($at);
    }

    /** reading | hours (an older row, or anything else, is reading: the column's default). */
    public function sendTimesRule(): string
    {
        return in_array($this->sendTimes, self::SEND_TIME_CHOICES, true) ? $this->sendTimes : self::SEND_READING;
    }

    /** Its first emails and follow-ups wait for each lead's reading time. */
    public function usesReadingTimes(): bool
    {
        return $this->sendTimesRule() === self::SEND_READING;
    }

    /** For the pages. */
    public function sendTimesLabel(): string
    {
        return $this->usesReadingTimes() ? 'At reading times' : 'Any time in sending hours';
    }

    /** For the pages: what it does on weekends, or '' when it runs every day. */
    public function weekendsLabel(): string
    {
        switch ($this->weekendRule()) {
            case self::WEEKENDS_NO_SEND:
                return 'No emails on weekends';
            case self::WEEKENDS_PAUSE:
                return 'Paused on weekends';
            default:
                return '';
        }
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
