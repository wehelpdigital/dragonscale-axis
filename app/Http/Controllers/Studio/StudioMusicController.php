<?php

namespace App\Http\Controllers\Studio;

use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioMusic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Free music search (Openverse) and bringing a track into the library. */
class StudioMusicController extends StudioBaseController
{
    public function search(Request $request)
    {
        $key = 'studio-music:' . $this->uid();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            return $this->fail('Too many searches in a row. Wait a minute.', 429);
        }
        RateLimiter::hit($key, 60);
        try {
            $results = StudioMusic::search((string) $request->query('q', ''), $request->query('category') === 'sfx' ? 'sfx' : 'music', (int) $request->query('page', 1));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The free music library could not be searched right now. Try again shortly.'), 502);
        }

        return $this->ok(['results' => $results]);
    }

    public function import(Request $request)
    {
        $id = (string) $request->input('openverseId');
        try {
            $media = StudioMusic::import($this->uid(), $id, $this->ownProject($request->input('projectId'))?->id);
        } catch (\Throwable $e) {
            return StudioErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(StudioErrors::say($e, 'The track could not be brought in. Try another one.'), 502);
        }

        return $this->ok($media->toLibrary(), 'Added to your library');
    }
}
