<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioGroupShare;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioProfileShares;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Studio > Logs (2026-12-08): one history of everything that went out or is
 * on its way, newest first: each post on each platform, each share to the
 * admin's Facebook profile and each share into a Facebook group. Every row
 * opens to show where it is posted (the post on the platform, the group post),
 * its words, its times and its numbers. Flows stays the report; this is the
 * list to look things up in.
 */
class StudioLogsController extends StudioBaseController
{
    private const PER_PAGE = 50;

    /** Rows read from each table for one view, newest first. */
    private const CAP = 1500;

    private const TYPES = ['post', 'profile', 'group'];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }

        return view('studio.logs', [
            'brands' => StudioBrand::active()->visibleTo($this->uid())->ordered()->get(),
            'brandId' => $request->filled('brand') ? (int) $request->query('brand') : null,
            'type' => in_array($request->query('type'), self::TYPES, true) ? $request->query('type') : 'all',
            'status' => in_array($request->query('status'), ['done', 'upcoming', 'problem'], true) ? $request->query('status') : 'all',
            'days' => in_array((int) $request->query('days'), [7, 30, 90, 365], true) ? (int) $request->query('days') : 30,
            'q' => trim(mb_substr((string) $request->query('q'), 0, 100)),
            'parts' => ['profile' => StudioProfileShares::installed(), 'groups' => StudioGroupShares::installed()],
            'routes' => ['data' => route('studio-logs.data'), 'flows' => route('studio-flows.index'), 'scheduler' => route('studio-scheduler.index'),
                // 2026-12-18: a failed post's Retry / "It went out"
                'postAction' => route('studio-scheduler.action')],
        ]);
    }

    /** ?brand=&type=all|post|profile|group&status=all|done|upcoming|problem&days=7|30|90|365&q=&page= */
    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The Studio is not installed on this server yet.');
        }
        $uid = $this->uid();
        $days = in_array((int) $request->query('days'), [7, 30, 90, 365], true) ? (int) $request->query('days') : 30;
        $since = now('Asia/Manila')->subDays($days)->startOfDay();
        $brandId = $request->filled('brand') ? (int) $request->query('brand') : null;
        $type = in_array($request->query('type'), self::TYPES, true) ? $request->query('type') : 'all';
        $status = in_array($request->query('status'), ['done', 'upcoming', 'problem'], true) ? $request->query('status') : 'all';
        $q = trim(mb_substr((string) $request->query('q'), 0, 100));
        $page = max(1, (int) $request->query('page', 1));
        $brands = StudioBrand::active()->get(['id', 'name'])->keyBy('id');

        $all = collect()
            ->concat($this->posts($uid, $since, $brandId, $q, $brands))
            ->concat(StudioProfileShares::installed() ? $this->profileShares($uid, $since, $brandId, $q, $brands) : [])
            ->concat(StudioGroupShares::installed() ? $this->groupShares($uid, $since, $brandId, $q, $brands) : []);
        // a row whose numbers were read lately is not new: it shows by its own time, things on their way always
        $from = $since->format('Y-m-d H:i:s');
        $all = $all->filter(fn ($r) => $r['state'] === 'upcoming' || $r['sortAt'] >= $from)
            ->map(fn ($r) => array_merge($r, ['url' => self::web($r['url']), 'links' => array_values(array_filter($r['links'], fn ($l) => self::web($l['url'])))]));
        if ($status !== 'all') {
            $all = $all->where('state', $status);
        }
        $counts = ['all' => $all->count()] + collect(self::TYPES)->mapWithKeys(fn ($t) => [$t => $all->where('type', $t)->count()])->all();
        if ($type !== 'all') {
            $all = $all->where('type', $type);
        }
        $sorted = $all->sortByDesc(fn ($r) => [$r['sortAt'], $r['key']])->values();
        $items = $sorted->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->map(function ($r) {
            unset($r['sortAt']);

            return $r;
        })->values();

        return $this->ok([
            'items' => $items,
            'page' => $page,
            'hasMore' => $sorted->count() > $page * self::PER_PAGE,
            'total' => $sorted->count(),
            'counts' => $counts,
            'days' => $days,
        ]);
    }

    // ------------------------------------------------------------------

    /** Each post on each platform (drafts are not in the log). */
    private function posts(int $uid, Carbon $since, ?int $brandId, string $q, Collection $brands): Collection
    {
        $rows = StudioPostTarget::active()
            ->whereHas('post', function ($p) use ($uid, $brandId, $q) {
                $p->active()->forUser($uid)->where('status', '!=', 'draft');
                if ($brandId) {
                    $p->where('brandId', $brandId);
                }
                if ($q !== '') {
                    $p->where(fn ($w) => $w->where('caption', 'like', '%' . $q . '%')->orWhere('title', 'like', '%' . $q . '%'));
                }
            })
            ->where(fn ($w) => $w->where('publishedAt', '>=', $since)->orWhere('scheduledAt', '>=', $since)->orWhere('updated_at', '>=', $since)
                ->orWhereIn('status', ['scheduled', 'publishing', 'processing']))
            ->with(['post.media', 'account'])->orderByDesc('id')->limit(self::CAP)->get();

        return $rows->map(function (StudioPostTarget $t) use ($brands) {
            $p = $t->post;
            $info = (array) config('studio.platforms.' . $t->platform, []);
            $at = $t->publishedAt ?: ($t->scheduledAt ?: $p->scheduledAt ?: $t->updated_at);
            $state = match ($t->status) {
                'published' => 'done',
                'scheduled', 'publishing', 'processing' => 'upcoming',
                'failed' => 'problem',
                default => 'other',
            };
            $m = StudioInsights::summary($t);

            return [
                'key' => 'post:' . $t->id,
                'type' => 'post',
                'typeLabel' => 'Post',
                'sortAt' => $at ? $at->format('Y-m-d H:i:s') : '',
                'at' => $at ? $at->format('M j, Y g:i A') : null,
                'when' => $t->status === 'published' ? 'Posted' : ($state === 'upcoming' ? 'Goes out' : 'Was due'),
                'brandId' => $p->brandId,
                'brand' => optional($brands->get($p->brandId))->name,
                'icon' => $info['icon'] ?? 'bx-globe',
                'color' => $info['color'] ?? '#74788d',
                'title' => ($info['label'] ?? ucfirst($t->platform)) . ($t->account ? ' · ' . $t->account->displayName() : ''),
                'excerpt' => $p->excerpt(110),
                'thumb' => $p->media ? $p->media->thumbUrl() : null,
                'kind' => $p->media ? $p->media->kind : null,
                'status' => $t->status,
                'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? $t->status,
                'statusClass' => StudioPostTarget::STATUSES[$t->status][1] ?? 'bg-secondary',
                'state' => $state,
                'url' => $t->externalUrl,
                'urlLabel' => 'Open the post on ' . ($info['label'] ?? 'the platform'),
                'links' => [],
                'text' => (string) ($t->caption ?: $p->caption),
                'error' => $t->status === 'failed' ? $t->lastError : null,
                'failed' => $t->failedActs(),
                'times' => array_values(array_filter([
                    ['Scheduled for', optional($t->scheduledAt ?: $p->scheduledAt)->format('M j, Y g:i A')],
                    ['Posted', optional($t->publishedAt)->format('M j, Y g:i A')],
                    ['Numbers read', optional($t->metricsAt)->format('M j, Y g:i A')],
                ], fn ($x) => $x[1])),
                'numbers' => $m ? array_filter(['views' => $m['views'] ?? null, 'reactions' => $m['likes'] ?? null, 'comments' => $m['comments'] ?? null, 'shares' => $m['shares'] ?? null], fn ($v) => $v !== null) : [],
                'flows' => route('studio-flows.index', ['brand' => $p->brandId]) . '#page',
            ];
        });
    }

    /** Each share of a Page post to the admin's own Facebook profile. */
    private function profileShares(int $uid, Carbon $since, ?int $brandId, string $q, Collection $brands): Collection
    {
        $rows = StudioProfileShare::active()->forUser($uid)
            ->when($brandId, fn ($w) => $w->where('brandId', $brandId))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('caption', 'like', '%' . $q . '%')->orWhereHas('post', fn ($p) => $p->where('caption', 'like', '%' . $q . '%'))))
            ->where(fn ($w) => $w->where('sharedAt', '>=', $since)->orWhere('dueAt', '>=', $since)->orWhere('updated_at', '>=', $since)
                ->orWhereIn('status', ['writing', 'review', 'ready', 'sharing']))
            ->with('post.media')->orderByDesc('id')->limit(self::CAP)->get();

        return $rows->map(function (StudioProfileShare $s) use ($brands) {
            $at = $s->sharedAt ?: ($s->dueAt ?: $s->updated_at);
            $state = match ($s->status) {
                'shared' => 'done',
                'writing', 'review', 'ready', 'sharing' => 'upcoming',
                'failed', 'unsure' => 'problem',
                default => 'other',
            };

            return [
                'key' => 'profile:' . $s->id,
                'type' => 'profile',
                'typeLabel' => 'Profile share',
                'sortAt' => $at ? $at->format('Y-m-d H:i:s') : '',
                'at' => $at ? $at->format('M j, Y g:i A') : null,
                'when' => $s->status === 'shared' ? 'Shared' : ($state === 'upcoming' ? 'Planned' : 'Was due'),
                'brandId' => $s->brandId,
                'brand' => optional($brands->get($s->brandId))->name,
                'icon' => 'bx-user-circle',
                'color' => '#0d9488',
                'title' => 'My Facebook profile',
                'excerpt' => $s->post ? $s->post->excerpt(110) : 'Page post',
                'thumb' => $s->post && $s->post->media ? $s->post->media->thumbUrl() : null,
                'kind' => $s->post && $s->post->media ? $s->post->media->kind : null,
                'status' => $s->status,
                'statusLabel' => $s->statusLabel(),
                'statusClass' => $s->statusClass(),
                'state' => $state,
                'url' => $s->permalink,
                'urlLabel' => 'Open my profile post',
                'links' => array_values(array_filter([$s->postUrl ? ['label' => 'Open the Page post', 'url' => $s->postUrl, 'icon' => 'bxl-facebook-circle'] : null])),
                'text' => (string) $s->caption,
                'error' => in_array($s->status, ['failed', 'unsure', 'review'], true) ? $s->lastError : null,
                'times' => array_values(array_filter([
                    ['Planned for', optional($s->dueAt)->format('M j, Y g:i A')],
                    ['Shared', optional($s->sharedAt)->format('M j, Y g:i A')],
                ], fn ($x) => $x[1])),
                'numbers' => $this->shareNumbers($s->metrics),
                'flows' => route('studio-flows.index', ['brand' => $s->brandId]) . '#profile',
            ];
        });
    }

    /** Each share of a Page post into a Facebook group. */
    private function groupShares(int $uid, Carbon $since, ?int $brandId, string $q, Collection $brands): Collection
    {
        $rows = StudioGroupShare::active()->forUser($uid)
            ->when($brandId, fn ($w) => $w->where('brandId', $brandId))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('text', 'like', '%' . $q . '%')
                ->orWhereHas('group', fn ($g) => $g->where('name', 'like', '%' . $q . '%'))
                ->orWhereHas('post', fn ($p) => $p->where('caption', 'like', '%' . $q . '%'))))
            ->where(fn ($w) => $w->where('sharedAt', '>=', $since)->orWhere('publishedAt', '>=', $since)->orWhere('dueAt', '>=', $since)
                ->orWhere('updated_at', '>=', $since)->orWhereIn('status', ['writing', 'review', 'ready', 'sharing', 'pending']))
            ->with(['group', 'post.media'])->orderByDesc('id')->limit(self::CAP)->get();

        return $rows->map(function (StudioGroupShare $s) use ($brands) {
            $g = $s->group;
            $at = $s->sharedAt ?: ($s->dueAt ?: $s->updated_at);
            $state = match ($s->status) {
                'published' => 'done',
                'writing', 'review', 'ready', 'sharing', 'pending' => 'upcoming',
                'failed', 'unsure', 'declined' => 'problem',
                default => 'other',
            };
            $groupName = $g ? ($g->name ?: 'Group ' . ($g->fbGroupId ?: $g->id)) : 'A removed group';
            $groupUrl = $g ? StudioGroupShares::groupUrl($g) : null;

            return [
                'key' => 'group:' . $s->id,
                'type' => 'group',
                'typeLabel' => 'Group share',
                'sortAt' => $at ? $at->format('Y-m-d H:i:s') : '',
                'at' => $at ? $at->format('M j, Y g:i A') : null,
                'when' => in_array($s->status, ['published', 'pending', 'declined'], true) ? 'Shared' : ($state === 'upcoming' ? 'Planned' : 'Was due'),
                'brandId' => $s->brandId,
                'brand' => optional($brands->get($s->brandId))->name,
                'icon' => 'bx-group',
                'color' => '#7c3aed',
                'title' => $groupName,
                'excerpt' => $s->post ? $s->post->excerpt(110) : 'Page post',
                'thumb' => $s->post && $s->post->media ? $s->post->media->thumbUrl() : null,
                'kind' => $s->post && $s->post->media ? $s->post->media->kind : null,
                'status' => $s->status,
                'statusLabel' => StudioGroupShare::STATUSES[$s->status] ?? $s->status,
                'statusClass' => StudioGroupShares::STATUS_CLASS[$s->status] ?? 'bg-secondary',
                'state' => $state,
                // the post inside the group once Facebook shows it; until then, the group
                'url' => $s->permalink ?: (in_array($s->status, ['pending', 'published', 'declined', 'unsure'], true) ? $groupUrl : null),
                'urlLabel' => $s->permalink ? 'Open the post in the group' : 'Open the group',
                'links' => array_values(array_filter([
                    $s->permalink && $groupUrl ? ['label' => 'Open the group', 'url' => $groupUrl, 'icon' => 'bx-group'] : null,
                    $s->postUrl ? ['label' => 'Open the Page post', 'url' => $s->postUrl, 'icon' => 'bxl-facebook-circle'] : null,
                ])),
                'text' => (string) $s->text,
                'error' => in_array($s->status, ['failed', 'unsure', 'review', 'declined'], true) ? $s->lastError : null,
                'times' => array_values(array_filter([
                    ['Planned for', optional($s->dueAt)->format('M j, Y g:i A')],
                    ['Shared', optional($s->sharedAt)->format('M j, Y g:i A')],
                    ['In the group since', optional($s->publishedAt)->format('M j, Y g:i A')],
                    ['Numbers read', optional($s->metricsAt)->format('M j, Y g:i A')],
                ], fn ($x) => $x[1])),
                'numbers' => $this->shareNumbers($s->metrics),
                'flows' => route('studio-flows.index', ['brand' => $s->brandId]) . '#groups',
            ];
        });
    }

    /** Only web addresses are offered as links (they come from Facebook, the platforms and the extension). */
    private static function web($url): ?string
    {
        $url = trim((string) $url);

        return $url !== '' && preg_match('#^https?://#i', $url) ? $url : null;
    }

    private function shareNumbers($metrics): array
    {
        $m = is_array($metrics) ? $metrics : [];

        return array_filter(['views' => $m['views'] ?? null, 'reactions' => $m['reactions'] ?? null, 'comments' => $m['comments'] ?? null, 'shares' => $m['shares'] ?? null],
            fn ($v) => $v !== null && ! is_array($v));
    }
}
