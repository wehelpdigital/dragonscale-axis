<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLinkClick;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioGroupCampaigns;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Studio > Flows (2026-12-04): one moving picture per company of where its
 * posts go and what comes back:
 *
 *   Scheduled → Facebook Page → My profile → Groups → Clicks → Analysis
 *
 * Read straight from the tables (studio_posts / _post_targets, the profile
 * shares, the Facebook Groups and their shares, the short links and their
 * clicks), so the page works whatever fills them. Posts, shares, groups and
 * links are the signed-in admin's own; brands and accounts are shared.
 */
class StudioFlowsController extends StudioBaseController
{
    public const RANGES = [7, 30, 90];

    /** Group shares still on their way (shown whatever the period). */
    private const G_OPEN = ['writing', 'review', 'ready', 'sharing', 'pending'];

    /** Profile shares still on their way. */
    private const P_OPEN = ['writing', 'review', 'ready', 'sharing'];

    /** A share's numbers are read this many days after it went out (studio_share_settings.metricsDays). */
    private const READ_DAYS = [1, 3, 7];

    public const CHANNELS = [
        'facebook' => 'Facebook Page', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
        'linkedin' => 'LinkedIn', 'x' => 'X', 'group' => 'Facebook Groups', 'profile' => 'My Facebook profile',
        // 2026-12-09
        'fbprofile' => 'Facebook profile', 'linkedin_page' => 'LinkedIn Page', 'pinterest' => 'Pinterest', 'reddit' => 'Reddit',
        // 2027-01-02: a post made for a Facebook group (the Group Poster), not a share of a Page post
        'fbgroup' => 'Facebook group post',
    ];

    /** Badge classes for a group share (CLAUDE.md §12: readable text on every fill). */
    public const GROUP_BADGES = [
        'writing' => 'bg-info text-white', 'review' => 'bg-warning text-dark', 'ready' => 'bg-primary', 'sharing' => 'bg-primary',
        'pending' => 'bg-warning text-dark', 'published' => 'bg-success', 'declined' => 'bg-danger', 'failed' => 'bg-danger',
        'unsure' => 'bg-warning text-dark', 'skipped' => 'bg-light text-dark',
    ];

    private ?array $parts = null;

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->with('theme')->get();
        $pick = $brands->firstWhere('id', (int) $request->query('brand'));
        if (! $pick) {
            $waiting = collect($this->tabs($brands))->first(fn ($t) => $t['review'] > 0);
            $pick = ($waiting ? $brands->firstWhere('id', $waiting['id']) : null) ?? $brands->first();
        }

        return view('studio.flows', [
            'brands' => $brands,
            'brandId' => $pick ? $pick->id : null,
            'days' => $this->days($request),
            'parts' => $this->parts(),
            'colors' => $brands->mapWithKeys(fn (StudioBrand $b) => [$b->id => $this->colors($b)]),
            // 2026-12-15: the Reports tab (?tab=reports opens it; Flow stays the default)
            'tab' => $request->query('tab') === 'reports' ? 'reports' : 'flow',
            'reportPlaces' => StudioFlowsReportController::places(),
            'routes' => $this->routes() + [
                'report' => route('studio-flows.report'),
                'data' => route('studio-flows.data'),
                'flows' => route('studio-flows.index'),
                'analytics' => route('studio-analytics.index'),
                'groups' => Route::has('studio-groups.index') ? route('studio-groups.index') : null,
                // the share buttons: profile shares (approve | now | rewrite | skip | done) and group shares (+ save)
                'shareAction' => route('studio-share.action'),
                'groupShare' => Route::has('studio-groups.share') ? route('studio-groups.share') : null,
                // 2026-12-18: a failed post's Retry / "It went out"
                'postAction' => route('studio-scheduler.action'),
            ],
        ]);
    }

    /** ?brand=&days=7|30|90 — one company's flow, and a little about every company for the tabs. */
    public function data(Request $request)
    {
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->with('theme')->get();
        $days = $this->days($request);
        if ($brands->isEmpty()) {
            return $this->ok(['days' => $days, 'brand' => null, 'tabs' => []]);
        }
        $brand = $request->filled('brand') ? $brands->firstWhere('id', (int) $request->query('brand')) : $brands->first();
        if (! $brand) {
            return $this->fail('That company was not found. It may have been removed in Studio > Settings.', 404);
        }

        return $this->ok($this->build($brand, $brands, $days));
    }

    // ------------------------------------------------------------------

    private function days(Request $request): int
    {
        $d = (int) $request->query('days');

        return in_array($d, self::RANGES, true) ? $d : 30;
    }

    /** Which of the newer tables are on this server (a host that has not migrated yet still gets a page). */
    private function parts(): array
    {
        if ($this->parts !== null) {
            return $this->parts;
        }
        $has = function (string ...$tables): bool {
            try {
                foreach ($tables as $t) {
                    if (! Schema::hasTable($t)) {
                        return false;
                    }
                }

                return true;
            } catch (\Throwable $e) {
                return false;
            }
        };

        return $this->parts = [
            'profile' => $has('studio_profile_shares', 'studio_share_settings'),
            'groups' => $has('studio_fb_groups', 'studio_group_shares'),
            'links' => $has('studio_short_links', 'studio_link_clicks'),
        ];
    }

    private function build(StudioBrand $brand, Collection $brands, int $days): array
    {
        $uid = $this->uid();
        $now = now('Asia/Manila');
        $since = $now->copy()->subDays($days)->startOfDay();
        $has = $this->parts();
        $setting = $has['profile'] ? StudioShareSetting::active()->forUser($uid)->first() : null;
        $brandPosts = fn () => StudioPost::active()->forUser($uid)->where('brandId', $brand->id)->select('id');

        // ---------------- Scheduled ----------------
        $queued = StudioPost::active()->forUser($uid)->where('brandId', $brand->id)
            ->whereIn('status', ['scheduled', 'publishing', 'draft'])->with(['media', 'targets'])
            ->orderByRaw('case when scheduledAt is null then 1 else 0 end')->orderBy('scheduledAt')->limit(200)->get();
        $failedPosts = StudioPost::active()->forUser($uid)->where('brandId', $brand->id)
            ->whereIn('status', ['failed', 'partial'])->where('updated_at', '>=', $since)->count();
        $next = $queued->first(fn (StudioPost $p) => $p->status === 'scheduled' && $p->scheduledAt && $p->scheduledAt->gt($now));
        $sc = $queued->countBy('status');
        $scheduled = [
            'n' => (int) ($sc['scheduled'] ?? 0) + (int) ($sc['publishing'] ?? 0),
            'scheduled' => (int) ($sc['scheduled'] ?? 0),
            'going' => (int) ($sc['publishing'] ?? 0),
            'drafts' => (int) ($sc['draft'] ?? 0),
            'failed' => $failedPosts,
            'next' => $next ? $next->scheduledAt->format('M j, g:i A') : null,
            'items' => $queued->take(40)->map(fn (StudioPost $p) => $this->postRow($p))->values(),
        ];

        // why a share that is due has not gone yet: what the extension was told at its last check
        $held = $setting && class_exists(StudioGroupShares::class) ? StudioGroupShares::heldBecause($setting) : null;
        $late = fn ($s) => $s->status === 'ready' && $s->dueAt && $s->dueAt->lte($now);

        // ---------------- Profile shares (read before the Page, whose rows show them) ----------------
        $pShares = collect();
        if ($has['profile']) {
            $pShares = StudioProfileShare::active()->forUser($uid)->where('brandId', $brand->id)
                ->where(fn ($q) => $q->whereIn('status', self::P_OPEN)
                    ->orWhere('sharedAt', '>=', $since)
                    ->orWhere(fn ($q) => $q->whereIn('status', ['failed', 'unsure', 'skipped'])->where('updated_at', '>=', $since)))
                ->with('post.media')->orderByDesc('id')->limit(500)->get();
        }

        // ---------------- Groups and their shares ----------------
        $groups = collect();
        $gShares = collect();
        if ($has['groups']) {
            $groups = StudioFbGroup::active()->forUser($uid)->where('brandId', $brand->id)->orderBy('sortOrder')->orderBy('id')->get();
            $groupIds = $groups->pluck('id')->all();
            $gShares = StudioGroupShare::active()->forUser($uid)
                ->where(fn ($q) => $q->where('brandId', $brand->id)->orWhere(fn ($q) => $q->whereNull('brandId')->whereIn('groupId', $groupIds)))
                ->where(fn ($q) => $q->whereIn('status', self::G_OPEN)
                    ->orWhere('sharedAt', '>=', $since)
                    ->orWhere('publishedAt', '>=', $since)
                    ->orWhere(fn ($q) => $q->whereIn('status', ['declined', 'failed', 'unsure', 'skipped'])->where('updated_at', '>=', $since)))
                ->with(['group', 'post.media'])->orderByDesc('id')->limit(500)->get();
        }

        // ---------------- Links and clicks ----------------
        $links = collect();
        $perLink = [];   // linkId => [clicks, unique]
        $perDay = [];    // Y-m-d => [clicks, unique]
        $perLinkDay = []; // linkId => [Y-m-d => clicks]
        $bots = 0;
        $recent = 0;
        if ($has['links']) {
            $links = StudioShortLink::active()->forUser($uid)
                ->where(fn ($q) => $q->where('brandId', $brand->id)->orWhere(fn ($q) => $q->whereNull('brandId')->whereIn('postId', $brandPosts())))
                ->get();
            $ids = $links->pluck('id')->all();
            if ($ids) {
                $rows = StudioLinkClick::whereIn('linkId', $ids)->where('clickedAt', '>=', $since)->where('isBot', false)
                    ->selectRaw('linkId, DATE(clickedAt) as dt, COUNT(*) as n, SUM(CASE WHEN isUnique = 1 THEN 1 ELSE 0 END) as u')
                    ->groupBy('linkId', 'dt')->get();
                foreach ($rows as $r) {
                    $l = (int) $r->linkId;
                    $d = substr((string) $r->dt, 0, 10);
                    $perLink[$l][0] = ($perLink[$l][0] ?? 0) + (int) $r->n;
                    $perLink[$l][1] = ($perLink[$l][1] ?? 0) + (int) $r->u;
                    $perDay[$d][0] = ($perDay[$d][0] ?? 0) + (int) $r->n;
                    $perDay[$d][1] = ($perDay[$d][1] ?? 0) + (int) $r->u;
                    $perLinkDay[$l][$d] = ($perLinkDay[$l][$d] ?? 0) + (int) $r->n;
                }
                $bots = StudioLinkClick::whereIn('linkId', $ids)->where('clickedAt', '>=', $since)->where('isBot', true)->count();
                $recent = StudioLinkClick::whereIn('linkId', $ids)->where('clickedAt', '>=', $now->copy()->subDay())->where('isBot', false)->count();
            }
        }
        $clicksOf = fn ($linkId) => (int) ($perLink[(int) $linkId][0] ?? 0);
        $gsClicks = [];   // groupShareId => clicks
        $psClicks = [];   // profileShareId => clicks
        $postClicks = []; // postId => clicks
        $targetClicks = []; // targetId => clicks (2026-12-09: each platform's posts)
        $channelClicks = []; // channel => clicks
        foreach ($links as $l) {
            $c = $clicksOf($l->id);
            if ($l->targetId) {
                $targetClicks[$l->targetId] = ($targetClicks[$l->targetId] ?? 0) + $c;
            }
            if ($l->channel) {
                $channelClicks[$l->channel] = ($channelClicks[$l->channel] ?? 0) + $c;
            }
            if ($l->groupShareId) {
                $gsClicks[$l->groupShareId] = ($gsClicks[$l->groupShareId] ?? 0) + $c;
            }
            if ($l->profileShareId) {
                $psClicks[$l->profileShareId] = ($psClicks[$l->profileShareId] ?? 0) + $c;
            }
            if ($l->postId) {
                $postClicks[$l->postId] = ($postClicks[$l->postId] ?? 0) + $c;
            }
        }
        // a share's own link may not carry the post's id: count it for the post too
        foreach ($gShares as $s) {
            if ($s->postId && isset($gsClicks[$s->id]) && ! $links->contains(fn ($l) => $l->groupShareId === $s->id && $l->postId)) {
                $postClicks[$s->postId] = ($postClicks[$s->postId] ?? 0) + $gsClicks[$s->id];
            }
        }

        // ---------------- Facebook Page ----------------
        $fbAccount = StudioAccount::active()->where('brandId', $brand->id)->where('platform', 'facebook')
            ->orderByRaw("case when status = 'connected' then 0 else 1 end")->orderByDesc('id')->first();
        $fb = StudioPostTarget::active()->where('platform', 'facebook')->whereIn('postId', $brandPosts())
            ->where(fn ($q) => $q->whereIn('status', ['scheduled', 'publishing', 'processing'])
                ->orWhere('publishedAt', '>=', $since)
                ->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '>=', $since)))
            ->with('post.media')
            ->orderByRaw('case when publishedAt is null then 0 else 1 end')->orderByDesc('publishedAt')->orderByDesc('id')
            ->limit(300)->get()
            ->filter(fn (StudioPostTarget $t) => $t->post && $t->post->status !== 'draft' && $t->post->status !== 'canceled')->values();
        $pByTarget = $pShares->groupBy('targetId');
        $gByTarget = $gShares->groupBy('targetId');
        $pageSum = ['reactions' => 0, 'comments' => 0, 'shares' => 0, 'views' => 0];
        $fc = ['waiting' => 0, 'going' => 0, 'live' => 0, 'failed' => 0];
        foreach ($fb as $t) {
            $key = match ($t->status) {
                'scheduled' => 'waiting', 'publishing', 'processing' => 'going', 'published' => 'live', 'failed' => 'failed', default => null,
            };
            if ($key) {
                $fc[$key]++;
            }
            if ($t->status === 'published') {
                $m = $this->targetNumbers($t);
                foreach ($pageSum as $k => $v) {
                    $pageSum[$k] = $v + (int) ($m[$k] ?? 0);
                }
            }
        }
        $page = [
            'n' => $fc['live'],
            'connected' => (bool) $fbAccount,
            'account' => $fbAccount ? $fbAccount->displayName() : null,
            'accountOk' => $fbAccount ? $fbAccount->status === 'connected' : false,
            'waiting' => $fc['waiting'],
            'going' => $fc['going'],
            'live' => $fc['live'],
            'failed' => $fc['failed'],
        ] + $pageSum + [
            'items' => $fb->take(60)->map(function (StudioPostTarget $t) use ($pByTarget, $gByTarget, $postClicks) {
                $p = $t->post;
                $ps = optional($pByTarget->get($t->id))->first();
                $gs = $gByTarget->get($t->id) ?? collect();

                return [
                    'id' => $t->id,
                    'postId' => $t->postId,
                    'excerpt' => $p->excerpt(80),
                    'thumb' => $p->media ? $p->media->thumbUrl() : null,
                    'kind' => $p->media ? $p->media->kind : null,
                    'status' => $t->status,
                    'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? $t->status,
                    'statusClass' => StudioPostTarget::STATUSES[$t->status][1] ?? 'bg-secondary',
                    'at' => optional($t->publishedAt ?: $t->scheduledAt ?: $p->scheduledAt)->format('M j, g:i A'),
                    'url' => $t->externalUrl,
                    'error' => $t->status === 'failed' ? $t->lastError : null,
                    'failed' => $t->failedActs(),
                    'metrics' => $t->status === 'published' ? $this->targetNumbers($t) : null,
                    'profile' => $ps ? ['status' => $ps->status, 'label' => $ps->statusLabel(), 'class' => $ps->statusClass()] : null,
                    'groups' => ['total' => $gs->whereNotIn('status', ['skipped'])->count(), 'published' => $gs->where('status', 'published')->count(), 'pending' => $gs->where('status', 'pending')->count()],
                    'clicks' => (int) ($postClicks[$t->postId] ?? 0),
                ];
            })->values(),
        ];

        // ---------------- The company's other platforms ----------------
        // 2026-12-09, the user: "include all platforms to show like IG, Reddit, etc. if not selected
        // to publish or activated, no need to include it": a platform the company posts to that has an
        // account connected, or posts in this period.
        $otherKeys = array_values(array_filter($brand->platformKeys(), fn ($k) => $k !== 'facebook'));
        $accounts = StudioAccount::active()->where('brandId', $brand->id)->whereIn('platform', $otherKeys ?: ['-'])->usableBy($this->uid())->get()->groupBy('platform');
        $otherTargets = $otherKeys ? StudioPostTarget::active()->whereIn('platform', $otherKeys)->whereIn('postId', $brandPosts())
            ->where(fn ($q) => $q->whereIn('status', ['scheduled', 'publishing', 'processing'])
                ->orWhere('publishedAt', '>=', $since)
                ->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '>=', $since)))
            ->with(['post.media', 'account'])
            ->orderByRaw('case when publishedAt is null then 0 else 1 end')->orderByDesc('publishedAt')->orderByDesc('id')
            ->limit(600)->get()
            ->filter(fn (StudioPostTarget $t) => $t->post && $t->post->status !== 'draft' && $t->post->status !== 'canceled')->groupBy('platform') : collect();
        $platformNodes = [];
        foreach ($otherKeys as $key) {
            $acc = $accounts->get($key, collect());
            $ts = $otherTargets->get($key, collect());
            if ($acc->isEmpty() && $ts->isEmpty()) {
                continue;
            }
            $info = (array) config('studio.platforms.' . $key);
            $count = ['waiting' => 0, 'going' => 0, 'live' => 0, 'failed' => 0];
            $sum = ['reactions' => 0, 'comments' => 0, 'shares' => 0, 'views' => 0];
            foreach ($ts as $t) {
                $k = match ($t->status) {
                    'scheduled' => 'waiting', 'publishing', 'processing' => 'going', 'published' => 'live', 'failed' => 'failed', default => null,
                };
                if ($k) {
                    $count[$k]++;
                }
                if ($t->status === 'published') {
                    foreach ((array) $this->targetNumbers($t) as $mk => $mv) {
                        $sum[$mk] = $sum[$mk] + (int) $mv;
                    }
                }
            }
            $ok = $acc->where('status', 'connected');
            $platformNodes[] = [
                'key' => $key,
                'label' => $info['label'] ?? $key,
                'icon' => $info['icon'] ?? 'bx-globe',
                'color' => $info['color'] ?? '#74788d',
                'viaExtension' => \App\Services\Studio\Platforms\StudioPlatforms::viaExtension($key),
                'n' => $count['live'],
                'accounts' => $acc->map(fn (StudioAccount $a) => $a->displayName())->values()->all(),
                'connected' => $acc->isNotEmpty(),
                'accountOk' => $acc->isNotEmpty() && $ok->count() === $acc->count(),
                'clicks' => (int) ($channelClicks[$key] ?? 0),
            ] + $count + $sum + [
                'items' => $ts->take(40)->map(fn (StudioPostTarget $t) => [
                    'id' => $t->id,
                    'postId' => $t->postId,
                    'excerpt' => $t->post->excerpt(80),
                    'thumb' => $t->post->media ? $t->post->media->thumbUrl() : null,
                    'kind' => $t->post->media ? $t->post->media->kind : null,
                    'account' => $t->account ? $t->account->displayName() : null,
                    'status' => $t->status,
                    'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? $t->status,
                    'statusClass' => StudioPostTarget::STATUSES[$t->status][1] ?? 'bg-secondary',
                    'at' => optional($t->publishedAt ?: $t->scheduledAt ?: $t->post->scheduledAt)->format('M j, g:i A'),
                    'url' => $t->externalUrl,
                    'error' => $t->status === 'failed' ? $t->lastError : null,
                    'failed' => $t->failedActs(),
                    // what a post waiting for the Sharer extension waits for (an old version, the next try)
                    'note' => $t->status === 'processing' && StudioExtensionPosts::isTarget($t) ? StudioExtensionPosts::note($t) : null,
                    'metrics' => $t->status === 'published' ? $this->targetNumbers($t) : null,
                    'metricsNote' => $t->status === 'published' ? $t->metricsNote : null,
                    'clicks' => (int) ($targetClicks[$t->id] ?? 0),
                ])->values(),
            ];
        }
        // the Facebook Page, my profile and the groups: only for a company that posts to its Page, once it is set up
        $fbChain = $brand->usesPlatform('facebook') && ($fbAccount || $fb->isNotEmpty() || $pShares->isNotEmpty() || $groups->isNotEmpty());

        // ---------------- My profile ----------------
        $pc = $pShares->countBy('status');
        $profile = [
            'n' => (int) ($pc['shared'] ?? 0),
            'setup' => [
                'installed' => $has['profile'],
                'paired' => (bool) ($setting && $setting->paired()),
                'on' => (bool) ($setting && $setting->enabled && $setting->paired()),
                'online' => (bool) ($setting && $setting->agentOnline()),
                'brand' => ! $setting || $setting->sharesBrand($brand->id),
            ],
            'review' => (int) ($pc['review'] ?? 0),
            'waiting' => (int) ($pc['writing'] ?? 0) + (int) ($pc['ready'] ?? 0) + (int) ($pc['sharing'] ?? 0),
            'sharing' => (int) ($pc['sharing'] ?? 0),
            'shared' => (int) ($pc['shared'] ?? 0),
            'problem' => (int) ($pc['failed'] ?? 0) + (int) ($pc['unsure'] ?? 0),
            'skipped' => (int) ($pc['skipped'] ?? 0),
            'total' => $pShares->count(),
            'items' => $pShares->sortBy(fn ($s) => [['review' => 0, 'unsure' => 1, 'failed' => 2, 'sharing' => 3, 'writing' => 4, 'ready' => 5, 'shared' => 6, 'skipped' => 7][$s->status] ?? 9, -$s->id])
                ->take(60)->map(fn (StudioProfileShare $s) => [
                    'id' => $s->id,
                    'postId' => $s->postId,
                    'excerpt' => $s->post ? $s->post->excerpt(80) : 'Page post',
                    'thumb' => $s->post && $s->post->media ? $s->post->media->thumbUrl() : null,
                    'kind' => $s->post && $s->post->media ? $s->post->media->kind : null,
                    'status' => $s->status,
                    'statusLabel' => $s->statusLabel(),
                    'statusClass' => $s->statusClass(),
                    'text' => Str::limit((string) $s->caption, 280),
                    'editable' => in_array($s->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true),
                    'full' => in_array($s->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true) ? (string) $s->caption : null,
                    'dueAt' => optional($s->dueAt)->format('M j, g:i A'),
                    'overdue' => $late($s),
                    'held' => $late($s) ? $held : null,
                    'sharedAt' => optional($s->sharedAt)->format('M j, g:i A'),
                    'postUrl' => $s->postUrl,
                    'permalink' => $s->permalink,
                    'metrics' => $this->shareNumbers($s->metrics),
                    'clicks' => (int) ($psClicks[$s->id] ?? 0),
                    'error' => $s->lastError,
                ])->values(),
        ];

        // ---------------- Groups ----------------
        $gc = $gShares->countBy('status');
        $perGroup = [];
        foreach ($gShares as $s) {
            $g = &$perGroup[$s->groupId];
            $g = $g ?? ['shares' => 0, 'published' => 0, 'pending' => 0, 'declined' => 0, 'measured' => 0, 'reactions' => 0, 'comments' => 0, 'clicks' => 0];
            if ($s->status !== 'skipped') {
                $g['shares']++;
            }
            if (in_array($s->status, ['published', 'pending', 'declined'], true)) {
                $g[$s->status]++;
            }
            $m = $this->shareNumbers($s->metrics);
            if ($s->status === 'published' && $m) {
                $g['measured']++;
                $g['reactions'] += (int) ($m['reactions'] ?? 0);
                $g['comments'] += (int) ($m['comments'] ?? 0);
            }
            $g['clicks'] += (int) ($gsClicks[$s->id] ?? 0);
            unset($g);
        }
        $groupName = fn (?StudioFbGroup $g) => $g ? ($g->name ?: ($g->fbGroupId ? 'Group ' . $g->fbGroupId : 'Group #' . $g->id)) : 'A removed group';
        $gOrder = ['review' => 0, 'pending' => 1, 'sharing' => 2, 'ready' => 3, 'writing' => 4, 'unsure' => 5, 'failed' => 6, 'declined' => 7, 'published' => 8, 'skipped' => 9];
        // 2026-12-16: a group campaign that is on: the regular group sharing is off meanwhile
        $camp = StudioGroupCampaigns::on($uid);
        $groupsNode = [
            'n' => (int) ($gc['published'] ?? 0),
            'enabled' => $setting ? ($camp ? true : (bool) ($setting->groupsEnabled ?? true)) : null,
            'campaign' => $camp ? ['name' => $camp->name, 'status' => $camp->status, 'mine' => (int) $camp->brandId === (int) $brand->id,
                'url' => route('studio-group-campaign.index', ['id' => $camp->id])] : null,
            'paired' => (bool) ($setting && $setting->paired()),
            'planned' => (int) ($gc['writing'] ?? 0) + (int) ($gc['review'] ?? 0) + (int) ($gc['ready'] ?? 0),
            'review' => (int) ($gc['review'] ?? 0),
            'sharing' => (int) ($gc['sharing'] ?? 0),
            'pending' => (int) ($gc['pending'] ?? 0),
            'published' => (int) ($gc['published'] ?? 0),
            'declined' => (int) ($gc['declined'] ?? 0),
            'failed' => (int) ($gc['failed'] ?? 0) + (int) ($gc['unsure'] ?? 0),
            'skipped' => (int) ($gc['skipped'] ?? 0),
            'total' => $gShares->count(),
            'groups' => [
                'total' => $groups->count(),
                'joined' => $groups->where('membership', 'member')->count(),
                'notJoined' => $groups->where('membership', 'not_member')->count(),
                'requested' => $groups->where('membership', 'requested')->count(),
                'unknown' => $groups->where('membership', 'unknown')->count(),
                'paused' => $groups->where('status', 'paused')->count(),
                'needsApproval' => $groups->where('needsApproval', true)->count(),
            ],
            'items' => $gShares->sortBy(fn ($s) => [$gOrder[$s->status] ?? 10, -$s->id])->take(80)->map(fn (StudioGroupShare $s) => [
                'id' => $s->id,
                'groupId' => $s->groupId,
                'group' => $groupName($s->group),
                'groupUrl' => optional($s->group)->url,
                'postId' => $s->postId,
                'excerpt' => $s->post ? $s->post->excerpt(70) : 'Page post',
                'thumb' => $s->post && $s->post->media ? $s->post->media->thumbUrl() : null,
                'kind' => $s->post && $s->post->media ? $s->post->media->kind : null,
                'status' => $s->status,
                'statusLabel' => StudioGroupShare::STATUSES[$s->status] ?? $s->status,
                'statusClass' => self::GROUP_BADGES[$s->status] ?? 'bg-secondary',
                'text' => Str::limit((string) $s->text, 240),
                'editable' => in_array($s->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true),
                'full' => in_array($s->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true) ? (string) $s->text : null,
                'dueAt' => optional($s->dueAt)->format('M j, g:i A'),
                'overdue' => $late($s),
                'held' => $late($s) ? $held : null,
                'sharedAt' => optional($s->sharedAt)->format('M j, g:i A'),
                'publishedAt' => optional($s->publishedAt)->format('M j, g:i A'),
                'permalink' => $s->permalink,
                'postUrl' => $s->postUrl,
                'metrics' => $this->shareNumbers($s->metrics),
                'clicks' => (int) ($gsClicks[$s->id] ?? 0),
                'error' => in_array($s->status, ['failed', 'unsure', 'review', 'declined'], true) ? $s->lastError : null,
            ])->values(),
            'list' => $groups->map(function (StudioFbGroup $g) use ($perGroup, $groupName) {
                $x = $perGroup[$g->id] ?? ['shares' => 0, 'published' => 0, 'pending' => 0, 'declined' => 0, 'measured' => 0, 'reactions' => 0, 'comments' => 0, 'clicks' => 0];

                return [
                    'id' => $g->id,
                    'name' => $groupName($g),
                    'url' => $g->url,
                    'membership' => $g->membership,
                    'membershipLabel' => StudioFbGroup::MEMBERSHIP[$g->membership] ?? $g->membership,
                    'paused' => $g->status === 'paused',
                    'needsApproval' => $g->needsApproval,
                    'privacy' => $g->privacy,
                    'members' => $g->memberCount,
                    'lastShared' => $g->lastSharedAt ? $g->lastSharedAt->format('M j') : null,
                    'checkError' => $g->checkError,
                    'avgReactions' => $x['measured'] ? round($x['reactions'] / $x['measured'], 1) : null,
                    'avgComments' => $x['measured'] ? round($x['comments'] / $x['measured'], 1) : null,
                ] + array_intersect_key($x, array_flip(['shares', 'published', 'pending', 'declined', 'clicks']));
            })->values(),
        ];

        // ---------------- Clicks ----------------
        $byDay = [];
        for ($d = $since->copy(); $d->lte($now); $d->addDay()) {
            $k = $d->format('Y-m-d');
            $byDay[] = ['date' => $k, 'label' => $d->format('M j'), 'clicks' => (int) ($perDay[$k][0] ?? 0), 'unique' => (int) ($perDay[$k][1] ?? 0)];
        }
        $byChannel = [];
        foreach ($links as $l) {
            $ch = $l->channel && isset(self::CHANNELS[$l->channel]) ? $l->channel : 'other';
            $byChannel[$ch] ??= ['key' => $ch, 'label' => self::CHANNELS[$ch] ?? 'Other', 'links' => 0, 'clicks' => 0, 'unique' => 0];
            $byChannel[$ch]['links']++;
            $byChannel[$ch]['clicks'] += $clicksOf($l->id);
            $byChannel[$ch]['unique'] += (int) ($perLink[$l->id][1] ?? 0);
        }
        usort($byChannel, fn ($a, $b) => [$b['clicks'], $b['links']] <=> [$a['clicks'], $a['links']]);
        $gsById = $gShares->keyBy('id');
        $linkPosts = StudioPost::whereIn('id', $links->pluck('postId')->filter()->unique()->values()->all())->get()->keyBy('id');
        $topLinks = $links->filter(fn ($l) => $clicksOf($l->id) > 0)->sortByDesc(fn ($l) => [$clicksOf($l->id), $l->id])->take(8);
        // for a link opened in the list: where it was posted, where its clicks came from, and by day
        $psById = $pShares->keyBy('id');
        $targetUrls = StudioPostTarget::whereIn('id', $topLinks->pluck('targetId')->filter()->unique()->values()->all())->pluck('externalUrl', 'id');
        $split = [];
        if ($topLinks->isNotEmpty()) {
            foreach (['device', 'referrerHost', 'country'] as $col) {
                foreach (StudioLinkClick::whereIn('linkId', $topLinks->pluck('id')->all())->where('clickedAt', '>=', $since)->where('isBot', false)
                    ->selectRaw('linkId, ' . $col . ' as v, COUNT(*) as n')->groupBy('linkId', $col)->get() as $r) {
                    $split[(int) $r->linkId][$col][] = ['label' => (string) ($r->v ?: ''), 'n' => (int) $r->n];
                }
            }
        }
        $topSplit = function (int $id, string $col, string $none) use ($split) {
            $rows = collect($split[$id][$col] ?? [])->map(fn ($x) => ['label' => $x['label'] !== '' ? $x['label'] : $none, 'n' => $x['n']])
                ->groupBy('label')->map(fn ($g, $label) => ['label' => $label, 'n' => $g->sum('n')])->sortByDesc('n')->values();

            return $rows->take(4)->all();
        };
        $top = $topLinks
            ->map(function (StudioShortLink $l) use ($clicksOf, $perLink, $gsById, $linkPosts, $groupName, $psById, $targetUrls, $perLinkDay, $byDay, $topSplit) {
                $post = $l->postId ? $linkPosts->get($l->postId) : null;
                $gs = $l->groupShareId ? $gsById->get($l->groupShareId) : null;
                $where = $l->groupShareId ? ($gs ? $groupName($gs->group) : 'A Facebook Group')
                    : ($l->profileShareId ? 'My Facebook profile' : (self::CHANNELS[$l->channel] ?? 'A post'));
                $ps = $l->profileShareId ? $psById->get($l->profileShareId) : null;
                $place = $l->groupShareId ? ['url' => $gs ? ($gs->permalink ?: optional($gs->group)->url) : null, 'label' => $gs && $gs->permalink ? 'Open the group post' : 'Open the group']
                    : ($l->profileShareId ? ['url' => $ps ? $ps->permalink : null, 'label' => 'Open my profile post']
                        : ['url' => $l->targetId ? ($targetUrls[$l->targetId] ?? null) : null, 'label' => 'Open the ' . (self::CHANNELS[$l->channel] ?? 'post') . ' post']);

                return [
                    'id' => $l->id,
                    'code' => $l->code,
                    'channel' => $l->channel,
                    'channelLabel' => self::CHANNELS[$l->channel] ?? 'Other',
                    'where' => $where,
                    'post' => $post ? $post->excerpt(60) : null,
                    'url' => (string) $l->originalUrl,
                    'clicks' => $clicksOf($l->id),
                    'unique' => (int) ($perLink[$l->id][1] ?? 0),
                    // opened in the list
                    'shortUrl' => \App\Services\Studio\StudioLinks::shortUrl($l),
                    'placeUrl' => $place['url'],
                    'placeLabel' => $place['label'],
                    'postId' => $l->postId,
                    'lastClick' => optional($l->lastClickAt)->diffForHumans(),
                    'days' => array_map(fn ($day) => ['label' => $day['label'], 'n' => (int) ($perLinkDay[$l->id][$day['date']] ?? 0)], $byDay),
                    'devices' => $topSplit($l->id, 'device', 'unknown'),
                    'from' => $topSplit($l->id, 'referrerHost', 'no referrer (apps, copied link)'),
                    'countries' => $topSplit($l->id, 'country', 'unknown'),
                ];
            })->values();
        $clickTotal = array_sum(array_map(fn ($x) => $x[0], $perLink));
        $clicks = [
            'n' => $clickTotal,
            'unique' => array_sum(array_map(fn ($x) => $x[1], $perLink)),
            'bots' => $bots,
            'links' => $links->count(),
            'recent' => $recent,
            'byDay' => $byDay,
            'byChannel' => array_values($byChannel),
            'top' => $top,
        ];

        // ---------------- Analysis ----------------
        $measuredShares = $gShares->filter(fn ($s) => $s->status === 'published' && $this->shareNumbers($s->metrics))->sortByDesc(fn ($s) => [optional($s->publishedAt ?: $s->sharedAt)->timestamp ?? 0, $s->id]);
        $day3 = ['shares' => 0, 'reactions' => 0, 'comments' => 0];
        foreach ($gShares as $s) {
            $r = $this->dayRead($s->metrics, 3);
            if ($s->status === 'published' && $r) {
                $day3['shares']++;
                $day3['reactions'] += (int) ($r['reactions'] ?? 0);
                $day3['comments'] += (int) ($r['comments'] ?? 0);
            }
        }
        $day3['avgReactions'] = $day3['shares'] ? round($day3['reactions'] / $day3['shares'], 1) : null;
        $day3['avgComments'] = $day3['shares'] ? round($day3['comments'] / $day3['shares'], 1) : null;

        $perShare = $measuredShares->take(10)->reverse()->map(function (StudioGroupShare $s) use ($groupName) {
            $row = ['id' => $s->id, 'group' => $groupName($s->group), 'date' => optional($s->publishedAt ?: $s->sharedAt)->format('M j'), 'permalink' => $s->permalink];
            foreach (self::READ_DAYS as $n) {
                $r = $this->dayRead($s->metrics, $n);
                $row['d' . $n] = $r ? ['reactions' => $r['reactions'], 'comments' => $r['comments']] : null;
            }

            return $row;
        })->values();

        $bestGroups = collect($groupsNode['list'])->filter(fn ($g) => $g['published'] > 0)->map(function ($g) {
            $x = $g['published'];
            $g['score'] = round((float) ($g['avgReactions'] ?? 0) + (float) ($g['avgComments'] ?? 0) + $g['clicks'] / $x, 1);
            $g['clicksPerShare'] = round($g['clicks'] / $x, 1);

            return $g;
        })->sortByDesc(fn ($g) => [$g['score'], $g['published']])->take(5)->values();

        // best posts: what the Page post got, plus what its shares to the profile and the groups got, plus clicks
        $posts = [];
        foreach ($fb->where('status', 'published') as $t) {
            $m = $this->targetNumbers($t);
            $posts[$t->postId] = [
                'postId' => $t->postId, 'excerpt' => $t->post->excerpt(70), 'thumb' => $t->post->media ? $t->post->media->thumbUrl() : null,
                'kind' => $t->post->media ? $t->post->media->kind : null, 'url' => $t->externalUrl, 'at' => optional($t->publishedAt)->format('M j'),
                'page' => (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0) + (int) ($m['shares'] ?? 0),
                'views' => $m['views'] ?? null, 'groups' => 0, 'groupEng' => 0, 'profileEng' => 0, 'clicks' => (int) ($postClicks[$t->postId] ?? 0),
            ];
        }
        foreach ($gShares->where('status', 'published') as $s) {
            if (isset($posts[$s->postId])) {
                $m = $this->shareNumbers($s->metrics) ?? [];
                $posts[$s->postId]['groups']++;
                $posts[$s->postId]['groupEng'] += (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0) + (int) ($m['shares'] ?? 0);
            }
        }
        foreach ($pShares->where('status', 'shared') as $s) {
            if (isset($posts[$s->postId])) {
                $m = $this->shareNumbers($s->metrics) ?? [];
                $posts[$s->postId]['profileEng'] += (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0) + (int) ($m['shares'] ?? 0);
            }
        }
        $otherEng = 0;
        foreach ($otherTargets->flatten(1) as $t) {
            if ($t->status !== 'published') {
                continue;
            }
            $m = $this->targetNumbers($t) ?? [];
            $eng = (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0);
            $otherEng += $eng;
            $posts[$t->postId] ??= [
                'postId' => $t->postId, 'excerpt' => $t->post->excerpt(70), 'thumb' => $t->post->media ? $t->post->media->thumbUrl() : null,
                'kind' => $t->post->media ? $t->post->media->kind : null, 'url' => $t->externalUrl, 'at' => optional($t->publishedAt)->format('M j'),
                'page' => 0, 'views' => null, 'groups' => 0, 'groupEng' => 0, 'profileEng' => 0, 'clicks' => (int) ($postClicks[$t->postId] ?? 0),
            ];
            $posts[$t->postId]['other'] = ($posts[$t->postId]['other'] ?? 0) + $eng + (int) ($m['shares'] ?? 0);
            $posts[$t->postId]['otherOn'][] = (string) config('studio.platforms.' . $t->platform . '.label', $t->platform);
        }
        foreach ($posts as &$p) {
            $p['other'] = (int) ($p['other'] ?? 0);
            $p['otherOn'] = array_values(array_unique($p['otherOn'] ?? []));
            $p['total'] = $p['page'] + $p['groupEng'] + $p['profileEng'] + $p['other'] + $p['clicks'];
        }
        unset($p);
        $bestPosts = collect($posts)->filter(fn ($p) => $p['total'] > 0)->sortByDesc(fn ($p) => [$p['total'], $p['postId']])->take(5)->values();

        $groupEng = 0;
        foreach ($gShares->where('status', 'published') as $s) {
            $m = $this->shareNumbers($s->metrics) ?? [];
            $groupEng += (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0);
        }
        $profileEng = 0;
        foreach ($pShares->where('status', 'shared') as $s) {
            $m = $this->shareNumbers($s->metrics) ?? [];
            $profileEng += (int) ($m['reactions'] ?? 0) + (int) ($m['comments'] ?? 0);
        }
        $groupClicks = array_sum(array_intersect_key($gsClicks, $gShares->where('status', 'published')->keyBy('id')->all()));
        $waiting = $gShares->where('status', 'published')->filter(fn ($s) => $s->nextMetricsAt !== null)->count()
            + $pShares->where('status', 'shared')->filter(fn ($s) => $s->nextMetricsAt !== null)->count();
        $analysis = [
            'n' => $pageSum['reactions'] + $pageSum['comments'] + $groupEng + $profileEng + $otherEng,
            'page' => $pageSum['reactions'] + $pageSum['comments'],
            'otherEng' => $otherEng,
            'groupEng' => $groupEng,
            'profileEng' => $profileEng,
            'measured' => $measuredShares->count(),
            'waitingNumbers' => $waiting,
            'day3' => $day3,
            'clicksPerShare' => $groupsNode['published'] ? round($groupClicks / $groupsNode['published'], 1) : null,
            'perShare' => $perShare,
            'bestGroups' => $bestGroups,
            'bestPosts' => $bestPosts,
        ];

        return [
            'days' => $days,
            'since' => $since->format('M j'),
            'updated' => $now->format('g:i A'),
            'parts' => $has,
            'brand' => [
                'id' => $brand->id,
                'name' => $brand->name,
                'website' => $brand->website,
            ] + $this->colors($brand),
            'tabs' => $this->tabs($brands),
            'links' => [
                'scheduler' => route('studio-scheduler.index'),
                'groups' => Route::has('studio-groups.index') ? route('studio-groups.index', ['brand' => $brand->id]) : null,
                'analytics' => route('studio-analytics.index'),
                'settings' => route('studio-settings.index'),
                'share' => route('studio-settings.index') . '#share',
                'linksSettings' => route('studio-settings.index') . '#links',
            ],
            'scheduled' => $scheduled,
            'fbChain' => $fbChain,
            'page' => $page,
            'platforms' => $platformNodes,
            'profile' => $profile,
            'groups' => $groupsNode,
            'clicks' => $clicks,
            'analysis' => $analysis,
        ];
    }

    /** For the tabs: what waits for the admin's OK and what is scheduled, per company. */
    private function tabs(Collection $brands): array
    {
        $uid = $this->uid();
        $has = $this->parts();
        $review = collect();
        if ($has['profile']) {
            $review = StudioProfileShare::active()->forUser($uid)->where('status', 'review')
                ->selectRaw('brandId, COUNT(*) as n')->groupBy('brandId')->pluck('n', 'brandId');
        }
        $gReview = collect();
        if ($has['groups']) {
            $gReview = StudioGroupShare::active()->forUser($uid)->where('status', 'review')
                ->selectRaw('brandId, COUNT(*) as n')->groupBy('brandId')->pluck('n', 'brandId');
        }
        $scheduled = StudioPost::active()->forUser($uid)->whereIn('status', ['scheduled', 'publishing'])
            ->selectRaw('brandId, COUNT(*) as n')->groupBy('brandId')->pluck('n', 'brandId');

        return $brands->map(fn (StudioBrand $b) => [
            'id' => $b->id,
            'review' => (int) ($review[$b->id] ?? 0) + (int) ($gReview[$b->id] ?? 0),
            'scheduled' => (int) ($scheduled[$b->id] ?? 0),
        ])->values()->all();
    }

    private function postRow(StudioPost $p): array
    {
        $m = $p->media;

        return [
            'id' => $p->id,
            'excerpt' => $p->excerpt(80),
            'thumb' => $m ? $m->thumbUrl() : null,
            'kind' => $m ? $m->kind : null,
            'status' => $p->status,
            'statusLabel' => StudioPost::STATUSES[$p->status][0] ?? $p->status,
            'statusClass' => StudioPost::STATUSES[$p->status][1] ?? 'bg-secondary',
            'at' => $p->scheduledAt ? $p->scheduledAt->format('M j, g:i A') : null,
            'platforms' => $p->targets->pluck('platform')->unique()->values()->all(),
        ];
    }

    /** A Page post's numbers as the flow names them (Facebook's reactions are kept as "likes"). */
    private function targetNumbers(StudioPostTarget $t): ?array
    {
        $m = is_array($t->metrics) ? $t->metrics : [];
        if ($m === []) {
            return null;
        }
        $n = fn ($k) => isset($m[$k]) && $m[$k] !== null ? (int) $m[$k] : null;

        return ['reactions' => $n('likes'), 'comments' => $n('comments'), 'shares' => $n('shares'), 'views' => $n('views')];
    }

    /** A profile/group share's latest numbers ({reactions, comments, shares, views} at the top of metrics), or null. */
    private function shareNumbers($metrics): ?array
    {
        $m = is_array($metrics) ? $metrics : [];
        $pick = fn (array $from) => array_map(fn ($k) => isset($from[$k]) && is_numeric($from[$k]) ? (int) $from[$k] : null,
            ['reactions' => 'reactions', 'comments' => 'comments', 'shares' => 'shares', 'views' => 'views']);
        $out = $pick($m);
        if (array_filter($out, fn ($v) => $v !== null) === [] && is_array($m['day'] ?? null) && $m['day'] !== []) {
            // only per-day reads: the latest day stands for "now"
            $days = $m['day'];
            ksort($days, SORT_NUMERIC);
            $out = $pick((array) end($days));
        }

        return array_filter($out, fn ($v) => $v !== null) === [] ? null : $out;
    }

    /** The numbers read $day days after the share went out (metrics.day[$day]), or null. */
    private function dayRead($metrics, int $day): ?array
    {
        $r = is_array($metrics) ? ($metrics['day'][$day] ?? $metrics['day'][(string) $day] ?? null) : null;
        if (! is_array($r)) {
            return null;
        }

        return [
            'reactions' => isset($r['reactions']) ? (int) $r['reactions'] : null,
            'comments' => isset($r['comments']) ? (int) $r['comments'] : null,
            'shares' => isset($r['shares']) ? (int) $r['shares'] : null,
            'views' => isset($r['views']) ? (int) $r['views'] : null,
        ];
    }

    /**
     * The company's colours for the page: its theme's main colour and accent,
     * the ink that reads on the main colour, and a deeper / brighter version
     * for lines on a light / dark page (John Tugare's yellow is too pale for
     * a line on white, a navy too dark on the dark layer).
     */
    private function colors(StudioBrand $b): array
    {
        $c = (array) optional($b->theme)->colors;
        $hex = fn ($v) => is_string($v) && preg_match('/^#[0-9a-f]{6}$/i', $v) ? strtolower($v) : null;
        $primary = $hex($c['primary'] ?? null) ?? '#556ee6';
        $accent = $hex($c['accent'] ?? null) ?? $primary;

        return [
            'color' => $primary,
            'accent' => $accent,
            'ink' => $b->tileColors()['ink'],
            'deep' => $this->toward($primary, '#000000', fn ($l) => $l <= 0.2),
            'bright' => $this->toward($primary, '#ffffff', fn ($l) => $l >= 0.18),
            'icon' => $b->iconUrl(),
            'initials' => $b->initials(),
        ];
    }

    /** Mix $hex toward $to in 10% steps until $ok(luminance) holds. */
    private function toward(string $hex, string $to, callable $ok): string
    {
        $rgb = fn ($h) => array_map('hexdec', str_split(substr($h, 1), 2));
        [$r, $g, $b] = $rgb($hex);
        [$tr, $tg, $tb] = $rgb($to);
        for ($i = 0; $i <= 10; $i++) {
            $f = $i / 10;
            $mix = [round($r + ($tr - $r) * $f), round($g + ($tg - $g) * $f), round($b + ($tb - $b) * $f)];
            if ($ok($this->luminance($mix)) || $i === 10) {
                return sprintf('#%02x%02x%02x', ...$mix);
            }
        }

        return $hex;
    }

    private function luminance(array $rgb): float
    {
        $lin = function ($c) {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $lin($rgb[0]) + 0.7152 * $lin($rgb[1]) + 0.0722 * $lin($rgb[2]);
    }
}
