<?php

namespace Tests\Feature\Studio;

use App\Models\StudioPost;
use App\Models\StudioSetting;
use App\Services\Studio\StudioPostMaker;
use App\Services\Studio\StudioText;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-14, the user: "AI writing results for social media are too short.
 * It should be long just like how [a Filipino coach] writes it right?" The
 * captions are long-form now (story-led, practical, short paragraphs), sized
 * per platform, with room enough that the answer is never cut off. The
 * coach's name never goes into a prompt.
 */
class StudioAiWritingTest extends StudioTestCase
{
    private function claude(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
    }

    private function answer(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn'];
    }

    /** A long Taglish caption: $paragraphs paragraphs of about 40 words, then hashtags. */
    private function longCaption(int $paragraphs = 8, string $tags = '#anee #farm #tips'): string
    {
        $p = "Alam mo ba, karamihan sa atin ay nagtatanim agad nang hindi muna sinusuri ang lupa. Sounds simple, right? Pero dito talaga nagsisimula ang problema, kasi hindi natin alam kung ano ang kulang. Kaya ang abono, minsan sobra, minsan kulang.";
        $body = implode("\n\n", array_fill(0, $paragraphs, $p));

        return "🌾 Bakit ka nagtatanim nang hindi muna tinitingnan ang lupa?\n\n" . $body . "\n\n💬 Ikaw, kailan ka huling nagpa-soil test?\n\n" . $tags;
    }

    public function test_a_scheduler_caption_is_long_form_in_the_house_voice(): void
    {
        $this->claude();
        $long = $this->longCaption(8);
        $this->assertGreaterThan(1500, mb_strlen($long));
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer($long))]);

        $caption = $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Why farmers should test the soil first', 'brandId' => $this->brand()->id, 'platforms' => ['facebook', 'linkedin'],
        ])->assertOk()->json('data.caption');

        $this->assertSame(mb_strlen($long), mb_strlen($caption), 'the long caption comes back whole (it was cut at 600 characters before)');
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];

            return str_contains($system, 'LONG-FORM, 180 to 350 words')
                && str_contains($system, 'THE VOICE')
                && str_contains($system, 'Story-led and practical')
                && str_contains($system, 'EMPTY LINE between paragraphs')
                && str_contains($system, 'mostly English with a light, easy Taglish touch')
                && ! str_contains($system, 'Pagulayan')
                && $r['output_config'] === ['effort' => 'medium']
                && $r['max_tokens'] >= 7000
                && ! isset($r['temperature']);
        });
    }

    public function test_a_caption_that_also_goes_to_pinterest_stays_within_its_limit(): void
    {
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer($this->longCaption(4, '#soil #farming')))]);

        $caption = StudioText::caption('Soil tests', $this->brand(), ['facebook', 'pinterest']);

        $this->assertLessThanOrEqual(500, mb_strlen($caption));
        $this->assertStringEndsWith("\n\n#soil #farming", $caption, 'the hashtags are kept when it is cut');
        $this->assertStringNotContainsString('…', $caption, 'cut at a whole line or sentence');
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'at most 480 characters in all') && ! str_contains((string) $r['system'], 'LONG-FORM'));
    }

    public function test_a_reddit_caption_is_long_and_plain(): void
    {
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer("I tested my soil before planting this year.\n\nHere is what I learned. #farm #soil"))]);

        $caption = StudioText::caption('Soil tests', $this->brand(), ['reddit']);

        $this->assertSame("I tested my soil before planting this year.\n\nHere is what I learned.", $caption);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'LONG and plain: 200 to 400 words') && str_contains((string) $r['system'], 'No hashtags, no emoji'));
    }

    public function test_a_person_and_short_platforms_get_their_own_notes(): void
    {
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer('Ok'))]);

        StudioText::caption('My week', $this->brand('johntugare'), ['instagram', 'tiktok']);

        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'first person')
            && str_contains((string) $r['system'], 'LONG-FORM, 120 to 220 words')
            && str_contains((string) $r['system'], 'easy Taglish, about 20 to 45 percent'));
    }

    public function test_the_word_range_follows_the_most_demanding_platform_within_the_strictest_limit(): void
    {
        $this->assertSame([180, 350], StudioText::wordRange(['facebook'], 5000));
        $this->assertSame([180, 292], StudioText::wordRange(['facebook', 'instagram'], 2200), 'Instagram\'s 2,200 characters hold it');
        $this->assertSame([150, 300], StudioText::wordRange(['linkedin'], 3000));
        $this->assertSame([150, 292], StudioText::wordRange(['linkedin', 'tiktok'], 2200));
        $this->assertSame([30, 50], StudioText::wordRange(['facebook', 'pinterest'], 500));
        $this->assertSame([60, 150], StudioText::wordRange(['youtube'], 5000));
    }

    public function test_post_maker_captions_are_long_and_get_room_to_finish(): void
    {
        $this->claude();
        $ig = $this->longCaption(10, '#anee #farm #soil #tips #ani');
        $this->assertGreaterThan(2200, mb_strlen($ig));
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->answer(json_encode(['options' => [$this->longCaption(6), 'Second']])))
            ->push($this->answer(json_encode(['options' => [$ig, 'Short one']])))]);

        $fb = StudioPostMaker::captions($this->brand(), 'facebook', 'Soil tests');
        $this->assertSame($this->longCaption(6), $fb[0], 'a long Facebook caption is kept whole');
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'Facebook: LONG-FORM, 180 to 350 words')
            && $r['max_tokens'] === 4000 + 4096 && $r['output_config'] === ['effort' => 'medium']);

        $insta = StudioPostMaker::captions($this->brand(), 'instagram', 'Soil tests');
        $this->assertLessThanOrEqual(2200, mb_strlen($insta[0]));
        $this->assertStringEndsWith("\n\n#anee #farm #soil #tips #ani", $insta[0], 'cut at a whole line, the hashtags kept');
    }

    public function test_fit_cuts_at_a_whole_line_and_keeps_the_hashtags(): void
    {
        $this->assertSame('Short.', StudioPostMaker::fit('Short.', 100));
        $text = "Line one is here.\n\nLine two is here.\n\nLine three is much longer than the rest of them.\n\n#a #b";
        $this->assertSame("Line one is here.\n\nLine two is here.\n\n#a #b", StudioPostMaker::fit($text, 50));
        $this->assertStringEndsWith('…', StudioPostMaker::fit(str_repeat('word ', 40), 50));
    }

    public function test_other_ai_calls_keep_low_effort_and_reasoning_models_get_room_on_top(): void
    {
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer('[{"body": "Rice is a *grass*", "answer": ""}]'))]);
        StudioText::trivia('rice');
        Http::assertSent(fn (Request $r) => $r['output_config'] === ['effort' => 'low'] && $r['max_tokens'] === 900 + 4096);

        StudioSetting::put('ai.text.provider', 'openai');
        StudioSetting::put('ai.openai.key', 'sk-test', true);
        StudioSetting::put('ai.text.model', 'gpt-5-mini');
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'A caption']]]])]);
        StudioText::caption('Soil', $this->brand(), ['facebook']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'openai') && $r['max_completion_tokens'] === 3000 + 4096 && ! isset($r['temperature']));
    }

    public function test_a_profile_share_knows_a_words_only_post_and_an_album(): void
    {
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer('Proud of this one.'))]);
        $words = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'caption' => 'Just words today.', 'status' => 'published', 'delete_status' => 'active']);
        $a = $this->media('image');
        $b = $this->media('image');
        $album = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $a->id, 'mediaIds' => [$a->id, $b->id], 'caption' => 'Two photos.', 'status' => 'published', 'delete_status' => 'active']);

        StudioText::profileShare($words, $this->brand(), null);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], 'What was posted: words only (no photo or video).'));

        StudioText::profileShare($album, $this->brand(), null);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], 'What was posted: 2 photos together (an album).'));
    }
}
