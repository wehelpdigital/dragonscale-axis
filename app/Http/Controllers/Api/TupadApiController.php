<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GameAdDaily;
use App\Models\GamePlayer;
use App\Services\Games\TupadException;
use App\Services\Games\TupadGame;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * /api/tupad/v1: what Tupad Run's app (com.dragonscalegames.tupadrun) asks DS
 * AXIS. Every answer is JSON with "ok"; a refusal also has "error" and "message".
 *
 *   GET  /config     what the app should do (ads), for anyone
 *   GET  /top        the leaderboard (by=score|level, period=all|week|today, limit)
 *   POST /hello      the app starts: device_id (the phone's own random id),
 *                    platform, app_version, locale, name, character -> the
 *                    player, its token and the config
 *
 *   With "Authorization: Bearer <token>" (TupadPlayerToken):
 *   POST /run        a run ended: level, map, result (cleared|died|quit),
 *                    caught_by, score, trash, money, seconds, character; signed
 *                    (ts, sig) once TUPAD_API_KEY is set
 *   POST /ad         an ad: placement (app_open|run_start|death|next_level),
 *                    event (shown|failed)
 *   POST /google     "Sign in with Google": id_token (+ save, this phone's
 *                    progress) -> the player (maybe another phone's), token, save
 *   POST /profile    name, character
 *   GET  /save       the cloud copy of the progress
 *   POST /save       save: the progress to keep
 */
class TupadApiController extends Controller
{
    public function __construct(private TupadGame $game) {}

    public function config(Request $request): JsonResponse
    {
        return response()->json(['ok' => true] + $this->game->appConfig($this->game->playerForToken($request->bearerToken())));
    }

    public function top(Request $request): JsonResponse
    {
        $by = $request->query('by') === 'level' ? 'level' : 'score';
        $period = (string) $request->query('period', 'all');
        $limit = (int) $request->query('limit', config('games.tupad.leaderboard_size', 50));
        $rows = $this->game->leaderboard($by, $period, $limit);

        $answer = ['ok' => true, 'by' => $by, 'period' => $by === 'level' ? 'all' : $period, 'scores' => $rows];
        if ($me = $this->game->playerForToken($request->bearerToken())) {
            $answer['me'] = [
                'playerId' => $me->remotePlayerId,
                'best' => $me->bestScore,
                'level' => $me->levelReached,
                'rank' => $me->bestScore > 0 ? $this->game->rankOf($me) : null,
            ];
        }

        return response()->json($answer);
    }

    public function hello(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'device_id' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'platform' => ['nullable', 'string', 'max:20'],
            'app_version' => ['nullable', 'string', 'max:20'],
            'locale' => ['nullable', 'string', 'max:20'],
            'name' => ['nullable', 'string', 'max:60'],
            'character' => ['nullable', 'string', 'max:10'],
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }

        return $this->answer(function () use ($request) {
            $hello = $this->game->hello($request->all(), $request->bearerToken(), $request);

            return [
                'player' => $this->playerView($hello['player']),
                'token' => $hello['token'],
                'new' => $hello['isNew'],
                'config' => $this->game->appConfig($hello['player']),
            ];
        });
    }

    public function run(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'level' => ['required', 'integer', 'min:1', 'max:' . (int) config('games.tupad.max_level', 999)],
            'map' => ['nullable', 'string', 'max:40'],
            'result' => ['required', 'in:cleared,died,quit'],
            'caught_by' => ['nullable', 'string', 'max:40'],
            'score' => ['required', 'integer', 'min:0', 'max:100000000'],
            'trash' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'money' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'character' => ['nullable', 'string', 'max:10'],
            'app_version' => ['nullable', 'string', 'max:20'],
            'ts' => ['nullable', 'integer'],
            'sig' => ['nullable', 'string', 'max:128'],
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }
        $player = $this->player($request);
        if (! $this->signed($request, $player)) {
            return $this->refuse('That run was not signed by the game.', 403, 'bad signature');
        }

        return $this->answer(function () use ($request, $player) {
            $done = $this->game->recordRun($player, $request->all());

            return ['runId' => $done['run']->id, 'best' => $done['best'], 'rank' => $done['rank'], 'levelReached' => $done['levelReached'], 'flagged' => $done['flagged']];
        });
    }

    public function ad(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'placement' => ['required', 'in:' . implode(',', array_keys(GameAdDaily::PLACEMENTS))],
            'event' => ['required', 'in:shown,failed'],
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }

        return $this->answer(function () use ($request) {
            $this->game->recordAd($this->player($request), (string) $request->input('placement'), (string) $request->input('event'));

            return [];
        });
    }

    public function google(Request $request): JsonResponse
    {
        if ((array) config('games.tupad.google_client_ids', []) === []) {
            return $this->refuse('Google sign-in is not set up yet (TUPAD_GOOGLE_CLIENT_IDS).', 503, 'not set up');
        }
        $validator = Validator::make($request->all(), [
            'id_token' => ['required', 'string', 'max:4096'],
            'save' => ['nullable', 'array'],
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }

        return $this->answer(function () use ($request) {
            $done = $this->game->googleSignIn($this->player($request), (string) $request->input('id_token'));
            $player = $done['player'];
            // A player's first sign-in keeps this phone's progress as their cloud copy.
            if (! $player->saveJson && is_array($request->input('save')) && $request->input('save') !== []) {
                $this->game->saveProgress($player, $request->input('save'));
            }

            return [
                'player' => $this->playerView($player),
                'token' => $done['token'],
                'switched' => $done['switched'],
                'save' => $this->game->loadProgress($player),
            ];
        });
    }

    public function profile(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:60'],
            'character' => ['nullable', 'string', 'max:10'],
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }

        return $this->answer(fn () => ['player' => $this->playerView(
            $this->game->rename($this->player($request), $request->input('name'), $request->input('character'))
        )]);
    }

    public function loadSave(Request $request): JsonResponse
    {
        $player = $this->player($request);

        return response()->json(['ok' => true, 'save' => $this->game->loadProgress($player),
            'savedAt' => $player->saveUpdatedAt?->toIso8601String()]);
    }

    public function save(Request $request): JsonResponse
    {
        if (! is_array($request->input('save'))) {
            return $this->refuse('Send the progress as "save".', 422);
        }

        return $this->answer(function () use ($request) {
            $this->game->saveProgress($this->player($request), $request->input('save'));

            return [];
        });
    }

    // ------------------------------------------------------------------

    private function player(Request $request): GamePlayer
    {
        return $request->attributes->get('tupadPlayer');
    }

    /** What the app keeps about its player. */
    private function playerView(GamePlayer $player): array
    {
        return [
            'id' => $player->remotePlayerId,
            'name' => $player->username,
            'character' => $player->characterKey,
            'google' => $player->googleSub !== null,
            'email' => $player->email,
            'best' => $player->bestScore,
            'levelReached' => $player->levelReached,
            'runs' => $player->gamesPlayed,
            'adFree' => (bool) $player->adFree,
        ];
    }

    /**
     * Once TUPAD_API_KEY is set, a run carries ts (unix seconds, within 15 minutes
     * of now) and sig = HMAC-SHA256("{playerId}|{level}|{score}|{seconds}|{ts}", key).
     */
    private function signed(Request $request, GamePlayer $player): bool
    {
        $key = (string) config('games.tupad.api_key');
        if ($key === '') {
            return true;
        }
        $ts = (int) $request->input('ts');
        if (abs(time() - $ts) > 900) {
            return false;
        }
        $message = implode('|', [$player->remotePlayerId, (int) $request->input('level'), (int) $request->input('score'), (int) $request->input('seconds'), $ts]);

        return hash_equals(hash_hmac('sha256', $message, $key), strtolower((string) $request->input('sig')));
    }

    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json(['ok' => true] + $work());
        } catch (TupadException $e) {
            return $this->refuse($e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            Log::error('[Games] Tupad Run API failed: ' . $e->getMessage());

            return $this->refuse('Something went wrong. Please try again.', 500, 'server');
        }
    }

    private function refuse(string $message, int $status, ?string $error = null): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error ?? 'invalid', 'message' => $message], $status);
    }
}
