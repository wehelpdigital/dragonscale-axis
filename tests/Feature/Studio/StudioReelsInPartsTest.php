<?php

namespace Tests\Feature\Studio;

use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Services\Studio\StudioBestTime;

/**
 * 2026-12-26: reels in parts (the user: "if i upload 8 videos, it will auto append part 1 part 2 and so
 * on on the titles and upload all in just one schedule"). Two videos or more picked in the Scheduler's
 * composer with "Reels in parts" become one post per video, in their order: "Part 1", "Part 2"... (or
 * "Part 1 of 8", "1/8") at the end or the start of the first line of the words and the title, Part 1
 * at the time picked and each next part the chosen gap after the one before, all saved at once.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time).
 */
class StudioReelsInPartsTest extends StudioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StudioBestTime::$explore = 0.0;
    }

    protected function tearDown(): void
    {
        StudioBestTime::$explore = 0.15;
        parent::tearDown();
    }

    private function save(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => "Paano magtanim ng palay\nSundan ang bawat part! #anee", 'title' => 'Palay 101', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00',
        ], $body));
    }

    /** $n videos, in order. @return StudioMedia[] */
    private function videos(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = $this->media('video', 1500, ['name' => 'part' . $i . '.mp4']);
        }

        return $out;
    }

    private function ids(array $media): array
    {
        return array_map(fn (StudioMedia $m) => $m->id, $media);
    }

    public function test_three_videos_become_three_parts_one_every_gap(): void
    {
        $fb = $this->account('facebook');
        $yt = $this->account('youtube');
        $videos = $this->videos(3);

        $res = $this->save(['mediaIds' => $this->ids($videos), 'parts' => ['every' => 60, 'label' => 'partOf', 'place' => 'end'],
            'targets' => [['accountId' => $fb->id], ['accountId' => $yt->id, 'caption' => 'Ang tamang pagtatanim']]])->assertOk();
        $this->assertSame(3, $res->json('data.parts'));
        $this->assertSame('Scheduled 3 parts: Part 1 goes out Thu, Nov 26, 7:00 PM, then one every hour (Part 3 Thu, Nov 26, 9:00 PM).', $res->json('message'));

        $posts = StudioPost::whereIn('id', $res->json('data.ids'))->orderBy('id')->get();
        $this->assertCount(3, $posts);
        $key = $posts[0]->series['key'];
        foreach ($posts as $k => $post) {
            $part = $k + 1;
            $this->assertSame([$videos[$k]->id], $post->mediaIdList(), 'one video a part, in order');
            $this->assertSame("Paano magtanim ng palay - Part {$part} of 3\nSundan ang bawat part! #anee", $post->caption);
            $this->assertSame("Palay 101 - Part {$part} of 3", $post->title);
            $this->assertSame(['key' => $key, 'part' => $part, 'of' => 3, 'every' => 60, 'label' => 'partOf', 'place' => 'end'], $post->seriesPart());
            $this->assertFalse((bool) $post->autoTime);
            $this->assertSame('2026-11-26 ' . (18 + $part) . ':00', $post->scheduledAt->format('Y-m-d G:i'));

            $targets = $post->targets()->get()->keyBy('platform');
            $this->assertSame(['facebook', 'youtube'], $targets->keys()->sort()->values()->all());
            foreach ($targets as $t) {
                $this->assertSame('2026-11-26 ' . (18 + $part) . ':00', $t->scheduledAt->format('Y-m-d G:i'));
                $this->assertFalse((bool) $t->autoTime);
            }
            // a platform's own words get their part too; YouTube's title (the first line of its words) has it
            $this->assertSame("Ang tamang pagtatanim - Part {$part} of 3", $targets['youtube']->caption);
            $this->assertSame("Ang tamang pagtatanim - Part {$part} of 3", $targets['youtube']->options['title'] ?? null);
        }
        $this->assertNotSame($posts[0]->groupKey, $posts[1]->groupKey, 'each part is its own post');

        // the post window shows the part and its series
        $detail = $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $posts[1]->id]))->assertOk()->json('data.series');
        $this->assertSame([2, 3, 'hour'], [$detail['part'], $detail['of'], $detail['gap']]);
        $this->assertSame([1, 2, 3], array_column($detail['parts'], 'part'));
    }

    public function test_the_part_can_go_at_the_start_and_alone_when_there_are_no_words(): void
    {
        $fb = $this->account('facebook');
        $res = $this->save(['caption' => '', 'title' => '', 'mediaIds' => $this->ids($this->videos(2)), 'parts' => ['every' => 1440, 'label' => 'slash', 'place' => 'start'],
            'targets' => [['accountId' => $fb->id]]])->assertOk();
        $posts = StudioPost::whereIn('id', $res->json('data.ids'))->orderBy('id')->get();
        $this->assertSame(['1/2', '2/2'], $posts->pluck('caption')->all());
        $this->assertSame(['2026-11-26 19:00', '2026-11-27 19:00'], $posts->map(fn ($p) => $p->scheduledAt->format('Y-m-d H:i'))->all());
        $this->assertStringContainsString('then one every day', $res->json('message'));

        $this->assertSame("Part 2: Palay 101", StudioPost::withPart('Palay 101', 2, 8, 'part', 'start'));
        $this->assertSame('Part 2 of 8', StudioPost::withPart("\n  ", 2, 8, 'partOf'));
        $long = StudioPost::withPart(str_repeat('palay ', 40), 7, 8, 'partOf', 'end', 100);
        $this->assertSame(100, mb_strlen($long));
        $this->assertStringEndsWith('… - Part 7 of 8', $long);
    }

    public function test_a_part_that_cannot_be_saved_saves_none(): void
    {
        $yt = $this->account('youtube');
        $videos = $this->videos(3);
        // the second video is still being made (not ready): no part is saved
        $videos[1]->update(['status' => 'processing']);
        $this->save(['mediaIds' => $this->ids($videos), 'parts' => ['every' => 15], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422);
        $this->assertSame(0, StudioPost::count());

        // a photo among them: reels in parts take videos only; one video is not parts
        $photo = $this->media('image', 900);
        $this->save(['mediaIds' => [$videos[0]->id, $photo->id], 'parts' => ['every' => 15], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Reels in parts takes videos only: take the photos off, or post them together as one post.');
        $this->save(['mediaIds' => [$videos[0]->id], 'parts' => ['every' => 15], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Reels in parts needs two videos or more. Add videos, or post it as one post.');
        $this->save(['mediaIds' => $this->ids([$videos[0], $videos[2]]), 'parts' => ['every' => 7], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422);
        $this->assertSame(0, StudioPost::count());
    }

    public function test_a_failure_in_a_later_part_rolls_every_part_back(): void
    {
        $fb = $this->account('facebook');
        $videos = $this->videos(3);
        // the third video is too long for a Facebook reel; its part fails, so nothing is kept
        $videos[2]->update(['durationMs' => 50 * 60 * 1000]);
        $res = $this->save(['mediaIds' => $this->ids($videos), 'parts' => ['every' => 30], 'targets' => [['accountId' => $fb->id, 'options' => ['asReel' => true]]]])->assertStatus(422);
        $this->assertStringStartsWith('Part 3 of 3: ', (string) $res->json('message'));
        $this->assertSame(0, StudioPost::count());
    }

    public function test_a_draft_keeps_the_parts_until_it_is_scheduled(): void
    {
        $fb = $this->account('facebook');
        $videos = $this->videos(3);
        $res = $this->save(['when' => 'draft', 'mediaIds' => $this->ids($videos), 'parts' => ['every' => 120, 'label' => 'part', 'place' => 'end'],
            'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertStringStartsWith('Saved to Drafts as reels in parts (3 videos)', $res->json('message'));
        $draft = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame(['every' => 120, 'label' => 'part', 'place' => 'end'], $draft->partsDraft());
        $this->assertNull($draft->seriesPart());
        $this->assertSame($this->ids($videos), $draft->mediaIdList());

        // Post now is refused: the parts need their times
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $draft->id, 'action' => 'publishNow'])->assertStatus(422);

        // the composer opens it with the parts on
        $this->assertSame(['parts' => true, 'every' => 120, 'label' => 'part', 'place' => 'end', 'gap' => '2 hours'],
            $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $draft->id]))->assertOk()->json('data.series'));

        // Drafts says which part cannot go as it is
        $this->assertSame([], $this->actingAs($this->admin())->getJson(route('studio-drafts.data'))->assertOk()->json('data.drafts.0.problems'));
        $videos[2]->update(['durationMs' => 50 * 60 * 1000]);
        $problems = $this->actingAs($this->admin())->getJson(route('studio-drafts.data'))->assertOk()->json('data.drafts.0.problems');
        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('Part 3: ', $problems[0]);
        $videos[2]->update(['durationMs' => 12000]);

        // saved again as one post (parts off): no parts any more
        $this->save(['when' => 'draft', 'groupKey' => $draft->groupKey, 'mediaIds' => $this->ids($videos), 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertNull(StudioPost::active()->where('groupKey', $draft->groupKey)->first()->series);
    }
}
