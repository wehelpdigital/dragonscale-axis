<?php

namespace Tests\Feature\Studio;

use App\Models\StudioSetting;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-24, the user: "in the ds axis scheduler have an option to read or transcribe the video clip being
 * posted (get a summmary) and get a caption over it with instruction from the write query, so in write in ai,
 * have a checkbox to analyze the content (image or video) + the prompt to create a better writeup output".
 * The browser sends the video's sound in WAV pieces (hear) and a few frames (look); the caption writer gets
 * what the AI saw ("seen") with the admin's words as the instructions.
 */
class StudioLookTest extends StudioTestCase
{
    /** A WAV of $seconds of quiet 16 kHz mono sound. */
    private function wav(int $seconds = 1): string
    {
        $n = 16000 * $seconds;

        return 'RIFF' . pack('V', 36 + $n * 2) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', $n * 2) . str_repeat("\x01\x00", $n);
    }

    private function hear(int $mediaId, string $body, ?User $as = null)
    {
        return $this->actingAs($as ?: $this->admin())->call('POST', route('studio-ai.hear', ['mediaId' => $mediaId]), [], [], [],
            ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function jpeg(): string
    {
        $im = imagecreatetruecolor(64, 36);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 140, 60));
        ob_start();
        imagejpeg($im, null, 80);

        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    private function claude(string ...$texts): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence, 'api.openai.com/*' => Http::response(['text' => 'unused'])]);
    }

    public function test_a_piece_of_the_videos_sound_is_written_down_by_openai_and_without_a_key_the_page_is_told(): void
    {
        $video = $this->media('video');
        $photo = $this->media('image');

        // no OpenAI or Gemini key: the page looks at the pictures only
        $this->hear($video->id, $this->wav())->assertStatus(409)->assertJsonPath('code', 'no_hearer');

        StudioSetting::put('ai.openai.key', 'sk-openai-test', true);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::sequence()
            ->push(['error' => ['message' => 'The model gpt-4o-mini-transcribe does not exist or you do not have access to it.']], 404)
            ->push(['text' => '  Magandang umaga! Free soil test ngayong Sabado sa barangay hall.  '])]);

        $this->hear($video->id, $this->wav())->assertOk()->assertJsonPath('data.said', 'Magandang umaga! Free soil test ngayong Sabado sa barangay hall.');
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertCount(2, $sent, 'a key that cannot use the newer model tries whisper-1');
        $this->assertStringContainsString('gpt-4o-mini-transcribe', $sent[0]->body());
        $this->assertStringContainsString('whisper-1', $sent[1]->body());
        $this->assertStringContainsString('filename="sound.wav"', $sent[1]->body());
        $this->assertSame('Bearer sk-openai-test', $sent[1]->header('Authorization')[0]);

        // only a video of this admin's, and only a WAV
        $this->hear($photo->id, $this->wav())->assertStatus(404);
        $this->hear($video->id, 'not a wav file at all, just words')->assertStatus(422)->assertJsonPath('message', 'The sound could not be read.');
        $this->hear($video->id, $this->wav(), $this->admin('other@example.test'))->assertStatus(404);
        Http::assertSentCount(2);
    }

    public function test_with_only_a_gemini_key_gemini_writes_the_sound_down_and_nothing_said_comes_back_empty(): void
    {
        $video = $this->media('video');
        StudioSetting::put('ai.gemini.key', 'gm-test', true);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['candidates' => [['content' => ['parts' => [['text' => 'Ito ang bagong tractor namin!']]]]]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '(nothing said)']]]]]])]);

        $this->hear($video->id, $this->wav())->assertOk()->assertJsonPath('data.said', 'Ito ang bagong tractor namin!');
        $this->hear($video->id, $this->wav())->assertOk()->assertJsonPath('data.said', '');
        Http::assertSent(function (Request $r) {
            return str_contains($r->url(), 'gemini-2.5-flash:generateContent')
                && $r['contents'][0]['parts'][0]['inline_data']['mime_type'] === 'audio/wav'
                && str_contains($r['contents'][0]['parts'][1]['text'], 'word for word');
        });
    }

    public function test_the_ai_looks_at_the_frames_with_what_is_said_and_the_caption_is_written_from_it_with_the_admins_words(): void
    {
        $video = $this->media('video', 1500, ['name' => 'Tractor demo.mp4', 'durationMs' => 75000]);
        $photo = $this->media('image', 900, ['name' => 'Team.jpg']);
        $seen = "Shows: a farmer drives a red tractor across a rice field.\nSaid: free soil test this Saturday at the barangay hall.\nText on screen: LIBRENG SOIL TEST\nFeel: an announcement\nMain point: a free soil test this Saturday.";
        $this->claude($seen, "🌾 Libreng soil test ngayong Sabado!\n\nPunta kayo sa barangay hall.\n\n#anee #farm");
        $frame = $this->jpeg();

        $res = $this->actingAs($this->admin())->postJson(route('studio-ai.look'), [
            'mediaIds' => [$video->id, $photo->id, 999999],
            'frames' => [
                ['mediaId' => $video->id, 'at' => 4.2, 'data' => $frame],
                ['mediaId' => $video->id, 'at' => 66, 'data' => $frame],
                ['mediaId' => $photo->id, 'at' => null, 'data' => $frame],
                ['mediaId' => $video->id, 'at' => 70, 'data' => 'data:image/jpeg;base64,bm90IGEgcGljdHVyZQ=='], // not a picture: left out
                ['mediaId' => 999999, 'at' => 1, 'data' => $frame],                                            // not the post's file: left out
            ],
            'heard' => 'Free soil test ngayong Sabado sa barangay hall.',
            'about' => 'Make it fun',
        ])->assertOk();
        $this->assertSame($seen, $res->json('data.seen'));
        Http::assertSent(function (Request $r) use ($frame) {
            $content = $r['messages'][0]['content'];
            if (! is_array($content) || count($content) !== 4) {
                return false;
            }
            $images = array_slice($content, 0, 3);
            $text = (string) $content[3]['text'];

            return collect($images)->every(fn ($c) => $c['type'] === 'image' && $c['source']['media_type'] === 'image/jpeg' && 'data:image/jpeg;base64,' . $c['source']['data'] === $frame)
                && str_contains((string) $r['system'], 'Text on screen:')
                && str_contains($text, 'a video of 1:15 ("Tractor demo.mp4"), a photo ("Team.jpg")')
                && str_contains($text, 'a frame of the video at 0:04; a frame of the video at 1:06; the photo "Team.jpg"')
                && str_contains($text, "written down from its sound):\nFree soil test ngayong Sabado sa barangay hall.")
                && str_contains($text, 'for context only; the caption writer gets it too): Make it fun');
        });

        // the caption: the admin's words are the instructions, what the AI saw gives the facts
        $caption = $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Make it fun', 'seen' => $seen, 'mediaId' => $video->id, 'brandId' => $this->brand()->id, 'platforms' => ['facebook'],
        ])->assertOk()->json('data.caption');
        $this->assertStringStartsWith('🌾 Libreng soil test', $caption);
        Http::assertSent(fn (Request $r) => is_string($r['messages'][0]['content'])
            && str_contains($r['messages'][0]['content'], "What the post is about: The person's instructions (follow them):\nMake it fun")
            && str_contains($r['messages'][0]['content'], "(the AI looked at it and listened to it; take the facts from here, and use the words people say in it where they fit):\n" . $seen));
    }

    public function test_a_look_without_words_or_with_no_sound_heard_and_its_refusals(): void
    {
        $video = $this->media('video');
        $this->claude("Shows: a sunset over a farm.\nSaid: not heard\nText on screen: none\nFeel: calm\nMain point: a calm evening on the farm.",
            "Shows: a farmer holding a bag of fertilizer.\nText on screen: none\nFeel: proud\nMain point: a new fertilizer.", 'Ang ganda ng gabi sa farm. 🌅');

        // the sound was not written down (no key, no sound): the AI is told, and looks at the pictures
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => [$video->id], 'frames' => [['mediaId' => $video->id, 'at' => 1, 'data' => $this->jpeg()]], 'heard' => null])->assertOk();
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'][1]['text'], '(not heard: the sound was not written down)'));

        // a photo has no sound to speak of
        $photo = $this->media('image');
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => [$photo->id], 'frames' => [['mediaId' => $photo->id, 'data' => $this->jpeg()]], 'heard' => null])->assertOk();
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'][1]['text'], 'The pictures, in order: the photo "clip.jpg".')
            && ! str_contains((string) $r['messages'][0]['content'][1]['text'], 'What is said'));

        // no words of the admin's: the caption is about what the file shows
        $this->actingAs($this->admin())->postJson(route('studio-ai.text'), ['kind' => 'caption', 'about' => '', 'seen' => 'Shows: a sunset over a farm.', 'platforms' => ['instagram']])->assertOk();
        Http::assertSent(fn (Request $r) => is_string($r['messages'][0]['content']) && str_contains($r['messages'][0]['content'], 'What the post is about: Write the caption about what the photo or video shows and says.'));

        // nothing to look at, files of no one, no AI key
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => [$video->id], 'frames' => [], 'heard' => ''])->assertStatus(502)
            ->assertJsonPath('message', 'There was nothing to look at: the pictures could not be taken out of the file.');
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => [999999]])->assertStatus(404);
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => []])->assertStatus(422)->assertJsonPath('message', 'Add a photo or video to the post first.');
        StudioSetting::put('ai.claude.key', '', true);
        $this->actingAs($this->admin())->postJson(route('studio-ai.look'), ['mediaIds' => [$video->id], 'frames' => [['mediaId' => $video->id, 'at' => 1, 'data' => $this->jpeg()]]])->assertStatus(422)
            ->assertJsonPath('message', 'Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
    }
}
