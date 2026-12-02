<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Studio\StudioBaseController;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StudioSetting;
use App\Services\Meet\MeetRooms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The host's browser records the meeting; these keep the server's row of it:
 * begin (when Record is pressed), update (status, length, who spoke when,
 * where each picture sat), attach (the finished video, and an audio-only
 * copy for transcription, once uploaded to the Studio library). Attaching
 * queues the transcription; meet:run does the rest (transcript, AI clips).
 */
class MeetRecordController extends StudioBaseController
{
    private const STATUSES = ['recording', 'saving', 'uploading', 'ready', 'failed'];

    /** {code, title?, startedAtMs, width, height} → {id, status, url} */
    public function begin(Request $request)
    {
        $v = Validator::make($request->all(), [
            'code' => 'required|string|max:16',
            'title' => 'nullable|string|max:150',
            'startedAtMs' => 'nullable|integer|min:0',
            'width' => 'nullable|integer|min:16|max:7680',
            'height' => 'nullable|integer|min:16|max:7680',
        ], ['code.required' => 'Which meeting is this recording of?']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if (! MeetRooms::installed()) {
            return $this->fail('Meet is not installed on this server yet (php artisan migrate).', 503);
        }
        $room = MeetRoom::active()->where('code', (string) $request->input('code'))->first();
        if (! $room) {
            return $this->fail('That meeting was not found (its link may have been replaced).', 404);
        }
        try {
            $title = MeetRooms::clean($request->input('title'), 150) ?: mb_substr($room->title . ' · ' . now()->format('M j, Y'), 0, 150);
            $rec = MeetRecording::create([
                'roomId' => $room->id,
                'usersId' => $this->uid(),
                'title' => $title,
                'status' => 'recording',
                'startedAtMs' => (int) ($request->input('startedAtMs') ?: MeetRooms::nowMs()),
                'width' => $request->filled('width') ? (int) $request->input('width') : null,
                'height' => $request->filled('height') ? (int) $request->input('height') : null,
                'transcriptStatus' => 'none',
                'aiStatus' => 'none',
                'delete_status' => 'active',
            ]);
        } catch (\Throwable $e) {
            return $this->fail(\App\Services\Studio\StudioErrors::say($e, 'The recording could not be started on the server.'), 500);
        }

        return $this->ok($this->answer($rec), 'Recording started.');
    }

    /** {id, status?, durationMs?, speakers?, layout?, error?} */
    public function update(Request $request)
    {
        $rec = $this->own($request->input('id'));
        if (! $rec) {
            return $this->fail('Recording not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'status' => 'nullable|in:' . implode(',', self::STATUSES),
            'durationMs' => 'nullable|integer|min:0|max:86400000',
            'width' => 'nullable|integer|min:16|max:7680',
            'height' => 'nullable|integer|min:16|max:7680',
            'error' => 'nullable|string|max:2000',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $fields = [];
        $status = $request->input('status');
        if ($status) {
            if ($status === 'ready' && ! $rec->mediaId) {
                return $this->fail('Attach the video first.');
            }
            $fields['status'] = $status;
        }
        if ($request->filled('durationMs')) {
            $fields['durationMs'] = (int) $request->input('durationMs');
        }
        foreach (['width', 'height'] as $k) {
            if ($request->filled($k)) {
                $fields[$k] = (int) $request->input($k);
            }
        }
        foreach (['speakers' => 4194304, 'layout' => 4194304] as $k => $max) {
            if (! $request->has($k)) {
                continue;
            }
            $value = $request->input($k);
            if (is_string($value)) {
                $value = json_decode($value, true);
            }
            if ($value !== null && ! is_array($value)) {
                return $this->fail('The ' . $k . ' are JSON.');
            }
            $json = $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== null && strlen($json) > $max) {
                return $this->fail('The ' . $k . ' are too long.', 413);
            }
            $fields[$k] = $json;
        }
        if ($request->has('error')) {
            $fields['error'] = MeetRooms::clean($request->input('error'), 2000, true) ?: null;
        }
        if ($fields) {
            $rec->forceFill($fields)->save();
        }

        return $this->ok($this->answer($rec), 'Saved.');
    }

    /** {id, kind: video|audio, mediaId}: a ready file of the admin's library → the recording's video or audio. */
    public function attach(Request $request)
    {
        $rec = $this->own($request->input('id'));
        if (! $rec) {
            return $this->fail('Recording not found.', 404);
        }
        $kind = is_string($request->input('kind')) ? $request->input('kind') : '';
        if (! in_array($kind, ['video', 'audio'], true)) {
            return $this->fail('Attach a video or an audio file.');
        }
        $media = $this->ownMedia($request->input('mediaId'));
        if (! $media || $media->status !== 'ready') {
            return $this->fail('That file is not in your library (or has not finished uploading).', 404);
        }
        if ($media->kind !== $kind && ! ($kind === 'audio' && $media->kind === 'video')) {
            return $this->fail('That file is ' . ($media->kind === 'image' ? 'a picture' : 'an ' . $media->kind . ' file') . ', not ' . ($kind === 'video' ? 'a video' : 'audio') . '.');
        }

        $fields = [];
        if ($kind === 'video') {
            $fields = [
                'mediaId' => $media->id,
                'status' => 'ready',
                'error' => null,
                'durationMs' => $rec->durationMs ?: (int) $media->durationMs,
                'width' => $rec->width ?: $media->width,
                'height' => $rec->height ?: $media->height,
            ];
        } else {
            $fields['audioMediaId'] = $media->id;
        }
        $hasAudio = $kind === 'audio' || $rec->audioMediaId;
        if (($kind === 'audio' || ! $hasAudio) && ! in_array($rec->transcriptStatus, ['queued', 'running', 'done'], true) && $this->autoTranscribe($rec)) {
            $fields['transcriptStatus'] = 'queued';
            $fields['transcriptError'] = null;
        }
        $rec->forceFill($fields)->save();

        return $this->ok($this->answer($rec), $kind === 'video' ? 'The recording is saved.' : 'The audio is saved.');
    }

    // ------------------------------------------------------------------

    private function own($id): ?MeetRecording
    {
        if (! $id || ! MeetRooms::installed()) {
            return null;
        }

        return MeetRecording::active()->forUser($this->uid())->where('id', (int) $id)->first();
    }

    /**
     * Transcribe (and find reel clips) after each recording: the room's own
     * "autoClips" switch and the Meetings page's "auto clips" setting both on.
     * When off, the recording page's Transcribe button still does it.
     */
    private function autoTranscribe(MeetRecording $rec): bool
    {
        $room = MeetRoom::find($rec->roomId);
        if ($room && ! $room->settingsArray()['autoClips']) {
            return false;
        }

        return StudioSetting::get('meet.ai.autoClips', '1') !== '0';
    }

    private function answer(MeetRecording $rec): array
    {
        return [
            'id' => $rec->id,
            'status' => $rec->status,
            'transcriptStatus' => $rec->transcriptStatus,
            'url' => route('meet-recording.show', ['id' => $rec->id]),
        ];
    }
}
