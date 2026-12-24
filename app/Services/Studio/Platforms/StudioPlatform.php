<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioStorage;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * One developer app (Meta, Google, TikTok, LinkedIn, X): how an admin signs a
 * brand's account in through it, and how a post goes out through it.
 *
 * Every error is a RuntimeException whose message fits on the posts screen,
 * carries the platform's own words and says what to do next. Its code tells
 * the publisher what to do with it:
 *   RETRY (1)      the platform was down or busy: try again in a few minutes
 *   SIGNED_OUT (2) the platform refused the token: the account needs reconnecting
 *   anything else  a refusal another try will not change
 */
abstract class StudioPlatform
{
    public const RETRY = 1;

    public const SIGNED_OUT = 2;

    /** Seconds for an ordinary API call. */
    public const TIMEOUT = 45;

    /** Seconds for one upload request (a piece of a video). */
    public const UPLOAD_TIMEOUT = 300;

    public function __construct(protected string $app)
    {
    }

    public function app(): string
    {
        return $this->app;
    }

    /** "TikTok", "Meta (Facebook + Instagram)"... */
    public function label(): string
    {
        return (string) config('studio.apps.' . $this->app . '.label', ucfirst($this->app));
    }

    /** The developer app's id and secret are saved on Studio > Settings. */
    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function clientId(): string
    {
        return (string) StudioSetting::get('app.' . $this->app . '.id', '');
    }

    public function clientSecret(): string
    {
        return (string) StudioSetting::get('app.' . $this->app . '.secret', '');
    }

    /** True when the sign-in needs a PKCE code_challenge (S256) and its verifier back. */
    public function usesPkce(): bool
    {
        return false;
    }

    /**
     * Checks the saved app with the platform before the admin is sent to sign
     * in, and throws a RuntimeException saying what to fix. A platform whose
     * sign-in page explains a wrong app well enough checks nothing.
     */
    public function checkApp(): void
    {
    }

    /** Where to send the admin to sign in; $state comes back on the callback. */
    abstract public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string;

    /**
     * Trades the callback's code for tokens and lists the accounts it can post
     * as (a Meta sign-in can bring several Pages and Instagram accounts).
     * Each candidate: platform, externalId, name, username, avatarUrl,
     * profileUrl, accessToken, refreshToken, tokenExpiresAt (Carbon|null),
     * refreshExpiresAt (Carbon|null), scopes, meta (array).
     *
     * @return list<array<string, mixed>>
     */
    abstract public function connect(string $code, string $redirect, ?string $verifier = null): array;

    /**
     * Renews the access token when it runs out within 10 minutes. A platform
     * that refuses sets the account to expired and throws (code 0).
     */
    public function refreshIfNeeded(StudioAccount $a): void
    {
    }

    /**
     * Sends the post (or starts it: an upload the platform still has to process).
     * $m is its first file, null for a words-only post (2026-12-14); all of its
     * files, in order, are files($t, $m): one file as before, several photos make
     * the platform's album / carousel / gallery.
     */
    abstract public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult;

    /**
     * The target's files in order (StudioPostTarget::mediaIdList(): its own
     * finished files, else the post's), loaded; [] = a words-only post. A file
     * that is gone or not ready throws. $m (the first file, as handed to
     * publish()) stands in when the target names none.
     *
     * @return list<StudioMedia>
     */
    public static function files(StudioPostTarget $t, ?StudioMedia $m = null): array
    {
        $ids = $t->mediaIdList();
        if ($ids === []) {
            return $m ? [$m] : [];
        }
        $rows = StudioMedia::whereIn('id', $ids)->get()->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $file = $m && (int) $m->id === (int) $id ? $m : $rows->get($id);
            if (! $file || $file->delete_status !== 'active' || $file->status !== 'ready' || ! $file->path) {
                throw new RuntimeException('A photo or video of this post is no longer in the library. Pick it again (or another one) and retry.');
            }
            $out[] = $file;
        }

        return $out;
    }

    /**
     * Several files: they must all be photos (video posts stay one video), at most $max. Since
     * 2026-12-24 a post may mix photos and videos; a platform that cannot gets its own files of it.
     */
    protected static function photosOnly(array $files, int $max, string $label): void
    {
        foreach ($files as $f) {
            if ($f->kind !== 'image') {
                throw new RuntimeException($label . ' posts several files only as photos: a video goes out alone. Edit the post and pick what goes to ' . $label . ' in step 4 (Finish for each), or post the video on its own.');
            }
        }
        if ($max > 0 && count($files) > $max) {
            throw new RuntimeException($label . ' takes at most ' . $max . ' photos in one post; this one has ' . count($files) . '. Take some off and retry.');
        }
    }

    /** Asks how a publish left in "processing" is doing ($t->processing holds what it waits on). */
    public function check(StudioPostTarget $t): PublishResult
    {
        throw new RuntimeException($this->label() . ' has nothing to wait for on this post.');
    }

    // ------------------------------------------------------------------
    // PKCE (X): the controller keeps the verifier in the session.

    public static function pkceVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    // ------------------------------------------------------------------

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    protected function http(int $timeout = self::TIMEOUT): PendingRequest
    {
        return Http::timeout($timeout)->connectTimeout(20);
    }

    protected static function query(array $params): string
    {
        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    protected function requireConfigured(): void
    {
        if (! $this->configured()) {
            $app = (array) config('studio.apps.' . $this->app, []);
            throw new RuntimeException('The ' . $this->label() . ' app is not set up yet: add its '
                . ($app['idLabel'] ?? 'ID') . ' and ' . ($app['secretLabel'] ?? 'secret') . ' in Studio > Settings first.');
        }
    }

    /** A candidate account with every key connect() promises. */
    protected function candidate(string $platform, array $fields): array
    {
        return array_merge([
            'platform' => $platform,
            'externalId' => '',
            'name' => null,
            'username' => null,
            'avatarUrl' => null,
            'profileUrl' => null,
            'accessToken' => null,
            'refreshToken' => null,
            'tokenExpiresAt' => null,
            'refreshExpiresAt' => null,
            'scopes' => null,
            'meta' => [],
        ], $fields);
    }

    protected static function expiresIn($seconds): ?Carbon
    {
        $seconds = (int) $seconds;

        return $seconds > 0 ? self::now()->addSeconds($seconds) : null;
    }

    /** The account's token, or a "reconnect" error when it is missing or cannot be read. */
    protected function token(StudioAccount $a): string
    {
        $token = (string) $a->accessToken;
        if ($token === '') {
            throw new RuntimeException('The saved sign-in for ' . $a->displayName() . ' cannot be read. Reconnect the account in Studio > Accounts, then retry.', self::SIGNED_OUT);
        }

        return $token;
    }

    /** The sign-in cannot be renewed: the account shows as expired until it is reconnected. */
    protected function signInEnded(StudioAccount $a, string $message): never
    {
        $a->forceFill(['status' => 'expired', 'lastError' => mb_substr($message, 0, 480)])->save();

        throw new RuntimeException($message, 0);
    }

    /**
     * Runs $renew for one account at a time. TikTok and X hand out a new
     * refresh token on every renewal and the old one stops working, so two
     * renewals at once (the every-minute run and a "post now") would end the
     * sign-in. The second one waits, reads the account again and, finding a
     * fresh token, does nothing.
     */
    protected function renewAlone(StudioAccount $a, callable $renew): void
    {
        if (! Cache::getStore() instanceof \Illuminate\Contracts\Cache\LockProvider) {
            $renew();

            return;
        }
        try {
            Cache::lock('studio-renew-' . $a->id, 60)->block(30, function () use ($a, $renew) {
                if ($a->exists) {
                    $a->refresh();
                }
                if ($a->tokenExpiring(10)) {
                    $renew();
                }
            });
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('Another renewal of the ' . $this->label() . ' sign-in is still running; trying again shortly.', self::RETRY);
        }
    }

    /** Saves a renewed token on the account. */
    protected function saveTokens(StudioAccount $a, array $fields): void
    {
        $a->forceFill(array_merge(['status' => 'connected', 'lastError' => null], $fields))->save();
    }

    protected function fileSize(StudioMedia $m): int
    {
        $size = $m->path ? StudioStorage::size($m->path) : 0;
        if ($size <= 0) {
            throw new RuntimeException('The file of this post is missing from storage (or is empty). Export it again and pick the new file.');
        }

        return $size;
    }

    /** $length bytes of the stored file from $offset: uploads go in pieces, never the whole video in memory. */
    protected function bytes(StudioMedia $m, int $offset, int $length): string
    {
        $bytes = StudioStorage::readRange((string) $m->path, $offset, $length);
        if (strlen($bytes) !== $length) {
            throw new RuntimeException('The stored file could not be read (got ' . strlen($bytes) . ' of ' . $length . ' bytes at ' . $offset . ').', self::RETRY);
        }

        return $bytes;
    }

    /** [offset, length] pieces of a $size-byte file, $piece bytes each (the last one smaller). */
    protected static function pieces(int $size, int $piece): array
    {
        $piece = max(1, $piece);
        $out = [];
        for ($offset = 0; $offset < $size; $offset += $piece) {
            $out[] = [$offset, min($piece, $size - $offset)];
        }

        return $out;
    }

    /**
     * Tells the publisher this upload is still going (a big video can take
     * longer than the "stopped half-way" window between two pieces' worth).
     */
    protected function stillWorking(StudioPostTarget $t): void
    {
        if ($t->exists) {
            StudioPostTarget::whereKey($t->id)->where('status', 'publishing')->update(['updated_at' => self::now()]);
        }
    }

    /** A target option by its camelCase key (snake_case accepted too). */
    protected function option(StudioPostTarget $t, string $key, $default = null)
    {
        $value = $t->option($key);
        if ($value === null) {
            $value = $t->option(Str::snake($key));
        }

        return ($value === null || $value === '') ? $default : $value;
    }

    protected function flag(StudioPostTarget $t, string $key, bool $default = false): bool
    {
        $value = $this->option($t, $key);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    protected static function seconds(StudioMedia $m): ?float
    {
        return $m->durationMs ? $m->durationMs / 1000 : null;
    }

    /**
     * The cover frame of a reel made from a design (2026-12-09, studio-reel.js
     * saves meta.coverMs: the frame with everything in), in milliseconds; 0 =
     * none (the platform picks).
     */
    protected static function coverMs(StudioMedia $m): int
    {
        $ms = (int) (((array) $m->meta)['coverMs'] ?? 0);
        $len = (int) ($m->durationMs ?: 0);

        return $ms > 0 && ($len === 0 || $ms < $len) ? $ms : 0;
    }

    /** Instagram's Reel cover: thumb_offset, when the reel has one. */
    protected static function coverOffset(StudioMedia $m): array
    {
        $ms = self::coverMs($m);

        return $ms > 0 ? ['thumb_offset' => $ms] : [];
    }

    /** A short piece of a response body for an error message. */
    protected static function snippet(?string $body, int $length = 200): string
    {
        $body = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $body)) ?? '');

        return mb_substr($body, 0, $length);
    }
}
