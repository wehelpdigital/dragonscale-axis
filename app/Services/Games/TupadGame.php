<?php

namespace App\Services\Games;

use App\Models\GameAdDaily;
use App\Models\GamePlayer;
use App\Models\GameRun;
use App\Models\GameSetting;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tupad Run (game key "tupad"): what its app asks DS AXIS through
 * /api/tupad/v1 (App\Http\Controllers\Api\TupadApiController).
 *
 *   hello         the app starts: its player (made on the first start, by the
 *                 phone's own random id), the app's token, today's session,
 *                 and what the app should do (ads)
 *   Google        "Sign in with Google": the player gets the Google account; a
 *                 Google account already playing on another phone takes this
 *                 phone over, with its own progress (the cloud save)
 *   runs          each run as it ends: kept in games_runs, added to the
 *                 player's totals and today's play
 *   ads           each ad shown (or that could not be shown), by placement
 *   save          the cloud copy of the player's progress
 *   leaderboard   the best scores (all time, this week, today) or the furthest levels
 *
 * Days are Philippine time (the app's timezone). Everything here is shared by
 * every admin (Games > Tupad Run pages): there is no usersId.
 */
class TupadGame
{
    public const GAME = 'tupad';

    public const PLATFORMS = ['android', 'ios', 'web', 'windows', 'linux', 'mac'];

    /** The ads settings the admin may change on the Settings page. */
    public const AD_SWITCHES = ['enabled', 'app_open', 'run_start', 'death', 'next_level'];

    private const COUNTRY_NAMES = [
        'PH' => 'Philippines', 'US' => 'United States', 'CA' => 'Canada', 'AU' => 'Australia', 'GB' => 'United Kingdom',
        'SG' => 'Singapore', 'MY' => 'Malaysia', 'ID' => 'Indonesia', 'JP' => 'Japan', 'KR' => 'South Korea', 'HK' => 'Hong Kong',
        'TW' => 'Taiwan', 'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia', 'QA' => 'Qatar', 'KW' => 'Kuwait',
        'IT' => 'Italy', 'DE' => 'Germany', 'NZ' => 'New Zealand', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'IN' => 'India',
    ];

    public static function gameName(): string
    {
        return (string) config('games.tupad.name', 'Tupad Run');
    }

    // ------------------------------------------------------------------ settings

    /** The ads settings: config/games.php's, with what the Settings page saved over them. */
    public static function adsSettings(): array
    {
        $defaults = (array) config('games.tupad.ads', []);
        $saved = GameSetting::getJson(self::GAME, 'ads');
        $ads = array_replace($defaults, array_intersect_key($saved, $defaults));
        foreach (self::AD_SWITCHES as $key) {
            $ads[$key] = (bool) ($ads[$key] ?? false);
        }
        $ads['min_gap_seconds'] = max(0, min(600, (int) ($ads['min_gap_seconds'] ?? 30)));
        $ads['app_open_hours'] = max(0, min(72, (int) ($ads['app_open_hours'] ?? 4)));
        foreach (['android_interstitial', 'android_app_open'] as $key) {
            $ads[$key] = trim((string) ($ads[$key] ?? ''));
        }

        return $ads;
    }

    public static function saveAdsSettings(array $values): void
    {
        $current = self::adsSettings();
        foreach (self::AD_SWITCHES as $key) {
            $current[$key] = ! empty($values[$key]);
        }
        foreach (['min_gap_seconds', 'app_open_hours'] as $key) {
            if (isset($values[$key])) {
                $current[$key] = (int) $values[$key];
            }
        }
        foreach (['android_interstitial', 'android_app_open'] as $key) {
            if (array_key_exists($key, $values)) {
                $current[$key] = trim((string) $values[$key]);
            }
        }
        GameSetting::setJson(self::GAME, 'ads', $current);
        GameSetting::touchTime(self::GAME, 'adsSavedAt');
    }

    /** Google's sample unit ids (the app shows test ads with them). */
    public static function isTestUnit(string $unit): bool
    {
        return str_starts_with($unit, 'ca-app-pub-3940256099942544/');
    }

    /** What the app is told when it starts (and on GET /config). */
    public function appConfig(?GamePlayer $player = null): array
    {
        $ads = self::adsSettings();
        $on = $ads['enabled'] && ! ($player?->adFree);

        return [
            'ads' => [
                'enabled' => $on,
                'placements' => [
                    'app_open' => $on && $ads['app_open'],
                    'run_start' => $on && $ads['run_start'],
                    'death' => $on && $ads['death'],
                    'next_level' => $on && $ads['next_level'],
                ],
                'min_gap_seconds' => $ads['min_gap_seconds'],
                'app_open_hours' => $ads['app_open_hours'],
                'units' => [
                    'android' => ['interstitial' => $ads['android_interstitial'], 'app_open' => $ads['android_app_open']],
                ],
            ],
            'google_sign_in' => (array) config('games.tupad.google_client_ids', []) !== [],
            'leaderboard_size' => (int) config('games.tupad.leaderboard_size', 50),
            'server_time' => now()->toIso8601String(),
            'server_unix' => now()->timestamp,
        ];
    }

    // ------------------------------------------------------------------ players and tokens

    public function playerForToken(?string $token): ?GamePlayer
    {
        $token = trim((string) $token);
        if (strlen($token) < 32 || strlen($token) > 128) {
            return null;
        }

        return GamePlayer::forGame(self::GAME)->active()->where('apiTokenHash', hash('sha256', $token))->first();
    }

    /** The player's token for the app: the one they have (so every phone of theirs keeps working), or a new one. */
    public function tokenFor(GamePlayer $player): string
    {
        if ($player->apiTokenEnc) {
            try {
                $token = Crypt::decryptString($player->apiTokenEnc);
                if (hash_equals((string) $player->apiTokenHash, hash('sha256', $token))) {
                    return $token;
                }
            } catch (\Throwable) {
                // The app key changed: a new token below.
            }
        }
        $token = Str::random(48);
        $player->forceFill(['apiTokenHash' => hash('sha256', $token), 'apiTokenEnc' => Crypt::encryptString($token)])->save();

        return $token;
    }

    /**
     * The app starts. $in: device_id, platform, app_version, locale, name, character
     * (validated by the controller); $token: the one the app already holds, if any.
     *
     * @return array{player: GamePlayer, token: string, isNew: bool}
     */
    public function hello(array $in, ?string $token, Request $request): array
    {
        $player = $this->playerForToken($token);
        $deviceId = (string) $in['device_id'];
        $player ??= GamePlayer::forGame(self::GAME)->active()->where('deviceId', $deviceId)->orderBy('id')->first();
        $isNew = false;
        $now = now();

        if (! $player) {
            $player = new GamePlayer();
            $player->forceFill([
                'gameKey' => self::GAME,
                'remotePlayerId' => $this->newPlayerId(),
                'deviceId' => $deviceId,
                'signUpMethod' => 'device',
                'registeredAt' => $now,
                // Salpakan's mailing-list sync is Salpakan's own: nothing to send for these.
                'acumbamailStatus' => 'skipped',
                'delete_status' => 'active',
            ]);
            $isNew = true;
        }

        $platform = $this->platform($in['platform'] ?? null);
        $values = ['lastActiveAt' => $now, 'lastPlatform' => $platform];
        if (! empty($in['app_version'])) {
            $values['appVersion'] = Str::limit((string) $in['app_version'], 20, '');
        }
        if (in_array($in['character'] ?? null, ['boy', 'girl'], true)) {
            $values['characterKey'] = $in['character'];
        }
        if (($name = self::cleanName($in['name'] ?? null)) !== null) {
            $values['username'] = $name;
        }
        if (($code = $this->countryCode($request, $in['locale'] ?? null)) !== null) {
            $values['countryCode'] = $code;
            $values['country'] = self::countryName($code);
        }
        $player->forceFill($values)->save();

        $this->addToDay($player, $platform, ['sessions' => 1]);

        return ['player' => $player, 'token' => $this->tokenFor($player), 'isNew' => $isNew];
    }

    /**
     * "Sign in with Google" on this phone's player. A Google account that already
     * plays (on another phone) takes over: the app gets that player's token and
     * progress, and this phone's own player stays as it was.
     *
     * @return array{player: GamePlayer, token: string, switched: bool}
     */
    public function googleSignIn(GamePlayer $player, string $idToken): array
    {
        $claims = GoogleIdToken::verify($idToken, (array) config('games.tupad.google_client_ids', []));
        if ($claims === null) {
            throw new TupadException('Google could not confirm that sign-in.', 422);
        }

        $owner = GamePlayer::forGame(self::GAME)->active()->where('googleSub', $claims['sub'])->orderBy('id')->first();
        if ($owner === null && $player->googleSub && $player->googleSub !== $claims['sub']) {
            // This phone plays as another Google account's player (signed out, then in with a new
            // account): the new account gets a player of its own, not that one.
            $owner = new GamePlayer();
            $owner->forceFill([
                'gameKey' => self::GAME,
                'remotePlayerId' => $this->newPlayerId(),
                'deviceId' => $player->deviceId,
                'registeredAt' => now(),
                'lastPlatform' => $player->lastPlatform,
                'appVersion' => $player->appVersion,
                'countryCode' => $player->countryCode,
                'country' => $player->country,
                'acumbamailStatus' => 'skipped',
                'delete_status' => 'active',
            ]);
        }
        $switched = $owner !== null && $owner->id !== $player->id;
        $target = $owner ?? $player;

        $values = ['googleSub' => $claims['sub'], 'signUpMethod' => 'google', 'lastActiveAt' => now()];
        if ($claims['email']) {
            $values['email'] = $claims['email'];
        }
        if (! $target->username && ($name = self::cleanName($claims['name'])) !== null) {
            $values['username'] = $name;
        }
        if ($switched) {
            // The phone's platform and version follow the player there.
            $values['lastPlatform'] = $player->lastPlatform ?: $target->lastPlatform;
            $values['appVersion'] = $player->appVersion ?: $target->appVersion;
        }
        $target->forceFill($values)->save();

        return ['player' => $target, 'token' => $this->tokenFor($target), 'switched' => $switched];
    }

    public function rename(GamePlayer $player, ?string $name, ?string $character = null): GamePlayer
    {
        $values = [];
        if (($clean = self::cleanName($name)) !== null) {
            $values['username'] = $clean;
        }
        if (in_array($character, ['boy', 'girl'], true)) {
            $values['characterKey'] = $character;
        }
        if ($values) {
            $player->forceFill($values)->save();
        }

        return $player;
    }

    // ------------------------------------------------------------------ runs and ads

    /**
     * A run ended. $in: level, map, result (cleared|died|quit), caught_by, score,
     * trash, money, seconds, character, app_version (validated by the controller).
     *
     * @return array{run: GameRun, best: int, rank: ?int, levelReached: int, flagged: bool}
     */
    public function recordRun(GamePlayer $player, array $in): array
    {
        $maxLevel = (int) config('games.tupad.max_level', 999);
        $seconds = max(0, min(4 * 3600, (int) ($in['seconds'] ?? 0)));
        $score = max(0, (int) ($in['score'] ?? 0));
        $flagged = $score > max(1, $seconds) * max(1, (int) config('games.tupad.max_score_per_second', 600));
        $result = in_array($in['result'] ?? null, ['cleared', 'died', 'quit'], true) ? $in['result'] : 'died';
        $level = max(1, min($maxLevel, (int) ($in['level'] ?? 1)));
        $character = in_array($in['character'] ?? null, ['boy', 'girl'], true) ? $in['character'] : $player->characterKey;
        $now = now();

        $run = DB::transaction(function () use ($player, $in, $seconds, $score, $flagged, $result, $level, $character, $now) {
            $run = GameRun::create([
                'gameKey' => self::GAME,
                'remotePlayerId' => $player->remotePlayerId,
                'level' => $level,
                'mapKey' => isset($in['map']) ? Str::limit(preg_replace('/[^a-z0-9_]/', '', strtolower((string) $in['map'])), 40, '') : null,
                'result' => $result,
                'caughtBy' => isset($in['caught_by']) ? Str::limit(preg_replace('/[^a-z0-9_]/', '', strtolower((string) $in['caught_by'])), 40, '') : null,
                'score' => $score,
                'trash' => max(0, (int) ($in['trash'] ?? 0)),
                'money' => max(0, (int) ($in['money'] ?? 0)),
                'seconds' => $seconds,
                'characterKey' => $character,
                'platform' => $player->lastPlatform,
                'appVersion' => ! empty($in['app_version']) ? Str::limit((string) $in['app_version'], 20, '') : $player->appVersion,
                'isFlagged' => $flagged,
                'endedAt' => $now,
                'delete_status' => 'active',
            ]);

            $player->forceFill([
                'gamesPlayed' => $player->gamesPlayed + 1,
                'wins' => $player->wins + ($result === 'cleared' ? 1 : 0),
                'losses' => $player->losses + ($result === 'died' ? 1 : 0),
                'totalScore' => $player->totalScore + ($flagged ? 0 : $score),
                'trashCollected' => $player->trashCollected + $run->trash,
                'moneyEarned' => $player->moneyEarned + $run->money,
                'secondsPlayed' => $player->secondsPlayed + $seconds,
                'bestScore' => $flagged ? $player->bestScore : max($player->bestScore, $score),
                'levelReached' => max($player->levelReached, $level),
                'characterKey' => $character,
                'lastActiveAt' => $now,
            ])->save();

            $daySeconds = (int) GameRun::forGame(self::GAME)->active()->where('remotePlayerId', $player->remotePlayerId)
                ->whereBetween('endedAt', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])->sum('seconds');
            $this->addToDay($player, $player->lastPlatform, [
                'matchesPlayed' => 1,
                'matchesWon' => $result === 'cleared' ? 1 : 0,
            ], ['minutesPlayed' => (int) round($daySeconds / 60)]);

            return $run;
        });

        return [
            'run' => $run,
            'best' => $player->bestScore,
            'rank' => $player->bestScore > 0 ? $this->rankOf($player) : null,
            'levelReached' => $player->levelReached,
            'flagged' => $flagged,
        ];
    }

    /** An ad was shown, or could not be ($event: shown | failed). */
    public function recordAd(GamePlayer $player, string $placement, string $event): void
    {
        if (! array_key_exists($placement, GameAdDaily::PLACEMENTS) || ! in_array($event, ['shown', 'failed'], true)) {
            throw new TupadException('Unknown ad placement or event.', 422);
        }
        $platform = $player->lastPlatform ?: 'android';
        $key = ['gameKey' => self::GAME, 'statDate' => now()->toDateString(), 'placement' => $placement, 'platform' => $platform];
        $this->increment('games_ad_daily', $key, [$event => 1], ['shown' => 0, 'failed' => 0]);

        if ($event === 'shown') {
            $player->forceFill(['adsShown' => $player->adsShown + 1])->save();
            $this->addToDay($player, $platform, ['adsShown' => 1]);
        }
    }

    // ------------------------------------------------------------------ the cloud save

    public function saveProgress(GamePlayer $player, array $save): void
    {
        $json = json_encode($save, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > (int) config('games.tupad.save_max_kb', 64) * 1024) {
            throw new TupadException('That save is too big.', 413);
        }
        $player->forceFill(['saveJson' => $json, 'saveUpdatedAt' => now()])->save();
    }

    public function loadProgress(GamePlayer $player): ?array
    {
        $save = json_decode((string) $player->saveJson, true);

        return is_array($save) ? $save : null;
    }

    // ------------------------------------------------------------------ rankings

    /** Where the player stands on the all-time best scores (1 = the best). */
    public function rankOf(GamePlayer $player): int
    {
        return GamePlayer::forGame(self::GAME)->active()->where('isBanned', false)
            ->where(function ($q) use ($player) {
                $q->where('bestScore', '>', $player->bestScore)
                    ->orWhere(fn ($w) => $w->where('bestScore', $player->bestScore)->where('id', '<', $player->id));
            })
            ->count() + 1;
    }

    /**
     * The leaderboard. $by: score (best single run) | level (furthest level, then
     * best score); $period (scores only): all | week | today.
     *
     * @return array<int, array{rank: int, playerId: int, name: string, score: int, level: int, character: ?string, country: ?string}>
     */
    public function leaderboard(string $by = 'score', string $period = 'all', int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        $period = in_array($period, ['all', 'week', 'today'], true) ? $period : 'all';
        $players = GamePlayer::forGame(self::GAME)->active()->where('isBanned', false);

        if ($by === 'level') {
            $rows = $players->where('levelReached', '>', 0)->orderByDesc('levelReached')->orderByDesc('bestScore')->orderBy('id')->limit($limit)->get()
                ->map(fn (GamePlayer $p) => [$p, $p->bestScore]);
        } elseif ($period === 'all') {
            $rows = $players->where('bestScore', '>', 0)->orderByDesc('bestScore')->orderBy('id')->limit($limit)->get()
                ->map(fn (GamePlayer $p) => [$p, $p->bestScore]);
        } else {
            $from = $period === 'today' ? now()->startOfDay() : now()->startOfWeek(Carbon::MONDAY);
            $best = GameRun::forGame(self::GAME)->active()->counted()->where('endedAt', '>=', $from)
                ->selectRaw('remotePlayerId, MAX(score) as best')->groupBy('remotePlayerId')
                ->orderByDesc('best')->limit($limit * 2)->pluck('best', 'remotePlayerId');
            $byId = $players->whereIn('remotePlayerId', $best->keys())->get()->keyBy('remotePlayerId');
            $rows = $best->filter(fn ($score, $id) => isset($byId[$id]) && $score > 0)
                ->map(fn ($score, $id) => [$byId[$id], (int) $score])->take($limit)->values();
        }

        return $rows->values()->map(fn (array $pair, int $i) => [
            'rank' => $i + 1,
            'playerId' => $pair[0]->remotePlayerId,
            'name' => $pair[0]->username ?: 'Player #' . $pair[0]->remotePlayerId,
            'score' => (int) $pair[1],
            'level' => (int) $pair[0]->levelReached,
            'character' => $pair[0]->characterKey,
            'country' => $pair[0]->countryCode,
        ])->all();
    }

    // ------------------------------------------------------------------ helpers

    /** A name for the leaderboard: printable, single spaces, 2 to 20 characters; null when there is none. */
    public static function cleanName(?string $name): ?string
    {
        $name = preg_replace('/[^\p{L}\p{N} ._\-\'!?]/u', '', (string) $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $name = mb_substr($name, 0, 20);

        return mb_strlen($name) >= 2 ? $name : null;
    }

    public static function countryName(string $code): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $code, 'en');
            if ($name && $name !== $code) {
                return $name;
            }
        }

        return self::COUNTRY_NAMES[$code] ?? $code;
    }

    private function platform($value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, self::PLATFORMS, true) ? $value : 'android';
    }

    /** Cloudflare's country for the caller, else the phone's region (en_PH, fil-PH). */
    private function countryCode(Request $request, $locale): ?string
    {
        $cf = strtoupper(trim((string) $request->header('CF-IPCountry')));
        if (preg_match('/^[A-Z]{2}$/', $cf) && ! in_array($cf, ['XX', 'T1'], true)) {
            return $cf;
        }
        if (preg_match('/[_-]([A-Za-z]{2})\b/', (string) $locale, $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    private function newPlayerId(): int
    {
        do {
            $id = random_int(100000000, 999999999);
        } while (GamePlayer::forGame(self::GAME)->where('remotePlayerId', $id)->exists());

        return $id;
    }

    /** Today's play row for the player, with counters added and columns set. */
    private function addToDay(GamePlayer $player, ?string $platform, array $add, array $set = []): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $key = ['gameKey' => self::GAME, 'remotePlayerId' => $player->remotePlayerId, 'activityDate' => now()->toDateString()];
        $this->increment('games_player_activity', $key, $add,
            ['sessions' => 0, 'matchesPlayed' => 0, 'matchesWon' => 0, 'minutesPlayed' => 0, 'adsShown' => 0, 'firstSeenAt' => $now, 'delete_status' => 'active'],
            $set + ['platform' => $platform, 'lastSeenAt' => $now]);
    }

    /** The row with $key (made first with $fresh when there is none), its counters raised by $add and $set written. */
    private function increment(string $table, array $key, array $add, array $fresh, array $set = []): void
    {
        $now = now()->format('Y-m-d H:i:s');
        if (! DB::table($table)->where($key)->exists()) {
            try {
                DB::table($table)->insert($key + $fresh + ['created_at' => $now, 'updated_at' => $now]);
            } catch (QueryException) {
                // Made by another request a moment ago: raised below.
            }
        }
        $grammar = DB::connection()->getQueryGrammar();
        $values = $set + ['updated_at' => $now];
        foreach ($add as $column => $by) {
            if ((int) $by !== 0) {
                $values[$column] = DB::raw($grammar->wrap($column) . ' + ' . (int) $by);
            }
        }
        DB::table($table)->where($key)->update($values);
    }
}
