<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Studio\StudioBaseController;
use App\Models\MeetClip;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StudioBrand;
use App\Models\StudioSetting;
use App\Models\StudioTheme;
use App\Services\Meet\MeetIce;
use App\Services\Meet\MeetRooms;
use App\Services\Studio\StudioErrors;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Meet > Meetings: the admin's rooms (each a link that can be used again and
 * again), who is in them now, the create/edit form, and the module's settings
 * (TURN relay, transcription). The rooms are drawn by meet-rooms.js from data().
 */
class MeetController extends StudioBaseController
{
    public const RECORDING_STATUS = [
        'recording' => ['Recording', 'bg-danger'],
        'saving' => ['Saving', 'bg-warning text-dark'],
        'uploading' => ['Uploading', 'bg-warning text-dark'],
        'ready' => ['Ready', 'bg-success'],
        'failed' => ['Failed', 'bg-danger'],
    ];

    public function index()
    {
        if (! MeetRooms::installed()) {
            return view('meet.index', ['installed' => false]);
        }
        $brands = collect();
        $themes = collect();
        try {
            $brands = StudioBrand::active()->ordered()->get(['id', 'name', 'themeId']);
            $themes = StudioTheme::active()->ordered()->get(['id', 'name']);
        } catch (\Throwable $e) {
            report($e); // the Studio is not installed: no companies to pick
        }

        return view('meet.index', [
            'installed' => true,
            'brands' => $brands,
            'themes' => $themes,
            'captionLangs' => (array) config('meet.caption_langs'),
            'defaults' => MeetRoom::DEFAULT_SETTINGS,
            'turn' => [
                'mode' => StudioSetting::get('meet.turn.mode', 'none'),
                'cfKeyId' => StudioSetting::get('meet.turn.cfKeyId'),
                'cfToken' => StudioSetting::masked('meet.turn.cfToken'),
                'urls' => StudioSetting::get('meet.turn.urls'),
                'username' => StudioSetting::get('meet.turn.username'),
                'credential' => StudioSetting::masked('meet.turn.credential'),
            ],
            'transcribe' => [
                'provider' => StudioSetting::get('meet.transcribe.provider', 'auto'),
                'geminiModel' => StudioSetting::get('meet.transcribe.geminiModel'),
                'autoClips' => StudioSetting::get('meet.ai.autoClips', '1') !== '0',
                'hasOpenai' => (bool) \App\Services\Studio\StudioAi::key('openai'),
                'hasGemini' => (bool) \App\Services\Studio\StudioAi::key('gemini'),
            ],
        ]);
    }

    /** The admin's rooms with who is in them now, and their last 10 recordings. */
    public function data()
    {
        if (! MeetRooms::installed()) {
            return $this->fail('Meet is not installed on this server yet.', 503);
        }
        $rooms = MeetRoom::active()->forUser($this->uid())->orderByDesc('lastActiveAt')->orderByDesc('id')
            ->get(['id', 'usersId', 'code', 'title', 'description', 'mode', 'brandId', 'themeId', 'settings', 'status', 'lockedAt', 'scheduledAt', 'seriesToken', 'lastActiveAt', 'created_at']);
        $ids = $rooms->pluck('id')->all();

        $present = $ids ? MeetParticipant::whereIn('roomId', $ids)->present()->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $waiting = $ids ? MeetParticipant::whereIn('roomId', $ids)->where('status', 'waiting')->where('lastSeenAt', '>=', now()->subSeconds(MeetParticipant::GONE_AFTER))
            ->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $recCount = $ids ? MeetRecording::active()->whereIn('roomId', $ids)->selectRaw('roomId, count(*) as n')->groupBy('roomId')->pluck('n', 'roomId')->all() : [];
        $brandNames = [];
        try {
            $brandNames = StudioBrand::whereIn('id', $rooms->pluck('brandId')->filter()->unique()->all())->pluck('name', 'id')->all();
        } catch (\Throwable $e) {
            // no Studio tables
        }

        $out = $rooms->map(function (MeetRoom $r) use ($present, $waiting, $recCount, $brandNames) {
            $live = (int) ($present[$r->id] ?? 0);

            return [
                'id' => $r->id,
                'code' => $r->code,
                'title' => $r->title,
                'description' => $r->description,
                'mode' => $r->mode,
                'modeLabel' => MeetRoom::MODES[$r->mode] ?? $r->mode,
                'brandId' => $r->brandId,
                'brandName' => $brandNames[$r->brandId] ?? null,
                'themeId' => $r->themeId,
                'settings' => $r->settingsArray(),
                'status' => $r->status,
                'locked' => $r->lockedAt !== null,
                'live' => $live,
                'waiting' => (int) ($waiting[$r->id] ?? 0),
                'recordings' => (int) ($recCount[$r->id] ?? 0),
                'joinUrl' => $r->joinUrl(),
                'seriesUrl' => ($r->seriesToken && $r->settingsArray()['publicSeries']) ? route('meet-public.series', ['s' => $r->seriesToken]) : null,
                'scheduledAt' => $r->scheduledAt ? $r->scheduledAt->getTimestampMs() : null,
                'scheduledLabel' => $r->scheduledAt ? $r->scheduledAt->format('D, M j, Y g:i A') : null,
                'scheduledInput' => $r->scheduledAt ? $r->scheduledAt->format('Y-m-d\TH:i') : null,
                'scheduledPast' => $r->scheduledAt ? $r->scheduledAt->lt(now()) : false,
                'lastActiveAt' => $r->lastActiveAt ? $r->lastActiveAt->getTimestampMs() : null,
                'lastActiveLabel' => $r->lastActiveAt ? $r->lastActiveAt->diffForHumans() : null,
            ];
        })->sortByDesc(fn ($r) => $r['live'] > 0 ? 1 : 0)->values();

        $recent = MeetRecording::active()->forUser($this->uid())->orderByDesc('id')->limit(10)
            ->get(['id', 'roomId', 'title', 'status', 'durationMs', 'transcriptStatus', 'aiStatus', 'created_at']);
        $clipCount = $recent->isNotEmpty() ? MeetClip::active()->whereIn('recordingId', $recent->pluck('id')->all())->selectRaw('recordingId, count(*) as n')->groupBy('recordingId')->pluck('n', 'recordingId')->all() : [];
        $roomTitles = $rooms->pluck('title', 'id')->all();
        $recordings = $recent->map(fn (MeetRecording $x) => [
            'id' => $x->id,
            'title' => $x->title,
            'roomTitle' => $roomTitles[$x->roomId] ?? null,
            'status' => $x->status,
            'statusLabel' => self::RECORDING_STATUS[$x->status][0] ?? ucfirst((string) $x->status),
            'statusClass' => self::RECORDING_STATUS[$x->status][1] ?? 'bg-light text-dark',
            'transcriptStatus' => $x->transcriptStatus,
            'aiStatus' => $x->aiStatus,
            'clips' => (int) ($clipCount[$x->id] ?? 0),
            'durationMs' => (int) $x->durationMs,
            'createdLabel' => $x->created_at ? $x->created_at->format('M j, Y g:i A') : null,
            'url' => route('meet-recording.show', ['id' => $x->id]),
        ])->values();

        return $this->ok(['rooms' => $out, 'recordings' => $recordings, 'now' => MeetRooms::nowMs()]);
    }

    /** {id?, title, description, mode, brandId, themeId?, settings, scheduledAt} */
    public function save(Request $request)
    {
        if (! MeetRooms::installed()) {
            return $this->fail('Meet is not installed on this server yet (php artisan migrate).', 503);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'mode' => 'required|in:' . implode(',', array_keys(MeetRoom::MODES)),
            'brandId' => 'nullable|integer',
            'themeId' => 'nullable|integer',
            'settings' => 'nullable|array',
            'scheduledAt' => 'nullable|date',
        ], [
            'title.required' => 'Give the meeting a name.',
            'title.max' => 'The name can be 150 characters at most.',
            'mode.in' => 'Pick Meeting or Talk / podcast.',
            'scheduledAt.date' => 'The date and time could not be read.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $room = null;
        if ($request->filled('id')) {
            $room = MeetRoom::active()->forUser($this->uid())->where('id', (int) $request->input('id'))->first();
            if (! $room) {
                return $this->fail('Meeting not found.', 404);
            }
        }
        $title = MeetRooms::clean($request->input('title'), 150);
        if ($title === '') {
            return $this->fail('Give the meeting a name.');
        }
        $brandId = null;
        $themeId = null;
        try {
            if ($request->filled('brandId') && StudioBrand::active()->whereKey((int) $request->input('brandId'))->exists()) {
                $brandId = (int) $request->input('brandId');
            }
            if ($request->filled('themeId') && StudioTheme::active()->whereKey((int) $request->input('themeId'))->exists()) {
                $themeId = (int) $request->input('themeId');
            }
        } catch (\Throwable $e) {
            report($e);
        }
        $current = $room ? $room->settingsArray() : MeetRoom::DEFAULT_SETTINGS;
        $in = (array) $request->input('settings', []);
        unset($in['publicSeries']); // its own switch (it makes the link)
        $fields = [
            'title' => $title,
            'description' => MeetRooms::clean($request->input('description'), 2000, true) ?: null,
            'mode' => $request->input('mode'),
            'brandId' => $brandId,
            'themeId' => $themeId,
            'settings' => MeetRooms::cleanSettings($in, $current),
            'scheduledAt' => $request->filled('scheduledAt') ? Carbon::parse($request->input('scheduledAt'), config('app.timezone')) : null,
        ];

        try {
            if ($room) {
                $room->forceFill($fields)->save();
            } else {
                $room = MeetRoom::create($fields + [
                    'usersId' => $this->uid(),
                    'code' => MeetRoom::newCode(),
                    'status' => 'idle',
                    'delete_status' => 'active',
                ]);
            }
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The meeting could not be saved. Try again.'), 500);
        }

        return $this->ok(['id' => $room->id, 'code' => $room->code, 'joinUrl' => $room->joinUrl()], $request->filled('id') ? 'Meeting saved.' : 'Meeting created. Share its link.');
    }

    /** {id, action: delete|newLink|end|unlock|series} */
    public function action(Request $request)
    {
        if (! MeetRooms::installed()) {
            return $this->fail('Meet is not installed on this server yet.', 503);
        }
        $room = MeetRoom::active()->forUser($this->uid())->where('id', (int) $request->input('id'))->first();
        if (! $room) {
            return $this->fail('Meeting not found.', 404);
        }
        switch (is_string($request->input('action')) ? $request->input('action') : '') {
            case 'delete':
                if ($room->status === 'live') {
                    MeetRooms::end($room);
                }
                $room->forceFill(['delete_status' => 'deleted'])->save();

                return $this->ok(null, '"' . $room->title . '" deleted. Its link no longer works; its recordings stay under Recordings & clips.');

            case 'newLink':
                $room->forceFill(['code' => MeetRoom::newCode()])->save();

                return $this->ok(['code' => $room->code, 'joinUrl' => $room->joinUrl()], 'New link made. The old link no longer works.');

            case 'end':
                $n = MeetRooms::end($room);

                return $this->ok(null, $n ? 'Meeting ended for everyone in it.' : 'Meeting ended.');

            case 'unlock':
                $room->forceFill(['lockedAt' => null])->save();

                return $this->ok(null, 'Unlocked: people can join again.');

            case 'series':
                $settings = $room->settingsArray();
                $on = ! ($settings['publicSeries'] && $room->seriesToken);
                $settings['publicSeries'] = $on;
                $room->forceFill([
                    'settings' => $settings,
                    'seriesToken' => $on ? MeetRoom::newToken() : null,
                ])->save();

                return $on
                    ? $this->ok(['seriesUrl' => route('meet-public.series', ['s' => $room->seriesToken])], 'Public episode page on. It lists only the recordings you make public.')
                    : $this->ok(['seriesUrl' => null], 'Public episode page off. Its link no longer works.');
        }

        return $this->fail('Unknown action.');
    }

    /** section=turn | transcribe. A secret left blank keeps the saved one; clear_* removes it. */
    public function settings(Request $request)
    {
        $uid = $this->uid();
        $section = is_string($request->input('section')) ? $request->input('section') : '';
        try {
            if ($section === 'turn') {
                $v = Validator::make($request->all(), [
                    'mode' => 'required|in:none,cloudflare,custom',
                    'cfKeyId' => 'nullable|string|max:120',
                    'cfToken' => 'nullable|string|max:500',
                    'urls' => 'nullable|string|max:2000',
                    'username' => 'nullable|string|max:255',
                    'credential' => 'nullable|string|max:500',
                ], ['mode.in' => 'Pick none, Cloudflare or your own TURN server.']);
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                $mode = $request->input('mode');
                $keyId = trim((string) $request->input('cfKeyId'));
                if ($keyId !== '' && ! preg_match('/^[A-Za-z0-9_\-]+$/', $keyId)) {
                    return $this->fail('The TURN key ID has only letters, numbers and dashes.');
                }
                $urlsText = trim((string) $request->input('urls'));
                $urls = MeetIce::parseUrls($urlsText);
                if ($urlsText !== '' && count($urls) !== count(preg_split('/[\s,]+/', $urlsText, -1, PREG_SPLIT_NO_EMPTY))) {
                    return $this->fail('Each TURN address starts with turn:, turns: or stun: (e.g. turn:turn.example.com:3478).');
                }
                StudioSetting::put('meet.turn.cfKeyId', $keyId, false, $uid);
                if ($request->boolean('clear_cfToken')) {
                    StudioSetting::put('meet.turn.cfToken', null, true, $uid);
                } elseif (trim((string) $request->input('cfToken')) !== '') {
                    StudioSetting::put('meet.turn.cfToken', trim((string) $request->input('cfToken')), true, $uid);
                }
                StudioSetting::put('meet.turn.urls', implode("\n", $urls), false, $uid);
                StudioSetting::put('meet.turn.username', trim((string) $request->input('username')), false, $uid);
                if ($request->boolean('clear_credential')) {
                    StudioSetting::put('meet.turn.credential', null, true, $uid);
                } elseif ((string) $request->input('credential') !== '') {
                    StudioSetting::put('meet.turn.credential', (string) $request->input('credential'), true, $uid);
                }
                if ($mode === 'cloudflare' && (! StudioSetting::has('meet.turn.cfKeyId') || ! StudioSetting::has('meet.turn.cfToken'))) {
                    StudioSetting::put('meet.turn.mode', 'none', false, $uid);

                    return $this->fail('Cloudflare needs the TURN key ID and its secret. Saved as STUN only for now.');
                }
                if ($mode === 'custom' && ! $urls) {
                    StudioSetting::put('meet.turn.mode', 'none', false, $uid);

                    return $this->fail('Add your TURN server\'s address (turn:...). Saved as STUN only for now.');
                }
                StudioSetting::put('meet.turn.mode', $mode, false, $uid);
                $check = MeetIce::check();

                return $mode !== 'none' && ! $check['turn']
                    ? $this->fail('Saved, but: ' . $check['message'])
                    : $this->ok($check, 'Saved. ' . $check['message']);
            }

            if ($section === 'transcribe') {
                $v = Validator::make($request->all(), [
                    'provider' => 'required|in:auto,openai,gemini,captions',
                    'geminiModel' => 'nullable|string|max:80',
                ], ['provider.in' => 'Pick how recordings are transcribed.']);
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                $model = trim((string) $request->input('geminiModel'));
                if ($model !== '' && ! preg_match('/^[A-Za-z0-9._:\-\/]+$/', $model)) {
                    return $this->fail('A model name has only letters, numbers, dots and dashes.');
                }
                StudioSetting::put('meet.transcribe.provider', $request->input('provider'), false, $uid);
                StudioSetting::put('meet.transcribe.geminiModel', $model, false, $uid);
                StudioSetting::put('meet.ai.autoClips', $request->boolean('autoClips') ? '1' : '0', false, $uid);

                return $this->ok(null, 'Transcription settings saved.');
            }
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The settings could not be saved. Try again.'), 500);
        }

        return $this->fail('Unknown section.');
    }

    /** ?id= one of the admin's own ready library files → a link anyone can fetch for 12 hours. */
    public function mediaLink(Request $request)
    {
        $media = $this->ownMedia($request->query('id'));
        if (! $media || $media->status !== 'ready') {
            return $this->fail('That file is not in your library.', 404);
        }

        return $this->ok([
            'url' => $media->publicUrl(12),
            'kind' => $media->kind,
            'name' => $media->name,
            'durationMs' => $media->durationMs,
            'width' => $media->width,
            'height' => $media->height,
        ]);
    }
}
