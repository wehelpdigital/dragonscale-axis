<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryPost;
use App\Models\StudioPost;
use App\Models\StudioVoiceSample;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioVoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Studio > My writing (2026-12-18): the AI writer's library of the admin's own posts. Posts
 * tagged "Custom" in the Scheduler or the Post library land here, and posts can be pasted by
 * hand; the AI reads them (StudioVoice) and every caption it writes follows them. The page
 * shows what the AI learned, every post it learns from, and lets any of them go.
 */
class StudioWritingController extends StudioBaseController
{
    public function index()
    {
        if (! $this->installed() || ! StudioVoice::installed()) {
            return view('studio.not-installed');
        }
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->get();

        return view('studio.writing', [
            'brands' => $brands,
            'pageData' => [
                'routes' => [
                    'data' => route('studio-writing.data'),
                    'save' => route('studio-writing.save'),
                    'action' => route('studio-writing.action'),
                    'scheduler' => route('studio-scheduler.index'),
                    'postsItem' => route('studio-posts.item'),
                ],
                'brands' => $brands->map(fn (StudioBrand $b) => ['id' => $b->id, 'name' => $b->name, 'personal' => $b->isPersonal()])->values(),
                'platforms' => collect(StudioPlatforms::offered())->map(fn ($p, $k) => ['key' => $k, 'label' => $p['label'], 'icon' => $p['icon'], 'color' => $p['color']])->values(),
                'sources' => StudioVoiceSample::SOURCES,
                'min' => StudioVoice::MIN_FOR_NOTES,
                'ai' => StudioText::available(),
                'settings' => route('studio-settings.index'),
            ],
        ]);
    }

    /** ?brand= → {samples: [...], notes, stale, count, byBrand} */
    public function data(Request $request)
    {
        $uid = $this->uid();
        $brandId = $request->filled('brand') ? (int) $request->query('brand') : null;
        $all = StudioVoiceSample::active()->forUser($uid);
        $rows = (clone $all)->when($brandId, fn ($q) => $q->where('brandId', $brandId))->orderByDesc('id')->limit(300)->get();
        $brands = StudioBrand::whereIn('id', $rows->pluck('brandId')->filter()->unique())->get()->keyBy('id');
        $posts = StudioPost::whereIn('id', $rows->where('source', 'post')->pluck('sourceId')->filter())->where('usersId', $uid)->get(['id', 'title', 'caption', 'scheduledAt', 'delete_status'])->keyBy('id');
        $library = StudioLibraryPost::whereIn('id', $rows->where('source', 'library')->pluck('sourceId')->filter())->where('usersId', $uid)->get(['id', 'title', 'delete_status'])->keyBy('id');

        $samples = $rows->map(function (StudioVoiceSample $s) use ($brands, $posts, $library) {
            $b = $s->brandId ? $brands->get($s->brandId) : null;
            $from = null;
            if ($s->source === 'comment' && $s->platform === 'linkedin' && \Illuminate\Support\Facades\Route::has('linkedin-comments.index')) {
                // (2026-12-31) a reply approved on LinkedIn > Comments
                $from = ['label' => 'LinkedIn comments', 'url' => route('linkedin-comments.index', ['tab' => 'replied'])];
            } elseif ($s->source === 'comment' && $s->sourceId && \Illuminate\Support\Facades\Route::has('fb-comments.index')) {
                $from = ['label' => 'Comments manager', 'url' => route('fb-comments.index', ['id' => $s->sourceId])];
            } elseif ($s->source === 'post' && ($p = $posts->get($s->sourceId)) && $p->delete_status === 'active') {
                $from = ['label' => $p->title ?: 'Scheduler post', 'url' => route('studio-scheduler.index') . '?post=' . $p->id];
            } elseif ($s->source === 'library' && ($p = $library->get($s->sourceId)) && $p->delete_status === 'active') {
                $from = ['label' => $p->title ?: 'Post library post', 'url' => route('studio-posts.item') . '?id=' . $p->id];
            }

            return [
                'id' => $s->id,
                'brandId' => $s->brandId,
                'brand' => $b ? $b->name : null,
                'platform' => $s->platform,
                'text' => $s->text,
                // (2026-12-29) a comment reply: the comment it answered (and its post)
                'context' => $s->source === 'comment' ? $s->context : null,
                'words' => (int) $s->words,
                'source' => $s->source,
                'sourceLabel' => StudioVoiceSample::SOURCES[$s->source] ?? $s->source,
                'from' => $from,
                'at' => optional($s->created_at)->format('M j, Y'),
            ];
        })->values();

        $notes = StudioVoice::notes($uid);
        $talk = StudioVoice::commentNotes($uid);

        return $this->ok([
            'samples' => $samples,
            'count' => (clone $all)->count(),
            'notes' => $notes ? ['text' => $notes['text'], 'at' => $notes['at'] ? date('M j, Y g:i A', strtotime($notes['at'])) : null, 'from' => $notes['from']] : null,
            'stale' => StudioVoice::stale($uid),
            'commentNotes' => $talk ? ['text' => $talk['text'], 'at' => $talk['at'] ? date('M j, Y g:i A', strtotime($talk['at'])) : null, 'from' => $talk['from']] : null,
            'byBrand' => (object) (clone $all)->selectRaw('brandId, count(*) as n')->groupBy('brandId')->pluck('n', 'brandId')->map(fn ($n) => (int) $n)->all(),
        ]);
    }

    /** {brandId?, platform?, text}: a post the admin wrote, pasted by hand. */
    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'brandId' => 'nullable|integer',
            'platform' => 'nullable|string|max:30',
            'text' => 'required|string|max:20000',
        ], ['text.required' => 'Paste a post you wrote.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brandId = $request->filled('brandId') ? (int) $request->input('brandId') : null;
        if ($brandId && ! StudioBrand::active()->visibleTo($this->uid())->whereKey($brandId)->exists()) {
            return $this->fail('That company was not found.');
        }
        $platform = (string) $request->input('platform');
        if ($platform !== '' && ! array_key_exists($platform, StudioPlatforms::offered())) {
            return $this->fail('Pick one of the platforms, or none.');
        }
        try {
            $row = StudioVoice::addManual($this->uid(), $brandId, $platform !== '' ? $platform : null, (string) $request->input('text'));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok(['id' => $row->id], 'Kept. The AI writer learns from it on its next run.');
    }

    /** {action: remove, id} | {action: learn}: one post out, or the notes written again now. */
    public function action(Request $request)
    {
        $action = (string) $request->input('action');
        if ($action === 'remove') {
            if (! StudioVoice::remove($this->uid(), (int) $request->input('id'))) {
                return $this->fail('That post was not found. It may have been removed already.', 404);
            }

            return $this->ok(null, 'Removed. The AI writer no longer learns from it.');
        }
        if ($action === 'learn') {
            if (! StudioText::available()) {
                return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
            }
            @set_time_limit(180);
            // (2026-12-29) the comment replies' notes too, when there are enough of them
            $talk = null;
            try {
                $talk = StudioVoice::learnComments($this->uid());
            } catch (\Throwable $e) {
                // too few replies yet, or the AI failed: the posts' notes below still go
            }
            try {
                $notes = StudioVoice::learn($this->uid());
            } catch (\RuntimeException $e) {
                if ($talk !== null) {
                    return $this->ok(['notes' => null, 'commentNotes' => $talk], 'The AI read your comment replies again.');
                }

                return $this->fail(StudioErrors::say($e, $e->getMessage()));
            } catch (\Throwable $e) {
                return $this->fail(StudioErrors::say($e, 'The AI could not be reached (the error is in the server log). Try again.'), 502);
            }

            return $this->ok(['notes' => $notes, 'commentNotes' => $talk], 'The AI read your posts' . ($talk !== null ? ' and comment replies' : '') . ' again.');
        }

        return $this->fail('Unknown action.');
    }
}
