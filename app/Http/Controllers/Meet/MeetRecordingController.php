<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetClip;
use App\Models\MeetRecording;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioProject;
use App\Services\Meet\MeetClipFinder;
use App\Services\Meet\MeetEdit;
use App\Services\Meet\MeetTranscriber;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * A meeting's recordings after the meeting: the list, and one recording's
 * page (player, transcript, AI clip ideas, show notes, publishing). Reels
 * are cut and laid out in the browser (public/meet-app/js/meet-recording.js)
 * and open in the Studio editor. Every row is the signed-in admin's own.
 */
class MeetRecordingController extends Controller
{
    public function index()
    {
        $rows = $this->rows();

        return view('meet.recordings', [
            'rows' => $rows,
            'config' => [
                'routes' => ['list' => route('meet-recordings.data'), 'show' => route('meet-recording.show'), 'rooms' => route('meet.index')],
                'rows' => $rows,
            ],
        ]);
    }

    /** JSON: the list (?room= for one room's). */
    public function list(Request $request)
    {
        return $this->ok($this->rows($request->filled('room') ? (int) $request->query('room') : null));
    }

    public function show(Request $request)
    {
        $rec = $this->own($request->query('id'));
        if (! $rec) {
            return redirect()->route('meet-recordings.index')->with('error', 'That recording was not found.');
        }

        return view('meet.recording', [
            'rec' => $rec,
            'config' => [
                'id' => $rec->id,
                'routes' => [
                    'data' => route('meet-recording.data'),
                    'action' => route('meet-recording.action'),
                    'clipSave' => route('meet-clip.save'),
                    'clipAction' => route('meet-clip.action'),
                    'list' => route('meet-recordings.index'),
                ],
                'studio' => $this->studio(),
            ],
        ]);
    }

    /**
     * "Edit a copy": the editor page (pieces split, removed and moved, muted parts, blurred boxes), the
     * copy made in this browser (public/meet-app/js/meet-recording-edit.js).
     * It loads the recording through `data` like the recording page.
     */
    public function editor(Request $request)
    {
        $rec = $this->own($request->query('id'));
        if (! $rec) {
            return redirect()->route('meet-recordings.index')->with('error', 'That recording was not found.');
        }

        return view('meet.recording-edit', [
            'rec' => $rec,
            'config' => [
                'id' => $rec->id,
                'routes' => [
                    'data' => route('meet-recording.data'),
                    'save' => route('meet-recording-edit.save'),
                    'action' => route('meet-recording.action'),
                    'back' => route('meet-recording.show', ['id' => $rec->id]),
                    'list' => route('meet-recordings.index'),
                ],
                'studio' => $this->studio(),
                // maxBytes: the library's video limit; a long copy gets a lower bitrate so it still fits
                'limits' => ['items' => MeetEdit::MAX_ITEMS, 'minBox' => MeetEdit::MIN_BOX, 'slack' => MeetEdit::SLACK, 'maxBytes' => (int) config('studio.upload.max_bytes.meet_video', config('studio.upload.max_bytes.video'))],
            ],
        ]);
    }

    /** {id, edit}: saves the draft edit (the editor autosaves). */
    public function editSave(Request $request)
    {
        $rec = $this->own($request->input('id'));
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        try {
            $edit = MeetEdit::clean($request->input('edit'), $this->lengthOf($rec));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The edit could not be saved. Try again.'));
        }
        $rec->forceFill(['edit' => json_encode($edit, JSON_UNESCAPED_UNICODE)])->save();

        return $this->ok([
            'edit' => $edit,
            'keptSec' => round(MeetEdit::keptLength($edit['pieces'], $this->lengthOf($rec)), 3),
        ], 'Saved');
    }

    /** JSON: everything the recording page shows and needs. */
    public function data(Request $request)
    {
        $rec = $this->own($request->query('id'));
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }

        return $this->ok($this->payload($rec));
    }

    /**
     * {id, action: transcribe|findClips|notes|rename|public|private|delete
     *  |edited (mediaId, edit?)|useEdit (on)|dropEdit, title?}
     */
    public function action(Request $request)
    {
        $rec = $this->own($request->input('id'));
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        $action = (string) $request->input('action');

        if ($action === 'transcribe') {
            if ($rec->transcriptStatus === 'running') {
                return $this->fail('The transcript is being made right now.');
            }
            if (! MeetTranscriber::sourceMedia($rec) && MeetTranscriber::captions($rec)->isEmpty()) {
                return $this->fail('There is no file (or live captions) to transcribe yet.');
            }
            $rec->forceFill(['transcriptStatus' => 'queued', 'transcriptError' => null])->save();

            return $this->ok($this->statuses($rec), 'The transcript is queued. It starts within a minute.');
        }

        if ($action === 'findClips') {
            if (! $this->hasTranscript($rec)) {
                return $this->fail('Make the transcript first.');
            }
            if (! StudioText::available()) {
                return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
            }
            if ($rec->aiStatus === 'running') {
                return $this->fail('The AI is reading this recording right now.');
            }
            $rec->forceFill(['aiStatus' => 'queued', 'aiError' => null])->save();

            return $this->ok($this->statuses($rec), 'The AI will look for clips within a minute.');
        }

        if ($action === 'notes') {
            if (! $this->hasTranscript($rec)) {
                return $this->fail('Make the transcript first.');
            }
            if (! StudioText::available()) {
                return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
            }
            @set_time_limit(180);
            try {
                $notes = MeetClipFinder::notes($rec);
            } catch (\Throwable $e) {
                return $this->fail(StudioErrors::say($e, 'The show notes could not be written. Try again.'), 502);
            }
            $rec->forceFill(['notes' => json_encode($notes, JSON_UNESCAPED_UNICODE)])->save();

            return $this->ok(['notes' => $notes], 'Show notes written');
        }

        if ($action === 'rename') {
            $title = trim((string) $request->input('title'));
            if ($title === '' || mb_strlen($title) > 150) {
                return $this->fail('Give the recording a title of up to 150 characters.');
            }
            $rec->forceFill(['title' => $title])->save();

            return $this->ok(['title' => $title], 'Renamed');
        }

        if ($action === 'public') {
            if (! $this->video($rec)) {
                return $this->fail('The video is not in the library yet, so there is nothing to show.');
            }
            if (! $rec->publicToken) {
                do {
                    $token = Str::random(32);
                } while (MeetRecording::where('publicToken', $token)->exists());
                $rec->publicToken = $token;
            }
            $rec->isPublic = true;
            $rec->save();

            return $this->ok($this->publicInfo($rec), 'The episode page is public');
        }

        if ($action === 'private') {
            $rec->forceFill(['isPublic' => false])->save();

            return $this->ok($this->publicInfo($rec), 'The episode page is private again');
        }

        if ($action === 'edited') {
            // the copy made in the editor: an own, ready video in the library
            $media = $request->filled('mediaId')
                ? StudioMedia::active()->forUser($this->uid())->where('id', (int) $request->input('mediaId'))->where('status', 'ready')->first()
                : null;
            if (! $media || $media->kind !== 'video') {
                return $this->fail('That file is not in your library.', 404);
            }
            $edit = MeetEdit::of($rec) ?: MeetEdit::blank();
            if ($request->has('edit')) {
                try {
                    $edit = MeetEdit::clean($request->input('edit'), $this->lengthOf($rec));
                } catch (\Throwable $e) {
                    return $this->fail(StudioErrors::say($e, 'The edit could not be saved. Try again.'));
                }
            }
            // the pieces it was made with: the episode page moves chapter and transcript times through them
            if (! $edit['pieces']) {
                $edit['pieces'] = MeetEdit::piecesFromCuts($edit['cuts'], $this->lengthOf($rec));
            }
            $media->forceFill(['meta' => array_merge((array) $media->meta, ['meetRecordingId' => $rec->id, 'meetPieces' => $edit['pieces'], 'meetCuts' => $edit['cuts']])])->save();
            $rec->forceFill([
                'edit' => json_encode($edit, JSON_UNESCAPED_UNICODE),
                'editedMediaId' => $media->id,
                'editedAt' => now(),
            ])->save();

            return $this->ok($this->editInfo($rec), 'The edited copy is saved');
        }

        if ($action === 'useEdit') {
            $on = $request->boolean('on');
            if ($on && ! $this->editedVideo($rec)) {
                return $this->fail('Make the edited copy first.');
            }
            $rec->forceFill(['episodeUsesEdit' => $on])->save();

            return $this->ok($this->editInfo($rec), $on ? 'The episode page plays the edited copy' : 'The episode page plays the original again');
        }

        if ($action === 'dropEdit') {
            // unlinks the copy only: it stays in the Studio library, the original is untouched, the draft stays
            $rec->forceFill(['editedMediaId' => null, 'editedAt' => null, 'episodeUsesEdit' => false])->save();

            return $this->ok($this->editInfo($rec), 'The copy was removed from this recording (it stays in the Studio library)');
        }

        if ($action === 'delete') {
            // the video and audio stay in the Studio library
            MeetClip::active()->where('recordingId', $rec->id)->update(['delete_status' => 'deleted']);
            $rec->forceFill(['delete_status' => 'deleted', 'isPublic' => false])->save();

            return $this->ok(['redirect' => route('meet-recordings.index')], 'Recording removed (its video stays in the Studio library)');
        }

        return $this->fail('Unknown action.');
    }

    /** {recordingId, id?, startSec, endSec, title, hook, caption, hashtags} */
    public function clipSave(Request $request)
    {
        $v = Validator::make($request->all(), [
            'recordingId' => 'required|integer',
            'id' => 'nullable|integer',
            'startSec' => 'required|numeric|min:0',
            'endSec' => 'required|numeric|gt:startSec',
            'title' => 'nullable|string|max:150',
            'hook' => 'nullable|string|max:200',
            'caption' => 'nullable|string|max:5000',
            'hashtags' => 'nullable|string|max:255',
        ], [
            'startSec.required' => 'Give the clip a start time.',
            'endSec.required' => 'Give the clip an end time.',
            'endSec.gt' => 'The clip has to end after it starts.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $rec = $this->own($request->input('recordingId'));
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        $start = round((float) $request->input('startSec'), 2);
        $end = round((float) $request->input('endSec'), 2);
        if ($rec->durationMs > 0 && $end > $rec->durationMs / 1000 + 0.5) {
            return $this->fail('The clip ends after the recording does (' . MeetTranscriber::clock($rec->durationMs / 1000) . ').');
        }
        if ($end - $start < 1) {
            return $this->fail('A clip has to be at least a second long.');
        }
        if ($end - $start > 180) {
            return $this->fail('A clip can be at most 3 minutes long.');
        }
        $fields = [
            'startSec' => $start,
            'endSec' => $end,
            'title' => trim((string) $request->input('title')) ?: null,
            'hook' => trim((string) $request->input('hook')) ?: null,
            'caption' => trim((string) $request->input('caption')) ?: null,
            'hashtags' => MeetClipFinder::hashtags((string) $request->input('hashtags')) ?: null,
        ];

        if ($request->filled('id')) {
            $clip = MeetClip::active()->forUser($this->uid())->where('recordingId', $rec->id)->where('id', (int) $request->input('id'))->first();
            if (! $clip) {
                return $this->fail('That clip was not found.', 404);
            }
            // an edited idea is the admin's own now: a new AI pass keeps it
            $clip->forceFill($fields + ['source' => 'manual'])->save();

            return $this->ok($this->clipRow($clip), 'Clip saved');
        }

        $clip = MeetClip::create($fields + [
            'recordingId' => $rec->id,
            'usersId' => $this->uid(),
            'source' => 'manual',
            'status' => 'idea',
            'delete_status' => 'active',
        ]);

        return $this->ok($this->clipRow($clip), 'Clip added');
    }

    /** {id, action: delete|made, mediaId?, projectId?} */
    public function clipAction(Request $request)
    {
        $clip = MeetClip::active()->forUser($this->uid())->where('id', (int) $request->input('id'))->first();
        if (! $clip || ! $this->own($clip->recordingId)) {
            return $this->fail('That clip was not found.', 404);
        }
        $action = (string) $request->input('action');
        if ($action === 'delete') {
            $clip->forceFill(['delete_status' => 'deleted'])->save();

            return $this->ok(null, 'Clip removed');
        }
        if ($action === 'made') {
            $fields = ['status' => 'made'];
            if ($request->filled('mediaId')) {
                $media = StudioMedia::active()->forUser($this->uid())->where('id', (int) $request->input('mediaId'))->first();
                if (! $media) {
                    return $this->fail('That file is not in your library.', 404);
                }
                $fields['mediaId'] = $media->id;
            }
            if ($request->filled('projectId')) {
                $project = StudioProject::active()->forUser($this->uid())->where('id', (int) $request->input('projectId'))->first();
                if (! $project) {
                    return $this->fail('That project was not found.', 404);
                }
                $fields['projectId'] = $project->id;
            }
            $clip->forceFill($fields)->save();

            return $this->ok($this->clipRow($clip), 'Reel made');
        }

        return $this->fail('Unknown action.');
    }

    // ------------------------------------------------------------------

    private function uid(): int
    {
        return (int) Auth::id();
    }

    private function own($id): ?MeetRecording
    {
        return $id ? MeetRecording::active()->forUser($this->uid())->where('id', (int) $id)->first() : null;
    }

    private function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function hasTranscript(MeetRecording $rec): bool
    {
        return (bool) $rec->json('transcript');
    }

    private function video(MeetRecording $rec): ?StudioMedia
    {
        return $rec->mediaId ? StudioMedia::active()->where('id', $rec->mediaId)->where('status', 'ready')->first() : null;
    }

    /** The edited copy, while it is still a ready file in the owner's library. */
    private function editedVideo(MeetRecording $rec): ?StudioMedia
    {
        return $rec->editedMediaId
            ? StudioMedia::active()->where('usersId', $rec->usersId)->where('id', $rec->editedMediaId)->where('status', 'ready')->first()
            : null;
    }

    /** The recording's length in seconds (the longer of the clock and the file; edits are checked against it). */
    private function lengthOf(MeetRecording $rec): float
    {
        $video = $this->video($rec);

        return max((int) $rec->durationMs, (int) ($video ? $video->durationMs : 0)) / 1000;
    }

    /** The draft edit and the copy, for the recording page and the editor. */
    private function editInfo(MeetRecording $rec, ?StudioBrand $brand = null): array
    {
        $copy = $this->editedVideo($rec);
        if (! $brand) {
            $room = $rec->room;
            $brand = $room && $room->brandId ? StudioBrand::active()->find($room->brandId) : null;
        }
        $row = null;
        if ($copy) {
            $row = [
                'id' => $copy->id,
                'url' => $copy->fileUrl(),
                'downloadUrl' => route('studio-media.file', ['id' => $copy->id, 'download' => 1]),
                'durationMs' => (int) $copy->durationMs,
                'thumb' => $copy->thumbUrl(),
                'sizeBytes' => (int) $copy->sizeBytes,
                'name' => $copy->name,
                'width' => $copy->width,
                'height' => $copy->height,
            ];
        }

        return [
            'edit' => MeetEdit::of($rec),
            'editedMedia' => $row,
            'editedAt' => $copy && $rec->editedAt ? $rec->editedAt->timezone('Asia/Manila')->format('M j, Y g:i A') : null,
            'episodeUsesEdit' => (bool) $rec->episodeUsesEdit && (bool) $copy,
            'editLinks' => [
                'edit' => route('meet-recording-edit.index', ['id' => $rec->id]),
                'editedScheduler' => $copy ? route('studio-scheduler.index', array_filter(['media' => $copy->id, 'brand' => $brand?->id])) : null,
            ],
        ];
    }

    /** The list rows, newest first. */
    private function rows(?int $roomId = null): array
    {
        $q = MeetRecording::active()->forUser($this->uid())->with(['room', 'media'])
            ->withCount([
                'clips as clipCount' => fn ($c) => $c->where('delete_status', 'active'),
                'clips as madeCount' => fn ($c) => $c->where('delete_status', 'active')->where('status', 'made'),
            ]);
        if ($roomId) {
            $q->where('roomId', $roomId);
        }

        return $q->orderByDesc('id')->limit(300)->get()->map(function (MeetRecording $r) {
            $media = $r->media && $r->media->delete_status === 'active' ? $r->media : null;

            return [
                'id' => $r->id,
                'title' => $r->title,
                'status' => $r->status,
                'startedAtMs' => (int) $r->startedAtMs,
                'durationMs' => (int) $r->durationMs,
                'date' => $this->when($r),
                'room' => $r->room ? ['id' => $r->room->id, 'title' => $r->room->title] : null,
                'thumb' => $media ? $media->thumbUrl() : null,
                'transcriptStatus' => $r->transcriptStatus,
                'aiStatus' => $r->aiStatus,
                'clips' => (int) $r->clipCount,
                'made' => (int) $r->madeCount,
                'isPublic' => (bool) $r->isPublic,
                'url' => route('meet-recording.show', ['id' => $r->id]),
            ];
        })->values()->all();
    }

    private function when(MeetRecording $r): string
    {
        $at = $r->startedAtMs > 0
            ? \Carbon\Carbon::createFromTimestampMs((int) $r->startedAtMs)->timezone('Asia/Manila')
            : $r->created_at;

        return $at ? $at->format('M j, Y g:i A') : '';
    }

    private function statuses(MeetRecording $r): array
    {
        return [
            'transcriptStatus' => $r->transcriptStatus,
            'transcriptError' => $r->transcriptError,
            'aiStatus' => $r->aiStatus,
            'aiError' => $r->aiError,
        ];
    }

    private function publicInfo(MeetRecording $r): array
    {
        $url = $r->publicToken ? route('meet-public.episode', ['e' => $r->publicToken]) : null;

        return [
            'isPublic' => (bool) $r->isPublic,
            'publicUrl' => $r->isPublic ? $url : null,
            'embed' => $r->isPublic && $url
                ? '<iframe src="' . e($url . '&embed=1') . '" title="' . e($r->title) . '" style="width:100%;aspect-ratio:16/9;border:0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen loading="lazy"></iframe>'
                : null,
        ];
    }

    private function clipRow(MeetClip $c): array
    {
        return [
            'id' => $c->id,
            'startSec' => (float) $c->startSec,
            'endSec' => (float) $c->endSec,
            'title' => $c->title,
            'hook' => $c->hook,
            'caption' => $c->caption,
            'hashtags' => $c->hashtags,
            'score' => $c->score,
            'reason' => $c->reason,
            'source' => $c->source,
            'status' => $c->status,
            'mediaId' => $c->mediaId,
            'projectId' => $c->projectId,
            'editorUrl' => $c->projectId ? route('studio-editor.index', ['id' => $c->projectId]) : null,
        ];
    }

    private function mediaRow(?StudioMedia $m): ?array
    {
        if (! $m) {
            return null;
        }

        return [
            'id' => $m->id,
            'url' => $m->fileUrl(),
            'downloadUrl' => route('studio-media.file', ['id' => $m->id, 'download' => 1]),
            'thumb' => $m->thumbUrl(),
            'name' => $m->name,
            'mime' => $m->mime,
            'sizeBytes' => (int) $m->sizeBytes,
            'width' => $m->width,
            'height' => $m->height,
            'durationMs' => (int) $m->durationMs,
        ];
    }

    private function studio(): array
    {
        return [
            'routes' => [
                'uploadStart' => route('studio-upload.start'),
                'uploadChunk' => route('studio-upload.chunk'),
                'uploadFinish' => route('studio-upload.finish'),
                'uploadAbort' => route('studio-upload.abort'),
            ],
            // plain links, like the Studio's: the AAC encoder imports ./mediabunny.min.js itself,
            // and a second copy of Mediabunny (another ?v=) would not see the encoder it registers
            'mediabunnyUrl' => asset('studio-app/vendor/mediabunny.min.js'),
            'aacEncoderUrl' => asset('studio-app/vendor/mediabunny-aac-encoder.min.js'),
        ];
    }

    private function payload(MeetRecording $rec): array
    {
        $room = $rec->room;
        $brand = $room && $room->brandId ? StudioBrand::active()->find($room->brandId) : null;
        $themeId = ($room ? $room->themeId : null) ?: ($brand ? $brand->themeId : null);
        $video = $this->video($rec);
        $audio = $rec->audioMediaId ? StudioMedia::active()->where('id', $rec->audioMediaId)->where('status', 'ready')->first() : null;
        $speakers = $rec->json('speakers') ?: [];
        $clips = MeetClip::active()->where('recordingId', $rec->id)->orderBy('startSec')->get();
        $edit = $this->editInfo($rec, $brand);

        return [
            'recording' => array_merge([
                'id' => $rec->id,
                'title' => $rec->title,
                'status' => $rec->status,
                'error' => $rec->error,
                'startedAtMs' => (int) $rec->startedAtMs,
                'durationMs' => (int) $rec->durationMs,
                'date' => $this->when($rec),
                'width' => $rec->width,
                'height' => $rec->height,
                'transcriptSource' => $rec->transcriptSource,
            ], $this->statuses($rec), $this->publicInfo($rec)),
            'video' => $this->mediaRow($video),
            'audio' => $this->mediaRow($audio),
            'speakers' => ['names' => (object) ((array) ($speakers['names'] ?? [])), 'track' => array_values((array) ($speakers['track'] ?? []))],
            'layout' => array_values((array) ($rec->json('layout') ?: [])),
            'transcript' => array_values((array) ($rec->json('transcript') ?: [])),
            'notes' => $rec->json('notes'),
            'clips' => $clips->map(fn ($c) => $this->clipRow($c))->values()->all(),
            'room' => $room ? ['id' => $room->id, 'title' => $room->title, 'brandId' => $room->brandId, 'code' => $room->code] : null,
            'brand' => $brand ? ['id' => $brand->id, 'name' => $brand->name, 'themeId' => $brand->themeId] : null,
            'themeId' => $themeId,
            'links' => [
                'editorBase' => route('studio-editor.index'),
                'scheduler' => route('studio-scheduler.index', array_filter(['media' => $video?->id, 'brand' => $brand?->id])),
                'projectCreate' => route('studio-project.create'),
                'editorSave' => route('studio-editor.save'),
                'list' => route('meet-recordings.index'),
                'edit' => $edit['editLinks']['edit'],
                'editedScheduler' => $edit['editLinks']['editedScheduler'],
            ],
            // "Edit a copy": the draft (times of the original) and the copy made from it
            'edit' => $edit['edit'],
            'editedMedia' => $edit['editedMedia'],
            'editedAt' => $edit['editedAt'],
            'episodeUsesEdit' => $edit['episodeUsesEdit'],
            'lengthSec' => $this->lengthOf($rec),
            'studio' => $this->studio(),
            'reel' => ['presetKey' => 'reels', 'maxSeconds' => config('studio.presets.reels.maxSeconds')],
            'ai' => [
                'text' => StudioText::available(),
                'transcribe' => MeetTranscriber::provider(),
                'transcribeSetting' => MeetTranscriber::setting(),
            ],
        ];
    }
}
