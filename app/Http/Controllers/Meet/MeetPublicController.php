<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Controller;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Services\Meet\MeetEdit;
use App\Services\Studio\StudioStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * The public side of a recording (no login): an episode page made public by
 * its owner (/talk-episode?e=TOKEN, `&embed=1` for a bare player in an
 * iframe), a room's list of public episodes when the room's series is on
 * (/talk-series?s=TOKEN), and the video itself (/talk-media?e=TOKEN: a 302
 * to a fresh signed link; `&part=thumb` the poster, `&part=logo` the
 * company logo). Anything private, deleted or unknown is a 404.
 *
 * When the owner made an edited copy and switched "Use this copy on the
 * episode page" on (episodeUsesEdit), the page plays the copy, and its
 * chapter, transcript and quote times are moved through its pieces
 * (App\Services\Meet\MeetEdit).
 */
class MeetPublicController extends Controller
{
    public function episode(Request $request)
    {
        $rec = self::publicRecording($request->query('e'));
        if (! $rec) {
            return response()->view('meet.episode', ['missing' => true], 404);
        }
        $room = $rec->room && $rec->room->delete_status === 'active' ? $rec->room : null;
        $brand = self::brand($room);
        $notes = $rec->json('notes') ?: [];
        $transcript = array_values(array_filter((array) ($rec->json('transcript') ?: []), 'is_array'));
        $token = $rec->publicToken;
        $series = $room && $room->seriesToken && $room->settingsArray()['publicSeries'] ? route('meet-public.series', ['s' => $room->seriesToken]) : null;
        // the edited copy, when the owner chose it for this page: times move through its pieces
        $copy = self::editedCopy($rec);
        if ($copy) {
            $pieces = MeetEdit::piecesOf($rec, $copy);
            $notes = MeetEdit::mapNotes($notes, $pieces);
            $transcript = MeetEdit::mapTranscript($transcript, $pieces);
        }
        $media = $copy ?: $rec->media;

        return response()->view('meet.episode', [
            'missing' => false,
            'embed' => $request->boolean('embed'),
            'rec' => $rec,
            'room' => $room,
            'brand' => $brand,
            'logoUrl' => $brand && self::hasLogo($brand) ? route('meet-public.media', ['e' => $token, 'part' => 'logo']) : null,
            'notes' => $notes,
            'about' => self::about($notes),
            'transcript' => $transcript,
            'videoUrl' => route('meet-public.media', ['e' => $token]),
            'posterUrl' => $media && $media->thumbPath ? route('meet-public.media', ['e' => $token, 'part' => 'thumb']) : null,
            'lengthSec' => $copy && $copy->durationMs > 0 ? $copy->durationMs / 1000 : $rec->durationMs / 1000,
            'pageUrl' => route('meet-public.episode', ['e' => $token]),
            'seriesUrl' => $series,
            'date' => self::date($rec),
        ])->header('X-Robots-Tag', 'noindex');
    }

    public function series(Request $request)
    {
        $room = self::seriesRoom($request->query('s'));
        if (! $room) {
            return response()->view('meet.series', ['missing' => true], 404);
        }
        $brand = self::brand($room);
        if ($request->query('part') === 'logo') {
            return $brand ? self::logo($request, $brand) : abort(404);
        }
        $episodes = MeetRecording::active()->where('roomId', $room->id)->where('isPublic', true)->whereNotNull('publicToken')
            ->where('status', 'ready')->whereNotNull('mediaId')->with('media')
            ->orderByDesc('startedAtMs')->orderByDesc('id')->limit(200)->get()
            ->filter(fn ($r) => $r->media && $r->media->delete_status === 'active' && $r->media->status === 'ready')
            ->map(function (MeetRecording $r) {
                $notes = $r->json('notes') ?: [];

                $copy = self::editedCopy($r);
                $ms = $copy && $copy->durationMs > 0 ? (int) $copy->durationMs : (int) $r->durationMs;

                return [
                    'title' => $r->title,
                    'date' => self::date($r),
                    'length' => $ms > 0 ? self::length($ms / 1000) : null,
                    'summary' => (string) ($notes['summary'] ?? ''),
                    'url' => route('meet-public.episode', ['e' => $r->publicToken]),
                    'thumb' => $r->media->thumbPath ? route('meet-public.media', ['e' => $r->publicToken, 'part' => 'thumb']) : null,
                ];
            })->values();

        return response()->view('meet.series', [
            'missing' => false,
            'room' => $room,
            'brand' => $brand,
            'logoUrl' => $brand && self::hasLogo($brand) ? route('meet-public.series', ['s' => $room->seriesToken, 'part' => 'logo']) : null,
            'episodes' => $episodes,
        ])->header('X-Robots-Tag', 'noindex');
    }

    public function media(Request $request)
    {
        $rec = self::publicRecording($request->query('e'));
        if (! $rec) {
            abort(404);
        }
        $part = (string) $request->query('part');
        $media = self::editedCopy($rec) ?: $rec->media;
        if ($part === 'thumb') {
            if (! $media->thumbPath) {
                abort(404);
            }

            return self::nosniff(StudioStorage::serve($request, $media->thumbPath, 'image/jpeg', null, 'public, max-age=3600'));
        }
        if ($part === 'logo') {
            $brand = self::brand($rec->room);

            return $brand ? self::logo($request, $brand) : abort(404);
        }

        $go = redirect()->away($media->publicUrl(6), 302);
        $go->headers->set('Cache-Control', 'no-store');

        return $go;
    }

    // ------------------------------------------------------------------

    /** A public, ready recording with its video, by token; else null. */
    public static function publicRecording($token): ?MeetRecording
    {
        if (! is_string($token) || strlen($token) < 16 || strlen($token) > 40 || ! preg_match('/^[A-Za-z0-9]+$/', $token)) {
            return null;
        }
        $rec = MeetRecording::active()->where('publicToken', $token)->where('isPublic', true)->with(['media', 'room'])->first();
        if (! $rec || ! $rec->media || $rec->media->delete_status !== 'active' || $rec->media->status !== 'ready' || ! $rec->media->path) {
            return null;
        }

        return $rec;
    }

    /** The edited copy the owner chose for the episode page (a ready file in their library), else null. */
    public static function editedCopy(MeetRecording $rec): ?StudioMedia
    {
        if (! $rec->episodeUsesEdit || ! $rec->editedMediaId) {
            return null;
        }
        $copy = StudioMedia::active()->where('id', $rec->editedMediaId)->where('usersId', $rec->usersId)->where('status', 'ready')->first();

        return $copy && $copy->path && $copy->kind === 'video' ? $copy : null;
    }

    private static function seriesRoom($token): ?MeetRoom
    {
        if (! is_string($token) || strlen($token) < 16 || strlen($token) > 40 || ! preg_match('/^[A-Za-z0-9]+$/', $token)) {
            return null;
        }
        $room = MeetRoom::active()->where('seriesToken', $token)->first();

        return $room && $room->settingsArray()['publicSeries'] ? $room : null;
    }

    private static function brand(?MeetRoom $room): ?StudioBrand
    {
        return $room && $room->brandId ? StudioBrand::active()->with('theme')->find($room->brandId) : null;
    }

    private static function hasLogo(StudioBrand $brand): bool
    {
        return (bool) ($brand->logoPath ?: optional($brand->theme)->logoPath);
    }

    /** The company's uploaded logo, else its theme's mark (both pictures). */
    private static function logo(Request $request, StudioBrand $brand)
    {
        $path = (string) ($brand->logoPath ?: optional($brand->theme)->logoPath);
        if ($path === '' || str_contains($path, '..')) {
            abort(404);
        }
        if (str_starts_with($path, 'studio-app/')) {
            return redirect()->to(asset($path));
        }
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if (! $mime || ! str_starts_with($path, 'studio/')) {
            abort(404);
        }

        return self::nosniff(StudioStorage::serve($request, $path, $mime, null, 'public, max-age=86400'));
    }

    private static function nosniff($response)
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** The description without its chapter lines (the page lists the chapters itself). */
    private static function about(array $notes): string
    {
        $text = (string) ($notes['description'] ?? ($notes['summary'] ?? ''));
        $text = preg_replace('/^\s*Chapters\s*$/mi', '', $text);
        $text = preg_replace('/^\s*\d{1,2}:\d{2}(?::\d{2})?\s+.*$/m', '', (string) $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", (string) $text));
    }

    private static function date(MeetRecording $r): string
    {
        $at = $r->startedAtMs > 0 ? Carbon::createFromTimestampMs((int) $r->startedAtMs)->timezone('Asia/Manila') : $r->created_at;

        return $at ? $at->format('F j, Y') : '';
    }

    public static function length(float $sec): string
    {
        $sec = (int) round($sec);
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);

        return $h > 0 ? $h . ' h ' . $m . ' min' : max(1, $m) . ' min';
    }
}
