<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAiJob;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioLook;
use App\Services\Studio\StudioText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * AI pictures/videos (a job, run once, its status) and AI words (trivia
 * ideas, captions). 2026-12-24: the Scheduler's "Look at the photo or video
 * first": hear() writes down a piece of a video's sound, look() has the AI
 * look at the pictures with it (StudioLook), and text() writes the caption
 * from that account ("seen") with the admin's own words.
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
            'seen' => 'nullable|string|max:' . StudioLook::SEEN_MAX,
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = $request->filled('brandId') ? StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId')) : null;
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
            $seen = trim((string) $request->input('seen'));
            if ($seen !== '') {
                // 2026-12-24: the AI looked at the photo or video (look()); the admin's words lead, the account gives the facts
                $about = ($about !== '' ? "The person's instructions (follow them):\n" . $about : 'Write the caption about what the photo or video shows and says.')
                    . "\n\nWhat the post's photo or video shows and says (the AI looked at it and listened to it; take the facts from here, and use the words people say in it where they fit):\n" . $seen;
            } elseif ($about === '' && ($m = $this->ownMedia($request->input('mediaId')))) {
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

    /**
     * One piece of a video's sound, written down (2026-12-24). The body is a 16 kHz mono WAV the browser made
     * from the video (at most 90 s); ?mediaId= the video it comes from. 409 {code: no_hearer} when there is no
     * OpenAI or Gemini key: the page then looks at the pictures only.
     */
    public function hear(Request $request)
    {
        $m = $this->ownMedia($request->query('mediaId'));
        if (! $m || $m->kind !== 'video') {
            return $this->fail('Video not found.', 404);
        }
        $wav = (string) $request->getContent();
        if (! StudioLook::isWav($wav)) {
            return $this->fail('The sound could not be read.');
        }
        if (! StudioLook::hearer()) {
            return response()->json(['success' => false, 'code' => 'no_hearer', 'message' => 'To hear what is said, add an OpenAI or Gemini key in Studio > Settings > AI. The AI looks at the pictures only.'], 409);
        }
        @set_time_limit(180);
        try {
            return $this->ok(['said' => StudioLook::hear($wav)]);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The sound could not be written down (the error is in the server log).'), 502);
        }
    }

    /**
     * The AI looks at the post's photos or a video's frames with what is said in it (2026-12-24).
     * {mediaIds[], frames[{mediaId, at, data}], heard: null|string, about}: {seen}.
     */
    public function look(Request $request)
    {
        $v = Validator::make($request->all(), [
            'mediaIds' => 'required|array|min:1|max:5',
            'mediaIds.*' => 'integer',
            'frames' => 'nullable|array|max:' . StudioLook::FRAMES_MAX,
            'frames.*.mediaId' => 'required|integer',
            'frames.*.at' => 'nullable|numeric|min:0',
            'frames.*.data' => 'required|string|max:' . (int) ceil(StudioLook::FRAME_BYTES * 4 / 3 + 40),
            'heard' => 'nullable|string|max:' . StudioLook::SAID_MAX,
            'about' => 'nullable|string|max:1500',
        ], ['mediaIds.required' => 'Add a photo or video to the post first.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $files = [];
        foreach ((array) $request->input('mediaIds') as $id) {
            $m = $this->ownMedia($id);
            if ($m && in_array($m->kind, ['image', 'video'], true)) {
                $files[$m->id] = $m;
            }
        }
        if (! $files) {
            return $this->fail('The post\'s files were not found.', 404);
        }
        $frames = [];
        foreach ((array) $request->input('frames', []) as $f) {
            $m = $files[(int) ($f['mediaId'] ?? 0)] ?? null;
            $img = $m ? StudioLook::frame($f['data'] ?? null) : null;
            if (! $img) {
                continue;
            }
            $img['label'] = $m->kind === 'video'
                ? 'a frame of the video at ' . StudioLook::clock((int) round((float) ($f['at'] ?? 0)))
                : 'the photo "' . $m->name . '"';
            $frames[] = $img;
        }
        $heard = $request->has('heard') && $request->input('heard') !== null ? (string) $request->input('heard') : null;
        if (! StudioText::available()) {
            return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        }
        @set_time_limit(180);
        try {
            return $this->ok(['seen' => StudioLook::look($frames, array_values($files), $heard, (string) $request->input('about', ''))]);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The AI could not look at the file (the error is in the server log). Try again.'), 502);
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
