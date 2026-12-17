<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAiJob;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * AI pictures/videos (a job, run once, its status) and AI words (trivia
 * ideas, captions).
 */
class StudioAiController extends StudioBaseController
{
    public function start(Request $request)
    {
        $v = Validator::make($request->all(), [
            'kind' => 'required|in:image,video',
            'provider' => 'required|in:openai,gemini',
            'model' => 'nullable|string|max:80|regex:/^[A-Za-z0-9._:\-\/]+$/',
            'prompt' => 'required|string|min:5|max:3000',
            'width' => 'nullable|integer|min:240|max:3840',
            'height' => 'nullable|integer|min:240|max:3840',
            'seconds' => 'nullable|integer|min:1|max:60',
            'resolution' => 'nullable|string|max:10',
            'projectId' => 'nullable|integer',
        ], ['prompt.required' => 'Describe what the AI should make.', 'prompt.min' => 'Describe it in a few more words.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $running = StudioAiJob::active()->forUser($this->uid())->whereIn('status', ['queued', 'running'])->count();
        if ($running >= 4) {
            return $this->fail('Four AI jobs are already running. Wait for one to finish.', 429);
        }
        $in = $request->only(['kind', 'provider', 'model', 'prompt', 'width', 'height', 'seconds', 'resolution']);
        $in['projectId'] = $this->ownProject($request->input('projectId'))?->id;
        try {
            $job = StudioAi::start($this->uid(), $in);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The AI job could not be started (the error is in the server log). Try again.'), 500);
        }

        return $this->ok($job->toStatus(), 'Started');
    }

    /**
     * Does the job now, in this request (the page fires it and polls the
     * status meanwhile). If this request dies, studio:run finishes it.
     */
    public function run(Request $request)
    {
        $job = StudioAiJob::active()->forUser($this->uid())->where('id', (int) $request->input('id'))->first();
        if (! $job) {
            return $this->fail('AI job not found.', 404);
        }
        ignore_user_abort(true);
        StudioAi::run($job);

        return $this->ok($job->fresh()->toStatus());
    }

    public function status(Request $request)
    {
        $job = StudioAiJob::active()->forUser($this->uid())->where('id', (int) $request->query('id'))->with('media')->first();
        if (! $job) {
            return $this->fail('AI job not found.', 404);
        }

        return $this->ok($job->toStatus());
    }

    /** kind=trivia {topic, brandId} | kind=caption {about | mediaId, brandId, platforms[]} */
    public function text(Request $request)
    {
        $v = Validator::make($request->all(), [
            'kind' => 'required|in:trivia,caption,post',
            'template' => 'nullable|string|max:200',
            'topic' => 'nullable|string|max:300',
            'about' => 'nullable|string|max:1500',
            'mediaId' => 'nullable|integer',
            'brandId' => 'nullable|integer',
            'platforms' => 'nullable|array',
            'platforms.*' => 'string|max:20',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = $request->filled('brandId') ? StudioBrand::active()->find((int) $request->input('brandId')) : null;
        try {
            if ($request->input('kind') === 'trivia') {
                $topic = trim((string) $request->input('topic'));
                if (mb_strlen($topic) < 2) {
                    return $this->fail('Type a topic first.');
                }

                return $this->ok(['items' => StudioText::trivia($topic, $brand)]);
            }
            if ($request->input('kind') === 'post') {
                $topic = trim((string) $request->input('topic'));
                if (mb_strlen($topic) < 3) {
                    return $this->fail('Say in a few words what the post is about.');
                }

                return $this->ok(['words' => StudioText::post($topic, $brand, (string) $request->input('template'))]);
            }
            $about = trim((string) $request->input('about'));
            if ($about === '' && ($m = $this->ownMedia($request->input('mediaId')))) {
                $about = $this->describe($m);
            }
            if ($about === '') {
                return $this->fail('Say in a few words what the post is about.');
            }
            $platforms = array_values(array_intersect((array) $request->input('platforms', []), array_keys(\App\Services\Studio\Platforms\StudioPlatforms::offered())));

            // 2026-12-18: emoji as asked (none = a text-only post)
            $emoji = in_array($request->input('emoji'), StudioText::EMOJI, true) ? (string) $request->input('emoji') : 'some';

            return $this->ok(['caption' => StudioText::caption($about, $brand, $platforms ?: ['instagram'], $emoji)]);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The AI could not be reached (the error is in the server log). Try again.'), 502);
        }
    }

    /** What is known about a file: its name, the AI prompt, and the texts of the project it came from. */
    private function describe(StudioMedia $m): string
    {
        $parts = [pathinfo($m->name, PATHINFO_FILENAME)];
        if (! empty($m->meta['prompt'])) {
            $parts[] = 'Made from: ' . $m->meta['prompt'];
        }
        if ($m->projectId && ($p = $this->ownProject($m->projectId))) {
            $texts = [];
            $tl = $p->timelineArray();
            array_walk_recursive($tl, function ($v, $k) use (&$texts) {
                if (in_array($k, ['body', 'label', 'answer'], true) && is_string($v) && trim($v) !== '') {
                    $texts[] = str_replace('*', '', trim($v));
                }
            });
            if ($texts) {
                $parts[] = 'On-screen texts: ' . mb_substr(implode(' | ', array_unique($texts)), 0, 900);
            }
        }

        return implode("\n", $parts);
    }
}
