<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use InvalidArgumentException;

/**
 * Which class talks to which developer app, and saving the accounts a
 * sign-in brings back. config('studio.platforms.*.app') says which app a
 * platform signs in with: facebook and instagram both go through Meta.
 */
final class StudioPlatforms
{
    /** @var array<string, class-string<StudioPlatform>> */
    public const APPS = [
        'meta' => MetaPlatform::class,
        'instagram' => InstagramLoginPlatform::class, // 2026-12-09: Creator accounts with no Facebook Page
        'google' => YoutubePlatform::class,
        'tiktok' => TiktokPlatform::class,
        'linkedin' => LinkedinPlatform::class,
        'linkedin_pages' => LinkedinPagesPlatform::class, // 2026-12-09: company Pages (Community Management API)
        'pinterest' => PinterestPlatform::class, // 2026-12-09
        'extension' => ExtensionPlatform::class, // 2026-12-09: Facebook profile + Reddit, posted by the Sharer extension
        'x' => XPlatform::class, // off since 2026-12-09
    ];

    /**
     * The platforms Studio offers (connect, schedule, Post library, Page growth):
     * config('studio.platforms') without the ones turned off (X since 2026-12-09).
     *
     * @return array<string, array>
     */
    public static function offered(): array
    {
        return array_filter((array) config('studio.platforms', []), fn ($p) => empty($p['off']));
    }

    public static function isOff(string $platform): bool
    {
        return ! empty(config('studio.platforms.' . $platform . '.off'));
    }

    /** Developer apps Settings asks for: config('studio.apps') without the ones turned off. */
    public static function offeredApps(): array
    {
        return array_filter((array) config('studio.apps', []), fn ($a) => empty($a['off']));
    }

    /** True for a platform the Sharer extension posts (no API): Facebook profile, Reddit. */
    public static function viaExtension(string $platform): bool
    {
        return self::appOf($platform) === 'extension';
    }

    /**
     * The class that posts for this account: its platform's app, unless the
     * account was signed in through another one (meta.app, e.g. an Instagram
     * account connected with Instagram's own login).
     */
    public static function forAccount(StudioAccount $account): StudioPlatform
    {
        $app = (string) (((array) $account->meta)['app'] ?? '');

        return $app !== '' && isset(self::APPS[$app]) ? self::forApp($app) : self::forPlatform((string) $account->platform);
    }

    public static function forApp(string $app): StudioPlatform
    {
        $class = self::APPS[$app] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException('There is no Studio app called "' . $app . '".');
        }

        return new $class($app);
    }

    public static function forPlatform(string $platform): StudioPlatform
    {
        $app = (string) config('studio.platforms.' . $platform . '.app', '');
        if ($app === '') {
            throw new InvalidArgumentException('The Studio cannot post to "' . $platform . '".');
        }

        return self::forApp($app);
    }

    /** The app a platform signs in with ("facebook" -> "meta"). */
    public static function appOf(string $platform): ?string
    {
        $app = config('studio.platforms.' . $platform . '.app');

        return $app ? (string) $app : null;
    }

    /**
     * Saves one candidate from connect() for $brand. The same account
     * connected again (same brand, platform and id) is updated in place and
     * revived: connected, no error, its new tokens. A reconnect that brings
     * no refresh token keeps the one already saved.
     */
    public static function saveAccount(StudioBrand $brand, array $candidate, int $userId): StudioAccount
    {
        $platform = (string) ($candidate['platform'] ?? '');
        $externalId = trim((string) ($candidate['externalId'] ?? ''));
        if ($platform === '' || ! config('studio.platforms.' . $platform) || $externalId === '') {
            throw new InvalidArgumentException('That is not an account the Studio can connect.');
        }

        $account = StudioAccount::active()
            ->where('brandId', $brand->id)
            ->where('platform', $platform)
            ->where('externalId', $externalId)
            ->first();
        if (! $account) {
            $account = new StudioAccount([
                'usersId' => $userId,
                'brandId' => $brand->id,
                'platform' => $platform,
                'externalId' => mb_substr($externalId, 0, 120),
                'delete_status' => 'active',
            ]);
        }

        $refresh = (string) ($candidate['refreshToken'] ?? '');
        // meta is merged, but meta.app says which app's token the account holds: a sign-in through its platform's
        // own app (no meta.app) must not keep another app's (an Instagram account reconnected through its Page)
        $meta = array_merge((array) $account->meta, (array) ($candidate['meta'] ?? []));
        if (! array_key_exists('app', (array) ($candidate['meta'] ?? []))) {
            unset($meta['app']);
        }
        $fields = [
            'name' => self::cut($candidate['name'] ?? null, 150),
            'username' => self::cut($candidate['username'] ?? null, 150),
            'avatarUrl' => ($candidate['avatarUrl'] ?? null) ?: null,
            'profileUrl' => self::cut($candidate['profileUrl'] ?? null, 500),
            'accessToken' => $candidate['accessToken'] ?? null,
            'tokenExpiresAt' => $candidate['tokenExpiresAt'] ?? null,
            'scopes' => self::cut($candidate['scopes'] ?? null, 500),
            'meta' => $meta,
            'status' => 'connected',
            'lastError' => null,
            'connectedAt' => StudioPlatform::now(),
        ];
        if ($refresh !== '' || ! $account->exists) {
            $fields['refreshToken'] = $refresh !== '' ? $refresh : null;
            $fields['refreshExpiresAt'] = $candidate['refreshExpiresAt'] ?? null;
        }
        $account->forceFill($fields)->save();

        return $account;
    }

    private static function cut($value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
