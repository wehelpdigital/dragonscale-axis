<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProject;
use App\Models\StudioShareSetting;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioBestTime;
use App\Services\Studio\StudioCalendar;
use App\Services\Studio\StudioColors;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioGroupFinder;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioLinkPreview;
use App\Services\Studio\StudioPriority;
use App\Services\Studio\StudioPublisher;
use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioVoice;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * One place to schedule to every connected account of every company
 * (anee.io, John Tugare, Dragon Scale Games, Friday Tech Tambayan), each
 * platform with its own caption, options and (since 2026-12-14) its own
 * finished files. studio:run publishes them.
 *
 * 2026-12-14 (the user: "do not lock per company ... first step is to select
 * which platforms it will be posted ... then where it will be shared ... finalize
 * the images first for each platform"): the composer picks accounts across
 * companies. Saving makes ONE studio_posts row per company involved, all with
 * the same groupKey; a post may be words only (no file), one video, or several
 * photos (mediaIds, mediaId = the first); each target may carry its own files
 * (mediaIds), its own time and the best-time engine's reason (autoTime).
 * 2026-12-17: "Priority" (when=priority): each account's post takes its nearest AI
 * time and the AI-picked posts after it move back (StudioPriority).
 * 2026-12-18: a link post (`link`: its address; the preview is read here, StudioLinkPreview)
 * has no files and shows the link's card on each platform; `custom` (the admin wrote it)
 * keeps its captions for the AI writer to learn from (StudioVoice).
 * 2026-12-24 (the user: "allow combination of image and video when creating a post"): a post's
 * files may be photos and videos together. A platform that takes them together (config
 * studio.platforms.*.mixed: Instagram's carousel, the Facebook profile) posts them as one post;
 * any other gets its own files of them (the composer's step 4 picks: photos, or one video),
 * and check() says so when it would get both.
 */
class StudioSchedulerController extends StudioBaseController
{
    /** The options a target may carry, per platform, and their allowed values (null = free text / bool). */
    public const OPTIONS = [
        // shareProfile / shareGroups (2026-12-14): where a company Page post is shared after it goes out
        // (StudioProfileShares / StudioGroupShares honour them; missing = the settings decide, as before)
        // profileWords / profileCaption / profileNote (2026-12-24, the user: "add an option to specify the caption as well to my profile"):
        // the words of the share to the profile: the AI's (with an optional note), the post's own caption, or the admin's own
        'facebook' => ['as' => ['reel', 'video'], 'title' => null, 'shareProfile' => 'bool', 'shareGroups' => 'groups',
            'profileWords' => ['ai', 'post', 'mine'], 'profileCaption' => null, 'profileNote' => null],
        'instagram' => ['shareToFeed' => 'bool'],
        'youtube' => ['title' => null, 'privacy' => ['public', 'unlisted', 'private'], 'madeForKids' => 'bool', 'aiGenerated' => 'bool', 'categoryId' => null],
        'tiktok' => ['mode' => ['direct', 'inbox'], 'privacy' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'],
            'disableComment' => 'bool', 'disableDuet' => 'bool', 'disableStitch' => 'bool', 'aiGenerated' => 'bool', 'consent' => 'bool'],
        'linkedin' => ['title' => null],
        'x' => [],
        // 2026-12-09
        'fbprofile' => [],
        'fbgroup' => [], // 2027-01-02
        'linkedin_page' => ['title' => null],
        'pinterest' => ['title' => null, 'link' => null, 'alt' => null],
        'reddit' => ['title' => null],
    ];

    /**
     * The shapes a platform's photos can be finished in (keys of config studio.design_sizes),
     * the first being the one it takes best. The composer's "Finish for each platform" step
     * draws each photo in the shape picked and saves it as that platform's own file.
     */
    public const SHAPES = [
        'facebook' => ['ig_portrait', 'ig_square', 'link', 'story'],
        'fbprofile' => ['ig_portrait', 'ig_square', 'link'],
        'fbgroup' => ['ig_portrait', 'ig_square', 'link'],
        'instagram' => ['ig_portrait', 'ig_square', 'link'],
        'linkedin' => ['li_square', 'ig_portrait', 'link'],
        'linkedin_page' => ['li_square', 'ig_portrait', 'link'],
        'pinterest' => ['pin', 'ig_portrait', 'ig_square'],
        'reddit' => ['ig_portrait', 'ig_square', 'link'],
        'x' => ['x', 'ig_square'],
    ];

    /** The most files one post may have (the most any platform takes in one post). */
    public const MAX_FILES = 20;

    /** A Best-time pick the composer showed is picked again when it is saved less than this far ahead (2026-12-18). */
    public const AUTO_LEAD_MINUTES = 10;

    /** The longest a free-text option may be (others: 150). */
    private const OPTION_MAX = ['title' => 300, 'link' => 500, 'alt' => 500, 'profileCaption' => 2000, 'profileNote' => 500];

    /** Instagram takes videos of up to this (as MetaPlatform / InstagramLoginPlatform check). */
    public const INSTAGRAM_MAX_VIDEO_BYTES = 300 * 1024 * 1024;

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $uid = $this->uid();
        // (2026-12-31) the LinkedIn profile on each company is the signed-in admin's own (StudioAccount::usableBy)
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->with(['accounts' => fn ($q) => $q->usableBy($uid), 'theme'])->get();
        $media = StudioMedia::active()->forUser($uid)->where('status', 'ready')->whereIn('kind', ['video', 'image'])
            ->orderByRaw("case when source = 'export' then 0 else 1 end")->orderByDesc('id')->limit(120)->get();
        // ?media= opens the composer with that file; ?media=1,2,3 with several photos (2026-12-14)
        $pre = collect(explode(',', (string) $request->query('media', '')))->map(fn ($id) => $this->ownMedia(trim($id)))
            ->filter(fn ($m) => $m && $m->status === 'ready' && in_array($m->kind, ['video', 'image'], true))->unique('id')->values();
        foreach ($pre->reverse() as $m) {
            if (! $media->contains('id', $m->id)) {
                $media->prepend($m);
            }
        }
        // Designs and videos made in the Studio that have no exported file yet: only a
        // file can be posted, so the picker offers to export them and come back.
        $ready = StudioMedia::active()->forUser($uid)->where('status', 'ready')->select('id');
        $unexported = StudioProject::active()->forUser($uid)
            ->where(fn ($q) => $q->whereNull('lastExportId')->orWhereNotIn('lastExportId', $ready))
            ->orderByDesc('updated_at')->limit(40)->get()
            ->map(fn (StudioProject $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'design' => $p->isDesign(),
                'thumb' => $p->thumbUrl(),
                'size' => $p->width . '×' . $p->height,
                'brandId' => $p->brandId,
                'url' => $p->openUrl() . '&export=' . ($p->isDesign() ? 'jpg' : 'video') . '&schedule=1',
            ])->values();
        // 2026-12-16 (the user: "the scheduler module looks too cluttered"): the calendar shows every
        // post; the page lists only the posts that wait for the admin (failed, partly published), in the
        // toolbar's "need you" menu, newest first. Drafts have their own page since 2026-12-18 (Studio > Drafts).
        $list = StudioPost::active()->forUser($uid)->with(['brand', 'media', 'targets.account'])
            ->whereIn('status', ['failed', 'partial'])
            ->orderByRaw('case when scheduledAt is null then 1 else 0 end')->orderByDesc('scheduledAt')->orderByDesc('id')->limit(60)->get();
        // ?draft= opens a draft in the composer (Studio > Drafts' Continue); closing it goes back there
        $preDraft = $request->filled('draft') ? StudioPost::active()->forUser($uid)->where('id', (int) $request->query('draft'))->value('id') : null;
        $thumbs = $this->listThumbs($list);
        $groupNames = $this->groupNames($list);

        return view('studio.scheduler', [
            'brands' => $brands,
            'media' => $media,
            'unexported' => $unexported,
            'posts' => $list,
            'thumbs' => $thumbs,
            'groupNames' => $groupNames,
            'preMedia' => $pre->first(),
            'preMediaIds' => $pre->pluck('id')->values()->all(),
            'preBrand' => $request->filled('brand') ? (int) $request->query('brand') : null,
            // ?post= opens that post (the Exports page links each post it lists)
            'prePost' => $request->filled('post') ? StudioPost::active()->forUser($uid)->where('id', (int) $request->query('post'))->value('id') : null,
            'preDraft' => $preDraft,
            // ?new=1 opens an empty composer (Studio > Drafts' New post)
            'preNew' => $request->boolean('new'),
            // ?show=failed (2026-12-18, from Flows): the failed posts shown, and their list open
            'preFailed' => $request->query('show') === 'failed',
            'draftsCount' => StudioDraftsController::count($uid),
            // ?library= opens the composer with a Post library post's files and captions (handed over by its page)
            'preLibrary' => $request->filled('library') ? (int) $request->query('library') : null,
            'platforms' => StudioPlatforms::offered() + ['x' => config('studio.platforms.x')], // X only to draw old posts
            // 2026-12-15: the calendar's colours by platform and by company (Studio's one map)
            'colors' => StudioColors::forPage($brands),
            'routes' => $this->routes() + [
                'data' => route('studio-scheduler.data'),
                'show' => route('studio-scheduler.show'),
                'saveUrl' => route('studio-scheduler.save'),
                'action' => route('studio-scheduler.action'),
                'tiktok' => route('studio-scheduler.tiktok'),
                'bestTime' => route('studio-scheduler.best-time'),
                'linkPreview' => route('studio-scheduler.link'),
                'drafts' => route('studio-drafts.index'),
                'writing' => route('studio-writing.index'),
                'analytics' => route('studio-analytics.index'),
                'design' => route('studio-design.index'),
                'groups' => route('studio-groups.index'),
                'flows' => route('studio-flows.index'),
                'postsItem' => route('studio-posts.item'),
                'postsAction' => route('studio-posts.action'),
            ],
            'textAi' => StudioText::available(),
            'shares' => $this->shareInfo($brands),
            'shapes' => self::SHAPES,
            'sizes' => config('studio.design_sizes'),
            // the photos made in the Post designer (their project is a design): "Open in Post designer at this size"
            'designs' => StudioProject::active()->forUser($uid)->where('kind', 'design')
                ->whereIn('id', $media->pluck('projectId')->filter()->unique()->values())->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            // a Facebook profile posts the Facebook file of a Post library post, a LinkedIn Page the LinkedIn one
            'fileFor' => (array) config('studio.library.file_for', []),
            // shares to the profile or groups waiting for the admin: handled in Flows
            'waitingShares' => \App\Services\Studio\StudioBadges::counts()['review'] + StudioGroupShares::reviewCount($uid),
            // Facebook profile / Reddit accounts need the Sharer extension running (2026-12-09)
            'extensionNotes' => $this->extensionNotes($uid),
        ]);
    }

    /**
     * The Sharer extension's notes for the platforms that post through it (Facebook profile, Reddit).
     * 2026-12-16: the "set it up first" note says the same for each platform but its name, so it
     * comes once, naming them all ("Posts to your Facebook profile and Reddit go out ...").
     */
    private function extensionNotes(int $uid): array
    {
        // (TikTok only for accounts added through the extension, 2026-12-26: TikTok's API accounts need no extension)
        $notes = collect(StudioExtensionPosts::PLATFORMS)
            ->filter(fn ($p) => StudioAccount::active()->where('platform', $p)->get()->contains(fn ($a) => StudioPlatforms::viaExtensionAccount($a)))
            ->mapWithKeys(fn ($p) => [$p => StudioExtensionPosts::extensionNote($uid, $p)])->filter();
        $setup = $notes->filter(fn ($n) => str_starts_with($n, 'Posts to '));
        if ($setup->count() > 1) {
            $names = $setup->keys()->map(fn ($p) => ['fbprofile' => 'your Facebook profile', 'tiktok' => 'TikTok', 'fbgroup' => 'Facebook groups'][$p] ?? 'Reddit')->implode(' and ');
            $one = preg_replace('/^Posts to .+? go out /', 'Posts to ' . $names . ' go out ', (string) $setup->first());
            $notes = $notes->reject(fn ($n) => str_starts_with($n, 'Posts to '))->prepend($one, 'setup');
        }

        return $notes->unique()->values()->all();
    }

    /**
     * What step 2 of the composer ("Where it gets shared") needs: whether the Sharer
     * extension is set up, which companies share to the profile by default, the group
     * rules, and each company's joined Facebook groups.
     */
    private function shareInfo(Collection $brands): array
    {
        $s = StudioShareSetting::active()->forUser($this->uid())->first();
        $groups = [];
        if (StudioGroupShares::installed()) {
            $rows = StudioFbGroup::active()->forUser($this->uid())->where('status', 'active')->where('membership', 'member')
                ->when(StudioGroupFinder::installed(), fn ($q) => $q->where(fn ($q) => $q->whereNull('joinStatus')->orWhere('joinStatus', '!=', 'unjoinable')))
                ->orderBy('sortOrder')->orderBy('name')->get();
            foreach ($rows as $g) {
                $groups[$g->brandId][] = [
                    'id' => $g->id,
                    'name' => (string) $g->name,
                    'members' => $g->memberCount,
                    'approval' => (bool) $g->needsApproval,
                    'last' => optional($g->lastSharedAt)->format('M j'),
                ];
            }
        }
        $c = $s && StudioGroupShares::installed() ? StudioGroupShares::live($s) : null;
        // 2026-12-16: while a group campaign is on, the regular group sharing is off
        $camp = $c && $c['campaignId'] ? StudioGroupCampaign::find($c['campaignId']) : null;

        return [
            'set' => (bool) ($s && $s->paired()),
            'online' => (bool) ($s && $s->agentOnline()),
            'profileOn' => (bool) ($s && $s->enabled),
            // the companies whose Page posts are shared to the profile when nothing is chosen
            'profileBrands' => $brands->filter(fn ($b) => $s && $s->sharesBrand($b->id))->pluck('id')->values()->all(),
            'delay' => $s ? [(int) $s->delayMin, (int) $s->delayMax] : [20, 90],
            'hours' => $s ? [(string) ($s->dayStart ?: '08:00'), (string) ($s->dayEnd ?: '21:00')] : ['08:00', '21:00'],
            'groupsOn' => $c ? $c['regular'] : false,
            'groupsSwitch' => $c ? (bool) StudioGroupShares::cfg($s)['enabled'] : false,
            'campaign' => $camp ? ['name' => $camp->name, 'status' => $camp->status, 'url' => route('studio-group-campaign.index')] : null,
            'groupsDaily' => $c ? $c['dailyMax'] : 3,
            'groupsGap' => $c ? $c['gapDays'] : 7,
            'groups' => (object) $groups,
            'me' => (string) (Auth::user()->name ?? ''),
        ];
    }

    /** Each listed post's first file (its own, else the first platform's): the list's thumbnail. */
    protected function listThumbs(Collection $posts): array
    {
        $ids = [];
        foreach ($posts as $p) {
            $first = $p->mediaIdList()[0] ?? null;
            if (! $first) {
                foreach ($p->targets as $t) {
                    $own = array_values(array_filter(array_map('intval', (array) $t->mediaIds)));
                    if ($own) {
                        $first = $own[0];
                        break;
                    }
                }
            }
            $ids[$p->id] = $first;
        }
        $media = StudioMedia::whereIn('id', array_filter($ids))->get()->keyBy('id');
        $out = [];
        foreach ($posts as $p) {
            $m = $ids[$p->id] ? $media->get($ids[$p->id]) : null;
            $files = count($p->mediaIdList());
            $link = $m ? null : $p->linkData();
            $out[$p->id] = [
                'thumb' => $m ? $m->thumbUrl() : ($link['image'] ?? null),
                'kind' => $m ? $m->kind : ($link ? 'link' : 'text'),
                'more' => max(0, $files - 1),
            ];
        }

        return $out;
    }

    /** groupKey → the company names of its active posts (a post made together for several companies). */
    private function groupNames(Collection $posts): array
    {
        $keys = $posts->pluck('groupKey')->filter()->unique()->values();
        if ($keys->isEmpty()) {
            return [];
        }
        $out = [];
        foreach (StudioPost::active()->forUser($this->uid())->with('brand')->whereIn('groupKey', $keys)->get() as $p) {
            $out[$p->groupKey][$p->id] = $p->brand ? $p->brand->name : 'a company';
        }

        return array_filter($out, fn ($names) => count($names) > 1);
    }

    /**
     * FullCalendar's feed: ?start=&end=&brand= → {events, days} (2026-12-15).
     * One event per place a post goes (each account at its own time, the
     * Facebook group shares of a post per day, its profile share), each with
     * its place, company and state; and each day's state (done / attention /
     * open) with its counts, for what is asked (StudioCalendar).
     */
    public function data(Request $request)
    {
        $start = $this->date($request->query('start')) ?: now('Asia/Manila')->startOfMonth()->subWeek();
        $end = $this->date($request->query('end')) ?: now('Asia/Manila')->endOfMonth()->addWeek();
        if ($end->lte($start) || $start->diffInDays($end) > 120) {
            return $this->fail('Pick a shorter stretch of days (at most 120).');
        }
        try {
            $events = StudioCalendar::items($this->uid(), $start, $end, $request->filled('brand') ? (int) $request->query('brand') : null);
        } catch (\Throwable $e) {
            report($e);

            return $this->fail(StudioErrors::say($e, 'The calendar could not be read (the error is in the server log). Try again.'), 500);
        }

        return $this->ok(['events' => $events, 'days' => (object) StudioCalendar::days($events)]);
    }

    /**
     * ?id= — a post and its targets, for its window; with &group=1 every
     * post made with it (one per company), for the composer to edit them all.
     */
    public function show(Request $request)
    {
        $post = StudioPost::active()->forUser($this->uid())->with(['targets.account', 'media', 'brand'])->find((int) $request->query('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $group = $post->groupKey
            ? StudioPost::active()->forUser($this->uid())->with(['targets.account', 'media', 'brand'])->where('groupKey', $post->groupKey)->orderBy('id')->get()
            : collect([$post]);
        if ($request->boolean('group')) {
            return $this->ok(['groupKey' => $post->groupKey, 'posts' => $group->map(fn ($p) => $this->detail($p, $group))->values()]);
        }

        return $this->ok($this->detail($post, $group));
    }

    private function detail(StudioPost $post, Collection $group): array
    {
        $ids = $post->mediaIdList();
        foreach ($post->targets as $t) {
            $ids = array_merge($ids, array_map('intval', (array) $t->mediaIds));
        }
        $files = StudioMedia::whereIn('id', array_unique($ids))->where('usersId', $this->uid())->get()->keyBy('id');
        $lib = fn (array $list) => array_values(array_filter(array_map(fn ($id) => ($m = $files->get($id)) ? $m->toLibrary() : null, $list)));
        $postFiles = $lib($post->mediaIdList());
        // the files picked for the whole post (none: words only, or every platform has its own;
        // then mediaId is only the first platform's file, kept for thumbnails)
        $allOwn = $post->targets->isNotEmpty() && $post->targets->every(fn ($t) => ! empty($t->mediaIds));
        $postLevel = is_array($post->mediaIds) && $post->mediaIds ? array_values(array_map('intval', $post->mediaIds))
            : ($post->mediaId && ! $allOwn ? [(int) $post->mediaId] : []);

        return [
            'id' => $post->id,
            'brandId' => $post->brandId,
            'brand' => $post->brand ? $post->brand->name : '',
            'groupKey' => $post->groupKey,
            'group' => $group->filter(fn ($p) => $p->id !== $post->id)->map(fn ($p) => ['id' => $p->id, 'brandId' => $p->brandId, 'brand' => $p->brand ? $p->brand->name : '', 'status' => $p->status])->values(),
            'mediaId' => $post->mediaId,
            'mediaIds' => $post->mediaIdList(),
            'files' => $postFiles,
            'postMediaIds' => $postLevel,
            'postFiles' => $lib($postLevel),
            'media' => $postFiles[0] ?? ($post->media ? $post->media->toLibrary() : null),
            'title' => $post->title,
            'caption' => $post->caption,
            'link' => $post->linkData(), // 2026-12-18: a link post's link and preview
            'custom' => (bool) $post->custom, // 2026-12-18: the admin wrote it (the AI writer learns from it)
            'series' => $this->seriesInfo($post), // 2026-12-26: reels in parts
            'status' => $post->status,
            'editable' => in_array($post->status, ['draft', 'scheduled', 'failed', 'canceled'], true),
            'autoTime' => (bool) $post->autoTime,
            'autoDay' => (bool) $post->autoDay,
            'priority' => (bool) $post->priority,
            'scheduledAt' => optional($post->scheduledAt)->format('Y-m-d\TH:i'),
            'targets' => $post->targets->map(fn (StudioPostTarget $t) => [
                'id' => $t->id,
                'accountId' => $t->accountId,
                'brandId' => $post->brandId,
                'platform' => $t->platform,
                'account' => $t->account ? $t->account->displayName() : '(account removed)',
                'status' => $t->status,
                'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? $t->status,
                'caption' => $t->caption,
                'options' => (array) $t->options,
                'mediaIds' => array_values(array_map('intval', (array) $t->mediaIds)),
                'files' => $lib(array_values(array_map('intval', (array) $t->mediaIds))),
                'scheduledAt' => optional($t->scheduledAt)->format('Y-m-d\TH:i'),
                'when' => optional($t->scheduledAt)->format('D, M j, g:i A'),
                'autoTime' => (bool) $t->autoTime,
                'priority' => (bool) $t->priority,
                'timeReason' => $t->timeReason,
                'externalUrl' => $t->externalUrl,
                'lastError' => $t->lastError,
                'ext' => $t->account ? StudioPlatforms::viaExtensionAccount($t->account) : StudioPlatforms::viaExtension((string) $t->platform), // posted by the Sharer extension
                'publishedAt' => optional($t->publishedAt)->format('M j, g:i A'),
                'shrink' => $this->shrinkInfo($t, $t->mediaIds ? array_values(array_map('intval', (array) $t->mediaIds)) : $post->mediaIdList(), $files),
            ])->values(),
        ];
    }

    /**
     * Reels in parts (2026-12-26): {part, of, every, label, place, gap, parts: [{id, part, status, when}]} for a
     * part of a series; {parts: true, every, label, place, gap} for a draft still to split; null for any other post.
     */
    private function seriesInfo(StudioPost $post): ?array
    {
        if ($d = $post->partsDraft()) {
            return ['parts' => true] + $d + ['gap' => self::gapWords($d['every'])];
        }
        $s = $post->seriesPart();
        if (! $s) {
            return null;
        }
        $parts = StudioPost::active()->forUser($this->uid())->whereNotNull('series')->where('series->key', $s['key'])
            ->orderBy('scheduledAt')->orderBy('id')->get()
            ->map(fn ($p) => ['id' => $p->id, 'part' => (int) ($p->seriesPart()['part'] ?? 0), 'brand' => $p->brand?->name ?: '', 'status' => $p->status,
                'statusLabel' => StudioPost::STATUSES[$p->status][0] ?? $p->status, 'when' => optional($p->scheduledAt)->format('D, M j, g:i A')])
            ->sortBy('part')->values();

        return ['part' => $s['part'], 'of' => $s['of'], 'every' => $s['every'], 'label' => $s['label'], 'place' => $s['place'],
            'gap' => $s['every'] ? self::gapWords($s['every']) : null, 'parts' => $parts];
    }

    /**
     * A failed platform whose one video is bigger than the platform takes (2026-12-17): what the
     * post window needs to make a smaller copy in the browser and post that ("Optimize video").
     */
    private function shrinkInfo(StudioPostTarget $t, array $list, Collection $files): ?array
    {
        $limit = self::videoLimit($t->platform);
        $m = count($list) === 1 ? $files->get($list[0]) : null;
        if ($t->status !== 'failed' || ! $limit || ! $m || $m->kind !== 'video' || $m->status !== 'ready' || (int) $m->sizeBytes <= $limit) {
            return null;
        }
        $meta = (array) $m->meta;

        return [
            'mediaId' => $m->id,
            'url' => $m->fileUrl(),
            'name' => $m->name,
            'size' => (int) $m->sizeBytes,
            'maxBytes' => $limit,
            'duration' => $m->durationSeconds(),
            'projectId' => $m->projectId,
            'credits' => array_values(array_filter((array) ($meta['attributions'] ?? []), 'is_string')),
            'coverMs' => $meta['coverMs'] ?? null,
        ];
    }

    /** The biggest video a platform takes, where a video from here can be over it (null: no such limit). */
    public static function videoLimit(string $platform): ?int
    {
        return match ($platform) {
            'fbprofile', 'fbgroup' => StudioExtensionPosts::$maxVideoBytes,
            'instagram' => self::INSTAGRAM_MAX_VIDEO_BYTES,
            default => null,
        };
    }

    /**
     * "Optimize video" (2026-12-17): the browser made a smaller copy of a video that $target refused
     * as too big. The copy goes on $target, and on any other failed platform of the post that refused
     * the same video for its size and takes the copy; then they post again.
     */
    private function useSmaller(StudioPost $post, StudioPostTarget $target, int $mediaId)
    {
        if ($target->status !== 'failed') {
            return $this->fail('Only a failed platform can be tried again.');
        }
        $from = $target->mediaIdList();
        $limit = self::videoLimit($target->platform);
        if (count($from) !== 1 || ! $limit) {
            return $this->fail('This platform has no single video to make smaller.');
        }
        $small = StudioMedia::active()->forUser($this->uid())->find($mediaId);
        $size = $small && $small->path ? StudioStorage::size((string) $small->path) : 0;
        if (! $small || $small->kind !== 'video' || $small->status !== 'ready' || $size <= 0) {
            return $this->fail('The smaller video was not found. Press Optimize video again.');
        }
        $label = fn (StudioPostTarget $t) => $t->account?->platformInfo()['label'] ?? $t->platform;
        if ($size > $limit) {
            return $this->fail('The smaller video is still ' . round($size / 1048576) . ' MB; ' . $label($target) . ' takes up to ' . round($limit / 1048576) . ' MB. Trim it in the editor and post that.');
        }
        $original = StudioMedia::forUser($this->uid())->find((int) $from[0]);
        $done = [];
        foreach ($post->targets()->where('status', 'failed')->get() as $t) {
            $max = self::videoLimit($t->platform);
            $same = $t->id === $target->id
                || ($max && $original && $t->mediaIdList() === [(int) $original->id] && (int) $original->sizeBytes > $max && $size <= $max);
            if (! $same) {
                continue;
            }
            $t->forceFill(['mediaIds' => [(int) $small->id]])->save();
            if (StudioPublisher::retry($t)) {
                $done[] = $label($t);
            }
        }
        $small->forceFill(['meta' => array_merge((array) $small->meta, ['shrunkFrom' => (int) $from[0]])])->save();
        if ($done === []) {
            return $this->fail('It is no longer waiting to be tried again.');
        }
        $post->forceFill(['status' => 'publishing'])->save();
        $this->publishSoon();

        return $this->ok(['mediaId' => $small->id], 'Posting the smaller video (' . $small->humanSize() . ') to ' . implode(' and ', array_unique($done)) . ' again.');
    }

    /**
     * Two shapes:
     *  - the composer's (2026-12-14, `group: true`): {groupKey?, brandId? (a draft with no account),
     *    mediaIds: [] (none = words only), title?, caption, when: now|later|auto|autoday|priority|draft, scheduledAt?,
     *    targets: [{accountId, caption?, options?, mediaIds?: [] (its own files), scheduledAt?, timeReason?}]}
     *    → one post per company of the accounts, sharing a groupKey (auto = the soonest best time,
     *    autoday = the best day of the coming week and its best hour, 2026-12-16; priority = each account's
     *    nearest AI time, the AI-picked posts after it moved back, 2026-12-17: the times are always worked
     *    out here, and a priority time an edited post already has is kept);
     *  - the older one-company one: {id?, brandId, mediaId, title?, caption, when, scheduledAt, targets}.
     * 2026-12-18: link?: {url} (a link post: no files; the preview is read again here) and custom?: bool.
     */
    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'group' => 'nullable|boolean',
            'groupKey' => 'nullable|string|max:36',
            'brandId' => 'nullable|integer',
            'mediaId' => 'nullable|integer',
            'mediaIds' => 'nullable|array|max:' . self::MAX_FILES,
            'mediaIds.*' => 'integer',
            'title' => 'nullable|string|max:150',
            'caption' => 'nullable|string|max:65000',
            'when' => 'required|in:now,later,draft,auto,autoday,priority',
            'scheduledAt' => 'required_if:when,later|nullable|date',
            'targets' => 'required_unless:when,draft|array',
            'targets.*.accountId' => 'required|integer',
            'targets.*.caption' => 'nullable|string|max:65000',
            'targets.*.options' => 'nullable|array',
            'targets.*.mediaIds' => 'nullable|array|max:' . self::MAX_FILES,
            'targets.*.mediaIds.*' => 'integer',
            'targets.*.scheduledAt' => 'nullable|date',
            'targets.*.timeReason' => 'nullable|string|max:255',
            'link' => 'nullable|array',
            'link.url' => 'nullable|string|max:2000',
            'custom' => 'nullable|boolean',
            // 2026-12-26: reels in parts: {every (minutes), label, place}: each video its own post, "Part 1", "Part 2"...
            'parts' => 'nullable|array',
            'parts.every' => 'nullable|integer|in:' . implode(',', StudioPost::PART_EVERY),
            'parts.label' => 'nullable|in:' . implode(',', array_keys(StudioPost::PART_LABELS)),
            'parts.place' => 'nullable|in:end,start',
        ], [
            'scheduledAt.required_if' => 'Pick the date and time to post.',
            'targets.required_unless' => 'Tick at least one account to post to.',
            'mediaIds.max' => 'A post can have ' . self::MAX_FILES . ' files at most.',
            'targets.*.mediaIds.max' => 'A post can have ' . self::MAX_FILES . ' files at most.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $composer = $request->boolean('group');
        if ($composer && is_array($request->input('parts'))) {
            return $this->saveParts($request);
        }
        if (! $composer) {
            // the older shape: one company, one file
            if (! $request->filled('brandId')) {
                return $this->fail('Pick the company this post is for.');
            }
            if (! $request->filled('mediaId') && ! is_array($request->input('mediaIds'))) {
                return $this->fail('Pick the video or photo to post.');
            }
        }
        $when = (string) $request->input('when');
        // "Best day & time" is a Best-time post whose day the AI picks too
        $autoDay = $when === 'autoday';
        // "Priority" is a Best-time post that takes the nearest AI time and moves the AI-picked ones after it
        $priority = $when === 'priority';
        if ($autoDay || $priority) {
            $when = 'auto';
        }
        if ($when === 'auto' && ! $composer) {
            $autoDay = false;
            $priority = false;
            $when = 'later';
        }
        $onlyBrand = ! $composer ? StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId')) : null;
        if (! $composer && ! $onlyBrand) {
            return $this->fail('That company was not found.', 404);
        }

        // the post's files, in order
        $ids = is_array($request->input('mediaIds')) ? (array) $request->input('mediaIds') : ($request->filled('mediaId') ? [$request->input('mediaId')] : []);
        [$files, $why] = $this->files($ids);
        if ($why) {
            return $this->fail($why);
        }

        // 2026-12-18: a link post: no files; each platform shows the link's preview card
        $link = null;
        if ($composer && trim((string) $request->input('link.url')) !== '') {
            $ownFiles = collect((array) $request->input('targets', []))->contains(fn ($t) => is_array($t) && ! empty($t['mediaIds']));
            if ($files->isNotEmpty() || $ownFiles) {
                return $this->fail('A link post has no photos or video: the link\'s preview is its picture. Take the files off, or take the link off.');
            }
            try {
                $link = StudioLinkPreview::forSave((array) $request->input('link'));
            } catch (\RuntimeException $e) {
                return $this->fail($e->getMessage());
            }
        }

        // the posts being edited: one (older shape) or every post of the group
        $editing = collect();
        if (! $composer && $request->filled('id')) {
            $post = StudioPost::active()->forUser($this->uid())->find((int) $request->input('id'));
            if (! $post) {
                return $this->fail('Post not found.', 404);
            }
            $editing = collect([$post]);
        } elseif ($composer && $request->filled('groupKey')) {
            $editing = StudioPost::active()->forUser($this->uid())->where('groupKey', (string) $request->input('groupKey'))->get();
            if ($editing->isEmpty()) {
                return $this->fail('Those posts were not found. They may have been deleted.', 404);
            }
        } elseif ($composer && $request->filled('id')) {
            $post = StudioPost::active()->forUser($this->uid())->find((int) $request->input('id'));
            if (! $post) {
                return $this->fail('Post not found.', 404);
            }
            $editing = collect([$post]);
        }
        $locked = $editing->filter(fn ($p) => in_array($p->status, ['publishing', 'published', 'partial'], true));
        if (! $composer && $locked->isNotEmpty()) {
            return $this->fail('This post has started going out; it cannot be changed any more.');
        }

        // Priority: the edited posts' old platforms are left out of the plans, and a priority
        // time they already have is kept (saving again never pushes the others back twice)
        $plans = [];
        $planUsed = [];
        [$prioIgnore, $prioKept] = $priority ? StudioPriority::editing($editing->reject(fn ($p) => $locked->contains('id', $p->id))) : [[], []];
        $prioNeed = [];
        if ($priority) {
            foreach ((array) $request->input('targets', []) as $t) {
                $id = (int) ($t['accountId'] ?? 0);
                $prioNeed[$id] = ($prioNeed[$id] ?? 0) + 1;
            }
            foreach ($prioNeed as $id => $n) {
                $prioNeed[$id] = max(0, $n - count($prioKept[$id] ?? []));
            }
        }

        $at = null;
        if ($when === 'later') {
            $at = Carbon::parse((string) $request->input('scheduledAt'), 'Asia/Manila');
            if ($at->lt(now('Asia/Manila')->subMinutes(2))) {
                return $this->fail('That time has already passed. Pick a time ahead, or "Post now".');
            }
        } elseif ($when === 'now') {
            $at = now('Asia/Manila');
        }

        $caption = trim((string) $request->input('caption'));
        $title = trim((string) $request->input('title'));
        $targets = [];
        $errors = [];
        $engine = null;
        // Best time / Best day: the edited posts' waiting platforms are left out of the checks, and
        // the times given here are kept apart on one place (an account ticked twice, the LinkedIn profile of two companies)
        $editTargets = $when === 'auto' && ! $priority
            ? StudioPostTarget::whereIn('postId', $editing->reject(fn ($p) => $locked->contains('id', $p->id))->pluck('id'))->where('status', '!=', 'published')->pluck('id')->map(fn ($v) => (int) $v)->all()
            : [];
        $reserved = [];
        foreach ((array) $request->input('targets', []) as $ti => $t) {
            $account = StudioAccount::active()->with('brand')->where('id', (int) ($t['accountId'] ?? 0))
                ->when($onlyBrand, fn ($q) => $q->where('brandId', $onlyBrand->id))->first();
            $brand = $account ? ($onlyBrand ?: $account->brand) : null;
            // (2026-12-31) never another admin's LinkedIn profile: a company's LinkedIn post goes on its maker's own
            if (! $account || ! $brand || $brand->delete_status !== 'active' || ! $brand->visibleTo($this->uid()) || ! $account->usableBy($this->uid())) {
                $errors[] = 'An account picked is not connected to ' . ($onlyBrand ? $onlyBrand->name : 'its company') . ' any more.';
                continue;
            }
            $info = $account->platformInfo();
            $label = $info['label'] . ' (' . ($composer ? $brand->name . ': ' : '') . $account->displayName() . ')';
            if (StudioPlatforms::isOff($account->platform)) {
                $errors[] = $info['label'] . ' is turned off in Studio.';
                continue;
            }
            if (! $brand->usesPlatform($account->platform)) {
                $errors[] = $label . ' is not one of ' . $brand->name . '\'s platforms. Tick it under the company in Studio > Settings first.';
                continue;
            }
            $mine = $editing->firstWhere('brandId', $brand->id);
            if ($mine && $locked->contains('id', $mine->id)) {
                $errors[] = $brand->name . '\'s post has started going out; it cannot be changed. Untick its accounts.';
                continue;
            }

            // its own finished files (2026-12-14), else the post's
            $own = null;
            if (is_array($t['mediaIds'] ?? null) && count($t['mediaIds'])) {
                [$own, $why] = $this->files((array) $t['mediaIds']);
                if ($why) {
                    $errors[] = $label . ': ' . $why;
                    continue;
                }
            }
            $list = $own ?? $files;

            // its time: the one picked, or (Best time) its own
            $time = $at;
            $reason = null;
            if ($priority) {
                if (! empty($prioKept[$account->id])) {
                    [$time, $reason] = array_shift($prioKept[$account->id]);
                } else {
                    try {
                        $plans[$account->id] ??= app(StudioPriority::class)->plan($account, max(1, $prioNeed[$account->id] ?? 1), $prioIgnore);
                        $i = $planUsed[$account->id] = ($planUsed[$account->id] ?? -1) + 1;
                        $ptimes = $plans[$account->id]['times'];
                        $time = $ptimes[$i] ?? end($ptimes);
                        $reason = $plans[$account->id]['reason'];
                    } catch (\Throwable $e) {
                        report($e);
                        $errors[] = $label . ': the priority time could not be worked out. Pick a time yourself.';
                        continue;
                    }
                }
            } elseif ($when === 'auto') {
                // 2026-12-18: the time the composer showed is checked again (it may have gone stale, or
                // another post may have taken it since); in the way, the nearest clear time is picked here
                $place = StudioBestTime::placeKey($account);
                $engine ??= app(StudioBestTime::class);
                $asked = ! empty($t['scheduledAt']) ? $this->date($t['scheduledAt']) : null;
                $why = null;
                if ($asked && $asked->lt(now('Asia/Manila')->addMinutes(self::AUTO_LEAD_MINUTES))) {
                    $why = 'too soon to go out';
                } elseif ($asked) {
                    try {
                        $why = $engine->conflict($account, $asked, $editTargets, $reserved[$place] ?? []);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                if ($asked && ! $why) {
                    $time = $asked;
                    $reason = mb_substr(trim((string) ($t['timeReason'] ?? '')), 0, 255) ?: null;
                } else {
                    try {
                        $see = ['schedule' => true, 'ignore' => $editTargets, 'extra' => $reserved[$place] ?? [],
                            'avoid' => $asked ? [$asked->getTimestamp()] : []];
                        $pick = $autoDay ? $engine->pickDay($account, null, $see) : $engine->pick($account, null, null, $see);
                        $time = Carbon::instance($pick['at'])->timezone('Asia/Manila');
                        $movedFrom = $asked ? 'Moved from ' . $asked->format('D, M j, g:i A') . ' (' . $why . '). ' : '';
                        $reason = mb_substr($movedFrom . (string) ($pick['reason'] ?? ''), 0, 255) ?: null;
                    } catch (\Throwable $e) {
                        report($e);
                        $errors[] = $label . ': the best time could not be worked out. Pick a time yourself.';
                        continue;
                    }
                }
                $reserved[$place][] = $time->getTimestamp();
            } elseif ($when === 'later' && isset($this->fixedTimes[$ti])) {
                // reels in parts (2026-12-26): a part after the first goes out its gap after the first part on this account
                $time = $this->fixedTimes[$ti];
            }

            $ownCaption = trim((string) ($t['caption'] ?? ''));
            $text = $ownCaption !== '' ? $ownCaption : $caption;
            $options = $this->options($account->platform, (array) ($t['options'] ?? []));
            if (array_key_exists('shareGroups', $options) && is_array($options['shareGroups'])) {
                // only the company's own groups the admin's profile has joined
                $options['shareGroups'] = StudioFbGroup::active()->forUser($this->uid())->where('brandId', $brand->id)
                    ->whereIn('id', $options['shareGroups'])->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                if (! $options['shareGroups'] && $when !== 'draft') {
                    $errors[] = $label . ': pick at least one Facebook group to share it in, or let the system pick, or choose no groups.';
                }
            }
            // 2026-12-18: a draft keeps what is there, finished or not; the checks come when it is scheduled
            $problems = $this->check($account, $label, $list, $text, $options, $when, $time, $title, $mine?->id, $link);
            if ($when !== 'draft') {
                $errors = array_merge($errors, $problems);
            }
            $targets[] = ['account' => $account, 'brand' => $brand, 'caption' => $ownCaption !== '' ? $ownCaption : null, 'options' => $options,
                'mediaIds' => $own ? $own->pluck('id')->all() : null, 'at' => $time, 'reason' => $reason];
            $this->timesOut[$ti] = $time;
        }
        if ($errors) {
            return $this->fail(implode(' ', array_unique($errors)));
        }
        if (! $targets && $when !== 'draft') {
            return $this->fail('Tick at least one account to post to.');
        }
        if (! $targets && $files->isEmpty() && ! $link && $caption === '' && $title === '') {
            return $this->fail('Nothing to keep yet: tick where it goes, add a photo, video or link, or write something first.');
        }
        $draftBrand = null;
        if (! $targets) {
            $draftBrand = $onlyBrand ?: StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId')) ?: ($editing->first()?->brand);
            if (! $draftBrand) {
                return $this->fail('Pick at least one account (a draft keeps them for later).');
            }
        }

        // one post per company, in the order the accounts were picked
        $byBrand = [];
        foreach ($targets as $t) {
            $byBrand[$t['brand']->id][] = $t;
        }
        if ($draftBrand) {
            $byBrand[$draftBrand->id] = [];
        }
        $groupKey = $composer ? ($editing->first()?->groupKey ?: (string) Str::uuid()) : $editing->first()?->groupKey;
        $saved = [];
        $failed = null;
        $moved = 0;
        $custom = $request->boolean('custom');
        DB::transaction(function () use ($byBrand, $editing, $locked, $files, $title, $caption, $link, $custom, $when, $autoDay, $priority, $plans, $at, $groupKey, $composer, &$saved, &$failed, &$moved) {
            // Priority: the AI-picked posts after the new ones move back first
            foreach ($plans as $plan) {
                $moved += app(StudioPriority::class)->apply($plan);
            }
            foreach ($byBrand as $brandId => $list) {
                $times = array_values(array_filter(array_map(fn ($t) => $t['at'], $list)));
                usort($times, fn ($a, $b) => $a <=> $b);
                $firstOwn = collect($list)->first(fn ($t) => $t['mediaIds'])['mediaIds'][0] ?? null;
                $allOwn = $list && collect($list)->every(fn ($t) => $t['mediaIds']);
                $fields = [
                    'brandId' => (int) $brandId,
                    // the first file (older code reads mediaId); with no file of its own and every
                    // platform finished, the first platform's (only for thumbnails: each has its own)
                    'mediaId' => $files->first()?->id ?? ($allOwn ? $firstOwn : null),
                    'mediaIds' => $files->count() ? $files->pluck('id')->values()->all() : null,
                    'title' => $title !== '' ? $title : null,
                    'caption' => $caption,
                    'link' => $link,
                    'custom' => $custom,
                    'scheduledAt' => $when === 'draft' ? null : ($times[0] ?? $at),
                    'autoTime' => $when === 'auto',
                    'autoDay' => $when === 'auto' && $autoDay,
                    'priority' => $when === 'auto' && $priority,
                    'status' => $when === 'draft' ? 'draft' : 'scheduled',
                    'groupKey' => $groupKey,
                ];
                $post = $editing->first(fn ($p) => (int) $p->brandId === (int) $brandId && ! $locked->contains('id', $p->id));
                if (! $post && ! $composer) {
                    $post = $editing->first();
                }
                if ($post) {
                    // a part of a series keeps it; a draft kept to split into parts is split by saveParts() (or not any more)
                    $post->update($fields + ['series' => $post->seriesPart() ? $post->series : null]);
                    $post->targets()->whereNotIn('status', ['published'])->update(['delete_status' => 'deleted']);
                } else {
                    $post = StudioPost::create($fields + ['usersId' => $this->uid(), 'delete_status' => 'active']);
                }
                foreach ($list as $t) {
                    StudioPostTarget::create([
                        'postId' => $post->id,
                        'accountId' => $t['account']->id,
                        'platform' => $t['account']->platform,
                        'status' => $when === 'draft' ? 'draft' : 'scheduled',
                        'caption' => $t['caption'],
                        'options' => $t['options'],
                        'mediaIds' => $t['mediaIds'],
                        'scheduledAt' => $when === 'draft' ? null : $t['at'],
                        'autoTime' => $when === 'auto',
                        'priority' => $when === 'auto' && $priority,
                        'timeReason' => $when === 'auto' ? $t['reason'] : null,
                        'delete_status' => 'active',
                    ]);
                }
                $saved[] = $post;
            }
            // a company taken out of the group: its post goes (what already went out stays on the platforms)
            foreach ($editing as $old) {
                if ($locked->contains('id', $old->id) || collect($saved)->contains('id', $old->id)) {
                    continue;
                }
                $this->stopExtensionPosts($old);
                if ($old->targets()->whereIn('status', ['publishing', 'processing'])->exists()) {
                    $failed = ($old->brand?->name ?: 'A company') . '\'s post is going out right now; it was left as it is.';
                    continue;
                }
                $old->targets()->update(['delete_status' => 'deleted']);
                $old->update(['delete_status' => 'deleted']);
            }
        });

        if ($when === 'now') {
            $this->publishSoon();
        }
        // 2026-12-18: a post tagged Custom keeps its captions for the AI writer (untagged: they go)
        $learned = 0;
        foreach ($saved as $p) {
            try {
                $learned += StudioVoice::syncPost($p->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $n = count($saved);
        $companies = $n > 1 ? ' (' . $n . ' companies)' : '';
        $first = collect($targets)->pluck('at')->filter()->sort()->first();
        $message = match ($when) {
            'now' => 'Posting now' . $companies . '. Each platform\'s result shows here in a minute or two.',
            'draft' => 'Saved to Drafts' . $companies . '. Finish it any time in Studio > Drafts.',
            'auto' => $priority
                ? 'Scheduled as a priority post' . $companies . ($first ? ': it goes out ' . $first->format('D, M j, g:i A') : '') . '. '
                    . ($moved ? $moved . ' waiting AI-picked ' . ($moved === 1 ? 'post' : 'posts') . ' moved back to make room.' : 'Nothing else had to move.')
                : 'Scheduled at the best ' . ($autoDay ? 'days and times' : 'times') . ' the AI picked' . $companies . ($first ? ': the first goes out ' . $first->format('D, M j, g:i A') . '.' : '.'),
            default => 'Scheduled for ' . $at->format('D, M j, g:i A') . $companies . '.',
        };
        if ($failed) {
            $message .= ' ' . $failed;
        }
        if ($custom && $learned) {
            $message .= ' Kept in My writing: the AI writer learns from it.';
        } elseif ($custom && StudioVoice::installed()) {
            $message .= ' Tagged Custom, but its words are too short to learn from (' . StudioVoice::MIN_WORDS . ' words at least).';
        }

        return $this->ok([
            'id' => $saved[0]->id,
            'ids' => collect($saved)->pluck('id')->values()->all(),
            // company → its post (the Post library notes which post each of its files went into)
            'posts' => (object) collect($saved)->mapWithKeys(fn ($p) => [$p->brandId => $p->id])->all(),
            'groupKey' => $groupKey,
        ], $message);
    }

    /** Reels in parts: the times a later part's targets take (request target index → time), and the times a save gave its targets. */
    private array $fixedTimes = [];

    private array $timesOut = [];

    /**
     * 2026-12-26 (the user: "if i upload 8 videos, it will auto append part 1 part 2 and so on on the titles
     * and upload all in just one schedule"): reels in parts. The composer's videos become a post each, in
     * order: Part 1 at the time picked (now, a time, Best time, Best day, Priority), each next part `every`
     * minutes after the one before on each account; the captions, the post's title and the titles of the
     * platforms that have one (YouTube, Pinterest, Reddit) get "Part k" ("Part k of N", "k/N"; at the end
     * of their first line, or at its start). One save: a part that would be refused stops them all. The parts'
     * times are fixed (no AI moves them later), so they stay in order. A draft keeps the videos together, with
     * series {parts: true, ...}, until it is scheduled.
     */
    private function saveParts(Request $request)
    {
        $series = ['every' => StudioPost::partEvery($request->input('parts.every')), 'label' => StudioPost::partLabelKey($request->input('parts.label')),
            'place' => $request->input('parts.place') === 'start' ? 'start' : 'end'];
        $input = $request->except('parts');
        $when = (string) $request->input('when');
        if (trim((string) $request->input('link.url')) !== '') {
            return $this->fail('Reels in parts are videos, not a link: take the link off, or post it as one post.');
        }
        [$files, $why] = $this->files((array) $request->input('mediaIds', []));
        if ($why) {
            return $this->fail($why);
        }

        if ($when === 'draft') {
            $res = $this->save($this->subRequest($request, $input));
            $data = $res->getData(true);
            if (! empty($data['success'])) {
                foreach (StudioPost::whereIn('id', (array) ($data['data']['ids'] ?? []))->get() as $p) {
                    $p->forceFill(['series' => ['parts' => true] + $series])->save();
                }
                $data['message'] = 'Saved to Drafts as reels in parts (' . $files->count() . ' videos): each becomes its own post, Part 1 to '
                    . $files->count() . ', when you schedule it. Finish it any time in Studio > Drafts.';
                $res->setData($data);
            }

            return $res;
        }
        if ($files->count() < 2) {
            return $this->fail('Reels in parts needs two videos or more. Add videos, or post it as one post.');
        }
        if ($files->contains(fn ($m) => $m->kind !== 'video')) {
            return $this->fail('Reels in parts takes videos only: take the photos off, or post them together as one post.');
        }

        $of = $files->count();
        $key = (string) Str::uuid();
        $caption = trim((string) ($input['caption'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $targetsIn = array_values(array_filter((array) ($input['targets'] ?? []), 'is_array'));
        $platforms = StudioAccount::whereIn('id', collect($targetsIn)->pluck('accountId')->map(fn ($v) => (int) $v)->all())->pluck('platform', 'id');
        $all = [];
        $first = null;
        $times = [];
        try {
            DB::transaction(function () use ($request, $input, $files, $of, $key, $series, $caption, $title, $targetsIn, $platforms, &$all, &$first, &$times) {
                foreach ($files->values() as $k => $video) {
                    $part = $k + 1;
                    $sub = $input;
                    unset($sub['mediaId']);
                    $sub['mediaIds'] = [$video->id];
                    $sub['caption'] = StudioPost::withPart($caption, $part, $of, $series['label'], $series['place']);
                    $sub['title'] = $title !== '' ? StudioPost::withPart($title, $part, $of, $series['label'], $series['place'], 150) : '';
                    $sub['targets'] = [];
                    foreach ($targetsIn as $i => $t) {
                        unset($t['mediaIds']); // one video a part: a platform's own pick is not used
                        $own = trim((string) ($t['caption'] ?? ''));
                        if ($own !== '') {
                            $t['caption'] = StudioPost::withPart($own, $part, $of, $series['label'], $series['place']);
                        }
                        $t['options'] = $this->partTitle((string) ($platforms[(int) ($t['accountId'] ?? 0)] ?? ''), (array) ($t['options'] ?? []),
                            $title, $own !== '' ? $own : $caption, $video, $part, $of, $series);
                        $sub['targets'][$i] = $t;
                    }
                    $this->fixedTimes = [];
                    if ($part > 1) {
                        // the next part: a fixed time on each account, its gap after the part before
                        $sub['when'] = 'later';
                        unset($sub['groupKey'], $sub['id']);
                        foreach ($times as $i => $at) {
                            $this->fixedTimes[$i] = $at->copy()->addMinutes(($part - 1) * $series['every']);
                        }
                        $sub['scheduledAt'] = collect($this->fixedTimes)->min()->format('Y-m-d H:i:s');
                    }
                    $this->timesOut = [];
                    $res = $this->save($this->subRequest($request, $sub));
                    $this->fixedTimes = [];
                    $data = $res->getData(true);
                    if (empty($data['success'])) {
                        throw new \RuntimeException('Part ' . $part . ' of ' . $of . ': ' . ($data['message'] ?? 'it could not be saved.'));
                    }
                    if ($part === 1) {
                        $first = $data;
                        foreach ($this->timesOut as $i => $at) {
                            if ($at) {
                                $times[$i] = Carbon::instance($at)->copy()->timezone('Asia/Manila');
                            }
                        }
                        if (! $times) {
                            throw new \RuntimeException('Part 1 has no time to go out. Pick when it goes.');
                        }
                    }
                    $ids = array_map('intval', (array) ($data['data']['ids'] ?? []));
                    foreach (StudioPost::whereIn('id', $ids)->get() as $p) {
                        $p->forceFill(['series' => ['key' => $key, 'part' => $part, 'of' => $of] + $series, 'autoTime' => false, 'autoDay' => false, 'priority' => false])->save();
                        $p->targets()->update(['autoTime' => false, 'priority' => false]);
                    }
                    $all = array_merge($all, $ids);
                }
            });
        } catch (\RuntimeException $e) {
            $this->fixedTimes = [];

            return $this->fail($e->getMessage());
        }

        $start = collect($times)->min();
        $end = collect($times)->max()->copy()->addMinutes(($of - 1) * $series['every']);
        $gap = self::gapWords($series['every']);
        $several = count(array_unique(array_map(fn ($t) => $t->getTimestamp(), $times))) > 1;
        $message = ($when === 'now'
                ? 'Posting Part 1 now. The other ' . ($of - 1) . ' ' . ($of === 2 ? 'part goes' : 'parts go') . ' out one every ' . $gap
                : 'Scheduled ' . $of . ' parts: Part 1 goes out ' . $start->format('D, M j, g:i A') . ', then one every ' . $gap)
            . ($several ? ' after it on each account' : '') . ' (Part ' . $of . ' ' . $end->format('D, M j, g:i A') . ').';

        return $this->ok([
            'id' => $all[0] ?? null,
            'ids' => $all,
            'posts' => (object) ($first['data']['posts'] ?? []),
            'groupKey' => $first['data']['groupKey'] ?? null,
            'parts' => $of,
        ], $message);
    }

    /** "5 minutes", "hour", "2 hours", "day", "week": the gap between parts, after "one every". */
    public static function gapWords(int $minutes): string
    {
        return match (true) {
            $minutes % 10080 === 0 => $minutes === 10080 ? 'week' : ($minutes / 10080) . ' weeks',
            $minutes % 1440 === 0 => $minutes === 1440 ? 'day' : ($minutes / 1440) . ' days',
            $minutes % 60 === 0 => $minutes === 60 ? 'hour' : ($minutes / 60) . ' hours',
            default => $minutes . ' minutes',
        };
    }

    /**
     * A part's title on a platform that has one (YouTube, Pinterest, Reddit): its own, or the one check()
     * would make from the words, with the part (kept within the platform's limit, the part never cut off).
     */
    private function partTitle(string $platform, array $options, string $title, string $text, StudioMedia $video, int $part, int $of, array $series): array
    {
        $max = ['youtube' => 100, 'pinterest' => 100, 'reddit' => 300][$platform] ?? 0;
        if (! $max) {
            return $options;
        }
        $line = fn (string $s) => trim((string) strtok($s, "\n"));
        $own = trim((string) ($options['title'] ?? ''));
        if ($own === '') {
            $own = $platform === 'youtube'
                ? $line($text !== '' ? $text : ($title !== '' ? $title : (string) $video->name))
                : ($title !== '' ? $title : $line($text));
        }
        $options['title'] = StudioPost::withPart($own, $part, $of, $series['label'], $series['place'], $max);

        return $options;
    }

    /** The same save asked again with other words (one part of reels in parts), as the same signed-in admin. */
    private function subRequest(Request $request, array $input): Request
    {
        $sub = Request::create($request->getPathInfo(), 'POST', $input);
        $sub->setUserResolver($request->getUserResolver());

        return $sub;
    }

    /**
     * The files of a post (or of one platform), in order: [Collection of StudioMedia, error or null].
     * Photos and videos may be together since 2026-12-24: what each platform takes of them
     * (photos, one video, or both together, and how many) is check()'s, per account.
     */
    protected function files(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        if (count($ids) > self::MAX_FILES) {
            return [collect(), 'A post can have ' . self::MAX_FILES . ' files at most.'];
        }
        $rows = StudioMedia::active()->forUser($this->uid())->whereIn('id', $ids)->get()->keyBy('id');
        $out = collect();
        foreach ($ids as $id) {
            $m = $rows->get($id);
            if (! $m || $m->status !== 'ready' || ! in_array($m->kind, ['video', 'image'], true)) {
                return [collect(), 'Pick finished videos or photos from your library (one of them is not ready or was deleted).'];
            }
            $out->push($m);
        }

        return [$out, null];
    }

    /**
     * What still stops a saved post (a draft kept unfinished, 2026-12-18) from going out: the same
     * plain sentences as saving it gives, for each of its accounts. [] = it can be scheduled as it is.
     * $when 'draft' leaves out what only matters at posting time (a sign-in to renew, TikTok's questions).
     */
    protected function draftProblems(StudioPost $post, string $when = 'draft'): array
    {
        $targets = $post->targets()->with('account.brand')->get();
        if ($targets->isEmpty()) {
            return ['Pick where it goes: no account is ticked.'];
        }
        [$files, $why] = $this->files($post->mediaIdList());
        if ($why) {
            return [$why];
        }
        $link = $post->linkData();
        // reels in parts (2026-12-26): each video goes as its own post, so each is checked on its own
        $parts = $post->partsDraft() && $files->count() > 1 && $files->every(fn ($m) => $m->kind === 'video');
        $errors = [];
        foreach ($targets as $t) {
            $account = $t->account;
            if (! $account || $account->delete_status !== 'active' || ! $account->brand || $account->brand->delete_status !== 'active') {
                $errors[] = 'An account picked is not connected to its company any more. Untick it.';
                continue;
            }
            $info = $account->platformInfo();
            $label = $info['label'] . ' (' . $account->brand->name . ': ' . $account->displayName() . ')';
            if (StudioPlatforms::isOff($account->platform)) {
                $errors[] = $info['label'] . ' is turned off in Studio.';
                continue;
            }
            $list = $files;
            if (! $parts && is_array($t->mediaIds) && $t->mediaIds) {
                [$list, $why] = $this->files($t->mediaIds);
                if ($why) {
                    $errors[] = $label . ': ' . $why;
                    continue;
                }
            }
            $options = (array) ($t->options ?? []);
            if (array_key_exists('shareGroups', $options) && $options['shareGroups'] === []) {
                $errors[] = $label . ': pick at least one Facebook group to share it in, or let the system pick, or choose no groups.';
            }
            $text = trim((string) ($t->caption ?: $post->caption));
            $lists = $parts ? $files->values()->map(fn ($m) => collect([$m])) : collect([$list]);
            $found = []; // sentence => the parts it is about
            foreach ($lists as $k => $one) {
                $opts = $options;
                foreach ($this->check($account, $label, $one, $text, $opts, $when, $when === 'now' ? now('Asia/Manila') : null, (string) $post->title, $post->id, $link) as $m) {
                    $found[$m][] = $k + 1;
                }
            }
            foreach ($found as $m => $ps) {
                $errors[] = count($ps) === $lists->count() ? $m : (count($ps) === 1 ? 'Part ' . $ps[0] : 'Parts ' . implode(', ', $ps)) . ': ' . $m;
            }
        }

        return array_values(array_unique($errors));
    }

    /** What stops this account from taking these files and words at that time: a list of plain sentences. */
    protected function check(StudioAccount $account, string $label, Collection $files, string $text, array &$options, string $when, ?Carbon $at, string $title, ?int $postId, ?array $link = null): array
    {
        $errors = [];
        $info = $account->platformInfo();
        $video = $files->firstWhere('kind', 'video');
        $videos = $files->where('kind', 'video')->values();
        $photos = $files->where('kind', 'image')->values();
        // 2026-12-24: photos and videos together (or several videos): only a platform that takes them together (config mixed)
        $mixed = $video && $files->count() > 1;
        // a link post with no words takes its title from the link's page
        $firstLine = mb_substr(trim((string) strtok($text !== '' ? $text : ($title !== '' ? $title : (string) ($link['title'] ?? '')), "\n")), 0, 300);

        if ($files->isEmpty() && $link) {
            // 2026-12-18: a link post: the platform shows the link's preview card
            $takes = config('studio.platforms.' . $account->platform . '.link', false);
            if (! $takes) {
                $errors[] = in_array($account->platform, ['youtube', 'tiktok'], true)
                    ? $label . ' takes videos only, not a link. Untick it for this post.'
                    : $label . ' does not show link previews (links in its captions do not open). Untick it for this post, or post a photo.';
            } elseif ($takes === 'image' && empty($link['image'])) {
                $errors[] = $label . ' pins a picture, and this link\'s page has no preview picture. Untick it for this post, or post a photo.';
            }
        } elseif ($files->isEmpty()) {
            if (! ($info['text'] ?? false)) {
                $errors[] = $label . ' needs a photo or video: it does not take a post with words only.';
            } elseif ($text === '') {
                $errors[] = $label . ': a post with no photo or video needs words. Write the caption.';
            }
        } elseif ($mixed) {
            $max = (int) ($info['images'] ?? 0);
            $pick = ' Pick what goes to it in step 4 (Finish for each).';
            if (! ($info['video'] ?? false)) {
                $errors[] = $label . ' takes photos only, not videos.' . $pick;
            } elseif (! ($info['image'] ?? false) || $max < 1) {
                $errors[] = $label . ($photos->isEmpty() ? ' takes one video per post.' : ' takes one video per post, not photos.') . $pick;
            } elseif (empty($info['mixed'])) {
                $errors[] = $label . ($photos->isEmpty() ? ' takes one video per post.' : ' takes photos or one video in a post, not both together.') . $pick;
            } elseif ($files->count() > $max) {
                $errors[] = $label . ' takes up to ' . $max . ' photos and videos in one post; this one has ' . $files->count() . '.';
            }
        } elseif ($video) {
            if (! ($info['video'] ?? false)) {
                $errors[] = $label . ' does not take videos from the Studio.';
            }
        } else {
            $max = (int) ($info['images'] ?? (($info['image'] ?? false) ? 1 : 0));
            if (! ($info['image'] ?? false) || $max < 1) {
                $errors[] = $label . ' does not take photos from the Studio.';
            } elseif ($photos->count() > $max) {
                $errors[] = $label . ' takes up to ' . $max . ' photo' . ($max === 1 ? '' : 's') . ' in one post; this one has ' . $photos->count() . '.';
            }
        }

        if ($account->platform === 'pinterest') {
            $t = trim((string) ($options['title'] ?? ''));
            if ($t === '') {
                $options['title'] = mb_substr(trim($title !== '' ? $title : $firstLine), 0, 100);
            } elseif (mb_strlen($t) > 100) {
                $errors[] = $label . ': the pin title can be 100 characters at most.';
            }
            if (! empty($options['link']) && ! filter_var($options['link'], FILTER_VALIDATE_URL)) {
                $errors[] = $label . ': the pin\'s link must be a full address starting with https://.';
            }
            if ($video && ! empty(((array) $account->meta)['sandbox'])) {
                $errors[] = $label . ': this board is in Pinterest\'s sandbox (the app has Trial access), which takes photos only. Post a photo, or wait for Standard access.';
            }
        }
        if ($account->platform === 'reddit') {
            $t = trim((string) ($options['title'] ?? ''));
            if ($t === '') {
                $t = $options['title'] = mb_substr(trim($title !== '' ? $title : $firstLine), 0, 300);
            }
            if ($t === '') {
                $errors[] = $label . ': Reddit posts need a title. Write one in its box.';
            } elseif (mb_strlen($t) > 300) {
                $errors[] = $label . ': the title can be 300 characters at most.';
            }
            // Reddit bans brand accounts that post too often: one post per subreddit every few days, 2 a day per company
            if ($when !== 'draft' && ($why = StudioExtensionPosts::redditHold($account, $at ?? now('Asia/Manila'), $postId))) {
                $errors[] = $label . ': ' . $why;
            }
        }

        if (mb_strlen($text) > (int) ($info['captionMax'] ?? 2200)) {
            $errors[] = $label . ': the caption is ' . mb_strlen($text) . ' characters; the most it takes is ' . $info['captionMax'] . '. Write a shorter one for it.';
        }
        foreach ($videos as $v) {
            $seconds = $v->durationMs ? $v->durationMs / 1000 : 0;
            $max = (int) ($info['maxSeconds'] ?? 0);
            if (! $mixed && $account->platform === 'facebook' && ($options['as'] ?? 'reel') === 'reel') {
                $max = 90;
            }
            // a video among photos (an Instagram carousel): its own limit, and at least 3 seconds there
            $mixMax = $mixed ? (int) ($info['mixVideoSeconds'] ?? 0) : 0;
            if ($mixMax) {
                $max = $max ? min($max, $mixMax) : $mixMax;
                if ($seconds && $seconds < 3) {
                    $errors[] = $label . ' takes videos of at least 3 seconds in a post with several files; one is ' . round($seconds, 1) . ' s.';
                    break;
                }
            }
            if ($max && $seconds > $max + 0.5) {
                $errors[] = $label . ' takes videos up to ' . gmdate($max >= 3600 ? 'G:i:s' : 'i:s', $max) . ($mixMax ? ' in a post with several files' : '') . '; ' . ($videos->count() > 1 ? 'one' : 'this one') . ' is ' . gmdate('i:s', (int) $seconds) . '.'
                    . (! $mixed && $account->platform === 'facebook' && $max === 90 ? ' Post it as a regular video instead of a Reel.' : ($mixMax ? ' Trim it in the editor, or leave it off ' . $info['label'] . ' in step 4.' : ''));
                break;
            }
        }
        if ($account->platform === 'instagram') {
            foreach ($photos as $m) {
                if ($m->mime !== 'image/jpeg') {
                    $errors[] = $label . ' takes JPEG photos only. Finish the photos for Instagram (step 4), or export the frame as JPG.';
                    break;
                }
            }
            foreach ($photos as $m) {
                if ($m->width && $m->height) {
                    $ratio = $m->width / $m->height;
                    if ($ratio < 0.79 || $ratio > 1.92) {
                        $errors[] = $label . ' feed photos must be between 4:5 (portrait) and 1.91:1 (landscape); ' . ($photos->count() > 1 ? 'one' : 'this one') . ' is ' . $m->width . '×' . $m->height . '. Finish it for Instagram in step 4 (4:5 or square).';
                        break;
                    }
                }
            }
        }
        if ($account->platform === 'youtube') {
            $t = trim((string) ($options['title'] ?? ''));
            if ($t === '') {
                $options['title'] = mb_substr(trim((string) strtok($text !== '' ? $text : ($title !== '' ? $title : (string) ($video?->name ?? '')), "\n")), 0, 100);
            } elseif (mb_strlen($t) > 100) {
                $errors[] = $label . ': the video title can be 100 characters at most.';
            }
            $options['privacy'] = $options['privacy'] ?? 'public';
        }
        if ($account->platform === 'tiktok' && $when !== 'draft' && ! StudioPlatforms::viaExtensionAccount($account)) {
            // TikTok's API asks these every time; through the Sharer extension (2026-12-26) the page's own defaults stand in
            if (($options['mode'] ?? 'direct') === 'direct') {
                if (empty($options['privacy'])) {
                    $errors[] = $label . ': choose who can see the video (TikTok asks for it every time).';
                }
                if (empty($options['consent'])) {
                    $errors[] = $label . ': tick that you agree to TikTok\'s Music Usage Confirmation.';
                }
            }
        }
        if ($account->status !== 'connected' && $when !== 'draft') {
            $errors[] = $label . ' needs to be connected again (Studio > Settings).';
        } elseif (in_array($when, ['later', 'auto'], true) && $at && ($ends = $account->signInEndsAt()) && $ends->lte($at->copy()->addMinutes(10))) {
            // nobody is there at posting time to sign in again: say so now, not when it fails
            $errors[] = $label . ': its sign-in runs out on ' . $ends->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                . ', before this post goes out. Reconnect it in Studio > Settings first, or pick an earlier time.';
        }

        return $errors;
    }

    /**
     * {accountIds: [...], mode?: time|day}: the best-time engine's pick for each account (2026-12-14,
     * "Best time (AI picks)"; mode day, 2026-12-16: "Best day & time", the best day of the coming
     * week too): {picks: {accountId: {at, text, reason, warn}}}.
     * mode priority (2026-12-17, "Priority"): where each account's post would go and what moves
     * back for it ({..., times: [{at, text}], moves: [{title, from, to}], kept}); an account listed
     * twice is two posts on it (a picture and a reel), and groupKey / id name the post being edited.
     * 2026-12-18 (the user: "it always goes to 12p of december 18 which has a conflict. i tried to
     * repick but still doing that ... ai should see possible conflicts and schedules already in those
     * days"): time and day see the whole schedule (StudioBestTime::pickSet: the same place, the
     * company's other posts, each day's load), an account listed twice gets two times
     * ({..., times: [{at, text}]}), avoid: {accountId: ['Y-m-d\TH:i', ...]} are the times offered
     * before ("Pick again"), and each pick says what it kept clear of (avoided).
     */
    public function bestTime(Request $request)
    {
        $v = Validator::make($request->all(), ['accountIds' => 'required|array|min:1|max:60', 'accountIds.*' => 'integer', 'mode' => 'nullable|in:time,day,priority',
            'groupKey' => 'nullable|string|max:36', 'id' => 'nullable|integer', 'avoid' => 'nullable|array|max:60', 'avoid.*' => 'nullable|array|max:40', 'avoid.*.*' => 'nullable|string|max:25'],
            ['accountIds.required' => 'Tick at least one account first.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ($request->input('mode') === 'priority') {
            return $this->priorityPreview($request);
        }
        $ids = array_map('intval', (array) $request->input('accountIds'));
        $accounts = StudioAccount::active()->usableBy($this->uid())->with('brand')->whereIn('id', array_unique($ids))->get()
            ->filter(fn (StudioAccount $a) => ! StudioPlatforms::isOff((string) $a->platform))->keyBy('id');
        if ($accounts->isEmpty()) {
            return $this->fail('None of those accounts is connected any more.');
        }
        // one slot for each time the account is listed (a picture and a reel on it are two posts)
        $slots = [];
        foreach ($ids as $id) {
            if ($accounts->has($id)) {
                $slots[] = $accounts->get($id);
            }
        }
        $avoid = [];
        foreach ((array) $request->input('avoid', []) as $id => $list) {
            foreach ((array) $list as $when) {
                if (is_string($when) && ($at = $this->date($when))) {
                    $avoid[(int) $id][] = $at->getTimestamp();
                }
            }
        }
        try {
            $picks = app(StudioBestTime::class)->pickSet($slots, $request->input('mode') === 'day' ? 'day' : 'time',
                ['schedule' => true, 'avoid' => $avoid, 'ignore' => $this->editedTargets($request)]);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The best time could not be worked out right now (the error is in the server log). Pick a time yourself.'), 502);
        }
        $fmt = fn (Carbon $at) => ['at' => $at->format('Y-m-d\TH:i'), 'text' => $at->format('D, M j, g:i A')];
        $out = [];
        foreach ($slots as $i => $a) {
            $p = $picks[$i] ?? null;
            if (! $p || empty($p['at'])) {
                continue;
            }
            $at = Carbon::instance($p['at'])->timezone('Asia/Manila');
            if (isset($out[$a->id])) {
                $out[$a->id]['times'][] = $fmt($at);
                continue;
            }
            $ends = $a->signInEndsAt();
            $out[$a->id] = $fmt($at) + [
                'reason' => (string) ($p['reason'] ?? ''),
                'avoided' => $p['avoided'] ?? null,
                'times' => [$fmt($at)],
                'warn' => $ends && $ends->lte($at->copy()->addMinutes(10))
                    ? 'Its sign-in runs out on ' . $ends->copy()->timezone('Asia/Manila')->format('M j, g:i A') . ', before this time. Reconnect it in Settings first.'
                    : null,
            ];
        }

        return $this->ok(['picks' => (object) $out]);
    }

    /** The waiting platforms of the post(s) being edited (groupKey, else id): left out when times are picked for them again. */
    private function editedTargets(Request $request): array
    {
        $posts = collect();
        if ($request->filled('groupKey')) {
            $posts = StudioPost::active()->forUser($this->uid())->where('groupKey', (string) $request->input('groupKey'))->get(['id', 'status']);
        } elseif ($request->filled('id')) {
            $posts = StudioPost::active()->forUser($this->uid())->whereKey((int) $request->input('id'))->get(['id', 'status']);
        }
        $ids = $posts->reject(fn ($p) => in_array($p->status, ['publishing', 'published', 'partial'], true))->pluck('id');

        return $ids->isEmpty() ? [] : StudioPostTarget::whereIn('postId', $ids)->where('status', '!=', 'published')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** bestTime() for "Priority": each account's plan, worked out but not saved. */
    private function priorityPreview(Request $request)
    {
        $counts = [];
        foreach ((array) $request->input('accountIds') as $id) {
            $counts[(int) $id] = ($counts[(int) $id] ?? 0) + 1;
        }
        $accounts = StudioAccount::active()->usableBy($this->uid())->whereIn('id', array_keys($counts))->get()
            ->filter(fn (StudioAccount $a) => ! StudioPlatforms::isOff((string) $a->platform))->values();
        if ($accounts->isEmpty()) {
            return $this->fail('None of those accounts is connected any more.');
        }
        $editing = collect();
        if ($request->filled('groupKey')) {
            $editing = StudioPost::active()->forUser($this->uid())->where('groupKey', (string) $request->input('groupKey'))->get();
        } elseif ($request->filled('id')) {
            $editing = StudioPost::active()->forUser($this->uid())->whereKey((int) $request->input('id'))->get();
        }
        [$ignore, $kept] = StudioPriority::editing($editing->reject(fn ($p) => in_array($p->status, ['publishing', 'published', 'partial'], true)));
        $fmt = fn (Carbon $at) => ['at' => $at->format('Y-m-d\TH:i'), 'text' => $at->format('D, M j, g:i A')];

        $out = [];
        try {
            $service = app(StudioPriority::class);
            foreach ($accounts as $a) {
                $keep = $kept[$a->id] ?? [];
                $need = max(0, $counts[$a->id] - count($keep));
                $plan = $need ? $service->plan($a, $need, $ignore) : ['times' => [], 'moves' => [], 'reason' => ''];
                $times = array_merge(array_map(fn ($k) => $k[0], $keep), $plan['times']);
                $first = $times[0];
                $ends = $a->signInEndsAt();
                $out[$a->id] = $fmt($first) + [
                    'reason' => $keep ? ($keep[0][1] ?: 'It keeps its priority time.') : $plan['reason'],
                    'kept' => (bool) $keep,
                    'times' => array_map($fmt, $times),
                    'moves' => array_map(fn ($m) => ['title' => $m['title'], 'from' => $m['from']->format('D, M j, g:i A'), 'to' => $m['to']->format('D, M j, g:i A')], $plan['moves']),
                    'warn' => $ends && $ends->lte($first->copy()->addMinutes(10))
                        ? 'Its sign-in runs out on ' . $ends->copy()->timezone('Asia/Manila')->format('M j, g:i A') . ', before this time. Reconnect it in Settings first.'
                        : null,
                ];
            }
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The priority time could not be worked out right now (the error is in the server log). Pick a time yourself.'), 502);
        }

        return $this->ok(['picks' => (object) $out]);
    }

    /**
     * cancel | retry (targetId) | cancelTarget (targetId) | delete | publishNow | duplicate | stopTarget | markPosted.
     * cancel, delete and publishNow take scope=group: every post made with it (2026-12-14).
     */
    public function action(Request $request)
    {
        $post = StudioPost::active()->forUser($this->uid())->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $action = (string) $request->input('action');
        $posts = $request->input('scope') === 'group' && $post->groupKey && in_array($action, ['cancel', 'delete', 'publishNow'], true)
            ? StudioPost::active()->forUser($this->uid())->where('groupKey', $post->groupKey)->orderBy('id')->get()
            : collect([$post]);
        $many = $posts->count() > 1;
        switch ($action) {
            case 'cancel':
                $n = 0;
                foreach ($posts as $p) {
                    if (! in_array($p->status, ['scheduled', 'draft', 'failed', 'publishing'], true) && $many) {
                        continue;
                    }
                    $this->stopExtensionPosts($p);
                    $p->targets()->whereIn('status', ['scheduled', 'draft'])->update(['status' => 'canceled']);
                    $p->update(['status' => $p->targets()->where('status', 'published')->exists() ? 'partial' : 'canceled']);
                    $n++;
                }

                return $this->ok(null, $n > 1 ? 'Canceled ' . $n . ' posts. Nothing more of them will be posted.' : 'Canceled. Nothing more of it will be posted.');
            case 'retry':
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target || $target->status !== 'failed') {
                    return $this->fail('Only a failed platform can be tried again.');
                }
                $look = StudioExtensionPosts::lookFirst($target);
                StudioPublisher::retry($target);
                $post->forceFill(['status' => 'publishing'])->save();
                $this->publishSoon();

                // 2026-12-18: the Sharer extension posts it: say that it looks first, and what stops it from starting (an old version, Chrome closed)
                return $this->ok(null, trim('Trying ' . ($target->account?->platformInfo()['label'] ?? $target->platform) . ' again.'
                    . ($look ? ' It first looks whether the post is already there, so it does not go out twice.' : '')
                    . ' ' . StudioExtensionPosts::extensionNote($this->uid(), (string) $target->platform, $target)));
            case 'cancelTarget':
                // 2026-12-24 (the user: "if there are issues in posting in scheduler the only option is retry and it went out.
                // let's have another option to cancel for that particular platform"): this platform is taken off; the others go on
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target) {
                    return $this->fail('That platform of the post was not found.', 404);
                }
                $label = $target->account?->platformInfo()['label'] ?? $target->platform;
                if ($target->status === 'processing' && StudioExtensionPosts::isTarget($target)) {
                    // a Facebook profile / Reddit post waiting for the Sharer extension: taken back, unless it is posting it right now
                    if (! StudioExtensionPosts::cancel($target)) {
                        return $this->fail('The extension is posting it on ' . $label . ' right now. Wait a minute.');
                    }
                } elseif (in_array($target->status, ['failed', 'scheduled', 'draft'], true)) {
                    $target->forceFill(['status' => 'canceled', 'processing' => null, 'nextCheckAt' => null])->save();
                } elseif (in_array($target->status, ['publishing', 'processing'], true)) {
                    return $this->fail('It is going out on ' . $label . ' right now. Wait a minute.');
                } else {
                    return $this->fail('It is ' . mb_strtolower(StudioPostTarget::STATUSES[$target->status][0] ?? $target->status) . ' on ' . $label . ' already: there is nothing to cancel.');
                }
                $post->refreshStatus();

                return $this->ok(null, 'Canceled on ' . $label . ': it will not be posted there. The other platforms of the post are not changed.');
            case 'useSmaller':
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target) {
                    return $this->fail('That platform of the post was not found.', 404);
                }

                return $this->useSmaller($post, $target, (int) $request->input('mediaId'));
            case 'publishNow':
                $ready = $posts->filter(fn ($p) => in_array($p->status, ['scheduled', 'draft'], true));
                if ($ready->isEmpty()) {
                    return $this->fail('Only a scheduled post or a draft can be posted now.');
                }
                if ($ready->every(fn ($p) => ! $p->targets()->exists())) {
                    return $this->fail('Open the post and tick the accounts to post to first.');
                }
                // 2026-12-18: a draft may have been kept unfinished (Save to drafts): it goes out only when it would be accepted
                foreach ($ready->where('status', 'draft') as $p) {
                    if ($p->partsDraft()) {
                        return $this->fail('This draft is reels in parts: open it with Edit and pick when Part 1 goes, so each video becomes its own post.');
                    }
                    if ($problems = $this->draftProblems($p, 'now')) {
                        return $this->fail(($ready->count() > 1 ? ($p->brand?->name ?: 'One') . '\'s draft' : 'This draft') . ' is not finished: '
                            . implode(' ', array_slice($problems, 0, 3)) . ' Open it with Edit to finish it.');
                    }
                }
                $now = now('Asia/Manila');
                foreach ($ready as $p) {
                    $p->targets()->whereIn('status', ['scheduled', 'draft'])->update(['status' => 'scheduled', 'scheduledAt' => $now]);
                    $p->update(['status' => 'scheduled', 'scheduledAt' => $now]);
                }
                $this->publishSoon();

                return $this->ok(null, $ready->count() > 1 ? 'Posting ' . $ready->count() . ' posts now.' : 'Posting now.');
            case 'duplicate':
                $copy = $post->replicate(['publishedAt']);
                $copy->status = 'draft';
                $copy->scheduledAt = null;
                $copy->groupKey = null; // a copy stands on its own
                $copy->autoTime = false;
                $copy->autoDay = false;
                $copy->priority = false;
                $copy->series = $post->partsDraft() ? $post->series : null; // a copy is no part of the series
                $copy->save();
                foreach ($post->targets as $t) {
                    $c = $t->replicate(['externalId', 'externalUrl', 'processing', 'lastError', 'publishedAt', 'nextCheckAt']);
                    $c->postId = $copy->id;
                    $c->status = 'draft';
                    $c->attempts = 0;
                    $c->scheduledAt = null;
                    $c->autoTime = false;
                    $c->priority = false;
                    $c->timeReason = null;
                    $c->save();
                }

                return $this->ok(['id' => $copy->id], 'Copied as a draft.');
            case 'stopTarget':
            case 'markPosted':
                // a Facebook profile / Reddit post the Sharer extension makes (2026-12-09)
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target || ! StudioExtensionPosts::posts($target)) {
                    return $this->fail('That platform of the post was not found.', 404);
                }
                if ($action === 'stopTarget') {
                    if (! StudioExtensionPosts::cancel($target)) {
                        return $this->fail('The extension has already taken it (or it is not waiting any more).');
                    }
                    $post->refreshStatus();

                    return $this->ok(null, 'Stopped: the extension will not post it.');
                }
                try {
                    $msg = StudioExtensionPosts::markPosted($target, $request->filled('url') ? (string) $request->input('url') : null);
                } catch (\RuntimeException $e) {
                    return $this->fail($e->getMessage());
                }
                $post->refreshStatus();

                return $this->ok(null, $msg);
            case 'delete':
                foreach ($posts as $p) {
                    $this->stopExtensionPosts($p);
                    if ($p->targets()->whereIn('status', ['publishing', 'processing'])->exists()) {
                        return $this->fail(($many ? ($p->brand?->name ?: 'One') . '\'s post' : 'This post') . ' is going out right now. Wait a minute, then delete it.');
                    }
                }
                foreach ($posts as $p) {
                    $p->targets()->update(['delete_status' => 'deleted']);
                    $p->update(['delete_status' => 'deleted']);
                }

                return $this->ok(null, ($many ? 'Deleted ' . $posts->count() . ' posts.' : 'Deleted.') . ' Posts already published stay on the platforms.');
        }

        return $this->fail('Unknown action.');
    }

    /** Waiting Facebook profile / Reddit posts taken back before the extension gets them (not the one it is posting). */
    private function stopExtensionPosts(StudioPost $post): void
    {
        $post->targets()->where('status', 'processing')->whereIn('platform', StudioExtensionPosts::PLATFORMS)->get()
            ->each(fn ($t) => StudioExtensionPosts::cancel($t));
    }

    /**
     * {url} → the link's preview for the composer's card (2026-12-18, link posts): {link: {url, title,
     * description, image, site, kind, videoId, found, note}}. Read again (from the cache) when the post is saved.
     */
    public function linkPreview(Request $request)
    {
        $url = trim((string) $request->input('url'));
        if ($url === '') {
            return $this->fail('Paste the link first.');
        }
        try {
            return $this->ok(['link' => StudioLinkPreview::get(mb_substr($url, 0, 2000))]);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $this->fail('The link could not be read just now. Try again.', 500);
        }
    }

    /** ?account= — TikTok's own word on what this account may post (nickname, privacy choices). */
    public function tiktok(Request $request)
    {
        $account = StudioAccount::active()->where('platform', 'tiktok')->find((int) $request->query('account'));
        if (! $account) {
            return $this->fail('TikTok account not found.', 404);
        }
        if (StudioPlatforms::viaExtensionAccount($account)) {
            // 2026-12-26: posted by the Sharer extension on TikTok's own page: nothing to ask TikTok's API
            return $this->ok(['via' => 'extension', 'nickname' => $account->displayName(), 'privacy' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'],
                'commentDisabled' => false, 'duetDisabled' => false, 'stitchDisabled' => false, 'maxSeconds' => (int) config('studio.platforms.tiktok.maxSeconds', 600)]);
        }
        try {
            return $this->ok((new \App\Services\Studio\Platforms\TiktokPlatform())->creatorInfo($account));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'TikTok could not be asked right now (the error is in the server log). Try again.'), 502);
        }
    }

    // ------------------------------------------------------------------

    /** Only the options a platform knows, with allowed values. */
    private function options(string $platform, array $in): array
    {
        $out = [];
        foreach ((array) (self::OPTIONS[$platform] ?? []) as $key => $allowed) {
            if (! array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') {
                continue;
            }
            $value = $in[$key];
            if ($allowed === 'bool') {
                $out[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif ($allowed === 'groups') {
                // 'auto' (the system picks, as before) | 'none' | [group ids]
                if (is_array($value)) {
                    $out[$key] = array_values(array_unique(array_filter(array_map('intval', $value), fn ($id) => $id > 0)));
                } elseif (in_array((string) $value, ['auto', 'none'], true)) {
                    $out[$key] = (string) $value;
                }
            } elseif (is_array($allowed)) {
                if (in_array((string) $value, $allowed, true)) {
                    $out[$key] = (string) $value;
                }
            } elseif (is_scalar($value)) {
                $out[$key] = mb_substr(trim((string) $value), 0, self::OPTION_MAX[$key] ?? 150);
            }
        }

        return $out;
    }

    /** Starts publishing right after this answer is sent (studio:run would a minute later anyway). */
    private function publishSoon(): void
    {
        app()->terminating(function () {
            try {
                @set_time_limit(900);
                ignore_user_abort(true);
                StudioPublisher::publishDue();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    private function date($value): ?Carbon
    {
        try {
            return $value ? Carbon::parse((string) $value, 'Asia/Manila')->timezone('Asia/Manila') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
