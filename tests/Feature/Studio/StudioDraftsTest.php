<?php

namespace Tests\Feature\Studio;

use App\Models\StudioMedia;
use App\Models\StudioPost;

/**
 * 2026-12-18, the user: "in the studio, add a feature to save a post to drafts in the new post and have a
 * module to go back to those". The composer's "Save to drafts" keeps a post as it is, at any step,
 * finished or not (the checks come when it is scheduled); Studio > Drafts lists the drafts (one card
 * per post made together), says what each still needs, opens one again in the composer and deletes one.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time).
 */
class StudioDraftsTest extends StudioTestCase
{
    private function photo(): StudioMedia
    {
        return $this->media('image', 900, ['width' => 1080, 'height' => 1350]);
    }

    private function draft(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => '', 'when' => 'draft', 'mediaIds' => [], 'targets' => [],
        ], $body));
    }

    private function cards(array $query = []): array
    {
        return $this->actingAs($this->admin())->getJson(route('studio-drafts.data', $query))->assertOk()->json('data');
    }

    public function test_a_post_is_saved_to_drafts_at_any_step_finished_or_not(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');

        // nothing yet: nothing to keep
        $this->draft(['brandId' => $this->brand()->id])->assertStatus(422)
            ->assertJsonPath('message', 'Nothing to keep yet: tick where it goes, add a photo, video or link, or write something first.');

        // only words, no account ticked yet (step 1 skipped): kept for the company the composer names
        $res = $this->draft(['brandId' => $this->brand()->id, 'caption' => 'Idea: rice planting tips'])->assertOk()
            ->assertJsonPath('message', 'Saved to Drafts. Finish it any time in Studio > Drafts.');
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame(['draft', null, 0], [$post->status, $post->scheduledAt, $post->targets()->count()]);

        // unfinished: Instagram with words only and a Facebook Page with no group picked are kept as they are ...
        $res = $this->draft(['caption' => 'Words only for now', 'targets' => [
            ['accountId' => $ig->id], ['accountId' => $fb->id, 'options' => ['shareGroups' => []]],
        ]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame('draft', $post->status);
        $this->assertSame(['draft', 'draft'], $post->targets()->orderBy('id')->pluck('status')->all());
        // ... and scheduling the same is refused until it is finished
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), [
            'group' => true, 'caption' => 'Words only for now', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [],
            'groupKey' => $post->groupKey, 'targets' => [['accountId' => $ig->id]],
        ])->assertStatus(422)->assertJsonPath('message', 'Instagram (anee.io: Instagram Account) needs a photo or video: it does not take a post with words only.');

        // saved again from the composer (its groupKey): the same draft, never a second one
        $this->draft(['groupKey' => $post->groupKey, 'caption' => 'Words, changed', 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertSame('Words, changed', $post->fresh()->caption);
        $this->assertSame(2, StudioPost::where('status', 'draft')->where('delete_status', 'active')->count());

        // finished and scheduled: it leaves the drafts
        $pic = $this->photo();
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), [
            'group' => true, 'caption' => 'Ready', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [$pic->id],
            'groupKey' => $post->groupKey, 'targets' => [['accountId' => $ig->id], ['accountId' => $fb->id]],
        ])->assertOk();
        $this->assertSame('scheduled', $post->fresh()->status);
        $this->assertSame(1, $this->cards()['total']);
    }

    public function test_the_drafts_page_shows_one_card_per_post_and_what_it_still_needs(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $jt = $this->brand('johntugare');
        $jtFb = $this->account('facebook', ['brandId' => $jt->id, 'externalId' => 'fb-jt', 'name' => 'John Page']);

        $ready = $this->draft(['caption' => "Harvest day!\nMore in the comments.", 'targets' => [['accountId' => $fb->id]]])->assertOk()->json('data.id');
        $this->travel(5)->minutes();
        $todo = $this->draft(['caption' => 'Needs a picture', 'custom' => true, 'targets' => [['accountId' => $ig->id]]])->assertOk()->json('data.id');
        $this->travel(5)->minutes();
        $both = $this->draft(['caption' => 'For both companies', 'targets' => [['accountId' => $fb->id], ['accountId' => $jtFb->id]]])->assertOk()->json('data');
        $this->travel(5)->minutes();
        $bare = $this->draft(['brandId' => $jt->id, 'title' => 'Just a title'])->assertOk()->json('data.id');
        // not drafts, or not mine: not listed
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['group' => true, 'caption' => 'Scheduled', 'when' => 'later',
            'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [], 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $other = $this->admin('other@example.test');
        StudioPost::create(['usersId' => $other->id, 'brandId' => $this->brand()->id, 'caption' => 'Theirs', 'status' => 'draft', 'delete_status' => 'active']);

        $this->actingAs($this->admin())->get(route('studio-drafts.index'))->assertOk()->assertSee('id="drList"', false)->assertSee('Save to drafts');
        $d = $this->cards();
        $this->assertSame(4, $d['total']);
        // last saved first; the post made for two companies is one card with both
        $this->assertSame([$bare, $both['id'], $todo, $ready], array_column($d['drafts'], 'id'));
        $two = $d['drafts'][1];
        $this->assertSame(['anee.io', $jt->name], array_column($two['brands'], 'name'));
        $this->assertCount(2, $two['ids']);
        $this->assertSame(['facebook', 'facebook'], array_column($two['places'], 'platform'));
        $this->assertSame([], $two['problems']);
        // what each still needs, in the words saving would use
        $this->assertSame(['Pick where it goes: no account is ticked.'], $d['drafts'][0]['problems']);
        $this->assertSame('Just a title', $d['drafts'][0]['title']);
        $this->assertSame(['Instagram (anee.io: Instagram Account) needs a photo or video: it does not take a post with words only.'], $d['drafts'][2]['problems']);
        $this->assertTrue($d['drafts'][2]['custom']);
        $this->assertSame(['text', "Harvest day!\nMore in the comments.", []], [$d['drafts'][3]['kind'], $d['drafts'][3]['text'], $d['drafts'][3]['problems']]);
        // by company (a card counts for each of its companies), by words, oldest first
        $this->assertEquals([$this->brand()->id => 3, $jt->id => 2], array_map('intval', $d['byBrand']));
        $this->assertSame([$bare, $both['id']], array_column($this->cards(['brand' => $jt->id])['drafts'], 'id'));
        $this->assertSame([$todo], array_column($this->cards(['q' => 'picture'])['drafts'], 'id'));
        $this->assertSame([$bare, $both['id']], array_column($this->cards(['q' => 'john tugare'])['drafts'], 'id'));
        $this->assertSame([$ready, $todo, $both['id'], $bare], array_column($this->cards(['sort' => 'oldest'])['drafts'], 'id'));
    }

    public function test_a_draft_opens_again_in_the_composer_and_can_be_deleted(): void
    {
        $fb = $this->account('facebook');
        $jt = $this->brand('johntugare');
        $jtFb = $this->account('facebook', ['brandId' => $jt->id, 'externalId' => 'fb-jt', 'name' => 'John Page']);
        $both = $this->draft(['caption' => 'For both', 'targets' => [['accountId' => $fb->id], ['accountId' => $jtFb->id]]])->assertOk()->json('data');
        $one = $this->draft(['caption' => 'Alone', 'targets' => [['accountId' => $fb->id]]])->assertOk()->json('data.id');
        $theirs = StudioPost::create(['usersId' => $this->admin('other@example.test')->id, 'brandId' => $this->brand()->id, 'caption' => 'Theirs', 'status' => 'draft', 'delete_status' => 'active']);

        // Continue: the Scheduler opens it in the composer (and New post opens an empty one)
        $res = $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['draft' => $one]))->assertOk();
        $this->assertSame([$one, false, 2], [$res->viewData('preDraft'), $res->viewData('preNew'), $res->viewData('draftsCount')]);
        $res->assertSee('id="schDraft"', false)->assertDontSee('id="schWhenDraft"', false);
        $this->assertNull($this->actingAs($this->admin())->get(route('studio-scheduler.index', ['draft' => $theirs->id]))->viewData('preDraft'));
        $this->assertTrue($this->actingAs($this->admin())->get(route('studio-scheduler.index', ['new' => 1]))->viewData('preNew'));
        // the sidebar counts them
        $this->actingAs($this->admin())->get(route('studio-drafts.index'))->assertSee('t-studio-drafts', false);

        // Delete: the post made for two companies goes as one
        $this->actingAs($this->admin())->postJson(route('studio-drafts.action'), ['action' => 'delete', 'id' => $both['ids'][1]])->assertOk()
            ->assertJsonPath('message', 'Deleted the draft (2 companies).');
        $this->assertSame(['deleted', 'deleted'], StudioPost::whereIn('id', $both['ids'])->pluck('delete_status')->all());
        $this->assertSame([$one], array_column($this->cards()['drafts'], 'id'));
        // not someone else's, not a scheduled post
        $this->actingAs($this->admin())->postJson(route('studio-drafts.action'), ['action' => 'delete', 'id' => $theirs->id])->assertStatus(404);
        StudioPost::whereKey($one)->update(['status' => 'scheduled']);
        $this->actingAs($this->admin())->postJson(route('studio-drafts.action'), ['action' => 'delete', 'id' => $one])->assertStatus(404);
        $this->assertSame('active', StudioPost::find($one)->delete_status);
        $this->actingAs($this->admin())->postJson(route('studio-drafts.action'), ['action' => 'nope', 'id' => $one])->assertStatus(422);
    }

    public function test_an_unfinished_draft_is_not_posted_now(): void
    {
        $ig = $this->account('instagram');
        $fb = $this->account('facebook');
        $todo = $this->draft(['caption' => 'No picture yet', 'targets' => [['accountId' => $ig->id]]])->assertOk()->json('data.id');
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $todo, 'action' => 'publishNow'])->assertStatus(422)
            ->assertJsonPath('message', 'This draft is not finished: Instagram (anee.io: Instagram Account) needs a photo or video: it does not take a post with words only. Open it with Edit to finish it.');
        $this->assertSame('draft', StudioPost::find($todo)->status);

        $ready = $this->draft(['caption' => 'Words for the Page', 'targets' => [['accountId' => $fb->id]]])->assertOk()->json('data.id');
        // a finished one goes (the publisher runs at once here; with no platform faked it fails there, past the draft)
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $ready, 'action' => 'publishNow'])->assertOk()->assertJsonPath('message', 'Posting now.');
        $this->assertNotSame('draft', StudioPost::find($ready)->status);
    }
}
