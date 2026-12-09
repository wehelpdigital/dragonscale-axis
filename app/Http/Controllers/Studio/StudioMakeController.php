<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPostPillar;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioPostLibrary;
use App\Services\Studio\StudioPostMaker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The AI post maker (/studio-make, 2026-12-09, the user: "you add an image
 * and select a company, and a prompt about what your post wants to be, it
 * creates or designs you a post ... 2 levels of options: design, and text
 * content per social media (you can rewrite with prompt for each) ... then it
 * generates you the different format of the selected one based on the
 * platform ... in the post library ... and then you have the option to
 * schedule it").
 *
 *   1. Brief: a photo (optional), the company, what the post is about.
 *   2. Pick: designs drawn in the browser from the AI's three ideas (two
 *      layouts each), and two captions per platform, each rewritable.
 *   3. Edit the chosen design's words, layout and photo.
 *   4. Formats: the file for each platform, and a reel (9:16 video, made in
 *      the browser by studio-reel.js), then saved as a Post library post
 *      (source "ai") to schedule from its page.
 */
class StudioMakeController extends StudioPostsController
{
    public function index(Request $request)
    {
        if (! $this->installed() || ! \Illuminate\Support\Facades\Schema::hasTable('studio_library_posts')) {
            return view('studio.not-installed');
        }
        $brands = $this->brands();
        $config = $this->designConfig() + [
            'companies' => $brands->map(fn (StudioBrand $b) => [
                'id' => $b->id,
                'key' => $b->brandKey,
                'name' => $b->name,
                'personal' => $b->isPersonal(),
                'files' => StudioPostLibrary::filePlatforms($b),
                'reels' => StudioPostLibrary::reelPlatforms($b),
                'captions' => $this->captionPlatforms($b),
            ])->values(),
            'platforms' => collect(StudioPostMaker::PLATFORMS)->mapWithKeys(fn ($k) => [$k => [
                'label' => ['facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube Shorts'][$k] ?? config('studio.platforms.' . $k . '.label', $k),
                'icon' => config('studio.platforms.' . $k . '.icon'),
                'color' => config('studio.platforms.' . $k . '.color'),
                'captionMax' => (int) config('studio.platforms.' . $k . '.captionMax', 2200),
            ]])->all(),
            'reelLabels' => self::REEL_LABELS,
            'fileSizes' => StudioPostLibrary::platforms(),
            'reelSize' => config('studio.library.reel_size'),
            'pillars' => $this->pillars(),
            'aiReady' => StudioPostMaker::available(),
            'preBrand' => $request->filled('brand') ? (int) $request->query('brand') : null,
            'prePhoto' => null,
        ];
        // ?photo=<id>: start from a photo of the library
        if ($request->filled('photo') && ($m = $this->ownMedia($request->query('photo'))) && $m->kind === 'image' && $m->status === 'ready') {
            $config['prePhoto'] = $m->toLibrary();
            $config['photos'][] = $m->toLibrary();
        }
        $config['routes'] += $this->postRoutes() + [
            'makeIdeas' => route('studio-make.ideas'),
            'makeCaptions' => route('studio-make.captions'),
            'makeSave' => route('studio-make.save'),
            'mediaFile' => route('studio-media.file'),
        ];

        return view('studio.make', ['config' => $config]);
    }

    /** {brandId, brief, mediaId?, language, more[]}: three post ideas. */
    public function ideas(Request $request)
    {
        $v = Validator::make($request->all(), [
            'brandId' => 'required|integer',
            'brief' => 'required|string|min:3|max:2000',
            'mediaId' => 'nullable|integer',
            'language' => 'nullable|in:taglish,english',
            'more' => 'nullable|array|max:12',
            'more.*' => 'nullable|string|max:300',
        ], ['brandId.required' => 'Pick the company.', 'brief.required' => 'Say what the post is about.', 'brief.min' => 'Say a little more about the post.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company.');
        }
        if (! StudioPostMaker::available()) {
            return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        }
        $photo = $this->photo($request->input('mediaId'));
        try {
            @set_time_limit(150);
            $out = StudioPostMaker::ideas($brand, (string) $request->input('brief'), $photo, (string) $request->input('language', 'taglish'), (array) $request->input('more', []));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The AI could not write the ideas just now (the error is in the server log). Try again.'));
        }

        return $this->ok($out);
    }

    /** {brandId, platform, brief, mediaId?, language, words{}, rewrite{text, how}?}: captions for one platform. */
    public function captions(Request $request)
    {
        $v = Validator::make($request->all(), [
            'brandId' => 'required|integer',
            'platform' => 'required|string|in:' . implode(',', StudioPostMaker::PLATFORMS),
            'brief' => 'required|string|min:3|max:2000',
            'mediaId' => 'nullable|integer',
            'language' => 'nullable|in:taglish,english',
            'words' => 'nullable|array',
            'rewrite' => 'nullable|array',
            'rewrite.text' => 'nullable|string|max:8000',
            'rewrite.how' => 'nullable|string|max:600',
        ], ['brief.required' => 'Say what the post is about.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company.');
        }
        if (! StudioPostMaker::available()) {
            return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        }
        $rewrite = $request->filled('rewrite.text') ? ['text' => (string) $request->input('rewrite.text'), 'how' => (string) $request->input('rewrite.how')] : null;
        try {
            @set_time_limit(150);
            $options = StudioPostMaker::captions($brand, (string) $request->input('platform'), (string) $request->input('brief'), $this->photo($request->input('mediaId')),
                (string) $request->input('language', 'taglish'), $rewrite, StudioPostLibrary::cleanWords($request->input('words')));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The AI could not write the caption just now (the error is in the server log). Try again.'));
        }

        return $this->ok(['platform' => (string) $request->input('platform'), 'options' => $options]);
    }

    /**
     * {brandId, pillarId, title, template, words{}, mediaId?, alt, brief, angle,
     * captions{platform: text}, reelMediaId?}: the chosen post into the Post
     * library, with a file per platform and, when made, its reel.
     */
    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'brandId' => 'required|integer',
            'pillarId' => 'required|integer',
            'title' => 'required|string|max:150',
            'template' => ['required', 'string', 'regex:/^[a-z0-9_]{2,40}$/'],
            'words' => 'required|array',
            'mediaId' => 'nullable|integer',
            'alt' => 'nullable|string|max:300',
            'brief' => 'nullable|string|max:2000',
            'angle' => 'nullable|string|max:300',
            'captions' => 'nullable|array',
            'captions.*' => 'nullable|string|max:65000',
            'reelMediaId' => 'nullable|integer',
        ], ['title.required' => 'Give the post a title (only you see it).', 'template.required' => 'Pick a design.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        $pillar = StudioPostPillar::active()->find((int) $request->input('pillarId'));
        if (! $brand || ! $pillar) {
            return $this->fail('Pick the company and the pillar.');
        }
        $words = StudioPostLibrary::cleanWords($request->input('words'));
        if (empty($words['headline']) && empty($words['quote'])) {
            return $this->fail('The post needs a headline (or a quote) on its picture.');
        }
        $photo = null;
        if ($request->filled('mediaId')) {
            $photo = $this->photo($request->input('mediaId'));
            if (! $photo) {
                return $this->fail('The photo is not in your library any more. Choose it again.');
            }
        }
        $reel = null;
        if ($request->filled('reelMediaId')) {
            $reel = $this->ownMedia($request->input('reelMediaId'));
            if (! $reel || $reel->kind !== 'video' || $reel->status !== 'ready') {
                return $this->fail('The reel did not reach your library. Make it again, or save without it.');
            }
        }
        $files = StudioPostLibrary::filePlatforms($brand);
        $reels = $reel ? StudioPostLibrary::reelPlatforms($brand) : [];
        if (! $files && ! $reels) {
            return $this->fail($brand->name . ' posts to no platform that takes photos. Tick its platforms in Studio > Settings first.');
        }
        $captions = [];
        foreach ((array) $request->input('captions', []) as $platform => $text) {
            $platform = (string) $platform;
            $text = trim((string) $text);
            $max = (int) config('studio.platforms.' . $platform . '.captionMax', 2200);
            if ($text !== '' && in_array($platform, StudioPostMaker::PLATFORMS, true)) {
                if (mb_strlen($text) > $max) {
                    return $this->fail(config('studio.platforms.' . $platform . '.label', $platform) . ': the caption is ' . mb_strlen($text) . ' characters; the most it takes is ' . $max . '.');
                }
                $captions[$platform] = $text;
            }
        }
        $brief = trim((string) $request->input('brief'));
        $angle = trim((string) $request->input('angle'));

        $post = DB::transaction(function () use ($brand, $pillar, $request, $words, $photo, $reel, $files, $reels, $captions, $brief, $angle) {
            $post = StudioLibraryPost::create([
                'usersId' => $this->uid(),
                'brandId' => $brand->id,
                'pillarId' => $pillar->id,
                'title' => mb_substr(trim((string) $request->input('title')), 0, 150),
                'template' => (string) $request->input('template'),
                'words' => $words,
                'thinking' => trim(($brief !== '' ? 'Made with the AI post maker from: "' . $brief . '"' : 'Made with the AI post maker.') . ($angle !== '' ? "\n\nWhy this idea: " . $angle : '')) ?: null,
                'sources' => [],
                'alt' => trim((string) $request->input('alt')) ?: null,
                'photoMediaId' => $photo?->id,
                'photo' => null,
                'source' => 'ai',
                'delete_status' => 'active',
            ]);
            if ($files) {
                StudioPostLibrary::makeFiles($post, array_merge($captions, StudioPostLibrary::derivedCaptions($captions, array_values(array_diff($files, array_keys($captions))), $post->title)), $files);
            }
            if ($reel && $reels) {
                StudioPostLibrary::makeReels($post, $reel->id, $reels, $captions);
            }

            return $post;
        });

        return $this->ok(['id' => $post->id, 'url' => route('studio-posts.item', ['id' => $post->id])], 'Saved to the Post library');
    }

    // ------------------------------------------------------------------

    /** The platforms the maker writes captions for: the photo files', then the reel's own (YouTube, TikTok). */
    private function captionPlatforms(StudioBrand $b): array
    {
        $out = array_values(array_intersect(StudioPostMaker::PLATFORMS, StudioPostLibrary::filePlatforms($b)));
        foreach (StudioPostLibrary::reelPlatforms($b) as $k) {
            if (! in_array($k, $out, true)) {
                $out[] = $k;
            }
        }

        return $out;
    }

    private function photo($id): ?StudioMedia
    {
        $m = $this->ownMedia($id);

        return $m && $m->kind === 'image' && $m->status === 'ready' ? $m : null;
    }
}
