<?php

namespace App\Modules\SeoManager\Services\Accounts;

use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Support\UbError;
use RuntimeException;

/**
 * The search phrases tracked for a site: DS AXIS's own list (seo_keywords, Search Console's positions)
 * and the rank tracking of the site's project in Ubersuggest (through its official connection).
 *
 * Ubersuggest's connection writes a project's keywords as one whole list (add_project_keywords: "include
 * ALL existing keywords plus the new ones"), so a phrase is taken out by writing the list without it.
 * What it keeps is read back: a phrase it did not take out, or took out by itself, is said so (and one
 * it dropped by itself is put back at once).
 */
final class Tracked
{
    const MAX = 50;   // phrases in one change

    /** "  Atangya " -> "atangya"; empty and odd ones out. */
    public static function clean(array $words): array
    {
        $out = [];
        foreach ($words as $w) {
            $k = SeoKeyword::clean((string) $w);
            if ($k !== '' && mb_strlen($k) >= 2 && !preg_match('/[<>{}]/', $k)) {
                $out[$k] = true;
            }
        }

        return array_slice(array_keys($out), 0, self::MAX);
    }

    // ------------------------------------------------------------------ DS AXIS's own list

    /** @return array{added: string[], already: string[], ids: int[], back: int[]} back = rows that were taken out before and are tracked again */
    public static function axisAdd(SeoSite $site, array $words): array
    {
        $r = ['added' => [], 'already' => [], 'ids' => [], 'back' => []];
        foreach (self::clean($words) as $k) {
            $rows = SeoKeyword::where('siteId', $site->id)->where('keyword', $k)->orderByDesc('id')->get();
            if ($rows->contains('delete_status', 'active')) {
                $r['already'][] = $k;
                continue;
            }
            if ($old = $rows->first()) {
                $old->update(['delete_status' => 'active']);
                $r['back'][] = $old->id;
            } else {
                $r['ids'][] = SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => $k, 'source' => 'plan', 'delete_status' => 'active'])->id;
            }
            $r['added'][] = $k;
        }

        return $r;
    }

    /** @return array{removed: string[], notThere: string[], ids: int[]} */
    public static function axisRemove(SeoSite $site, array $words): array
    {
        $r = ['removed' => [], 'notThere' => [], 'ids' => []];
        foreach (self::clean($words) as $k) {
            $rows = SeoKeyword::active()->where('siteId', $site->id)->where('keyword', $k)->get();
            if ($rows->isEmpty()) {
                $r['notThere'][] = $k;
                continue;
            }
            SeoKeyword::whereIn('id', $rows->pluck('id'))->update(['delete_status' => 'deleted']);
            $r['ids'] = array_merge($r['ids'], $rows->pluck('id')->all());
            $r['removed'][] = $k;
        }

        return $r;
    }

    /** Puts a change to DS AXIS's list back: what it added goes, what it took out comes back. */
    public static function axisUndo(array $after, string $op): void
    {
        if ($op === 'kw_track_add') {
            SeoKeyword::whereIn('id', array_merge($after['ids'] ?? [], $after['back'] ?? []) ?: [0])->update(['delete_status' => 'deleted']);
        } else {
            SeoKeyword::whereIn('id', $after['ids'] ?? [0])->update(['delete_status' => 'active']);
        }
    }

    // ------------------------------------------------------------------ Ubersuggest's project

    /** The site's project in Ubersuggest: [id, keywords (phrase => [{lang, loc_id}]), locations, limit], or null when it has none. */
    public static function ubProject(UbConnect $ub, SeoSite $site): ?array
    {
        foreach ((array) data_get($ub->call('user_limits'), 'usage.projects', []) as $p) {
            if (is_array($p) && !empty($p['id']) && SeoSite::hostOf((string) ($p['domain'] ?? '')) === SeoSite::hostOf((string) $site->host)) {
                return self::project($ub, (string) $p['id'], (int) data_get($p, 'keywords.limit', 0));
            }
        }

        return null;
    }

    private static function project(UbConnect $ub, string $id, int $limit = 0): array
    {
        $p = (array) data_get($ub->call('get_project', ['project_id' => $id]), 'project', []);
        $locs = array_values(array_filter((array) ($p['locations'] ?? []), fn ($l) => is_array($l) && isset($l['loc_id'])));

        return [
            'id' => $id,
            'domain' => (string) ($p['domain'] ?? ''),
            'keywords' => array_filter((array) ($p['keywords'] ?? []), 'is_array'),
            'locations' => $locs ?: [['lang' => 'en', 'loc_id' => 2608]],
            'limit' => (int) (data_get($p, 'limits.keywords.limit') ?: $limit ?: 0),
        ];
    }

    /**
     * Takes phrases out of the project's rank tracking and puts others in, as far as its plan has room.
     *
     * @return array{added: string[], removed: string[], already: string[], notThere: string[], noRoom: string[], kept: string[], lost: string[], limit: int, projectId: string}
     */
    public static function ubChange(UbConnect $ub, array $project, array $add, array $remove): array
    {
        $map = $project['keywords'];
        $lower = [];
        foreach (array_keys($map) as $k) {
            $lower[mb_strtolower(trim((string) $k))] = $k;
        }
        $r = ['added' => [], 'removed' => [], 'already' => [], 'notThere' => [], 'noRoom' => [], 'kept' => [], 'lost' => [], 'limit' => (int) $project['limit'], 'projectId' => $project['id']];
        foreach (self::clean($remove) as $k) {
            if (isset($lower[$k])) {
                unset($map[$lower[$k]], $lower[$k]);
                $r['removed'][] = $k;
            } else {
                $r['notThere'][] = $k;
            }
        }
        $used = array_sum(array_map('count', $map));
        $each = count($project['locations']);
        foreach (self::clean($add) as $k) {
            if (isset($lower[$k])) {
                $r['already'][] = $k;
            } elseif ($r['limit'] > 0 && $used + $each > $r['limit']) {
                $r['noRoom'][] = $k;
            } else {
                $map[$k] = $project['locations'];
                $lower[$k] = $k;
                $used += $each;
                $r['added'][] = $k;
            }
        }
        if (!$r['added'] && !$r['removed']) {
            return $r;
        }
        try {
            $ub->call('add_project_keywords', ['project_id' => $project['id'], 'keywords' => (object) $map]);
        } catch (UbError $e) {
            // over the plan's number (it may count the ones taken out until it has dropped them): only the taking out
            if (!$r['added'] || !str_contains($e->getMessage(), 'Invalid project parameter')) {
                throw $e;
            }
            $map = array_diff_key($map, array_flip($r['added']));
            $r['noRoom'] = array_merge($r['noRoom'], $r['added']);
            $r['added'] = [];
            if (!$r['removed']) {
                return $r;
            }
            $ub->call('add_project_keywords', ['project_id' => $project['id'], 'keywords' => (object) $map]);
        }

        // what Ubersuggest keeps now
        $now = self::project($ub, $project['id'], $r['limit'])['keywords'];
        $has = [];
        foreach (array_keys($now) as $k) {
            $has[mb_strtolower(trim((string) $k))] = $k;
        }
        $r['kept'] = array_values(array_filter($r['removed'], fn ($k) => isset($has[$k])));
        $r['removed'] = array_values(array_diff($r['removed'], $r['kept']));
        $missing = array_values(array_filter($r['added'], fn ($k) => !isset($has[$k])));
        $r['added'] = array_values(array_diff($r['added'], $missing));
        $lost = [];
        foreach ($map as $k => $locs) {
            $key = mb_strtolower(trim((string) $k));
            if (!isset($has[$key]) && !in_array($key, $missing, true)) {
                $lost[$k] = $locs;
            }
        }
        if ($lost) {   // it dropped phrases nobody asked it to: they go back at once
            $ub->call('add_project_keywords', ['project_id' => $project['id'], 'keywords' => (object) ($now + $lost)]);
            $r['lost'] = array_map('strval', array_keys($lost));
        }
        if ($missing) {
            $r['noRoom'] = array_merge($r['noRoom'], $missing);
        }

        return $r;
    }

    /** Puts a change to the project back: what it added goes, what it took out comes back (as far as there is room). */
    public static function ubUndo(UbConnect $ub, array $after): array
    {
        return self::ubChange($ub, self::project($ub, (string) $after['projectId'], (int) ($after['limit'] ?? 0)), $after['removed'] ?? [], $after['added'] ?? []);
    }

    /** Ubersuggest's own words for a failure, in one line. */
    public static function ubSaid(UbError $e): string
    {
        return $e->kind === UbError::SIGNED_OUT
            ? 'DS AXIS is not signed in to Ubersuggest any more: Connect it again in SEO Manager > Settings.'
            : 'Ubersuggest: ' . mb_substr($e->getMessage(), 0, 300);
    }
}
