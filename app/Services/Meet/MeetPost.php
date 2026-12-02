<?php

namespace App\Services\Meet;

use App\Models\MeetRecording;
use App\Models\StudioSetting;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * After a recording: its transcript, then its AI clip ideas and show notes.
 * Run by meet:run every minute; one transcript and one AI job per run (each
 * can take minutes). A job is claimed with one conditional update, so two
 * runs never do the same one; a job left "running" for 30 minutes (a run
 * that died) is queued again.
 */
class MeetPost
{
    public const STUCK_MINUTES = 30;

    public static function run(?Command $cmd = null): void
    {
        if (! Schema::hasTable('meet_recordings')) {
            return;
        }
        $say = function (string $line) use ($cmd) {
            if ($cmd) {
                $cmd->line($line);
            }
        };
        @set_time_limit(0);

        $stuck = now('Asia/Manila')->subMinutes(self::STUCK_MINUTES)->format('Y-m-d H:i:s');
        $n = MeetRecording::active()->where('transcriptStatus', 'running')->where('updated_at', '<', $stuck)->update(['transcriptStatus' => 'queued']);
        $n += MeetRecording::active()->where('aiStatus', 'running')->where('updated_at', '<', $stuck)->update(['aiStatus' => 'queued']);
        if ($n) {
            $say('Meet: queued ' . $n . ' stuck job(s) again.');
        }

        // ---- one transcript
        $rec = self::claim('transcriptStatus');
        if ($rec) {
            $say('Meet: transcribing recording #' . $rec->id . '…');
            try {
                $result = MeetTranscriber::transcribe($rec);
                $rec->forceFill([
                    'transcript' => json_encode($result['segments'], JSON_UNESCAPED_UNICODE),
                    'transcriptSource' => $result['source'],
                    'transcriptStatus' => 'done',
                    'transcriptError' => null,
                ])->save();
                $say('Meet: transcript #' . $rec->id . ' done (' . count($result['segments']) . ' segments, ' . $result['source'] . ').');
                if (self::autoClips($rec)) {
                    $rec->forceFill(['aiStatus' => 'queued', 'aiError' => null])->save();
                }
            } catch (\Throwable $e) {
                $rec->forceFill([
                    'transcriptStatus' => 'failed',
                    'transcriptError' => mb_substr(StudioErrors::say($e, 'The transcript could not be made. Try again.'), 0, 2000),
                ])->save();
                $say('Meet: transcript #' . $rec->id . ' failed.');
            }
        }

        // ---- one AI job (clip ideas + show notes)
        $rec = self::claim('aiStatus');
        if ($rec) {
            $say('Meet: finding clips for recording #' . $rec->id . '…');
            $errors = [];
            try {
                $clips = MeetClipFinder::clips($rec);
                $say('Meet: ' . count($clips) . ' clip idea(s).');
            } catch (\Throwable $e) {
                $errors[] = 'Clips: ' . StudioErrors::say($e, 'the clip ideas could not be made.');
            }
            try {
                $notes = MeetClipFinder::notes($rec);
                $rec->forceFill(['notes' => json_encode($notes, JSON_UNESCAPED_UNICODE)]);
            } catch (\Throwable $e) {
                $errors[] = 'Show notes: ' . StudioErrors::say($e, 'the show notes could not be written.');
            }
            $rec->forceFill([
                'aiStatus' => $errors ? 'failed' : 'done',
                'aiError' => $errors ? mb_substr(implode(' ', $errors), 0, 2000) : null,
            ])->save();
            $say('Meet: AI #' . $rec->id . ($errors ? ' failed: ' . implode(' ', $errors) : ' done.'));
        }
    }

    /** Should a new transcript go on to AI clips by itself? */
    public static function autoClips(MeetRecording $rec): bool
    {
        if ($rec->aiStatus === 'running' || StudioSetting::get('meet.ai.autoClips', '1') === '0' || ! StudioText::available()) {
            return false;
        }
        $room = $rec->room;

        return $room ? (bool) ($room->settingsArray()['autoClips'] ?? true) : true;
    }

    /** The oldest recording queued for $column, now marked running (or null). */
    private static function claim(string $column): ?MeetRecording
    {
        $ids = MeetRecording::active()->where($column, 'queued')->orderBy('updated_at')->orderBy('id')->limit(5)->pluck('id');
        foreach ($ids as $id) {
            $won = MeetRecording::where('id', $id)->where($column, 'queued')
                ->update([$column => 'running', 'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
            if ($won) {
                return MeetRecording::find($id);
            }
        }

        return null;
    }
}
