<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioPost;
use App\Services\Studio\Platforms\StudioPlatforms;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Studio > Drafts (2026-12-18, the user: "add a feature to save a post to drafts in the new post and
 * have a module to go back to those"). The composer's "Save to drafts" keeps a post as it is, finished
 * or not (status draft, no time). This page lists them, one card per post made together for several
 * companies, says what each still needs, opens one back in the composer (/studio-scheduler?draft=)
 * and deletes one. It extends the Scheduler's controller for its checks (draftProblems, check, files).
 */
class StudioDraftsController extends StudioSchedulerController
{
    /** How many draft cards the admin has (a post made for several companies counts once). */
    public static function count(int $uid): int
    {
        return StudioPost::active()->forUser($uid)->where('status', 'draft')->get(['id', 'groupKey'])
            ->map(fn ($p) => $p->groupKey ?: 'p' . $p->id)->unique()->count();
    }

    public function page()
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->get();

        return view('studio.drafts', [
            'brands' => $brands,
            'pageData' => [
                'routes' => [
                    'data' => route('studio-drafts.data'),
                    'action' => route('studio-drafts.action'),
                    'scheduler' => route('studio-scheduler.index'),
                ],
                'logos' => $brands->mapWithKeys(fn (StudioBrand $b) => [$b->id => view('studio._brand-logo', ['b' => $b])->render()]),
            ],
        ]);
    }

    /** ?brand=&q=&sort=saved|oldest → {drafts: [...], total, byBrand: {brandId: n}} */
    public function list(Request $request)
    {
        $uid = $this->uid();
        $posts = StudioPost::active()->forUser($uid)->where('status', 'draft')->with(['brand', 'targets.account.brand'])
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(400)->get();
        $thumbs = $this->listThumbs($posts);
        $offered = StudioPlatforms::offered() + ['x' => config('studio.platforms.x')];

        $cards = $posts->groupBy(fn (StudioPost $p) => $p->groupKey ?: 'p' . $p->id)
            ->map(fn (Collection $group, string $key) => $this->card($key, $group->sortBy('id')->values(), $thumbs, $offered))->values();

        $byBrand = [];
        foreach ($cards as $c) {
            foreach ($c['brands'] as $b) {
                $byBrand[$b['id']] = ($byBrand[$b['id']] ?? 0) + 1;
            }
        }
        $brandId = $request->filled('brand') ? (int) $request->query('brand') : null;
        $q = Str::lower(trim((string) $request->query('q', '')));
        $list = $cards->filter(function (array $c) use ($brandId, $q) {
            if ($brandId && ! collect($c['brands'])->contains('id', $brandId)) {
                return false;
            }

            return $q === '' || str_contains(Str::lower($c['search']), $q);
        });
        $list = $request->query('sort') === 'oldest' ? $list->sortBy('ts') : $list->sortByDesc('ts');

        return $this->ok([
            'drafts' => $list->map(fn ($c) => collect($c)->except('search')->all())->values(),
            'total' => $cards->count(),
            'byBrand' => (object) $byBrand,
        ]);
    }

    /** {action: delete, id}: a draft goes, with the other companies' drafts made together with it. */
    public function remove(Request $request)
    {
        if ($request->input('action') !== 'delete') {
            return $this->fail('Unknown action.');
        }
        $post = StudioPost::active()->forUser($this->uid())->where('status', 'draft')->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('That draft was not found. It may have been scheduled or deleted already.', 404);
        }
        $posts = $post->groupKey
            ? StudioPost::active()->forUser($this->uid())->where('status', 'draft')->where('groupKey', $post->groupKey)->get()
            : collect([$post]);
        foreach ($posts as $p) {
            $p->targets()->update(['delete_status' => 'deleted']);
            $p->update(['delete_status' => 'deleted']);
        }

        return $this->ok(null, $posts->count() > 1 ? 'Deleted the draft (' . $posts->count() . ' companies).' : 'Deleted the draft.');
    }

    /** One card: the posts of one group (one per company), as the page shows them. */
    private function card(string $key, Collection $group, array $thumbs, array $offered): array
    {
        $first = $group->first();
        $th = $thumbs[$first->id] ?? ['thumb' => null, 'kind' => 'text', 'more' => 0];
        $link = $first->linkData();
        $places = [];
        foreach ($group as $p) {
            foreach ($p->targets as $t) {
                $info = $offered[$t->platform] ?? config('studio.platforms.' . $t->platform) ?? [];
                $places[] = [
                    'platform' => $t->platform,
                    'label' => $info['label'] ?? Str::headline($t->platform),
                    'icon' => $info['icon'] ?? 'bx-share-alt',
                    'color' => $info['color'] ?? '#74788d',
                    'name' => ($p->brand?->name ? $p->brand->name . ' · ' : '') . ($t->account ? $t->account->displayName() : ''),
                    'own' => trim((string) $t->caption) !== '',
                ];
            }
        }
        $problems = [];
        foreach ($group as $p) {
            try {
                $problems = array_merge($problems, $this->draftProblems($p));
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $problems = array_values(array_unique($problems));
        $saved = $group->max('updated_at');
        $caption = trim((string) $first->caption);
        $text = $caption !== '' ? $caption : ($link ? (string) ($link['title'] ?: $link['url']) : '');
        $brands = $group->map(fn ($p) => $p->brand)->filter()->unique('id')->values();

        return [
            'key' => $key,
            'id' => $first->id,
            'ids' => $group->pluck('id')->values()->all(),
            'title' => trim((string) $first->title),
            'text' => Str::limit(trim($text), 400),
            'kind' => $th['kind'],
            'thumb' => $th['thumb'],
            'more' => (int) $th['more'],
            'files' => count($first->mediaIdList()),
            'link' => $link ? ['url' => $link['url'], 'site' => $link['site'] ?: (parse_url($link['url'], PHP_URL_HOST) ?: $link['url']), 'title' => $link['title']] : null,
            'custom' => (bool) $first->custom,
            'brands' => $brands->map(fn (StudioBrand $b) => ['id' => $b->id, 'name' => $b->name])->all(),
            'places' => $places,
            'problems' => $problems,
            'savedAt' => $saved ? $saved->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null,
            'savedAgo' => $saved ? $saved->diffForHumans() : null,
            'ts' => $saved ? $saved->getTimestamp() : 0,
            'search' => implode(' ', [$first->title, $caption, $link['title'] ?? '', $link['url'] ?? '', $brands->pluck('name')->implode(' ')]),
        ];
    }
}
