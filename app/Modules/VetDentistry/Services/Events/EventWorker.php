<?php

namespace App\Modules\VetDentistry\Services\Events;

use App\Modules\VetDentistry\Models\VdEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The AI Event Creator's minute (VdWork): an event whose time is over becomes done, and its
 * "Numbers & replay" step says it waits for the replay. The steps that build things (the page,
 * Zoom, Keap, the numbers) come with their details.
 */
final class EventWorker
{
    public static function minute(Carbon $now): string
    {
        if (! Schema::hasTable('vd_events')) {
            return 'no table';
        }
        $over = 0;
        $events = VdEvent::active()->where('status', 'planned')->where('startsAt', '<=', $now->copy()->timezone('Asia/Manila'))->limit(50)->get();
        foreach ($events as $event) {
            $end = $event->endsAt();
            if (! $end || $end->gt($now)) {
                continue;
            }
            $event->status = 'done';
            if (EventPlanner::steps($event)['report']['state'] === 'waiting') {
                EventPlanner::setStep($event, 'report', 'waiting', $event->replayUrl
                    ? 'The event is over and its replay is in.'
                    : 'The event is over. Add the replay\'s link once it is ready.');
            }
            $event->save();
            $over++;
        }

        return $over ? $over . ' event(s) over' : 'nothing to do';
    }
}
