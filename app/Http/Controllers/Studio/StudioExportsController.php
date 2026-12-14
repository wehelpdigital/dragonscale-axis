<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryFile;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProject;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Exports (2026-12-10, the user: "i don't see the posts i already
 * exported in the studio editor. please have a module for that so that i can
 * download it and schedule it individually").
 *
 * Every finished file the Studio made (studio_media, source "export"), newest
 * first: videos and photos from the video editor, Post designer photos, reels,
 * the Post library's drawn photos. Each one shows where it was made, its
 * company, whether it is scheduled or already out (and where), and offers
 * Download, Schedule, Open the project, Rename and Delete. The exports used
 * to sit only behind a chip in the Create page's library.
 */
class StudioExportsController extends StudioBaseController
{
    private const PER_PAGE = 36;

    /** Files read for one view, newest first. */
    private const CAP = 2000;

    public const MADE = [
        'editor' => ['Video editor', 'bx-movie-play'],
        'design' => ['Post designer', 'bx-palette'],
        'reel' => ['Reel', 'bx-mobile'],
        'library' => ['Post library', 'bx-collection'],
    ];

    public const STATES = [
        'new' => 'Not scheduled yet',
        'scheduled' => 'Scheduled',
        'posted' => 'Posted',
        'problem' => 'Did not go out',
    ];

    private const UPCOMING = ['scheduled', 'publishing'];

    private const OUT = ['published', 'partial'];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $filters = $this->filters($request);
        $project = $filters['project'] ? StudioProject::forUser($this->uid())->where('id', $filters['project'])->first() : null;

        return view('studio.exports', [
            'brands' => $this->brands(),
            'filters' => $filters,
            'projectName' => $project?->name,
            'made' => self::MADE,
            'states' => self::STATES,
            'routes' => [
                'data' => route('studio-exports.data'),
                'mediaAction' => route('studio-media.action'),
                'scheduler' => route('studio-scheduler.index'),
                'studio' => route('studio.index'),
            ],
        ]);
    }

    /** ?brand=(id|none)&made=&kind=all|video|image&state=&q=&project=&page= */
    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The Studio is not installed on this server yet.');
        }
        $f = $this->filters($request);
        $page = max(1, (int) $request->query('page', 1));
        $rows = $this->rows($this->uid());

        $base = $rows->filter(fn ($r) => $this->fits($r, $f))->values();
        $byState = $f['state'] === 'all' ? $base : $base->filter(fn ($r) => $r['flags'][$f['state']]);
        $byMade = $f['made'] === 'all' ? $base : $base->where('made', $f['made']);
        $list = $byState->filter(fn ($r) => $f['made'] === 'all' || $r['made'] === $f['made'])->values();

        $counts = [
            'made' => ['all' => $byState->count()] + collect(self::MADE)->map(fn ($x, $k) => $byState->where('made', $k)->count())->all(),
            'state' => ['all' => $byMade->count()] + collect(self::STATES)->map(fn ($x, $k) => $byMade->filter(fn ($r) => $r['flags'][$k])->count())->all(),
        ];
        $items = $list->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)
            ->map(fn ($r) => collect($r)->except('haystack')->all())->values();

        return $this->ok([
            'items' => $items,
            'total' => $list->count(),
            'page' => $page,
            'hasMore' => $list->count() > $page * self::PER_PAGE,
            'counts' => $counts,
            'capped' => $rows->count() >= self::CAP,
        ]);
    }

    // ------------------------------------------------------------------

    private function filters(Request $request): array
    {
        $brand = (string) $request->query('brand', '');

        return [
            'brand' => $brand === 'none' ? 'none' : ((int) $brand > 0 ? (int) $brand : ''),
            'made' => array_key_exists((string) $request->query('made'), self::MADE) ? (string) $request->query('made') : 'all',
            'kind' => in_array($request->query('kind'), ['video', 'image'], true) ? (string) $request->query('kind') : 'all',
            'state' => array_key_exists((string) $request->query('state'), self::STATES) ? (string) $request->query('state') : 'all',
            'q' => trim(mb_substr((string) $request->query('q'), 0, 100)),
            'project' => (int) $request->query('project') > 0 ? (int) $request->query('project') : null,
        ];
    }

    /** Company, kind, words and project (made and state are counted apart). */
    private function fits(array $r, array $f): bool
    {
        if ($f['brand'] === 'none' && $r['brand']) {
            return false;
        }
        if (is_int($f['brand']) && ($r['brand']['id'] ?? null) !== $f['brand']) {
            return false;
        }
        if ($f['kind'] !== 'all' && $r['kind'] !== $f['kind']) {
            return false;
        }
        if ($f['project'] && ($r['project']['id'] ?? null) !== $f['project']) {
            return false;
        }

        return $f['q'] === '' || mb_stripos($r['haystack'], $f['q']) !== false;
    }

    /** Every export of the admin, newest first, with what the page shows of it. */
    private function rows(int $uid): Collection
    {
        $media = StudioMedia::active()->forUser($uid)->where('source', 'export')->where('status', 'ready')
            ->whereIn('kind', ['video', 'image'])->orderByDesc('id')->limit(self::CAP)->get();
        if ($media->isEmpty()) {
            return collect();
        }
        $ids = $media->pluck('id')->all();
        $projectIds = $media->pluck('projectId')->filter()->unique()->values()->all();

        // deleted projects too: the file still says where it came from (it just cannot be opened)
        $projects = $this->chunked($projectIds, fn ($part) => StudioProject::forUser($uid)->whereIn('id', $part)->get())->keyBy('id');
        $files = Schema::hasTable('studio_library_files')
            ? $this->chunked($ids, fn ($part) => StudioLibraryFile::active()->forUser($uid)->whereIn('mediaId', $part)->with('post')->orderByDesc('id')->get())->groupBy('mediaId')
            : collect();
        $posts = $this->chunked($ids, fn ($part) => StudioPost::active()->forUser($uid)->whereIn('mediaId', $part)
            ->where('status', '!=', 'canceled')->with('targets')->orderByDesc('id')->get())->groupBy('mediaId');
        // 2026-12-14: a post with several photos lists them all in mediaIds (mediaId is only the first)
        $wanted = array_flip($ids);
        $carousels = StudioPost::active()->forUser($uid)->whereNotNull('mediaIds')->where('status', '!=', 'canceled')
            ->with('targets')->orderByDesc('id')->limit(2000)->get();
        foreach ($carousels as $p) {
            foreach ($p->mediaIdList() as $mid) {
                if ($mid !== (int) $p->mediaId && isset($wanted[$mid])) {
                    $posts->put($mid, $posts->get($mid, collect())->push($p));
                }
            }
        }
        $brands = StudioBrand::active()->get(['id', 'name'])->keyBy('id');

        // the newest export of each project (a video and a photo of it count apart)
        $newest = [];
        foreach ($media as $m) {
            if ($m->projectId) {
                $newest[$m->projectId . '|' . $m->kind] ??= $m->id;
            }
        }

        return $media->map(function (StudioMedia $m) use ($projects, $files, $posts, $brands, $newest) {
            $project = $m->projectId ? $projects->get($m->projectId) : null;
            $file = optional($files->get($m->id))->first();
            $libraryPost = $file && $file->post && $file->post->delete_status === 'active' ? $file->post : null;
            $mine = $posts->get($m->id, collect());

            $made = match (true) {
                (bool) $file => $file->kind === 'reel' ? 'reel' : 'library',
                $project && $project->isDesign() => $m->kind === 'video' ? 'reel' : 'design',
                (bool) $project => 'editor',
                default => $m->kind === 'video' ? 'reel' : 'library',
            };
            $brandId = $project?->brandId ?: ($libraryPost?->brandId ?: $mine->first()?->brandId);
            $brand = $brandId ? $brands->get($brandId) : null;

            $flags = [
                'scheduled' => $mine->contains(fn ($p) => in_array($p->status, self::UPCOMING, true)),
                'posted' => $mine->contains(fn ($p) => in_array($p->status, self::OUT, true)),
                'problem' => $mine->contains(fn ($p) => $p->status === 'failed'),
            ];
            $flags['new'] = ! ($flags['scheduled'] || $flags['posted'] || $flags['problem']);
            $state = $flags['scheduled'] ? 'scheduled' : ($flags['problem'] ? 'problem' : ($flags['posted'] ? 'posted' : 'new'));
            $meta = (array) $m->meta;

            return [
                'id' => $m->id,
                'name' => $m->name,
                'kind' => $m->kind,
                'thumb' => $m->thumbUrl(),
                'url' => $m->fileUrl(),
                'download' => route('studio-media.file', ['id' => $m->id, 'download' => 1]),
                'width' => $m->width,
                'height' => $m->height,
                'size' => $m->humanSize(),
                'duration' => $m->durationSeconds(),
                'at' => optional($m->created_at)->format('M j, Y g:i A'),
                'ago' => optional($m->created_at)->diffForHumans(),
                'made' => $made,
                'madeLabel' => self::MADE[$made][0] . ($made === 'editor' && $m->kind === 'image' ? ' · photo' : ''),
                'madeIcon' => self::MADE[$made][1],
                'preset' => $this->presetLabel($m->kind, (string) ($meta['presetKey'] ?? '')),
                'brand' => $brand ? ['id' => $brand->id, 'name' => $brand->name] : null,
                'project' => $project ? [
                    'id' => $project->id,
                    'name' => $project->name,
                    'url' => $project->delete_status === 'active' ? $project->openUrl() : null,
                    'design' => $project->isDesign(),
                    'older' => ($newest[$project->id . '|' . $m->kind] ?? $m->id) !== $m->id,
                ] : null,
                'post' => $libraryPost ? ['id' => $libraryPost->id, 'title' => $libraryPost->title, 'url' => route('studio-posts.item', ['id' => $libraryPost->id])] : null,
                'credits' => array_values(array_filter((array) ($meta['attributions'] ?? []), 'is_string')),
                'flags' => $flags,
                'state' => $state,
                'stateLabel' => self::STATES[$state],
                'stateWhen' => $this->stateWhen($state, $mine),
                'platforms' => $this->platforms($mine),
                'posts' => $mine->take(12)->map(fn (StudioPost $p) => $this->postRow($p, $brands))->values()->all(),
                'schedule' => route('studio-scheduler.index', array_filter(['media' => $m->id, 'brand' => $brand?->id])),
                'haystack' => implode(' ', array_filter([$m->name, $project?->name, $libraryPost?->title, $brand?->name])),
            ];
        })->values();
    }

    /** whereIn in parts (a long id list stays under every database's limit). */
    private function chunked(array $ids, callable $read): Collection
    {
        $out = collect();
        foreach (array_chunk($ids, 500) as $part) {
            $out = $out->concat($read($part));
        }

        return $out;
    }

    private function presetLabel(string $kind, string $key): ?string
    {
        if ($key === '') {
            return null;
        }
        $design = config('studio.design_sizes.' . $key . '.label');
        $video = config('studio.presets.' . $key . '.label');

        return $kind === 'image' ? ($design ?: $video) : ($video ?: $design);
    }

    /** The time beside the state: the next one going out, else the last one out. */
    private function stateWhen(string $state, Collection $posts): ?string
    {
        if ($state === 'scheduled') {
            $next = $posts->filter(fn ($p) => in_array($p->status, self::UPCOMING, true) && $p->scheduledAt)->sortBy('scheduledAt')->first();

            return $next ? 'for ' . $next->scheduledAt->format('M j, g:i A') : null;
        }
        if ($state === 'posted') {
            $last = $posts->filter(fn ($p) => in_array($p->status, self::OUT, true))
                ->sortByDesc(fn ($p) => optional($p->publishedAt ?: $p->scheduledAt)->timestamp)->first();
            $at = $last ? ($last->publishedAt ?: $last->scheduledAt) : null;

            return $at ? $at->format('M j, g:i A') : null;
        }

        return null;
    }

    /** One icon per platform it went to or is going to, with how that went. */
    private function platforms(Collection $posts): array
    {
        $rank = ['published' => 4, 'processing' => 3, 'publishing' => 3, 'scheduled' => 2, 'failed' => 1, 'draft' => 0];
        $best = [];
        foreach ($posts as $post) {
            foreach ($post->targets as $t) {
                if ($t->status === 'canceled') {
                    continue;
                }
                if (! isset($best[$t->platform]) || ($rank[$t->status] ?? 0) > ($rank[$best[$t->platform]] ?? 0)) {
                    $best[$t->platform] = $t->status;
                }
            }
        }

        return collect($best)->map(fn ($status, $platform) => [
            'platform' => $platform,
            'label' => config('studio.platforms.' . $platform . '.label', $platform),
            'icon' => config('studio.platforms.' . $platform . '.icon', 'bx-globe'),
            'color' => config('studio.platforms.' . $platform . '.color', '#74788d'),
            'status' => $status,
            'statusLabel' => StudioPostTarget::STATUSES[$status][0] ?? ucfirst($status),
        ])->values()->all();
    }

    private function postRow(StudioPost $p, Collection $brands): array
    {
        return [
            'id' => $p->id,
            'title' => $p->excerpt(80),
            'status' => $p->status,
            'statusLabel' => StudioPost::STATUSES[$p->status][0] ?? ucfirst($p->status),
            'statusClass' => StudioPost::STATUSES[$p->status][1] ?? 'bg-secondary',
            'when' => $p->publishedAt ? 'Out ' . $p->publishedAt->format('M j, Y g:i A')
                : ($p->scheduledAt ? 'For ' . $p->scheduledAt->format('M j, Y g:i A') : 'No time set'),
            'brand' => optional($brands->get($p->brandId))->name,
            'open' => route('studio-scheduler.index', ['post' => $p->id]),
            'targets' => $p->targets->where('status', '!=', 'canceled')->map(fn (StudioPostTarget $t) => [
                'label' => config('studio.platforms.' . $t->platform . '.label', $t->platform),
                'icon' => config('studio.platforms.' . $t->platform . '.icon', 'bx-globe'),
                'color' => config('studio.platforms.' . $t->platform . '.color', '#74788d'),
                'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? ucfirst($t->status),
                'statusClass' => StudioPostTarget::STATUSES[$t->status][1] ?? 'bg-secondary',
                'url' => preg_match('#^https?://#i', (string) $t->externalUrl) ? $t->externalUrl : null,
                'error' => $t->status === 'failed' ? mb_substr((string) $t->lastError, 0, 300) : null,
            ])->values()->all(),
        ];
    }
}
