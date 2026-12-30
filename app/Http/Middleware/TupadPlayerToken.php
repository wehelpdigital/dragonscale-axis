<?php

namespace App\Http\Middleware;

use App\Services\Games\TupadGame;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tupad Run's app, for /api/tupad/v1/* after hello: "Authorization: Bearer" with
 * the token hello gave the player. 401 ("bad token": the app says hello again)
 * for a missing, unknown or deleted one. The player is the request's
 * "tupadPlayer" attribute.
 */
class TupadPlayerToken
{
    public function __construct(private TupadGame $game) {}

    public function handle(Request $request, Closure $next): Response
    {
        $player = $this->game->playerForToken($request->bearerToken());
        if (! $player) {
            return response()->json(['ok' => false, 'error' => 'bad token', 'message' => 'Say hello first.'], 401);
        }
        if ($player->isBanned) {
            return response()->json(['ok' => false, 'error' => 'banned', 'message' => 'This player can no longer play online.'], 403);
        }
        $request->attributes->set('tupadPlayer', $player);

        return $next($request);
    }
}
