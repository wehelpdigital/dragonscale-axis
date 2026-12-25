<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\Flows\NextSend;
use App\Modules\OutreachEngine\Services\Flows\SendTime;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;

/**
 * Lead Finder > Flows > a flow > "Leads in this flow": the Next email column (2026-12-18; the
 * user: "if status is in the flow but email is not yet sent, show when it will be sent for
 * each ... so that we know when to expect it to send"). Each estimate is checked against the
 * real sender: the email goes out at the minute shown, not before. NOW is Tuesday 2026-12-01
 * 10:00 (Manila).
 */
class LeadFinderNextEmailTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FakeNextEmailMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeNextEmailMailer($params['settings']);
        });
    }

    // ==================== helpers ====================

    /** Weekday office hours, a fixed 5-minute gap between emails, no slow start. */
    private function sending(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.example.test',
            'smtpPort' => 587,
            'smtpUsername' => 'john@sender.test',
            'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@sender.test',
            'smtpFromName' => 'John',
            'outreachEnabled' => true,
            'sendDays' => '1,2,3,4,5',
            'sendWindowStart' => '08:30:00',
            'sendWindowEnd' => '17:00:00',
            'minDelayMinutes' => 5,
            'maxDelayMinutes' => 5,
            'dailySendCap' => 20,
            'warmupEnabled' => false,
            'verificationEnabled' => false,
            'requireVerifiedEmail' => false,
            'aiRephraseEnabled' => false,
        ], $over));
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJnext' . $n,
            'businessName' => 'Sunset Resort ' . $n,
            'city' => 'Bauang',
            'province' => 'La Union',
            'category' => 'resort_hotel',
            'email' => 'owner' . $n . '@resort' . $n . '.test',
            'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    private function email1(): array
    {
        return FlowStarters::send('s2', ['subject' => 'Quick question about {business_name}', 'body' => "Hi {business_name},\n\nJohn"]);
    }

    private function flow(array $steps, array $over = []): OutreachFlow
    {
        return OutreachFlow::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => 'Test flow',
            'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => $steps])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP,
            'sendTimes' => OutreachFlow::SEND_HOURS,
            'source' => 'test',
            'delete_status' => 'active',
        ], $over));
    }

    private function start(): array
    {
        return ['id' => 's1', 'kind' => 'start', 'data' => ['onlyVerified' => false]];
    }

    private function tick(): void
    {
        $this->artisan('outreach:flows')->assertExitCode(0);
    }

    private function sendOne(): void
    {
        $this->artisan('outreach:process-queue')->assertExitCode(0);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Manila'));
    }

    /** The table's rows, by lead id. */
    private function rows(OutreachFlow $flow, string $show = 'live'): array
    {
        $runs = $this->actingAs($this->admin())->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'show' => $show]))
            ->assertOk()->json('data.runs');
        $byLead = [];
        foreach ($runs as $row) {
            $byLead[(int) OutreachFlowRun::query()->find($row['id'])->leadId] = $row;
        }

        return $byLead;
    }

    private function sentTo(): array
    {
        return array_column(FakeNextEmailMailer::$sent, 'to');
    }

    // ==================== tests ====================

    public function test_a_first_email_shows_the_minute_picked_in_the_lead_s_reading_time_and_goes_then(): void
    {
        $this->sending();
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')], ['sendTimes' => OutreachFlow::SEND_READING]);
        $lead = $this->lead(1);

        $this->tick();
        $draft = OutreachFlowDraft::query()->firstOrFail();
        $slot = Carbon::parse($draft->sendAfter, 'Asia/Manila');
        $this->assertSame('2026-12-02', $slot->toDateString());

        $next = $this->rows($flow)[$lead->id]['next'];
        $this->assertSame('Email 1', $next['what']);
        $this->assertSame($slot->format('Y-m-d H:i'), $next['at']);
        $this->assertSame('Dec 2, ' . $slot->format('g:i A'), $next['text']);
        $this->assertFalse($next['about']);
        $this->assertFalse($next['held']);
        $this->assertSame("In the lead's reading time (5:30 AM to 7:30 AM).", $next['why']);
        $this->assertMatchesRegularExpression('/^in (19|20|21) h$/', $next['in']);

        // the sender agrees: not a minute before, then at it
        $this->travelTo($slot->copy()->subMinute());
        $this->sendOne();
        $this->assertSame([], $this->sentTo());
        $this->travelTo($slot);
        $this->sendOne();
        $this->assertSame([$lead->email], $this->sentTo());
    }

    public function test_the_queue_the_gap_and_the_daily_limit_place_each_email_as_the_sender_sends_them(): void
    {
        $this->sending(['dailySendCap' => 3]);
        // one email already went today from this mailbox, at 9:00
        $earlier = $this->lead(9);
        OutreachEmailLog::create(['usersId' => $this->admin()->id, 'leadId' => $earlier->id, 'subjectUsed' => 'Hello', 'bodyUsed' => '<p>Hi</p>',
            'status' => OutreachEmailLog::STATUS_SENT, 'sentAt' => '2026-12-01 09:00:00', 'mailbox' => 'main', 'delete_status' => 'active']);
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $a = $this->lead(1);
        $b = $this->lead(2);
        $c = $this->lead(3);

        $this->tick();
        $this->assertSame(3, OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_READY)->count());

        $rows = $this->rows($flow);
        // the next minute (the sender runs each minute)
        $this->assertSame(['2026-12-01 10:01', false, 'within a minute'], [$rows[$a->id]['next']['at'], $rows[$a->id]['next']['about'], $rows[$a->id]['next']['in']]);
        // 5 minutes after it (the gap)
        $this->assertSame(['2026-12-01 10:06', true], [$rows[$b->id]['next']['at'], $rows[$b->id]['next']['about']]);
        $this->assertSame('about Dec 1, 10:06 AM', 'about ' . $rows[$b->id]['next']['text']);
        $this->assertSame('1 other email goes first from this mailbox, a few minutes apart.', $rows[$b->id]['next']['why']);
        // 3 a day: tomorrow, when the sending hours open
        $this->assertSame('2026-12-02 08:30', $rows[$c->id]['next']['at']);
        $this->assertSame("Today's limit of 3 emails from this mailbox is used: it goes the next sending day.", $rows[$c->id]['next']['why']);

        // the sender does just that
        $this->at('2026-12-01 10:01:00');
        $this->sendOne();
        $this->at('2026-12-01 10:05:00');
        $this->sendOne();
        $this->assertSame([$a->email], $this->sentTo());
        $this->at('2026-12-01 10:06:00');
        $this->sendOne();
        $this->at('2026-12-01 16:59:00');
        $this->sendOne();
        $this->assertSame([$a->email, $b->email], $this->sentTo());
        $this->at('2026-12-02 08:29:00');
        $this->sendOne();
        $this->assertCount(2, $this->sentTo());
        $this->at('2026-12-02 08:30:00');
        $this->sendOne();
        $this->assertSame([$a->email, $b->email, $c->email], $this->sentTo());
    }

    public function test_a_lead_waiting_for_a_reply_shows_its_follow_up_if_no_reply_and_weekends_move_it(): void
    {
        $this->sending(['sendDays' => '1,2,3,4,5,6,7']);
        $flow = $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 4, false,
                [FlowStarters::end('s4', 'Replied')],
                [FlowStarters::send('s5', ['body' => 'Just checking in, {business_name}.']), FlowStarters::end('s6', 'No reply')]
            ),
        ]);
        $lead = $this->lead(1);

        $this->tick();
        $this->at('2026-12-01 10:01:00');
        $this->sendOne();
        $this->tick();
        $this->assertSame('wait_reply', OutreachFlowRun::query()->first()->currentKind);

        // no reply in 4 days: Saturday 10:01, a sending day here
        $next = $this->rows($flow)[$lead->id]['next'];
        $this->assertSame(['Follow-up', '2026-12-05 10:01', true], [$next['what'], $next['at'], $next['about']]);
        $this->assertSame('If no reply by Dec 5, 10:01 AM.', $next['if']);
        $this->assertSame('in 4 days', $next['in']);

        // a flow that sends nothing on weekends: Monday, when the sending hours open
        $flow->update(['weekends' => OutreachFlow::WEEKENDS_NO_SEND]);
        $next = $this->rows($flow->fresh())[$lead->id]['next'];
        $this->assertSame('2026-12-07 08:30', $next['at']);
        $this->assertStringContainsString('Weekend: this flow sends no emails on Saturdays and Sundays.', $next['why']);

        // and the engine and the sender agree
        $this->at('2026-12-05 10:02:00');
        $this->tick();
        $this->sendOne();
        $this->assertCount(1, $this->sentTo());
        $this->at('2026-12-07 08:30:00');
        $this->tick();
        $this->sendOne();
        $this->assertCount(2, $this->sentTo());
        $this->assertNull($this->rows($flow->fresh(), 'all')[$lead->id]['next']);   // finished: nothing more
    }

    public function test_a_reading_time_follow_up_shows_the_minutes_it_is_picked_from(): void
    {
        $this->sending();
        $flow = $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 2, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up, {business_name}.']),
            FlowStarters::end('s5'),
        ], ['sendTimes' => OutreachFlow::SEND_READING]);
        $lead = $this->lead(1);
        $this->tick();
        OutreachFlowDraft::query()->update(['sendAfter' => '2026-12-02 07:20:00']);   // late in the resort's reading time (5:30 to 7:30)
        $this->at('2026-12-02 07:20:00');
        $this->sendOne();
        $this->tick();
        $this->assertSame('2026-12-04 07:20', Carbon::parse(OutreachFlowRun::query()->first()->waitUntil, 'Asia/Manila')->format('Y-m-d H:i'));

        // the wait ends Friday 7:20, too late in that reading time (its last 15 minutes are left
        // free), and Saturday and Sunday are not sending days: Monday's reading time
        $next = $this->rows($flow)[$lead->id]['next'];
        $this->assertSame('Follow-up', $next['what']);
        $this->assertSame(['2026-12-07 05:30', '2026-12-07 07:15', true], [$next['at'], $next['until'], $next['about']]);
        $this->assertSame('Dec 7, 5:30–7:15 AM', $next['text']);
        $this->assertSame('', $next['if']);
        $this->assertSame("At a minute picked in the lead's reading time (5:30 AM to 7:30 AM).", $next['why']);

        // the engine picks inside it
        $this->at('2026-12-04 07:21:00');
        $this->tick();
        $draft = OutreachFlowDraft::query()->where('nodeId', 's4')->firstOrFail();
        $at = Carbon::parse($draft->sendAfter, 'Asia/Manila');
        $this->assertTrue($at->betweenIncluded(Carbon::parse('2026-12-07 05:30', 'Asia/Manila'), Carbon::parse('2026-12-07 07:15', 'Asia/Manila')), $at->format('Y-m-d H:i'));

        // now written: the minute picked
        $next = $this->rows($flow)[$lead->id]['next'];
        $this->assertSame([$at->format('Y-m-d H:i'), null, false], [$next['at'], $next['until'], $next['about']]);
    }

    public function test_nothing_goes_while_sending_or_the_flow_is_off_or_an_email_waits_for_your_ok(): void
    {
        $settings = $this->sending();
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $lead = $this->lead(1);
        $this->tick();

        $settings->update(['outreachEnabled' => false]);
        $next = $this->rows($flow)[$lead->id]['next'];
        $this->assertSame([true, '', 'Email 1'], [$next['held'], $next['text'], $next['what']]);
        $this->assertSame('Automatic sending is off: nothing goes out until you switch it on (Lead Finder > Flows).', $next['why']);

        $settings->update(['outreachEnabled' => true]);
        $flow->update(['status' => OutreachFlow::STATUS_OFF]);
        $this->assertSame('The flow is off: nothing goes out until you switch it on.', $this->rows($flow->fresh())[$lead->id]['next']['why']);

        $flow->update(['status' => OutreachFlow::STATUS_ON]);
        $settings->update(['smtpHost' => null]);
        $this->assertStringStartsWith('The main mailbox cannot send yet', $this->rows($flow->fresh())[$lead->id]['next']['why']);

        $settings->update(['smtpHost' => 'smtp.example.test']);
        OutreachFlowDraft::query()->update(['status' => OutreachFlowDraft::STATUS_APPROVAL]);
        OutreachFlowRun::query()->update(['status' => OutreachFlowRun::STATUS_APPROVAL]);
        $next = $this->rows($flow->fresh())[$lead->id]['next'];
        $this->assertTrue($next['held']);
        $this->assertSame('Waiting for your OK in Review; then it goes at the next free sending minute.', $next['why']);
    }

    public function test_the_range_is_what_the_engine_picks_from_and_the_relative_times_read_plainly(): void
    {
        $settings = $this->sending();
        $flow = $this->flow([$this->start(), $this->email1()], ['sendTimes' => OutreachFlow::SEND_READING]);
        $lead = $this->lead(1);
        $times = new SendTime($settings);
        $from = Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila');

        [$earliest, $latest] = $times->span($flow, $lead, $from);
        $this->assertSame(['2026-12-02 05:30', '2026-12-02 07:15'], [$earliest->format('Y-m-d H:i'), $latest->format('Y-m-d H:i')]);
        for ($i = 0; $i < 20; $i++) {
            $slot = $times->slot($flow, $lead, $from);
            $this->assertTrue($slot->betweenIncluded($earliest, $latest));
        }
        $this->assertSame('2026-12-02 05:30', $times->slot($flow, $lead, $from, false)->format('Y-m-d H:i'));

        $now = Carbon::parse('2026-12-01 10:00:00', 'Asia/Manila');
        $this->assertSame('within a minute', NextSend::relative($now->copy()->addSeconds(40), $now));
        $this->assertSame('in 25 min', NextSend::relative($now->copy()->addMinutes(25), $now));
        $this->assertSame('in 3 h', NextSend::relative($now->copy()->addMinutes(170), $now));
        $this->assertSame('in 2 days', NextSend::relative($now->copy()->addHours(50), $now));
    }

    /**
     * (2026-12-25, the user: "1 here should also be clickable to show which lead or business is
     * in the process pending") A step's "N here" opens the leads at that step now, each with
     * what comes next: the runs list for one step (nodeId), the same leads the number counts.
     */
    public function test_a_step_s_here_number_lists_the_leads_at_that_step_now_with_what_comes_next(): void
    {
        $this->sending();
        $flow = $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 2, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up, {business_name}.']),
            FlowStarters::end('s5'),
        ]);
        $leads = [$this->lead(1), $this->lead(2), $this->lead(3)];
        $this->tick();
        $this->at('2026-12-01 10:01:00');
        $this->sendOne();
        $this->tick();

        $waiting = OutreachFlowRun::query()->where('currentNodeId', 's3')->get();
        $this->assertCount(1, $waiting);
        $stillAtEmail = OutreachFlowRun::query()->where('currentNodeId', 's2')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $stillAtEmail);

        $nodes = $this->actingAs($this->admin())->getJson(route('outreach.aiflows.get', ['id' => $flow->id]))->assertOk()->json('data.stats.nodes');
        $this->assertStringContainsString('1 here', $nodes['s3']['text']);
        $this->assertStringContainsString('2 here', $nodes['s2']['text']);

        $graph = FlowGraph::from($flow->graph);
        $at = $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'nodeId' => 's3']))->assertOk()->json('data');
        $this->assertSame(1, $at['total']);
        $this->assertSame(['id' => 's3', 'label' => $graph->label('s3')], $at['step']);
        $this->assertSame([(int) $waiting[0]->id], array_column($at['runs'], 'id'));
        $row = $at['runs'][0];
        $lead = collect($leads)->firstWhere('id', $waiting[0]->leadId);
        $this->assertSame([$lead->businessName, $lead->email, 'Bauang, La Union'], [$row['lead'], $row['email'], $row['place']]);
        $this->assertSame('Follow-up', $row['next']['what']);

        $at = $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'nodeId' => 's2']))->assertOk()->json('data');
        $this->assertSame(2, $at['total']);
        $this->assertEqualsCanonicalizing($stillAtEmail, array_column($at['runs'], 'id'));
        $this->assertSame(['Email 1', 'Email 1'], array_column(array_column($at['runs'], 'next'), 'what'));

        // only who is there now, whatever "show" says: a stopped lead is not at the step any more
        $waiting[0]->update(['status' => OutreachFlowRun::STATUS_STOPPED]);
        $at = $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'nodeId' => 's3', 'show' => 'all']))->assertOk()->json('data');
        $this->assertSame([0, []], [$at['total'], $at['runs']]);
        $nodes = $this->getJson(route('outreach.aiflows.get', ['id' => $flow->id]))->json('data.stats.nodes');
        $this->assertStringNotContainsString('here', $nodes['s3']['text']);
        // a step the flow no longer has
        $this->assertSame('A removed step', $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'nodeId' => 's9']))->json('data.step.label'));

        // the whole list is as it was, and the page opens the list from the number
        $this->assertCount(2, $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id]))->json('data.runs'));
        $this->assertNull($this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id]))->json('data.step'));
        $this->get(route('outreach.aiflows.edit', ['id' => $flow->id]))->assertOk()
            ->assertSee('id="hereModal"', false)
            ->assertSee("'here': 'See who is at this step now and what comes next for each'", false)
            ->assertSee('openHere(info.nodeId);', false);
    }
}

class FakeNextEmailMailer extends SmtpMailerService
{
    public static array $sent = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $inReplyTo = null,
        array $references = [],
        array $headers = []
    ): array {
        self::$sent[] = ['to' => $toEmail, 'subject' => $subject];

        return ['success' => true, 'messageId' => 'next' . count(self::$sent) . '@sender.test', 'response' => '250 OK', 'error' => null];
    }
}
