<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinMyStat;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\User;
use App\Services\Linkedin\Flows\LinkedinFlowStarters;
use Carbon\Carbon;

/**
 * LinkedIn > Flows > Reports (2026-12-15): the one JSON endpoint behind the tab's tiles and
 * charts. Now is Wed 2026-11-25 10:00 (Manila); the default range (30 days) is Oct 27 - Nov 25.
 */
class LinkedinFlowReportsTest extends LinkedinTestCase
{
    private LinkedinFlow $a;

    private LinkedinFlow $b;

    private array $runs = [];

    private function manila(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Manila');
    }

    private function makeFlow(string $name, string $status, ?User $user = null): LinkedinFlow
    {
        return LinkedinFlow::create(['usersId' => ($user ?? $this->admin())->id, 'name' => $name, 'kind' => 'people', 'status' => $status,
            'graph' => json_encode(LinkedinFlowStarters::graph('conversation')), 'delete_status' => 'active']);
    }

    private function flowRun(LinkedinFlow $flow, string $profile, array $over): LinkedinFlowRun
    {
        $live = in_array($over['status'] ?? 'active', LinkedinFlowRun::LIVE, true);

        return LinkedinFlowRun::create(array_merge([
            'usersId' => $flow->usersId, 'flowId' => $flow->id, 'profileId' => $profile, 'source' => 'search', 'name' => $profile,
            'activeKey' => $live ? $flow->usersId . ':' . $profile : null, 'status' => 'active',
            'currentNodeId' => 's1', 'currentKind' => 'start', 'visits' => 1, 'sentCount' => 0, 'delete_status' => 'active',
        ], $over));
    }

    private function flowEvent(LinkedinFlowRun $run, string $node, string $type, ?string $branch = null, string $kind = 'step'): void
    {
        LinkedinFlowEvent::create(['usersId' => $run->usersId, 'flowId' => $run->flowId, 'runId' => $run->id, 'nodeId' => $node, 'kind' => $kind,
            'type' => $type, 'branch' => $branch, 'summary' => $type . ' ' . $node, 'delete_status' => 'active']);
    }

    private function walkSteps(LinkedinFlowRun $run, array $nodes): void
    {
        foreach ($nodes as $i => $node) {
            $this->flowEvent($run, $node, $i === 0 && $node === 's1' ? 'enter' : 'step');
        }
    }

    private function logged(string $type, string $at, array $over = []): void
    {
        LinkedinActivity::create(array_merge(['usersId' => $this->admin()->id, 'type' => $type, 'summary' => $type, 'occurredAt' => $this->manila($at), 'delete_status' => 'active'], $over));
    }

    private function engageReply(string $status, array $over = [], ?string $created = null): void
    {
        $row = new LinkedinEngageReply(array_merge(['usersId' => $this->admin()->id, 'engagementId' => 1, 'authorName' => 'Someone', 'body' => 'Nice one',
            'status' => $status, 'likeOnly' => false, 'delete_status' => 'active'], $over));
        if ($created) {
            $row->created_at = $this->manila($created);
        }
        $row->save();
    }

    private function followerStat(string $day, int $followers, ?User $user = null): void
    {
        LinkedinMyStat::create(['usersId' => ($user ?? $this->admin())->id, 'statDate' => $day, 'followers' => $followers, 'connections' => 500, 'via' => 'api',
            'readAt' => $this->manila($day . ' 09:00:00'), 'delete_status' => 'active']);
    }

    /** A mixed account: two people flows, the comment flow, runs in and out of the range, history from before flows. */
    private function seedAccount(): void
    {
        $this->settings(['flowsConvertedAt' => $this->manila('2026-11-15 00:00:00'), 'dailyCommentMin' => 8, 'dailyCommentMax' => 10, 'messagesEnabled' => true]);
        $this->a = $this->makeFlow('Shop owners, Manila', 'on');
        $this->b = $this->makeFlow('Bakers, Cebu', 'off');
        $this->postsFlow(true);

        // r1 went all the way to the AI's choice; r2 waits for an accept; r3 was moved in part-way (by the move from campaigns)
        $r1 = $this->flowRun($this->a, 'ACoAAR1', ['startedAt' => $this->manila('2026-11-20 09:00'), 'invitedAt' => $this->manila('2026-11-20 09:05'),
            'connectedAt' => $this->manila('2026-11-21 14:30'), 'sentCount' => 1, 'lastSentAt' => $this->manila('2026-11-21 20:00'), 'replyAt' => $this->manila('2026-11-22 09:15'),
            'currentNodeId' => 'c7', 'currentKind' => 'ai_reply']);
        $this->walkSteps($r1, ['s1', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6']);
        $this->flowEvent($r1, 'c6', 'branch', 'interested', 'decision');
        $this->flowEvent($r1, 'c7', 'step');
        $r2 = $this->flowRun($this->a, 'ACoAAR2', ['startedAt' => $this->manila('2026-11-22 10:00'), 'invitedAt' => $this->manila('2026-11-22 10:10'), 'currentNodeId' => 'c2', 'currentKind' => 'wait_accept']);
        $this->walkSteps($r2, ['s1', 'c1', 'c2']);
        $r3 = $this->flowRun($this->a, 'ACoAAR3', ['startedAt' => $this->manila('2026-11-10 08:00'), 'invitedAt' => $this->manila('2026-11-10 08:00'),
            'connectedAt' => $this->manila('2026-11-24 16:45'), 'status' => 'approval', 'currentNodeId' => 'c4', 'currentKind' => 'message']);
        $this->flowEvent($r3, 'c2', 'enter');
        // long ago (only in "All"), and a deleted one (never)
        $this->flowRun($this->a, 'ACoAAR4', ['startedAt' => $this->manila('2026-06-01 09:00'), 'invitedAt' => $this->manila('2026-06-01 09:00'),
            'connectedAt' => $this->manila('2026-06-03 10:00'), 'status' => 'done']);
        $this->flowRun($this->a, 'ACoAAR5', ['startedAt' => $this->manila('2026-11-21 09:00'), 'invitedAt' => $this->manila('2026-11-21 09:00'), 'delete_status' => 'deleted', 'status' => 'done']);
        $b1 = $this->flowRun($this->b, 'ACoAAB1', ['startedAt' => $this->manila('2026-11-23 11:00'), 'invitedAt' => $this->manila('2026-11-23 11:00'), 'connectedAt' => $this->manila('2026-11-23 18:00')]);
        $this->runs = compact('r1', 'r2', 'r3', 'b1');

        // messages: two by the flow (one answer lost = most likely sent), a failed one; a campaign message before the move
        foreach ([['message', 'done', '2026-11-21 20:00'], ['ai_reply', 'unknown', '2026-11-22 10:00'], ['message', 'failed', '2026-11-22 11:00']] as $i => [$kind, $status, $at]) {
            LinkedinFlowAction::create(['usersId' => $this->admin()->id, 'flowId' => $this->a->id, 'runId' => $r1->id, 'nodeId' => 'c4', 'visitKey' => 'v' . $i,
                'kind' => $kind, 'status' => $status, 'doneAt' => $this->manila($at), 'delete_status' => 'active']);
        }
        $search = $this->campaign(['flowId' => $this->a->id]);   // the flow's search record (a campaign before the move)
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $search->id, 'profileId' => 'ACoAAR3', 'firstName' => 'Ana', 'status' => 'messaged',
            'messagedAt' => $this->manila('2026-11-12 10:00'), 'followedUpAt' => $this->manila('2026-11-16 10:00'), 'flowRunId' => $r3->id, 'delete_status' => 'active']);

        // the comment flow: three comments in the range, one before it, one deleted; replies under my comments
        $this->logged('post_commented', '2026-11-24 09:30');
        $this->logged('post_commented', '2026-11-24 15:10');
        $this->logged('post_commented', '2026-11-25 08:40');
        $this->logged('post_commented', '2026-10-01 10:00');
        $this->logged('post_commented', '2026-11-24 11:00', ['delete_status' => 'deleted']);
        $this->engageReply('replied', ['answeredAt' => $this->manila('2026-11-24 12:00')], '2026-11-24 10:00');
        $this->engageReply('replied', ['likeOnly' => true, 'answeredAt' => $this->manila('2026-11-24 13:00')], '2026-11-24 10:30');
        $this->engageReply('held', [], '2026-11-25 09:00');
        $this->engageReply('skipped', [], '2026-11-23 09:00');
        $this->engageReply('replied', ['answeredAt' => $this->manila('2026-09-02 12:00')], '2026-09-01 10:00');

        // followers: one reading before the range, two in it
        $this->followerStat('2026-10-01', 90);
        $this->followerStat('2026-11-20', 100);
        $this->followerStat('2026-11-25', 112);
    }

    private function reportData(array $query = []): array
    {
        $res = $this->actingAs($this->admin())->getJson(route('linkedin-flows.reports-data', $query))->assertOk()->assertJsonPath('success', true);

        return $res->json('data');
    }

    private function tileOf(array $data, string $key): ?array
    {
        return collect($data['kpis'])->firstWhere('key', $key);
    }

    private function onDay(array $data, string $series, string $day): int
    {
        $i = array_search($day, $data['keys'], true);
        $this->assertNotFalse($i, $day . ' is not in the range');

        return $data['trend'][$series][$i];
    }

    public function test_the_numbers_for_all_flows_over_the_last_30_days(): void
    {
        $this->seedAccount();
        $d = $this->reportData();

        $this->assertSame('30', $d['range']['key']);
        $this->assertSame('day', $d['range']['unit']);
        $this->assertSame('2026-10-27', $d['range']['from']);
        $this->assertSame('2026-11-25', $d['range']['to']);
        $this->assertCount(30, $d['labels']);
        $this->assertSame('all', $d['scope']['kind']);

        // tiles = the sums of their charts
        $this->assertSame(4, $this->tileOf($d, 'people')['value']);               // r1, r2, r3 (waiting for you), b1
        $this->assertStringContainsString('1 waiting for you', $this->tileOf($d, 'people')['note']);
        $this->assertSame(4, $this->tileOf($d, 'invites')['value']);              // r1, r2, r3, b1 (not the old one, not the deleted one)
        $this->assertSame(3, $this->tileOf($d, 'accepted')['value']);             // r1, r3, b1
        $this->assertEqualsWithDelta(75.0, $this->tileOf($d, 'accepted')['rate'], 0.01);
        $this->assertSame('3 of the 4 sent in this range', $this->tileOf($d, 'accepted')['note']);
        $this->assertSame(3, $this->tileOf($d, 'messages')['value']);             // done + unknown + the campaign's before the move
        $this->assertSame(1, $this->tileOf($d, 'replies')['value']);
        $this->assertEqualsWithDelta(100.0, $this->tileOf($d, 'replies')['rate'], 0.01);
        $this->assertSame(3, $this->tileOf($d, 'comments')['value']);
        $this->assertSame(1, $this->tileOf($d, 'answered')['value']);             // a like alone is not an answer
        $this->assertSame(112, $this->tileOf($d, 'followers')['value']);
        $this->assertSame(12, $this->tileOf($d, 'followers')['change']);
        foreach (['invites', 'accepted', 'messages', 'replies', 'comments', 'answered'] as $key) {
            $this->assertSame($this->tileOf($d, $key)['value'], array_sum($d['trend'][$key]), $key . ': tile and chart agree');
        }

        // by day (Philippine days)
        $this->assertSame(1, $this->onDay($d, 'invites', '2026-11-20'));
        $this->assertSame(1, $this->onDay($d, 'invites', '2026-11-10'));
        $this->assertSame(1, $this->onDay($d, 'accepted', '2026-11-24'));
        $this->assertSame(1, $this->onDay($d, 'messages', '2026-11-12'));        // before the move
        $this->assertSame(0, $this->onDay($d, 'messages', '2026-11-16'));        // a follow-up after the move counts from the flow's own steps only
        $this->assertSame(2, $this->onDay($d, 'comments', '2026-11-24'));
        $this->assertSame([['2026-11-20', 100], ['2026-11-25', 112]], $d['followers']['points']);

        // flows side by side: Cebu 1 of 1, Manila 2 of 3
        $this->assertSame(['Bakers, Cebu', 'Shop owners, Manila'], array_column($d['compare']['accept']['rows'], 'name'));
        $this->assertSame([1, 2], array_column($d['compare']['accept']['rows'], 'n'));
        $this->assertSame([1, 3], array_column($d['compare']['accept']['rows'], 'of'));
        $this->assertSame([['Shop owners, Manila', 1, 1]], array_map(fn ($r) => [$r['name'], $r['n'], $r['of']], $d['compare']['reply']['rows']));
        $this->assertSame(1, $d['compare']['reply']['none']);

        // the comment flow: the plan and what became of the replies found
        $this->assertSame(['min' => 8, 'max' => 10], $d['comments']['plan']);
        $this->assertSame(4, $d['comments']['replies']['found']);
        $this->assertSame(1, $d['comments']['replies']['answered']);
        $this->assertSame(1, $d['comments']['replies']['liked']);
        $this->assertSame(1, $d['comments']['replies']['held']);
        $this->assertSame(1, $d['comments']['replies']['skipped']);

        // by hour of the day: accepted at 14:00 (r1), 16:00 (r3), 18:00 (b1); replied at 9:00
        $this->assertSame(1, $d['hours']['accepted'][14]);
        $this->assertSame(1, $d['hours']['accepted'][16]);
        $this->assertSame(1, $d['hours']['accepted'][18]);
        $this->assertSame(1, $d['hours']['replies'][9]);
        $this->assertSame(3, array_sum($d['hours']['accepted']));

        $this->assertNull($d['steps']);   // a flow must be picked
        $this->assertCount(3, $d['flows']);
    }

    public function test_one_flow_shows_how_far_its_people_got_and_what_the_ai_decided(): void
    {
        $this->seedAccount();
        $d = $this->reportData(['flow' => $this->a->id]);

        $this->assertSame('people', $d['scope']['kind']);
        $this->assertSame(3, $this->tileOf($d, 'invites')['value']);               // this flow only
        $this->assertSame(2, $this->tileOf($d, 'accepted')['value']);
        $this->assertSame(3, $this->tileOf($d, 'messages')['value']);              // the campaign's message went to a person now in this flow
        $this->assertNull($this->tileOf($d, 'comments'));                          // the comment numbers belong to the comment flow
        $this->assertNull($this->tileOf($d, 'followers'));

        $steps = collect($d['steps']['nodes'])->keyBy('id');
        $this->assertSame(3, $d['steps']['people']);                             // r1, r2, r3 went in during the range
        $this->assertSame(3, $steps['s1']['reached']);                           // r3 came in part-way: the steps above count
        $this->assertSame(3, $steps['c1']['reached']);
        $this->assertSame(3, $steps['c2']['reached']);
        $this->assertSame(1, $steps['c4']['reached']);
        $this->assertEqualsWithDelta(33.3, $steps['c4']['pct'], 0.05);
        $this->assertSame(0, $steps['c18']['reached']);
        $this->assertSame('Accepted', $steps['c3']['branch']);
        $this->assertSame('End: Did not accept', $steps['c18']['label']);
        $this->assertFalse($steps->has('c10'));                                  // "Go to" steps are not stages
        $numbers = array_column($d['steps']['nodes'], 'number');
        $sorted = $numbers;
        sort($sorted);
        $this->assertSame($sorted, $numbers, 'in step order');

        $this->assertCount(1, $d['steps']['decisions']);
        $choices = collect($d['steps']['decisions'][0]['choices'])->keyBy('key');
        $this->assertSame(1, $d['steps']['decisions'][0]['total']);
        $this->assertSame(1, $choices['interested']['n']);
        $this->assertSame('Interested', $choices['interested']['label']);
        $this->assertSame(0, $choices['other']['n']);
        $this->assertSame('Anything else', $choices['other']['label']);

        // the other flows stay on the side-by-side list
        $this->assertCount(2, $d['compare']['accept']['rows']);
    }

    public function test_the_comment_flow_shows_only_comment_numbers(): void
    {
        $this->seedAccount();
        $posts = LinkedinFlow::where('usersId', $this->admin()->id)->where('kind', 'posts')->firstOrFail();
        $d = $this->reportData(['flow' => $posts->id]);

        $this->assertSame('posts', $d['scope']['kind']);
        $this->assertSame(['comments', 'answered'], array_column($d['kpis'], 'key'));
        $this->assertSame(['comments', 'answered'], array_keys($d['trend']));
        $this->assertNull($d['steps']);
        $this->assertNull($d['compare']);
        $this->assertNull($d['hours']);
        $this->assertSame(4, $d['comments']['replies']['found']);
    }

    public function test_the_range_filter(): void
    {
        $this->seedAccount();

        $week = $this->reportData(['range' => '7']);
        $this->assertSame('2026-11-19', $week['range']['from']);
        $this->assertCount(7, $week['labels']);
        $this->assertSame(3, $this->tileOf($week, 'invites')['value']);             // r1, r2, b1 (r3's was on Nov 10)
        $this->assertSame(3, $this->tileOf($week, 'accepted')['value']);
        $this->assertSame(2, $this->tileOf($week, 'messages')['value']);            // the campaign's on Nov 12 is before the week
        $this->assertSame(3, $this->tileOf($week, 'comments')['value']);

        $all = $this->reportData(['range' => 'all']);
        $this->assertSame('2026-06-01', $all['range']['from']);                   // the first thing that happened
        $this->assertSame('week', $all['range']['unit']);                         // more than 90 days: by week
        $this->assertSame(5, $this->tileOf($all, 'invites')['value']);              // the June one too, never the deleted one
        $this->assertSame(4, $this->tileOf($all, 'comments')['value']);
        $this->assertSame(array_sum($all['trend']['invites']), 5);
        $this->assertSame('2026-06-01', $all['keys'][0]);                         // weeks start on Monday (June 1, 2026 is one)

        $odd = $this->reportData(['range' => '9999']);                               // anything else is the default
        $this->assertSame('30', $odd['range']['key']);
    }

    public function test_another_admins_numbers_never_show(): void
    {
        $this->seedAccount();
        $other = $this->admin('other@example.test');
        $theirs = $this->makeFlow('Their flow', 'on', $other);
        $this->flowRun($theirs, 'ACoAAX1', ['startedAt' => $this->manila('2026-11-24 09:00'), 'invitedAt' => $this->manila('2026-11-24 09:00'), 'connectedAt' => $this->manila('2026-11-24 12:00')]);
        LinkedinActivity::create(['usersId' => $other->id, 'type' => 'post_commented', 'summary' => 'x', 'occurredAt' => $this->manila('2026-11-24 10:00'), 'delete_status' => 'active']);
        $this->followerStat('2026-11-25', 9999, $other);

        $d = $this->reportData();
        $this->assertSame(4, $this->tileOf($d, 'invites')['value']);
        $this->assertSame(3, $this->tileOf($d, 'comments')['value']);
        $this->assertSame(112, $this->tileOf($d, 'followers')['value']);
        $this->assertNotContains('Their flow', array_column($d['flows'], 'name'));

        // their flow's id reads as all of mine
        $mine = $this->reportData(['flow' => $theirs->id]);
        $this->assertSame('all', $mine['scope']['kind']);
        $this->assertSame(4, $this->tileOf($mine, 'invites')['value']);
        $this->assertNull($mine['steps']);
    }

    public function test_an_empty_account_gets_zeros_and_no_errors(): void
    {
        LinkedinSetting::forAdmin($this->admin()->id);
        $d = $this->reportData();

        $this->assertSame([], $d['flows']);
        $this->assertSame(0, $this->tileOf($d, 'invites')['value']);
        $this->assertNull($this->tileOf($d, 'accepted')['rate']);
        $this->assertSame('No requests sent in this range', $this->tileOf($d, 'accepted')['note']);
        $this->assertNull($this->tileOf($d, 'followers')['value']);
        $this->assertSame(0, array_sum($d['trend']['comments']));
        $this->assertSame([], $d['followers']['points']);
        $this->assertSame([], $d['compare']['accept']['rows']);
        $this->assertSame(0, array_sum($d['hours']['accepted']));
        $this->assertSame(0, $d['comments']['replies']['found']);

        $all = $this->reportData(['range' => 'all']);
        $this->assertSame('day', $all['range']['unit']);
        $this->assertCount(30, $all['labels']);                                  // nothing yet: the last 30 days
    }

    public function test_the_reports_tab_is_on_the_flows_page_and_loads_its_charts_only_when_opened(): void
    {
        $this->getJson(route('linkedin-flows.reports-data'))->assertStatus(401);   // signed in only

        $this->settings();
        $html = $this->actingAs($this->admin())->get(route('linkedin-flows.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="tabReportsBtn"', $html);
        $this->assertStringContainsString('id="tabReports"', $html);
        $this->assertStringContainsString('axis-charts/axis-charts.css', $html);
        $this->assertStringNotContainsString('<script src="' . asset('build/libs/apexcharts/apexcharts.min.js'), $html);   // loaded when the tab opens
        $this->assertMatchesRegularExpression('/class="nav-link active" id="tabFlowsBtn"/', $html);                        // the list stays the default

        $reports = $this->actingAs($this->admin())->get(route('linkedin-flows.index', ['tab' => 'reports']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="nav-link active" id="tabReportsBtn"/', $reports);
        $this->assertMatchesRegularExpression('/class="tab-pane active" id="tabReports"/', $reports);
    }
}
