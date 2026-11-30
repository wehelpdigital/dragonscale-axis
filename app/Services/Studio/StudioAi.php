<?php

namespace App\Services\Studio;

use App\Models\AiApiSetting;
use App\Models\StudioAiJob;
use App\Models\StudioMedia;
use App\Models\StudioSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pictures and videos made by AI, for the Studio library.
 *
 * Providers as of 2026-11-29 (checked against their docs):
 *   - pictures: OpenAI GPT Image 2.x (/v1/images/generations, base64 back)
 *     and Google's Gemini image models (generateContent, inline image back);
 *   - video: Google Gemini Omni Flash (/v1beta/interactions, response_format
 *     video). OpenAI's Sora and the Gemini API's Veo models are shut down.
 *
 * A job is started from the page (queued), then run by whoever gets to it
 * first: the page's own follow-up request, or studio:run a minute later.
 * One conditional update claims it, so it never runs twice. The keys come
 * from Studio > Settings, or else from the AI Technician's provider settings.
 */
class StudioAi
{
    public const IMAGE_TIMEOUT = 240;

    public const VIDEO_TIMEOUT = 900;

    /** The Gemini image aspect ratios (docs, 2026-11). */
    private const GEMINI_RATIOS = ['1:1' => 1, '2:3' => 2 / 3, '3:2' => 1.5, '3:4' => 0.75, '4:3' => 4 / 3, '4:5' => 0.8, '5:4' => 1.25, '9:16' => 9 / 16, '16:9' => 16 / 9, '21:9' => 21 / 9];

    public static function key(string $provider): ?string
    {
        $own = StudioSetting::get('ai.' . $provider . '.key');
        if ($own) {
            return $own;
        }
        try {
            $row = AiApiSetting::active()->enabled()->forProvider($provider)->orderByDesc('isDefault')->orderByDesc('id')->first();

            return $row ? $row->apiKey : null;
        } catch (\Throwable $e) {
            return null; // that module's table may not exist on this host
        }
    }

    /** What the AI forms may offer: [{provider, model, label}] per kind, only for providers with a key. */
    public static function offer(): array
    {
        $out = ['image' => [], 'video' => []];
        $labels = ['openai' => 'OpenAI', 'gemini' => 'Google'];
        foreach (['image' => 'image_models', 'video' => 'video_models'] as $kind => $cfg) {
            foreach ((array) config('studio.ai.' . $cfg, []) as $provider => $models) {
                if (! self::key($provider)) {
                    continue;
                }
                $chosen = StudioSetting::get('ai.' . $provider . '.' . $kind . 'Model');
                if ($chosen && ! isset($models[$chosen])) {
                    $models = [$chosen => $chosen . ' (from Settings)'] + $models;
                }
                foreach ($models as $id => $label) {
                    $out[$kind][] = ['provider' => $provider, 'model' => $id, 'label' => $labels[$provider] . ': ' . $label];
                }
            }
        }

        return $out;
    }

    /** A new job (and its media row, "generating") from the form. */
    public static function start(int $userId, array $in): StudioAiJob
    {
        $kind = $in['kind'];
        $provider = $in['provider'];
        if (! self::key($provider)) {
            throw new RuntimeException('Add a ' . ($provider === 'openai' ? 'OpenAI' : 'Google Gemini') . ' key in Studio > Settings first.');
        }
        if ($kind === 'video' && $provider !== 'gemini') {
            throw new RuntimeException('Videos are made with Google Gemini Omni (OpenAI\'s Sora was shut down in September 2026).');
        }
        $model = trim((string) ($in['model'] ?? '')) ?: (string) array_key_first((array) config('studio.ai.' . $kind . '_models.' . $provider, []));
        $width = (int) ($in['width'] ?? 1080);
        $height = (int) ($in['height'] ?? 1920);
        $params = ['width' => $width, 'height' => $height];
        if ($kind === 'video') {
            [$min, $max] = (array) config('studio.ai.video_seconds', [3, 15]);
            $params['seconds'] = max($min, min($max, (int) ($in['seconds'] ?? 8)));
            $params['resolution'] = array_key_exists((string) ($in['resolution'] ?? ''), (array) config('studio.ai.video_resolutions')) ? $in['resolution'] : '720p';
        }

        $name = Str::limit(preg_replace('/\s+/', ' ', trim($in['prompt'])), 60, '…');
        $media = StudioMedia::create([
            'usersId' => $userId,
            'projectId' => $in['projectId'] ?? null,
            'kind' => $kind,
            'source' => 'ai',
            'name' => 'AI: ' . $name,
            'status' => 'generating',
            'meta' => ['prompt' => $in['prompt'], 'provider' => $provider, 'model' => $model],
            'delete_status' => 'active',
        ]);

        return StudioAiJob::create([
            'usersId' => $userId,
            'mediaId' => $media->id,
            'kind' => $kind,
            'provider' => $provider,
            'model' => mb_substr($model, 0, 80),
            'prompt' => $in['prompt'],
            'params' => $params,
            'status' => 'queued',
            'delete_status' => 'active',
        ]);
    }

    /** Runs a queued job if nobody has yet. True when this call did the work. */
    public static function run(StudioAiJob $job): bool
    {
        $now = now('Asia/Manila');
        $claimed = StudioAiJob::where('id', $job->id)->where('status', 'queued')
            ->update(['status' => 'running', 'startedAt' => $now, 'attempts' => (int) $job->attempts + 1, 'progress' => 5, 'updated_at' => $now]);
        if ($claimed !== 1) {
            return false;
        }
        $job->refresh();
        @set_time_limit(self::VIDEO_TIMEOUT + 120);

        try {
            [$bytes, $mime] = $job->kind === 'video' ? self::geminiVideo($job) : ($job->provider === 'openai' ? self::openaiImage($job) : self::geminiImage($job));
            $ext = match (true) {
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                str_contains($mime, 'jpeg'), str_contains($mime, 'jpg') => 'jpg',
                str_contains($mime, 'mp4') => 'mp4',
                default => $job->kind === 'video' ? 'mp4' : 'png',
            };
            $media = $job->media;
            $path = StudioStorage::newPath($job->usersId, $ext);
            StudioStorage::putBytes($path, $bytes, $mime);
            $fields = ['path' => $path, 'mime' => $mime, 'sizeBytes' => strlen($bytes), 'status' => 'ready'];
            if ($job->kind === 'image' && ($size = @getimagesizefromstring($bytes))) {
                $fields['width'] = $size[0];
                $fields['height'] = $size[1];
                $fields['name'] = $media->name . '.' . $ext;
            }
            if ($job->kind === 'video') {
                $fields['durationMs'] = (int) (($job->params['seconds'] ?? 8) * 1000);
                $fields['width'] = (int) ($job->params['width'] ?? 0) ?: null;
                $fields['height'] = (int) ($job->params['height'] ?? 0) ?: null;
                $fields['name'] = $media->name . '.mp4';
            }
            $media->forceFill($fields)->save();
            $job->forceFill(['status' => 'done', 'progress' => 100, 'finishedAt' => now('Asia/Manila'), 'error' => null])->save();
        } catch (\Throwable $e) {
            $message = StudioErrors::say($e, 'The AI could not be reached, or the result could not be saved (the error is in the server log). Try again.');
            $job->forceFill(['status' => 'failed', 'error' => mb_substr($message, 0, 480), 'finishedAt' => now('Asia/Manila')])->save();
            if ($job->media) {
                $job->media->forceFill(['status' => 'failed', 'meta' => array_merge((array) $job->media->meta, ['error' => mb_substr($message, 0, 300)])])->save();
            }
        }

        return true;
    }

    /**
     * studio:run: jobs the page never ran (closed too soon), and jobs whose
     * run died (a request killed half-way) tried once more.
     */
    public static function runPending(int $limit = 2): int
    {
        $now = now('Asia/Manila');
        StudioAiJob::where('status', 'running')->where('startedAt', '<', $now->copy()->subMinutes(20))->get()
            ->each(function (StudioAiJob $j) {
                if ($j->attempts < 2) {
                    $j->forceFill(['status' => 'queued', 'progress' => 0])->save();
                } else {
                    $j->forceFill(['status' => 'failed', 'error' => 'The AI took too long to answer. Try again with a shorter video or another model.'])->save();
                    optional($j->media)->forceFill(['status' => 'failed'])->save();
                }
            });

        $n = 0;
        $jobs = StudioAiJob::active()->where('status', 'queued')->where('created_at', '<', $now->copy()->subSeconds(90))->orderBy('id')->limit($limit)->get();
        foreach ($jobs as $job) {
            if (self::run($job)) {
                $n++;
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------
    // OpenAI pictures
    // ------------------------------------------------------------------

    /** The size to ask for: the frame's shape, long side 2048, sides multiples of 16 (GPT Image 2.x). */
    public static function openaiSize(string $model, int $w, int $h): string
    {
        $ratio = max(1 / 3, min(3, $w / max(1, $h)));
        if (! preg_match('/^gpt-image-2/', $model)) {
            return $ratio < 0.85 ? '1024x1536' : ($ratio > 1.18 ? '1536x1024' : '1024x1024');
        }
        if (abs($ratio - 1) < 0.01) {
            return '1536x1536';
        }
        if ($ratio < 1) {
            $height = 2048;
            $width = (int) (round(2048 * $ratio / 16) * 16);
        } else {
            $width = 2048;
            $height = (int) (round(2048 / $ratio / 16) * 16);
        }

        return $width . 'x' . $height;
    }

    private static function openaiImage(StudioAiJob $job): array
    {
        $p = (array) $job->params;
        $res = Http::withToken((string) self::key('openai'))->timeout(self::IMAGE_TIMEOUT)->post('https://api.openai.com/v1/images/generations', [
            'model' => $job->model,
            'prompt' => $job->prompt,
            'size' => self::openaiSize($job->model, (int) ($p['width'] ?? 1080), (int) ($p['height'] ?? 1920)),
            'quality' => 'high',
            'output_format' => 'jpeg',
            'output_compression' => 92,
            'n' => 1,
        ]);
        self::check($res, 'OpenAI');
        $b64 = (string) $res->json('data.0.b64_json');
        $bytes = base64_decode($b64, true);
        if (! $bytes) {
            throw new RuntimeException('OpenAI answered without a picture. Try a different description.');
        }

        return [$bytes, 'image/jpeg'];
    }

    // ------------------------------------------------------------------
    // Gemini pictures
    // ------------------------------------------------------------------

    public static function geminiRatio(int $w, int $h): string
    {
        $want = log(max(1, $w) / max(1, $h));
        $best = '1:1';
        $diff = INF;
        foreach (self::GEMINI_RATIOS as $label => $ratio) {
            $d = abs(log($ratio) - $want);
            if ($d < $diff) {
                $diff = $d;
                $best = $label;
            }
        }

        return $best;
    }

    private static function geminiImage(StudioAiJob $job): array
    {
        $p = (array) $job->params;
        $ratio = self::geminiRatio((int) ($p['width'] ?? 1080), (int) ($p['height'] ?? 1920));
        $send = function (bool $withSize) use ($job, $ratio) {
            $config = ['responseModalities' => ['IMAGE'], 'imageConfig' => ['aspectRatio' => $ratio]];
            if ($withSize) {
                $config['imageConfig']['imageSize'] = '2K';
            }

            return Http::withHeaders(['x-goog-api-key' => (string) self::key('gemini')])->timeout(self::IMAGE_TIMEOUT)
                ->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($job->model) . ':generateContent', [
                    'contents' => [['role' => 'user', 'parts' => [['text' => $job->prompt]]]],
                    'generationConfig' => $config,
                ]);
        };
        $res = $send(true);
        if ($res->status() === 400 && str_contains(strtolower((string) $res->body()), 'imagesize')) {
            $res = $send(false); // a model that only makes 1K pictures
        }
        self::check($res, 'Gemini');
        foreach ((array) $res->json('candidates.0.content.parts', []) as $part) {
            $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
            if (is_array($inline) && ! empty($inline['data'])) {
                $bytes = base64_decode((string) $inline['data'], true);
                if ($bytes) {
                    return [$bytes, (string) ($inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png')];
                }
            }
        }
        $why = (string) ($res->json('candidates.0.finishReason') ?: $res->json('promptFeedback.blockReason'));
        throw new RuntimeException('Gemini answered without a picture' . ($why ? ' (' . $why . ')' : '') . '. Try a different description.');
    }

    // ------------------------------------------------------------------
    // Gemini Omni video
    // ------------------------------------------------------------------

    private static function geminiVideo(StudioAiJob $job): array
    {
        $p = (array) $job->params;
        $portrait = (int) ($p['height'] ?? 1920) >= (int) ($p['width'] ?? 1080);
        $key = (string) self::key('gemini');
        $job->forceFill(['progress' => 15])->save();
        $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::VIDEO_TIMEOUT)->post('https://generativelanguage.googleapis.com/v1beta/interactions', [
            'model' => $job->model,
            'input' => $job->prompt,
            'response_format' => [
                'type' => 'video',
                'aspect_ratio' => $portrait ? '9:16' : '16:9',
                'resolution' => $p['resolution'] ?? '720p',
                'duration' => ((int) ($p['seconds'] ?? 8)) . 's',
                'delivery' => 'uri',
            ],
        ]);
        self::check($res, 'Gemini');
        $job->forceFill(['progress' => 80, 'externalId' => mb_substr((string) $res->json('id'), 0, 250)])->save();

        $found = self::findVideo((array) $res->json());
        if (! $found) {
            $status = (string) $res->json('status');
            throw new RuntimeException('Gemini did not send a video back' . ($status ? ' (status: ' . $status . ')' : '') . '. Try a different description.');
        }
        if (! empty($found['data'])) {
            $bytes = base64_decode((string) $found['data'], true);
            if ($bytes) {
                return [$bytes, (string) ($found['mime_type'] ?? $found['mimeType'] ?? 'video/mp4')];
            }
        }

        return [self::downloadGeminiFile((string) $found['uri'], $key), 'video/mp4'];
    }

    /** The first {type: video, data|uri} anywhere in the answer (or its output_video). */
    public static function findVideo(array $node): ?array
    {
        if (isset($node['output_video']) && is_array($node['output_video']) && (! empty($node['output_video']['data']) || ! empty($node['output_video']['uri']))) {
            return $node['output_video'];
        }
        if (($node['type'] ?? null) === 'video' && (! empty($node['data']) || ! empty($node['uri']))) {
            return $node;
        }
        foreach ($node as $child) {
            if (is_array($child) && ($hit = self::findVideo($child))) {
                return $hit;
            }
        }

        return null;
    }

    /** files/<id>: waits until the file is ACTIVE, then downloads it. */
    private static function downloadGeminiFile(string $uri, string $key): string
    {
        if (! preg_match('#files/([A-Za-z0-9_-]+)#', $uri, $m)) {
            if (str_starts_with($uri, 'https://')) {
                $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(300)->get($uri);
                if ($res->successful()) {
                    return (string) $res->body();
                }
            }
            throw new RuntimeException('Gemini gave a video address this server cannot read.');
        }
        $id = $m[1];
        $base = 'https://generativelanguage.googleapis.com/v1beta/files/' . $id;
        for ($i = 0; $i < 60; $i++) {
            $meta = Http::withHeaders(['x-goog-api-key' => $key])->timeout(30)->get($base);
            $state = (string) $meta->json('state');
            if ($state === 'FAILED') {
                throw new RuntimeException('Gemini could not finish the video file.');
            }
            if ($state === '' || $state === 'ACTIVE') {
                break;
            }
            sleep(5);
        }
        $file = Http::withHeaders(['x-goog-api-key' => $key])->timeout(300)->get($base . ':download', ['alt' => 'media']);
        self::check($file, 'Gemini');

        return (string) $file->body();
    }

    private static function check(Response $res, string $name): void
    {
        if ($res->successful()) {
            return;
        }
        $detail = (string) ($res->json('error.message') ?: mb_substr((string) $res->body(), 0, 220));
        $hint = match (true) {
            $res->status() === 401 || $res->status() === 403 => ' Check the ' . $name . ' key in Studio > Settings.',
            $res->status() === 404 => ' The model name may be wrong or retired; pick another model.',
            $res->status() === 429 => ' The account is out of credit or over its rate limit.',
            default => '',
        };
        throw new RuntimeException($name . ' answered ' . $res->status() . ($detail !== '' ? ': ' . $detail : '.') . $hint);
    }
}
