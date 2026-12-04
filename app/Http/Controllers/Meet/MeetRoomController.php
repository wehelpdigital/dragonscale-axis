<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetRoom;
use App\Models\StudioBrand;
use App\Models\StudioTheme;
use App\Services\Meet\MeetRooms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * /meet-join?c=CODE: the meeting page (no login needed). The page's script
 * (resources/views/meet/room.blade.php, public/meet-app/js/meet-*.js) reads
 * window.MEET, built here. A signed-in admin also gets a ticket that makes
 * them the host (the room's owner) or a co-host, and the Studio's upload
 * and recording addresses, since the host's browser records the meeting.
 */
class MeetRoomController extends Controller
{
    public function show(Request $request)
    {
        $code = $request->query('c');
        $room = null;
        if (is_string($code) && $code !== '' && strlen($code) <= 16 && MeetRooms::installed()) {
            $room = MeetRoom::active()->where('code', $code)->first();
        }
        if (! $room) {
            return response()->view('meet.missing', [], 404);
        }

        $user = Auth::user();
        $isAdmin = $user !== null;
        $isOwner = $isAdmin && (int) $user->id === (int) $room->usersId;

        $themes = [];
        $brand = null;
        try {
            $themes = StudioTheme::active()->ordered()->get()->map->toEditor()->values()->all();
            $brand = $room->brandId ? StudioBrand::active()->find($room->brandId) : null;
        } catch (\Throwable $e) {
            report($e); // the Studio's tables are missing on this host: no brand looks
        }
        $themeIds = array_column($themes, 'id');
        $themeId = null;
        foreach ([$room->themeId, $brand ? $brand->themeId : null] as $id) {
            if ($id && in_array((int) $id, $themeIds, true)) {
                $themeId = (int) $id;
                break;
            }
        }
        $themeId = $themeId ?: ($themeIds[0] ?? null);

        $config = [
            'code' => $room->code,
            'title' => $room->title,
            'description' => $room->description,
            'mode' => $room->mode,
            'api' => [
                'join' => route('meet-api.join'),
                'poll' => route('meet-api.poll'),
                'signal' => route('meet-api.signal'),
                'chat' => route('meet-api.chat'),
                'scene' => route('meet-api.scene'),
                'host' => route('meet-api.host'),
                'caption' => route('meet-api.caption'),
                'profile' => route('meet-api.profile'),
                'leave' => route('meet-api.leave'),
                'ice' => route('meet-api.ice'),
            ],
            'ticket' => $isAdmin ? MeetRooms::ticket($room, (int) $user->id) : null,
            'isAdmin' => $isAdmin,
            'isOwner' => $isOwner,
            'me' => $isAdmin ? ['name' => (string) $user->name, 'headline' => null] : null,
            'brand' => $brand ? [
                'id' => $brand->id,
                'name' => $brand->name,
                'themeId' => $brand->themeId,
                'logoUrl' => $brand->iconUrl(),
            ] : null,
            'themeId' => $themeId,
            'themes' => $themes,
            'fonts' => array_values((array) config('studio.fonts')),
            'settings' => $room->settingsArray(),
            'segmenter' => [
                'wasm' => (string) config('meet.segmenter.wasm'),
                'model' => (string) config('meet.segmenter.model'),
            ],
        ];

        if ($isAdmin) {
            $config['roomId'] = $room->id;
            $config['studio'] = [
                'routes' => [
                    'uploadStart' => route('studio-upload.start'),
                    'uploadChunk' => route('studio-upload.chunk'),
                    'uploadFinish' => route('studio-upload.finish'),
                    'uploadAbort' => route('studio-upload.abort'),
                    'library' => route('studio.library'),
                    'musicSearch' => route('studio-music.search'),
                    'musicImport' => route('studio-music.import'),
                ],
                'mediabunnyUrl' => asset('studio-app/vendor/mediabunny.min.js'),
                'aacEncoderUrl' => asset('studio-app/vendor/mediabunny-aac-encoder.min.js'),
            ];
            $config['rec'] = [
                'begin' => route('meet-rec.begin'),
                'update' => route('meet-rec.update'),
                'attach' => route('meet-rec.attach'),
                'mediaLink' => route('meet-media.link'),
                'recordingUrl' => route('meet-recording.show'),
            ];
            $config['roomsUrl'] = route('meet.index');
        }

        return response()->view('meet.room', ['config' => $config])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'same-origin');
    }
}
