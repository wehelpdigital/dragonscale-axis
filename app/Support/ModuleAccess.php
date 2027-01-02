<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Which parts of DS AXIS an account opens (2027-01-02, config/modules.php).
 *
 * Admin accounts (users.accountType "admin", every account made before) open everything. Sub
 * accounts open only the modules ticked for them (users.modules): the sidebar and the top bar
 * ask can() before showing a module, and App\Http\Middleware\ModuleGate asks pathAllowed()
 * on every page (deny by default). Studio companies follow studioBrandKeys(): a sub account
 * that has Studio only through Veterinary Dentistry's Group Poster sees that company alone.
 */
class ModuleAccess
{
    public const ADMIN = 'admin';

    public const SUB = 'sub';

    /** @var array<int, array{sub: bool, keys: list<string>}> */
    private static array $cache = [];

    private static ?bool $columns = null;

    /** The modules an account can be given: key => config (label, about, section, paths, except, home, parent, brands). */
    public static function modules(): array
    {
        return (array) config('modules.modules', []);
    }

    public static function parents(): array
    {
        return (array) config('modules.parents', []);
    }

    /** The modules grouped for Admin Users' tick boxes: section => [parent or key => [label, children|about]]. */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::modules() as $key => $m) {
            $section = (string) ($m['section'] ?? 'Other');
            $parent = $m['parent'] ?? null;
            if ($parent) {
                $out[$section][$parent] ??= ['label' => (string) (self::parents()[$parent]['label'] ?? $parent), 'children' => []];
                $out[$section][$parent]['children'][$key] = $m;
            } else {
                $out[$section][$key] = $m;
            }
        }

        return $out;
    }

    /** True once users.accountType is there (migration 2027_01_02_100000). */
    public static function hasColumns(): bool
    {
        try {
            return self::$columns ??= Schema::hasColumn('users', 'accountType');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function forget(?int $userId = null): void
    {
        if ($userId === null) {
            self::$cache = [];
            self::$columns = null;
        } else {
            unset(self::$cache[$userId]);
        }
    }

    /** @return array{sub: bool, keys: list<string>} */
    private static function of($user): array
    {
        if (is_int($user) || (is_string($user) && ctype_digit($user))) {
            $id = (int) $user;
            if (isset(self::$cache[$id])) {
                return self::$cache[$id];
            }
            $user = Auth::id() === $id ? Auth::user() : User::find($id);
        }
        if (! $user instanceof User) {
            return ['sub' => false, 'keys' => []];
        }
        $id = (int) $user->getKey();
        if (isset(self::$cache[$id])) {
            return self::$cache[$id];
        }
        $sub = self::hasColumns() && (string) ($user->getAttribute('accountType') ?? self::ADMIN) === self::SUB;

        return self::$cache[$id] = ['sub' => $sub, 'keys' => $sub ? self::clean($user->getAttribute('modules')) : []];
    }

    /** Only the keys config/modules.php knows, once each, in its order. */
    public static function clean($keys): array
    {
        if (is_string($keys)) {
            $keys = json_decode($keys, true);
        }
        $keys = array_map('strval', array_filter((array) $keys, 'is_scalar'));

        return array_values(array_filter(array_keys(self::modules()), fn ($k) => in_array($k, $keys, true)));
    }

    /** A sub account (opens only its ticked modules). */
    public static function isSub($user = null): bool
    {
        return self::of($user ?? Auth::user())['sub'];
    }

    /** The module keys the account opens (an admin: every one). */
    public static function keys($user = null): array
    {
        $a = self::of($user ?? Auth::user());

        return $a['sub'] ? $a['keys'] : array_keys(self::modules());
    }

    /**
     * May the account open this module? A parent key (vetdentistry) is true when any of its parts is
     * ticked; "users" (and an unknown key) only for admins.
     */
    public static function can(string $key, $user = null): bool
    {
        $a = self::of($user ?? Auth::user());
        if (! $a['sub']) {
            return true;
        }
        if (isset(self::parents()[$key])) {
            return self::childrenOf($key) !== [] && array_intersect(self::childrenOf($key), $a['keys']) !== [];
        }

        return in_array($key, $a['keys'], true);
    }

    public static function canAny(array $keys, $user = null): bool
    {
        foreach ($keys as $k) {
            if (self::can((string) $k, $user)) {
                return true;
            }
        }

        return false;
    }

    public static function childrenOf(string $parent): array
    {
        return array_keys(array_filter(self::modules(), fn ($m) => ($m['parent'] ?? null) === $parent));
    }

    /** May the account open this page? Admins every page; sub accounts only their modules' (and the "always" ones). */
    public static function pathAllowed(Request $request, $user = null): bool
    {
        $a = self::of($user ?? $request->user());
        if (! $a['sub']) {
            return true;
        }
        if ($request->is(...(array) config('modules.admin_only', []))) {
            return false;
        }
        if ($request->is(...(array) config('modules.always', []))) {
            return true;
        }
        foreach ($a['keys'] as $key) {
            $m = self::modules()[$key] ?? null;
            if (! $m) {
                continue;
            }
            if ($request->is(...(array) ($m['paths'] ?? [])) && ! (! empty($m['except']) && $request->is(...(array) $m['except']))) {
                return true;
            }
            $parent = $m['parent'] ?? null;
            if ($parent && $request->is(...(array) (self::parents()[$parent]['paths'] ?? []))) {
                return true;
            }
        }

        return false;
    }

    /** Where a sub account lands (its first module's home), or null when nothing it has opens. */
    public static function homeUrl($user = null): ?string
    {
        foreach (self::keys($user) as $key) {
            $m = self::modules()[$key] ?? [];
            $parent = $m['parent'] ?? null;
            foreach (array_filter([$parent ? (self::parents()[$parent]['home'] ?? null) : null, $m['home'] ?? null]) as $route) {
                if (Route::has($route)) {
                    return route($route);
                }
            }
        }

        return null;
    }

    /**
     * (Studio) the companies the account sees, as brandKeys, or null for every one: an admin, or a sub
     * account with the whole Studio (or Facebook), sees them all; one with Studio only through a module
     * with "brands" (Veterinary Dentistry's Group Poster) sees only those; one with none of them, none.
     */
    public static function studioBrandKeys(?int $userId): ?array
    {
        if (! $userId) {
            return null;
        }
        $a = self::of($userId);
        if (! $a['sub'] || array_intersect(['studio', 'facebook', 'swipes'], $a['keys']) !== []) {
            return null;
        }
        $keys = [];
        foreach ($a['keys'] as $k) {
            foreach ((array) (self::modules()[$k]['brands'] ?? []) as $b) {
                $keys[] = (string) $b;
            }
        }

        return array_values(array_unique($keys));
    }

    /** A sub account may not change what every admin shares (Studio's platform apps and AI keys, companies). */
    public static function sharedSettingsLocked(?int $userId = null): bool
    {
        return self::isSub($userId ?? Auth::id());
    }

    /** The modules ticked for an account, as labels (Admin Users' list). */
    public static function labels($user): array
    {
        $out = [];
        foreach (self::keys($user) as $k) {
            $m = self::modules()[$k];
            $parent = $m['parent'] ?? null;
            $out[] = $parent ? (self::parents()[$parent]['label'] ?? $parent) . ': ' . $m['label'] : (string) $m['label'];
        }

        return $out;
    }
}
