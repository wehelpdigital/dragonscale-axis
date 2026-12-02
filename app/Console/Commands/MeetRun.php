<?php

namespace App\Console\Commands;

use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSignal;
use App\Services\Meet\MeetRooms;
use Illuminate\Console\Command;

/**
 * Meet's server-side work, every minute (App\Console\Kernel):
 *   - WebRTC signals older than 10 minutes are pruned (they are only needed
 *     while two browsers connect);
 *   - people in a room or its lobby who stopped polling 2 minutes ago are
 *     marked gone ("Ana left");
 *   - live rooms with nobody in them for 10 minutes go idle (the next one in
 *     starts a new session), and a recording still marked "recording" there
 *     is marked failed: no browser can still be recording it;
 *   - then the recordings' transcripts and AI clips (App\Services\Meet\MeetPost).
 */
class MeetRun extends Command
{
    protected $signature = 'meet:run';

    protected $description = 'Meet: prune old signals, mark people who left, idle empty rooms, transcribe recordings and find clips';

    public function handle(): int
    {
        if (! MeetRooms::installed()) {
            $this->warn('The Meet tables are not installed (php artisan migrate).');

            return self::SUCCESS;
        }

        try {
            $this->housekeeping();
        } catch (\Throwable $e) {
            report($e);
            $this->error('Housekeeping failed: ' . $e->getMessage());
        }

        if (class_exists(\App\Services\Meet\MeetPost::class)) {
            try {
                \App\Services\Meet\MeetPost::run($this);
            } catch (\Throwable $e) {
                report($e);
                $this->error('Transcripts / clips failed: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    private function housekeeping(): void
    {
        $now = now();

        $signals = MeetSignal::where(fn ($q) => $q->where('createdAt', '<', $now->copy()->subMinutes(10))->orWhereNull('createdAt'))->delete();

        $stale = MeetParticipant::whereIn('status', ['in', 'waiting'])
            ->where(fn ($q) => $q->where('lastSeenAt', '<', $now->copy()->subMinutes(2))->orWhereNull('lastSeenAt'))
            ->get(['id', 'roomId', 'name', 'status']);
        foreach ($stale as $p) {
            $wasIn = $p->status === 'in';
            $p->forceFill(['status' => 'left', 'leftAt' => $now])->save();
            if ($wasIn) {
                MeetRooms::system((int) $p->roomId, $p->name . ' left');
            }
        }

        $idled = 0;
        $failed = 0;
        $live = MeetRoom::where('status', 'live')->pluck('id')->all();
        if ($live) {
            $seen = MeetParticipant::whereIn('roomId', $live)->selectRaw('roomId, max(lastSeenAt) as seen')->groupBy('roomId')->pluck('seen', 'roomId')->all();
            $cut = $now->copy()->subMinutes(10);
            $idle = array_values(array_filter($live, function ($id) use ($seen, $cut) {
                return empty($seen[$id]) || \Illuminate\Support\Carbon::parse($seen[$id], config('app.timezone'))->lt($cut);
            }));
            if ($idle) {
                $idled = MeetRoom::whereIn('id', $idle)->where('status', 'live')->update(['status' => 'idle', 'updated_at' => $now]);
                $failed = MeetRecording::whereIn('roomId', $idle)->where('status', 'recording')->update([
                    'status' => 'failed',
                    'error' => 'The meeting page closed before the recording was saved.',
                    'updated_at' => $now,
                ]);
            }
        }

        $this->info('Pruned ' . $signals . ' signal(s), marked ' . $stale->count() . ' person(s) gone, idled ' . $idled . ' room(s)' . ($failed ? ', ' . $failed . ' unsaved recording(s) failed' : '') . '.');
    }
}
