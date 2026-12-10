<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProject;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioPublisher;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * One place to schedule a finished video or photo to every connected
 * account of a company (anee.io, John Tugare, Dragon Scale Games), each
 * platform with its own caption and options. studio:run publishes them.
 */
class StudioSchedulerController extends StudioBaseController
{
    /** The options a target may carry, per platform, and their allowed values (null = free text / bool). */
    public const OPTIONS = [
        'facebook' => ['as' => ['reel', 'video'], 'title' => null],
        'instagram' => ['shareToFeed' => 'bool'],
        'youtube' => ['title' => null, 'privacy' => ['public', 'unlisted', 'private'], 'madeForKids' => 'bool', 'aiGenerated' => 'bool', 'categoryId' => null],
        'tiktok' => ['mode' => ['direct', 'inbox'], 'privacy' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'],
            'disableComment' => 'bool', 'disableDuet' => 'bool', 'disableStitch' => 'bool', 'aiGenerated' => 'bool', 'consent' => 'bool'],
        'linkedin' => ['title' => null],
        'x' => [],
        // 2026-12-09
        'fbprofile' => [],
        'linkedin_page' => ['title' => null],
        'pinterest' => ['title' => null, 'link' => null, 'alt' => null],
        'reddit' => ['title' => null],
    ];

    /** The longest a free-text option may be (others: 150). */
    private const OPTION_MAX = ['title' => 300, 'link' => 500, 'alt' => 500];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $brands = StudioBrand::active()->ordered()->with('accounts')->get();
        $media = StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->whereIn('kind', ['video', 'image'])
            ->orderByRaw("case when source = 'export' then 0 else 1 end")->orderByDesc('id')->limit(120)->get();
        $pre = $request->filled('media') ? $this->ownMedia($request->query('media')) : null;
        if ($pre && ! $media->contains('id', $pre->id)) {
            $media->prepend($pre);
        }
        // Designs and videos made in the Studio that have no exported file yet: only a
        // file can be posted, so the picker offers to export them and come back.
        $ready = StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->select('id');
        $unexported = StudioProject::active()->forUser($this->uid())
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
        $list = StudioPost::active()->forUser($this->uid())->with(['brand', 'media', 'targets.account'])
            ->where(function ($q) {
                $q->whereIn('status', ['draft', 'scheduled', 'publishing', 'failed', 'partial'])
                    ->orWhere('updated_at', '>=', now('Asia/Manila')->subDays(14));
            })
            ->orderByRaw('case when scheduledAt is null then 1 else 0 end')->orderByDesc('scheduledAt')->limit(80)->get();

        return view('studio.scheduler', [
            'brands' => $brands,
            'media' => $media,
            'unexported' => $unexported,
            'posts' => $list,
            'preMedia' => $pre,
            'preBrand' => $request->filled('brand') ? (int) $request->query('brand') : null,
            // ?post= opens that post (the Exports page links each post it lists)
            'prePost' => $request->filled('post') ? StudioPost::active()->forUser($this->uid())->where('id', (int) $request->query('post'))->value('id') : null,
            'platforms' => StudioPlatforms::offered() + ['x' => config('studio.platforms.x')], // X only to draw old posts
            'routes' => $this->routes() + [
                'data' => route('studio-scheduler.data'),
                'show' => route('studio-scheduler.show'),
                'saveUrl' => route('studio-scheduler.save'),
                'action' => route('studio-scheduler.action'),
                'tiktok' => route('studio-scheduler.tiktok'),
                'analytics' => route('studio-analytics.index'),
            ],
            'textAi' => StudioText::available(),
            // shares to the profile or groups waiting for the admin: handled in Flows
            'waitingShares' => \App\Services\Studio\StudioBadges::counts()['review'] + \App\Services\Studio\StudioGroupShares::reviewCount($this->uid()),
            // Facebook profile / Reddit accounts need the Sharer extension running (2026-12-09)
            'extensionNotes' => collect(StudioExtensionPosts::PLATFORMS)
                ->filter(fn ($p) => StudioAccount::active()->where('platform', $p)->exists())
                ->map(fn ($p) => StudioExtensionPosts::extensionNote($this->uid(), $p))->filter()->unique()->values()->all(),
        ]);
    }

    /** FullCalendar's feed: ?start=&end=&brand= */
    public function data(Request $request)
    {
        $start = $this->date($request->query('start')) ?: now('Asia/Manila')->startOfMonth()->subWeek();
        $end = $this->date($request->query('end')) ?: now('Asia/Manila')->endOfMonth()->addWeek();
        $q = StudioPost::active()->forUser($this->uid())->with(['brand', 'targets'])
            ->whereNotNull('scheduledAt')->whereBetween('scheduledAt', [$start, $end]);
        if ($request->filled('brand')) {
            $q->where('brandId', (int) $request->query('brand'));
        }
        $colors = ['draft' => '#74788d', 'scheduled' => '#50a5f1', 'publishing' => '#556ee6', 'published' => '#34c38f', 'partial' => '#f1b44c', 'failed' => '#f46a6a', 'canceled' => '#a6b0cf'];

        $events = $q->get()->map(function (StudioPost $p) use ($colors) {
            $icons = $p->targets->pluck('platform')->unique()->map(fn ($pl) => config('studio.platforms.' . $pl . '.icon'))->filter()->values();

            return [
                'id' => $p->id,
                'title' => ($p->brand ? $p->brand->name . ': ' : '') . $p->excerpt(50),
                'start' => $p->scheduledAt->format('Y-m-d\TH:i:s'),
                'backgroundColor' => $colors[$p->status] ?? '#74788d',
                'borderColor' => $colors[$p->status] ?? '#74788d',
                'textColor' => $p->status === 'partial' ? '#1b1300' : '#ffffff',
                'extendedProps' => ['status' => $p->status, 'icons' => $icons],
            ];
        })->values();

        return response()->json($events);
    }

    /** ?id= — a post and its targets, for the edit window. */
    public function show(Request $request)
    {
        $post = StudioPost::active()->forUser($this->uid())->with(['targets.account', 'media', 'brand'])->find((int) $request->query('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }

        return $this->ok([
            'id' => $post->id,
            'brandId' => $post->brandId,
            'mediaId' => $post->mediaId,
            'media' => $post->media ? $post->media->toLibrary() : null,
            'title' => $post->title,
            'caption' => $post->caption,
            'status' => $post->status,
            'scheduledAt' => optional($post->scheduledAt)->format('Y-m-d\TH:i'),
            'targets' => $post->targets->map(fn (StudioPostTarget $t) => [
                'id' => $t->id,
                'accountId' => $t->accountId,
                'platform' => $t->platform,
                'account' => $t->account ? $t->account->displayName() : '(account removed)',
                'status' => $t->status,
                'statusLabel' => StudioPostTarget::STATUSES[$t->status][0] ?? $t->status,
                'caption' => $t->caption,
                'options' => (array) $t->options,
                'externalUrl' => $t->externalUrl,
                'lastError' => $t->lastError,
                'publishedAt' => optional($t->publishedAt)->format('M j, g:i A'),
            ])->values(),
        ]);
    }

    /**
     * {id?, brandId, mediaId, title?, caption, when: now|later|draft, scheduledAt (Manila, Y-m-d H:i),
     *  targets: [{accountId, caption?, options: {}}]}
     */
    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'brandId' => 'required|integer',
            'mediaId' => 'required|integer',
            'title' => 'nullable|string|max:150',
            'caption' => 'nullable|string|max:65000',
            'when' => 'required|in:now,later,draft',
            'scheduledAt' => 'required_if:when,later|nullable|date',
            'targets' => 'required_unless:when,draft|array',
            'targets.*.accountId' => 'required|integer',
            'targets.*.caption' => 'nullable|string|max:65000',
            'targets.*.options' => 'nullable|array',
        ], [
            'brandId.required' => 'Pick the company this post is for.',
            'mediaId.required' => 'Pick the video or photo to post.',
            'scheduledAt.required_if' => 'Pick the date and time to post.',
            'targets.required_unless' => 'Tick at least one account to post to.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('That company was not found.', 404);
        }
        $media = $this->ownMedia($request->input('mediaId'));
        if (! $media || $media->status !== 'ready' || ! in_array($media->kind, ['video', 'image'], true)) {
            return $this->fail('Pick a finished video or photo from your library.');
        }
        $post = $request->filled('id') ? StudioPost::active()->forUser($this->uid())->find((int) $request->input('id')) : null;
        if ($request->filled('id') && ! $post) {
            return $this->fail('Post not found.', 404);
        }
        if ($post && in_array($post->status, ['publishing', 'published', 'partial'], true)) {
            return $this->fail('This post has started going out; it cannot be changed any more.');
        }

        $when = (string) $request->input('when');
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
        $targets = [];
        $errors = [];
        foreach ((array) $request->input('targets', []) as $t) {
            $account = StudioAccount::active()->where('id', (int) ($t['accountId'] ?? 0))->where('brandId', $brand->id)->first();
            if (! $account) {
                $errors[] = 'An account picked is not connected to ' . $brand->name . ' any more.';
                continue;
            }
            $info = $account->platformInfo();
            $label = $info['label'] . ' (' . $account->displayName() . ')';
            $own = trim((string) ($t['caption'] ?? ''));
            $text = $own !== '' ? $own : $caption;
            $options = $this->options($account->platform, (array) ($t['options'] ?? []));
            if (StudioPlatforms::isOff($account->platform)) {
                $errors[] = $info['label'] . ' is turned off in Studio.';
                continue;
            }
            if (! $brand->usesPlatform($account->platform)) {
                $errors[] = $label . ' is not one of ' . $brand->name . '\'s platforms. Tick it under the company in Studio > Settings first.';
                continue;
            }
            $firstLine = mb_substr(trim((string) strtok($text !== '' ? $text : ($request->input('title') ?: (string) $request->input('caption')), "\n")), 0, 300);
            if ($account->platform === 'pinterest') {
                $title = trim((string) ($options['title'] ?? ''));
                if ($title === '') {
                    $options['title'] = mb_substr(trim((string) ($request->input('title') ?: $firstLine)), 0, 100);
                } elseif (mb_strlen($title) > 100) {
                    $errors[] = $label . ': the pin title can be 100 characters at most.';
                }
                if (! empty($options['link']) && ! filter_var($options['link'], FILTER_VALIDATE_URL)) {
                    $errors[] = $label . ': the pin\'s link must be a full address starting with https://.';
                }
                if ($media->kind === 'video' && ! empty(((array) $account->meta)['sandbox'])) {
                    $errors[] = $label . ': this board is in Pinterest\'s sandbox (the app has Trial access), which takes photos only. Post a photo, or wait for Standard access.';
                }
            }
            if ($account->platform === 'reddit') {
                $title = trim((string) ($options['title'] ?? ''));
                if ($title === '') {
                    $title = $options['title'] = mb_substr(trim((string) ($request->input('title') ?: $firstLine)), 0, 300);
                }
                if ($title === '') {
                    $errors[] = $label . ': Reddit posts need a title. Write one in its box.';
                } elseif (mb_strlen($title) > 300) {
                    $errors[] = $label . ': the title can be 300 characters at most.';
                }
                // Reddit bans brand accounts that post too often: one post per subreddit every few days, 2 a day per company
                if ($when !== 'draft' && ($why = StudioExtensionPosts::redditHold($account, $at ?? now('Asia/Manila'), $post?->id))) {
                    $errors[] = $label . ': ' . $why;
                }
            }

            if (! ($info[$media->kind] ?? false)) {
                $errors[] = $label . ' does not take ' . ($media->kind === 'image' ? 'photos' : 'videos') . ' from the Studio.';
            }
            if (mb_strlen($text) > (int) ($info['captionMax'] ?? 2200)) {
                $errors[] = $label . ': the caption is ' . mb_strlen($text) . ' characters; the most it takes is ' . $info['captionMax'] . '. Write a shorter one for it.';
            }
            $seconds = $media->durationMs ? $media->durationMs / 1000 : 0;
            $max = (int) ($info['maxSeconds'] ?? 0);
            if ($account->platform === 'facebook' && ($options['as'] ?? 'reel') === 'reel' && $media->kind === 'video') {
                $max = 90;
            }
            if ($media->kind === 'video' && $max && $seconds > $max + 0.5) {
                $errors[] = $label . ' takes videos up to ' . gmdate($max >= 3600 ? 'G:i:s' : 'i:s', $max) . '; this one is ' . gmdate('i:s', (int) $seconds) . '.'
                    . ($account->platform === 'facebook' ? ' Post it as a regular video instead of a Reel.' : '');
            }
            if ($account->platform === 'instagram' && $media->kind === 'image' && $media->mime !== 'image/jpeg') {
                $errors[] = $label . ' takes JPEG photos only. Export the frame as JPG.';
            }
            if ($account->platform === 'instagram' && $media->kind === 'image' && $media->width && $media->height) {
                $ratio = $media->width / $media->height;
                if ($ratio < 0.79 || $ratio > 1.92) {
                    $errors[] = $label . ' feed photos must be between 4:5 (portrait) and 1.91:1 (landscape); this one is ' . $media->width . '×' . $media->height . '. Use the Instagram square or portrait size.';
                }
            }
            if ($account->platform === 'youtube') {
                $title = trim((string) ($options['title'] ?? ''));
                if ($title === '') {
                    $options['title'] = mb_substr(trim(strtok($text !== '' ? $text : ($request->input('title') ?: $media->name), "\n")), 0, 100);
                } elseif (mb_strlen($title) > 100) {
                    $errors[] = $label . ': the video title can be 100 characters at most.';
                }
                $options['privacy'] = $options['privacy'] ?? 'public';
            }
            if ($account->platform === 'tiktok' && $when !== 'draft') {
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
            } elseif ($when === 'later' && ($ends = $account->signInEndsAt()) && $ends->lte($at->copy()->addMinutes(10))) {
                // nobody is there at posting time to sign in again: say so now, not when it fails
                $errors[] = $label . ': its sign-in runs out on ' . $ends->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                    . ', before this post goes out. Reconnect it in Studio > Settings first, or pick an earlier time.';
            }
            $targets[] = ['account' => $account, 'caption' => $own !== '' ? $own : null, 'options' => $options];
        }
        if ($errors) {
            return $this->fail(implode(' ', array_unique($errors)));
        }
        if (! $targets && $when !== 'draft') {
            return $this->fail('Tick at least one account to post to.');
        }

        DB::transaction(function () use (&$post, $brand, $media, $request, $caption, $when, $at, $targets) {
            $fields = [
                'brandId' => $brand->id,
                'mediaId' => $media->id,
                'title' => trim((string) $request->input('title')) ?: null,
                'caption' => $caption,
                'scheduledAt' => $at,
                'status' => $when === 'draft' ? 'draft' : 'scheduled',
            ];
            if ($post) {
                $post->update($fields);
                $post->targets()->whereNotIn('status', ['published'])->update(['delete_status' => 'deleted']);
            } else {
                $post = StudioPost::create($fields + ['usersId' => $this->uid(), 'delete_status' => 'active']);
            }
            foreach ($targets as $t) {
                StudioPostTarget::create([
                    'postId' => $post->id,
                    'accountId' => $t['account']->id,
                    'platform' => $t['account']->platform,
                    'status' => $when === 'draft' ? 'draft' : 'scheduled',
                    'caption' => $t['caption'],
                    'options' => $t['options'],
                    'scheduledAt' => $at,
                    'delete_status' => 'active',
                ]);
            }
        });

        if ($when === 'now') {
            $this->publishSoon();
        }
        $message = match ($when) {
            'now' => 'Posting now. Each platform\'s result shows here in a minute or two.',
            'draft' => 'Saved as a draft.',
            default => 'Scheduled for ' . $at->format('D, M j, g:i A') . '.',
        };

        return $this->ok(['id' => $post->id], $message);
    }

    /** cancel | retry (targetId) | delete | publishNow | duplicate */
    public function action(Request $request)
    {
        $post = StudioPost::active()->forUser($this->uid())->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $action = (string) $request->input('action');
        switch ($action) {
            case 'cancel':
                $this->stopExtensionPosts($post);
                $post->targets()->whereIn('status', ['scheduled', 'draft'])->update(['status' => 'canceled']);
                $post->update(['status' => $post->targets()->where('status', 'published')->exists() ? 'partial' : 'canceled']);

                return $this->ok(null, 'Canceled. Nothing more of it will be posted.');
            case 'retry':
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target || $target->status !== 'failed') {
                    return $this->fail('Only a failed platform can be tried again.');
                }
                StudioPublisher::retry($target);
                $post->forceFill(['status' => 'publishing'])->save();
                $this->publishSoon();

                return $this->ok(null, 'Trying ' . $target->account?->platformInfo()['label'] . ' again.');
            case 'publishNow':
                if (! in_array($post->status, ['scheduled', 'draft'], true)) {
                    return $this->fail('Only a scheduled post or a draft can be posted now.');
                }
                if (! $post->targets()->exists()) {
                    return $this->fail('Open the post and tick the accounts to post to first.');
                }
                $now = now('Asia/Manila');
                $post->targets()->whereIn('status', ['scheduled', 'draft'])->update(['status' => 'scheduled', 'scheduledAt' => $now]);
                $post->update(['status' => 'scheduled', 'scheduledAt' => $now]);
                $this->publishSoon();

                return $this->ok(null, 'Posting now.');
            case 'duplicate':
                $copy = $post->replicate(['publishedAt']);
                $copy->status = 'draft';
                $copy->scheduledAt = null;
                $copy->save();
                foreach ($post->targets as $t) {
                    $c = $t->replicate(['externalId', 'externalUrl', 'processing', 'lastError', 'publishedAt', 'nextCheckAt']);
                    $c->postId = $copy->id;
                    $c->status = 'draft';
                    $c->attempts = 0;
                    $c->scheduledAt = null;
                    $c->save();
                }

                return $this->ok(['id' => $copy->id], 'Copied as a draft.');
            case 'stopTarget':
            case 'markPosted':
                // a Facebook profile / Reddit post the Sharer extension makes (2026-12-09)
                $target = $post->targets()->where('id', (int) $request->input('targetId'))->first();
                if (! $target || ! in_array($target->platform, StudioExtensionPosts::PLATFORMS, true)) {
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
                $this->stopExtensionPosts($post);
                if ($post->targets()->whereIn('status', ['publishing', 'processing'])->exists()) {
                    return $this->fail('This post is going out right now. Wait a minute, then delete it.');
                }
                $post->targets()->update(['delete_status' => 'deleted']);
                $post->update(['delete_status' => 'deleted']);

                return $this->ok(null, 'Deleted. Posts already published stay on the platforms.');
        }

        return $this->fail('Unknown action.');
    }

    /** Waiting Facebook profile / Reddit posts taken back before the extension gets them (not the one it is posting). */
    private function stopExtensionPosts(StudioPost $post): void
    {
        $post->targets()->where('status', 'processing')->whereIn('platform', StudioExtensionPosts::PLATFORMS)->get()
            ->each(fn ($t) => StudioExtensionPosts::cancel($t));
    }

    /** ?account= — TikTok's own word on what this account may post (nickname, privacy choices). */
    public function tiktok(Request $request)
    {
        $account = StudioAccount::active()->where('platform', 'tiktok')->find((int) $request->query('account'));
        if (! $account) {
            return $this->fail('TikTok account not found.', 404);
        }
        try {
            return $this->ok((new \App\Services\Studio\Platforms\TiktokPlatform())->creatorInfo($account));
        } catch (\Throwable $e) {
            return $this->fail(\App\Services\Studio\StudioErrors::say($e, 'TikTok could not be asked right now (the error is in the server log). Try again.'), 502);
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
            } elseif (is_array($allowed)) {
                if (in_array((string) $value, $allowed, true)) {
                    $out[$key] = (string) $value;
                }
            } else {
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
            return $value ? Carbon::parse((string) $value)->timezone('Asia/Manila') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
