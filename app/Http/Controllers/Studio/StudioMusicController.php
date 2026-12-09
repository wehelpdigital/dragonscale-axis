<?php

namespace App\Http\Controllers\Studio;

use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioIncompetech;
use App\Services\Studio\StudioMusic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Free music search and bringing a track into the library. Two catalogues:
 * Openverse (from=openverse, the default: Jamendo, Freesound, Wikimedia) and
 * Kevin MacLeod's (from=kevin). ?related=<openverse id>: tracks like that one.
 */
class StudioMusicController extends StudioBaseController
{
    public function search(Request $request)
    {
        $key = 'studio-music:' . $this->uid();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return $this->fail('Too many searches in a row. Wait a minute.', 429);
        }
        RateLimiter::hit($key, 60);
        $opt = [
            'q' => mb_substr((string) $request->query('q', ''), 0, 200),
            'category' => $request->query('category') === 'sfx' ? 'sfx' : 'music',
            'page' => (int) $request->query('page', 1),
            'mood' => (string) $request->query('mood', ''),
            'length' => (string) $request->query('length', ''),
            'tempo' => (string) $request->query('tempo', ''),
            'credit' => (string) $request->query('credit', ''),
        ];
        try {
            if ($request->filled('related')) {
                $found = StudioMusic::related((string) $request->query('related'));
            } elseif ($request->query('from') === 'kevin') {
                $found = StudioIncompetech::find($opt);
            } else {
                $found = StudioMusic::find($opt);
            }
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The free music library could not be searched right now. Try again shortly.'), 502);
        }

        return $this->ok($found);
    }

    public function import(Request $request)
    {
        $project = $this->ownProject($request->input('projectId'))?->id;
        try {
            $media = $request->input('from') === 'kevin'
                ? StudioIncompetech::import($this->uid(), (string) $request->input('id'), $project)
                : StudioMusic::import($this->uid(), (string) ($request->input('openverseId') ?? $request->input('id')), $project);
        } catch (\Throwable $e) {
            return StudioErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(StudioErrors::say($e, 'The track could not be brought in. Try another one.'), 502);
        }

        return $this->ok($media->toLibrary(), 'Added to your library');
    }
}
