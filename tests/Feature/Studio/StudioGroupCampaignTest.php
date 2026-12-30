<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Models\StudioShareEngagement;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupCampaigns;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-16, the user: "create a new feature where we only target sharing a post
 * to groups (with selection to which group it is or auto select based on the data
 * of the previous posts history), so that we can focus only (as a different
 * feature) to post on these specific groups. when this feature is turned on, the
 * feature to share in groups in the regular studio should be turned off to avoid
 * conflict with FB security ... launch a campaign focusing only on active groups
 * to make them see the posts more often in these groups". StudioGroupCampaigns.
 */
class StudioGroupCampaignTest extends StudioTestCase
{
    private string $key = '';

    private int $n = 0;

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io.', 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false,
            'groupsDailyMax' => 3, 'groupsGapDays' => 7, 'groupsMinGapMinutes' => 60], $over));
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    private function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
    }

    /** A post that went live on the company's Facebook Page $minutesAgo. */
    private function livePost(int $minutesAgo = 5, ?int $brandId = null, array $options = []): StudioPostTarget
    {
        $brandId = $brandId ?? $this->brand()->id;
        $account = $this->account('facebook', ['brandId' => $brandId, 'externalId' => 'facebook-' . uniqid()]);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $brandId, 'mediaId' => $this->media('image')->id, 'caption' => 'Post ' . (++$this->n) . ': AI tips for farmers!',
            'scheduledAt' => now('Asia/Manila')->subMinutes($minutesAgo + 1), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => 'facebook', 'status' => 'published', 'options' => $options ?: null,
            'externalId' => '111_222' . $post->id, 'externalUrl' => 'https://www.facebook.com/111_222' . $post->id, 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);
    }

    private function group(array $over = [], ?int $brandId = null): StudioFbGroup
    {
        $id = (string) (990100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $brandId ?? $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'member', 'checkedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active',
        ], $over));
    }

    private function camp(array $over = []): StudioGroupCampaign
    {
        return StudioGroupCampaign::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'December push', 'status' => 'draft',
            'groupMode' => 'pick', 'groupIds' => [], 'autoCount' => 5, 'postMode' => 'newest', 'targetIds' => [], 'postDays' => 14,
            'dailyMax' => 3, 'gapDays' => 2, 'delete_status' => 'active',
        ], $over));
    }

    private function shareFor(StudioFbGroup $g, StudioPostTarget $t, array $over = []): StudioGroupShare
    {
        return StudioGroupShare::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'postUrl' => $t->externalUrl, 'text' => 'Mga ka-farmer, baka makatulong ito sa inyo.', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->subMinute(),
            'delete_status' => 'active',
        ], $over));
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.6.0'])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    /** The extension's post_metrics read of a group share. */
    private function reportRead(int $shareId, array $result)
    {
        return $this->api('POST', '/report', ['taskId' => 'pm-g' . $shareId, 'ok' => true, 'result' => $result]);
    }

    private function nextTask(): ?array
    {
        return $this->api('POST', '/next')->assertOk()->json('data.task');
    }

    /** The planned shares (writing) as "group:post", by group. */
    private function planned(): array
    {
        return StudioGroupShare::where('status', 'writing')->orderBy('groupId')->orderBy('targetId')->get()->map(fn ($x) => $x->groupId . ':' . $x->targetId)->all();
    }

    /** Every planned share goes up at its time (and its group remembers it). */
    private function shareAllPlanned(): void
    {
        foreach (StudioGroupShare::where('status', 'writing')->get() as $x) {
            $x->update(['status' => 'published', 'startedAt' => $x->dueAt, 'sharedAt' => $x->dueAt, 'publishedAt' => $x->dueAt]);
            $x->group->forceFill(['lastSharedAt' => $x->dueAt])->save();
        }
    }

    // ------------------------------------------------------------------

    public function test_starting_a_campaign_turns_the_regular_group_sharing_off_until_it_ends(): void
    {
        $s = $this->paired();
        $admin = $this->admin();
        $t = $this->livePost(5);
        [$a, $b, $c] = [$this->group(), $this->group(), $this->group()];
        $this->assertSame(3, StudioGroupShares::plan(), 'the regular group sharing plans today\'s three');
        $regular = StudioGroupShare::pluck('id')->all();

        $res = $this->actingAs($admin)->postJson(route('studio-group-campaign.save'), [
            'brandId' => $this->brand()->id, 'name' => 'Farm groups push', 'groupMode' => 'pick', 'groupIds' => [$a->id, $b->id],
            'postMode' => 'newest', 'postDays' => 14, 'dailyMax' => 3, 'gapDays' => 2, 'start' => 1,
        ])->assertOk()->assertJsonPath('data.started', true);
        $this->assertStringContainsString('The regular group sharing is off until this campaign ends (its 3 planned shares were skipped)', $res->json('message'));
        $this->assertStringContainsString('2 shares are planned for today', $res->json('message'));
        $camp = StudioGroupCampaign::sole();
        $this->assertSame('running', $camp->status);

        foreach (StudioGroupShare::whereIn('id', $regular)->get() as $x) {
            $this->assertSame(['skipped', StudioGroupCampaigns::HELD, null], [$x->status, $x->errorCode, $x->campaignId]);
            $this->assertStringContainsString('the group campaign "Farm groups push" is on', $x->lastError);
        }
        // the campaign's own: the groups it picked had the post planned before, but that was taken back, so it counts for nothing
        $mine = StudioGroupShare::where('campaignId', $camp->id)->orderBy('dueAt')->get();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $mine->pluck('groupId')->all());
        $this->assertSame(['writing', 'writing'], $mine->pluck('status')->all());

        // nothing regular while it is on; the steps go on for the campaign even with the groups switch off
        $this->assertSame(0, StudioGroupShares::plan());
        $s->update(['groupsEnabled' => false]);
        $live = StudioGroupShares::live($s->fresh());
        $this->assertSame([false, true, $camp->id, 'running', 3, 2], [$live['regular'], $live['enabled'], $live['campaignId'], $live['campaignStatus'], $live['dailyMax'], $live['gapDays']]);
        $this->api('GET', '/ping')->assertOk()->assertJsonPath('data.groupsEnabled', true)->assertJsonPath('data.groupsDailyMax', 3);
        $s->update(['groupsEnabled' => true]);

        // a regular share cannot be approved meanwhile
        $old = StudioGroupShare::find($regular[0]);
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $old->id, 'action' => 'approve', 'text' => 'Tingnan ninyo ito.'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'The group campaign "Farm groups push" is on, so the regular group sharing is off until it ends.']);

        // the FB Groups page, its data and the composer say so
        $this->actingAs($admin)->get(route('studio-groups.index'))->assertOk()->assertSee('The group campaign "Farm groups push" is running.', false)->assertSee('Open the campaign');
        $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk()->assertJsonPath('data.campaign.name', 'Farm groups push')
            ->assertJsonPath('data.today.max', 3)->assertJsonPath('data.queue.0.campaign', 'Farm groups push');
        $this->actingAs($admin)->get(route('studio-scheduler.index'))->assertOk()->assertSee('"groupsOn":false', false)->assertSee('"name":"Farm groups push"', false);

        // ended: its planned shares are taken back and the regular group sharing comes back, the held shares with it
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'end'])->assertOk()
            ->assertJsonFragment(['message' => 'Ended. The regular group sharing is back on (if it is switched on on the FB Groups page).']);
        $this->assertSame(['ended', true], [$camp->fresh()->status, $camp->fresh()->endedAt !== null]);
        foreach ($mine as $x) {
            $this->assertSame(['skipped', StudioGroupCampaigns::HELD, 'The campaign ended (you ended it).'], [$x->fresh()->status, $x->fresh()->errorCode, $x->fresh()->lastError]);
        }
        $this->assertTrue(StudioGroupShares::live($s->fresh())['regular']);
        $this->assertSame(3, StudioGroupShares::plan(), 'the regular group sharing plans the three again');
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], StudioGroupShare::where('status', 'writing')->whereNull('campaignId')->pluck('groupId')->all());
    }

    public function test_its_groups_take_turns_each_gets_each_post_once_and_the_same_group_waits_whole_days(): void
    {
        // the regular limits are lower: the campaign's hold while it runs
        $s = $this->paired(['groupsDailyMax' => 1, 'groupsGapDays' => 7]);
        $new = $this->livePost(5);
        $older = $this->livePost(60 * 24 * 3);
        $stale = $this->livePost(60 * 24 * 20);   // older than its 14 days
        [$a, $b, $c, $d] = [$this->group(), $this->group(), $this->group(), $this->group()];
        $notTicked = $this->group();
        $camp = $this->camp(['groupIds' => [$a->id, $b->id, $c->id, $d->id], 'dailyMax' => 2, 'gapDays' => 2]);
        StudioGroupCampaigns::start($camp);

        // Wednesday: two groups, a different post each
        $this->assertSame([$a->id . ':' . $new->id, $b->id . ':' . $older->id], $this->planned());
        $times = StudioGroupShare::where('status', 'writing')->orderBy('dueAt')->pluck('dueAt');
        $this->assertTrue($times[0]->gte($this->at('2026-11-25 10:00:00')) && $times[1]->lte($this->at('2026-11-25 21:00:00')), 'inside today\'s hours');
        $this->assertGreaterThanOrEqual(60, $times[0]->diffInMinutes($times[1]), 'the minutes between shares hold');
        $this->assertSame(0, StudioGroupCampaigns::run(), 'the day\'s two are planned');
        $this->assertSame(0, StudioGroupShares::plan(), 'the regular sharing is off');
        $this->shareAllPlanned();

        // Thursday: the two not shared yet
        $this->travelTo($this->at('2026-11-26 00:30:00'));
        $this->assertSame(2, StudioGroupCampaigns::run());
        $this->assertSame([$c->id . ':' . $new->id, $d->id . ':' . $older->id], $this->planned());
        $this->assertTrue(StudioGroupShare::where('status', 'writing')->get()->every(fn ($x) => $x->dueAt->gte($this->at('2026-11-26 08:00:00'))));
        $this->shareAllPlanned();

        // Friday: shared on Wednesday, a gap of 2 days: free again, each with the post it has not had
        $this->travelTo($this->at('2026-11-27 00:30:00'));
        $this->assertSame(2, StudioGroupCampaigns::run());
        $this->assertSame([$a->id . ':' . $older->id, $b->id . ':' . $new->id], $this->planned());
        $this->shareAllPlanned();

        // Saturday: the other two
        $this->travelTo($this->at('2026-11-28 00:30:00'));
        $this->assertSame(2, StudioGroupCampaigns::run());
        $this->assertSame([$c->id . ':' . $older->id, $d->id . ':' . $new->id], $this->planned());
        $this->shareAllPlanned();

        // Sunday: every group has had both posts, so they wait for a new one
        $this->travelTo($this->at('2026-11-29 00:30:00'));
        $this->assertSame(0, StudioGroupCampaigns::run());
        $detail = StudioGroupCampaigns::detail($camp->fresh());
        $this->assertSame([0, 0, 0, 0], collect($detail['groups'])->pluck('postsLeft')->all());
        $this->assertSame([4, 4], collect($detail['posts'])->pluck('shared')->all(), 'each post went to the four groups');
        $this->assertSame(8, $detail['stats']['published']);
        $this->assertSame(4, $detail['stats']['groups']);

        $this->travelTo($this->at('2026-11-29 12:00:00'));
        $fresh = $this->livePost(5);
        $this->assertSame(2, StudioGroupCampaigns::run(), 'a new Page post: the groups free today get it');
        $this->assertSame([$a->id . ':' . $fresh->id, $b->id . ':' . $fresh->id], $this->planned());

        $this->assertSame(0, StudioGroupShare::where('groupId', $notTicked->id)->count(), 'only its groups');
        $this->assertSame(0, StudioGroupShare::where('targetId', $stale->id)->count(), 'only its posts');
        $this->assertSame(0, StudioGroupShare::whereNull('campaignId')->count(), 'nothing regular all the while');
    }

    public function test_auto_picks_the_best_groups_by_their_results_and_leaves_out_those_that_cannot_take_a_share(): void
    {
        $this->paired();
        $now = now('Asia/Manila');
        $r = fn (string $standing, float $score, array $over = [], ?int $brandId = null) => $this->group(array_merge(['rankStanding' => $standing, 'rankScore' => $score, 'rankAt' => $now, 'rankStats' => ['live' => 0]], $over), $brandId);
        $low = $r('low', 9.0, ['name' => 'Low']);
        $testing = $r('testing', 4.0, ['name' => 'Testing']);
        $testingLive = $r('testing', 1.0, ['name' => 'Testing with a post up', 'rankStats' => ['live' => 1]]);
        $mixed = $r('mixed', 2.0, ['name' => 'Mixed']);
        $top2 = $r('top', 3.0, ['name' => 'Top 2']);
        $top1 = $r('top', 5.0, ['name' => 'Top 1']);
        $always = $r('low', 0.5, ['name' => 'Always', 'rankMode' => 'always']);
        $rested = $r('top', 8.0, ['name' => 'Rested', 'restedUntil' => $now->copy()->addDays(10), 'restReason' => '3 posts in a row declined']);
        $never = $r('top', 10.0, ['name' => 'Never', 'rankMode' => 'never']);
        $notJoined = $r('top', 7.0, ['name' => 'Not joined', 'membership' => 'not_member']);
        $paused = $r('top', 6.0, ['name' => 'Paused', 'status' => 'paused']);
        $r('top', 9.5, ['name' => 'Other company'], $this->brand('dragonscalegames')->id);

        $camp = $this->camp(['groupMode' => 'auto', 'autoCount' => 5]);
        $this->assertSame([$always->id, $top1->id, $top2->id, $mixed->id, $testingLive->id], StudioGroupCampaigns::chosen($camp)->pluck('id')->all(),
            'always, top by score, mixed, then being tested with a post up');
        $camp->update(['autoCount' => 7]);
        $this->assertSame([$testing->id, $low->id], StudioGroupCampaigns::chosen($camp->fresh())->slice(5)->pluck('id')->all(), 'then the rest being tested, low interaction last');

        $this->assertSame('Rested until Dec 5 (declines posts)', StudioGroupCampaigns::blocked($rested));
        $this->assertSame('Set to "Never share"', StudioGroupCampaigns::blocked($never));
        $this->assertSame('Not joined', StudioGroupCampaigns::blocked($notJoined));
        $this->assertSame('Paused on the FB Groups page', StudioGroupCampaigns::blocked($paused));
        $this->assertNull(StudioGroupCampaigns::blocked($always));

        // the turns: never shared first (best score first), the one shared longest ago next
        $top1->forceFill(['lastSharedAt' => $now->copy()->subDay()])->save();
        $mixed->forceFill(['lastSharedAt' => $now->copy()->subDays(3)])->save();
        $camp->update(['autoCount' => 5]);
        $this->assertSame([$top2->id, $testingLive->id, $always->id, $mixed->id, $top1->id], StudioGroupCampaigns::groups($camp->fresh())->pluck('id')->all());

        // a ticked group that cannot take a share is left out, with why
        $pick = $this->camp(['groupMode' => 'pick', 'groupIds' => [$notJoined->id, $low->id]]);
        $this->assertSame([$low->id], StudioGroupCampaigns::chosen($pick)->pluck('id')->all());
        $this->livePost(5);
        $rows = collect(StudioGroupCampaigns::detail($pick)['groups']);
        $this->assertSame([[$low->id, true, null], [$notJoined->id, false, 'Not joined']], $rows->map(fn ($g) => [$g['id'], $g['in'], $g['why']])->all());

        // the editor's list: the company's groups, the ones that can take a share first, in the same order
        $opts = $this->actingAs($this->admin())->getJson(route('studio-group-campaign.options', ['brandId' => $this->brand()->id]))->assertOk()->json('data.groups');
        $this->assertSame(['Always', 'Top 1', 'Top 2', 'Mixed', 'Testing with a post up', 'Testing', 'Low'], array_slice(array_column($opts, 'name'), 0, 7));
        $this->assertCount(11, $opts);
        $this->assertSame(array_fill(0, 7, null), array_slice(array_column($opts, 'blocked'), 0, 7));
        $this->assertNotContains('Other company', array_column($opts, 'name'));
    }

    public function test_picked_posts_go_in_the_order_picked_and_newest_leaves_out_no_groups_posts(): void
    {
        $this->paired();
        $p1 = $this->livePost(60 * 24 * 10);
        $p2 = $this->livePost(60 * 24 * 2);
        $p3 = $this->livePost(60 * 24 * 40);
        $none = $this->livePost(60 * 24, null, ['shareGroups' => 'none']);
        $ancient = $this->livePost(60 * 24 * 100);
        $elsewhere = $this->livePost(60, $this->brand('dragonscalegames')->id);

        $newest = $this->camp();
        $this->assertSame([$p2->id, $p1->id], StudioGroupCampaigns::posts($newest)->pluck('id')->all(), 'the last 14 days, newest first, not "No groups"');
        $newest->update(['postDays' => 60]);
        $this->assertSame([$p2->id, $p1->id, $p3->id], StudioGroupCampaigns::posts($newest->fresh())->pluck('id')->all());

        $picked = $this->camp(['postMode' => 'pick', 'targetIds' => [$p3->id, $none->id, $elsewhere->id, $p1->id]]);
        $this->assertSame([$p3->id, $none->id, $p1->id], StudioGroupCampaigns::posts($picked)->pluck('id')->all(), 'in the order picked; a post picked here is the admin\'s say');

        $pickable = StudioGroupCampaigns::pickable($this->admin()->id, $this->brand()->id)->pluck('id')->all();
        $this->assertSame([$none->id, $p2->id, $p1->id, $p3->id], $pickable, 'the company\'s posts of the last 90 days');
        $this->assertNotContains($ancient->id, $pickable);

        $g = $this->group();
        $picked->update(['groupIds' => [$g->id]]);
        StudioGroupCampaigns::start($picked->fresh());
        $this->assertSame([$g->id . ':' . $p3->id], $this->planned(), 'the first picked goes first');
    }

    public function test_the_extension_shares_only_the_campaigns_shares_at_its_pace_and_pausing_takes_them_back(): void
    {
        $this->paired(['groupsDailyMax' => 1, 'groupsGapDays' => 7, 'groupsMinGapMinutes' => 60]);
        $t = $this->livePost(30);
        [$ga, $gb, $gc, $gd] = [$this->group(), $this->group(), $this->group(), $this->group()];
        $camp = $this->camp(['status' => 'running', 'startedAt' => now('Asia/Manila'), 'groupIds' => [$ga->id, $gc->id, $gd->id], 'dailyMax' => 2, 'gapDays' => 2]);
        $regular = $this->shareFor($gb, $t, ['dueAt' => now('Asia/Manila')->subMinutes(3)]);
        $first = $this->shareFor($ga, $t, ['campaignId' => $camp->id, 'dueAt' => now('Asia/Manila')->subMinutes(2)]);

        $this->assertSame('gs-' . $first->id, $this->nextTask()['id'], 'the regular share is held, the campaign\'s goes');
        $regular->refresh();
        $this->assertSame(['skipped', StudioGroupCampaigns::HELD], [$regular->status, $regular->errorCode]);
        $this->api('POST', '/report', ['taskId' => 'gs-' . $first->id, 'ok' => true, 'result' => ['posted' => true, 'pending' => false, 'permalink' => 'https://www.facebook.com/groups/' . $ga->fbGroupId . '/posts/1/']])->assertOk();

        // the campaign's two a day, not the regular one
        $second = $this->shareFor($gc, $t, ['campaignId' => $camp->id, 'dueAt' => now('Asia/Manila')]);
        $this->travel(61)->minutes();
        $this->assertSame('gs-' . $second->id, $this->nextTask()['id']);
        $this->api('POST', '/report', ['taskId' => 'gs-' . $second->id, 'ok' => true, 'result' => ['posted' => true, 'pending' => false, 'permalink' => 'https://www.facebook.com/groups/' . $gc->fbGroupId . '/posts/2/']])->assertOk();
        $third = $this->shareFor($gd, $t, ['campaignId' => $camp->id, 'dueAt' => now('Asia/Manila')]);
        $this->travel(61)->minutes();
        $this->assertNull($this->nextTask(), 'two today');
        $this->assertTrue($third->fresh()->dueAt->gte($this->at('2026-11-26 08:00:00')), 'moved to tomorrow');

        // paused: its planned share is taken back, nothing goes, the regular sharing stays off
        $this->actingAs($this->admin())->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'pause'])->assertOk()
            ->assertJsonFragment(['message' => 'Paused: its 1 planned share was taken back. The regular group sharing stays off until the campaign ends.']);
        $this->assertSame(['skipped', StudioGroupCampaigns::HELD], [$third->fresh()->status, $third->fresh()->errorCode]);
        $this->assertSame(0, StudioGroupShares::plan());
        $this->assertSame(0, StudioGroupCampaigns::run(), 'a paused campaign plans nothing');
        $this->actingAs($this->admin())->postJson(route('studio-groups.share'), ['id' => $third->id, 'action' => 'approve'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Its campaign "December push" is paused, so it does not go.']);

        // resumed the next day: the group whose share was taken back gets the post again; the two shared Wednesday wait for Friday
        $this->travelTo($this->at('2026-11-26 00:30:00'));
        $this->actingAs($this->admin())->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'resume'])->assertOk()
            ->assertJsonPath('data.id', $camp->id);
        $this->assertSame('running', $camp->fresh()->status);
        $this->assertSame([$gd->id . ':' . $t->id], $this->planned());
        $this->assertSame($camp->id, StudioGroupShare::where('status', 'writing')->sole()->campaignId);
    }

    public function test_a_campaign_ends_on_its_end_day_and_editing_it_takes_back_what_no_longer_fits(): void
    {
        $s = $this->paired();
        $t = $this->livePost(5);
        [$a, $b] = [$this->group(), $this->group()];
        $camp = $this->camp(['groupIds' => [$a->id, $b->id], 'endsAt' => $this->at('2026-11-26')->endOfDay()]);
        StudioGroupCampaigns::start($camp);
        $this->assertCount(2, $this->planned());

        // edited while running: a group taken out loses its planned share
        $res = $this->actingAs($this->admin())->postJson(route('studio-group-campaign.save'), [
            'id' => $camp->id, 'brandId' => $this->brand()->id, 'name' => 'December push', 'groupMode' => 'pick', 'groupIds' => [$a->id],
            'postMode' => 'newest', 'postDays' => 14, 'dailyMax' => 3, 'gapDays' => 2, 'endsOn' => '2026-11-26',
        ])->assertOk();
        $this->assertSame('Saved. The next shares follow these choices (1 planned share no longer fits and was taken back).', $res->json('message'));
        $this->assertSame([$a->id . ':' . $t->id], $this->planned());
        $this->assertSame([StudioGroupCampaigns::HELD, 'Taken back: no longer in the campaign after your changes.'],
            [StudioGroupShare::where('groupId', $b->id)->sole()->errorCode, StudioGroupShare::where('groupId', $b->id)->sole()->lastError]);

        // still on through its end day, ended right after
        $this->travelTo($this->at('2026-11-26 23:59:00'));
        $this->assertSame(0, StudioGroupCampaigns::endDue());
        $this->travelTo($this->at('2026-11-27 00:01:00'));
        StudioGroupCampaigns::run();
        $camp->refresh();
        $this->assertSame('ended', $camp->status);
        $this->assertSame(['skipped', 'The campaign ended (it reached its end day).'], [StudioGroupShare::where('groupId', $a->id)->sole()->status, StudioGroupShare::where('groupId', $a->id)->sole()->lastError]);
        $this->assertNull(StudioGroupCampaigns::on($this->admin()->id));
        $this->assertTrue(StudioGroupShares::live($s->fresh())['regular']);
        $this->assertSame(2, StudioGroupShares::plan(), 'the regular group sharing is back');
    }

    public function test_the_campaign_page_checks_what_it_is_given_and_campaigns_belong_to_their_admin(): void
    {
        $this->paired();
        $admin = $this->admin();
        $other = $this->admin('other@example.test');
        $anee = $this->brand()->id;
        $dsg = $this->brand('dragonscalegames')->id;
        $g1 = $this->group(['name' => 'Palay Growers PH']);
        $g2 = $this->group();
        $othersGroup = $this->group(['usersId' => $other->id]);
        $dsgPost = $this->livePost(60, $dsg);
        $post = $this->livePost(60);

        $this->actingAs($admin)->get(route('studio-group-campaign.index'))->assertOk()
            ->assertSee('Group campaign')->assertSee('the regular group sharing on the FB Groups page is', false)->assertSee('Keep it low.')
            ->assertSee('studio-group-campaign.js')->assertSee('anee.io')->assertSee('Save &amp; start', false);

        $base = ['brandId' => $anee, 'name' => 'Rice season', 'groupMode' => 'pick', 'groupIds' => [$g1->id, $g2->id], 'autoCount' => 5,
            'postMode' => 'newest', 'postDays' => 14, 'dailyMax' => 3, 'gapDays' => 2, 'endsOn' => null, 'brief' => 'Mention the rice season tips.'];
        $save = fn ($as, array $over = []) => $this->actingAs($as)->postJson(route('studio-group-campaign.save'), array_merge($base, $over));
        $msg = fn ($res) => $res->assertStatus(422)->json('message');
        $this->assertSame('Give the campaign a name, like "December sale".', $msg($save($admin, ['name' => ''])));
        $this->assertSame('Tick at least one of anee.io\'s groups, or let the results pick them.', $msg($save($admin, ['groupIds' => []])));
        $this->assertSame('Tick at least one of anee.io\'s groups, or let the results pick them.', $msg($save($admin, ['groupIds' => [$othersGroup->id]])));
        $this->assertSame('10 group shares a day is the most (3 to 5 is safer).', $msg($save($admin, ['dailyMax' => 11])));
        $this->assertSame('Wait at least a day before the same group again.', $msg($save($admin, ['gapDays' => 0])));
        $this->assertSame('That end day has passed. Pick today or a later day, or leave it empty.', $msg($save($admin, ['endsOn' => '2026-11-24'])));
        $this->assertSame('Pick at least one of anee.io\'s Facebook Page posts, or share the newest ones.', $msg($save($admin, ['postMode' => 'pick', 'targetIds' => [$dsgPost->id]])));
        $this->assertSame('Pick the company this campaign is for.', $msg($save($admin, ['brandId' => 99999])));
        $this->assertSame(0, StudioGroupCampaign::count());

        $res = $save($admin, ['groupIds' => [$g2->id, $othersGroup->id, $g1->id], 'endsOn' => '2026-11-25'])->assertOk()
            ->assertJsonFragment(['message' => 'Saved as a draft. Press "Start" when you are ready.']);
        $camp = StudioGroupCampaign::findOrFail($res->json('data.id'));
        $this->assertSame(['draft', [$g2->id, $g1->id], 'Mention the rice season tips.', '2026-11-25 23:59:59'],
            [$camp->status, $camp->groupIds, $camp->brief, $camp->endsAt->format('Y-m-d H:i:s')], 'only the admin\'s own groups, in the order ticked');
        $this->assertSame(0, StudioGroupShare::count(), 'a draft plans nothing');

        $data = $this->actingAs($admin)->getJson(route('studio-group-campaign.data'))->assertOk();
        $data->assertJsonPath('data.campaigns.0.name', 'Rice season')->assertJsonPath('data.current.id', $camp->id)
            ->assertJsonPath('data.current.statusLabel', 'Draft')->assertJsonPath('data.current.posts.0.id', $post->id)
            ->assertJsonPath('data.agent.paired', true)->assertJsonPath('data.settings.regularOn', true);
        $this->assertSame(['Palay Growers PH', true], [collect($data->json('data.current.groups'))->firstWhere('id', $g1->id)['name'], $data->json('data.current.groups.0.in')]);
        $opts = $this->actingAs($admin)->getJson(route('studio-group-campaign.options', ['brandId' => $anee]))->assertOk();
        $this->assertEqualsCanonicalizing([$g1->id, $g2->id], array_column($opts->json('data.groups'), 'id'));
        $this->assertSame([$post->id], array_column($opts->json('data.posts'), 'id'));

        // someone else's campaign is not found
        $this->actingAs($other)->getJson(route('studio-group-campaign.data'))->assertOk()->assertJsonCount(0, 'data.campaigns')->assertJsonPath('data.current', null);
        $this->actingAs($other)->getJson(route('studio-group-campaign.data', ['id' => $camp->id]))->assertOk()->assertJsonPath('data.current', null);
        $this->actingAs($other)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'start'])->assertStatus(404);
        $save($other, ['id' => $camp->id, 'groupIds' => [$othersGroup->id]])->assertStatus(404);
        $this->assertSame('draft', $camp->fresh()->status);

        // started; one at a time
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'start'])->assertOk();
        $this->assertSame('running', $camp->fresh()->status);
        $res = $save($admin, ['name' => 'Second', 'start' => 1])->assertOk()->assertJsonPath('data.started', false);
        $this->assertSame('Saved, but it did not start: "Rice season" is running. One campaign at a time: end it first.', $res->json('message'));
        $second = StudioGroupCampaign::findOrFail($res->json('data.id'));
        $this->assertSame('draft', $second->status);
        $this->assertSame('"Rice season" is running. One campaign at a time: end it first.', $msg($this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $second->id, 'action' => 'start'])));

        // what cannot be done while it is on, or once it ended
        $this->assertSame('End the campaign before removing it.', $msg($this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'delete'])));
        $this->assertSame('The company cannot change once the campaign has started. Copy it, or make a new one.', $msg($save($admin, ['id' => $camp->id, 'brandId' => $dsg, 'groupMode' => 'auto', 'groupIds' => []])));
        $this->assertSame('Only a running campaign can be paused.', $msg($this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $second->id, 'action' => 'pause'])));
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'end'])->assertOk();
        $this->assertSame('An ended campaign cannot be changed. Copy it to run it again.', $msg($save($admin, ['id' => $camp->id])));
        $this->assertSame('An ended campaign cannot start again. Copy it to run it again.', $msg($this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'start'])));
        $this->assertSame('Unknown action.', $msg($this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'fly'])));

        // copied to run again; removed
        $copy = $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'copy'])->assertOk()->json('data.id');
        $copy = StudioGroupCampaign::findOrFail($copy);
        $this->assertSame(['Rice season (again)', 'draft', [$g2->id, $g1->id], 'Mention the rice season tips.', null], [$copy->name, $copy->status, $copy->groupIds, $copy->brief, $copy->endsAt]);
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'delete'])->assertOk();
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $second->id, 'action' => 'delete'])->assertOk()->assertJsonFragment(['message' => 'Draft removed.']);
        $this->assertSame(['deleted', 'deleted'], [$camp->fresh()->delete_status, $second->fresh()->delete_status]);
        $this->actingAs($admin)->getJson(route('studio-group-campaign.data'))->assertOk()->assertJsonCount(1, 'data.campaigns')->assertJsonPath('data.current.id', $copy->id);
    }

    public function test_the_campaigns_note_goes_into_the_ai_words_for_its_shares_only(): void
    {
        $this->paired();
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['type' => 'text', 'text' => 'Sino dito nagtatanim ng palay ngayong Disyembre?']], 'stop_reason' => 'end_turn'])
            ->push(['content' => [['type' => 'text', 'text' => 'Mga ka-farmer, baka makatulong ito.']], 'stop_reason' => 'end_turn'])]);
        $t = $this->livePost(5);
        $camp = $this->camp(['status' => 'running', 'brief' => 'Mention the December sale and the free delivery.']);
        $mine = $this->shareFor($this->group(), $t, ['status' => 'writing', 'text' => null, 'campaignId' => $camp->id, 'dueAt' => now('Asia/Manila')->addHour()]);
        $regular = $this->shareFor($this->group(), $t, ['status' => 'writing', 'text' => null, 'dueAt' => now('Asia/Manila')->addHours(2)]);

        $this->assertSame(2, StudioGroupShares::writeCaptions());
        $sent = [];
        Http::assertSent(function (Request $r) use (&$sent) {
            $sent[] = json_encode($r->data());

            return true;
        });
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Mention the December sale and the free delivery.', $sent[0]);
        $this->assertStringNotContainsString('December sale', $sent[1]);
        $this->assertSame('Sino dito nagtatanim ng palay ngayong Disyembre?', $mine->fresh()->text);
        $this->assertSame('Mga ka-farmer, baka makatulong ito.', $regular->fresh()->text);
    }

    /**
     * 2026-12-23, the user: "in the group campaign, it says 2 interactions, results are not shown
     * in a report graph manner, and details are not shown like it says 2 comments but no way to
     * see those comments (of course we need to see those as well) and so on".
     */
    public function test_its_results_show_the_comments_and_people_behind_each_number_and_can_be_read_again(): void
    {
        $this->paired(['metricsDays' => '1,3,7']);
        $admin = $this->admin();
        $g1 = $this->group(['name' => 'Palay Growers PH']);
        $g2 = $this->group(['name' => 'Mais Farmers']);
        $t1 = $this->livePost(3000);
        $t2 = $this->livePost(2900);
        $camp = $this->camp(['status' => 'running', 'groupIds' => [$g1->id, $g2->id], 'startedAt' => $this->at('2026-11-24 08:00:00')]);
        $at = $this->at('2026-11-24 09:00:00');
        $a = $this->shareFor($g1, $t1, ['campaignId' => $camp->id, 'status' => 'published', 'sharedAt' => $at, 'publishedAt' => $at,
            'permalink' => 'https://www.facebook.com/groups/' . $g1->fbGroupId . '/posts/700/', 'nextMetricsAt' => $at->copy()->addDay()]);
        $b = $this->shareFor($g2, $t2, ['campaignId' => $camp->id, 'status' => 'published', 'sharedAt' => $at->copy()->addHour(), 'publishedAt' => $at->copy()->addHour(),
            'permalink' => 'https://www.facebook.com/groups/' . $g2->fbGroupId . '/posts/800/', 'metricsReads' => 1, 'nextMetricsAt' => $at->copy()->addDays(3)->addHour(),
            'metrics' => ['reactions' => 2, 'comments' => 1, 'shares' => 0, 'views' => null, 'readAt' => '2026-11-25 09:30:00',
                'day' => ['1' => ['reactions' => 2, 'comments' => 1, 'shares' => 0, 'views' => null, 'at' => '2026-11-25 09:30:00']]]]);
        $waiting = $this->shareFor($g2, $t1, ['campaignId' => $camp->id, 'status' => 'pending', 'sharedAt' => $this->at('2026-11-25 08:00:00')]);
        // the regular group sharing's share is not the campaign's
        $this->shareFor($g1, $t2, ['status' => 'published', 'sharedAt' => $at, 'publishedAt' => $at, 'permalink' => 'https://www.facebook.com/groups/1/posts/900/',
            'metrics' => ['reactions' => 50, 'comments' => 9, 'shares' => 4, 'readAt' => '2026-11-25 09:00:00']]);

        // the extension (1.11.0) reads the numbers with the comments, the kinds of reactions and who reacted / shared
        $res = $this->reportRead($a->id, ['reactions' => 3, 'comments' => 2, 'shares' => 1, 'views' => null,
            'reactionKinds' => ['like' => 2, 'love' => 1, 'fly' => 9],
            'commentList' => [
                ['id' => '1234567', 'name' => 'Juan Dela Cruz', 'key' => '100001234', 'url' => 'https://www.facebook.com/profile.php?id=100001234&__tn__=R',
                    'text' => "Saan po ito mabibili?\nSalamat!", 'when' => '5h', 'link' => 'https://www.facebook.com/groups/1/posts/700/?comment_id=1234567&__cft__[0]=abc',
                    'reply' => false, 'media' => false, 'likes' => 1],
                ['id' => null, 'name' => 'Maria', 'key' => 'maria.santos', 'url' => 'javascript:alert(1)', 'text' => '', 'media' => true, 'reply' => true, 'when' => '2h'],
                ['name' => '', 'text' => 'No name: left out.'],
            ],
            'reactorList' => [['key' => '100001234', 'url' => 'https://www.facebook.com/profile.php?id=100001234', 'name' => 'Juan Dela Cruz'],
                ['key' => 'maria.santos', 'url' => 'https://evil.example/x', 'name' => 'Maria Santos']],
            'sharerList' => [['key' => 'pedro.p', 'url' => 'https://www.facebook.com/pedro.p', 'name' => 'Pedro Penduko']],
        ])->assertOk();
        $this->assertStringContainsString('2 comments and 3 people kept.', $res->json('data.message'));
        $rows = StudioShareEngagement::where('shareType', 'group')->where('shareId', $a->id)->orderBy('id')->get();
        $this->assertSame(['comment', 'comment', 'reaction', 'reaction', 'share'], $rows->pluck('kind')->all());
        $this->assertSame(['c1234567', "Saan po ito mabibili?\nSalamat!", 'https://www.facebook.com/profile.php?id=100001234',
            'https://www.facebook.com/groups/1/posts/700/?comment_id=1234567', '5h', 1, false],
            [$rows[0]->itemKey, $rows[0]->text, $rows[0]->profileUrl, $rows[0]->url, $rows[0]->whenText, $rows[0]->likes, $rows[0]->isReply]);
        $this->assertSame([true, true, null, 'https://www.facebook.com/maria.santos'], [$rows[1]->isReply, $rows[1]->hasMedia, $rows[1]->text, $rows[1]->profileUrl],
            'only facebook.com links are kept; else the address from the person\'s key');
        $this->assertSame('https://www.facebook.com/maria.santos', $rows[3]->profileUrl);
        $a->refresh();
        $this->assertSame([['like' => 2, 'love' => 1], 1, [1]], [$a->metrics['kinds'], $a->metricsReads, array_keys($a->metrics['day'])]);
        $this->assertArrayHasKey('detailsAt', $a->metrics);

        // "Read again" for the whole campaign: its two shares in the groups, not the one waiting for the admins
        $this->actingAs($admin)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'read'])->assertOk()
            ->assertJsonPath('data.asked', 2)->assertJsonFragment(['message' => '2 shares are read again: the numbers, the comments and who reacted. The extension reads up to 12 a day inside your sharing hours, a few minutes apart.']);
        $a->refresh();
        $this->assertArrayHasKey('asked', $a->metrics);
        $this->assertSame(now('Asia/Manila')->format('Y-m-d H:i'), $a->nextMetricsAt->format('Y-m-d H:i'));
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $waiting->id, 'action' => 'read'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Only a share that is in the group, with its link or words enough to find it by, can be read.']);

        // the extra read updates the numbers and the comments (a comment read again is the same one); the day's readings and the next read stay
        $this->travel(10)->minutes();
        $this->reportRead($a->id, ['reactions' => 4, 'comments' => 3, 'shares' => 1, 'views' => null, 'commentList' => [
            ['id' => '1234567', 'name' => 'Juan Dela Cruz', 'key' => '100001234', 'text' => 'Saan po ito mabibili? Salamat po!', 'when' => '5h'],
            ['id' => '7654321', 'name' => 'Ana Reyes', 'key' => 'ana.reyes', 'text' => 'Meron po ba sa Nueva Ecija?', 'when' => '1m'],
        ]])->assertOk();
        $a->refresh();
        $this->assertSame([4, 3, 1, 1, [1]], [$a->metrics['reactions'], $a->metrics['comments'], $a->metrics['shares'], $a->metricsReads, array_keys($a->metrics['day'])]);
        $this->assertArrayNotHasKey('asked', $a->metrics);
        $this->assertSame($at->copy()->addDays(3)->format('Y-m-d H:i'), $a->nextMetricsAt->format('Y-m-d H:i'), 'day 3 is still read on day 3');
        $comments = StudioShareEngagement::where('shareId', $a->id)->where('kind', 'comment')->orderBy('id')->get();
        $this->assertSame(['Juan Dela Cruz', 'Maria', 'Ana Reyes'], $comments->pluck('name')->all());
        $this->assertSame('Saan po ito mabibili? Salamat po!', $comments[0]->text);

        // the report: totals, each day, by group, by post (the regular share left out)
        $data = $this->actingAs($admin)->getJson(route('studio-group-campaign.data', ['id' => $camp->id]))->assertOk();
        $r = $data->json('data.current.report');
        $t = $r['totals'];
        $this->assertSame([3, 2, 2, 6, 4, 1, 3, 2, 1, 1, 2, 1], [$t['shared'], $t['published'], $t['measured'], $t['reactions'], $t['comments'], $t['reshares'],
            $t['keptComments'], $t['keptReactors'], $t['keptSharers'], $t['notRead'], $t['canRead'], $t['asked']]);
        $this->assertSame(['like' => 2, 'love' => 1], $r['kinds']);
        $this->assertSame([['2026-11-24', 2, 0, 0], ['2026-11-25', 1, 6, 4]], array_map(fn ($d) => [$d['date'], $d['shared'], $d['reactions'], $d['comments']], $r['days']));
        $this->assertSame([[$g1->id, 4, 3, 1, 1], [$g2->id, 2, 1, 0, 2]], array_map(fn ($g) => [$g['id'], $g['reactions'], $g['comments'], $g['reshares'], $g['shared']], $r['groups']));
        $this->assertSame([[$t1->id, 8], [$t2->id, 3]], array_map(fn ($p) => [$p['id'], $p['reactions'] + $p['comments'] + $p['reshares']], $r['posts']));
        $this->assertSame('1.11.1', $r['agent']);
        $queue = collect($data->json('data.current.queue'));
        $this->assertSame([true, false, true], [$queue->firstWhere('id', $a->id)['canRead'], $queue->firstWhere('id', $a->id)['readAsked'], $queue->firstWhere('id', $b->id)['readAsked']]);

        // what is behind a number: the comments of the whole campaign (most first), who reacted in one group
        $who = $this->actingAs($admin)->getJson(route('studio-group-campaign.details', ['id' => $camp->id, 'what' => 'comments']))->assertOk();
        $who->assertJsonPath('data.scope', 'The whole campaign');
        $this->assertSame([$a->id, $b->id], array_column($who->json('data.shares'), 'id'));
        $this->assertSame(['Juan Dela Cruz', 'Maria', 'Ana Reyes'], array_column($who->json('data.shares.0.commentList'), 'name'));
        $this->assertSame([1, [], false], [$who->json('data.shares.1.comments'), $who->json('data.shares.1.commentList'), $who->json('data.shares.1.detailsRead')]);
        $this->assertSame(1, $who->json('data.waiting'));
        $one = $this->actingAs($admin)->getJson(route('studio-group-campaign.details', ['id' => $camp->id, 'what' => 'reactions', 'groupId' => $g1->id]))->assertOk();
        $one->assertJsonPath('data.scope', 'In Palay Growers PH');
        $this->assertCount(1, $one->json('data.shares'));
        $this->assertSame(['Juan Dela Cruz', 'Maria Santos'], array_column($one->json('data.shares.0.reactors'), 'name'));
        $this->assertSame([], $one->json('data.shares.0.commentList'), 'only what was asked');
        $share = $this->actingAs($admin)->getJson(route('studio-group-campaign.details', ['id' => $camp->id, 'what' => 'interactions', 'shareId' => $a->id]))->assertOk();
        $this->assertSame([[$a->id], ['Pedro Penduko']], [array_column($share->json('data.shares'), 'id'), array_column($share->json('data.shares.0.sharers'), 'name')]);

        // the admin's own only; unknown numbers refused
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson(route('studio-group-campaign.details', ['id' => $camp->id, 'what' => 'comments']))->assertStatus(404);
        $this->actingAs($other)->postJson(route('studio-group-campaign.action'), ['id' => $camp->id, 'action' => 'read'])->assertStatus(404);
        $this->actingAs($admin)->getJson(route('studio-group-campaign.details', ['id' => $camp->id, 'what' => 'everything']))->assertStatus(422);

        // the page has the charts and the details' window
        $this->actingAs($admin)->get(route('studio-group-campaign.index'))->assertOk()
            ->assertSee('studio-group-campaign-report.js')->assertSee('axis-charts.js')->assertSee('id="gcWho"', false);
    }
}
