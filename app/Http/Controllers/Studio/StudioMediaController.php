<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioProject;
use App\Models\StudioUpload;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The library's files: chunked uploads in (recordings, uploads, exports,
 * voiceovers), files out (always through this app, Range-aware), and the
 * signed public link the platforms pull a video from.
 */
class StudioMediaController extends StudioBaseController
{
    /** What each kind may be, by MIME type (never SVG or HTML: these are served back inline). */
    private const MIMES = [
        'video' => ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska', 'video/x-m4v'],
        'image' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'audio' => ['audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/ogg', 'audio/webm', 'audio/flac', 'audio/x-flac', 'audio/opus', 'video/webm', 'application/ogg'],
    ];

    private const EXTS = [
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv', 'video/x-m4v' => 'm4v',
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/wav' => 'wav',
        'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/ogg' => 'ogg', 'audio/webm' => 'webm', 'audio/flac' => 'flac', 'audio/x-flac' => 'flac',
        'audio/opus' => 'opus', 'application/ogg' => 'ogg',
    ];

    public function start(Request $request)
    {
        $v = Validator::make($request->all(), [
            'kind' => 'required|in:video,image,audio',
            'name' => 'required|string|max:190',
            'mime' => 'required|string|max:100',
            'size' => 'required|integer|min:1',
            'source' => 'required|in:record,upload,export,voiceover',
            'projectId' => 'nullable|integer',
            'meta' => 'nullable|array',
        ], ['size.min' => 'The file is empty.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $kind = $request->input('kind');
        $mime = strtolower(trim(explode(';', (string) $request->input('mime'))[0]));
        if (! in_array($mime, self::MIMES[$kind], true)) {
            return $this->fail('This kind of file cannot be used as ' . ($kind === 'image' ? 'a photo' : 'a ' . $kind) . ' (' . $mime . ').');
        }
        $max = (int) config('studio.upload.max_bytes.' . $kind);
        if ((int) $request->input('size') > $max) {
            return $this->fail('That file is too big: the most a ' . ($kind === 'image' ? 'photo' : $kind) . ' can be is ' . round($max / 1048576) . ' MB.');
        }
        $project = $request->filled('projectId') ? $this->ownProject($request->input('projectId')) : null;
        $meta = array_intersect_key((array) $request->input('meta', []), array_flip(['presetKey', 'mode', 'attributions', 'coverMs', 'beat']));
        // music written in the browser (studio-music.js Studio.Beats): its recipe, and no credit owed
        if (array_key_exists('beat', $meta)) {
            $beat = (array) $meta['beat'];
            $meta['beat'] = $kind === 'audio' ? [
                'style' => preg_replace('/[^a-z0-9-]/', '', strtolower(mb_substr((string) ($beat['style'] ?? ''), 0, 20))),
                'seed' => (int) ($beat['seed'] ?? 0),
                'bpm' => max(0, min(300, (int) ($beat['bpm'] ?? 0))),
                'key' => mb_substr(trim(preg_replace('/[^A-Za-z#]+/', ' ', (string) ($beat['key'] ?? ''))), 0, 12),
            ] : null;
            if ($meta['beat']) {
                $meta['license'] = 'Made in the Studio (free, no credit)';
            } else {
                unset($meta['beat']);
            }
        }
        // a reel's cover frame (studio-reel.js), in milliseconds
        if (array_key_exists('coverMs', $meta)) {
            $meta['coverMs'] = max(0, min(600000, (int) $meta['coverMs'])) ?: null;
        }
        // one page of a design of several pages, exported together (2026-12-24): its place and the export it is part of
        $sent = (array) $request->input('meta', []);
        $pages = (int) ($sent['pages'] ?? 0);
        $page = (int) ($sent['page'] ?? 0);
        $exportKey = (string) ($sent['exportKey'] ?? '');
        if ($kind === 'image' && $pages >= 2 && $pages <= StudioProject::MAX_PAGES && $page >= 1 && $page <= $pages && preg_match('/^[A-Za-z0-9_-]{6,40}$/', $exportKey)) {
            $meta += ['pages' => $pages, 'page' => $page, 'exportKey' => $exportKey];
        }
        $meta['originalName'] = mb_substr((string) $request->input('name'), 0, 190);

        $media = StudioMedia::create([
            'usersId' => $this->uid(),
            'projectId' => $project?->id,
            'kind' => $kind,
            'source' => $request->input('source'),
            'name' => mb_substr((string) $request->input('name'), 0, 190),
            'mime' => $mime,
            'sizeBytes' => (int) $request->input('size'),
            'status' => 'uploading',
            'meta' => $meta,
            'delete_status' => 'active',
        ]);
        try {
            $upload = StudioUploads::begin($media, (int) $request->input('size'), self::EXTS[$mime] ?? 'bin');
        } catch (\Throwable $e) {
            // Database and storage errors carry hosts and SQL: logged, never shown (StudioErrors).
            $media->update(['status' => 'failed', 'delete_status' => 'deleted']);

            return $this->fail(StudioErrors::say($e, 'The upload could not be started (a storage or database error, now in the server log). Try again in a moment.'), 500);
        }

        return $this->ok(['uploadKey' => $upload->uploadKey, 'chunkSize' => $upload->chunkSize, 'media' => ['id' => $media->id]]);
    }

    /** One chunk, as the raw request body: ?key=&index= */
    public function chunk(Request $request)
    {
        $upload = $this->ownUpload($request->query('key'));
        if (! $upload) {
            return $this->fail('That upload is not open any more. Start it again.', 404);
        }
        $index = (int) $request->query('index', -1);
        if ($index < 0 || $index >= $upload->totalParts()) {
            return $this->fail('That chunk number is out of range.');
        }
        try {
            $received = StudioUploads::chunk($upload, $index, (string) $request->getContent());
        } catch (\Throwable $e) {
            return StudioErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(StudioErrors::say($e, 'The chunk could not be stored. Trying again usually works.'), 503);
        }

        return $this->ok(['received' => $received]);
    }

    public function finish(Request $request)
    {
        $upload = $this->ownUpload($request->input('key'));
        if (! $upload) {
            return $this->fail('That upload is not open any more. Start it again.', 404);
        }
        $fields = [];
        foreach (['width', 'height'] as $k) {
            $n = (int) $request->input($k);
            if ($n > 0 && $n <= 10000) {
                $fields[$k] = $n;
            }
        }
        $duration = (float) $request->input('duration');
        if ($duration > 0 && $duration < 86400) {
            $fields['durationMs'] = (int) round($duration * 1000);
        }
        try {
            $media = StudioUploads::finish($upload, $fields);
        } catch (\Throwable $e) {
            return StudioErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(StudioErrors::say($e, 'The file could not be completed in storage. Try the upload again.'), 503);
        }
        if ($thumb = StudioStorage::putDataUrl($this->uid(), $request->input('thumb'))) {
            $media->forceFill(['thumbPath' => $thumb])->save();
        }
        if ($media->source === 'export' && $media->projectId) {
            StudioProject::where('id', $media->projectId)->where('usersId', $this->uid())->update(['lastExportId' => $media->id]);
        }

        return $this->ok($media->fresh()->toLibrary(), 'Uploaded');
    }

    public function abort(Request $request)
    {
        $upload = $this->ownUpload($request->input('key'));
        if ($upload) {
            StudioUploads::abort($upload);
        }

        return $this->ok(null, 'Upload stopped');
    }

    /** ?id= (&thumb=1 for the thumbnail, &download=1 to save it, &trash=1 for one in Recently deleted) */
    public function file(Request $request)
    {
        $media = $this->ownMedia($request->query('id'));
        // the Media library shows what is in Recently deleted until its bytes are removed for good
        if (! $media && $request->boolean('trash')) {
            $media = StudioMedia::forUser($this->uid())->where('id', (int) $request->query('id'))->where('delete_status', 'deleted')->first();
            if ($media && \App\Services\Studio\StudioMediaTrash::isPurged($media)) {
                $media = null;
            }
        }
        if (! $media) {
            abort(404);
        }
        if ($request->boolean('thumb')) {
            if (! $media->thumbPath) {
                abort(404);
            }

            return $this->nosniff(StudioStorage::serve($request, $media->thumbPath, 'image/jpeg', null, 'private, max-age=86400'));
        }
        if ($media->status !== 'ready' || ! $media->path) {
            abort(404);
        }
        $download = $request->boolean('download') ? (pathinfo($media->name, PATHINFO_FILENAME) . '.' . $media->extension()) : null;

        return $this->nosniff(StudioStorage::serve($request, $media->path, (string) ($media->mime ?: 'application/octet-stream'), $download, 'private, max-age=86400'));
    }

    /** rename | credit (a sound's credit line) | delete */
    public function action(Request $request)
    {
        $media = $this->ownMedia($request->input('id'));
        if (! $media) {
            return $this->fail('File not found.', 404);
        }
        $action = (string) $request->input('action');
        if ($action === 'rename') {
            $name = trim((string) $request->input('name'));
            if ($name === '' || mb_strlen($name) > 190) {
                return $this->fail('Give the file a name of up to 190 characters.');
            }
            $media->update(['name' => $name]);

            return $this->ok($media->toLibrary(), 'Renamed');
        }
        // the credit a track asks for (one from Audio Library, YouTube's Audio Library, a paid plan...):
        // it goes with the track into every reel and caption, like the free library's
        if ($action === 'credit') {
            if ($media->kind !== 'audio') {
                return $this->fail('Only music and sounds carry a credit line.');
            }
            $credit = trim(preg_replace('/\s+/u', ' ', (string) $request->input('credit')));
            if (mb_strlen($credit) > 400) {
                return $this->fail('Keep the credit line under 400 characters.');
            }
            $meta = (array) $media->meta;
            $meta['attribution'] = $credit !== '' ? $credit : null;
            if ($credit !== '' && empty($meta['license'])) {
                $meta['license'] = 'Credit given';
            }
            $media->update(['meta' => $meta]);

            return $this->ok($media->fresh()->toLibrary(), $credit !== '' ? 'Credit saved' : 'Credit removed');
        }
        if ($action === 'delete') {
            $waiting = StudioPost::active()->forUser($this->uid())->where('mediaId', $media->id)->whereIn('status', ['scheduled', 'publishing'])->count();
            if ($waiting > 0) {
                return $this->fail('A scheduled post still uses this file. Cancel or change that post first.');
            }
            // anything else that must not lose the file (StudioMediaUses)
            $block =\App\Services\Studio\StudioMediaUses::blocking(\App\Services\Studio\StudioMediaUses::of($media));
            if ($block) {
                return $this->fail('This file cannot be deleted here: ' . lcfirst($block['label']) . '.');
            }
            $media->update(['delete_status' => 'deleted']);

            return $this->ok(null, 'Removed from your library (Media library > Recently deleted keeps it for 30 days)');
        }

        return $this->fail('Unknown action.');
    }

    /** Theme and brand logos, project thumbnails: ?p=studio/... (pictures only). */
    public function asset(Request $request)
    {
        $path = ltrim(str_replace('\\', '/', (string) $request->query('p')), '/');
        if (! str_starts_with($path, 'studio/') || str_contains($path, '..')) {
            abort(404);
        }
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if (! $mime) {
            abort(404);
        }

        return $this->nosniff(StudioStorage::serve($request, $path, $mime, null, 'private, max-age=86400'));
    }

    /** The signed link Instagram/Facebook fetch a file from (no login; the signature expires). */
    public function publicFile(Request $request, $id, $name)
    {
        $media = StudioMedia::active()->where('id', (int) $id)->where('status', 'ready')->first();
        if (! $media || ! $media->path) {
            abort(404);
        }

        return $this->nosniff(StudioStorage::serve($request, $media->path, (string) ($media->mime ?: 'application/octet-stream'), null, 'public, max-age=3600'));
    }

    // ------------------------------------------------------------------

    private function ownUpload($key): ?StudioUpload
    {
        if (! is_string($key) || $key === '') {
            return null;
        }

        return StudioUpload::active()->forUser($this->uid())->where('uploadKey', $key)->where('status', 'open')->first();
    }

    private function nosniff($response)
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
