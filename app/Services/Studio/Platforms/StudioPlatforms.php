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

    /**
     * True for a platform whose one account posts for every company that uses it
     * (config oneForAll: the admin's LinkedIn profile since 2026-12-09).
     */
    public static function oneForAll(string $platform): bool
    {
        return ! empty(config('studio.platforms.' . $platform . '.oneForAll'));
    }

    /** @return list<string> the platforms whose one account posts for every company (the LinkedIn profile) */
    public static function oneForAllPlatforms(): array
    {
        return array_values(array_filter(array_keys((array) config('studio.platforms', [])), fn ($p) => self::oneForAll((string) $p)));
    }

    /**
     * Puts a one-for-all account (the LinkedIn profile) on every other company
     * that posts to its platform: the same sign-in, a row per company, since the
     * scheduler, the Post library and Results all work per company. A company
     * that already has an account of its own on the platform keeps it; one that
     * has this same account gets its sign-in renewed.
     *
     * (2026-12-31, the user: "make company LinkedIn posts go to each admin's own
     * profile") Each admin's own: the profile is its admin's (usersId), copied on
     * every company and on that admin's own personal account, never on another
     * admin's; a company keeps one copy per admin, and each admin's composer shows
     * only theirs (StudioAccount::usableBy).
     */
    public static function shareAccount(StudioAccount $account): void
    {
        if (! self::oneForAll((string) $account->platform) || $account->delete_status !== 'active') {
            return;
        }
        $owner = (int) $account->usersId;
        foreach (StudioBrand::active()->get() as $brand) {
            if ((int) $brand->id === (int) $account->brandId || ! $brand->usesPlatform((string) $account->platform) || ! $brand->visibleTo($owner)) {
                continue;
            }
            $rows = StudioAccount::active()->where('brandId', $brand->id)->where('platform', $account->platform)->where('usersId', $owner)->get();
            $copy = $rows->firstWhere('externalId', $account->externalId);
            if (! $copy && $rows->isNotEmpty()) {
                continue;
            }
            $copy ??= new StudioAccount([
                'usersId' => $account->usersId,
                'brandId' => $brand->id,
                'platform' => $account->platform,
                'externalId' => $account->externalId,
                'delete_status' => 'active',
            ]);
            foreach (['name', 'username', 'avatarUrl', 'profileUrl', 'accessToken', 'refreshToken', 'tokenExpiresAt', 'refreshExpiresAt',
                'scopes', 'meta', 'status', 'lastError', 'connectedAt'] as $field) {
                $copy->{$field} = $account->{$field};
            }
            $copy->save();
        }
    }

    /**
     * A company that starts posting to a one-for-all platform gets the account already connected on another
     * company: (2026-12-31) every admin's own, each admin's on their own personal account only.
     */
    public static function shareTo(StudioBrand $brand): void
    {
        foreach (array_keys(self::offered()) as $platform) {
            if (! self::oneForAll($platform) || ! $brand->usesPlatform($platform)) {
                continue;
            }
            $owners = StudioAccount::active()->where('platform', $platform)->whereNotNull('usersId')
                ->when($brand->ownerId, fn ($q) => $q->where('usersId', (int) $brand->ownerId))
                ->distinct()->pluck('usersId')->map(fn ($v) => (int) $v)->all();
            foreach ($owners as $owner) {
                if (! $brand->visibleTo($owner) || StudioAccount::active()->where('brandId', $brand->id)->where('platform', $platform)->where('usersId', $owner)->exists()) {
                    continue;
                }
                $source = StudioAccount::active()->where('platform', $platform)->where('usersId', $owner)
                    ->whereIn('brandId', StudioBrand::active()->visibleTo($owner)->select('id'))
                    ->orderByRaw("case when status = 'connected' then 0 else 1 end")->orderByDesc('connectedAt')->orderByDesc('id')->first();
                if ($source) {
                    self::shareAccount($source);
                }
            }
        }
    }

    /** True for a platform the Sharer extension posts (no API): Facebook profile, Reddit. */
    public static function viaExtension(string $platform): bool
    {
        return self::appOf($platform) === 'extension';
    }

    /**
     * True for an account the Sharer extension posts for: a Facebook profile, a subreddit, and since
     * 2026-12-26 a TikTok account added "through the extension" (meta.app extension; TikTok's API
     * accounts keep their API).
     */
    public static function viaExtensionAccount(StudioAccount $account): bool
    {
        return self::viaExtension((string) $account->platform) || (((array) $account->meta)['app'] ?? null) === 'extension';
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
            ->when(self::oneForAll($platform), fn ($q) => $q->where('usersId', $userId)) // (2026-12-31) each admin's own copy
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
        self::shareAccount($account); // the LinkedIn profile: the same sign-in on every company that posts to LinkedIn

        return $account;
    }

    private static function cut($value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
