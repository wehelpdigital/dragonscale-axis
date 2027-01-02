<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioProject;
use App\Services\Studio\StudioPostLibrary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The Post library (/studio-posts, 2026-12-07): every post an admin has made
 * or taken from the ready-made ones, by company and by pillar. A post is a
 * small project: its words, photo, thinking and sources, and one file per
 * platform with its own caption. A file opens in the Post designer (a design
 * project is made from it the first time) and is scheduled from the post's
 * page: the browser draws each file, saves it to the library and hands it to
 * the Scheduler (studio-scheduler-save).
 * 2026-12-14: a post may be "words only" (format: its files' captions go out
 * with no picture) or carry more photos after a file's drawn picture (the
 * file's mediaIds); its Schedule opens the Scheduler's composer with the
 * drawn pictures, the reel and the captions ready (studio-scheduler.js).
 */
class StudioPostsController extends StudioBaseController
{
    private const PAGE = 36;

    /** A file's name on the post page: the platform it is made for (a Facebook file also goes to a Facebook profile). */
    private const FILE_LABELS = ['facebook' => 'Facebook', 'linkedin' => 'LinkedIn'];

    /** A reel file's name (2026-12-09). */
    protected const REEL_LABELS = ['facebook' => 'Facebook Reels', 'instagram' => 'Instagram Reels', 'youtube' => 'YouTube Shorts', 'tiktok' => 'TikTok'];

    /** studio_library_posts.format / studio_library_files.mediaIds are there (2026-12-14 migration). */
    private static function wordsReady(): bool
    {
        static $ok = null;

        return $ok ??= Schema::hasColumn('studio_library_posts', 'format') && Schema::hasColumn('studio_library_files', 'mediaIds');
    }

    private function ready(): bool
    {
        return $this->installed() && Schema::hasTable('studio_library_posts') && Schema::hasColumn('studio_projects', 'kind');
    }

    public function index(Request $request)
    {
        if (! $this->ready()) {
            return view('studio.not-installed');
        }
        $uid = $this->uid();
        $brands = $this->brands();
        $starters = StudioPostLibrary::starterCounts();
        $counts = StudioLibraryPost::active()->forUser($uid)->select('brandId', DB::raw('count(*) as n'))->groupBy('brandId')->pluck('n', 'brandId');
        $seeded = StudioLibraryPost::forUser($uid)->whereNotNull('seedKey')->select('brandId', DB::raw('count(*) as n'))->groupBy('brandId')->pluck('n', 'brandId');

        $config = $this->designConfig() + [
            'companies' => $brands->map(fn (StudioBrand $b) => [
                'id' => $b->id,
                'key' => $b->brandKey,
                'name' => $b->name,
                'posts' => (int) ($counts[$b->id] ?? 0),
                'starters' => (int) ($starters[$b->brandKey] ?? 0),
                'loaded' => (int) ($seeded[$b->id] ?? 0),
                'files' => StudioPostLibrary::filePlatforms($b), // 2026-12-09: the files this company's posts have
            ])->values(),
            'filePlatforms' => collect(StudioPostLibrary::platforms())->map(fn ($size, $k) => [config('studio.platforms.' . $k . '.icon', 'bx-globe'), self::FILE_LABELS[$k] ?? config('studio.platforms.' . $k . '.label', $k)])->all(),
            'pillars' => $this->pillars(),
            'preBrand' => $request->filled('brand') ? (int) $request->query('brand') : null,
            'prePillar' => $request->filled('pillar') ? (int) $request->query('pillar') : null,
        ];
        $config['routes'] += $this->postRoutes();

        return view('studio.posts', ['config' => $config]);
    }

    /** GET ?brandId&pillarId&filter=all|new|scheduled|edited&q&page: a page of posts, the pillar counts, the photo progress. */
    public function data(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail('The Post library is not installed (php artisan migrate).');
        }
        $uid = $this->uid();
        $brandId = (int) $request->query('brandId');
        $this->syncStarter($uid, $brandId);
        $base = StudioLibraryPost::active()->forUser($uid)->where('brandId', $brandId);
        $q = (clone $base);
        $per = self::PAGE;
        if ($request->filled('pillarId')) {
            $q->where('pillarId', (int) $request->query('pillarId'));
            // the celebrations come in one go, so the page can put the next ones first
            if (StudioPostPillar::where('id', (int) $request->query('pillarId'))->value('pillarKey') === 'ph_celebrations') {
                $per = 120;
            }
        }
        $filter = (string) $request->query('filter', 'all');
        if ($filter === 'new') {
            $q->where('timesScheduled', 0);
        } elseif ($filter === 'scheduled') {
            $q->where('timesScheduled', '>', 0);
        } elseif ($filter === 'edited') {
            $q->whereIn('id', StudioLibraryFile::active()->forUser($uid)->whereNotNull('projectId')->select('postId'));
        }
        if ($request->filled('q')) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr(trim((string) $request->query('q')), 0, 80)) . '%';
            $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('words', 'like', $term));
        }
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $q)->count();
        $posts = $q->with(['files.project', 'reels', 'photoMedia'])->orderByRaw('timesScheduled > 0')->orderBy('id')
            ->skip(($page - 1) * $per)->take($per)->get();

        $pillarCounts = (clone $base)->select('pillarId', DB::raw('count(*) as n'))->groupBy('pillarId')->pluck('n', 'pillarId');
        $photos = (clone $base)->whereNull('photoMediaId')->whereNotNull('photo')->get(['id', 'photo'])
            ->groupBy(fn ($p) => (string) (((array) $p->photo)['status'] ?? 'none'))->map->count();

        return $this->ok([
            'posts' => $posts->map(fn ($p) => $this->card($p))->values(),
            'total' => $total,
            'page' => $page,
            'more' => $page * $per < $total,
            'counts' => ['all' => (int) $pillarCounts->sum()] + $pillarCounts->mapWithKeys(fn ($n, $id) => [(string) $id => (int) $n])->all(),
            'photos' => [
                'waiting' => (int) (($photos['pending'] ?? 0) + ($photos['fetching'] ?? 0)),
                'failed' => (int) ($photos['failed'] ?? 0),
            ],
            // ready-made posts ever added for this company (deleted ones too), so the page's banner stays right
            'loaded' => StudioLibraryPost::forUser($uid)->where('brandId', $brandId)->whereNotNull('seedKey')->count(),
        ]);
    }

    /**
     * Opening a company here keeps the admin's ready-made posts in step with
     * the files (2026-12-08): new ready-made posts are added on their own (an
     * empty library behind an "Add them" banner read as "the library is
     * empty"; deleted ones never come back), and once per change of the files
     * the untouched copies get the rewritten words and captions
     * (StudioPostLibrary::refreshStarter), untouched copies of posts the files
     * no longer have are taken away (retireStarter, 2026-12-24: John Tugare's
     * library written again under new keys) and the new ones are added.
     */
    private function syncStarter(int $uid, int $brandId): void
    {
        $brand = StudioBrand::active()->visibleTo($this->uid())->find($brandId);
        $count = $brand ? (int) (StudioPostLibrary::starterCounts()[$brand->brandKey] ?? 0) : 0;
        if (! $count) {
            return;
        }
        $have = StudioLibraryPost::forUser($uid)->where('brandId', $brandId)->whereNotNull('seedKey')->count();
        $synced = 'studio-library-synced-' . $uid . '-' . $brandId . '-' . StudioPostLibrary::stamp((string) $brand->brandKey);
        $changed = ! cache()->has($synced);
        $refresh = $have > 0 && $changed;
        if ($have >= $count && ! $changed) {
            return;
        }
        $lock = cache()->lock('studio-library-sync-' . $uid . '-' . $brandId, 180);
        if (! $lock->get()) {
            return; // another tab is on it right now
        }
        try {
            @set_time_limit(180);
            if ($refresh) {
                StudioPostLibrary::retireStarter($uid, $brand);
                StudioPostLibrary::refreshStarter($uid, $brand);
            }
            // adds only what is not there yet (a post the admin deleted never comes back)
            StudioPostLibrary::loadStarter($uid, $brand);
            cache()->forever($synced, true);
        } finally {
            $lock->release();
        }
    }

    /** GET ?id=: the post's own page (its files, captions, design, schedule). */
    public function item(Request $request)
    {
        if (! $this->ready()) {
            return view('studio.not-installed');
        }
        $post = $this->ownPost($request->query('id'));
        if (! $post) {
            return redirect()->route('studio-posts.index')->with('error', 'That post was not found.');
        }
        $post->load(['files.project', 'reels.media', 'photoMedia', 'brand', 'pillar']);
        // 2026-12-09: Pinterest / Reddit files for posts made before those came
        if ($post->brand && StudioPostLibrary::ensureFiles($post, $post->brand)) {
            $post->load(['files.project']);
        }
        $design = $this->designConfig($post);
        if ($request->boolean('json')) {
            // the page asks again when it gets the focus back (a design edited in another tab)
            return $this->ok(['post' => $this->full($post), 'photos' => $design['photos']]);
        }
        $brand = $post->brand;
        // 2026-12-09: accounts that take videos too (a reel goes to Facebook / Instagram Reels, YouTube Shorts, TikTok)
        $accounts = StudioAccount::active()->where('brandId', $post->brandId)->usableBy($this->uid())->get() // (2026-12-31) the admin's own LinkedIn
            ->filter(fn (StudioAccount $a) => ! \App\Services\Studio\Platforms\StudioPlatforms::isOff((string) $a->platform)
                && ((bool) ($a->platformInfo()['image'] ?? false) || (bool) ($a->platformInfo()['video'] ?? false)) && (! $brand || $brand->usesPlatform($a->platform)))
            ->map(fn (StudioAccount $a) => [
                'id' => $a->id,
                'platform' => $a->platform,
                'file' => StudioPostLibrary::fileFor($a->platform), // the file it posts (a Facebook profile posts the Facebook file)
                'label' => $a->platformInfo()['label'],
                'name' => $a->displayName(),
                'connected' => $a->status === 'connected',
                'image' => (bool) ($a->platformInfo()['image'] ?? false),
                'video' => (bool) ($a->platformInfo()['video'] ?? false),
            ])->values();
        $filePlatforms = $brand ? StudioPostLibrary::filePlatforms($brand) : array_keys(StudioPostLibrary::platforms());
        // the button under the company in Settings that connects each file's account
        $connect = [];
        foreach ($filePlatforms as $fp) {
            $uses = $brand ? array_values(array_filter($brand->platformKeys(), fn ($pk) => StudioPostLibrary::fileFor($pk) === $fp)) : [$fp];
            $connect[$fp] = match ($uses[0] ?? $fp) {
                'fbprofile' => 'My Facebook profile',
                'fbgroup' => 'Add a Facebook group',
                'facebook', 'instagram' => in_array('facebook', $uses, true) || ! $brand || $brand->usesPlatform('facebook') ? 'Facebook + Instagram' : 'Instagram',
                'linkedin_page' => 'LinkedIn Page',
                'linkedin' => 'LinkedIn profile',
                'reddit' => 'Add a subreddit',
                default => (string) config('studio.platforms.' . ($uses[0] ?? $fp) . '.label', $fp),
            };
        }

        $reelPlatforms = $brand ? StudioPostLibrary::reelPlatforms($brand) : [];
        $config = $design + [
            'post' => $this->full($post),
            'pillars' => $this->pillars(),
            'accounts' => $accounts,
            'reelPlatforms' => collect($reelPlatforms)->mapWithKeys(fn ($k) => [$k => [
                'label' => self::REEL_LABELS[$k] ?? config('studio.platforms.' . $k . '.label', $k),
                'icon' => config('studio.platforms.' . $k . '.icon'),
                'color' => config('studio.platforms.' . $k . '.color'),
                'captionMax' => (int) config('studio.platforms.' . $k . '.captionMax', 2200),
            ]])->all(),
            'reelSize' => config('studio.library.reel_size'),
            'platforms' => collect(config('studio.platforms'))->only($filePlatforms)
                ->map(fn ($p, $k) => ['label' => self::FILE_LABELS[$k] ?? $p['label'], 'icon' => $p['icon'], 'color' => $p['color'], 'captionMax' => $p['captionMax'], 'titleMax' => $p['titleMax'] ?? null,
                    // 2026-12-14: how many photos one post takes, and whether it takes words only
                    'images' => (int) ($p['images'] ?? 1), 'text' => (bool) ($p['text'] ?? false)])->all(),
            'fileSizes' => collect(StudioPostLibrary::platforms())->only($filePlatforms)->all(),
            'connect' => $connect,
        ];
        $config['routes'] += $this->postRoutes() + ['schedulerSave' => route('studio-scheduler.save'), 'schedulerShow' => route('studio-scheduler.show'), 'scheduler' => route('studio-scheduler.index')];

        return view('studio.post-item', ['config' => $config, 'post' => $post]);
    }

    /** {id, title, pillarId, words{}, thinking, sources[], alt, format?: picture|words, files: [{id, caption, mediaIds?: [more photos]}]} */
    public function save(Request $request)
    {
        $post = $this->ownPost($request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'title' => 'required|string|max:150',
            'pillarId' => 'required|integer',
            'words' => 'nullable|array',
            'thinking' => 'nullable|string|max:4000',
            'sources' => 'nullable|array|max:12',
            'sources.*' => 'nullable|string|max:500',
            'alt' => 'nullable|string|max:300',
            'files' => 'nullable|array',
            'files.*.id' => 'required|integer',
            'files.*.caption' => 'nullable|string|max:65000',
            'format' => 'nullable|in:picture,words',
            'files.*.mediaIds' => 'nullable|array|max:19',
            'files.*.mediaIds.*' => 'integer',
        ], ['title.required' => 'Give the post a title (only you see it).', 'files.*.mediaIds.max' => 'A file can have 19 more photos at most.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if (! StudioPostPillar::active()->where('id', (int) $request->input('pillarId'))->exists()) {
            return $this->fail('Pick one of the pillars.');
        }
        $words = StudioPostLibrary::cleanWords($request->input('words'));
        if (empty($words['headline']) && empty($words['quote'])) {
            return $this->fail('The post needs a headline (or a quote) on its picture.');
        }
        DB::transaction(function () use ($post, $request, $words) {
            $post->update([
                'title' => trim((string) $request->input('title')),
                'pillarId' => (int) $request->input('pillarId'),
                'words' => $words,
                'thinking' => trim((string) $request->input('thinking')) ?: null,
                'sources' => array_values(array_filter(array_map(fn ($s) => trim((string) $s), (array) $request->input('sources', [])))),
                'alt' => trim((string) $request->input('alt')) ?: null,
            ] + (self::wordsReady() && $request->filled('format') ? ['format' => (string) $request->input('format')] : []));
            foreach ((array) $request->input('files', []) as $f) {
                $fields = ['caption' => trim((string) ($f['caption'] ?? '')) ?: null, 'updated_at' => now('Asia/Manila')];
                if (self::wordsReady() && array_key_exists('mediaIds', $f)) {
                    // more photos after the drawn picture: only the admin's own finished photos, in the order given
                    $want = array_values(array_unique(array_map('intval', (array) $f['mediaIds'])));
                    $ok = $want ? StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->where('kind', 'image')->whereIn('id', $want)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
                    $list = array_values(array_filter($want, fn ($id) => in_array($id, $ok, true)));
                    $fields['mediaIds'] = $list ? json_encode($list) : null;
                }
                StudioLibraryFile::active()->forUser($this->uid())->where('postId', $post->id)->where('id', (int) $f['id'])->update($fields);
            }
        });
        // 2026-12-18: a post tagged Custom keeps its captions as they are now, for the AI writer
        if ($post->custom ?? false) {
            try {
                \App\Services\Studio\StudioVoice::syncLibrary($post->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), 'Saved');
    }

    /** {brandId, pillarId, title?, headline?, platforms[]?}: a new post of your own. */
    public function create(Request $request)
    {
        $v = Validator::make($request->all(), [
            'brandId' => 'required|integer',
            'pillarId' => 'required|integer',
            'title' => 'nullable|string|max:150',
            'headline' => 'nullable|string|max:240',
            'platforms' => 'nullable|array',
            'platforms.*' => 'string|max:20',
        ], ['brandId.required' => 'Pick the company.', 'pillarId.required' => 'Pick the pillar.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId'));
        $pillar = StudioPostPillar::active()->find((int) $request->input('pillarId'));
        if (! $brand || ! $pillar) {
            return $this->fail('Pick the company and the pillar.');
        }
        $offered = StudioPostLibrary::filePlatforms($brand);
        $platforms = array_values(array_intersect((array) $request->input('platforms', $offered), $offered));
        if (! $platforms) {
            return $this->fail('Tick at least one platform.');
        }
        $headline = trim((string) $request->input('headline'));
        $isQuote = $pillar->pillarKey === 'quotes';
        $n = StudioLibraryPost::forUser($this->uid())->where('brandId', $brand->id)->where('pillarId', $pillar->id)->count() + 1;
        $post = DB::transaction(function () use ($brand, $pillar, $platforms, $headline, $isQuote, $request, $n) {
            $post = StudioLibraryPost::create([
                'usersId' => $this->uid(),
                'brandId' => $brand->id,
                'pillarId' => $pillar->id,
                'title' => mb_substr(trim((string) $request->input('title')) ?: ($headline !== '' ? str_replace('*', '', $headline) : $pillar->name . ' post'), 0, 150),
                'template' => StudioPostLibrary::templateFor($pillar->pillarKey, $n, (string) $brand->brandKey),
                'words' => $isQuote ? ['quote' => $headline ?: 'A line worth saving.', 'name' => $brand->name] : ['headline' => $headline ?: 'Your *headline* here'],
                'source' => 'manual',
                'delete_status' => 'active',
            ]);
            StudioPostLibrary::makeFiles($post, [], $platforms);

            return $post;
        });

        return $this->ok(['id' => $post->id, 'url' => route('studio-posts.item', ['id' => $post->id])], 'Post created');
    }

    /**
     * delete | duplicate | design (fileId, doc) | resetDesign (fileId) |
     * scheduled (media {fileId: mediaId}, postFor {fileId: studio post id}) | retryPhoto |
     * setPhoto (mediaId) | template (template) | addFile (platform) | removeFile (fileId)
     */
    public function action(Request $request)
    {
        $post = $this->ownPost($request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $action = (string) $request->input('action');
        switch ($action) {
            case 'custom':
                // 2026-12-18: "Custom": the admin wrote this post; its captions go into the AI writer's library
                if (! \App\Services\Studio\StudioVoice::installed() || ! \Illuminate\Support\Facades\Schema::hasColumn('studio_library_posts', 'custom')) {
                    return $this->fail('Run the database update first (php artisan migrate).');
                }
                $on = $request->boolean('on');
                $post->update(['custom' => $on]);
                $kept = \App\Services\Studio\StudioVoice::syncLibrary($post->fresh());

                return $this->ok(['custom' => $on, 'kept' => $kept], $on
                    ? ($kept ? 'Tagged Custom: its ' . ($kept === 1 ? 'caption is' : $kept . ' captions are') . ' in My writing, for the AI writer to learn from.' : 'Tagged Custom. Its captions are too short to learn from yet: write them, then save.')
                    : 'No longer Custom: its captions left My writing.');

            case 'delete':
                $post->update(['delete_status' => 'deleted']);

                return $this->ok(null, 'Post deleted. Its designs stay in your Studio projects.');

            case 'duplicate':
                $copy = DB::transaction(function () use ($post) {
                    $copy = $post->replicate(['seedKey', 'timesScheduled', 'lastScheduledAt']);
                    $copy->fill(['title' => mb_substr('Copy of ' . $post->title, 0, 150), 'source' => 'copy', 'timesScheduled' => 0, 'seedKey' => null])->save();
                    foreach ($post->files as $f) {
                        StudioLibraryFile::create([
                            'usersId' => $copy->usersId, 'postId' => $copy->id, 'platform' => $f->platform, 'kind' => 'photo', 'sizeKey' => $f->sizeKey,
                            'caption' => $f->caption, 'sortOrder' => $f->sortOrder, 'delete_status' => 'active',
                        ]);
                    }
                    // the reel is the same video: the copy points at it too
                    foreach ($post->reels as $f) {
                        StudioLibraryFile::create([
                            'usersId' => $copy->usersId, 'postId' => $copy->id, 'platform' => $f->platform, 'kind' => 'reel', 'sizeKey' => $f->sizeKey,
                            'caption' => $f->caption, 'mediaId' => $f->mediaId, 'sortOrder' => $f->sortOrder, 'delete_status' => 'active',
                        ]);
                    }

                    return $copy;
                });

                return $this->ok(['id' => $copy->id, 'url' => route('studio-posts.item', ['id' => $copy->id])], 'Copied. The copy has its own words, captions and designs.');

            case 'design':
                $file = $this->ownFile($post, $request->input('fileId'));
                if (! $file) {
                    return $this->fail('That file was not found.', 404);
                }
                $project = $file->projectId ? $this->ownProject($file->projectId) : null;
                if (! $project) {
                    $size = config('studio.design_sizes.' . $file->sizeKey);
                    $doc = json_decode((string) $request->input('doc'), true);
                    if (! $size || ! is_array($doc) || ! is_array($doc['layers'] ?? null) || strlen((string) $request->input('doc')) > StudioProject::MAX_TIMELINE_BYTES) {
                        return $this->fail('The design could not be made. Reload the page and try again.');
                    }
                    $label = config('studio.platforms.' . $file->platform . '.label', $file->platform);
                    $project = StudioProject::create([
                        'usersId' => $this->uid(),
                        'kind' => 'design',
                        'brandId' => $post->brandId,
                        'themeId' => $post->brand?->themeId,
                        'name' => mb_substr($post->title . ' · ' . $label, 0, 150),
                        'presetKey' => $file->sizeKey,
                        'width' => $size['width'],
                        'height' => $size['height'],
                        'fps' => 30,
                        'timeline' => json_encode($doc),
                        'durationMs' => 0,
                        'delete_status' => 'active',
                    ]);
                    $file->update(['projectId' => $project->id]);
                }

                return $this->ok(['projectId' => $project->id, 'url' => $project->openUrl()], 'Opening the Post designer');

            case 'resetDesign':
                $file = $this->ownFile($post, $request->input('fileId'));
                if (! $file) {
                    return $this->fail('That file was not found.', 404);
                }
                $file->update(['projectId' => null]);

                return $this->ok(null, 'This file is drawn from the post\'s words again. The edited design stays in your Studio projects.');

            case 'scheduled':
                // after the browser handed the files to the Scheduler: media {fileId: mediaId}, postFor {fileId: studio post id}
                $media = (array) $request->input('media', []);
                $postFor = (array) $request->input('postFor', []);
                $now = now('Asia/Manila');
                $n = 0;
                foreach ($post->files->concat($post->reels) as $f) {
                    if (! isset($postFor[$f->id])) {
                        continue;
                    }
                    $mediaId = (int) ($media[$f->id] ?? 0);
                    $sp = StudioPost::active()->forUser($this->uid())->find((int) $postFor[$f->id]);
                    $f->update([
                        'mediaId' => $mediaId && $this->ownMedia($mediaId) ? $mediaId : $f->mediaId,
                        'lastPostId' => $sp?->id ?: $f->lastPostId,
                        'lastScheduledAt' => $now,
                    ]);
                    $n++;
                }
                if ($n) {
                    $post->forceFill(['timesScheduled' => (int) $post->timesScheduled + 1, 'lastScheduledAt' => $now])->save();
                }

                return $this->ok($this->full($post->fresh(['files.project', 'reels.media', 'photoMedia', 'pillar'])), 'Scheduled');

            case 'retryPhoto':
                $photo = (array) $post->photo;
                if (! $photo || empty($photo['url'])) {
                    return $this->fail('This post has no free photo to copy. Choose one from your library.');
                }
                $photo['status'] = 'pending';
                $photo['tries'] = 0;
                unset($photo['nextAt'], $photo['error'], $photo['busy']);
                $post->update(['photo' => $photo, 'photoMediaId' => null]);
                $result = StudioPostLibrary::fetchPhotos(1, $this->uid());

                return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), $result['done'] ? 'Photo copied into your library.' : 'Trying again in a few minutes.');

            case 'setPhoto':
                $media = $this->ownMedia($request->input('mediaId'));
                if (! $media || $media->kind !== 'image' || $media->status !== 'ready') {
                    return $this->fail('Pick a photo from your library.');
                }
                $photo = (array) $post->photo;
                // a photo of your own: the free photo's credit no longer applies
                $post->update(['photoMediaId' => $media->id, 'photo' => $photo ? ['status' => 'replaced', 'was' => $photo] : null]);

                return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), 'Photo changed');

            case 'template':
                $tpl = (string) $request->input('template');
                if (! preg_match('/^[a-z0-9_]{2,40}$/', $tpl)) {
                    return $this->fail('Pick one of the layouts.');
                }
                $post->update(['template' => $tpl]);

                return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), 'Layout changed');

            case 'reel':
                // 2026-12-09: the reel made in the browser from the post's design (a 9:16 MP4 in the library)
                $media = $this->ownMedia($request->input('mediaId'));
                if (! $media || $media->kind !== 'video' || $media->status !== 'ready') {
                    return $this->fail('The reel did not reach your library. Make it again.');
                }
                $platforms = $post->brand ? StudioPostLibrary::reelPlatforms($post->brand) : [];
                if (! $platforms) {
                    return $this->fail(($post->brand?->name ?: 'This company') . ' posts to none of Facebook, Instagram, YouTube or TikTok, which take reels. Tick one under the company in Studio > Settings first.');
                }
                $captions = array_map(fn ($c) => mb_substr(trim((string) $c), 0, 65000), (array) $request->input('captions', []));
                StudioPostLibrary::makeReels($post, $media->id, $platforms, $captions);

                return $this->ok($this->full($post->fresh(['files.project', 'reels.media', 'photoMedia', 'pillar'])), 'Reel saved');

            case 'removeReel':
                StudioLibraryFile::active()->forUser($this->uid())->where('postId', $post->id)->where('kind', 'reel')->update(['delete_status' => 'deleted', 'updated_at' => now('Asia/Manila')]);

                return $this->ok($this->full($post->fresh(['files.project', 'reels.media', 'photoMedia', 'pillar'])), 'Reel removed. The video stays in your Studio library.');

            case 'addFile':
                $platform = (string) $request->input('platform');
                if (! in_array($platform, $post->brand ? StudioPostLibrary::filePlatforms($post->brand) : array_keys(StudioPostLibrary::platforms()), true)) {
                    return $this->fail('Pick one of the company\'s platforms.');
                }
                if ($post->files->contains('platform', $platform)) {
                    return $this->fail('This post already has a file for that platform.');
                }
                StudioPostLibrary::makeFiles($post, [], [$platform]);

                return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), 'File added');

            case 'removeFile':
                $file = $this->ownFile($post, $request->input('fileId'));
                if (! $file) {
                    return $this->fail('That file was not found.', 404);
                }
                if ($post->files->count() <= 1) {
                    return $this->fail('A post keeps at least one file.');
                }
                $file->update(['delete_status' => 'deleted']);

                return $this->ok($this->full($post->fresh(['files.project', 'photoMedia', 'pillar'])), 'File removed');
        }

        return $this->fail('Unknown action.');
    }

    /** {brandId}: the company's ready-made posts into your library. */
    public function starter(Request $request)
    {
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company.', 404);
        }
        @set_time_limit(180);
        $result = StudioPostLibrary::loadStarter($this->uid(), $brand);
        if (! $result['added']) {
            return $this->fail($result['skipped'] ? 'These posts are already in your library.' : 'There are no ready-made posts for ' . $brand->name . ' yet.');
        }

        return $this->ok($result, $result['added'] . ' posts added for ' . $brand->name . '. Their photos are being copied into your library.');
    }

    /** A few waiting photos into the library (the page calls this while it is open). */
    public function photos(Request $request)
    {
        @set_time_limit(150);

        return $this->ok(StudioPostLibrary::fetchPhotos(max(1, (int) config('studio.library.photo_batch', 6)), $this->uid()));
    }

    /** {op: add | rename | delete, id?, name?, color?, icon?, description?}: the pillars (shared by every admin). */
    public function pillar(Request $request)
    {
        $op = (string) $request->input('op');
        $v = Validator::make($request->all(), [
            'name' => 'required_unless:op,delete|nullable|string|max:60',
            'description' => 'nullable|string|max:255',
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'icon' => ['nullable', 'regex:/^bxs?-[a-z0-9-]{1,36}$/'],
        ], ['name.required_unless' => 'Name the pillar.']);
        if ($v->fails() || ! in_array($op, ['add', 'rename', 'delete'], true)) {
            return $this->fail($v->errors()->first() ?: 'Unknown change.');
        }
        if ($op === 'add') {
            $key = Str::slug((string) $request->input('name'), '_') ?: 'pillar';
            $key = mb_substr($key, 0, 30);
            $base = $key;
            $i = 2;
            while (StudioPostPillar::where('pillarKey', $key)->exists()) {
                $key = $base . '_' . $i++;
            }
            StudioPostPillar::create([
                'usersId' => $this->uid(),
                'pillarKey' => $key,
                'name' => trim((string) $request->input('name')),
                'description' => trim((string) $request->input('description')) ?: null,
                'icon' => $request->input('icon') ?: 'bx-purchase-tag',
                'color' => $request->input('color') ?: '#556ee6',
                'sortOrder' => (int) StudioPostPillar::max('sortOrder') + 1,
                'delete_status' => 'active',
            ]);

            return $this->ok($this->pillars(), 'Pillar added');
        }
        $pillar = StudioPostPillar::active()->find((int) $request->input('id'));
        if (! $pillar) {
            return $this->fail('That pillar was not found.', 404);
        }
        if ($op === 'rename') {
            $fields = ['name' => trim((string) $request->input('name'))];
            if ($request->has('description')) {
                $fields['description'] = trim((string) $request->input('description')) ?: null;
            }
            if ($request->filled('color')) {
                $fields['color'] = $request->input('color');
            }
            if ($request->filled('icon')) {
                $fields['icon'] = $request->input('icon');
            }
            $pillar->update($fields);

            return $this->ok($this->pillars(), 'Pillar saved');
        }
        if (StudioLibraryPost::active()->where('pillarId', $pillar->id)->exists()) {
            return $this->fail('Posts are filed under this pillar. Move or delete them first.');
        }
        $pillar->update(['delete_status' => 'deleted']);

        return $this->ok($this->pillars(), 'Pillar deleted');
    }

    // ------------------------------------------------------------------

    private function ownPost($id): ?StudioLibraryPost
    {
        return $id ? StudioLibraryPost::active()->forUser($this->uid())->where('id', (int) $id)->first() : null;
    }

    private function ownFile(StudioLibraryPost $post, $id): ?StudioLibraryFile
    {
        return $id ? StudioLibraryFile::active()->forUser($this->uid())->where('postId', $post->id)->where('id', (int) $id)->first() : null;
    }

    protected function pillars(): array
    {
        return StudioPostPillar::active()->ordered()->get()->map->toClient()->values()->all();
    }

    protected function postRoutes(): array
    {
        return [
            'posts' => route('studio-posts.index'),
            'postsData' => route('studio-posts.data'),
            'postsItem' => route('studio-posts.item'),
            'postsSave' => route('studio-posts.save'),
            'postsCreate' => route('studio-posts.create'),
            'postsAction' => route('studio-posts.action'),
            'postsStarter' => route('studio-posts.starter'),
            'postsPhotos' => route('studio-posts.photos'),
            'postsPillar' => route('studio-posts.pillar'),
            'design' => route('studio-design.index'),
            'make' => route('studio-make.index'),
        ];
    }

    /**
     * What the Post designer's drawing code needs (the companies' looks, the
     * fonts, the photos in use). With a post: its photo and the photos its
     * edited designs use, at full size.
     */
    protected function designConfig(?StudioLibraryPost $post = null): array
    {
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->with('theme')->get()->map(fn (StudioBrand $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'website' => $b->website ? preg_replace('#^https?://(www\.)?#', '', rtrim($b->website, '/')) : '',
            'hashtags' => (string) $b->defaultHashtags,
            'themeId' => $b->themeId,
            'logoUrl' => $b->logoUrl(),
            'initials' => $b->initials(),
        ])->values();
        $photos = [];
        if ($post) {
            $ids = array_filter([$post->photoMediaId]);
            foreach ($post->files as $f) {
                if ($f->project) {
                    $ids = array_merge($ids, self::docMedia($f->project->timelineArray()));
                }
            }
            $photos = StudioMedia::active()->forUser($this->uid())->whereIn('id', array_unique($ids))->get()->map->toLibrary()->values()->all();
        }

        return array_merge($this->vendor(), [
            'project' => null,
            'brands' => $brands,
            'themes' => $this->themes()->map->toEditor()->values(),
            'sizes' => config('studio.design_sizes'),
            'fonts' => config('studio.fonts'),
            'photos' => $photos,
            'routes' => $this->routes() + ['design' => route('studio-design.index')],
            'ai' => ['image' => [], 'text' => false],
        ]);
    }

    /** The media ids a design document uses (its background and photo boxes). */
    public static function docMedia(array $doc): array
    {
        $ids = [];
        if (! empty($doc['bg']['mediaId'])) {
            $ids[] = (int) $doc['bg']['mediaId'];
        }
        foreach ((array) ($doc['layers'] ?? []) as $L) {
            if (is_array($L) && ! empty($L['mediaId'])) {
                $ids[] = (int) $L['mediaId'];
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** A post on the grid. */
    protected function card(StudioLibraryPost $p): array
    {
        $first = $p->files->first();
        $edited = $p->files->first(fn ($f) => $f->project && $f->project->delete_status === 'active');

        return [
            'id' => $p->id,
            'pillarId' => $p->pillarId,
            'title' => $p->title,
            'template' => $p->template,
            'words' => (array) $p->words,
            'source' => $p->source,
            'photo' => $this->photo($p, true),
            'platforms' => $p->files->pluck('platform')->filter(fn ($k) => array_key_exists($k, StudioPostLibrary::platforms()))->values(),
            'sizeKey' => $first?->sizeKey ?: 'ig_portrait',
            'editedThumb' => $first && $first->project && $first->project->delete_status === 'active' ? $first->project->thumbUrl() : null,
            'edited' => (bool) $edited,
            'timesScheduled' => (int) $p->timesScheduled,
            'lastScheduledAt' => optional($p->lastScheduledAt)->format('M j, Y'),
            'occasion' => StudioPostLibrary::occasion($p->occasion),
            'reel' => $p->relationLoaded('reels') ? $p->reels->isNotEmpty() : false,
            'format' => $p->format ?: 'picture',
            'url' => route('studio-posts.item', ['id' => $p->id]),
        ];
    }

    /** Everything about a post, for its page. */
    protected function full(StudioLibraryPost $p): array
    {
        $p->loadMissing('reels.media');
        $postIds = $p->files->concat($p->reels)->pluck('lastPostId')->filter()->unique()->values();
        $statuses = $postIds->isEmpty() ? collect() : StudioPost::whereIn('id', $postIds)->get(['id', 'status', 'scheduledAt'])->keyBy('id');
        // the more photos each file carries (2026-12-14)
        $extraIds = $p->files->flatMap(fn ($f) => array_map('intval', (array) $f->mediaIds))->unique()->values();
        $extras = $extraIds->isEmpty() ? collect() : StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->whereIn('id', $extraIds)->get()->keyBy('id');

        return [
            'id' => $p->id,
            'brandId' => $p->brandId,
            'pillarId' => $p->pillarId,
            'title' => $p->title,
            'template' => $p->template ?: 'libtop',
            'words' => (array) $p->words,
            'thinking' => (string) $p->thinking,
            'sources' => array_values((array) $p->sources),
            'alt' => (string) $p->alt,
            'source' => $p->source,
            'seedKey' => $p->seedKey,
            'occasion' => StudioPostLibrary::occasion($p->occasion),
            'photo' => $this->photo($p, false),
            'format' => $p->format ?: 'picture',
            'custom' => (bool) ($p->custom ?? false), // 2026-12-18: the admin wrote it (the AI writer learns from it)
            'timesScheduled' => (int) $p->timesScheduled,
            'lastScheduledAt' => optional($p->lastScheduledAt)->format('M j, Y g:i A'),
            'files' => $p->files->filter(fn (StudioLibraryFile $f) => in_array($f->platform, $p->brand ? StudioPostLibrary::filePlatforms($p->brand) : array_keys(StudioPostLibrary::platforms()), true))->map(function (StudioLibraryFile $f) use ($statuses, $extras) {
                $project = $f->project && $f->project->delete_status === 'active' ? $f->project : null;
                $last = $f->lastPostId ? $statuses->get($f->lastPostId) : null;
                $more = array_values(array_filter(array_map(fn ($id) => $extras->get((int) $id), (array) $f->mediaIds)));

                return [
                    'id' => $f->id,
                    'platform' => $f->platform,
                    'sizeKey' => $f->sizeKey,
                    'caption' => (string) $f->caption,
                    'projectId' => $project?->id,
                    'projectUrl' => $project?->openUrl(),
                    'doc' => $project ? ($project->timelineArray() ?: null) : null,
                    'mediaId' => $f->mediaId,
                    'mediaIds' => array_map(fn ($m) => $m->id, $more),
                    'extras' => array_map(fn ($m) => $m->toLibrary(), $more),
                    'lastPost' => $last ? [
                        'id' => $last->id,
                        'status' => $last->status,
                        'at' => optional($last->scheduledAt)->format('M j, Y g:i A'),
                        // opens the post's window on the Scheduler (2026-12-14: was its JSON)
                        'url' => route('studio-scheduler.index', ['post' => $last->id]),
                    ] : null,
                    'lastScheduledAt' => optional($f->lastScheduledAt)->format('M j, Y g:i A'),
                ];
            })->values(),
            'reel' => $this->reel($p, $statuses),
        ];
    }

    /** The post's reel (2026-12-09): its video and a file per platform with its caption, or null. */
    private function reel(StudioLibraryPost $p, $statuses): ?array
    {
        $allowed = $p->brand ? StudioPostLibrary::reelPlatforms($p->brand) : (array) config('studio.library.reels', []);
        $files = $p->reels->filter(fn (StudioLibraryFile $f) => in_array($f->platform, $allowed, true));
        $m = optional($files->first())->media;
        if (! $files->count() || ! $m || $m->delete_status !== 'active' || $m->status !== 'ready') {
            return null;
        }
        $meta = (array) $m->meta;

        return [
            'mediaId' => $m->id,
            'url' => $m->fileUrl(),
            'thumb' => $m->thumbUrl(),
            'duration' => $m->durationSeconds(),
            'width' => $m->width,
            'height' => $m->height,
            'credits' => array_values(array_filter((array) ($meta['attributions'] ?? []), 'is_string')),
            'files' => $files->map(function (StudioLibraryFile $f) use ($statuses) {
                $last = $f->lastPostId ? $statuses->get($f->lastPostId) : null;

                return [
                    'id' => $f->id,
                    'platform' => $f->platform,
                    'caption' => (string) $f->caption,
                    'lastPost' => $last ? [
                        'id' => $last->id,
                        'status' => $last->status,
                        'at' => optional($last->scheduledAt)->format('M j, Y g:i A'),
                        'url' => route('studio-scheduler.index', ['post' => $last->id]),
                    ] : null,
                    'lastScheduledAt' => optional($f->lastScheduledAt)->format('M j, Y g:i A'),
                ];
            })->values(),
        ];
    }

    /** The post's photo: its library copy, where it came from and its credit. */
    private function photo(StudioLibraryPost $p, bool $small): array
    {
        $info = (array) $p->photo;
        if (($info['status'] ?? '') === 'replaced') {
            $info = [];
        }
        $m = $p->photoMedia && $p->photoMedia->delete_status === 'active' && $p->photoMedia->status === 'ready' ? $p->photoMedia : null;

        return [
            'status' => $m ? 'ready' : (string) ($info['status'] ?? 'none'),
            'mediaId' => $m?->id,
            'url' => $m ? ($small ? ($m->thumbUrl() ?: $m->fileUrl()) : $m->fileUrl()) : null,
            'thumb' => $m?->thumbUrl(),
            'provider' => $info['provider'] ?? null,
            'title' => $info['title'] ?? null,
            'creator' => $info['creator'] ?? null,
            'pageUrl' => $info['pageUrl'] ?? null,
            'license' => $info ? StudioPostLibrary::licenseLabel($info) : null,
            'licenseUrl' => $info['licenseUrl'] ?? null,
            'credit' => $info['credit'] ?? null,
            'needsCredit' => $info ? StudioPostLibrary::needsCredit($info) : false,
            'error' => $info['error'] ?? null,
        ];
    }
}
