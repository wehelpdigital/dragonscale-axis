<?php

namespace App\Services\Meet;

use App\Models\MeetCaption;
use App\Models\MeetRecording;
use App\Models\StudioMedia;
use App\Models\StudioSetting;
use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioStorage;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * A recording's transcript: who said what, when (seconds from the start of
 * the recording). The provider is Meet's setting `meet.transcribe.provider`:
 *
 *   auto      OpenAI when there is a key (whisper-1), else Gemini, else the
 *             meeting's live captions
 *   openai    POST /v1/audio/transcriptions, multipart, verbose_json with
 *             word and segment timestamps (whisper-1 is the only model that
 *             gives them; OpenAI takes files of at most 25 MB, a bigger one
 *             goes to Gemini when there is a Gemini key)
 *   gemini    the Files API (resumable upload in 8 MiB pieces, up to 2 GB,
 *             wait until ACTIVE), generateContent asking for JSON segments
 *             (30-minute windows on long recordings), then the file is deleted
 *   captions  the room's meet_captions inside the recording's time
 *
 * Checked against the providers' docs on 2026-12-02. Note: OpenAI says
 * whisper-1 shuts down on 26 Feb 2027 and no newer model gives timestamps yet;
 * when it answers 404 for the model, Gemini is used if there is a key.
 *
 * Output (MeetRecording::transcript): [{s, e, text, speaker, words?: [[s, e, "word"]]}],
 * sorted by s, 2 decimals. Speakers come from the recording's speaker track
 * (most overlap), else from the live captions' names, else from the provider.
 */
class MeetTranscriber
{
    public const TIMEOUT = 300;

    public const OPENAI_MAX_BYTES = 25 * 1024 * 1024;

    public const GEMINI_MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** One upload request to Gemini (a multiple of its 256 KiB / 8 MiB granularity). */
    public const GEMINI_PIECE = 8 * 1024 * 1024;

    /** Seconds of a long recording per Gemini request. */
    public const GEMINI_WINDOW = 1800;

    public const OPENAI_MODEL = 'whisper-1';

    private const OPENAI_TYPES = ['flac', 'mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'ogg', 'wav', 'webm'];

    private const GEMINI_BASE = 'https://generativelanguage.googleapis.com';

    /** The setting: auto | openai | gemini | captions. */
    public static function setting(): string
    {
        $v = (string) StudioSetting::get('meet.transcribe.provider', 'auto');

        return in_array($v, ['auto', 'openai', 'gemini', 'captions'], true) ? $v : 'auto';
    }

    /** What a transcript would be made with now (file size aside): openai | gemini | captions. */
    public static function provider(): string
    {
        $choice = self::setting();
        if ($choice !== 'auto') {
            return $choice;
        }
        if (StudioAi::key('openai')) {
            return 'openai';
        }

        return StudioAi::key('gemini') ? 'gemini' : 'captions';
    }

    public static function geminiModel(): string
    {
        return (string) (StudioSetting::get('meet.transcribe.geminiModel') ?: 'gemini-2.5-flash');
    }

    /**
     * Makes the transcript. Returns ['source' => openai|gemini|captions, 'segments' => [...]].
     * Throws a RuntimeException written for the admin when it cannot.
     */
    public static function transcribe(MeetRecording $rec): array
    {
        $choice = self::setting();
        $media = self::sourceMedia($rec);
        $captions = self::captions($rec);

        if ($choice === 'captions') {
            return self::done($rec, 'captions', self::fromCaptions($rec, $captions), $captions);
        }

        $openai = StudioAi::key('openai');
        $gemini = StudioAi::key('gemini');
        if ($choice === 'openai' && ! $openai) {
            throw new RuntimeException('Transcription is set to OpenAI, but there is no OpenAI key. Add one in Studio > Settings, or pick another way in Meet settings.');
        }
        if ($choice === 'gemini' && ! $gemini) {
            throw new RuntimeException('Transcription is set to Gemini, but there is no Gemini key. Add one in Studio > Settings, or pick another way in Meet settings.');
        }
        if ($choice === 'auto' && ! $openai && ! $gemini) {
            return self::done($rec, 'captions', self::fromCaptions($rec, $captions), $captions);
        }
        if (! $media) {
            if ($captions->isNotEmpty() && $choice === 'auto') {
                return self::done($rec, 'captions', self::fromCaptions($rec, $captions), $captions);
            }
            throw new RuntimeException('The recording\'s file is not in the library yet, so there is nothing to transcribe.');
        }

        $size = self::sizeOf($media);
        $useOpenai = $openai && ($choice === 'openai' || $choice === 'auto');
        if ($useOpenai && $size > self::OPENAI_MAX_BYTES) {
            if ($gemini) {
                $useOpenai = false; // Gemini takes files up to 2 GB
            } elseif ($choice === 'auto' && $captions->isNotEmpty()) {
                return self::done($rec, 'captions', self::fromCaptions($rec, $captions), $captions);
            } else {
                throw new RuntimeException('The audio is ' . self::mb($size) . '; OpenAI takes files of at most 25 MB. Add a Gemini key in Studio > Settings (it takes files up to 2 GB), or turn on live captions for the next meeting.');
            }
        }

        if ($useOpenai) {
            $segments = self::openai($rec, $media, (string) $openai, $size);
            if ($segments !== null) {
                return self::done($rec, 'openai', $segments, $captions);
            }
            if (! $gemini) {
                throw new RuntimeException('OpenAI no longer offers ' . self::OPENAI_MODEL . ' for transcripts. Add a Gemini key in Studio > Settings, or switch Meet transcription to captions.');
            }
        }

        return self::done($rec, 'gemini', self::gemini($rec, $media, (string) $gemini, $size), $captions);
    }

    /** The audio-only copy when it is ready, else the video. */
    public static function sourceMedia(MeetRecording $rec): ?StudioMedia
    {
        foreach ([$rec->audioMediaId, $rec->mediaId] as $id) {
            if (! $id) {
                continue;
            }
            $m = StudioMedia::active()->where('id', $id)->where('status', 'ready')->first();
            if ($m && $m->path) {
                return $m;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // OpenAI (whisper-1, verbose_json)
    // ------------------------------------------------------------------

    /** The segments, or null when OpenAI no longer has the model. */
    private static function openai(MeetRecording $rec, StudioMedia $media, string $key, int $size): ?array
    {
        $bytes = StudioStorage::readRange($media->path, 0, $size);
        if ($bytes === '') {
            throw new RuntimeException('The recording\'s file could not be read from storage.');
        }
        $ext = $media->extension();
        if (! in_array($ext, self::OPENAI_TYPES, true)) {
            $ext = str_contains((string) $media->mime, 'webm') ? 'webm' : (str_contains((string) $media->mime, 'ogg') ? 'ogg' : 'mp4');
        }
        $fields = [
            ['name' => 'model', 'contents' => self::OPENAI_MODEL],
            ['name' => 'response_format', 'contents' => 'verbose_json'],
            ['name' => 'timestamp_granularities[]', 'contents' => 'word'],
            ['name' => 'timestamp_granularities[]', 'contents' => 'segment'],
        ];
        // names and the topic help with spelling (whisper reads at most ~224 tokens of it)
        $hint = self::hint($rec);
        if ($hint !== '') {
            $fields[] = ['name' => 'prompt', 'contents' => $hint];
        }
        $res = Http::withToken($key)->timeout(self::TIMEOUT)
            ->attach('file', $bytes, 'recording-' . $rec->id . '.' . $ext, ['Content-Type' => (string) ($media->mime ?: 'audio/webm')])
            ->post('https://api.openai.com/v1/audio/transcriptions', $fields);
        unset($bytes);
        if ($res->status() === 404 && str_contains(strtolower((string) $res->json('error.message')), 'model')) {
            return null;
        }
        self::check($res, 'OpenAI');

        $words = [];
        foreach ((array) $res->json('words', []) as $w) {
            $text = trim((string) ($w['word'] ?? ''));
            if ($text !== '' && is_numeric($w['start'] ?? null) && is_numeric($w['end'] ?? null)) {
                $words[] = [(float) $w['start'], max((float) $w['start'], (float) $w['end']), $text];
            }
        }
        $segments = [];
        foreach ((array) $res->json('segments', []) as $seg) {
            $text = trim((string) ($seg['text'] ?? ''));
            if ($text === '' || ! is_numeric($seg['start'] ?? null)) {
                continue;
            }
            // whisper makes words up over silence ("Thank you."): drop what it calls no speech
            if ((float) ($seg['no_speech_prob'] ?? 0) >= 0.9 && (float) ($seg['avg_logprob'] ?? 0) < -0.8) {
                continue;
            }
            $segments[] = ['s' => (float) $seg['start'], 'e' => (float) ($seg['end'] ?? $seg['start']), 'text' => $text, 'speaker' => null];
        }
        if (! $segments && trim((string) $res->json('text')) !== '') {
            $segments[] = ['s' => 0.0, 'e' => (float) ($res->json('duration') ?: ($rec->durationMs / 1000)), 'text' => trim((string) $res->json('text')), 'speaker' => null];
        }
        // each word to the segment it falls in
        $wi = 0;
        $n = count($words);
        foreach ($segments as $i => &$seg) {
            $list = [];
            $next = $segments[$i + 1]['s'] ?? INF;
            while ($wi < $n && ($words[$wi][0] + $words[$wi][1]) / 2 < $seg['s'] - 0.05) {
                $wi++;
            }
            while ($wi < $n && $words[$wi][0] < min($next, $seg['e'] + 0.3) - 0.01) {
                $list[] = $words[$wi];
                $wi++;
            }
            if ($list) {
                $seg['words'] = $list;
            }
        }
        unset($seg);

        return $segments;
    }

    // ------------------------------------------------------------------
    // Gemini (Files API + generateContent)
    // ------------------------------------------------------------------

    private static function gemini(MeetRecording $rec, StudioMedia $media, string $key, int $size): array
    {
        if ($size <= 0) {
            throw new RuntimeException('The recording\'s file is empty or missing in storage.');
        }
        if ($size > self::GEMINI_MAX_BYTES) {
            throw new RuntimeException('The recording is ' . self::mb($size) . '; Gemini takes files of at most 2 GB.');
        }
        $mime = (string) ($media->mime ?: ($media->kind === 'video' ? 'video/mp4' : 'audio/webm'));
        $mime = trim(explode(';', $mime)[0]);

        $start = Http::withHeaders([
            'x-goog-api-key' => $key,
            'X-Goog-Upload-Protocol' => 'resumable',
            'X-Goog-Upload-Command' => 'start',
            'X-Goog-Upload-Header-Content-Length' => (string) $size,
            'X-Goog-Upload-Header-Content-Type' => $mime,
        ])->timeout(60)->post(self::GEMINI_BASE . '/upload/v1beta/files', ['file' => ['display_name' => 'meet-recording-' . $rec->id]]);
        self::check($start, 'Gemini');
        $uploadUrl = (string) $start->header('X-Goog-Upload-URL');
        if ($uploadUrl === '' || ! str_starts_with($uploadUrl, 'https://')) {
            throw new RuntimeException('Gemini did not give an address to upload the recording to.');
        }
        $gran = (int) $start->header('X-Goog-Upload-Chunk-Granularity');
        $piece = $gran > 0 ? max($gran, intdiv(self::GEMINI_PIECE, $gran) * $gran) : self::GEMINI_PIECE;

        $offset = 0;
        $file = null;
        while ($offset < $size) {
            $bytes = StudioStorage::readRange($media->path, $offset, min($piece, $size - $offset));
            if ($bytes === '') {
                throw new RuntimeException('The recording\'s file could not be read from storage.');
            }
            $last = $offset + strlen($bytes) >= $size;
            $res = Http::withHeaders([
                'X-Goog-Upload-Offset' => (string) $offset,
                'X-Goog-Upload-Command' => $last ? 'upload, finalize' : 'upload',
            ])->withBody($bytes, 'application/octet-stream')->timeout(self::TIMEOUT)->post($uploadUrl);
            self::check($res, 'Gemini');
            $offset += strlen($bytes);
            unset($bytes);
            if ($last) {
                $file = (array) $res->json('file', []);
            }
        }
        $name = (string) ($file['name'] ?? '');
        $uri = (string) ($file['uri'] ?? '');
        if (! preg_match('#^files/[a-z0-9-]+$#i', $name) || $uri === '') {
            throw new RuntimeException('Gemini did not confirm the upload of the recording.');
        }

        try {
            self::waitActive($name, $key, (string) ($file['state'] ?? ''));
            $duration = $rec->durationMs > 0 ? $rec->durationMs / 1000 : ((int) $media->durationMs) / 1000;
            $windows = [];
            if ($duration > self::GEMINI_WINDOW + 300) {
                for ($from = 0; $from < $duration; $from += self::GEMINI_WINDOW) {
                    $windows[] = [$from, min($duration, $from + self::GEMINI_WINDOW)];
                }
            } else {
                $windows[] = [0, $duration > 0 ? $duration : null];
            }
            $out = [];
            foreach ($windows as [$from, $to]) {
                $part = self::geminiWindow($rec, $uri, $mime, $key, $from, $to, count($windows) > 1);
                $lastEnd = $out ? end($out)['s'] : -1;
                foreach ($part as $seg) {
                    if ($seg['s'] > $lastEnd + 0.01) {
                        $out[] = $seg;
                    }
                }
            }

            return $out;
        } finally {
            try {
                Http::withHeaders(['x-goog-api-key' => $key])->timeout(30)->delete(self::GEMINI_BASE . '/v1beta/' . $name);
            } catch (\Throwable $e) {
                // Gemini deletes uploads after 48 hours anyway.
            }
        }
    }

    /** files/<id>: until it is ACTIVE (a long video takes a few minutes). */
    private static function waitActive(string $name, string $key, string $state): void
    {
        for ($i = 0; $state !== 'ACTIVE' && $i < 120; $i++) {
            if ($state === 'FAILED') {
                throw new RuntimeException('Gemini could not read the recording\'s file.');
            }
            if ($i > 0 || $state === 'PROCESSING') {
                Sleep::for(5)->seconds();
            }
            $meta = Http::withHeaders(['x-goog-api-key' => $key])->timeout(30)->get(self::GEMINI_BASE . '/v1beta/' . $name);
            self::check($meta, 'Gemini');
            $state = (string) $meta->json('state');
            if ($state === '' || $state === 'STATE_UNSPECIFIED') {
                $state = 'ACTIVE'; // no state: nothing to wait for
            }
        }
        if ($state === 'FAILED') {
            throw new RuntimeException('Gemini could not read the recording\'s file.');
        }
        if ($state !== 'ACTIVE') {
            throw new RuntimeException('Gemini took too long to get the recording ready. Try again later.');
        }
    }

    private static function geminiWindow(MeetRecording $rec, string $uri, string $mime, string $key, float $from, ?float $to, bool $windowed): array
    {
        $model = self::geminiModel();
        $names = array_values(array_unique(array_filter(array_map('strval', (array) (self::speakers($rec)['names'] ?? [])))));
        $part = $windowed
            ? 'Transcribe ONLY the part from ' . self::clock($from) . ' to ' . self::clock((float) $to) . ' (seconds ' . round($from) . ' to ' . round((float) $to) . '). Times are still counted from the very start of the file.'
            : 'Transcribe the whole recording.';
        $prompt = 'This is a recorded online meeting / podcast' . ($rec->title ? ' called "' . $rec->title . '"' : '') . '. ' . $part
            . "\nWrite what is said word for word, in the language spoken (English, Filipino or Taglish: never translate)."
            . ' Split it into segments of one or two sentences, at most about 15 seconds each. Give each segment its start and end time in SECONDS from the beginning of the file (numbers with decimals, e.g. 754.2) and, when you can tell, who speaks.'
            . ($names ? "\nThe people in the meeting: " . implode(', ', array_slice($names, 0, 20)) . '.' : '')
            . "\nLeave out silence, music and noises. Answer ONLY with JSON: [{\"start\": 12.4, \"end\": 17.9, \"speaker\": \"Name or null\", \"text\": \"...\"}]";
        $config = ['responseMimeType' => 'application/json', 'maxOutputTokens' => preg_match('/^gemini-(2\.5|[3-9])/i', $model) ? 65536 : 8192];
        if (! preg_match('/^gemini-[3-9]/i', $model)) {
            $config['temperature'] = 0.1;
        }
        if (preg_match('/^gemini-2\.5-flash/i', $model)) {
            $config['thinkingConfig'] = ['thinkingBudget' => 0]; // transcribing needs no thinking, and thinking eats the output room
        }
        $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::TIMEOUT)
            ->post(self::GEMINI_BASE . '/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'contents' => [['role' => 'user', 'parts' => [
                    ['file_data' => ['mime_type' => $mime, 'file_uri' => $uri]],
                    ['text' => $prompt],
                ]]],
                'generationConfig' => $config,
            ]);
        self::check($res, 'Gemini');
        $text = collect((array) $res->json('candidates.0.content.parts', []))->reject(fn ($p) => ! empty($p['thought']))->pluck('text')->filter()->implode('');
        $rows = self::jsonList($text);
        if ($rows === null) {
            $why = (string) $res->json('candidates.0.finishReason');
            throw new RuntimeException('Gemini did not give a usable transcript' . ($why !== '' && $why !== 'STOP' ? ' (' . $why . ')' : '') . '. Try again.');
        }
        $segments = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $text = trim((string) ($row['text'] ?? ''));
            $s = self::seconds($row['start'] ?? ($row['s'] ?? null));
            if ($text === '' || $s === null) {
                continue;
            }
            $e = self::seconds($row['end'] ?? ($row['e'] ?? null));
            $speaker = trim((string) ($row['speaker'] ?? ''));
            $segments[] = ['s' => $s, 'e' => $e !== null && $e > $s ? $e : $s + 3, 'text' => $text, 'speaker' => ($speaker === '' || strtolower($speaker) === 'null' || strtolower($speaker) === 'unknown') ? null : mb_substr($speaker, 0, 80)];
        }
        // a window answered with times from its own start: move them
        if ($windowed && $from > 0 && $segments && max(array_column($segments, 's')) < $from - 5) {
            foreach ($segments as &$seg) {
                $seg['s'] += $from;
                $seg['e'] += $from;
            }
            unset($seg);
        }
        if ($windowed) {
            $segments = array_values(array_filter($segments, fn ($s) => $s['s'] >= $from - 2 && ($to === null || $s['s'] < $to + 2)));
        }
        usort($segments, fn ($a, $b) => $a['s'] <=> $b['s']);

        return $segments;
    }

    // ------------------------------------------------------------------
    // Live captions
    // ------------------------------------------------------------------

    /** The room's captions inside the recording's time. */
    public static function captions(MeetRecording $rec): Collection
    {
        $from = (int) $rec->startedAtMs;
        if ($from <= 0) {
            return collect();
        }
        $to = $rec->durationMs > 0 ? $from + (int) $rec->durationMs : PHP_INT_MAX;

        return MeetCaption::where('roomId', $rec->roomId)->where('endMs', '>=', $from)->where('startMs', '<=', $to)
            ->orderBy('startMs')->orderBy('id')->limit(20000)->get();
    }

    private static function fromCaptions(MeetRecording $rec, Collection $captions): array
    {
        if ($captions->isEmpty()) {
            throw new RuntimeException('There is no way to transcribe this recording: add an OpenAI or Gemini key in Studio > Settings (the meeting had no live captions either).');
        }
        $from = (int) $rec->startedAtMs;
        $dur = $rec->durationMs > 0 ? $rec->durationMs / 1000 : INF;
        $out = [];
        $seen = [];
        foreach ($captions as $c) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $c->text));
            if ($text === '') {
                continue;
            }
            $s = max(0, ($c->startMs - $from) / 1000);
            $e = min($dur, max($s + 0.3, ($c->endMs - $from) / 1000));
            $key = $c->peerId . '|' . mb_strtolower($text) . '|' . round($s);
            if (isset($seen[$key]) || $s >= $dur) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['s' => $s, 'e' => $e, 'text' => $text, 'speaker' => $c->name ?: null];
        }
        if (! $out) {
            throw new RuntimeException('The meeting\'s live captions were empty, so there is nothing to make a transcript from.');
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Speakers, and the final shape
    // ------------------------------------------------------------------

    public static function speakers(MeetRecording $rec): array
    {
        $sp = $rec->json('speakers') ?: [];

        return ['names' => (array) ($sp['names'] ?? []), 'track' => array_values(array_filter((array) ($sp['track'] ?? []), 'is_array'))];
    }

    /** [[fromSec, toSec, peerId|null], ...] from the speaker track. */
    public static function intervals(array $track, float $end): array
    {
        $rows = [];
        foreach ($track as $row) {
            if (isset($row[0]) && is_numeric($row[0])) {
                $rows[] = [(float) $row[0] / 1000, isset($row[1]) && $row[1] !== '' ? (string) $row[1] : null];
            }
        }
        usort($rows, fn ($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        foreach ($rows as $i => [$t, $peer]) {
            $to = $rows[$i + 1][0] ?? max($end, $t);
            if ($to > $t) {
                $out[] = [$t, $to, $peer];
            }
        }

        return $out;
    }

    /** Who talked most within [s, e] (an interval list), or null. */
    private static function mostOverlap(array $intervals, float $s, float $e): ?string
    {
        $score = [];
        foreach ($intervals as [$a, $b, $who]) {
            if ($who === null || $b <= $s || $a >= $e) {
                continue;
            }
            $score[$who] = ($score[$who] ?? 0) + min($b, $e) - max($a, $s);
        }
        if (! $score) {
            return null;
        }
        arsort($score);

        return (string) array_key_first($score);
    }

    private static function done(MeetRecording $rec, string $source, array $segments, Collection $captions): array
    {
        $dur = $rec->durationMs > 0 ? $rec->durationMs / 1000 : INF;
        $sp = self::speakers($rec);
        $end = is_finite($dur) ? $dur : (count($segments) ? max(array_column($segments, 'e')) : 0);
        $track = self::intervals($sp['track'], $end);
        $names = $sp['names'];
        // a peer with no name in the track: the name its captions carry
        foreach ($captions as $c) {
            if ($c->peerId && ! isset($names[$c->peerId]) && $c->name) {
                $names[$c->peerId] = $c->name;
            }
        }
        $capIntervals = [];
        foreach ($captions as $c) {
            if ($c->name) {
                $capIntervals[] = [($c->startMs - $rec->startedAtMs) / 1000, ($c->endMs - $rec->startedAtMs) / 1000, (string) $c->name];
            }
        }
        $nameOf = fn (?string $peer) => $peer === null ? null : (string) ($names[$peer] ?? 'Guest');

        $out = [];
        foreach ($segments as $seg) {
            $seg['s'] = max(0.0, (float) $seg['s']);
            $seg['e'] = max($seg['s'], min($dur, (float) $seg['e']));
            if ($seg['s'] >= $dur) {
                continue;
            }
            $words = $seg['words'] ?? [];
            // a segment that runs across a change of speaker is split at its words
            if ($track && count($words) >= 4) {
                $pieces = self::splitBySpeaker($seg, $track);
                if (count($pieces) > 1) {
                    foreach ($pieces as $p) {
                        $out[] = ['s' => $p['s'], 'e' => $p['e'], 'text' => $p['text'], 'speaker' => $nameOf($p['peer']), 'words' => $p['words']];
                    }

                    continue;
                }
            }
            $who = null;
            if ($track) {
                $who = $nameOf(self::mostOverlap($track, $seg['s'], max($seg['e'], $seg['s'] + 0.2)));
            }
            if ($who === null && $capIntervals) {
                $who = self::mostOverlap($capIntervals, $seg['s'], max($seg['e'], $seg['s'] + 0.2));
            }
            $seg['speaker'] = $who ?? ($seg['speaker'] ?? null);
            $out[] = $seg;
        }

        usort($out, fn ($a, $b) => $a['s'] <=> $b['s']);
        $final = [];
        foreach ($out as $seg) {
            $row = ['s' => round($seg['s'], 2), 'e' => round($seg['e'], 2), 'text' => mb_substr(trim((string) $seg['text']), 0, 4000), 'speaker' => $seg['speaker'] !== null ? mb_substr((string) $seg['speaker'], 0, 80) : null];
            if (! empty($seg['words'])) {
                $row['words'] = array_map(fn ($w) => [round((float) $w[0], 2), round((float) $w[1], 2), (string) $w[2]], $seg['words']);
            }
            if ($row['text'] !== '') {
                $final[] = $row;
            }
        }
        if (! $final) {
            throw new RuntimeException('No speech was found in the recording.');
        }

        return ['source' => $source, 'segments' => $final];
    }

    /** A segment's words grouped by who was talking (runs of fewer than 3 words join their neighbour). */
    private static function splitBySpeaker(array $seg, array $track): array
    {
        $runs = [];
        $prev = null;
        foreach ($seg['words'] as $w) {
            $mid = ($w[0] + $w[1]) / 2;
            $peer = null;
            foreach ($track as [$a, $b, $who]) {
                if ($mid >= $a && $mid < $b) {
                    $peer = $who;
                    break;
                }
            }
            $peer = $peer ?? $prev;
            if ($runs && end($runs)['peer'] === $peer) {
                $runs[count($runs) - 1]['words'][] = $w;
            } else {
                $runs[] = ['peer' => $peer, 'words' => [$w]];
            }
            $prev = $peer;
        }
        // short runs join the run before (or after, for the first)
        $merged = [];
        foreach ($runs as $r) {
            if ($merged && (count($r['words']) < 3 || end($merged)['peer'] === $r['peer'])) {
                $merged[count($merged) - 1]['words'] = array_merge($merged[count($merged) - 1]['words'], $r['words']);
            } else {
                $merged[] = $r;
            }
        }
        if (count($merged) > 1 && count($merged[0]['words']) < 3) {
            $merged[1]['words'] = array_merge($merged[0]['words'], $merged[1]['words']);
            array_shift($merged);
        }
        if (count($merged) < 2) {
            return [$seg];
        }

        return array_map(fn ($r) => [
            's' => $r['words'][0][0],
            'e' => end($r['words'])[1],
            'text' => implode(' ', array_column($r['words'], 2)),
            'peer' => $r['peer'],
            'words' => $r['words'],
        ], $merged);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** 12.5, "12.5", "02:30", "1:02:30.5" → seconds; null when it is not a time. */
    public static function seconds($v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return $v >= 0 ? (float) $v : null;
        }
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v >= 0 ? (float) $v : null;
        }
        if (preg_match('/^(?:(\d+):)?(\d{1,3}):(\d{1,2}(?:[.,]\d+)?)$/', $v, $m)) {
            return ((int) ($m[1] ?: 0)) * 3600 + ((int) $m[2]) * 60 + (float) str_replace(',', '.', $m[3]);
        }

        return null;
    }

    /** 754 → "12:34", 3754 → "1:02:34". */
    public static function clock(float $sec): string
    {
        $sec = max(0, (int) floor($sec));
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;

        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
    }

    /** A JSON list in an answer (fences, a sentence around it, or cut short at the output limit). */
    public static function jsonList(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $start = strpos($text, '[');
        if ($start === false) {
            $one = json_decode($text, true);
            if (is_array($one) && isset($one['segments']) && is_array($one['segments'])) {
                return $one['segments'];
            }

            return null;
        }
        $text = substr($text, $start);
        $end = strrpos($text, ']');
        if ($end !== false) {
            $v = json_decode(substr($text, 0, $end + 1), true);
            if (is_array($v)) {
                return $v;
            }
        }
        // cut short: keep every complete object
        $cut = strrpos($text, '}');
        while ($cut !== false && $cut > 0) {
            $v = json_decode(substr($text, 0, $cut + 1) . ']', true);
            if (is_array($v)) {
                return $v;
            }
            $cut = strrpos(substr($text, 0, $cut), '}');
        }

        return null;
    }

    private static function hint(MeetRecording $rec): string
    {
        $names = array_values(array_unique(array_filter(array_map('strval', (array) (self::speakers($rec)['names'] ?? [])))));
        $parts = [];
        if ($rec->title) {
            $parts[] = trim((string) $rec->title) . '.';
        }
        if ($names) {
            $parts[] = 'Speakers: ' . implode(', ', array_slice($names, 0, 12)) . '.';
        }

        return mb_substr(implode(' ', $parts), 0, 600);
    }

    private static function sizeOf(StudioMedia $media): int
    {
        $real = StudioStorage::size((string) $media->path);

        return $real > 0 ? $real : (int) $media->sizeBytes;
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    private static function check(Response $res, string $name): void
    {
        if ($res->successful()) {
            return;
        }
        $detail = (string) ($res->json('error.message') ?: mb_substr(strip_tags((string) $res->body()), 0, 200));
        $hint = match (true) {
            $res->status() === 401 || $res->status() === 403 => ' Check the ' . $name . ' key in Studio > Settings.',
            $res->status() === 413 => ' The file is too big for ' . $name . '.',
            $res->status() === 429 => ' The account is out of credit or over its rate limit.',
            default => '',
        };
        $detail = rtrim(mb_substr(trim($detail), 0, 200));
        if ($detail !== '' && ! preg_match('/[.!?]$/', $detail)) {
            $detail .= '.';
        }
        throw new RuntimeException($name . ' answered ' . $res->status() . ($detail !== '' ? ': ' . $detail : '.') . $hint);
    }
}
