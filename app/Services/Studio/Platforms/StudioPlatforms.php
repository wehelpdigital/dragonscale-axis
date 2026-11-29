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
        'google' => YoutubePlatform::class,
        'tiktok' => TiktokPlatform::class,
        'linkedin' => LinkedinPlatform::class,
        'x' => XPlatform::class,
    ];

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
        $fields = [
            'name' => self::cut($candidate['name'] ?? null, 150),
            'username' => self::cut($candidate['username'] ?? null, 150),
            'avatarUrl' => ($candidate['avatarUrl'] ?? null) ?: null,
            'profileUrl' => self::cut($candidate['profileUrl'] ?? null, 500),
            'accessToken' => $candidate['accessToken'] ?? null,
            'tokenExpiresAt' => $candidate['tokenExpiresAt'] ?? null,
            'scopes' => self::cut($candidate['scopes'] ?? null, 500),
            'meta' => array_merge((array) $account->meta, (array) ($candidate['meta'] ?? [])),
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
