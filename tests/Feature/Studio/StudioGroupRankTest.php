<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioGroupRank;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;

/**
 * 2026-12-15, the user: "for the studio sharing in groups, if the group does not
 * allow your post to be posted, or not much interaction, i want you to
 * automatically rank the groups and prioritize those groups with higher
 * interactions and allows posting. we still need to experiment of course on new
 * groups". StudioGroupRank: the score, the order groups are picked in (with a
 * part kept for groups being tested), resting, the admin's overrides, and the
 * FB Groups page.
 */
class StudioGroupRankTest extends StudioTestCase
{
    private string $key = '';

    private int $n = 0;

    protected function tearDown(): void
    {
        StudioGroupRank::useRandom(null);
        parent::tearDown();
    }

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io.', 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false], $over));
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    private function api(string $method, string $path, array $body = [], ?string $key = null)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . ($key ?? $this->key), 'X-Agent-Version' => '1.6.0'])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [], ?string $key = null)
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []), $key);
    }

    private function group(array $over = [], ?int $brandId = null): StudioFbGroup
    {
        $id = (string) (880100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $brandId ?? $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'member', 'checkedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active',
        ], $over));
    }

    /**
     * A past share and how it went: live (with reactions + comments + shares = $e when given), declined, removed,
     * pending, cannot_post, or failed (on our side).
     */
    private function outcome(StudioFbGroup $g, string $kind, float $daysAgo, ?int $e = null, array $over = []): StudioGroupShare
    {
        $at = now('Asia/Manila')->subSeconds((int) round($daysAgo * 86400));
        $row = ['usersId' => $g->usersId, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postUrl' => 'https://www.facebook.com/111_' . (5000 + $this->n++),
            'text' => 'Words ' . $this->n, 'dueAt' => $at, 'startedAt' => $at, 'sharedAt' => $at, 'delete_status' => 'active'];
        $row += match ($kind) {
            'live' => ['status' => 'published', 'publishedAt' => $at],
            'removed' => ['status' => 'published', 'publishedAt' => $at, 'removedAt' => $at->copy()->addDay()],
            'declined' => ['status' => 'declined'],
            'pending' => ['status' => 'pending'],
            'cannot_post' => ['status' => 'failed', 'errorCode' => 'cannot_post', 'lastError' => 'Facebook did not let you post in this group.'],
            'failed' => ['status' => 'failed', 'errorCode' => 'needs_you', 'lastError' => 'The extension needs you.'],
        };
        if ($e !== null) {
            $row['metrics'] = ['reactions' => $e, 'comments' => 0, 'shares' => 0, 'readAt' => $at->format('Y-m-d H:i:s')];
            $row['metricsReads'] = 1;
        }

        return StudioGroupShare::create(array_merge($row, $over));
    }

    private function w(float $days): float
    {
        return pow(0.5, $days / 30);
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

    // ------------------------------------------------------------------

    public function test_the_score_is_approval_times_one_plus_interactions_with_recent_shares_counting_more(): void
    {
        $a = $this->group();
        foreach ([1, 2, 3] as $d) {
            $this->outcome($a, 'live', $d, 8);
        }
        $this->outcome($a, 'declined', 4);
        $b = $this->group();
        $this->outcome($b, 'live', 1, 0);
        $this->outcome($b, 'live', 2, 0);
        // these do not count: on its way, waiting less than a week for the admins, failed on our side, someone else's
        $this->outcome($a, 'pending', 2);
        $this->outcome($a, 'failed', 1);
        StudioGroupShare::create(['usersId' => $a->usersId, 'brandId' => $a->brandId, 'groupId' => $a->id, 'postUrl' => 'https://www.facebook.com/1_9', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->addHour(), 'delete_status' => 'active']);

        $out = StudioGroupRank::recompute($this->admin()->id);

        // the fair start for A's interactions: its OTHER groups' average per live share (B's two with 0), itself starting from 1 as if 3 shares got 1
        $liveA = $this->w(1) + $this->w(2) + $this->w(3);
        $mu = (0 + 3 * 1) / ($this->w(1) + $this->w(2) + 3);
        $p = ($liveA + 2) / ($liveA + $this->w(4) + 3);
        $i = (8 * $liveA + 2 * $mu) / ($liveA + 2);
        $a->refresh();
        $this->assertEqualsWithDelta($p, $a->rankApproval, 0.0001);
        $this->assertEqualsWithDelta($i, $a->rankInteraction, 0.01);
        $this->assertEqualsWithDelta($p * (1 + $i), $a->rankScore, 0.0001);
        $this->assertEqualsWithDelta($p * (1 + $i), $out[$a->id]['score'], 0.0001);
        $this->assertSame(['results' => 4, 'live' => 3, 'blocked' => 1, 'declined' => 1, 'waiting' => 1, 'measured' => 3, 'interactions' => 24, 'avg' => 8],
            array_intersect_key($a->rankStats, array_flip(['results', 'live', 'blocked', 'declined', 'waiting', 'measured', 'interactions', 'avg'])));
        $this->assertSame('top', $a->rankStanding);
        $this->assertSame('testing', $b->fresh()->rankStanding, 'two results: still being tested');
        $this->assertSame([1, 2], [$a->rankPos, $b->fresh()->rankPos]);

        // a group with nothing yet starts from the fair guess: 2 of 3 up, the company's average interactions
        $new = $this->group();
        StudioGroupRank::recompute($this->admin()->id);
        $new->refresh();
        $this->assertEqualsWithDelta(2 / 3, $new->rankApproval, 0.0001);
        $all = (8 * $liveA + 3) / ($liveA + $this->w(1) + $this->w(2) + 3);
        $this->assertEqualsWithDelta($all, $new->rankInteraction, 0.01, 'every other group\'s live shares (5 with numbers)');
        $this->assertSame('testing', $new->rankStanding);

        // the page's words for it
        $view = StudioGroupRank::view($a->fresh());
        $this->assertSame(['Top group', 'bg-success', 'bx-trophy', 75, 3, 4], [$view['standingLabel'], $view['standingClass'], $view['standingIcon'], $view['approvalRaw'], $view['live'], $view['results']]);
    }

    public function test_recent_results_count_more_and_one_result_never_makes_or_breaks_a_group(): void
    {
        // the same kind of results, months apart: recent declines weigh more than old ones
        $oldDeclines = $this->group();
        foreach ([90, 85, 80] as $d) {
            $this->outcome($oldDeclines, 'declined', $d);
        }
        $this->outcome($oldDeclines, 'live', 2);
        $this->outcome($oldDeclines, 'live', 1);
        $recentDeclines = $this->group();
        $this->outcome($recentDeclines, 'live', 85);
        $this->outcome($recentDeclines, 'live', 80);
        $this->outcome($recentDeclines, 'declined', 2);
        $this->outcome($recentDeclines, 'declined', 1);
        // one decline: half, not zero; one lucky share: well under its 60
        $oneDecline = $this->group();
        $this->outcome($oneDecline, 'declined', 1);
        $oneLucky = $this->group();
        $this->outcome($oneLucky, 'live', 1, 60);

        StudioGroupRank::recompute($this->admin()->id);

        $this->assertGreaterThan(0.7, $oldDeclines->fresh()->rankApproval, '2 of 5 went up, but the 3 declines are 3 months old');
        $this->assertLessThan(0.45, $recentDeclines->fresh()->rankApproval, '2 of 4 went up, but the 2 declines are this week');
        $this->assertEqualsWithDelta(2 / (3 + $this->w(1)), $oneDecline->fresh()->rankApproval, 0.0001);
        $this->assertSame('testing', $oneDecline->fresh()->rankStanding);
        $this->assertNull($oneDecline->fresh()->restedUntil);
        $lucky = $oneLucky->fresh();
        $this->assertLessThan(30, $lucky->rankInteraction);
        $this->assertGreaterThan(15, $lucky->rankInteraction);
        $this->assertEqualsWithDelta((2 + $this->w(1)) / (3 + $this->w(1)), $lucky->rankApproval, 0.0001);
        $this->assertSame('testing', $lucky->rankStanding);
    }

    public function test_link_clicks_count_as_interaction_and_a_group_added_again_keeps_its_history(): void
    {
        // a live share with a tracked link and no numbers read: its clicks are its interactions once a day old
        $g = $this->group();
        $share = $this->outcome($g, 'live', 2);
        StudioShortLink::create(['code' => 'abc123', 'usersId' => $g->usersId, 'brandId' => $g->brandId, 'groupShareId' => $share->id, 'channel' => 'group',
            'originalUrl' => 'https://anee.io/', 'targetUrl' => 'https://anee.io/?utm_source=facebook', 'clicks' => 3, 'uniqueClicks' => 2, 'delete_status' => 'active']);
        $fresh = $this->outcome($g, 'live', 0.2);
        StudioShortLink::create(['code' => 'abc124', 'usersId' => $g->usersId, 'brandId' => $g->brandId, 'groupShareId' => $fresh->id, 'channel' => 'group',
            'originalUrl' => 'https://anee.io/', 'targetUrl' => 'https://anee.io/', 'clicks' => 0, 'uniqueClicks' => 0, 'delete_status' => 'active']);
        // numbers read plus clicks add up
        $both = $this->outcome($g, 'live', 3, 4);
        StudioShortLink::create(['code' => 'abc125', 'usersId' => $g->usersId, 'brandId' => $g->brandId, 'groupShareId' => $both->id, 'channel' => 'group',
            'originalUrl' => 'https://anee.io/', 'targetUrl' => 'https://anee.io/', 'clicks' => 2, 'uniqueClicks' => 2, 'delete_status' => 'active']);

        // removed from the list and added again (same Facebook group, same company): its shares still count;
        // the same group on another company's list has its own score
        $old = $this->group(['fbGroupId' => '4455', 'url' => 'https://www.facebook.com/groups/4455/']);
        $this->outcome($old, 'declined', 5);
        $this->outcome($old, 'declined', 4);
        $old->update(['delete_status' => 'deleted']);
        $again = $this->group(['fbGroupId' => '4455', 'url' => 'https://www.facebook.com/groups/4455/']);
        $this->outcome($again, 'declined', 1);
        $other = $this->group(['fbGroupId' => '4455', 'url' => 'https://www.facebook.com/groups/4455/'], $this->brand('dragonscalegames')->id);
        // another admin's shares in "the same" group never count
        $stranger = $this->admin('other@example.test');
        $theirs = StudioFbGroup::create(['usersId' => $stranger->id, 'brandId' => $this->brand()->id, 'name' => 'Theirs', 'url' => 'https://www.facebook.com/groups/4455/',
            'fbGroupId' => '4455', 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
        $this->outcome($theirs, 'live', 1, 100);

        StudioGroupRank::recompute($this->admin()->id);

        $st = $g->fresh()->rankStats;
        $this->assertSame([3, 2, 9, 5], [$st['live'], $st['measured'], $st['interactions'], $st['clicks']], '3 clicks + (4 + 2); the share an hour old is not measured yet');
        $this->assertSame([3, 3, 'rested'], [$again->fresh()->rankStats['results'], $again->fresh()->rankStats['declined'], $again->fresh()->rankStanding], 'three declines in a row, two of them on the old row');
        $this->assertSame(0, $other->fresh()->rankStats['results']);
        $this->assertNull($theirs->fresh()->rankAt, 'only this admin\'s groups were worked out');
    }

    public function test_groups_are_picked_proven_first_with_a_part_kept_for_groups_being_tested(): void
    {
        $g = fn (string $name, array $over) => $this->group(['name' => $name] + $over);
        $top = ['rankStanding' => 'top'];
        $p1 = $g('P1', $top + ['rankScore' => 3.0]);
        $p2 = $g('P2', $top + ['rankScore' => 2.0]);
        $p3 = $g('P3', ['rankStanding' => 'mixed', 'rankScore' => 1.5]);
        $p4 = $g('P4', $top + ['rankScore' => 1.0]);
        $t1 = $g('T1', ['rankStanding' => 'testing', 'rankScore' => 2.4, 'rankStats' => ['a' => 2, 'b' => 0, 'w' => 2, 'e' => 6, 'mu' => 1]]);
        $t2 = $g('T2', ['rankStanding' => 'testing', 'rankScore' => 0.6, 'rankStats' => ['a' => 1, 'b' => 1, 'w' => 1, 'e' => 2, 'mu' => 1]]);
        $low = $g('L', ['rankStanding' => 'low', 'rankScore' => 2.5]);
        $rested = $g('R', ['rankStanding' => 'rested', 'rankScore' => 4.0, 'restedUntil' => now('Asia/Manila')->addDays(10), 'restReason' => '3 in a row declined by the group\'s admins']);
        $never = $g('N', $top + ['rankScore' => 5.0, 'rankMode' => 'never']);
        $always = $g('A', ['rankStanding' => 'mixed', 'rankScore' => 0.5, 'rankMode' => 'always']);
        $all = StudioFbGroup::orderBy('id')->get();

        // a round of 4 with 25 %: 1 explore slot; "always" first, then the 2 best tested, the slot, the rest
        StudioGroupRank::useRandom(StudioGroupRank::seeded(7));
        $order = StudioGroupRank::order($all, 4, 25)->pluck('name')->all();
        $this->assertSame(['A', 'P1', 'P2'], array_slice($order, 0, 3));
        $this->assertContains($order[3], ['T1', 'T2'], 'the explore slot goes to a group being tested');
        $this->assertSame(['P3', 'P4'], array_slice($order, 4, 2), 'then the other tested groups by score');
        $this->assertSame(array_values(array_diff(['T1', 'T2'], [$order[3]])), [$order[6]]);
        $this->assertSame('L', $order[7], 'low interaction last, even with a better score than P2');
        $this->assertNotContains('R', $order, 'rested');
        $this->assertNotContains('N', $order, 'never shared');
        $this->assertCount(8, $order);

        // with no explore part, the tested ones fill the round; groups being tested still come before low interaction
        $this->assertSame(['A', 'P1', 'P2', 'P3', 'P4'], array_slice(StudioGroupRank::order($all, 4, 0)->pluck('name')->all(), 0, 5));
        // a rested group a post named in the composer stays in (with the groups being tested)
        $kept = StudioGroupRank::order($all, 4, 0, fn ($x) => $x->id === $rested->id)->pluck('name')->all();
        $this->assertContains('R', $kept);
        $this->assertNotContains('N', $kept);

        // the same seed gives the same order (tests and replays are repeatable)
        StudioGroupRank::useRandom(StudioGroupRank::seeded(11));
        $first = StudioGroupRank::order($all, 4, 25)->pluck('name')->all();
        StudioGroupRank::useRandom(StudioGroupRank::seeded(11));
        $this->assertSame($first, StudioGroupRank::order($all, 4, 25)->pluck('name')->all());

        // Thompson sampling: the more promising group being tested (2 of 2 up, 3 interactions each) usually wins the slot;
        // the other (1 of 2 up, 2 interactions) still gets a turn now and then
        StudioGroupRank::useRandom(StudioGroupRank::seeded(42));
        $wins = ['T1' => 0, 'T2' => 0];
        for ($k = 0; $k < 300; $k++) {
            $wins[StudioGroupRank::order($all, 4, 25)->pluck('name')->all()[3]]++;
        }
        $this->assertGreaterThan(200, $wins['T1']);
        $this->assertGreaterThan(20, $wins['T2']);

        // the explore part is a fraction rounded at random: 3 × 20 % = 0.6 slots a round on average
        $this->assertSame(1, StudioGroupRank::exploreSlots(5, 20));
        $this->assertSame(0, StudioGroupRank::exploreSlots(4, 0));
        $this->assertSame(1, StudioGroupRank::exploreSlots(2, 50));
        $this->assertSame(2, StudioGroupRank::exploreSlots(4, 99), 'at most 50 %');
        StudioGroupRank::useRandom(StudioGroupRank::seeded(3));
        $sum = 0;
        for ($k = 0; $k < 2000; $k++) {
            $sum += StudioGroupRank::exploreSlots(3, 20);
        }
        $this->assertEqualsWithDelta(0.6, $sum / 2000, 0.05);
    }

    public function test_the_planner_shares_to_the_best_groups_first_and_keeps_trying_new_ones(): void
    {
        $s = $this->paired(['groupsDailyMax' => 2, 'groupsMinGapMinutes' => 60, 'groupsGapDays' => 7, 'groupsExplorePct' => 0]);
        $this->livePost(5);
        $best = $this->group(['name' => 'Best']);
        $good = $this->group(['name' => 'Good']);
        $quiet = $this->group(['name' => 'Quiet']);
        $blocks = $this->group(['name' => 'Blocks']);
        $mine = $this->group(['name' => 'Mine', 'rankMode' => 'never']);
        $newcomer = $this->group(['name' => 'Newcomer']);
        foreach ([10, 20, 30, 40] as $d) {
            $this->outcome($best, 'live', $d, 12);
            $this->outcome($good, 'live', $d, 4);
            $this->outcome($quiet, 'live', $d, 0);
            $this->outcome($mine, 'live', $d, 50);
        }
        foreach ([10, 20, 30] as $d) {
            $this->outcome($blocks, 'declined', $d);
        }

        $this->assertSame(2, StudioGroupShares::plan());
        $this->assertEqualsCanonicalizing([$best->id, $good->id], StudioGroupShare::where('status', 'writing')->pluck('groupId')->all(), 'no explore part: the two best');
        $this->assertSame('rested', $blocks->fresh()->rankStanding);
        $this->assertSame('low', $quiet->fresh()->rankStanding);
        $this->assertSame('testing', $newcomer->fresh()->rankStanding);

        // half of each round for groups being tested: the best tested group and the newcomer
        StudioGroupShare::where('status', 'writing')->delete();
        $s->update(['groupsExplorePct' => 50]);
        StudioGroupRank::useRandom(StudioGroupRank::seeded(5));
        $this->assertSame(2, StudioGroupShares::plan());
        $this->assertEqualsCanonicalizing([$best->id, $newcomer->id], StudioGroupShare::where('status', 'writing')->pluck('groupId')->all());

        // the day's limit and the days between shares still hold: tomorrow the best is on its 7-day gap
        StudioGroupShare::where('status', 'writing')->update(['status' => 'published', 'startedAt' => now('Asia/Manila'), 'sharedAt' => now('Asia/Manila'), 'publishedAt' => now('Asia/Manila')]);
        $this->assertSame(0, StudioGroupShares::plan(), 'the day\'s two are done');
        $this->travelTo(Carbon::parse('2026-11-26 00:30:00', 'Asia/Manila'));
        $s->update(['groupsExplorePct' => 0]);
        $this->assertSame(2, StudioGroupShares::plan());
        $next = StudioGroupShare::where('status', 'writing')->pluck('groupId')->all();
        $this->assertNotContains($best->id, $next);
        $this->assertNotContains($newcomer->id, $next);
        $this->assertContains($good->id, $next);
        $this->assertNotContains($blocks->id, $next, 'rested');
        $this->assertNotContains($mine->id, $next, 'never shared, whatever its numbers');
    }

    public function test_a_group_that_keeps_blocking_posts_rests_for_30_days_then_is_tried_again(): void
    {
        $this->paired();
        $t = $this->livePost(30);
        $g = $this->group();
        $this->outcome($g, 'declined', 5);
        $this->outcome($g, 'declined', 3);
        $checked = $this->outcome($g, 'pending', 2, null, ['nextCheckAt' => now('Asia/Manila')->subMinute()]);
        $planned = StudioGroupShare::create(['usersId' => $g->usersId, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'postUrl' => $t->externalUrl, 'text' => 'Mga ka-farmer...', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->addHours(3), 'delete_status' => 'active']);
        StudioGroupRank::recompute($this->admin()->id);
        $this->assertSame('testing', $g->fresh()->rankStanding, 'two declines and one still waiting');

        // the extension finds the third declined: the result changes the score at once, and the group rests
        $this->report('gc-' . $checked->id, true, ['state' => 'declined'])->assertOk();
        $g->refresh();
        $this->assertSame('rested', $g->rankStanding);
        $this->assertSame(now('Asia/Manila')->addDays(30)->format('Y-m-d H:i'), $g->restedUntil->format('Y-m-d H:i'));
        $this->assertSame('3 in a row declined by the group\'s admins', $g->restReason);
        $this->assertNull($g->rankPos);
        $this->assertSame('skipped', $planned->fresh()->status);
        $this->assertStringContainsString('rested for 30 days', $planned->fresh()->lastError);
        $view = StudioGroupRank::view($g);
        $this->assertSame(['rested', 'Rested: declines posts (until Dec 25)', 'bg-danger', 'bx-bed'], [$view['standing'], $view['standingLabel'], $view['standingClass'], $view['standingIcon']]);
        $this->assertSame(0, StudioGroupShares::plan(), 'a rested group is not planned');

        // 30 days later it is tried again ("back from a rest"), and its next results decide
        $this->travelTo(now('Asia/Manila')->addDays(30)->addHour());
        $this->livePost(10);
        $this->assertSame(1, StudioGroupShares::plan());
        $this->assertSame('testing', $g->fresh()->rankStanding);
        $this->assertSame('Being tested (back from a rest)', StudioGroupRank::view($g->fresh())['standingLabel']);
        StudioGroupShare::where('status', 'writing')->update(['status' => 'skipped']);
        $this->outcome($g, 'live', 0.01);
        StudioGroupRank::recompute($this->admin()->id);
        $this->assertSame([1, 1, 'testing'], [$g->fresh()->rankStats['trial'], $g->fresh()->rankStats['trialLive'], $g->fresh()->rankStanding], 'only results since it came back count for resting');
    }

    public function test_few_posts_going_up_removed_posts_week_old_pending_ones_and_facebook_refusals_count_against_a_group(): void
    {
        $this->paired();
        // under 25 % went up after 6 results (never 3 held back in a row at the end)
        $few = $this->group();
        foreach ([['declined', 30], ['declined', 25], ['declined', 20], ['live', 15], ['declined', 10], ['declined', 5]] as [$k, $d]) {
            $this->outcome($few, $k, $d);
        }
        // a pending share older than a week counts as held back; a younger one does not count yet
        $slow = $this->group();
        $this->outcome($slow, 'pending', 9);
        $this->outcome($slow, 'pending', 3);
        $this->outcome($slow, 'live', 2);
        StudioGroupRank::recompute($this->admin()->id);
        $this->assertSame(['rested', 'few posts go up (1 of 6)'], [$few->fresh()->rankStanding, $few->fresh()->restReason]);
        $this->assertSame('Rested: few posts go up (until Dec 25)', StudioGroupRank::view($few->fresh())['standingLabel']);
        $this->assertSame([2, 1, 1, 1], [$slow->fresh()->rankStats['results'], $slow->fresh()->rankStats['stale'], $slow->fresh()->rankStats['waiting'], $slow->fresh()->rankStats['live']]);

        // a post that went up and is gone when its numbers are read: removed (counts against the group)
        $g = $this->group();
        $gone = $this->outcome($g, 'live', 2, null, ['permalink' => 'https://www.facebook.com/groups/1/posts/2/', 'nextMetricsAt' => now('Asia/Manila')->subMinute()]);
        $this->report('pm-g' . $gone->id, false, [], ['code' => 'post_missing', 'message' => 'Facebook says this post is not available.'])->assertOk();
        $gone->refresh();
        $this->assertNotNull($gone->removedAt);
        $this->assertSame([1, 0, 1], [$g->fresh()->rankStats['removed'], $g->fresh()->rankStats['live'], $g->fresh()->rankStats['blocked']]);

        // Facebook did not let you post: the reason is kept on the share and counts; our own failures do not
        $refused = $this->group();
        $t = $this->livePost(30);
        $share = StudioGroupShare::create(['usersId' => $refused->usersId, 'brandId' => $refused->brandId, 'groupId' => $refused->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'postUrl' => $t->externalUrl, 'text' => 'Words.', 'status' => 'sharing', 'dueAt' => now('Asia/Manila'), 'startedAt' => now('Asia/Manila'), 'delete_status' => 'active']);
        $this->report('gs-' . $share->id, false, [], ['code' => 'cannot_post', 'message' => 'Posting is off in this group.'])->assertOk();
        $this->assertSame(['failed', 'cannot_post'], [$share->fresh()->status, $share->fresh()->errorCode]);
        $this->assertSame(1, $refused->fresh()->rankStats['cannotPost']);
        $ours = StudioGroupShare::create(['usersId' => $refused->usersId, 'brandId' => $refused->brandId, 'groupId' => $refused->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'postUrl' => $t->externalUrl, 'text' => 'Words 2.', 'status' => 'sharing', 'dueAt' => now('Asia/Manila'), 'startedAt' => now('Asia/Manila'), 'attempts' => 3, 'delete_status' => 'active']);
        $this->report('gs-' . $ours->id, false, [], ['code' => 'needs_you', 'message' => 'Facebook asked something.'])->assertOk();
        $this->assertSame('needs_you', $ours->fresh()->errorCode);
        $this->assertSame(1, $refused->fresh()->rankStats['results'], 'needs_you is not the group\'s doing');

        // failures saved before this change are read from their words by the migration
        $legacy = StudioGroupShare::create(['usersId' => $refused->usersId, 'brandId' => $refused->brandId, 'groupId' => $refused->id, 'postUrl' => 'https://www.facebook.com/1_2',
            'status' => 'failed', 'lastError' => 'Facebook did not let you post in this group. No box.', 'delete_status' => 'active']);
        (require base_path('database/migrations/2026_12_15_210000_studio_group_ranking.php'))->up();
        $this->assertSame('cannot_post', $legacy->fresh()->errorCode);
    }

    public function test_numbers_the_extension_reads_feed_the_score_and_only_the_owner_can_report_them(): void
    {
        $this->paired(['metricsDays' => '1,3,7']);
        $g = $this->group();
        $quiet = $this->group();
        foreach ([3, 4] as $d) {
            $this->outcome($quiet, 'live', $d, 1);
        }
        $share = $this->outcome($g, 'live', 1.01, null, ['permalink' => 'https://www.facebook.com/groups/5/posts/6/', 'nextMetricsAt' => now('Asia/Manila')->subMinute()]);
        StudioGroupRank::recompute($this->admin()->id);
        $before = (float) $g->fresh()->rankInteraction;

        // someone else's extension cannot report this share's numbers
        $stranger = StudioShareSetting::for($this->admin('other@example.test')->id);
        $theirKey = $stranger->issueAgentToken();
        $this->report('pm-g' . $share->id, true, ['reactions' => 999], [], $theirKey)->assertStatus(404);
        $this->report('pm-x' . $share->id, true, ['reactions' => 5])->assertStatus(422);
        $this->assertNull($share->fresh()->metrics);

        $this->report('pm-g' . $share->id, true, ['reactions' => 40, 'comments' => 6, 'shares' => 2, 'views' => '900'])->assertOk();
        $g->refresh();
        $this->assertSame([1, 48], [$g->rankStats['measured'], $g->rankStats['interactions']], 'reactions + comments + shares (views are not interactions)');
        $this->assertGreaterThan($before, (float) $g->rankInteraction);
        $this->assertGreaterThan((float) $quiet->fresh()->rankInteraction, (float) $g->rankInteraction);
    }

    public function test_low_interaction_groups_move_down_and_stay_on_the_list(): void
    {
        $low = $this->group();
        foreach ([2, 4, 6] as $d) {
            $this->outcome($low, 'live', $d, 0);
        }
        $ok = $this->group();
        foreach ([2, 4, 6] as $d) {
            $this->outcome($ok, 'live', $d, 3);
        }
        StudioGroupRank::recompute($this->admin()->id);
        $this->assertSame(['low', 'top'], [$low->fresh()->rankStanding, $ok->fresh()->rankStanding]);
        $this->assertSame(['Low interaction', 'bx-trending-down'], [StudioGroupRank::view($low->fresh())['standingLabel'], StudioGroupRank::view($low->fresh())['standingIcon']]);
        $this->assertSame([2, 1], [$low->fresh()->rankPos, $ok->fresh()->rankPos]);
        $this->assertSame('active', $low->fresh()->status);
        $this->assertNull($low->fresh()->restedUntil, 'posts go up there: it is never rested for low interaction');
    }

    public function test_the_admin_can_always_include_never_share_or_reset_a_group(): void
    {
        $this->paired();
        $admin = $this->admin();
        $t = $this->livePost(30);
        $g = $this->group();
        foreach ([9, 8, 7] as $d) {
            $this->outcome($g, 'declined', $d);
        }
        StudioGroupRank::recompute($admin->id);
        $this->assertSame('rested', $g->fresh()->rankStanding);
        $act = fn (string $what, ?StudioFbGroup $x = null, $as = null) => $this->actingAs($as ?: $admin)->postJson(route('studio-groups.action'), ['id' => ($x ?: $g)->id, 'action' => $what]);

        // always: the rest ends, it is never rested again, and it comes first
        $act('rank_always')->assertOk()->assertJsonPath('data.rankMode', 'always')->assertJsonPath('data.standing', 'testing');
        $this->outcome($g, 'declined', 0.5);
        $this->outcome($g, 'declined', 0.4);
        $this->outcome($g, 'declined', 0.3);
        StudioGroupRank::recompute($admin->id);
        $this->assertNotSame('rested', $g->fresh()->rankStanding);
        $best = $this->group(['rankStanding' => 'top', 'rankScore' => 9]);
        $this->assertSame($g->id, StudioGroupRank::order(StudioFbGroup::active()->whereIn('id', [$g->id, $best->id])->get(), 2, 0)->first()->id);

        // never: planned shares are skipped, never planned again
        $planned = StudioGroupShare::create(['usersId' => $admin->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'postUrl' => $t->externalUrl, 'text' => 'Words.', 'status' => 'ready', 'dueAt' => now('Asia/Manila')->addHours(2), 'delete_status' => 'active']);
        $act('rank_never')->assertOk()->assertJsonPath('data.rankMode', 'never')->assertJsonPath('message', fn ($m) => str_contains($m, 'never be shared to'));
        $this->assertSame('skipped', $planned->fresh()->status);
        $best->update(['rankMode' => 'never']);
        $this->assertSame(0, StudioGroupShares::plan());

        // reset: earlier shares stop counting, a rest ends, tested again from the fair start
        $act('rank_auto')->assertOk()->assertJsonPath('data.rankMode', 'auto');
        $g->update(['restedAt' => now('Asia/Manila'), 'restedUntil' => now('Asia/Manila')->addDays(20), 'restReason' => '3 in a row declined by the group\'s admins']);
        $act('rank_reset')->assertOk()->assertJsonPath('data.standing', 'testing')->assertJsonPath('data.results', 0)->assertJsonPath('data.approval', 67);
        $g->refresh();
        $this->assertSame([null, 0], [$g->restedUntil, $g->rankStats['results']]);
        $this->assertNotNull($g->rankResetAt);
        // a week on (the days between shares to a group still hold), with a new Page post: shared to again
        $this->travelTo(now('Asia/Manila')->addDays(8)->setTime(9, 0));
        $this->livePost(10);
        $this->assertSame(1, StudioGroupShares::plan(), 'shared to again');
        $this->assertSame($g->id, StudioGroupShare::where('status', 'writing')->sole()->groupId);

        // someone else's group, a made-up choice
        $act('rank_never', null, $this->admin('other@example.test'))->assertStatus(404);
        $act('rank_sometimes')->assertStatus(422);
        $this->assertSame('auto', $g->fresh()->rankMode);
    }

    public function test_the_groups_page_shows_rank_standing_and_how_groups_are_ranked(): void
    {
        $this->paired();
        $admin = $this->admin();
        $top = $this->group(['name' => 'Farm Tech PH']);
        foreach ([2, 4, 6] as $d) {
            $this->outcome($top, 'live', $d, 5);
        }
        $rested = $this->group(['name' => 'Strict Admins']);
        foreach ([3, 2, 1] as $d) {
            $this->outcome($rested, 'declined', $d);
        }
        $this->group(['name' => 'Just Joined']);

        $this->actingAs($admin)->get(route('studio-groups.index'))->assertOk()
            ->assertSee('How groups are ranked')->assertSee('In one sentence:')->assertSee('the chance a share goes up in the group times (1 + the reactions, comments, shares and link clicks')
            ->assertSee('Shares for groups being tested (%)')->assertSee('id="sgRankModal"', false)->assertSee('Reset the score')
            ->assertSee('data-sort="rank"', false)->assertSee('Never share')->assertSee('Always include');

        $data = $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk();
        $rows = collect($data->json('data.groups'))->keyBy('title');
        $this->assertSame([1, 'top', 'Top group', 100, 3, 5.0], [$rows['Farm Tech PH']['rank']['rank'], $rows['Farm Tech PH']['rank']['standing'], $rows['Farm Tech PH']['rank']['standingLabel'],
            $rows['Farm Tech PH']['rank']['approvalRaw'], $rows['Farm Tech PH']['rank']['live'], (float) $rows['Farm Tech PH']['rank']['avg']]);
        $this->assertSame([null, 'rested', 'Rested: declines posts (until Dec 25)'], [$rows['Strict Admins']['rank']['rank'], $rows['Strict Admins']['rank']['standing'], $rows['Strict Admins']['rank']['standingLabel']]);
        $this->assertSame(['testing', 'Being tested', 2], [$rows['Just Joined']['rank']['standing'], $rows['Just Joined']['rank']['standingLabel'], $rows['Just Joined']['rank']['rank']]);
        $data->assertJsonPath('data.settings.explorePct', 20);

        // the explore part is a setting (0-50); left out, it keeps its value
        $settings = fn (array $over = []) => $this->actingAs($admin)->postJson(route('studio-groups.settings'), array_merge([
            'groupsEnabled' => 1, 'groupsDailyMax' => 3, 'groupsGapDays' => 7, 'groupsMinGapMinutes' => 60, 'metricsDays' => '1,3,7',
        ], $over));
        $settings(['groupsExplorePct' => 35])->assertOk()->assertJsonPath('data.explorePct', 35);
        $settings()->assertOk()->assertJsonPath('data.explorePct', 35);
        $settings(['groupsExplorePct' => 60])->assertStatus(422)->assertJsonPath('success', false);
        $settings(['groupsExplorePct' => -1])->assertStatus(422);
        $this->assertSame(35, StudioShareSetting::forUser($admin->id)->sole()->groupsExplorePct);

        // studio:run works the scores out once an hour
        StudioFbGroup::query()->update(['rankAt' => null]);
        $this->artisan('studio:run')->assertSuccessful();
        $this->assertSame(0, StudioFbGroup::whereNull('rankAt')->count());
        $this->assertSame(0, StudioGroupRank::recomputeDue(), 'not again within the hour');
    }
}
