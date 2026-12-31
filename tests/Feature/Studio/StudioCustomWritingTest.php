<?php

namespace Tests\Feature\Studio;

use App\Models\StudioLibraryPost;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioSetting;
use App\Models\StudioVoiceSample;
use App\Services\Studio\StudioPostLibrary;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioVoice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-18, the user: "for the content, we want to have a button to tag it as custom.
 * custom posts are technically saved for learning in the library of the AI writer so that it
 * slowly learns and follows how i personally create my posts and know it." And: "the ability
 * to do a post that is text only as well as a post with emojis."
 *
 * A post tagged Custom (Scheduler or Post library) keeps its words in studio_voice_samples
 * (Studio > My writing, where posts can be pasted too). The AI writes notes on the way of
 * writing from them (StudioVoice::learn, also on its own in studio:run --ai), and every
 * caption writer gets the notes and a few of the posts. Write with AI takes an emoji choice:
 * a few, lots, or none (text only: none ever comes back).
 */
class StudioCustomWritingTest extends StudioTestCase
{
    private const MINE = "Real talk: hindi ko alam dati na ang lupa pala ang unang kailangan tingnan.\n\nSo ngayon, bago magtanim, soil test muna. Simple lang, pero laking tipid.";

    private function claude(?string $text = null): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        if ($text !== null) {
            Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn'])]);
        }
    }

    private function save(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => self::MINE, 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [],
        ], $body));
    }

    private function libraryPost(array $captions): StudioLibraryPost
    {
        $post = StudioLibraryPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'pillarId' => StudioPostPillar::where('pillarKey', 'educational')->value('id'),
            'title' => 'Soil', 'template' => 'libtop', 'words' => ['headline' => 'Soil'], 'source' => 'manual', 'delete_status' => 'active']);
        StudioPostLibrary::makeFiles($post, $captions, array_keys($captions));

        return $post->fresh();
    }

    private function sample(string $text, ?int $brandId = null, ?string $platform = null): StudioVoiceSample
    {
        return StudioVoice::addManual($this->admin()->id, $brandId, $platform, $text);
    }

    public function test_a_custom_post_keeps_its_words_for_the_ai_writer(): void
    {
        $fb = $this->account('facebook');
        $li = $this->account('linkedin');
        $own = 'On LinkedIn I keep it short: one lesson from the farm this week, and a question for you at the end.';

        $res = $this->save(['custom' => true, 'targets' => [['accountId' => $fb->id], ['accountId' => $li->id, 'caption' => $own]]])->assertOk();
        $this->assertStringContainsString('Kept in My writing: the AI writer learns from it.', $res->json('message'));

        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertTrue($post->custom);
        $rows = StudioVoiceSample::active()->orderBy('id')->get();
        $this->assertSame([self::MINE, $own], $rows->pluck('text')->all(), 'the main caption once, and the platform\'s own one');
        $this->assertSame([null, 'linkedin'], $rows->pluck('platform')->all());
        $this->assertSame(['post', 'post'], $rows->pluck('source')->all());
        $this->assertSame([$post->id, $post->id], $rows->pluck('sourceId')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($this->brand()->id, (int) $rows[0]->brandId);
        $this->assertTrue(StudioVoice::stale(), 'the notes are written again on the next AI run');

        // saved again the same: nothing twice; the tag off: its words leave
        $this->save(['custom' => true, 'groupKey' => $post->groupKey, 'targets' => [['accountId' => $fb->id], ['accountId' => $li->id, 'caption' => $own]]])->assertOk();
        $this->assertSame(2, StudioVoiceSample::active()->count());
        $this->save(['custom' => false, 'groupKey' => $post->groupKey, 'targets' => [['accountId' => $fb->id], ['accountId' => $li->id, 'caption' => $own]]])->assertOk();
        $this->assertSame(0, StudioVoiceSample::active()->count());
        $this->assertFalse($post->fresh()->custom);
    }

    public function test_a_post_not_tagged_custom_teaches_nothing_and_short_words_are_left_out(): void
    {
        $fb = $this->account('facebook');

        $this->save(['targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->save(['custom' => true, 'caption' => 'New post soon!', 'targets' => [['accountId' => $fb->id]]])->assertOk()
            ->assertJsonPath('message', 'Scheduled for Thu, Nov 26, 7:00 PM. Tagged Custom, but its words are too short to learn from (8 words at least).');

        $this->assertSame(0, StudioVoiceSample::count());
    }

    public function test_the_same_words_are_kept_once(): void
    {
        $fb = $this->account('facebook');
        $this->save(['custom' => true, 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->save(['custom' => true, 'caption' => self::MINE . "\n\n", 'targets' => [['accountId' => $fb->id]]])->assertOk();

        $this->assertSame(1, StudioVoiceSample::active()->count());
        $this->actingAs($this->admin())->postJson(route('studio-writing.save'), ['text' => self::MINE])->assertStatus(422)
            ->assertJsonPath('message', 'These words are in your writing already (Scheduler post).');
    }

    public function test_a_post_library_post_can_be_tagged_custom(): void
    {
        $post = $this->libraryPost([
            'facebook' => self::MINE,
            'linkedin' => 'One lesson from the farm this week: test the soil before you plant, it saves money.',
        ]);

        $res = $this->actingAs($this->admin())->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'custom', 'on' => 1])->assertOk();
        $res->assertJsonPath('data.custom', true)->assertJsonPath('data.kept', 2)
            ->assertJsonPath('message', 'Tagged Custom: its 2 captions are in My writing, for the AI writer to learn from.');
        $this->assertTrue($post->fresh()->custom);
        $this->assertSame(['facebook', 'linkedin'], StudioVoiceSample::active()->where('source', 'library')->orderBy('id')->pluck('platform')->all());

        // a caption changed and saved: the words follow
        $file = $post->files()->where('platform', 'linkedin')->first();
        $this->actingAs($this->admin())->postJson(route('studio-posts.save'), ['id' => $post->id, 'title' => 'Soil', 'pillarId' => $post->pillarId, 'words' => ['headline' => 'Soil'], 'files' => [['id' => $file->id, 'caption' => 'A new lesson this week: water early in the morning, the plants drink more of it.']]])->assertOk();
        $this->assertContains('A new lesson this week: water early in the morning, the plants drink more of it.', StudioVoiceSample::active()->pluck('text')->all());
        $this->assertSame(2, StudioVoiceSample::active()->count());

        $this->actingAs($this->admin())->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'custom', 'on' => 0])->assertOk()
            ->assertJsonPath('message', 'No longer Custom: its captions left My writing.');
        $this->assertSame(0, StudioVoiceSample::active()->count());
    }

    public function test_my_writing_lists_adds_and_lets_a_post_go(): void
    {
        $jt = $this->brand('johntugare');
        $this->actingAs($this->admin())->get(route('studio-writing.index'))->assertOk()
            ->assertSee('What the AI learned')->assertSee('studio-writing.js', false)->assertSee('data-textstyle', false);

        $this->actingAs($this->admin())->postJson(route('studio-writing.save'), ['text' => 'Too short to learn'])->assertStatus(422)
            ->assertJsonPath('message', 'Paste a whole post you wrote (at least 8 words), so the AI has something to learn from.');
        $this->actingAs($this->admin())->postJson(route('studio-writing.save'), ['text' => self::MINE, 'platform' => 'myspace'])->assertStatus(422);
        $id = $this->actingAs($this->admin())->postJson(route('studio-writing.save'), ['text' => self::MINE, 'brandId' => $jt->id, 'platform' => 'linkedin'])->assertOk()->json('data.id');

        $data = $this->actingAs($this->admin())->getJson(route('studio-writing.data'))->assertOk()->json('data');
        $this->assertSame(1, $data['count']);
        $this->assertSame(self::MINE, $data['samples'][0]['text']);
        $this->assertSame($jt->name, $data['samples'][0]['brand']);
        $this->assertSame('Added here', $data['samples'][0]['sourceLabel']);
        $this->assertSame(26, $data['samples'][0]['words']);
        $this->assertNull($data['notes']);
        $this->assertSame(1, $data['byBrand'][$jt->id]);
        $this->assertSame([], $this->actingAs($this->admin())->getJson(route('studio-writing.data', ['brand' => $this->brand()->id]))->json('data.samples'), 'another company\'s posts only');

        $this->actingAs($this->admin())->postJson(route('studio-writing.action'), ['action' => 'remove', 'id' => $id])->assertOk();
        $this->actingAs($this->admin())->postJson(route('studio-writing.action'), ['action' => 'remove', 'id' => $id])->assertStatus(404);
        $this->assertSame(0, StudioVoiceSample::active()->count());
    }

    public function test_the_ai_learns_the_way_of_writing_from_three_posts(): void
    {
        $this->claude("1. Opens with \"Real talk\" or a question.\n**Short lines**, lots of white space.\n\n- Taglish, mostly English.\n• Ends with a question.");
        $this->sample(self::MINE);
        $this->actingAs($this->admin())->postJson(route('studio-writing.action'), ['action' => 'learn'])->assertStatus(422)
            ->assertJsonPath('message', 'Tag at least 3 posts you wrote as Custom (or add them on this page) first. There is 1 so far.');

        $this->sample('Second one: nagtanim ako ng kamatis this week, at eto ang natutunan ko sa tubig.');
        $this->sample('Third one: kung may tanong ka sa abono, comment lang, sasagutin ko isa-isa this weekend.');
        $res = $this->actingAs($this->admin())->postJson(route('studio-writing.action'), ['action' => 'learn'])->assertOk();

        $this->assertSame("- Opens with \"Real talk\" or a question.\n- Short lines, lots of white space.\n- Taglish, mostly English.\n- Ends with a question.", $res->json('data.notes'));
        $this->assertFalse(StudioVoice::stale());
        $data = $this->actingAs($this->admin())->getJson(route('studio-writing.data'))->json('data');
        $this->assertSame(3, $data['notes']['from']);
        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'You study how one person writes') && str_contains($r['messages'][0]['content'], 'kamatis'));
    }

    public function test_the_ai_run_learns_again_after_new_posts_but_not_twice(): void
    {
        $this->claude('- Short lines.');
        $this->assertFalse(StudioVoice::learnIfDue(), 'no posts yet');
        $this->sample(self::MINE);
        $this->sample('Second one: nagtanim ako ng kamatis this week, at eto ang natutunan ko sa tubig.');
        $this->assertFalse(StudioVoice::learnIfDue(), 'two posts are not enough');
        $this->sample('Third one: kung may tanong ka sa abono, comment lang, sasagutin ko isa-isa this weekend.');

        $this->assertTrue(StudioVoice::learnIfDue());
        $this->assertSame('- Short lines.', StudioVoice::notes($this->admin()->id)['text']);
        $this->assertFalse(StudioVoice::learnIfDue(), 'nothing new since');
        Http::assertSentCount(1);
    }

    public function test_the_caption_writer_follows_my_writing(): void
    {
        $this->claude("Real talk: tubig muna bago abono.\n\nSimple lang, pero laking tipid.");
        $jt = $this->brand('johntugare');
        $this->sample(self::MINE, $this->brand()->id, 'facebook');
        $this->sample('My own profile post: I tried something new on the farm today and wrote down every step.', $jt->id, 'linkedin');
        StudioSetting::put(StudioVoice::key('notes', $this->admin()->id), "- Opens with \"Real talk\".\n- Ends with a question.");

        $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Watering before fertilizing', 'brandId' => $this->brand()->id, 'platforms' => ['facebook'],
        ])->assertOk();

        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $mine = mb_strpos($system, 'Real talk: hindi ko alam dati');
            $theirs = mb_strpos($system, 'My own profile post');

            return str_contains($system, 'HOW THE ADMIN WRITES')
                && str_contains($system, '- Ends with a question.')
                && str_contains($system, '--- THEIR OWN POST 1 (anee.io, Facebook')
                && $mine !== false && $theirs !== false && $mine < $theirs; // the same company and platform first
        });
    }

    public function test_no_posts_of_my_own_means_no_block(): void
    {
        $uid = $this->admin()->id;
        $this->assertSame('', StudioVoice::block($this->brand(), ['facebook'], $uid));
        $this->sample(self::MINE);
        $this->assertStringContainsString('HOW THE ADMIN WRITES', StudioVoice::block($this->brand(), ['facebook'], $uid));
        // (2026-12-31) another admin's writer never gets my posts, and nobody's when no admin is given
        $this->assertSame('', StudioVoice::block($this->brand(), ['facebook'], $this->admin('mira@example.test')->id));
        $this->assertSame('', StudioVoice::block($this->brand(), ['facebook']));
    }

    public function test_a_text_only_caption_has_no_emoji_and_lots_asks_for_more(): void
    {
        $this->claude("👉 Tubig muna ✅ bago abono 🇵🇭\n\n💡 Tip: diligan sa umaga.\n\nComment ka lang 👇");

        $caption = $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Watering before fertilizing', 'brandId' => $this->brand()->id, 'platforms' => ['facebook'], 'emoji' => 'none',
        ])->assertOk()->json('data.caption');

        $this->assertSame("Tubig muna bago abono\n\nTip: diligan sa umaga.\n\nComment ka lang", $caption);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'EMOJI: NONE AT ALL'));

        $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Watering before fertilizing', 'brandId' => $this->brand()->id, 'platforms' => ['facebook'], 'emoji' => 'many',
        ])->assertOk()->assertJsonPath('data.caption', "👉 Tubig muna ✅ bago abono 🇵🇭\n\n💡 Tip: diligan sa umaga.\n\nComment ka lang 👇");
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'EMOJI: generous') && str_contains((string) $r['system'], '10 to 18'));

        // a choice it does not know is "a few"
        $this->actingAs($this->admin())->postJson(route('studio-ai.text'), [
            'kind' => 'caption', 'about' => 'Watering before fertilizing', 'brandId' => $this->brand()->id, 'platforms' => ['facebook'], 'emoji' => 'loads',
        ])->assertOk()->assertJsonPath('data.caption', "👉 Tubig muna ✅ bago abono 🇵🇭\n\n💡 Tip: diligan sa umaga.\n\nComment ka lang 👇");
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => ! str_contains((string) $r['system'], 'EMOJI: NONE') && ! str_contains((string) $r['system'], 'EMOJI: generous'));
    }

    public function test_the_post_maker_writes_text_only_captions_too(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['options' => ["🌱 Soil first ✅\n\nThen plant 👇", 'Second 🌾 one']])]], 'stop_reason' => 'end_turn'])]);
        $this->sample(self::MINE);

        $this->actingAs($this->admin())->postJson(route('studio-make.captions'), [
            'brandId' => $this->brand()->id, 'platform' => 'facebook', 'brief' => 'Soil tests', 'emoji' => 'none',
        ])->assertOk()->assertJsonPath('data.options', ["Soil first\n\nThen plant", 'Second one']);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'EMOJI: NONE AT ALL') && str_contains((string) $r['system'], 'HOW THE ADMIN WRITES'));
    }

    public function test_the_emoji_rules_and_the_emoji_remover(): void
    {
        $this->assertSame('', StudioText::emojiRule('some'));
        $this->assertSame("Hello world\nTip: water daily\nPlain line", StudioText::noEmoji("👉 Hello ✅ world 🇵🇭\n💡 Tip: water daily\nPlain line"));
        $this->assertSame('Keep 𝗯𝗼𝗹𝗱 and #tags and 2026', StudioText::noEmoji('Keep 𝗯𝗼𝗹𝗱 and #tags and 2026 🎉'), 'styled letters, hashtags and numbers stay');
    }
}
