<?php

namespace Tests\Feature\Outreach;

use App\Models\User;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use Carbon\Carbon;

/**
 * Lead Finder > Flows > Reports (GET /outreach-ai-flows-report): the numbers for a mixed
 * account (replied from the inbox and by hand, bounced, unsubscribed, an AI answer, a
 * follow-up, a failed send, a deleted email and a deleted lead, a lead outside the
 * period, two flows, Reoon verdicts, spam checks), the 7-day and All periods, one flow,
 * another account's data never showing, an empty account and weekly counting.
 * NOW = Tue 2026-12-01 10:00 Manila, so "30 days" is Nov 2 - Dec 1.
 */
class LeadFinderFlowReportTest extends OutreachTestCase
{
    private OutreachFlow $f1;
    private OutreachFlow $f2;

    /** @var array<string, string> step => node id */
    private array $node = [];

    /** @var array<string, OutreachLead> */
    private array $l = [];

    private int $n = 0;

    // ==================== helpers ====================

    private function template(User $user, string $name, int $order): OutreachEmailTemplate
    {
        return OutreachEmailTemplate::create([
            'usersId' => $user->id, 'name' => $name, 'subjectTemplate' => 'Hello {business_name}',
            'bodyTemplate' => '<p>Hi</p>', 'isActive' => true, 'sendOrder' => $order, 'waitDays' => 3,
            'timesUsed' => 0, 'delete_status' => 'active',
        ]);
    }

    private function flow(User $user, string $name, array $templates, string $status): OutreachFlow
    {
        $graph = FlowStarters::fromSequence(array_map(function (OutreachEmailTemplate $t) {
            return ['id' => $t->id, 'waitDays' => 3];
        }, $templates), 14);

        $flow = new OutreachFlow();
        $flow->forceFill([
            'usersId' => $user->id, 'name' => $name, 'status' => $status,
            'graph' => FlowGraph::from($graph)->toJson(), 'replyRule' => 'stop', 'source' => 'blank',
            'delete_status' => 'active',
        ])->save();

        return $flow;
    }

    private function lead(string $key, string $created, array $over = [], ?User $user = null): OutreachLead
    {
        $this->n++;
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => ($user ?? $this->admin())->id,
            'placeId' => 'ChIJreport' . $this->n,
            'businessName' => 'Business ' . $key,
            'email' => 'owner' . $this->n . '@biz' . $this->n . '.test',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED,
            'outreachStatus' => OutreachLead::OUTREACH_CONTACTED,
            'delete_status' => 'active',
            'created_at' => $created,
            'updated_at' => $created,
        ], $over))->save();

        return $this->l[$key] = $lead->fresh();
    }

    private function verified(OutreachLead $lead, string $result, string $at): void
    {
        $lead->forceFill([
            'verificationStatus' => OutreachLead::VERIFY_VERIFIED,
            'verificationResult' => $result,
            'isEmailValid' => in_array($result, ['safe', 'valid'], true),
            'verifiedAt' => $at,
        ])->save();
    }

    private function runIn(OutreachLead $lead, OutreachFlow $flow, string $status, string $created): OutreachFlowRun
    {
        $run = new OutreachFlowRun();
        $run->forceFill([
            'usersId' => $lead->usersId, 'flowId' => $flow->id, 'leadId' => $lead->id,
            'activeLeadId' => in_array($status, OutreachFlowRun::LIVE_STATUSES, true) ? $lead->id : null,
            'status' => $status, 'startedAt' => $created, 'delete_status' => 'active',
            'created_at' => $created, 'updated_at' => $created,
        ])->save();

        return $run;
    }

    private function email(OutreachLead $lead, ?OutreachFlow $flow, ?string $node, string $at, array $over = []): OutreachEmailLog
    {
        $this->n++;

        return OutreachEmailLog::create(array_merge([
            'usersId' => $lead->usersId, 'leadId' => $lead->id,
            'messageId' => 'm' . $this->n . '@sender.test', 'subjectUsed' => 'Hello', 'bodyUsed' => '<p>Hi</p>',
            'status' => OutreachEmailLog::STATUS_SENT, 'isFollowUp' => false,
            'sentAt' => Carbon::parse($at, 'Asia/Manila'),
            'flowId' => $flow ? $flow->id : null, 'flowNodeId' => $node,
            'delete_status' => 'active',
        ], $over));
    }

    private function inbound(OutreachLead $lead, string $at, bool $bounce = false): void
    {
        $this->n++;
        OutreachInboundMessage::create([
            'usersId' => $lead->usersId, 'leadId' => $lead->id, 'messageUid' => (string) $this->n,
            'messageId' => 'in' . $this->n . '@them.test', 'senderEmail' => $lead->email,
            'subject' => 'Re: Hello', 'bodyText' => 'Thanks, tell me more.', 'direction' => 'inbound',
            'isBounce' => $bounce, 'receivedAt' => Carbon::parse($at, 'Asia/Manila'), 'delete_status' => 'active',
        ]);
    }

    private function report(array $query = []): array
    {
        $response = $this->actingAs($this->admin())->getJson(route('outreach.aiflows.report', $query));
        $response->assertOk()->assertJson(['success' => true]);

        return $response->json('data');
    }

    private function byKey(array $list, string $field = 'key'): array
    {
        $out = [];
        foreach ($list as $row) {
            $out[$row[$field]] = $row;
        }

        return $out;
    }

    /** The account the report is about, and a second account that must never show. */
    private function seedAccounts(): void
    {
        $a = $this->admin();
        $this->settings([
            'dailySendCap' => 20, 'sendDays' => '1,2,3,4,5',
            'warmupEnabled' => true, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 2, 'warmupStartedOn' => '2026-11-25',
        ]);

        $t1 = $this->template($a, 'Intro', 1);
        $t2 = $this->template($a, 'Nudge', 2);
        $this->f1 = $this->flow($a, 'Email Flow', [$t1, $t2], 'on');
        $this->f2 = $this->flow($a, 'Cafe flow', [$t1], 'off');

        $sends = FlowGraph::from($this->f1->graph)->mainSends();
        $this->node = ['e1' => $sends[0]['id'], 'fu1' => $sends[1]['id'], 'f2e1' => FlowGraph::from($this->f2->graph)->mainSends()[0]['id']];

        // L1: Email 1 + follow-up (both with the open tracker, Email 1 opened), replied from the inbox after the follow-up (twice)
        $l1 = $this->lead('L1', '2026-11-20 08:00:00', ['category' => 'restaurant', 'aiCategory' => 'Restaurant', 'city' => 'Cebu City', 'outreachStatus' => 'replied', 'repliedAt' => '2026-11-25 08:00:00']);
        $this->verified($l1, 'safe', '2026-11-20 09:00:00');
        $this->runIn($l1, $this->f1, 'done', '2026-11-21 09:00:00');
        $this->email($l1, $this->f1, $this->node['e1'], '2026-11-21 09:00:00', ['openTracked' => true, 'openedAt' => '2026-11-21 10:00:00', 'openCount' => 2]);
        $this->email($l1, $this->f1, $this->node['fu1'], '2026-11-24 09:00:00', ['isFollowUp' => true, 'openTracked' => true]);
        $this->inbound($l1, '2026-11-24 14:30:00');
        $this->inbound($l1, '2026-11-25 08:00:00');

        // L2: Email 1 (opened), waiting; a deleted email and a failed one never count
        $l2 = $this->lead('L2', '2026-11-20 08:00:00', ['aiCategory' => 'Restaurant', 'city' => 'Cebu City']);
        $this->verified($l2, 'safe', '2026-11-20 09:00:00');
        $this->runIn($l2, $this->f1, 'active', '2026-11-28 09:00:00');
        $this->email($l2, $this->f1, $this->node['e1'], '2026-11-28 09:00:00', ['openTracked' => true, 'openedAt' => '2026-11-28 12:00:00', 'openCount' => 1]);
        $this->email($l2, $this->f1, $this->node['fu1'], '2026-11-29 09:00:00', ['isFollowUp' => true, 'delete_status' => 'deleted']);

        // L3: Email 1 bounced (raw Google type "cafe", place only a province)
        $l3 = $this->lead('L3', '2026-11-22 08:00:00', ['category' => 'cafe', 'city' => null, 'province' => 'Bohol', 'outreachStatus' => 'bounced']);
        $this->verified($l3, 'catch_all', '2026-11-22 09:00:00');
        $this->runIn($l3, $this->f1, 'stopped', '2026-11-27 10:00:00');
        $this->email($l3, $this->f1, $this->node['e1'], '2026-11-27 10:00:00', ['status' => 'bounced', 'bouncedAt' => '2026-11-27 10:05:00', 'openTracked' => true]);
        $this->inbound($l3, '2026-11-27 10:05:00', true);

        // L4: the other flow's Email 1, then unsubscribed
        $l4 = $this->lead('L4', '2026-11-22 08:00:00', ['aiCategory' => 'Cafe', 'city' => 'Cebu City', 'outreachStatus' => 'unsubscribed']);
        $this->verified($l4, 'safe', '2026-11-22 09:00:00');
        $this->runIn($l4, $this->f2, 'done', '2026-11-26 11:00:00');
        $this->email($l4, $this->f2, $this->node['f2e1'], '2026-11-26 11:00:00');
        OutreachSuppression::create(['usersId' => $a->id, 'email' => $l4->email, 'reason' => 'unsubscribed', 'bounceType' => 'unknown',
            'leadId' => $l4->id, 'suppressedAt' => '2026-11-26 15:00:00', 'delete_status' => 'active']);

        // L5: found and first emailed before the period, its follow-up inside; marked replied by hand
        $l5 = $this->lead('L5', '2026-10-01 08:00:00', ['aiCategory' => 'Restaurant', 'city' => 'Manila', 'outreachStatus' => 'replied', 'repliedAt' => '2026-11-03 17:00:00']);
        $this->verified($l5, 'safe', '2026-10-02 09:00:00');
        $this->runIn($l5, $this->f1, 'active', '2026-10-20 09:00:00');
        $this->email($l5, $this->f1, $this->node['e1'], '2026-10-20 09:00:00');
        $this->email($l5, $this->f1, $this->node['fu1'], '2026-11-03 09:00:00', ['isFollowUp' => true]);

        // L6: found, invalid address, never emailed; L7: found, no email
        $l6 = $this->lead('L6', '2026-11-29 08:00:00', ['aiCategory' => 'Restaurant', 'outreachStatus' => 'uncontacted']);
        $this->verified($l6, 'invalid', '2026-11-29 09:00:00');
        $this->lead('L7', '2026-11-29 08:00:00', ['email' => null, 'outreachStatus' => 'uncontacted']);

        // L8: a deleted lead takes its email out of the report
        $l8 = $this->lead('L8', '2026-11-30 08:00:00', ['delete_status' => 'deleted']);
        $this->email($l8, $this->f1, $this->node['e1'], '2026-11-30 09:00:00', ['openTracked' => true, 'openedAt' => '2026-11-30 10:00:00', 'openCount' => 1]);

        // L9: in a flow, its only send failed
        $l9 = $this->lead('L9', '2026-11-28 08:00:00', ['outreachStatus' => 'queued']);
        $this->runIn($l9, $this->f1, 'active', '2026-11-28 09:00:00');
        OutreachEmailLog::create(['usersId' => $a->id, 'leadId' => $l9->id, 'subjectUsed' => 'Hello', 'bodyUsed' => '<p>Hi</p>',
            'status' => 'failed', 'errorMessage' => '421', 'flowId' => $this->f1->id, 'flowNodeId' => $this->node['e1'], 'delete_status' => 'active']);

        // L11: replied to Email 1 from the inbox; the AI's answer is not a follow-up
        $l11 = $this->lead('L11', '2026-11-15 08:00:00', ['aiCategory' => 'Restaurant', 'city' => 'Cebu City', 'outreachStatus' => 'replied', 'repliedAt' => '2026-11-17 10:00:00']);
        $this->verified($l11, 'safe', '2026-11-15 09:00:00');
        $run = $this->runIn($l11, $this->f1, 'needs_you', '2026-11-16 09:00:00');
        $this->email($l11, $this->f1, $this->node['e1'], '2026-11-16 09:00:00');
        $this->inbound($l11, '2026-11-17 10:00:00');
        $draft = new OutreachFlowDraft();
        $draft->forceFill(['usersId' => $a->id, 'flowId' => $this->f1->id, 'runId' => $run->id, 'leadId' => $l11->id,
            'nodeId' => 'ai1', 'kind' => 'ai_reply', 'purpose' => 'reply', 'status' => 'sent', 'delete_status' => 'active'])->save();
        $this->email($l11, $this->f1, 'ai1', '2026-11-18 09:00:00', ['isFollowUp' => true, 'flowDraftId' => $draft->id]);

        // spam checks: one finished in the period, one still checking
        OutreachSeedTest::create(['usersId' => $a->id, 'subject' => 'Hello', 'status' => 'done', 'sentAt' => '2026-11-25 10:00:00',
            'results' => [['email' => 'a@x.test', 'result' => 'inbox'], ['email' => 'b@x.test', 'result' => 'spam'], ['email' => 'c@x.test', 'result' => 'missing']],
            'delete_status' => 'active']);
        OutreachSeedTest::create(['usersId' => $a->id, 'subject' => 'Hello', 'status' => 'checking', 'sentAt' => '2026-12-01 09:50:00',
            'results' => [['email' => 'a@x.test', 'result' => 'waiting']], 'delete_status' => 'active']);

        // another account, with emails, replies and a flow in the same days
        $b = $this->admin('other@example.test');
        $bt = $this->template($b, 'Theirs', 1);
        $bf = $this->flow($b, 'Their flow', [$bt], 'on');
        $bl = $this->lead('B1', '2026-11-20 08:00:00', ['outreachStatus' => 'replied', 'aiCategory' => 'Restaurant', 'city' => 'Cebu City'], $b);
        $this->verified($bl, 'safe', '2026-11-20 09:00:00');
        $this->runIn($bl, $bf, 'active', '2026-11-21 09:00:00');
        $this->email($bl, $bf, FlowGraph::from($bf->graph)->mainSends()[0]['id'], '2026-11-21 09:00:00', ['openTracked' => true, 'openedAt' => '2026-11-21 11:00:00', 'openCount' => 1]);
        $this->inbound($bl, '2026-11-21 15:00:00');
        OutreachSeedTest::create(['usersId' => $b->id, 'subject' => 'Theirs', 'status' => 'done', 'sentAt' => '2026-11-25 10:00:00',
            'results' => [['email' => 'z@x.test', 'result' => 'spam']], 'delete_status' => 'active']);
    }

    // ==================== tests ====================

    public function test_the_last_30_days_for_all_flows(): void
    {
        $this->seedAccounts();
        $data = $this->report();

        $this->assertSame(['key' => '30', 'from' => '2026-11-02', 'to' => '2026-12-01', 'unit' => 'day', 'label' => 'the last 30 days'], $data['range']);
        $this->assertNull($data['flow']);
        $this->assertSame(['Email Flow', 'Cafe flow'], array_column($data['flows'], 'name'));
        $this->assertTrue($data['hasData']);

        $this->assertSame([
            'sent' => 8, 'delivered' => 7, 'deliveredRate' => 87.5, 'bounced' => 1, 'bounceRate' => 12.5,
            // the open tracker: out of the 3 delivered emails that carried it (L3's bounced)
            'tracked' => 3, 'opened' => 2, 'openRate' => 66.7,
            'emailed' => 6, 'replied' => 3, 'replyRate' => 50, 'unsubscribed' => 1, 'unsubRate' => 16.7,
            'waiting' => 4, 'needsYou' => 1, 'checked' => 6, 'checkedSafe' => 4, 'safeRate' => 66.7,
        ], $data['kpis']);

        // by day, Nov 2 .. Dec 1
        $this->assertCount(30, $data['buckets']);
        $this->assertSame(['key' => '2026-11-02', 'label' => 'Nov 2', 'title' => 'Mon, Nov 2, 2026'], $data['buckets'][0]);
        $day = function (string $date) use ($data) {
            return array_search($date, array_column($data['buckets'], 'key'), true);
        };
        $only = function (array $values) use ($data, $day) {
            $out = array_fill(0, count($data['buckets']), 0);
            foreach ($values as $date => $n) {
                $out[$day($date)] = $n;
            }

            return $out;
        };

        $this->assertSame($only(['2026-11-03' => 1, '2026-11-16' => 1, '2026-11-18' => 1, '2026-11-21' => 1, '2026-11-24' => 1,
            '2026-11-26' => 1, '2026-11-27' => 1, '2026-11-28' => 1]), $data['series']['sent']);
        $this->assertSame($only(['2026-11-27' => 1]), $data['series']['bounces']);
        $this->assertSame($only(['2026-11-03' => 1, '2026-11-17' => 1, '2026-11-24' => 1]), $data['series']['replies']);
        $this->assertSame($only(['2026-11-26' => 1]), $data['series']['unsubscribes']);

        // the daily limit with today's settings: weekdays only (none on other days), slow start 5 + 2 a day from Nov 25, up to 20
        $limit = $data['series']['limit'];
        $this->assertSame(5, $limit[$day('2026-11-02')]);
        $this->assertNull($limit[$day('2026-11-07')]);
        $this->assertSame(5, $limit[$day('2026-11-24')]);
        $this->assertSame(5, $limit[$day('2026-11-25')]);
        $this->assertSame(9, $limit[$day('2026-11-27')]);
        $this->assertNull($limit[$day('2026-11-28')]);
        $this->assertSame(15, $limit[$day('2026-11-30')]);
        $this->assertSame(17, $limit[$day('2026-12-01')]);

        // businesses found in the period and how far they got
        $this->assertSame(8, $data['stages']['first']);
        $this->assertSame(
            ['found' => 8, 'withEmail' => 7, 'checkedSafe' => 4, 'inFlow' => 6, 'email1' => 5, 'followUp' => 1, 'replied' => 2],
            array_column($data['stages']['list'], 'n', 'key')
        );

        // per email step, by place in the flow; a reply counts for the last email before it
        $steps = $this->byKey($data['steps']);
        $this->assertSame(['pos0', 'pos1', '_other'], array_keys($steps));
        $this->assertSame(['Email 1', 5, 1, 1], [$steps['pos0']['label'], $steps['pos0']['sent'], $steps['pos0']['bounced'], $steps['pos0']['replied']]);
        $this->assertSame(['Follow-up 1', 2, 0, 2], [$steps['pos1']['label'], $steps['pos1']['sent'], $steps['pos1']['bounced'], $steps['pos1']['replied']]);
        $this->assertSame([1, 0], [$steps['_other']['sent'], $steps['_other']['replied']]);
        $this->assertSame(100, $steps['pos1']['replyRate']);
        $this->assertSame([2, 2, 100], [$steps['pos0']['tracked'], $steps['pos0']['opened'], $steps['pos0']['openRate']]);
        $this->assertSame([1, 0, 0], [$steps['pos1']['tracked'], $steps['pos1']['opened'], $steps['pos1']['openRate']]);
        $this->assertNull($steps['_other']['openRate']);

        // flows compared, best reply rate first
        $this->assertSame([
            ['name' => 'Email Flow', 'sent' => 7, 'emailed' => 5, 'replied' => 3, 'replyRate' => 60, 'bounced' => 1, 'bounceRate' => 14.3],
            ['name' => 'Cafe flow', 'sent' => 1, 'emailed' => 1, 'replied' => 0, 'replyRate' => 0, 'bounced' => 0, 'bounceRate' => 0],
        ], $data['compare']['flows']);

        // kinds of business ("cafe" from Google and "Cafe" from the AI are one kind) and places
        $this->assertSame([
            ['name' => 'Restaurant', 'emailed' => 4, 'replied' => 3, 'replyRate' => 75],
            ['name' => 'Cafe', 'emailed' => 2, 'replied' => 0, 'replyRate' => 0],
        ], $data['compare']['kinds']['rows']);
        $this->assertSame([
            ['name' => 'Manila', 'emailed' => 1, 'replied' => 1, 'replyRate' => 100],
            ['name' => 'Cebu City', 'emailed' => 4, 'replied' => 2, 'replyRate' => 50],
            ['name' => 'Bohol', 'emailed' => 1, 'replied' => 0, 'replyRate' => 0],
        ], $data['compare']['places']['rows']);

        $this->assertSame(['safe' => 4, 'catch_all' => 1, 'role' => 0, 'unknown' => 0, 'invalid' => 1, 'risky' => 0],
            array_column($data['check'], 'n', 'key'));

        // first replies from the inbox by hour (the one marked by hand has no real time)
        $hours = array_fill(0, 24, 0);
        $hours[10] = 1;
        $hours[14] = 1;
        $this->assertSame($hours, $data['hours']);

        // finished spam checks only, this account's only
        $this->assertSame([['label' => 'Nov 25, 10:00 AM', 'subject' => 'Hello', 'inbox' => 1, 'spam' => 1, 'missing' => 1, 'error' => 0]], $data['seeds']);
    }

    public function test_the_last_7_days_and_all(): void
    {
        $this->seedAccounts();

        $week = $this->report(['range' => '7']);
        $this->assertSame('2026-11-25', $week['range']['from']);
        $this->assertCount(7, $week['buckets']);
        $this->assertSame(3, $week['kpis']['sent']);
        $this->assertSame(1, $week['kpis']['bounced']);
        $this->assertSame(3, $week['kpis']['emailed']);
        $this->assertSame(0, $week['kpis']['replied']);
        $this->assertSame(0, $week['kpis']['replyRate']);
        $this->assertSame(1, $week['kpis']['unsubscribed']);
        $this->assertSame([1, 0], [$week['kpis']['checked'], $week['kpis']['checkedSafe']]);
        $this->assertSame(3, $week['stages']['first']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $week['series']['replies']);
        $this->assertSame([5, 7, 9, null, null, 15, 17], $week['series']['limit']);
        $this->assertSame([
            ['name' => 'Cafe', 'emailed' => 2, 'replied' => 0, 'replyRate' => 0],
            ['name' => 'Restaurant', 'emailed' => 1, 'replied' => 0, 'replyRate' => 0],
        ], $week['compare']['kinds']['rows']);

        $all = $this->report(['range' => 'all']);
        $this->assertSame(['all', '2026-10-01', 'day', 'since Oct 1, 2026'], [$all['range']['key'], $all['range']['from'], $all['range']['unit'], $all['range']['label']]);
        $this->assertCount(62, $all['buckets']);
        $this->assertSame(9, $all['kpis']['sent']);          // L5's Email 1 on Oct 20 too
        $this->assertSame(9, $all['stages']['first']);       // every lead but the deleted one
    }

    public function test_one_flow(): void
    {
        $this->seedAccounts();
        $data = $this->report(['flowId' => $this->f1->id]);

        $this->assertSame(['id' => $this->f1->id, 'name' => 'Email Flow'], $data['flow']);
        $this->assertSame([7, 1, 5, 3, 60, 0, 4, 1], [
            $data['kpis']['sent'], $data['kpis']['bounced'], $data['kpis']['emailed'], $data['kpis']['replied'],
            $data['kpis']['replyRate'], $data['kpis']['unsubscribed'], $data['kpis']['waiting'], $data['kpis']['needsYou'],
        ]);
        $this->assertSame([4, 3], [$data['kpis']['checked'], $data['kpis']['checkedSafe']]);

        // its stages start where the flow does
        $this->assertSame(['inFlow' => 5, 'email1' => 4, 'followUp' => 1, 'replied' => 2], array_column($data['stages']['list'], 'n', 'key'));
        $this->assertSame('Went into this flow', $data['stages']['list'][0]['label']);

        // its own steps, named by their templates
        $steps = $this->byKey($data['steps']);
        $this->assertSame([$this->node['e1'], $this->node['fu1'], '_other'], array_keys($steps));
        $this->assertSame(['Email 1: Intro', 4, 1, 1], [$steps[$this->node['e1']]['label'], $steps[$this->node['e1']]['sent'], $steps[$this->node['e1']]['bounced'], $steps[$this->node['e1']]['replied']]);
        $this->assertSame(['Follow-up 1: Nudge', 2, 2], [$steps[$this->node['fu1']]['label'], $steps[$this->node['fu1']]['sent'], $steps[$this->node['fu1']]['replied']]);

        $this->assertSame([], $data['compare']['flows']);
        $this->assertNull($data['seeds']);

        $other = $this->report(['flowId' => $this->f2->id]);
        $this->assertSame([1, 1, 0, 1], [$other['kpis']['sent'], $other['kpis']['emailed'], $other['kpis']['replied'], $other['kpis']['unsubscribed']]);
    }

    public function test_another_accounts_data_never_shows(): void
    {
        $this->seedAccounts();
        $b = User::where('email', 'other@example.test')->first();
        $theirFlow = OutreachFlow::where('usersId', $b->id)->first();

        // their flow is not found for this account
        $this->actingAs($this->admin())->getJson(route('outreach.aiflows.report', ['flowId' => $theirFlow->id]))
            ->assertNotFound()->assertJson(['success' => false, 'message' => 'That flow was not found.']);

        // and they see only their own numbers
        $theirs = $this->actingAs($b)->getJson(route('outreach.aiflows.report'))->assertOk()->json('data');
        $this->assertSame([1, 1, 1, 100, 0], [$theirs['kpis']['sent'], $theirs['kpis']['emailed'], $theirs['kpis']['replied'], $theirs['kpis']['replyRate'], $theirs['kpis']['bounced']]);
        $this->assertSame(['Their flow'], array_column($theirs['flows'], 'name'));
        $this->assertSame(1, $theirs['stages']['first']);
        $this->assertSame([['label' => 'Nov 25, 10:00 AM', 'subject' => 'Theirs', 'inbox' => 0, 'spam' => 1, 'missing' => 0, 'error' => 0]], $theirs['seeds']);
        $this->assertNull($theirs['series']['limit']);   // they never saved settings

        $this->actingAs($b)->getJson(route('outreach.aiflows.report', ['flowId' => $this->f1->id]))->assertNotFound();
    }

    public function test_an_empty_account(): void
    {
        $data = $this->report();

        $this->assertFalse($data['hasData']);
        $this->assertSame([], $data['flows']);
        $this->assertSame(0, $data['kpis']['sent']);
        $this->assertNull($data['kpis']['replyRate']);
        $this->assertNull($data['kpis']['bounceRate']);
        $this->assertNull($data['kpis']['safeRate']);
        $this->assertCount(30, $data['buckets']);
        $this->assertSame(array_fill(0, 30, 0), $data['series']['sent']);
        $this->assertNull($data['series']['limit']);
        $this->assertSame(0, $data['stages']['first']);
        $this->assertSame([], $data['steps']);
        $this->assertSame([], $data['compare']['flows']);
        $this->assertSame([], $data['compare']['kinds']['rows']);
        $this->assertSame(0, array_sum(array_column($data['check'], 'n')));
        $this->assertSame(array_fill(0, 24, 0), $data['hours']);
        $this->assertSame([], $data['seeds']);

        // All on an empty account draws the last 30 days
        $all = $this->report(['range' => 'all']);
        $this->assertSame('day', $all['range']['unit']);
        $this->assertCount(30, $all['buckets']);
    }

    public function test_past_90_days_counts_by_week(): void
    {
        $a = $this->admin();
        $this->settings(['dailySendCap' => 10, 'warmupEnabled' => false, 'sendDays' => '1,2,3,4,5']);
        $lead = $this->lead('W1', '2026-07-15 08:00:00');
        $this->email($lead, null, null, '2026-07-15 09:00:00');
        $this->email($lead, null, null, '2026-07-16 09:00:00', ['isFollowUp' => true]);
        $this->email($lead, null, null, '2026-11-30 09:00:00', ['isFollowUp' => true]);

        $data = $this->report(['range' => 'all']);

        $this->assertSame(['2026-07-15', 'week'], [$data['range']['from'], $data['range']['unit']]);
        $this->assertSame(['key' => '2026-07-13', 'label' => 'Jul 13', 'title' => 'Week of Jul 13, 2026'], $data['buckets'][0]);
        $this->assertSame('2026-11-30', end($data['buckets'])['key']);
        $this->assertSame(2, $data['series']['sent'][0]);
        $this->assertSame(1, end($data['series']['sent']));
        $this->assertSame(3, array_sum($data['series']['sent']));
        // the weekly limit: the sending days of the week in the period (Wed-Fri, a full week, Mon-Tue)
        $this->assertSame([30, 50], [$data['series']['limit'][0], $data['series']['limit'][1]]);
        $this->assertSame(20, end($data['series']['limit']));
        // emails outside a flow step (whole-number rates come back from JSON as integers)
        $this->assertSame([['key' => '_other', 'label' => 'Other emails', 'sent' => 3, 'bounced' => 0, 'replied' => 0, 'tracked' => 0, 'opened' => 0,
            'replyRate' => 0, 'bounceRate' => 0, 'openRate' => null]], $data['steps']);
        $this->assertSame('Emails from before Flows', $data['compare']['flows'][0]['name']);
        $this->assertSame($a->id, $lead->usersId);
    }

    public function test_bad_filters_and_the_page(): void
    {
        $this->getJson(route('outreach.aiflows.report'))->assertStatus(401);

        $this->actingAs($this->admin())->getJson(route('outreach.aiflows.report', ['range' => '12']))
            ->assertStatus(422)->assertJson(['success' => false, 'message' => 'Pick 7, 30 or 90 days, or All.']);
        $this->actingAs($this->admin())->getJson(route('outreach.aiflows.report', ['flowId' => 'abc']))->assertStatus(422);
        $this->actingAs($this->admin())->getJson(route('outreach.aiflows.report', ['flowId' => 999]))->assertNotFound();

        // the tab: Flows by default, ?tab=reports opens Reports; the charts load only when it opens
        $page = $this->actingAs($this->admin())->get(route('outreach.aiflows'))->assertOk()->getContent();
        $this->assertStringContainsString('id="tabReports"', $page);
        $this->assertMatchesRegularExpression('/id="paneFlows" class="tab-pane[^"]*\bactive\b/', $page);
        $this->assertStringContainsString('build/libs/apexcharts/apexcharts.min.js', $page);
        $this->assertStringContainsString('axis-charts/axis-charts.js', $page);
        $this->assertStringNotContainsString('window.confirm', $page);
        $this->assertStringNotContainsString('window.alert', $page);

        $reports = $this->actingAs($this->admin())->get(route('outreach.aiflows', ['tab' => 'reports']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="paneReports" class="tab-pane[^"]*\bactive\b/', $reports);
    }
}
