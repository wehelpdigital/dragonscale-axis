<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Studio\StudioSchedulerController;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioUpload;
use App\Models\User;
use App\Services\Meetly\MeetlySignature;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * /api/meetly/v1/admin/studio (2026-12-30, the user: "once i finish editing a video i want a feature to
 * schedule it to axis studio -> scheduler with the usual options that it has so that i don't need to download
 * stuff, and reupload it in studio just to post it. this is only available in admin"): LemonJuice's video
 * editor, for a LemonJuice admin, sends the finished video into Studio and schedules it with the Scheduler's
 * own save (StudioSchedulerController::save: the same checks, times and answers as the composer), or leaves it
 * in the library for the composer (?media=). Signed like every Meetly call (MeetlyApiToken).
 *
 *   GET  /admin/studio                   ?email: whose Studio, the companies and their connected accounts, the platforms
 *   POST /admin/studio/uploads           {email, name, mime, size, coverMs?, by} → {uploadKey, chunkSize, media: {id}}
 *   POST /admin/studio/uploads/chunk     ?key&index, the raw bytes (signed as the body), X-Meetly-Part for key and index
 *   POST /admin/studio/uploads/finish    {key, width?, height?, duration?, thumb?} → the file, as the library lists it
 *   POST /admin/studio/uploads/abort     {key}
 *   POST /admin/studio/posts             {email, mediaId, title?, caption?, when, scheduledAt?, targets, by} → the posts made
 *
 * Whose Studio: the DS AXIS user with the LemonJuice admin's e-mail address, else the first user (the owner).
 * Media, projects and posts are per user in Studio; companies and accounts are every admin's. The file goes in
 * as an export (first in the Scheduler's picker), marked meta.from = lemonjuice: these calls touch no other file.
 */
class MeetlyStudioApiController extends Controller
{
    /** The header binding a chunk's key and number to its signed timestamp (the body alone is signed). */
    public const HEADER_PART = 'X-Meetly-Part';

    private const FROM = 'lemonjuice';

    private const MIMES = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-m4v' => 'm4v'];

    public function overview(Request $request): JsonResponse
    {
        if (! $this->installed()) {
            return $this->say('Studio is not set up in DS AXIS.', 503);
        }
        $owner = $this->owner($request->query('email'));
        if (! $owner) {
            return $this->say('DS AXIS has no user to put the video under.', 404);
        }
        $platforms = collect(StudioPlatforms::offered())->filter(fn ($p) => ! empty($p['video']));
        $brands = StudioBrand::active()->visibleTo((int) $owner->id)->ordered()->with(['accounts' => fn ($q) => $q->usableBy((int) $owner->id)])->get()->map(fn (StudioBrand $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'icon' => $b->iconUrl(),
            'accounts' => $b->accounts
                ->filter(fn ($a) => $b->usesPlatform($a->platform) && $platforms->has($a->platform))
                ->map(fn ($a) => [
                    'id' => $a->id,
                    'platform' => $a->platform,
                    'name' => $a->displayName(),
                    'avatar' => $a->avatarUrl,
                    'via' => StudioPlatforms::viaExtensionAccount($a) ? 'extension' : null,
                    'status' => $a->status,
                    'error' => $a->lastError,
                    'endsText' => optional($a->signInEndsAt())->timezone('Asia/Manila')?->format('M j, g:i A'),
                ])->values()->all(),
        ])->filter(fn ($b) => $b['accounts'] !== [])->values();

        return $this->data([
            'owner' => ['name' => (string) $owner->name, 'email' => (string) $owner->email],
            'brands' => $brands,
            'platforms' => $platforms->map(fn ($p) => [
                'label' => (string) $p['label'],
                'captionMax' => (int) ($p['captionMax'] ?? 0),
                'titleMax' => (int) ($p['titleMax'] ?? 0),
                'maxSeconds' => (int) ($p['maxSeconds'] ?? 0),
            ])->all(),
            'maxBytes' => (int) config('studio.upload.max_bytes.video'),
            'scheduler' => route('studio-scheduler.index'),
            'settings' => route('studio-settings.index'),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => 'nullable|string|max:191',
            'name' => 'required|string|max:190',
            'mime' => 'required|string|max:100',
            'size' => 'required|integer|min:1|max:'.(int) config('studio.upload.max_bytes.video'),
            'coverMs' => 'nullable|integer|min:0|max:600000',
        ] + $this->byRules(), [
            'size.max' => 'That video is too big for Studio: the most it takes is '.round(config('studio.upload.max_bytes.video') / 1073741824, 1).' GB.',
        ]);
        if ($v->fails()) {
            return $this->say($v->errors()->first());
        }
        $mime = strtolower(trim(explode(';', (string) $request->input('mime'))[0]));
        if (! isset(self::MIMES[$mime])) {
            return $this->say('Studio takes MP4, WebM or MOV videos ('.$mime.' is not one).');
        }
        $owner = $this->owner($request->input('email'));
        if (! $owner || ! $this->installed()) {
            return $this->say('Studio is not set up in DS AXIS.', 503);
        }
        $media = StudioMedia::create([
            'usersId' => $owner->id,
            'kind' => 'video',
            'source' => 'export',
            'name' => mb_substr((string) $request->input('name'), 0, 190),
            'mime' => $mime,
            'sizeBytes' => (int) $request->input('size'),
            'status' => 'uploading',
            'meta' => array_filter([
                'originalName' => mb_substr((string) $request->input('name'), 0, 190),
                'from' => self::FROM,
                'by' => mb_substr((string) $request->input('by.name'), 0, 150),
                'coverMs' => $request->filled('coverMs') ? ((int) $request->input('coverMs') ?: null) : null,
            ], fn ($value) => $value !== null && $value !== ''),
            'delete_status' => 'active',
        ]);
        try {
            $upload = StudioUploads::begin($media, (int) $request->input('size'), self::MIMES[$mime]);
        } catch (\Throwable $e) {
            $media->update(['status' => 'failed', 'delete_status' => 'deleted']);

            return $this->say(StudioErrors::say($e, 'The upload could not be started in DS AXIS (a storage error, now in its log). Try again in a moment.'), 500);
        }

        return $this->data(['uploadKey' => $upload->uploadKey, 'chunkSize' => $upload->chunkSize, 'media' => ['id' => $media->id]]);
    }

    /** One chunk: the raw body (signed); its key and number in the query, bound to the call by X-Meetly-Part. */
    public function chunk(Request $request): JsonResponse
    {
        $key = (string) $request->query('key', '');
        $index = (int) $request->query('index', -1);
        $part = strtolower(trim((string) $request->header(self::HEADER_PART, '')));
        $expected = self::part((string) config('meetly.api_token'), (int) $request->header(MeetlySignature::HEADER_TIMESTAMP), $key, $index);
        if ($part === '' || ! hash_equals($expected, $part)) {
            return $this->say('The chunk\'s key and number are not signed.', 401);
        }
        $upload = $this->ownUpload($key);
        if (! $upload) {
            return $this->say('That upload is not open any more. Start it again.', 404);
        }
        if ($index < 0 || $index >= $upload->totalParts()) {
            return $this->say('That chunk number is out of range.');
        }
        try {
            $received = StudioUploads::chunk($upload, $index, (string) $request->getContent());
        } catch (\Throwable $e) {
            return StudioErrors::isOwn($e)
                ? $this->say($e->getMessage())
                : $this->say(StudioErrors::say($e, 'The chunk could not be stored in DS AXIS. Trying again usually works.'), 503);
        }

        return $this->data(['received' => $received]);
    }

    public function finish(Request $request): JsonResponse
    {
        $upload = $this->ownUpload($request->input('key'));
        if (! $upload) {
            return $this->say('That upload is not open any more. Start it again.', 404);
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
                ? $this->say($e->getMessage())
                : $this->say(StudioErrors::say($e, 'The video could not be completed in DS AXIS. Try sending it again.'), 503);
        }
        if ($thumb = StudioStorage::putDataUrl((int) $media->usersId, $request->input('thumb'))) {
            $media->forceFill(['thumbPath' => $thumb])->save();
        }

        return $this->data($this->mediaView($media->fresh()));
    }

    public function abort(Request $request): JsonResponse
    {
        $upload = $this->ownUpload($request->input('key'));
        if ($upload) {
            StudioUploads::abort($upload);
        }

        return $this->data(['stopped' => true]);
    }

    /** The Scheduler's own save, as the owner: the same checks, times and words as its composer. */
    public function schedule(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => 'nullable|string|max:191',
            'mediaId' => 'required|integer',
            'title' => 'nullable|string|max:150',
            'caption' => 'nullable|string|max:65000',
            'when' => 'required|in:now,later,draft,auto,autoday,priority',
            'scheduledAt' => 'nullable|string|max:40',
            'targets' => 'required|array|min:1|max:60',
            'targets.*.accountId' => 'required|integer',
            'targets.*.caption' => 'nullable|string|max:65000',
            'targets.*.options' => 'nullable|array',
        ] + $this->byRules(), [
            'targets.required' => 'Tick at least one account to post to.',
            'targets.min' => 'Tick at least one account to post to.',
        ]);
        if ($v->fails()) {
            return $this->say($v->errors()->first());
        }
        $owner = $this->owner($request->input('email'));
        $media = $owner ? StudioMedia::active()->forUser($owner->id)->where('id', (int) $request->input('mediaId'))->first() : null;
        if (! $media || (((array) $media->meta)['from'] ?? null) !== self::FROM) {
            return $this->say('That video is not in Studio any more. Send it again.', 404);
        }

        Auth::setUser($owner);
        $sub = Request::create('/studio-scheduler-save', 'POST', [
            'group' => true,
            'mediaIds' => [$media->id],
            'title' => (string) $request->input('title', ''),
            'caption' => (string) $request->input('caption', ''),
            'when' => (string) $request->input('when'),
            'scheduledAt' => $request->input('scheduledAt'),
            'targets' => collect((array) $request->input('targets'))->map(fn ($t) => array_filter([
                'accountId' => (int) $t['accountId'],
                'caption' => isset($t['caption']) ? (string) $t['caption'] : null,
                'options' => is_array($t['options'] ?? null) ? $t['options'] : null,
            ], fn ($value) => $value !== null))->values()->all(),
        ]);
        $sub->setUserResolver(fn () => $owner);
        $answer = app(StudioSchedulerController::class)->save($sub)->getData(true);
        if (empty($answer['success'])) {
            return $this->say((string) ($answer['message'] ?? 'Studio did not take the post.'));
        }
        $saved = (array) ($answer['data'] ?? []);
        $draft = $request->input('when') === 'draft';

        return $this->data([
            'id' => (int) ($saved['id'] ?? 0),
            'ids' => array_map('intval', (array) ($saved['ids'] ?? [])),
            'groupKey' => $saved['groupKey'] ?? null,
            'message' => (string) $answer['message'],
            // where to see it: the post in the calendar, or the draft in the composer
            'url' => route('studio-scheduler.index', [$draft ? 'draft' : 'post' => (int) ($saved['id'] ?? 0)]),
            'calendar' => route('studio-scheduler.index'),
        ]);
    }

    /** The X-Meetly-Part value: HMAC(secret, "{timestamp}.{key}.{index}"). */
    public static function part(string $secret, int $timestamp, string $key, int $index): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$key.'.'.$index, trim($secret));
    }

    private function owner(mixed $email): ?User
    {
        $users = fn () => User::query()->where(fn ($q) => $q->whereNull('delete_status')->orWhere('delete_status', 'active'));
        $email = strtolower(trim((string) $email));
        $match = $email !== '' ? $users()->whereRaw('lower(email) = ?', [$email])->first() : null;

        return $match ?? $users()->orderBy('id')->first();
    }

    /** An open upload of a video these calls started (never one of Studio's own). */
    private function ownUpload(mixed $key): ?StudioUpload
    {
        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
            return null;
        }
        $upload = StudioUpload::active()->where('uploadKey', $key)->where('status', 'open')->first();
        $media = $upload ? StudioMedia::active()->where('id', $upload->mediaId)->where('usersId', $upload->usersId)->first() : null;

        return $media && (((array) $media->meta)['from'] ?? null) === self::FROM ? $upload : null;
    }

    private function mediaView(StudioMedia $media): array
    {
        return [
            'id' => $media->id,
            'name' => $media->name,
            'size' => (int) $media->sizeBytes,
            'duration' => $media->durationSeconds(),
            'status' => $media->status,
            // the composer with this video picked: every option of the Scheduler
            'composer' => route('studio-scheduler.index', ['media' => $media->id]),
        ];
    }

    private function installed(): bool
    {
        return Schema::hasTable('studio_media') && Schema::hasTable('studio_post_targets');
    }

    private function byRules(): array
    {
        return [
            'by' => ['required', 'array'],
            'by.name' => ['required', 'string', 'max:150'],
            'by.email' => ['nullable', 'string', 'max:191'],
        ];
    }

    private function data(mixed $data): JsonResponse
    {
        return response()->json(['data' => $data]);
    }

    private function say(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
