<?php

namespace App\Http\Controllers\Games;

use App\Models\GameAdDaily;
use App\Models\GamePlayer;
use App\Models\GameRun;
use App\Models\GameSetting;
use App\Services\Games\TupadGame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Games > Tupad Run > Settings.
 *
 * Ads: which moments show one (app open, run start, getting caught, before
 * the next level), the least time between two, and the AdMob unit ids. Saved
 * in games_settings; the app reads them each time it starts (/api/tupad/v1).
 *
 * Also: how the app connects (its API address; whether TUPAD_API_KEY and
 * TUPAD_GOOGLE_CLIENT_IDS are set: both come from the environment only, never
 * typed here), and how the ads did over the last 7 days.
 */
class TupadSettingsController extends TupadController
{
    public function index()
    {
        $ads = TupadGame::adsSettings();
        $from = now()->subDays(6)->toDateString();
        $adStats = GameAdDaily::forGame(self::GAME)->where('statDate', '>=', $from)
            ->selectRaw('placement, SUM(shown) as shown, SUM(failed) as failed')
            ->groupBy('placement')->get()->keyBy('placement');

        return view('games.tupad.settings', [
            'gameName' => $this->gameName(),
            'ads' => $ads,
            'adsSavedAt' => GameSetting::getTime(self::GAME, 'adsSavedAt'),
            'testUnits' => array_values(array_filter([$ads['android_interstitial'], $ads['android_app_open']], fn ($u) => $u === '' || TupadGame::isTestUnit($u))),
            'placements' => GameAdDaily::PLACEMENTS,
            'adStats' => $adStats,
            'api' => [
                'url' => url('/api/tupad/v1'),
                'keySet' => (string) config('games.tupad.api_key') !== '',
                'googleIds' => count((array) config('games.tupad.google_client_ids', [])),
                'maxScorePerSecond' => (int) config('games.tupad.max_score_per_second', 600),
            ],
            'counts' => [
                'players' => GamePlayer::forGame(self::GAME)->active()->count(),
                'runs' => GameRun::forGame(self::GAME)->active()->count(),
                'flagged' => GameRun::forGame(self::GAME)->active()->where('isFlagged', true)->count(),
                'saves' => GamePlayer::forGame(self::GAME)->active()->whereNotNull('saveJson')->count(),
                'adFree' => GamePlayer::forGame(self::GAME)->active()->where('adFree', true)->count(),
            ],
        ]);
    }

    public function saveAds(Request $request)
    {
        $unit = ['nullable', 'string', 'max:80', 'regex:/^ca-app-pub-\d{10,20}\/\d{5,20}$/'];
        $validator = Validator::make($request->all(), [
            'min_gap_seconds' => ['required', 'integer', 'min:0', 'max:600'],
            'app_open_hours' => ['required', 'integer', 'min:0', 'max:72'],
            'android_interstitial' => $unit,
            'android_app_open' => $unit,
        ], [
            'android_interstitial.regex' => 'An AdMob ad unit id looks like ca-app-pub-1234567890123456/1234567890.',
            'android_app_open.regex' => 'An AdMob ad unit id looks like ca-app-pub-1234567890123456/1234567890.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $values = $validator->validated();
        foreach (TupadGame::AD_SWITCHES as $key) {
            $values[$key] = $request->boolean($key);
        }
        TupadGame::saveAdsSettings($values);

        return response()->json(['success' => true, 'message' => 'Ads saved. The app uses them from the next time it starts.']);
    }
}
