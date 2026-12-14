<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\EmailFlowConversion;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Models\User;
use Carbon\Carbon;

/**
 * The move of the old Email Flow into Flows (migration 2026_12_14_160020), on the kind of
 * data production has after two weeks of real sending: leads part-way through the
 * emails, overdue, finished, replied, bounced, unsubscribed, failed, on the do-not-email
 * list, deleted, never emailed, only failed attempts, and a lead already in another flow.
 * Then weeks of the real crons run, and every lead's emails are checked: the next email
 * when the old Email Flow would have sent it, in the same thread, never twice, never
 * skipped. Also: running it twice, several accounts, and an email the old sender sent in
 * the minute of the deploy. SMTP is faked.
 */
class LeadFinderEmailFlowMoveTest extends OutreachTestCase
{
    /** @var array<int, OutreachEmailTemplate> sendOrder => template */
    private array $t = [];

    /** @var array<string, OutreachLead> */
    private array $leads = [];

    private int $logNo = 0;

    protected function setUp(): void
    {
        parent::setUp();

        FakeMoveMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeMoveMailer($params['settings']);
        });
    }

    // ==================== helpers ====================

    private function sendingSettings(User $user, array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'usersId' => $user->id,
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => 587,
            'smtpUsername' => 'john@sender.test',
            'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@sender.test',
            'smtpFromName' => 'John',
            'outreachEnabled' => true,
            'sendDays' => '1,2,3,4,5,6,7',
            'sendWindowStart' => '00:00:00',
            'sendWindowEnd' => '23:59:59',
            'minDelayMinutes' => 0,
            'maxDelayMinutes' => 0,
            'dailySendCap' => 50,
            'warmupEnabled' => false,
            'verificationEnabled' => false,
            'requireVerifiedEmail' => false,
            'aiRephraseEnabled' => false,
            'noReplyAfterDays' => 14,
        ], $over));
    }

    /** Email 1 + two follow-ups (3 and 4 days), as the account set them up on the Email Flow page. */
    private function templates(User $user): void
    {
        foreach ([1 => 3, 2 => 3, 3 => 4] as $order => $wait) {
            $this->t[$order] = OutreachEmailTemplate::create([
                'usersId' => $user->id,
                'name' => $order === 1 ? 'Email 1' : 'Follow-up ' . ($order - 1),
                'subjectTemplate' => $order === 1 ? 'Quick question about {business_name}' : '',
                'bodyTemplate' => '<p>Hi {business_name}, message ' . $order . '.</p>',
                'isActive' => true,
                'sendOrder' => $order,
                'waitDays' => $wait,
                'timesUsed' => 0,
                'delete_status' => 'active',
            ]);
        }

        // Switched off and deleted templates were never sent by the old Email Flow.
        OutreachEmailTemplate::create([
            'usersId' => $user->id, 'name' => 'Old idea', 'subjectTemplate' => 'Old', 'bodyTemplate' => '<p>Old</p>',
            'isActive' => false, 'sendOrder' => 4, 'waitDays' => 2, 'timesUsed' => 0, 'delete_status' => 'active',
        ]);
        OutreachEmailTemplate::create([
            'usersId' => $user->id, 'name' => 'Gone', 'subjectTemplate' => 'Gone', 'bodyTemplate' => '<p>Gone</p>',
            'isActive' => true, 'sendOrder' => 5, 'waitDays' => 2, 'timesUsed' => 0, 'delete_status' => 'deleted',
        ]);
    }

    private function lead(string $key, array $over = [], ?User $user = null): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => ($user ?? $this->admin())->id,
            'placeId' => 'ChIJmove' . $key . ($user ? $user->id : ''),
            'businessName' => 'Sunset Resort ' . $key,
            'city' => 'Bauang',
            'province' => 'La Union',
            'email' => 'owner' . strtolower($key) . '@resort' . strtolower($key) . '.test',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED,
            'outreachStatus' => OutreachLead::OUTREACH_CONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $this->leads[$key] = $lead->fresh();
    }

    /** An email the old Email Flow sent (outreach:process-queue before the move). */
    private function old(OutreachLead $lead, int $order, string $at, string $status = OutreachEmailLog::STATUS_SENT, array $over = []): OutreachEmailLog
    {
        $this->logNo++;

        return OutreachEmailLog::create(array_merge([
            'usersId' => $lead->usersId,
            'leadId' => $lead->id,
            'templateId' => $this->t[$order]->id,
            'messageId' => 'old' . $this->logNo . '@sender.test',
            'trackingId' => str_pad('old' . $this->logNo, 32, 'x'),
            'subjectUsed' => ($order === 1 ? '' : 'Re: ') . 'Quick question about ' . $lead->businessName,
            'bodyUsed' => '<p>Hi ' . $lead->businessName . ', message ' . $order . '.</p>',
            'status' => $status,
            'isFollowUp' => $order > 1,
            'sentAt' => $status === OutreachEmailLog::STATUS_FAILED ? null : Carbon::parse($at, 'Asia/Manila'),
            'errorMessage' => $status === OutreachEmailLog::STATUS_FAILED ? '421 try again later' : null,
            'delete_status' => 'active',
        ], $over));
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Manila'));
    }

    private function move(): void
    {
        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_14_160020_fold_email_flow_into_flows.php'))->up();
    }

    private function importCopy(): void
    {
        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_14_160010_import_email_sequences_into_flows.php'))->up();
    }

    /** One run of the crons at this time: flows move, emails go one by one, flows move. */
    private function slot(string $time): void
    {
        $this->at($time);
        $this->artisan('outreach:flows')->assertExitCode(0);

        for ($i = 0; $i < 10; $i++) {
            $before = count(FakeMoveMailer::$sent);
            $this->artisan('outreach:process-queue')->assertExitCode(0);

            if (count(FakeMoveMailer::$sent) === $before) {
                break;
            }
        }

        $this->artisan('outreach:flows')->assertExitCode(0);
    }

    private function runOf(string $key): ?OutreachFlowRun
    {
        return OutreachFlowRun::query()->where('leadId', $this->leads[$key]->id)->orderBy('id')->first();
    }

    /** sendOrder of every email the lead got (sent or bounced), in order. */
    private function got(string $key): array
    {
        $orders = [];
        foreach ($this->t as $order => $template) {
            $orders[(int) $template->id] = $order;
        }

        return OutreachEmailLog::query()->where('leadId', $this->leads[$key]->id)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt')
            ->orderBy('sentAt')->orderBy('id')->get()
            ->map(function ($log) use ($orders) {
                return $orders[(int) $log->templateId] ?? 0;
            })->all();
    }

    private function newMail(string $key): array
    {
        return array_values(array_filter(FakeMoveMailer::$sent, function ($mail) use ($key) {
            return $mail['to'] === $this->leads[$key]->email;
        }));
    }

    /**
     * Two weeks of the old Email Flow on one account (it started sending 2026-12-02).
     */
    private function productionLikeData(): void
    {
        $admin = $this->admin();
        $this->sendingSettings($admin);
        $this->templates($admin);

        // A: Email 1 two days ago; Follow-up 1 is due tomorrow 10:00.
        $this->lead('A');
        $this->old($this->leads['A'], 1, '2026-12-12 10:00:00');

        // B: Email 1 + Follow-up 1; Follow-up 2 was due 12-12 09:30 (the queue fell behind).
        $this->lead('B');
        $this->old($this->leads['B'], 1, '2026-12-05 09:00:00');
        $this->old($this->leads['B'], 2, '2026-12-08 09:30:00');

        // C: got all three; waiting out the 14 "no reply" days (until 12-23 10:00).
        $this->lead('C');
        $this->old($this->leads['C'], 1, '2026-12-02 10:00:00');
        $this->old($this->leads['C'], 2, '2026-12-05 10:00:00');
        $this->old($this->leads['C'], 3, '2026-12-09 10:00:00');

        // C2: got all three long ago; "no reply" is over.
        $this->lead('C2');
        $this->old($this->leads['C2'], 1, '2026-11-01 10:00:00');
        $this->old($this->leads['C2'], 2, '2026-11-04 10:00:00');
        $this->old($this->leads['C2'], 3, '2026-11-08 10:00:00');

        // D: replied after Email 1.
        $this->lead('D', ['outreachStatus' => OutreachLead::OUTREACH_REPLIED, 'repliedAt' => '2026-12-11 08:00:00']);
        $this->old($this->leads['D'], 1, '2026-12-10 10:00:00');

        // E: Email 1 bounced.
        $this->lead('E', ['outreachStatus' => OutreachLead::OUTREACH_BOUNCED]);
        $this->old($this->leads['E'], 1, '2026-12-10 10:05:00', OutreachEmailLog::STATUS_BOUNCED);

        // F: unsubscribed after Follow-up 1.
        $this->lead('F', ['outreachStatus' => OutreachLead::OUTREACH_UNSUBSCRIBED]);
        $this->old($this->leads['F'], 1, '2026-12-03 10:00:00');
        $this->old($this->leads['F'], 2, '2026-12-06 10:00:00');
        OutreachSuppression::record($admin->id, $this->leads['F']->email, OutreachSuppression::REASON_UNSUBSCRIBED);

        // G: Follow-up 1 failed three times in a row; the old sender gave up ("failed").
        $this->lead('G', ['outreachStatus' => OutreachLead::OUTREACH_FAILED]);
        $this->old($this->leads['G'], 1, '2026-12-04 10:00:00');
        foreach (['2026-12-07 10:00:00', '2026-12-07 11:00:00', '2026-12-07 12:00:00'] as $at) {
            $this->old($this->leads['G'], 2, $at, OutreachEmailLog::STATUS_FAILED);
        }

        // H: Email 1 went, but the status stayed "queued"; Follow-up 1 is overdue.
        $this->lead('H', ['outreachStatus' => OutreachLead::OUTREACH_QUEUED]);
        $this->old($this->leads['H'], 1, '2026-12-10 11:00:00');

        // I: never emailed. Q: picked ("queued") but never emailed.
        $this->lead('I', ['outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED]);
        $this->lead('Q', ['outreachStatus' => OutreachLead::OUTREACH_QUEUED]);

        // J: emailed, then deleted.
        $this->lead('J', ['delete_status' => 'deleted']);
        $this->old($this->leads['J'], 1, '2026-12-09 10:00:00');

        // K: emailed, then put on the do-not-email list by hand.
        $this->lead('K');
        $this->old($this->leads['K'], 1, '2026-12-11 10:00:00');
        OutreachSuppression::record($admin->id, $this->leads['K']->email, OutreachSuppression::REASON_MANUAL);

        // L: Email 1 five minutes before the move.
        $this->lead('L');
        $this->old($this->leads['L'], 1, '2026-12-14 15:55:00');

        // M: only failed attempts (never really sent).
        $this->lead('M', ['outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED]);
        $this->old($this->leads['M'], 1, '2026-12-13 10:00:00', OutreachEmailLog::STATUS_FAILED);
    }

    /** N: in an AI flow (made after 160010, now switched off), with its own email. */
    private function aiFlowLead(): void
    {
        $admin = $this->admin();
        $this->lead('N');
        $ai = OutreachFlow::create([
            'usersId' => $admin->id,
            'name' => 'My AI flow',
            'status' => OutreachFlow::STATUS_OFF,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [
                FlowStarters::start('s1'),
                FlowStarters::send('s2', ['subject' => 'Hello {business_name}', 'body' => 'Hi']),
                FlowStarters::waitReply('s3', 3, false, [FlowStarters::end('s4')], [FlowStarters::end('s5')]),
            ]])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP,
            'source' => 'test',
            'delete_status' => 'active',
        ]);
        $aiRun = OutreachFlowRun::create([
            'usersId' => $admin->id, 'flowId' => $ai->id, 'leadId' => $this->leads['N']->id, 'activeLeadId' => $this->leads['N']->id,
            'status' => OutreachFlowRun::STATUS_ACTIVE, 'currentNodeId' => 's3', 'currentKind' => 'wait_reply',
            'sentCount' => 1, 'startedAt' => '2026-12-13 10:00:00', 'nodeEnteredAt' => '2026-12-13 10:00:00',
            'waitUntil' => '2026-12-16 10:00:00', 'nextAt' => '2026-12-16 10:00:00', 'delete_status' => 'active',
        ]);
        OutreachEmailLog::create([
            'usersId' => $admin->id, 'leadId' => $this->leads['N']->id, 'templateId' => null, 'messageId' => 'ai1@sender.test',
            'trackingId' => str_pad('ai1', 32, 'x'), 'subjectUsed' => 'Hello Sunset Resort N', 'bodyUsed' => 'Hi', 'status' => 'sent',
            'isFollowUp' => false, 'sentAt' => '2026-12-13 10:00:00', 'flowId' => $ai->id, 'flowRunId' => $aiRun->id, 'flowNodeId' => 's2',
            'delete_status' => 'active',
        ]);
    }

    // ==================== the move ====================

    public function test_every_kind_of_lead_carries_on_at_the_right_step_and_nobody_gets_an_email_twice(): void
    {
        $this->productionLikeData();
        $admin = $this->admin();

        // 160010 ran on production first (an OFF copy), an AI flow was tried, then this release's 160020.
        $this->at('2026-12-14 15:00:00');
        $this->importCopy();
        $copy = OutreachFlow::query()->where('usersId', $admin->id)->firstOrFail();
        $this->at('2026-12-14 15:10:00');
        $this->aiFlowLead();
        $this->at('2026-12-14 16:00:00');
        $this->move();

        // ---- the flow: the untouched copy became "Email Flow", on, letting new leads in
        $flows = OutreachFlow::query()->where('usersId', $admin->id)->where('source', '!=', 'test')->get();
        $this->assertCount(1, $flows);
        $flow = $flows->first();
        $this->assertSame((int) $copy->id, (int) $flow->id);
        $this->assertSame(['Email Flow', 'email_flow', OutreachFlow::STATUS_ON], [$flow->name, $flow->source, $flow->status]);
        $graph = FlowGraph::from($flow->graph);
        $this->assertTrue($graph->start()['data']['newLeads']);
        $this->assertFalse($graph->start()['data']['onlyVerified']);
        $sends = $graph->mainSends();
        $this->assertSame([(int) $this->t[1]->id, (int) $this->t[2]->id, (int) $this->t[3]->id], array_map(function ($send) use ($graph) {
            return (int) $graph->node($send['id'])['data']['templateId'];
        }, $sends));

        // ---- the runs
        $expect = [
            'A' => [OutreachFlowRun::STATUS_ACTIVE, 1, '2026-12-15 10:00'],
            'B' => [OutreachFlowRun::STATUS_ACTIVE, 2, '2026-12-12 09:30'],
            'C' => [OutreachFlowRun::STATUS_ACTIVE, 3, '2026-12-23 10:00'],
            'C2' => [OutreachFlowRun::STATUS_ACTIVE, 3, '2026-11-22 10:00'],
            'D' => [OutreachFlowRun::STATUS_DONE, 1, null],
            'E' => [OutreachFlowRun::STATUS_STOPPED, 1, null],
            'F' => [OutreachFlowRun::STATUS_STOPPED, 2, null],
            'G' => [OutreachFlowRun::STATUS_STOPPED, 1, null],
            'H' => [OutreachFlowRun::STATUS_ACTIVE, 1, '2026-12-13 11:00'],
            'K' => [OutreachFlowRun::STATUS_STOPPED, 1, null],
            'L' => [OutreachFlowRun::STATUS_ACTIVE, 1, '2026-12-17 15:55'],
        ];
        foreach ($expect as $key => [$status, $sent, $until]) {
            $run = $this->runOf($key);
            $this->assertNotNull($run, $key);
            $this->assertSame((int) $flow->id, (int) $run->flowId, $key);
            $this->assertSame($status, $run->status, $key);
            $this->assertSame($sent, (int) $run->sentCount, $key);
            $this->assertSame($until, $run->waitUntil ? Carbon::parse($run->waitUntil)->format('Y-m-d H:i') : null, $key);
            $this->assertSame($status === OutreachFlowRun::STATUS_ACTIVE ? (int) $this->leads[$key]->id : null, $run->activeLeadId ? (int) $run->activeLeadId : null, $key);
            $this->assertSame('wait_reply', $run->currentKind, $key);
        }
        foreach (['I', 'Q', 'J', 'M'] as $key) {
            $this->assertNull($this->runOf($key), $key);
        }
        $this->assertSame(1, OutreachFlowRun::query()->where('leadId', $this->leads['N']->id)->count());
        $this->assertSame('My AI flow', OutreachFlow::find($this->runOf('N')->flowId)->name);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $this->leads['H']->fresh()->outreachStatus);

        // ---- the emails joined their runs; the others did not move
        $this->assertSame(0, OutreachEmailLog::query()->whereIn('status', ['sent', 'bounced'])->whereNull('flowRunId')
            ->whereNotIn('leadId', [$this->leads['J']->id])->count());
        $this->assertNull(OutreachEmailLog::query()->where('leadId', $this->leads['J']->id)->first()->flowRunId);
        $this->assertSame(0, OutreachEmailLog::query()->where('leadId', $this->leads['M']->id)->whereNotNull('flowRunId')->count());
        $b = OutreachEmailLog::query()->where('leadId', $this->leads['B']->id)->orderBy('sentAt')->get();
        $this->assertSame([$sends[0]['id'], $sends[1]['id']], $b->pluck('flowNodeId')->all());

        // ---- the timeline says where they came from
        $this->assertSame('Came over from the old Email Flow (2 emails sent before).', OutreachFlowEvent::query()
            ->where('runId', $this->runOf('B')->id)->where('type', OutreachFlowEvent::TYPE_ENTER)->value('summary'));
        $this->assertSame(2, OutreachFlowEvent::query()->where('runId', $this->runOf('B')->id)->where('type', OutreachFlowEvent::TYPE_SENT)->whereNotNull('emailLogId')->count());
        $this->assertSame(1, OutreachFlowEvent::query()->where('runId', $this->runOf('D')->id)->where('type', OutreachFlowEvent::TYPE_REPLY)->count());

        // ---- running it again changes nothing
        $counts = [OutreachFlow::count(), OutreachFlowRun::count(), OutreachFlowEvent::count(), OutreachEmailLog::whereNull('flowRunId')->count()];
        $this->move();
        $this->assertSame($counts, [OutreachFlow::count(), OutreachFlowRun::count(), OutreachFlowEvent::count(), OutreachEmailLog::whereNull('flowRunId')->count()]);

        // ---- the Flows page and the dashboard read the moved data
        $data = $this->actingAs($admin)->getJson(route('outreach.flow.data'))->assertOk()->json('data.counts');
        $this->assertSame(7, $data['inFlows']);            // A B C C2 H L + N (AI flow)
        $this->assertSame(3, $data['ready']);              // I Q M
        $this->assertSame(1, $data['replied']);
        $this->assertSame(1, $data['bounced']);
        $this->assertSame(1, $data['unsubscribed']);
        $this->actingAs($admin)->get(route('outreach.dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('outreach.aiflows.edit', ['id' => $flow->id]))->assertOk()->assertSee('Email Flow');

        // ---- three weeks of the real crons, twice a day
        $this->slot('2026-12-14 16:00:00');

        // B's overdue Follow-up 2 and H's overdue Follow-up 1 go at once; C2 ends; I, Q, M start.
        $this->assertSame([1, 2, 3], $this->got('B'));
        $this->assertSame([1, 2], $this->got('H'));
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $this->runOf('C2')->status);
        $this->assertSame([1], $this->got('I'));
        $this->assertSame([1], $this->got('Q'));
        $this->assertSame([1], $this->got('M'));
        $this->assertSame([1], $this->got('A'));

        for ($day = Carbon::parse('2026-12-15', 'Asia/Manila'); $day->lte(Carbon::parse('2027-01-06', 'Asia/Manila')); $day->addDay()) {
            $this->slot($day->format('Y-m-d') . ' 10:01:00');
            $this->slot($day->format('Y-m-d') . ' 16:01:00');
        }

        // Every lead: each email once, in order, none skipped; the finished ones got nothing more.
        $final = [
            'A' => [1, 2, 3], 'B' => [1, 2, 3], 'C' => [1, 2, 3], 'C2' => [1, 2, 3], 'D' => [1], 'E' => [1], 'F' => [1, 2],
            'G' => [1], 'H' => [1, 2, 3], 'I' => [1, 2, 3], 'Q' => [1, 2, 3], 'J' => [1], 'K' => [1], 'L' => [1, 2, 3], 'M' => [1, 2, 3],
        ];
        foreach ($final as $key => $orders) {
            $this->assertSame($orders, $this->got($key), $key);
        }
        foreach (['C', 'C2', 'D', 'E', 'F', 'G', 'J', 'K'] as $key) {
            $this->assertSame([], $this->newMail($key), $key);
        }
        $this->assertSame(0, OutreachFlowRun::query()->where('flowId', $flow->id)->live()->count());

        // When: the next email went when the old Email Flow would have sent it (first run after it was due).
        $sentAt = function (string $key, int $order) {
            $log = OutreachEmailLog::query()->where('leadId', $this->leads[$key]->id)->where('templateId', $this->t[$order]->id)->first();

            return Carbon::parse($log->sentAt)->format('Y-m-d H:i');
        };
        $this->assertSame('2026-12-15 10:01', $sentAt('A', 2));     // Email 1 12-12 10:00 + 3 days
        $this->assertSame('2026-12-19 10:01', $sentAt('A', 3));     // + 4 days
        $this->assertSame('2026-12-14 16:00', $sentAt('B', 3));     // overdue
        $this->assertSame('2026-12-17 16:01', $sentAt('L', 2));     // 12-14 15:55 + 3 days
        $this->assertSame('2026-12-14 16:00', $sentAt('H', 2));     // overdue
        $this->assertSame('2026-12-18 16:01', $sentAt('H', 3));

        // Same thread: A's follow-ups answer the old Email 1, with its subject.
        $a = $this->newMail('A');
        $aOld = OutreachEmailLog::query()->where('leadId', $this->leads['A']->id)->where('templateId', $this->t[1]->id)->first();
        $this->assertSame('Re: Quick question about Sunset Resort A', $a[0]['subject']);
        $this->assertSame($aOld->messageId, $a[0]['inReplyTo']);
        $this->assertSame([$aOld->messageId], $a[0]['references']);
        $this->assertSame($a[0]['messageId'], $a[1]['inReplyTo']);
        $this->assertSame([$aOld->messageId, $a[0]['messageId']], $a[1]['references']);
        $this->assertStringContainsString('message 2', $a[0]['body']);
        $this->assertStringContainsString('message 3', $a[1]['body']);

        // B's Follow-up 2 continues B's old thread (Email 1, Follow-up 1).
        $bMail = $this->newMail('B')[0];
        $this->assertSame('Re: Quick question about Sunset Resort B', $bMail['subject']);
        $this->assertSame([$b[0]->messageId, $b[1]->messageId], $bMail['references']);

        // New leads start their own thread.
        $this->assertSame('Quick question about Sunset Resort I', $this->newMail('I')[0]['subject']);
        $this->assertNull($this->newMail('I')[0]['inReplyTo']);
    }

    public function test_each_account_gets_its_own_flow_the_way_its_email_flow_was(): void
    {
        // Account 1: sending on, an AI flow switched on after 160010 -> "Email Flow" on, but no
        // new leads (the AI flow keeps taking them, as it did before the move).
        $one = $this->admin();
        $this->sendingSettings($one);
        $this->templates($one);
        $this->lead('A');
        $this->old($this->leads['A'], 1, '2026-12-12 10:00:00');

        // Account 2: sending off, and the OFF copy from 160010 was renamed (touched) -> a new "Email Flow", off.
        $two = $this->admin('two@example.test');
        $this->sendingSettings($two, ['outreachEnabled' => false]);
        OutreachEmailTemplate::create([
            'usersId' => $two->id, 'name' => 'Hello', 'subjectTemplate' => 'Hello {business_name}', 'bodyTemplate' => '<p>Hi</p>',
            'isActive' => true, 'sendOrder' => 1, 'waitDays' => 3, 'timesUsed' => 0, 'delete_status' => 'active',
        ]);

        // Account 3: no templates -> nothing to move.
        $three = $this->admin('three@example.test');
        $this->sendingSettings($three);

        $this->at('2026-12-14 15:00:00');
        $this->importCopy();
        $aiOn = OutreachFlow::create([
            'usersId' => $one->id, 'name' => 'AI flow', 'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [FlowStarters::start('s1'), FlowStarters::send('s2', ['subject' => 'Hi', 'body' => 'Hi']), FlowStarters::end('s3')]])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP, 'source' => 'test', 'delete_status' => 'active',
        ]);
        $copyTwo = OutreachFlow::query()->where('usersId', $two->id)->firstOrFail();
        $this->at('2026-12-14 15:30:00');
        $copyTwo->update(['name' => 'My own version']);

        $this->at('2026-12-14 16:00:00');
        $summaries = (new EmailFlowConversion())->run();
        $this->assertSame(['reused', 'made', 'none'], array_column($summaries, 'flow'));

        $flowOne = OutreachFlow::query()->where('usersId', $one->id)->where('source', 'email_flow')->firstOrFail();
        $this->assertSame(OutreachFlow::STATUS_ON, $flowOne->status);
        $this->assertFalse(FlowGraph::from($flowOne->graph)->start()['data']['newLeads']);
        $this->assertSame(OutreachFlow::STATUS_ON, $aiOn->fresh()->status);
        $this->assertSame(OutreachFlowRun::STATUS_ACTIVE, $this->runOf('A')->status);
        $this->assertSame((int) $flowOne->id, (int) $this->runOf('A')->flowId);

        $flowsTwo = OutreachFlow::query()->where('usersId', $two->id)->orderBy('id')->get();
        $this->assertSame(['My own version', 'Email Flow'], $flowsTwo->pluck('name')->all());
        $this->assertSame([OutreachFlow::STATUS_OFF, OutreachFlow::STATUS_OFF], $flowsTwo->pluck('status')->all());
        $this->assertTrue(FlowGraph::from($flowsTwo[1]->graph)->start()['data']['newLeads']);

        $this->assertSame(0, OutreachFlow::query()->where('usersId', $three->id)->count());

        // Account 1's new leads go to the AI flow; A still gets its follow-up from "Email Flow".
        $this->lead('B', ['outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED, 'isEmailValid' => true]);
        $this->slot('2026-12-15 10:01:00');
        $this->assertSame((int) $aiOn->id, (int) $this->runOf('B')->flowId);
        $this->assertSame([1, 2], $this->got('A'));
    }

    // ==================== the minute of the deploy ====================

    public function test_an_email_the_old_sender_sent_during_the_move_is_not_sent_again(): void
    {
        $admin = $this->admin();
        $this->sendingSettings($admin);
        $this->templates($admin);
        $this->lead('A');
        $this->old($this->leads['A'], 1, '2026-12-11 10:00:00');
        $this->lead('B');
        $this->old($this->leads['B'], 1, '2026-12-11 10:00:00');

        $this->at('2026-12-14 16:00:00');
        $this->move();

        // The old release, still live for a minute, sent A's Follow-up 1 and (wrongly timed) B's Follow-up 2.
        $this->old($this->leads['A'], 2, '2026-12-14 16:00:00');
        $this->old($this->leads['B'], 3, '2026-12-14 16:00:00');

        $this->slot('2026-12-14 16:31:00');

        // A: the flow takes that email as its Follow-up 1 instead of sending it again.
        $this->assertSame([], $this->newMail('A'));
        $runA = $this->runOf('A');
        $this->assertSame(2, (int) $runA->sentCount);
        $this->assertSame(OutreachFlowRun::STATUS_ACTIVE, $runA->status);
        $this->assertSame(0, OutreachEmailLog::query()->where('leadId', $this->leads['A']->id)->whereNull('flowRunId')->count());

        // B: an email the flow did not expect -> it waits for you, nothing is sent.
        $this->assertSame([], $this->newMail('B'));
        $runB = $this->runOf('B');
        $this->assertSame(OutreachFlowRun::STATUS_NEEDS_YOU, $runB->status);
        $this->assertStringContainsString('got an email outside the flow', (string) $runB->note);

        // A carries on with Follow-up 2, once, in the same thread.
        for ($day = Carbon::parse('2026-12-15', 'Asia/Manila'); $day->lte(Carbon::parse('2026-12-22', 'Asia/Manila')); $day->addDay()) {
            $this->slot($day->format('Y-m-d') . ' 10:01:00');
        }
        $this->assertSame([1, 2, 3], $this->got('A'));
        $mail = $this->newMail('A');
        $this->assertCount(1, $mail);
        $this->assertSame('Re: Quick question about Sunset Resort A', $mail[0]['subject']);
        $this->assertCount(2, $mail[0]['references']);
    }
}

class FakeMoveMailer extends SmtpMailerService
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
        $messageId = 'move' . (count(self::$sent) + 1) . '@sender.test';

        self::$sent[] = [
            'to' => $toEmail,
            'subject' => $subject,
            'body' => $htmlBody,
            'inReplyTo' => $inReplyTo,
            'references' => $references,
            'headers' => $headers,
            'messageId' => $messageId,
        ];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}
