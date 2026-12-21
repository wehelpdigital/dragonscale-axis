<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\OpenTracker;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use App\Modules\OutreachEngine\Support\Businesses;
use Carbon\Carbon;

/**
 * Lead Finder > Flows: the emails behind "N emails sent" and "N opened" (2026-12-21), one email as
 * it went out, and "Send a test" to an address the admin types (counts nothing, changes nothing).
 * The emails are sent by the real flow engine; SMTP is faked.
 */
class LeadFinderFlowEmailsTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FakeFlowEmailsMailer::$sent = [];
        FakeFlowEmailsMailer::$fail = null;
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeFlowEmailsMailer($params['settings']);
        });
    }

    // ==================== helpers ====================

    private function sendingSettings(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.gmail.com', 'smtpPort' => 587, 'smtpUsername' => 'john@sender.test', 'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@sender.test', 'smtpFromName' => 'John',
            'outreachEnabled' => true, 'sendDays' => '1,2,3,4,5,6,7', 'sendWindowStart' => '00:00:00', 'sendWindowEnd' => '23:59:59',
            'minDelayMinutes' => 0, 'maxDelayMinutes' => 0, 'dailySendCap' => 20, 'warmupEnabled' => true, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 1,
            'verificationEnabled' => false, 'requireVerifiedEmail' => false, 'aiRephraseEnabled' => false, 'noReplyAfterDays' => 14,
        ], $over));
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJemails' . $n, 'businessName' => 'Sunset Resort ' . $n,
            'city' => 'Bauang', 'province' => 'La Union', 'email' => 'owner' . $n . '@resort' . $n . '.test',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED, 'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    private function flow(string $name = 'Cold email', array $over = []): OutreachFlow
    {
        return OutreachFlow::create(array_merge([
            'usersId' => $this->admin()->id, 'name' => $name, 'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [
                ['id' => 's1', 'kind' => 'start', 'data' => ['onlyVerified' => false]],
                FlowStarters::send('s2', ['subject' => 'Quick question about {business_name}', 'body' => "Hi {business_name},\n\nWe help resorts take bookings online: www.johntugare.test\n\nJohn"]),
                FlowStarters::end('s3', 'Done'),
            ]])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP, 'source' => 'test', 'delete_status' => 'active',
        ], $over));
    }

    /** Let the flows take the leads in, then send every email that is due. */
    private function sendAll(int $times): void
    {
        $this->artisan('outreach:flows')->assertExitCode(0);

        for ($i = 0; $i < $times; $i++) {
            $this->travel(2)->minutes();
            $this->artisan('outreach:process-queue')->assertExitCode(0);
        }
    }

    private function logOf(OutreachLead $lead): OutreachEmailLog
    {
        return OutreachEmailLog::query()->where('leadId', $lead->id)->firstOrFail();
    }

    /** Everything a test send must leave alone. */
    private function snapshot(): array
    {
        return [
            OutreachEmailLog::query()->count(),
            OutreachEmailLog::query()->sum('openCount'),
            OutreachLead::query()->orderBy('id')->get(['id', 'outreachStatus', 'interestStatus', 'flowStage'])->toArray(),
            OutreachFlowRun::query()->orderBy('id')->get(['id', 'status', 'currentNodeId', 'sentCount'])->toArray(),
            OutreachFlowEvent::query()->count(),
            OutreachSuppression::query()->count(),
            (string) OutreachSetting::query()->value('warmupStartedOn'),
        ];
    }

    // ==================== the lists ====================

    public function test_the_sent_and_opened_numbers_open_the_emails_behind_them(): void
    {
        $this->sendingSettings();
        $flow = $this->flow();
        $one = $this->lead(1);
        $two = $this->lead(2);
        $this->sendAll(2);
        $this->assertCount(2, FakeFlowEmailsMailer::$sent);

        // lead 1 opens its email twice, a few minutes after it came
        $tracker = new OpenTracker();
        $this->travel(5)->minutes();
        $this->assertTrue($tracker->record((string) $this->logOf($one)->trackingId, 'Mozilla/5.0 (Windows NT 10.0)'));
        $this->travel(3)->minutes();
        $this->assertTrue($tracker->record((string) $this->logOf($one)->trackingId, 'Mozilla/5.0 (Windows NT 10.0)'));
        // the second email bounced after it went out: still one of the emails sent
        $this->logOf($two)->update(['status' => OutreachEmailLog::STATUS_BOUNCED, 'bouncedAt' => Carbon::now()]);

        $this->actingAs($this->admin());

        // the numbers on the Flows page and the flow's page are the lists' lengths
        $this->getJson(route('outreach.aiflows.data'))->assertOk()->assertJsonPath('data.flows.0.sent', 2)->assertJsonPath('data.flows.0.opened', 1);
        $this->getJson(route('outreach.aiflows.get', ['id' => $flow->id]))->assertOk()->assertJsonPath('data.stats.totals.sent', 2)->assertJsonPath('data.stats.totals.opened', 1);

        $sent = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'kind' => 'sent']))->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.flow.name', 'Cold email')
            ->assertJsonPath('data.counts.sent', 2)
            ->assertJsonPath('data.counts.opened', 1)
            ->assertJsonPath('data.total', 2)
            ->json('data');
        $rows = collect($sent['rows'])->keyBy('to');
        $this->assertSame(['owner1@resort1.test', 'owner2@resort2.test'], $rows->keys()->sort()->values()->all());
        $first = $rows['owner1@resort1.test'];
        $this->assertSame('Sunset Resort 1', $first['lead']['name']);
        $this->assertSame('Quick question about Sunset Resort 1', $first['subject']);
        $this->assertSame('Main mailbox <john@sender.test>', $first['from']);
        $this->assertStringStartsWith('Step 2', $first['step']);
        $this->assertSame(2, $first['opened']['count']);
        $this->assertSame('bounced', $rows['owner2@resort2.test']['status']);
        $this->assertNull($rows['owner2@resort2.test']['opened']);
        $this->assertSame([['id' => 's2', 'label' => FlowGraph::from($flow->graph)->label('s2')]], $sent['steps']);
        $this->assertArrayNotHasKey('html', $first, 'the list never carries the bodies');

        // who opened: only lead 1, with how often and when
        $opened = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'kind' => 'opened']))->assertOk()->json('data');
        $this->assertSame(1, $opened['total']);
        $this->assertSame('owner1@resort1.test', $opened['rows'][0]['to']);
        $this->assertSame(2, $opened['rows'][0]['opened']['count']);
        $this->assertNotSame('', $opened['rows'][0]['opened']['first']);

        // search by business, address or subject
        $this->assertSame(1, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'q' => 'Resort 2']))->json('data.total'));
        $this->assertSame(1, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'q' => 'owner1@']))->json('data.total'));
        $this->assertSame(2, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'q' => 'quick question']))->json('data.total'));
        $this->assertSame(0, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'q' => '100%_']))->json('data.total'));
        $this->assertSame(0, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'nodeId' => 's9']))->json('data.total'));

        // every flow (flowId 0): with each email's flow
        $all = $this->getJson(route('outreach.aiflows.emails', ['kind' => 'sent']))->assertOk()->json('data');
        $this->assertNull($all['flow']);
        $this->assertSame(2, $all['total']);
        $this->assertSame('Cold email', $all['rows'][0]['flow']['name']);

        // bad filters
        $this->getJson(route('outreach.aiflows.emails', ['kind' => 'clicked']))->assertStatus(422);
        $this->getJson(route('outreach.aiflows.emails', ['flowId' => 999]))->assertStatus(404);
    }

    public function test_a_long_list_comes_in_pages_newest_first(): void
    {
        $this->sendingSettings();
        $flow = $this->flow();
        $lead = $this->lead(1);
        $run = OutreachFlowRun::create(['usersId' => $this->admin()->id, 'flowId' => $flow->id, 'leadId' => $lead->id, 'status' => OutreachFlowRun::STATUS_DONE,
            'currentNodeId' => 's3', 'delete_status' => 'active']);

        for ($i = 1; $i <= 30; $i++) {
            OutreachEmailLog::create([
                'usersId' => $this->admin()->id, 'leadId' => $lead->id, 'subjectUsed' => 'Email ' . $i, 'bodyUsed' => '<p>Email ' . $i . '</p>',
                'status' => OutreachEmailLog::STATUS_SENT, 'sentAt' => Carbon::now()->subMinutes(60 - $i), 'flowId' => $flow->id, 'flowRunId' => $run->id,
                'flowNodeId' => 's2', 'mailbox' => 'main', 'delete_status' => 'active',
            ]);
        }
        // a failed attempt and another account's email are not in it
        OutreachEmailLog::create(['usersId' => $this->admin()->id, 'leadId' => $lead->id, 'subjectUsed' => 'Failed', 'bodyUsed' => '<p>Failed</p>', 'status' => OutreachEmailLog::STATUS_FAILED, 'flowId' => $flow->id, 'delete_status' => 'active']);

        $this->actingAs($this->admin());
        $page1 = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id]))->assertOk()->json('data');
        $this->assertSame([30, 2, 1, 25], [$page1['total'], $page1['pages'], $page1['page'], count($page1['rows'])]);
        $this->assertSame('Email 30', $page1['rows'][0]['subject']);

        $page2 = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'page' => 2]))->assertOk()->json('data');
        $this->assertSame(['Email 5', 'Email 4', 'Email 3', 'Email 2', 'Email 1'], array_column($page2['rows'], 'subject'));
        // past the end: the last page
        $this->assertSame(2, $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id, 'page' => 9]))->json('data.page'));
    }

    public function test_one_email_is_shown_as_it_went_out_with_a_dead_unsubscribe_link(): void
    {
        $this->sendingSettings();
        $this->flow();
        $lead = $this->lead(1);
        $this->sendAll(1);
        $log = $this->logOf($lead);
        $real = FakeFlowEmailsMailer::$sent[0];

        $this->actingAs($this->admin());
        $email = $this->getJson(route('outreach.aiflows.email', ['id' => $log->id]))->assertOk()->json('data.email');

        $this->assertSame('Quick question about Sunset Resort 1', $email['subject']);
        $this->assertSame('owner1@resort1.test', $email['to']);
        $this->assertStringContainsString('Hi Sunset Resort 1,', $email['html']);
        $this->assertStringContainsString('href="https://www.johntugare.test"', $email['html'], 'the links as the lead got them');
        $this->assertStringContainsString('/outreach-unsubscribe?t=' . str_repeat('0', 32), $email['html']);
        $this->assertStringNotContainsString((string) $log->trackingId, $email['html'], 'opening the link from here never unsubscribes the lead');
        $this->assertStringNotContainsString('/outreach-open', $email['html'], 'no tracker picture: looking at it is not an open');
        $this->assertStringContainsString('/outreach-open?t=' . $log->trackingId, $real['body'], 'the lead\'s email had one');
        $this->assertSame($this->admin()->email, $this->getJson(route('outreach.aiflows.email', ['id' => $log->id]))->json('data.you'));
    }

    // ==================== the test send ====================

    public function test_a_test_copy_goes_to_the_typed_address_from_the_same_mailbox_and_counts_nothing(): void
    {
        $this->sendingSettings();
        $this->flow();
        $lead = $this->lead(1);
        $this->sendAll(1);
        $log = $this->logOf($lead);
        $real = FakeFlowEmailsMailer::$sent[0];
        $before = $this->snapshot();

        $this->actingAs($this->admin());
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => ' Me@Ours.test '])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.to', 'me@ours.test')
            ->assertJsonPath('data.subject', '[Test] Quick question about Sunset Resort 1');

        $this->assertCount(2, FakeFlowEmailsMailer::$sent);
        $test = FakeFlowEmailsMailer::$sent[1];
        $this->assertSame('me@ours.test', $test['to']);
        $this->assertSame('john@sender.test', $test['from']);
        $this->assertSame('[Test] Quick question about Sunset Resort 1', $test['subject']);
        $this->assertNull($test['inReplyTo']);

        // the same email, with a new id in its unsubscribe link and picture: they do nothing
        $this->assertStringContainsString('Hi Sunset Resort 1,', $test['body']);
        $this->assertStringNotContainsString((string) $log->trackingId, $test['body']);
        $this->assertSame(preg_replace('/t=[0-9a-f]{32}/', 't=X', $real['body']), preg_replace('/t=[0-9a-f]{32}/', 't=X', $test['body']));
        $this->assertSame(preg_replace('/t=[0-9a-f]{32}/', 't=X', $real['headers']['List-Unsubscribe']), preg_replace('/t=[0-9a-f]{32}/', 't=X', $test['headers']['List-Unsubscribe']));
        preg_match('/outreach-unsubscribe\?t=([0-9a-f]{32})/', $test['body'], $m);
        $this->assertNull((new UnsubscribeService())->findLog($m[1]));
        $this->travel(10)->minutes();
        $this->assertFalse((new OpenTracker())->record($m[1], 'Mozilla/5.0 (Windows NT 10.0)'));
        $this->assertFalse((new UnsubscribeService())->unsubscribe($m[1], 'test'));

        // nothing counted, nothing changed
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, OutreachEmailLog::query()->sent()->count(), 'today\'s limit counts the lead\'s email only');
    }

    public function test_a_company_email_is_tested_from_the_company_s_mailbox(): void
    {
        $this->sendingSettings();
        $company = OutreachCompany::create([
            'usersId' => $this->admin()->id, 'businessKey' => Businesses::guess('TouristGuide.ph', null), 'name' => 'TouristGuide.ph', 'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF, 'mailboxMode' => OutreachCompany::MAILBOX_OWN, 'fromName' => 'Tourist Guide', 'fromEmail' => 'hello@touristguide.test',
            'smtpHost' => 'smtp.touristguide.test', 'smtpPort' => 587, 'smtpUsername' => 'hello@touristguide.test', 'smtpPassword' => 'company-secret',
            'smtpEncryption' => 'tls', 'dailySendCap' => 20, 'delete_status' => 'active',
        ]);
        $this->flow('Resorts', ['companyId' => $company->id]);
        $lead = $this->lead(1);
        $this->sendAll(1);
        $log = $this->logOf($lead);
        $this->assertSame('c' . $company->id, $log->mailbox);

        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.emails'))->assertOk()->assertJsonPath('data.rows.0.from', 'TouristGuide.ph <hello@touristguide.test>');
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => 'me@ours.test'])->assertOk();
        $this->assertSame('hello@touristguide.test', FakeFlowEmailsMailer::$sent[1]['from']);

        // its mailbox cannot send any more: said plainly, nothing sent
        $company->update(['smtpHost' => null]);
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => 'me@ours.test'])->assertStatus(422)
            ->assertJsonPath('message', 'TouristGuide.ph <hello@touristguide.test> cannot send yet. Add its SMTP details in Lead Finder > Settings > Companies.');
        // the company was removed
        $company->update(['smtpHost' => 'smtp.touristguide.test', 'delete_status' => 'deleted']);
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => 'me@ours.test'])->assertStatus(422)
            ->assertJsonPath('message', 'The mailbox this email went from is not set up any more, so the test cannot go from it.');
        $this->getJson(route('outreach.aiflows.emails'))->assertOk()->assertJsonPath('data.rows.0.from', 'TouristGuide.ph <hello@touristguide.test> (company removed)');
        $this->assertCount(2, FakeFlowEmailsMailer::$sent);
    }

    public function test_a_test_is_refused_for_a_lead_s_address_a_blocked_address_or_a_bad_one(): void
    {
        $this->sendingSettings();
        $this->flow();
        $lead = $this->lead(1);
        $this->lead(2, ['email' => 'other@business.test', 'outreachStatus' => OutreachLead::OUTREACH_CONTACTED]);
        $this->lead(3, ['email' => 'me@ours.test', 'emailSource' => 'inbox', 'placeId' => 'inbox:1:abc', 'outreachStatus' => OutreachLead::OUTREACH_CONTACTED]);
        $this->sendAll(1);
        $log = $this->logOf($lead);
        $this->actingAs($this->admin());
        $test = function (string $to) use ($log) {
            return $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => $to]);
        };

        $test('owner1@resort1.test')->assertStatus(422)->assertJsonPath('message', 'owner1@resort1.test is the address of Sunset Resort 1. A test goes to your own address, never to a business.');
        $test('OTHER@business.test')->assertStatus(422);
        $test('')->assertStatus(422)->assertJsonPath('message', 'Type the address to send the test to.');
        $test('not an address')->assertStatus(422)->assertJsonPath('message', 'That is not an email address.');
        OutreachSuppression::record($this->admin()->id, 'gone@ours.test', OutreachSuppression::REASON_UNSUBSCRIBED, OutreachSuppression::BOUNCE_UNKNOWN, 'test', null, null);
        $test('gone@ours.test')->assertStatus(422);
        $this->assertCount(1, FakeFlowEmailsMailer::$sent);

        // a contact made in the Inbox (your own address, for example) is fine
        $test('me@ours.test')->assertOk();

        // the mail server refuses it
        FakeFlowEmailsMailer::$fail = 'SMTP Error: Could not authenticate.';
        $test('me@ours.test')->assertStatus(422)->assertJsonPath('success', false);
        $this->assertStringContainsString('Could not authenticate', $test('me@ours.test')->json('message'));
    }

    public function test_another_account_sees_and_sends_none_of_it(): void
    {
        $this->sendingSettings();
        $flow = $this->flow();
        $lead = $this->lead(1);
        $this->sendAll(1);
        $log = $this->logOf($lead);

        $this->actingAs($this->admin('someone@else.test'));
        $this->getJson(route('outreach.aiflows.emails', ['flowId' => $flow->id]))->assertStatus(404);
        $this->assertSame(0, $this->getJson(route('outreach.aiflows.emails'))->assertOk()->json('data.total'));
        $this->getJson(route('outreach.aiflows.email', ['id' => $log->id]))->assertStatus(404);
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => 'me@ours.test'])->assertStatus(404);
        $this->assertCount(1, FakeFlowEmailsMailer::$sent);

        auth()->logout();
        $this->getJson(route('outreach.aiflows.emails'))->assertStatus(401);
        $this->postJson(route('outreach.aiflows.emailTest'), ['id' => $log->id, 'to' => 'me@ours.test'])->assertStatus(401);
    }

    public function test_the_pages_have_the_window_and_the_buttons(): void
    {
        $this->sendingSettings();
        $flow = $this->flow();
        $this->actingAs($this->admin());

        foreach ([route('outreach.aiflows'), route('outreach.aiflows.edit', ['id' => $flow->id])] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('id="lfeModal"', $html);
            $this->assertStringContainsString('LfEmails.open', $html);
            $this->assertStringContainsString('sandbox="allow-popups allow-popups-to-escape-sandbox"', $html);
            $this->assertStringNotContainsString('window.confirm(', $html);
        }
    }
}

/** Records each email with the address it went from, its subject, body and headers. */
class FakeFlowEmailsMailer extends SmtpMailerService
{
    public static array $sent = [];
    public static ?string $fail = null;

    public function isConfigured(): bool
    {
        return trim((string) $this->settings->smtpHost) !== '';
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
        if (self::$fail !== null) {
            return ['success' => false, 'messageId' => null, 'response' => null, 'error' => self::$fail];
        }

        $messageId = 'fe' . (count(self::$sent) + 1) . '@sender.test';
        self::$sent[] = [
            'from' => (string) $this->settings->smtpFromEmail, 'to' => $toEmail, 'subject' => $subject, 'body' => $htmlBody,
            'inReplyTo' => $inReplyTo, 'references' => $references, 'headers' => $headers, 'messageId' => $messageId,
        ];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}
