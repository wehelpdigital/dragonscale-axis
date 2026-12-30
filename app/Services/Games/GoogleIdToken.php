<?php

namespace App\Services\Games;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A Google ID token (from "Sign in with Google" in a game's app), checked with
 * Google: it must be Google's, still valid, and made for one of the game's own
 * OAuth client IDs (aud). Answers who signed in, or null.
 */
class GoogleIdToken
{
    public const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    /**
     * @param  string[]  $audiences  the game's OAuth client IDs
     * @return array{sub: string, email: ?string, name: ?string, picture: ?string}|null
     */
    public static function verify(string $idToken, array $audiences): ?array
    {
        $idToken = trim($idToken);
        $audiences = array_values(array_filter(array_map('trim', $audiences)));
        if ($idToken === '' || strlen($idToken) > 4096 || $audiences === []) {
            return null;
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get(self::TOKENINFO_URL, ['id_token' => $idToken]);
        } catch (\Throwable $e) {
            Log::warning('[Games] Google sign-in could not be checked: ' . $e->getMessage());

            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        $claims = (array) $response->json();
        $sub = (string) ($claims['sub'] ?? '');
        if ($sub === ''
            || ! in_array((string) ($claims['aud'] ?? ''), $audiences, true)
            || ! in_array((string) ($claims['iss'] ?? ''), ['accounts.google.com', 'https://accounts.google.com'], true)
            || (int) ($claims['exp'] ?? 0) < time()) {
            return null;
        }
        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            'sub' => $sub,
            'email' => $verified && ! empty($claims['email']) ? strtolower((string) $claims['email']) : null,
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
            'picture' => isset($claims['picture']) ? (string) $claims['picture'] : null,
        ];
    }
}
