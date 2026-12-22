<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Models\StudioShareEngagement;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioProfileShares;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-04: "a module to add the Facebook Groups each company targets ...
 * the extension shares the company Page's latest posts into these groups,
 * randomly, one group at a time through the day ... regularly read the numbers
 * of these posts". DS AXIS plans the group shares and writes the words; the
 * "DS AXIS Facebook Sharer" extension asks for one step at a time
 * (/api/studio-share/v1/next) and reports back.
 */
class StudioGroupSharesTest extends StudioTestCase
{
    private string $key = '';

    private int $n = 0;

    private string $version = '1.1.0';

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io. I write in Taglish.', 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false], $over));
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
    private function livePost(int $minutesAgo = 5, ?int $brandId = null): StudioPostTarget
    {
        $brandId = $brandId ?? $this->brand()->id;
        $account = $this->account('facebook', ['brandId' => $brandId, 'externalId' => 'facebook-' . uniqid()]);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $brandId, 'mediaId' => $this->media('image')->id, 'caption' => 'New: AI tips for farmers every Monday!',
            'scheduledAt' => now('Asia/Manila')->subMinutes($minutesAgo + 1), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => 'facebook', 'status' => 'published',
            'externalId' => '111_222' . $post->id, 'externalUrl' => 'https://www.facebook.com/111_222' . $post->id, 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);
    }

    private function group(string $membership = 'member', array $over = []): StudioFbGroup
    {
        $id = (string) (700100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => $membership, 'checkedAt' => $membership === 'unknown' ? null : now('Asia/Manila')->subDay(),
            'delete_status' => 'active',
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

    private function claude(string ...$texts): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function nextTask(): ?array
    {
        return $this->api('POST', '/next')->assertOk()->json('data.task');
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    // ------------------------------------------------------------------

    public function test_the_planner_keeps_to_the_daily_limit_the_gaps_membership_and_the_hours(): void
    {
        $this->paired(['groupsDailyMax' => 3, 'groupsMinGapMinutes' => 60, 'groupsGapDays' => 7]);
        $new = $this->livePost(5);
        $older = $this->livePost(60 * 48);
        $stale = $this->livePost(60 * 24 * 10);                       // older than 7 days: not shared to groups
        $this->livePost(5, $this->brand('dragonscalegames')->id);     // a company with no groups
        $members = [$this->group(), $this->group(), $this->group(), $this->group()];
        $notMember = $this->group('not_member');
        $unknown = $this->group('unknown');
        $paused = $this->group('member', ['status' => 'paused']);
        $recent = $this->group();
        $this->shareFor($recent, $older, ['status' => 'published', 'dueAt' => now('Asia/Manila')->subDays(3), 'startedAt' => now('Asia/Manila')->subDays(3), 'sharedAt' => now('Asia/Manila')->subDays(3)]);
        // a profile share at 2 PM: group shares keep 60 minutes away from it
        $profileDue = $this->at('2026-11-25 14:00:00');
        StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $new->postId, 'targetId' => $new->id, 'brandId' => $this->brand()->id,
            'postUrl' => $new->externalUrl, 'caption' => 'Proud of this.', 'status' => 'ready', 'dueAt' => $profileDue, 'delete_status' => 'active']);

        $this->assertSame(3, StudioGroupShares::plan());
        $planned = StudioGroupShare::where('status', 'writing')->orderBy('dueAt')->get();
        $this->assertCount(3, $planned);
        $times = [];
        foreach ($planned as $p) {
            $this->assertContains($p->groupId, collect($members)->pluck('id')->all());
            $this->assertContains($p->targetId, [$new->id, $older->id]);
            $this->assertNotSame($stale->id, $p->targetId);
            $this->assertTrue($p->dueAt->gte($this->at('2026-11-25 10:05:00')) && $p->dueAt->lte($this->at('2026-11-25 20:55:00')), 'a random time in the rest of today\'s hours');
            $this->assertGreaterThanOrEqual(60, abs($p->dueAt->diffInMinutes($profileDue, false)), 'an hour from the profile share');
            $times[] = $p->dueAt;
        }
        for ($i = 1; $i < count($times); $i++) {
            $this->assertGreaterThanOrEqual(60, $times[$i - 1]->diffInMinutes($times[$i]), 'an hour between group shares');
        }
        $this->assertSame(2, $planned->pluck('targetId')->unique()->count(), 'the posts are varied across the groups');
        $this->assertSame(0, StudioGroupShare::whereIn('groupId', [$notMember->id, $unknown->id, $paused->id])->count(), 'only joined, active groups');
        $this->assertSame(1, StudioGroupShare::where('groupId', $recent->id)->count(), 'a group shared 3 days ago waits for 7');

        $this->assertSame(0, StudioGroupShares::plan(), 'the day\'s three are planned');

        foreach ($planned as $p) {
            $p->update(['status' => 'published', 'startedAt' => $p->dueAt, 'sharedAt' => $p->dueAt]);
        }
        $this->travelTo($this->at('2026-11-25 21:30:00'));
        $this->assertSame(0, StudioGroupShares::plan(), 'nothing after the hours');

        $this->travelTo($this->at('2026-11-26 00:30:00'));
        $this->assertSame(1, StudioGroupShares::plan(), 'the next day only the group not shared to this week');
        $next = StudioGroupShare::where('status', 'writing')->sole();
        $left = collect($members)->pluck('id')->diff($planned->pluck('groupId'))->values()->all();
        $this->assertSame($left, [$next->groupId]);
        $this->assertTrue($next->dueAt->gte($this->at('2026-11-26 08:00:00')) && $next->dueAt->lte($this->at('2026-11-26 21:00:00')));
    }

    public function test_studio_run_plans_the_group_shares_and_writes_their_words(): void
    {
        $this->paired(['enabled' => false]); // profile sharing off: groups go on their own
        $this->claude('Sino dito nagtatanim ng palay? Baka makatulong ito.');
        $this->livePost(5);
        $g = $this->group();

        $this->artisan('studio:run')->assertSuccessful();

        $share = StudioGroupShare::sole();
        // group shares go out without asking by default (2026-12-08)
        $this->assertSame([$g->id, 'ready', 'Sino dito nagtatanim ng palay? Baka makatulong ito.'], [$share->groupId, $share->status, $share->text]);
    }

    public function test_the_ai_writes_words_for_each_group_never_the_same_twice_and_they_wait_for_review(): void
    {
        $this->paired(['groupsReviewFirst' => true]); // the admin chose to approve the words first
        $this->claude(
            'Mga ka-farmer, libreng AI tips every Monday! #farming https://example.com/x',
            'Mga ka-farmer, libreng AI tips every Monday!',
            'Sino dito nagtatanim ng palay? Baka makatulong ito.'
        );
        $t = $this->livePost(5);
        $a = $this->group('member', ['name' => 'Pinoy Rice Farmers', 'notes' => 'Farming tips only. No selling.']);
        $b = $this->group();
        $sa = $this->shareFor($a, $t, ['status' => 'writing', 'text' => null, 'dueAt' => now('Asia/Manila')->addHour()]);
        $sb = $this->shareFor($b, $t, ['status' => 'writing', 'text' => null, 'dueAt' => now('Asia/Manila')->addHours(2)]);

        StudioGroupShares::writeCaptions();
        $sa->refresh();
        $sb->refresh();
        $this->assertSame(['review', 'Mga ka-farmer, libreng AI tips every Monday!'], [$sa->status, $sa->text], 'no hashtags, no links');
        $this->assertSame(['writing', 1], [$sb->status, $sb->aiAttempts], 'the same words twice are not used');
        $this->assertStringContainsString('already used', $sb->lastError);

        StudioGroupShares::writeCaptions();
        $this->assertSame(['review', 'Sino dito nagtatanim ng palay? Baka makatulong ito.'], [$sb->fresh()->status, $sb->fresh()->text]);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];

            return str_contains($system, 'Facebook GROUP') && str_contains($system, '"Pinoy Rice Farmers"') && str_contains($system, 'Farming tips only. No selling.')
                && str_contains($system, 'No hashtags') && str_contains($system, 'I am Ana, founder of anee.io')
                && str_contains((string) $r['messages'][0]['content'], "The Page's caption:\nNew: AI tips for farmers every Monday!");
        });
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], "start differently, never repeat):\n- Mga ka-farmer, libreng AI tips every Monday!"));
    }

    public function test_without_review_the_words_are_ready_and_three_ai_failures_hand_over_to_the_admin(): void
    {
        $this->paired(['groupsReviewFirst' => false]);
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $busy = ['error' => ['message' => 'overloaded']];
        $ok = fn (string $t) => ['content' => [['type' => 'text', 'text' => $t]], 'stop_reason' => 'end_turn'];
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($ok('Ready words for the group.'))->push($busy, 529)->push($busy, 529)->push($busy, 529)->push($ok('Fresh words from the AI.'))]);
        $t = $this->livePost(5);
        $sa = $this->shareFor($this->group(), $t, ['status' => 'writing', 'text' => null, 'dueAt' => now('Asia/Manila')->addHour()]);
        $sb = $this->shareFor($this->group(), $t, ['status' => 'writing', 'text' => null, 'dueAt' => now('Asia/Manila')->addHours(2)]);

        StudioGroupShares::writeCaptions();
        StudioGroupShares::writeCaptions();
        StudioGroupShares::writeCaptions();
        $this->assertSame(['ready', 'Ready words for the group.'], [$sa->fresh()->status, $sa->fresh()->text]);
        $sb->refresh();
        $this->assertSame('review', $sb->status, 'after three tries it waits for the admin');
        $this->assertStringContainsString('Write them here, then approve', $sb->lastError);
        $this->actingAs($this->admin())->postJson(route('studio-groups.share'), ['id' => $sb->id, 'action' => 'approve', 'text' => ''])->assertStatus(422);

        $this->actingAs($this->admin())->postJson(route('studio-groups.share'), ['id' => $sb->id, 'action' => 'rewrite'])->assertOk()
            ->assertJsonPath('data.text', 'Fresh words from the AI.')->assertJsonPath('data.status', 'ready');
    }

    public function test_extension_1_3_shares_the_page_post_itself_and_tracked_links_are_off(): void
    {
        // 2026-12-08: "it did not include the photo ... turn off the custom link and directly share the post from the page"
        $fresh = StudioShareSetting::for($this->admin('new@example.test')->id);
        $this->assertFalse(StudioGroupShares::cfg($fresh)['link'], 'new admins start without the tracked link');
        StudioShareSetting::query()->update(['groupsLink' => true]);
        (require base_path('database/migrations/2026_12_08_400000_studio_group_shares_without_link.php'))->up();
        $this->assertSame(0, StudioShareSetting::where('groupsLink', true)->count(), 'switched off for everyone');

        $this->paired(['groupsLink' => true]);
        $this->claude('Para sa mga nagtatanim: libreng tips tuwing Lunes.');
        $t = $this->livePost(5);
        $named = $this->group('member', ['name' => 'usapang mais,palay,abono atbp']);
        $share = $this->shareFor($named, $t, ['status' => 'writing', 'text' => null]);
        StudioGroupShares::writeCaptions();
        $share->refresh();
        $this->assertNotNull($share->linkId);
        $this->assertStringContainsString('/go?c=', $share->text, 'written while links were on');

        // then switched off: the words go without the link, from Facebook's own Share on the Page post
        StudioShareSetting::query()->update(['groupsLink' => false]);
        $this->version = '1.3.0';
        $task = $this->nextTask();
        $this->assertSame(['gs-' . $share->id, 'share', $t->externalUrl, 'usapang mais,palay,abono atbp', 'Para sa mga nagtatanim: libreng tips tuwing Lunes.'],
            [$task['id'], $task['mode'], $task['postUrl'], $task['groupName'], $task['text']]);
        $this->assertSame('Para sa mga nagtatanim: libreng tips tuwing Lunes.', $share->fresh()->text);

        // a share that found no "Group" choice is tried again later; nothing was posted
        $this->report($task['id'], false, [], ['code' => 'no_group_choice', 'message' => 'Facebook’s share box showed no "Group" choice.'])->assertOk();
        $this->assertSame('ready', $share->fresh()->status);

        // a group with no name yet (not checked): its own post box, as before
        $unnamed = $this->group('member', ['name' => null]);
        $other = $this->shareFor($unnamed, $this->livePost(10), ['dueAt' => now('Asia/Manila')->subMinute()]);
        $share->update(['dueAt' => now('Asia/Manila')->addDay()]);
        $this->travel(2)->hours();
        $task = $this->nextTask();
        $this->assertSame(['gs-' . $other->id, 'compose'], [$task['id'], $task['mode']]);
    }

    public function test_the_words_end_with_a_tracked_link_to_the_company_website_when_links_are_on(): void
    {
        $this->paired(['groupsLink' => true]);
        $this->claude('Para sa mga nagtatanim: libreng tips tuwing Lunes.');
        $t = $this->livePost(5);
        $share = $this->shareFor($this->group(), $t, ['status' => 'writing', 'text' => null]);

        StudioGroupShares::writeCaptions();
        $share->refresh();
        $links = 'App\\Services\\Studio\\StudioLinks';
        if (class_exists($links) && method_exists($links, 'forGroupShare') && method_exists($links, 'shortUrl')) {
            $this->assertNotNull($share->linkId);
            $link = StudioShortLink::findOrFail($share->linkId);
            $this->assertSame("Para sa mga nagtatanim: libreng tips tuwing Lunes.\n\n" . $links::shortUrl($link), $share->text);
            $this->assertStringStartsWith('https://anee.io', (string) $link->originalUrl);
        } else {
            $this->assertSame('Para sa mga nagtatanim: libreng tips tuwing Lunes.', $share->text, 'no link service yet: the words alone');
            $this->assertNull($share->linkId);
        }

        // the link goes to the first company-website link in the Page post's caption, else the company's website
        $this->assertSame('https://anee.io', StudioGroupShares::destination($share));
        $t->post->update(['caption' => 'Watch: https://youtube.com/abc then read https://blog.anee.io/tips?x=1. See you!']);
        $this->assertSame('https://blog.anee.io/tips?x=1', StudioGroupShares::destination($share->fresh()));
        $games = $this->shareFor($this->group('member', ['brandId' => $this->brand('dragonscalegames')->id]), $this->livePost(5, $this->brand('dragonscalegames')->id));
        $this->assertNull(StudioGroupShares::destination($games), 'no website, no link');
    }

    public function test_the_extension_gets_one_step_at_a_time_in_priority_order(): void
    {
        $this->paired(['reviewFirst' => false, 'groupsMinGapMinutes' => 60, 'groupsDailyMax' => 5]);
        $t = $this->livePost(30);
        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id,
            'postUrl' => $t->externalUrl, 'caption' => 'Proud of this.', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);
        $unknown = $this->group('unknown');
        $member = $this->group('member', ['name' => 'Rice Hub']);
        $share = $this->shareFor($member, $t, ['dueAt' => now('Asia/Manila')->subMinutes(2)]);
        $pendingGroup = $this->group();
        $pending = $this->shareFor($pendingGroup, $t, ['status' => 'pending', 'dueAt' => now('Asia/Manila')->subDays(2), 'startedAt' => now('Asia/Manila')->subDays(2),
            'sharedAt' => now('Asia/Manila')->subDays(2), 'nextCheckAt' => now('Asia/Manila')->subMinute(),
            'text' => 'Ano sa tingin ninyo dito, mga ka-farmer? Libreng tips every Monday para sa lahat.']);
        $readGroup = $this->group();
        $read = $this->shareFor($readGroup, $t, ['status' => 'published', 'dueAt' => now('Asia/Manila')->subDays(3), 'startedAt' => now('Asia/Manila')->subDays(3),
            'sharedAt' => now('Asia/Manila')->subDays(3), 'publishedAt' => now('Asia/Manila')->subDays(3), 'permalink' => 'https://www.facebook.com/groups/' . $readGroup->fbGroupId . '/posts/99/',
            'nextMetricsAt' => now('Asia/Manila')->subHour()]);

        // 1. the profile share first; nothing else while it is going
        $task = $this->nextTask();
        $this->assertSame([$profile->id, 'share', false], [$task['id'], $task['type'], $task['dryRun']]);
        $this->assertNull($this->nextTask(), 'one step at a time');
        $this->report((string) $profile->id, true, ['steps' => ['Pressed it'], 'permalink' => 'https://www.facebook.com/ana/posts/555'])->assertOk();
        $profile->refresh();
        $this->assertSame(['shared', 'https://www.facebook.com/ana/posts/555', '2026-11-26 10:00:00'], [$profile->status, $profile->permalink, $profile->nextMetricsAt->format('Y-m-d H:i:s')]);

        // 2. a group nobody checked yet, 5 minutes after the last step
        $this->assertNull($this->nextTask(), 'checks are spaced 5 minutes from the last step');
        $this->travel(6)->minutes();
        $this->assertSame(['id' => 'gv-' . $unknown->id, 'type' => 'group_verify', 'url' => 'https://www.facebook.com/groups/' . $unknown->fbGroupId . '/'], $this->nextTask());
        $this->assertNull($this->nextTask(), 'nothing while the check has not reported back');
        $this->report('gv-' . $unknown->id, true, ['member' => true, 'requested' => false, 'name' => 'Palay Growers', 'privacy' => 'public', 'memberCount' => 900, 'needsApproval' => false, 'canPost' => true])->assertOk();

        // 3. the group share waits an hour after the profile share, so the approval check and the read go first
        $this->travel(6)->minutes();
        $base = 'https://www.facebook.com/groups/' . $pendingGroup->fbGroupId . '/';
        $this->assertSame(['id' => 'gc-' . $pending->id, 'type' => 'group_check', 'url' => $base . 'my_posted_content', 'pendingUrl' => $base . 'my_pending_content',
            'match' => 'Ano sa tingin ninyo dito, mga ka-farmer? Libreng tips every', 'postUrl' => $t->externalUrl], $this->nextTask());
        $this->report('gc-' . $pending->id, true, ['state' => 'pending', 'permalink' => null])->assertOk();
        $this->travel(6)->minutes();
        // numbers are read by extension 1.11.1 or newer (older ones could take another post's)
        $this->version = StudioGroupShares::READS_AGENT;
        $this->assertSame(['id' => 'pm-g' . $read->id, 'type' => 'post_metrics', 'url' => $read->permalink, 'kind' => 'group',
            'match' => 'Mga ka-farmer, baka makatulong ito sa inyo.'], $this->nextTask());
        $this->report('pm-g' . $read->id, true, ['reactions' => 4, 'comments' => 1, 'shares' => 0, 'views' => null])->assertOk();
        $this->version = '1.1.0';

        // 4. an hour after the profile share: the group share, before a check that is also due
        $this->travelTo($this->at('2026-11-25 11:01:00'));
        $pending->update(['nextCheckAt' => now('Asia/Manila')->subMinute()]);
        $this->assertSame(['id' => 'gs-' . $share->id, 'type' => 'group_share', 'url' => 'https://www.facebook.com/groups/' . $member->fbGroupId . '/', 'postUrl' => $t->externalUrl,
            'text' => 'Mga ka-farmer, baka makatulong ito sa inyo.', 'dryRun' => false, 'groupName' => 'Rice Hub', 'mode' => 'compose',
            'owner' => ['Facebook Account', 'anee.io']], $this->nextTask()); // whose post it is: the Page's name, the company's name
        $this->assertSame('sharing', $share->fresh()->status);
        $this->assertNull($this->nextTask(), 'nothing while a group share is going');
    }

    public function test_group_shares_go_only_inside_the_hours_within_the_days_limit_and_the_gaps(): void
    {
        $this->paired(['groupsDailyMax' => 1, 'groupsMinGapMinutes' => 60, 'groupsGapDays' => 7]);
        $t = $this->livePost(30);
        $ga = $this->group();
        $a = $this->shareFor($ga, $t, ['dueAt' => now('Asia/Manila')->subMinutes(2)]);
        $b = $this->shareFor($this->group(), $t);

        $this->assertSame('gs-' . $a->id, $this->nextTask()['id']);
        $this->report('gs-' . $a->id, true, ['posted' => true, 'pending' => false, 'permalink' => 'https://www.facebook.com/groups/' . $ga->fbGroupId . '/posts/1/'])->assertOk();
        $this->travel(2)->hours();
        $this->assertNull($this->nextTask(), 'one group share a day');
        $b->refresh();
        $this->assertTrue($b->dueAt->gte($this->at('2026-11-26 08:00:00')) && $b->dueAt->lt($this->at('2026-11-26 21:00:00')), 'moved into tomorrow\'s hours');

        // due at night: waits for the morning
        $this->travelTo($this->at('2026-11-26 22:30:00'));
        $this->assertNull($this->nextTask());
        $b->refresh();
        $this->assertTrue($b->dueAt->gte($this->at('2026-11-27 08:00:00')) && $b->dueAt->lt($this->at('2026-11-27 09:00:00')));

        // the same group again only after 7 days: that share moves, the other goes
        $c = $this->shareFor($ga, $this->livePost(10), ['dueAt' => $this->at('2026-11-27 08:00:00')]);
        $this->travelTo($this->at('2026-11-27 10:00:00'));
        $this->assertSame('gs-' . $b->id, $this->nextTask()['id']);
        $this->assertTrue($c->fresh()->dueAt->gte($this->at('2026-11-25 10:00:00')->addDays(7)), 'anee\'s first group waits until a week after its last share');
        $this->assertSame('ready', $c->fresh()->status);
    }

    public function test_a_profile_share_also_keeps_the_minutes_after_a_group_share(): void
    {
        $this->paired(['reviewFirst' => false, 'groupsMinGapMinutes' => 60]);
        $t = $this->livePost(30);
        $gs = $this->shareFor($this->group(), $t);
        $this->assertSame('gs-' . $gs->id, $this->nextTask()['id']);
        $this->report('gs-' . $gs->id, true, ['posted' => true, 'pending' => false, 'permalink' => 'https://www.facebook.com/groups/1/posts/2/'])->assertOk();
        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id,
            'postUrl' => $t->externalUrl, 'caption' => 'Proud of this.', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);

        $this->travel(10)->minutes();
        $res = $this->api('POST', '/next')->assertOk();
        $this->assertNull($res->json('data.task'));
        $this->assertStringContainsString('after the last group share', (string) $res->json('data.message'));
        $this->assertSame('ready', $profile->fresh()->status);

        $this->travelTo($this->at('2026-11-25 11:01:00'));
        $this->assertSame([$profile->id, 'share'], [$this->nextTask()['id'], 'share']);
    }

    public function test_a_shared_group_post_is_published_or_pending_and_failures_before_posting_are_tried_again(): void
    {
        $s = $this->paired(['groupsMinGapMinutes' => 1, 'groupsDailyMax' => 10]);
        $t = $this->livePost(30);
        $run = function (bool $ok, array $result = [], array $error = [], array $over = []) use ($t) {
            $this->travel(2)->minutes();
            $g = $this->group();
            $share = $this->shareFor($g, $t, $over);
            $this->assertSame('gs-' . $share->id, $this->nextTask()['id']);
            $this->report('gs-' . $share->id, $ok, $result, $error)->assertOk();

            return [$share->fresh(), $g->fresh()];
        };

        // posted at once, with its address: in the group, numbers read after 1 day
        [$share, $g] = $run(true, ['posted' => true, 'pending' => false, 'permalink' => 'https://www.facebook.com/groups/1/posts/77/', 'steps' => ['Typed', 'Posted']]);
        $this->assertSame(['published', 'https://www.facebook.com/groups/1/posts/77/', null], [$share->status, $share->permalink, $share->nextCheckAt]);
        $this->assertSame(now('Asia/Manila')->addDay()->format('Y-m-d H:i'), $share->nextMetricsAt->format('Y-m-d H:i'));
        $this->assertSame([1, false], [$g->sharesCount, $g->needsApproval]);
        $this->assertNotNull($g->lastSharedAt);

        // waiting for the group's admins: checked 30-90 minutes later
        [$share, $g] = $run(true, ['posted' => true, 'pending' => true, 'permalink' => null]);
        $this->assertSame(['pending', true], [$share->status, $g->needsApproval]);
        $this->assertTrue($share->nextCheckAt->gte(now('Asia/Manila')->addMinutes(30)) && $share->nextCheckAt->lte(now('Asia/Manila')->addMinutes(90)));

        // finished but no clear answer: unsure, looked for later
        [$share] = $run(true, ['posted' => false, 'pending' => false]);
        $this->assertSame('unsure', $share->status);
        $this->assertNotNull($share->nextCheckAt);

        // the page did not load: nothing was posted, so again later; after three tries it is the admin's turn
        [$share] = $run(false, [], ['code' => 'page_not_loaded', 'message' => 'The group page did not load.']);
        $this->assertSame([1, 'ready'], [$share->attempts, $share->status]);
        $this->assertTrue($share->dueAt->gt(now('Asia/Manila')->addMinutes(59)));
        $this->assertStringContainsString('Trying again later', $share->lastError);
        $share->update(['attempts' => 2, 'dueAt' => now('Asia/Manila')->subSecond()]);
        $this->travel(2)->minutes();
        $this->assertSame('gs-' . $share->id, $this->nextTask()['id']);
        $this->report('gs-' . $share->id, false, [], ['code' => 'page_not_loaded', 'message' => 'The group page did not load.'])->assertOk();
        $this->assertSame(['failed', 3], [$share->fresh()->status, $share->fresh()->attempts]);

        // signed out: tried again later, and the settings say so
        [$share] = $run(false, [], ['code' => 'logged_out', 'message' => 'Facebook is signed out in Chrome.']);
        $this->assertSame('ready', $share->status);
        $this->assertSame('logged_out', $s->fresh()->agentState);

        // started and never reported: unsure after 15 minutes, and looked for in the group
        $this->travel(2)->minutes();
        $stale = $this->shareFor($this->group(), $t);
        $this->assertSame('gs-' . $stale->id, $this->nextTask()['id']);
        $this->travel(16)->minutes();
        $this->nextTask();
        $this->assertSame('unsure', $stale->fresh()->status);
        $this->assertNotNull($stale->fresh()->nextCheckAt);
    }

    public function test_group_share_errors_that_need_the_admin_are_never_retried(): void
    {
        $this->paired(['groupsMinGapMinutes' => 1, 'groupsDailyMax' => 10]);
        $t = $this->livePost(30);
        $run = function (string $code, ?StudioFbGroup $g = null) use ($t) {
            $this->travel(2)->minutes();
            $g = $g ?: $this->group();
            $share = $this->shareFor($g, $t);
            $this->assertSame('gs-' . $share->id, $this->nextTask()['id']);
            $this->report('gs-' . $share->id, false, [], ['code' => $code, 'message' => 'Said by the extension (' . $code . ').'])->assertOk();

            return [$share->fresh(), $g->fresh()];
        };

        // not a member: the group says so, and its planned share is skipped
        $g = $this->group();
        $later = $this->shareFor($g, $this->livePost(10), ['status' => 'review', 'dueAt' => now('Asia/Manila')->addHours(5)]);
        [$share, $g] = $run('not_member', $g);
        $this->assertSame(['failed', 'not_member', 'skipped'], [$share->status, $g->membership, $later->fresh()->status]);

        // Facebook does not let you post there: the group is paused
        [$share, $g] = $run('cannot_post');
        $this->assertSame(['failed', 'paused'], [$share->status, $g->status]);
        $this->assertStringContainsString('resume it', $g->checkError);

        foreach (['unsure' => 'unsure', 'needs_you' => 'failed', 'fb_refused' => 'failed'] as $code => $status) {
            [$share] = $run($code);
            $this->assertSame([$status, 1], [$share->status, $share->attempts], $code . ' is never tried again on its own');
            $this->assertStringContainsString('(' . $code . ')', $share->lastError);
        }

        // task ids
        $this->report('xx-1', true)->assertStatus(422)->assertJsonPath('error.code', 'bad_request');
        $this->report('pm-x1', true)->assertStatus(422);
        $this->report('gs-999999', true)->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $this->report('pm-p999999', true)->assertStatus(404);
    }

    public function test_checks_find_approved_and_declined_posts_and_a_pending_one_is_left_after_a_week(): void
    {
        $this->paired(['metricsDays' => '1,3,7']);
        $t = $this->livePost(60 * 30);
        $pending = fn (array $over = []) => $this->shareFor($this->group(), $t, array_merge(['status' => 'pending', 'dueAt' => now('Asia/Manila')->subHours(2),
            'startedAt' => now('Asia/Manila')->subHours(2), 'sharedAt' => now('Asia/Manila')->subHours(2), 'nextCheckAt' => now('Asia/Manila')->subMinute()], $over));
        $check = function (StudioGroupShare $share, array $result, bool $ok = true) {
            $this->travel(6)->minutes();
            $this->assertSame('gc-' . $share->id, $this->nextTask()['id']);
            $this->report('gc-' . $share->id, $ok, $result, $ok ? [] : ['code' => 'page_not_loaded', 'message' => 'Did not load.'])->assertOk();

            return $share->fresh();
        };

        $a = $check($pending(), ['state' => 'published', 'permalink' => 'https://www.facebook.com/groups/9/posts/1/']);
        $this->assertSame(['published', 'https://www.facebook.com/groups/9/posts/1/', null], [$a->status, $a->permalink, $a->nextCheckAt]);
        $this->assertSame($a->publishedAt->copy()->addDay()->format('Y-m-d H:i'), $a->nextMetricsAt->format('Y-m-d H:i'));

        $b = $check($pending(), ['state' => 'declined', 'permalink' => null]);
        $this->assertSame(['declined', null], [$b->status, $b->nextCheckAt]);

        $c = $check($pending(), ['state' => 'not_found', 'permalink' => null]);
        $this->assertSame('pending', $c->status);
        $this->assertSame(now('Asia/Manila')->addDay()->format('Y-m-d H:i'), $c->nextCheckAt->format('Y-m-d H:i'), 'looked for again tomorrow');

        $old = $check($pending(['sharedAt' => now('Asia/Manila')->subDays(6)->subHours(12), 'startedAt' => now('Asia/Manila')->subDays(6)->subHours(12)]), ['state' => 'pending', 'permalink' => null]);
        $this->assertSame(['pending', null], [$old->status, $old->nextCheckAt], 'after a week it is left pending');

        $unsureGroup = $this->group();
        $unsure = $check($this->shareFor($unsureGroup, $t, ['status' => 'unsure', 'startedAt' => now('Asia/Manila')->subHour(), 'nextCheckAt' => now('Asia/Manila')->subMinute()]), ['state' => 'published', 'permalink' => null]);
        $this->assertSame('published', $unsure->status, 'a share nobody was sure about is found in the group');
        $this->assertSame(1, $unsureGroup->fresh()->sharesCount);

        $e = $check($pending(), [], false);
        $this->assertSame('pending', $e->status);
        $this->assertStringContainsString('Could not check the group', $e->lastError);

        // at most 12 checks and reads a day (6 so far)
        for ($i = 0; $i < 6; $i++) {
            $check($pending(), ['state' => 'not_found']);
        }
        $more = $pending();
        $this->travel(6)->minutes();
        $res = $this->api('POST', '/next')->assertOk();
        $this->assertNull($res->json('data.task'));
        $this->assertStringContainsString('12', (string) $res->json('data.message'));
        $this->assertNotNull($more->fresh()->nextCheckAt);

        // and only inside the hours
        $this->travelTo($this->at('2026-11-26 22:00:00'));
        $this->assertNull($this->nextTask());
        $this->travelTo($this->at('2026-11-27 09:00:00'));
        $this->assertSame('gc-' . $more->id, $this->nextTask()['id']);
    }

    public function test_numbers_are_read_on_the_metrics_days_for_group_and_profile_shares(): void
    {
        $this->version = StudioGroupShares::READS_AGENT;
        $this->paired(['metricsDays' => '1,3,7']);
        $t = $this->livePost(30);
        $share = $this->shareFor($this->group(), $t, ['status' => 'published', 'startedAt' => now('Asia/Manila'), 'sharedAt' => now('Asia/Manila'),
            'publishedAt' => now('Asia/Manila'), 'permalink' => 'https://www.facebook.com/groups/5/posts/6/', 'nextMetricsAt' => now('Asia/Manila')->addDay()]);
        $published = now('Asia/Manila')->copy();
        $this->assertNull($this->nextTask(), 'not before day 1');

        $this->travelTo($published->copy()->addDay()->addMinute());
        $this->assertSame(['id' => 'pm-g' . $share->id, 'type' => 'post_metrics', 'url' => 'https://www.facebook.com/groups/5/posts/6/', 'kind' => 'group',
            'match' => 'Mga ka-farmer, baka makatulong ito sa inyo.'], $this->nextTask());
        $this->report('pm-g' . $share->id, true, ['reactions' => 12, 'comments' => 3, 'shares' => null, 'views' => '1500'])->assertOk();
        $share->refresh();
        $this->assertSame(['reactions' => 12, 'comments' => 3, 'shares' => null, 'views' => 1500], array_intersect_key($share->metrics['day']['1'], array_flip(['reactions', 'comments', 'shares', 'views'])));
        $this->assertSame([12, 3, 1500, 1], [$share->metrics['reactions'], $share->metrics['comments'], $share->metrics['views'], $share->metricsReads]);
        $this->assertSame($published->copy()->addDays(3)->format('Y-m-d H:i'), $share->nextMetricsAt->format('Y-m-d H:i'));

        // read late (day 3 missed): it counts for day 7 and the reads are done
        $this->travelTo($published->copy()->addDays(7)->addHour());
        $this->assertSame('pm-g' . $share->id, $this->nextTask()['id']);
        $this->report('pm-g' . $share->id, true, ['reactions' => 30, 'comments' => 5, 'shares' => 2, 'views' => null])->assertOk();
        $share->refresh();
        $this->assertArrayHasKey('7', $share->metrics['day']);
        $this->assertArrayNotHasKey('3', $share->metrics['day']);
        $this->assertSame([30, 5, 2, 1500, 3, null], [$share->metrics['reactions'], $share->metrics['comments'], $share->metrics['shares'], $share->metrics['views'], $share->metricsReads, $share->nextMetricsAt], 'the latest numbers on top; views kept from before');

        // a profile share with an address gets its numbers read too
        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id,
            'postUrl' => $t->externalUrl, 'caption' => 'Proud.', 'status' => 'shared', 'sharedAt' => now('Asia/Manila')->subDays(2), 'permalink' => 'https://www.facebook.com/ana/posts/9',
            'nextMetricsAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);
        $this->travel(6)->minutes();
        $this->assertSame(['id' => 'pm-p' . $profile->id, 'type' => 'post_metrics', 'url' => 'https://www.facebook.com/ana/posts/9', 'kind' => 'profile', 'match' => 'Proud.'], $this->nextTask());
        $this->report('pm-p' . $profile->id, true, ['reactions' => 40, 'comments' => 8, 'shares' => 1, 'views' => null])->assertOk();
        $profile->refresh();
        $this->assertSame(40, $profile->metrics['reactions']);
        $this->assertSame($profile->sharedAt->copy()->addDays(3)->format('Y-m-d H:i'), $profile->nextMetricsAt->format('Y-m-d H:i'));

        // a post that is gone is not read again
        $profile->update(['nextMetricsAt' => now('Asia/Manila')->subMinute()]);
        $this->travel(6)->minutes();
        $this->assertSame('pm-p' . $profile->id, $this->nextTask()['id']);
        $this->report('pm-p' . $profile->id, false, [], ['code' => 'not_found', 'message' => 'The post is gone.'])->assertOk();
        $this->assertNull($profile->fresh()->nextMetricsAt);
    }

    /**
     * 2026-12-23, the user: "it says i have 102 commments and 154 reactions but i don't have it when i
     * checked in the group it shared". Extension 1.11.0 and older could read another post's numbers
     * (a post with none shows no numbers): they get no numbers to read and are told to update, and
     * the numbers read so far are put aside and read again (the campaign's shares first).
     */
    public function test_numbers_are_read_only_by_1_11_1_and_the_old_ones_are_read_again(): void
    {
        $this->version = '1.11.0';
        $this->paired(['metricsDays' => '1,3,7']);
        $t = $this->livePost(30);
        $g = $this->group();
        $share = $this->shareFor($g, $t, ['status' => 'published', 'sharedAt' => now('Asia/Manila')->subDays(2), 'publishedAt' => now('Asia/Manila')->subDays(2),
            'permalink' => 'https://www.facebook.com/groups/5/posts/600000001/', 'nextMetricsAt' => now('Asia/Manila')->subMinute()]);
        $res = $this->api('POST', '/next')->assertOk();
        $this->assertNull($res->json('data.task'), 'no numbers for 1.11.0');
        $this->assertStringContainsString(StudioGroupShares::READS_AGENT, (string) $res->json('data.message'));
        $this->version = StudioGroupShares::READS_AGENT;
        $this->assertSame('pm-g' . $share->id, $this->nextTask()['id']);
        $this->report('pm-g' . $share->id, true, ['reactions' => 0, 'comments' => 0, 'shares' => 0, 'views' => null])->assertOk();
        $this->assertSame([0, 0], [$share->fresh()->metrics['reactions'], $share->fresh()->metrics['comments']]);

        // what 1.11.0 read before (another post's numbers and comments) is put aside and read again
        $wrong = ['reactions' => 154, 'comments' => 102, 'shares' => 3, 'views' => null, 'readAt' => '2026-11-24 10:00:00', 'day' => ['1' => ['reactions' => 154, 'comments' => 102]]];
        $campaign = $this->shareFor($g, $t, ['status' => 'published', 'sharedAt' => now('Asia/Manila')->subDays(9), 'publishedAt' => now('Asia/Manila')->subDays(9),
            'permalink' => 'https://www.facebook.com/groups/5/posts/600000002/', 'metrics' => $wrong, 'metricsReads' => 3, 'nextMetricsAt' => null]);
        $regular = $this->shareFor($g, $t, ['status' => 'published', 'sharedAt' => now('Asia/Manila')->subDays(9), 'publishedAt' => now('Asia/Manila')->subDays(9),
            'permalink' => 'https://www.facebook.com/groups/5/posts/600000003/', 'metrics' => $wrong, 'metricsReads' => 3, 'nextMetricsAt' => null]);
        $gone = $this->shareFor($g, $t, ['status' => 'published', 'sharedAt' => now('Asia/Manila')->subDays(9), 'publishedAt' => now('Asia/Manila')->subDays(9),
            'permalink' => 'https://www.facebook.com/groups/5/posts/600000004/', 'metrics' => $wrong, 'metricsReads' => 3, 'nextMetricsAt' => null, 'removedAt' => now('Asia/Manila')->subDays(5)]);
        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id,
            'postUrl' => $t->externalUrl, 'caption' => 'Proud.', 'status' => 'shared', 'sharedAt' => now('Asia/Manila')->subDays(9), 'permalink' => 'https://www.facebook.com/ana/posts/9',
            'metrics' => $wrong, 'metricsReads' => 3, 'nextMetricsAt' => null, 'delete_status' => 'active']);
        \Illuminate\Support\Facades\DB::table('studio_group_shares')->where('id', $campaign->id)->update(['campaignId' => 77]);
        $keptOther = StudioShareEngagement::create(['usersId' => $this->admin()->id, 'shareType' => 'group', 'shareId' => $regular->id, 'kind' => 'comment', 'itemKey' => 'c1',
            'name' => 'Someone Else', 'text' => 'A comment under another post', 'firstSeenAt' => now('Asia/Manila'), 'lastSeenAt' => now('Asia/Manila'), 'delete_status' => 'active']);

        $migration = require database_path('migrations/2026_12_23_700000_studio_share_numbers_read_again.php');
        $migration->up();
        $migration->up(); // twice changes nothing more

        foreach ([$campaign, $regular, $profile] as $row) {
            $row->refresh();
            $this->assertArrayNotHasKey('reactions', $row->metrics);
            $this->assertSame(154, $row->metrics['before']['reactions']);
            $this->assertSame(0, $row->metricsReads);
            $this->assertNotNull($row->nextMetricsAt);
        }
        $this->assertTrue($campaign->nextMetricsAt->lt($regular->nextMetricsAt), 'the campaign\'s shares are read first');
        $this->assertTrue($regular->nextMetricsAt->lt($profile->nextMetricsAt), 'then the other group shares, then the profile');
        $this->assertNull($gone->fresh()->nextMetricsAt, 'a share that is gone is not read again');
        $this->assertSame('deleted', $keptOther->fresh()->delete_status);

        // read again by 1.11.1: the real numbers (counted for the latest day that has come) and comments
        $this->travel(6)->minutes();
        $first = $campaign;
        $this->assertSame('pm-g' . $first->id, $this->nextTask()['id']);
        $this->report('pm-g' . $first->id, true, ['reactions' => 2, 'comments' => 1, 'shares' => 0, 'views' => null,
            'commentList' => [['id' => '9001', 'name' => 'Ana Cruz', 'text' => 'Salamat po!']]])->assertOk();
        $first->refresh();
        $this->assertSame([2, 1, 3, null], [$first->metrics['reactions'], $first->metrics['comments'], $first->metricsReads, $first->nextMetricsAt]);
        $this->assertSame([7], array_keys($first->metrics['day']));

        // down() puts the old numbers back where nothing new was read
        $migration->down();
        $this->assertSame(154, $profile->fresh()->metrics['reactions']);
        $this->assertSame(2, $first->fresh()->metrics['reactions']);
    }

    public function test_an_extension_older_than_1_1_0_gets_no_group_steps_and_is_told_to_update(): void
    {
        $this->paired();
        $this->actingAs($this->admin())->postJson(route('studio-groups.save'), ['brandId' => $this->brand()->id, 'url' => 'https://www.facebook.com/groups/pinoyfarmers/'])->assertOk();

        $old = $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.0.0'])->postJson('/api/studio-share/v1/next')->assertOk();
        $this->assertNull($old->json('data.task'), 'a 1.0.0 extension would fail a group step as bad_task');
        $this->assertStringContainsString('1.1.0', (string) $old->json('data.message'));
        $this->actingAs($this->admin())->get(route('studio-groups.index'))->assertOk()->assertSee('needs version 1.1.0');

        $again = $this->api('POST', '/next')->assertOk();
        $this->assertSame('group_verify', $again->json('data.task.type'), (string) $again->json('data.message')); // 1.1.0 gets it
    }

    /** 2026-12-10: a reel's Share button needs extension 1.5.1; a group share of a reel waits for it. */
    public function test_a_group_share_of_a_reel_waits_for_extension_1_5_1(): void
    {
        $this->paired(['groupsMinGapMinutes' => 60]);
        $g = $this->group();
        $t = $this->livePost(30);
        $t->update(['externalUrl' => 'https://www.facebook.com/reel/1171748685317682']);
        $share = $this->shareFor($g, $t, ['postUrl' => $t->externalUrl]);

        $this->version = '1.5.0';
        $wait = $this->api('POST', '/next')->assertOk();
        $this->assertNull($wait->json('data.task'));
        $this->assertSame(StudioProfileShares::reelUpdateMessage(), $wait->json('data.message'));
        $this->assertSame(['ready', 0], [$share->fresh()->status, (int) $share->fresh()->attempts]);

        $this->version = '1.5.1';
        $task = $this->nextTask();
        $this->assertSame(['gs-' . $share->id, 'share', 'https://www.facebook.com/reel/1171748685317682'], [$task['id'], $task['mode'], $task['postUrl']]);
    }

    public function test_membership_checks_fill_the_group_and_a_group_not_joined_is_never_shared_to(): void
    {
        $this->paired();
        $this->actingAs($this->admin())->postJson(route('studio-groups.save'), ['brandId' => $this->brand()->id, 'url' => 'https://m.facebook.com/groups/pinoyfarmers?ref=share'])->assertOk();
        $g = StudioFbGroup::sole();
        $this->assertSame(['https://www.facebook.com/groups/pinoyfarmers/', 'pinoyfarmers', 'unknown', null, null], [$g->url, $g->fbGroupId, $g->membership, $g->checkedAt, $g->name]);
        $t = $this->livePost(30);
        $planned = $this->shareFor($g, $t, ['status' => 'review', 'dueAt' => now('Asia/Manila')->addHour()]);

        $this->assertSame(['id' => 'gv-' . $g->id, 'type' => 'group_verify', 'url' => 'https://www.facebook.com/groups/pinoyfarmers/'], $this->nextTask());
        $this->report('gv-' . $g->id, true, ['member' => false, 'requested' => false, 'name' => 'Pinoy Farmers PH', 'privacy' => 'private', 'memberCount' => 12345, 'needsApproval' => true, 'canPost' => null])->assertOk();
        $g->refresh();
        $this->assertSame(['not_member', 'Pinoy Farmers PH', 'private', 12345, true], [$g->membership, $g->name, $g->privacy, $g->memberCount, $g->needsApproval]);
        $this->assertNotNull($g->checkedAt);
        $this->assertSame('skipped', $planned->fresh()->status, 'a group not joined is never shared to');
        $this->actingAs($this->admin())->postJson(route('studio-groups.share'), ['id' => $planned->id, 'action' => 'approve', 'text' => 'Try it'])->assertStatus(422);

        // not checked again on its own, and never planned
        $this->travel(1)->days();
        $this->assertNull($this->nextTask());
        $this->assertSame(0, StudioGroupShares::plan());

        // joined later: "Check now"
        $this->actingAs($this->admin())->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'check'])->assertOk();
        $this->assertNull($g->fresh()->checkedAt);
        $this->travel(6)->minutes();
        $this->assertSame('gv-' . $g->id, $this->nextTask()['id']);
        $this->report('gv-' . $g->id, true, ['member' => true, 'requested' => false, 'name' => 'Another name', 'privacy' => 'private', 'memberCount' => 12400, 'needsApproval' => null, 'canPost' => true])->assertOk();
        $g->refresh();
        $this->assertSame(['member', 'Pinoy Farmers PH', true, 'active'], [$g->membership, $g->name, $g->needsApproval, $g->status], 'a name already there is kept; an unknown answer keeps what was known');

        // members are checked again after 14 days; a group with no post box for you is paused
        $this->travel(15)->days();
        $this->assertSame('gv-' . $g->id, $this->nextTask()['id']);
        $this->report('gv-' . $g->id, true, ['member' => true, 'canPost' => false])->assertOk();
        $this->assertSame(['member', 'paused'], [$g->fresh()->membership, $g->fresh()->status]);

        // a check that failed keeps what is known
        $this->actingAs($this->admin())->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'resume'])->assertOk();
        $this->travel(6)->minutes();
        $this->assertSame('gv-' . $g->id, $this->nextTask()['id']);
        $this->report('gv-' . $g->id, false, [], ['code' => 'page_not_loaded', 'message' => 'The group did not load.'])->assertOk();
        $this->assertSame(['member', 'The group did not load.'], [$g->fresh()->membership, $g->fresh()->checkError]);

        // groups switched off: no group steps at all
        StudioShareSetting::query()->update(['groupsEnabled' => false]);
        $g->update(['checkedAt' => null]);
        $this->travel(6)->minutes();
        $this->assertNull($this->nextTask());
    }

    public function test_the_groups_page_and_its_data_belong_to_the_admin(): void
    {
        $this->paired();
        $admin = $this->admin();
        $other = $this->admin('other@example.test');
        $anee = $this->brand()->id;

        $this->actingAs($admin)->get(route('studio-groups.index', ['brand' => $anee]))->assertOk()
            ->assertSee('Facebook Groups')->assertSee('must be a <b>member</b>', false)->assertSee('3 a day or fewer')->assertSee('at your own risk')
            ->assertSee('anee.io')->assertSee('Dragon Scale Games')->assertSee('Group sharing settings')->assertSee('studio-groups.js');

        $save = fn ($as, array $body) => $this->actingAs($as)->postJson(route('studio-groups.save'), $body);
        $save($admin, ['brandId' => $anee, 'url' => 'https://www.facebook.com/aneeio'])->assertStatus(422)->assertJsonPath('success', false);
        $save($admin, ['brandId' => $anee, 'url' => 'https://www.facebook.com/groups/feed/'])->assertStatus(422);
        $save($admin, ['brandId' => 99999, 'url' => 'https://www.facebook.com/groups/12345/'])->assertStatus(422);
        $save($admin, ['brandId' => $anee, 'url' => 'https://www.facebook.com/groups/12345/', 'name' => 'Farm Tech PH', 'notes' => 'No selling.'])->assertOk();
        $save($admin, ['brandId' => $anee, 'url' => 'https://facebook.com/groups/12345/?ref=bookmarks'])->assertStatus(422)->assertJsonFragment(['message' => 'This group is already on anee.io\'s list.']);
        $save($admin, ['brandId' => $this->brand('johntugare')->id, 'url' => 'https://www.facebook.com/groups/12345/'])->assertOk();
        $g = StudioFbGroup::where('brandId', $anee)->sole();

        $data = $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk();
        $this->assertCount(2, $data->json('data.groups'));
        $data->assertJsonPath('data.groups.0.title', 'Farm Tech PH')->assertJsonPath('data.groups.0.membershipLabel', 'Not checked yet')
            ->assertJsonPath('data.groups.0.checkWaiting', true)->assertJsonPath('data.settings.dailyMax', 3)->assertJsonPath('data.agent.paired', true);
        $this->actingAs($other)->getJson(route('studio-groups.data'))->assertOk()->assertJsonCount(0, 'data.groups');

        // someone else's group or share is not found
        $t = $this->livePost(30);
        $share = $this->shareFor($g, $t, ['status' => 'review', 'dueAt' => now('Asia/Manila')->addHour()]);
        $this->actingAs($other)->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'pause'])->assertStatus(404);
        $save($other, ['id' => $g->id, 'name' => 'Mine now'])->assertStatus(404);
        $this->actingAs($other)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'skip'])->assertStatus(404);
        $this->assertSame(['active', 'Farm Tech PH', 'review'], [$g->fresh()->status, $g->fresh()->name, $share->fresh()->status]);

        // edit, the queue's buttons
        $save($admin, ['id' => $g->id, 'name' => 'Farm Tech Philippines', 'notes' => 'Tips only.'])->assertOk();
        $this->assertSame(['Farm Tech Philippines', 'Tips only.'], [$g->fresh()->name, $g->fresh()->notes]);
        $g->update(['membership' => 'member', 'checkedAt' => now('Asia/Manila')]);
        $res = $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'approve', 'text' => 'Mga ka-farmer, tingnan ninyo ito.'])->assertOk()
            ->assertJsonPath('data.status', 'ready')->assertJsonPath('data.text', 'Mga ka-farmer, tingnan ninyo ito.');
        $this->assertTrue($share->fresh()->dueAt->gt(now('Asia/Manila')));
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'save', 'text' => 'Edited words.'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertSame('Edited words.', $share->fresh()->text);
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'skip'])->assertOk()->assertJsonPath('data.status', 'skipped');
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'now', 'text' => 'Edited words.'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertTrue($share->fresh()->dueAt->lte(now('Asia/Manila')));
        $this->actingAs($admin)->postJson(route('studio-groups.share'), ['id' => $share->id, 'action' => 'fly'])->assertStatus(422);
        $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk()->assertJsonPath('data.queue.0.id', $share->id)->assertJsonPath('data.queue.0.groupName', 'Farm Tech Philippines');

        // pause skips what is planned; resume checks the group again
        $this->actingAs($admin)->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'pause'])->assertOk();
        $this->assertSame(['paused', 'skipped'], [$g->fresh()->status, $share->fresh()->status]);
        $this->actingAs($admin)->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'resume'])->assertOk();
        $this->assertSame(['active', null], [$g->fresh()->status, $g->fresh()->checkedAt]);

        // settings
        $settings = fn (array $over = []) => $this->actingAs($admin)->postJson(route('studio-groups.settings'), array_merge([
            'groupsEnabled' => 1, 'groupsDailyMax' => 2, 'groupsGapDays' => 10, 'groupsReviewFirst' => 1, 'groupsLink' => 0, 'groupsMinGapMinutes' => 90, 'metricsDays' => '7, 1,3',
        ], $over));
        $settings()->assertOk()->assertJsonPath('data.metricsDays', [1, 3, 7]);
        $s = StudioShareSetting::forUser($admin->id)->sole();
        $this->assertSame([true, 2, 10, true, false, 90, '1,3,7'], [$s->groupsEnabled, $s->groupsDailyMax, $s->groupsGapDays, $s->groupsReviewFirst, $s->groupsLink, $s->groupsMinGapMinutes, $s->metricsDays]);
        $settings(['groupsDailyMax' => 11])->assertStatus(422);
        $settings(['groupsMinGapMinutes' => 5])->assertStatus(422);
        $settings(['metricsDays' => 'abc'])->assertStatus(422);
        $settings(['metricsDays' => '0,99'])->assertStatus(422);

        // remove
        $this->actingAs($admin)->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $g->fresh()->delete_status);
        $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk()->assertJsonCount(1, 'data.groups');
    }

    /** 2026-12-08: "for the fb groups, no need to ask me for approval, just allow it". */
    public function test_switching_approval_off_releases_the_waiting_group_shares_and_new_admins_start_without_it(): void
    {
        $s = $this->paired(['groupsReviewFirst' => true]);
        $t = $this->livePost(30);
        $waiting = $this->shareFor($this->group(), $t, ['status' => 'review', 'dueAt' => now('Asia/Manila')->addHours(2)]);
        $aiFailed = $this->shareFor($this->group(), $t, ['status' => 'review', 'text' => 'https://anee.io/go', 'lastError' => 'The AI could not write the words: busy. Write them here, then approve.']);
        $notMember = $this->shareFor($this->group('not_member'), $t, ['status' => 'review']);

        $this->actingAs($this->admin())->postJson(route('studio-groups.settings'), ['groupsEnabled' => 1, 'groupsDailyMax' => 3, 'groupsGapDays' => 7, 'groupsMinGapMinutes' => 60, 'groupsLink' => 0])
            ->assertOk()->assertJsonPath('data.reviewFirst', false)->assertJsonPath('message', fn ($m) => str_contains($m, 'The 1 share waiting for your OK will go out on their own.'));
        $this->assertSame('ready', $waiting->fresh()->status);
        $this->assertSame(now('Asia/Manila')->addHours(2)->format('Y-m-d H:i'), $waiting->fresh()->dueAt->format('Y-m-d H:i'), 'keeps its planned time');
        $this->assertSame(['review', 'review'], [$aiFailed->fresh()->status, $notMember->fresh()->status], 'no words yet / not a member: still waits');

        // the one-time switch for admins who had it on
        $s->fresh()->update(['groupsReviewFirst' => true]);
        $again = $this->shareFor($this->group(), $t, ['status' => 'review', 'dueAt' => now('Asia/Manila')->addHours(3)]);
        (require base_path('database/migrations/2026_12_08_200000_studio_group_shares_without_asking.php'))->up();
        $this->assertFalse((bool) $s->fresh()->groupsReviewFirst);
        $this->assertSame('ready', $again->fresh()->status);

        // a new admin's settings start without asking for groups (profile shares still ask)
        $fresh = StudioShareSetting::for($this->admin('second@example.test')->id)->fresh();
        $this->assertSame([false, true], [StudioGroupShares::cfg($fresh)['reviewFirst'], (bool) $fresh->reviewFirst]);
    }
}
