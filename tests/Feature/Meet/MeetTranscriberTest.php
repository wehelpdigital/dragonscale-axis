<?php

namespace Tests\Feature\Meet;

use App\Models\StudioSetting;
use App\Services\Meet\MeetTranscriber;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

class MeetTranscriberTest extends MeetTestCase
{
    use MakesMeetRecordings;

    private int $recId = 0;

    private function whisper(): array
    {
        return [
            'task' => 'transcribe', 'language' => 'english', 'duration' => 20.0, 'text' => 'Hello everyone, welcome. Thanks Ana. So here is my answer.',
            'segments' => [
                ['id' => 0, 'seek' => 0, 'start' => 0.0, 'end' => 5.5, 'text' => ' Hello everyone, welcome.', 'tokens' => [], 'temperature' => 0, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01],
                ['id' => 1, 'seek' => 0, 'start' => 6.2, 'end' => 8.0, 'text' => ' Thanks Ana.', 'tokens' => [], 'temperature' => 0, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01],
                // runs across the change from Ben (to 12 s, then silence) to Ana (14 s on)
                ['id' => 2, 'seek' => 0, 'start' => 9.0, 'end' => 17.0, 'text' => ' So here is my answer and now it is my turn again', 'tokens' => [], 'temperature' => 0, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01],
                // silence whisper filled with words
                ['id' => 3, 'seek' => 0, 'start' => 18.0, 'end' => 20.0, 'text' => ' Thank you.', 'tokens' => [], 'temperature' => 0, 'avg_logprob' => -1.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.95],
            ],
            'words' => [
                ['word' => 'Hello', 'start' => 0.0, 'end' => 0.6], ['word' => 'everyone', 'start' => 0.7, 'end' => 1.4], ['word' => 'welcome', 'start' => 1.6, 'end' => 2.3],
                ['word' => 'Thanks', 'start' => 6.2, 'end' => 6.7], ['word' => 'Ana', 'start' => 6.8, 'end' => 7.4],
                ['word' => 'So', 'start' => 9.0, 'end' => 9.3], ['word' => 'here', 'start' => 9.4, 'end' => 9.8], ['word' => 'is', 'start' => 9.9, 'end' => 10.1], ['word' => 'my', 'start' => 10.2, 'end' => 10.5], ['word' => 'answer', 'start' => 10.6, 'end' => 11.4],
                ['word' => 'and', 'start' => 14.1, 'end' => 14.3], ['word' => 'now', 'start' => 14.4, 'end' => 14.7], ['word' => 'it', 'start' => 14.8, 'end' => 14.9], ['word' => 'is', 'start' => 15.0, 'end' => 15.2], ['word' => 'my', 'start' => 15.3, 'end' => 15.5], ['word' => 'turn', 'start' => 15.6, 'end' => 16.0], ['word' => 'again', 'start' => 16.1, 'end' => 16.8],
            ],
            'usage' => ['type' => 'duration', 'seconds' => 20],
        ];
    }

    public function test_whisper_verbose_json_becomes_the_transcript_with_speakers_from_the_track(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        $audio = $this->audio();
        $rec = $this->recording(['audioMediaId' => $audio->id, 'durationMs' => 20000]);
        $this->recId = $rec->id;
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response($this->whisper())]);

        $out = MeetTranscriber::transcribe($rec);

        $this->assertSame('openai', $out['source']);
        $seg = $out['segments'];
        $this->assertSame(['s' => 0.0, 'e' => 5.5, 'text' => 'Hello everyone, welcome.', 'speaker' => 'Ana'], array_diff_key($seg[0], ['words' => 1]));
        $this->assertSame([[0.0, 0.6, 'Hello'], [0.7, 1.4, 'everyone'], [1.6, 2.3, 'welcome']], $seg[0]['words']);
        $this->assertSame('Ben', $seg[1]['speaker']);
        $this->assertSame('Thanks Ana.', $seg[1]['text']);
        // the long segment is split where Ana takes over (the silence between keeps Ben)
        $this->assertSame('Ben', $seg[2]['speaker']);
        $this->assertSame('So here is my answer', $seg[2]['text']);
        $this->assertSame('Ana', $seg[3]['speaker']);
        $this->assertSame('and now it is my turn again', $seg[3]['text']);
        $this->assertEquals(14.1, $seg[3]['s']);
        // "Thank you." over silence is dropped
        $this->assertCount(4, $seg);

        Http::assertSent(function (Request $r) {
            if (! $r->isMultipart()) {
                return false;
            }
            $parts = collect($r->data());
            $value = fn ($name) => $parts->where('name', $name)->pluck('contents')->all();

            return $r->url() === 'https://api.openai.com/v1/audio/transcriptions'
                && $r->hasHeader('Authorization', 'Bearer sk-openai-test')
                && $value('model') === ['whisper-1']
                && $value('response_format') === ['verbose_json']
                && $value('timestamp_granularities[]') === ['word', 'segment']
                && ($parts->firstWhere('name', 'file')['filename'] ?? '') === 'recording-' . $this->recId . '.mp3'
                && ($parts->firstWhere('name', 'file')['headers']['Content-Type'] ?? '') === 'audio/webm'
                && str_contains(implode(' ', $value('prompt')), 'Ana');
        });
    }

    public function test_the_audio_copy_is_sent_before_the_video(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        $audio = $this->audio(321);
        $rec = $this->recording(['audioMediaId' => $audio->id]);
        $this->assertSame($audio->id, MeetTranscriber::sourceMedia($rec)->id);
        $rec->update(['audioMediaId' => null]);
        $this->assertSame($rec->mediaId, MeetTranscriber::sourceMedia($rec->fresh())->id);
    }

    public function test_gemini_uploads_the_file_waits_for_it_reads_json_segments_and_deletes_it(): void
    {
        Sleep::fake();
        StudioSetting::put('ai.gemini.key', 'gm-test', true);
        $audio = $this->audio(5000);
        $rec = $this->recording(['audioMediaId' => $audio->id, 'durationMs' => 20000]);
        $polls = 0;
        Http::fake(function (Request $r) use (&$polls) {
            $url = $r->url();
            if ($url === 'https://generativelanguage.googleapis.com/upload/v1beta/files' && $r->header('X-Goog-Upload-Command') === ['start']) {
                return Http::response(['file' => []], 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/files?upload_id=up-1&upload_protocol=resumable']);
            }
            if (str_contains($url, 'upload_id=up-1')) {
                return Http::response(['file' => ['name' => 'files/abc-123', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc-123', 'mimeType' => 'audio/webm', 'state' => 'PROCESSING']]);
            }
            if ($url === 'https://generativelanguage.googleapis.com/v1beta/files/abc-123' && $r->method() === 'GET') {
                $polls++;

                return Http::response(['name' => 'files/abc-123', 'state' => $polls < 2 ? 'PROCESSING' : 'ACTIVE']);
            }
            if ($url === 'https://generativelanguage.googleapis.com/v1beta/files/abc-123' && $r->method() === 'DELETE') {
                return Http::response([]);
            }
            if (str_contains($url, ':generateContent')) {
                return Http::response(['candidates' => [['content' => ['parts' => [
                    ['text' => 'Thinking about who speaks…', 'thought' => true],
                    ['text' => '```json' . "\n" . '[{"start": 0.5, "end": 4.0, "speaker": "Speaker 1", "text": "Kumusta kayo, welcome sa show."}, {"start": "00:07", "end": "00:10.5", "speaker": null, "text": "Salamat, Ana."}]' . "\n```"],
                ]], 'finishReason' => 'STOP']]]);
            }

            return Http::response(['error' => ['message' => 'unexpected ' . $r->method() . ' ' . $url]], 500);
        });

        $out = MeetTranscriber::transcribe($rec);

        $this->assertSame('gemini', $out['source']);
        $this->assertSame([
            ['s' => 0.5, 'e' => 4.0, 'text' => 'Kumusta kayo, welcome sa show.', 'speaker' => 'Ana'],
            ['s' => 7.0, 'e' => 10.5, 'text' => 'Salamat, Ana.', 'speaker' => 'Ben'],
        ], $out['segments']);
        $this->assertSame(2, $polls);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/upload/v1beta/files'
            && $r->header('X-Goog-Upload-Protocol') === ['resumable']
            && $r->header('X-Goog-Upload-Header-Content-Length') === ['5000']
            && $r->header('X-Goog-Upload-Header-Content-Type') === ['audio/webm']
            && $r->header('x-goog-api-key') === ['gm-test']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'upload_id=up-1')
            && $r->header('X-Goog-Upload-Command') === ['upload, finalize'] && $r->header('X-Goog-Upload-Offset') === ['0'] && strlen($r->body()) === 5000);
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'models/gemini-2.5-flash:generateContent')) {
                return false;
            }
            $parts = $r['contents'][0]['parts'];

            return $parts[0]['file_data'] === ['mime_type' => 'audio/webm', 'file_uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc-123']
                && $r['generationConfig']['responseMimeType'] === 'application/json'
                && $r['generationConfig']['thinkingConfig'] === ['thinkingBudget' => 0];
        });
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://generativelanguage.googleapis.com/v1beta/files/abc-123');
    }

    public function test_without_keys_the_live_captions_make_the_transcript(): void
    {
        $rec = $this->recording(['durationMs' => 30000]);
        $this->caption($rec, 1.0, 3.5, 'Good evening everyone');
        $this->caption($rec, 7.0, 9.0, 'Hi Ana, thanks for having me', 'Ben', 'p-ben');
        $this->caption($rec, -60, -50, 'Before the recording'); // outside its time
        $this->caption($rec, 120, 125, 'After the recording');

        $out = MeetTranscriber::transcribe($rec);

        $this->assertSame('captions', $out['source']);
        $this->assertSame([
            ['s' => 1.0, 'e' => 3.5, 'text' => 'Good evening everyone', 'speaker' => 'Ana'],
            ['s' => 7.0, 'e' => 9.0, 'text' => 'Hi Ana, thanks for having me', 'speaker' => 'Ben'],
        ], $out['segments']);
        $this->assertSame('captions', MeetTranscriber::provider());
    }

    public function test_captions_name_the_speakers_when_there_is_no_speaker_track(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        $rec = $this->recording(['speakers' => null, 'audioMediaId' => $this->audio()->id, 'durationMs' => 20000]);
        $this->caption($rec, 0.2, 5.0, 'hello everyone welcome', 'Carla', 'p-carla');
        Http::fake(['api.openai.com/*' => Http::response(['text' => 'Hello everyone, welcome.', 'segments' => [['start' => 0.0, 'end' => 5.5, 'text' => 'Hello everyone, welcome.', 'no_speech_prob' => 0.01, 'avg_logprob' => -0.2]], 'words' => []])]);

        $out = MeetTranscriber::transcribe($rec);

        $this->assertSame('Carla', $out['segments'][0]['speaker']);
    }

    public function test_a_file_over_25_mb_is_refused_by_openai_alone_and_goes_to_gemini_when_there_is_a_key(): void
    {
        Sleep::fake();
        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        StudioSetting::put('meet.transcribe.provider', 'openai');
        $big = $this->audio(26 * 1024 * 1024);
        $rec = $this->recording(['audioMediaId' => $big->id, 'durationMs' => 20000]);
        Http::fake([]);

        try {
            MeetTranscriber::transcribe($rec);
            $this->fail('A 26 MB file went to OpenAI.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('at most 25 MB', $e->getMessage());
            $this->assertStringContainsString('Gemini key', $e->getMessage());
        }
        Http::assertNothingSent();

        // with a Gemini key it goes there, in 8 MiB pieces
        StudioSetting::put('ai.gemini.key', 'gm-test', true);
        $pieces = [];
        Http::fake(function (Request $r) use (&$pieces) {
            if ($r->header('X-Goog-Upload-Command') === ['start']) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/files?upload_id=big']);
            }
            if (str_contains($r->url(), 'upload_id=big')) {
                $pieces[] = [$r->header('X-Goog-Upload-Offset')[0], $r->header('X-Goog-Upload-Command')[0], strlen($r->body())];

                return Http::response($r->header('X-Goog-Upload-Command')[0] === 'upload' ? [] : ['file' => ['name' => 'files/big1', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/big1', 'state' => 'ACTIVE']]);
            }
            if (str_contains($r->url(), ':generateContent')) {
                return Http::response(['candidates' => [['content' => ['parts' => [['text' => '[{"start": 1, "end": 3, "text": "Hi"}]']]]]]]);
            }

            return Http::response([]);
        });

        $out = MeetTranscriber::transcribe($rec);

        $this->assertSame('gemini', $out['source']);
        $piece = 8 * 1024 * 1024;
        $this->assertSame([
            ['0', 'upload', $piece], [(string) $piece, 'upload', $piece], [(string) (2 * $piece), 'upload', $piece], [(string) (3 * $piece), 'upload, finalize', 2 * 1024 * 1024],
        ], $pieces);
    }

    public function test_long_recordings_go_to_gemini_in_windows(): void
    {
        StudioSetting::put('ai.gemini.key', 'gm-test', true);
        $rec = $this->recording(['audioMediaId' => $this->audio()->id, 'durationMs' => 70 * 60 * 1000]);
        $asked = [];
        Http::fake(function (Request $r) use (&$asked) {
            if ($r->header('X-Goog-Upload-Command') === ['start']) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://generativelanguage.googleapis.com/upload/v1beta/files?upload_id=w']);
            }
            if (str_contains($r->url(), 'upload_id=w')) {
                return Http::response(['file' => ['name' => 'files/w1', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/w1', 'state' => 'ACTIVE']]);
            }
            if (str_contains($r->url(), ':generateContent')) {
                $prompt = $r['contents'][0]['parts'][1]['text'];
                $asked[] = $prompt;
                preg_match('/seconds (\d+) to (\d+)/', $prompt, $m);
                $from = (int) $m[1];
                // the second window answers with times from its own start
                $t = count($asked) === 2 ? 10 : $from + 10;

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([['start' => $t, 'end' => $t + 4, 'text' => 'Part ' . count($asked)]])]]]]]]);
            }

            return Http::response([]);
        });

        $out = MeetTranscriber::transcribe($rec);

        $this->assertCount(3, $asked);
        $this->assertStringContainsString('seconds 0 to 1800', $asked[0]);
        $this->assertStringContainsString('seconds 3600 to 4200', $asked[2]);
        $this->assertSame([10.0, 1810.0, 3610.0], array_column($out['segments'], 's'));
    }

    public function test_no_key_and_no_captions_is_a_clear_error(): void
    {
        $rec = $this->recording();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('add an OpenAI or Gemini key');
        MeetTranscriber::transcribe($rec);
    }

    public function test_an_openai_error_says_what_happened(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        $rec = $this->recording(['audioMediaId' => $this->audio()->id]);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided']], 401)]);
        $this->expectExceptionMessage('OpenAI answered 401: Incorrect API key provided. Check the OpenAI key in Studio > Settings.');
        MeetTranscriber::transcribe($rec);
    }

    public function test_times_and_lists_are_read_leniently(): void
    {
        $this->assertSame(754.2, MeetTranscriber::seconds('12:34.2'));
        $this->assertSame(3754.0, MeetTranscriber::seconds('1:02:34'));
        $this->assertSame(65.0, MeetTranscriber::seconds('65'));
        $this->assertSame(4502.0, MeetTranscriber::seconds('75:02'));
        $this->assertNull(MeetTranscriber::seconds('soon'));
        $this->assertSame('12:34', MeetTranscriber::clock(754.9));
        $this->assertSame('1:02:34', MeetTranscriber::clock(3754));
        // cut short at the output limit: the complete objects are kept
        $this->assertSame([['start' => 1, 'text' => 'a'], ['start' => 2, 'text' => 'b']], MeetTranscriber::jsonList('[{"start": 1, "text": "a"}, {"start": 2, "text": "b"}, {"start": 3, "te'));
    }
}
