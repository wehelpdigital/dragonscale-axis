<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachDmarcReport;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSenderHealth;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowSender;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\Health\Blocklists;
use App\Modules\OutreachEngine\Services\Health\DmarcReader;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Lead Finder > Flows > Sender health (2026-12-24; the user: "can we have a report of the strength
 * of the email or spam score of our email address like its trust rating ... like a dynamic report on
 * it similar to the warmup softwares?"): each mailbox's score out of 100 from its inbox tests, its
 * setup, the blocklists, its own results, the receivers' DMARC reports and its emails' words; the
 * flows slow down or pause a mailbox that drops (replies still go) and speed up one step a day.
 * NOW is Tuesday 2026-12-01 10:00 (Manila). Every name and address here is made up.
 */
class LeadFinderSenderHealthTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        HealthDns::$records = [];
        $this->app->instance(DnsAuthService::class, new HealthDns());

        FakeHealthMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeHealthMailer($params['settings']);
        });

        Http::fake(['spamcheck.postmarkapp.com/*' => Http::response(['success' => true, 'score' => '0.8', 'report' => ''])]);
    }

    // ==================== helpers ====================

    private function sending(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => 587,
            'smtpUsername' => 'mara@sender.test',
            'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'mara@sender.test',
            'smtpFromName' => 'Mara',
            'imapHost' => 'imap.gmail.com',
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

    /** sender.test set up the right way, on Google Workspace. */
    private function healthyDns(): void
    {
        HealthDns::mx('sender.test', ['aspmx.l.google.com', 'alt1.aspmx.l.google.com']);
        HealthDns::a('aspmx.l.google.com', ['142.250.4.26']);
        HealthDns::a('alt1.aspmx.l.google.com', ['142.250.4.27']);
        HealthDns::a('imap.gmail.com', ['142.250.4.108']);
        HealthDns::ns('sender.test', ['kim.ns.cloudflare.com']);
        HealthDns::txt('sender.test', ['v=spf1 include:_spf.google.com ~all']);
        HealthDns::txt('google._domainkey.sender.test', ['v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAs']);
        HealthDns::txt('_dmarc.sender.test', ['v=DMARC1; p=none; rua=mailto:mara@sender.test']);
    }

    private function seeds(OutreachSetting $settings): OutreachSetting
    {
        $settings->setSeedInboxList([
            ['email' => 'mara.test@gmail.com', 'password' => 'seed-pass-1', 'host' => 'imap.seed.test', 'port' => 993, 'encryption' => 'ssl'],
            ['email' => 'mara.test@yahoo.com', 'password' => 'seed-pass-2', 'host' => 'imap.seed.test', 'port' => 993, 'encryption' => 'ssl'],
        ]);
        $settings->save();

        return $settings->fresh();
    }

    /** A finished inbox test: one result per test inbox. */
    private function seedTest(array $results, string $at, string $mailbox = 'main'): OutreachSeedTest
    {
        return OutreachSeedTest::create([
            'usersId' => $this->admin()->id, 'mailbox' => $mailbox, 'auto' => true, 'subject' => 'Quick question',
            'status' => OutreachSeedTest::STATUS_DONE, 'sentAt' => Carbon::parse($at, 'Asia/Manila'), 'finishedAt' => Carbon::parse($at, 'Asia/Manila'),
            'results' => array_map(function ($email, $result) {
                return ['email' => $email, 'messageId' => null, 'result' => $result, 'detail' => null, 'checkedAt' => null];
            }, array_keys($results), array_values($results)),
            'delete_status' => 'active',
        ]);
    }

    /** $sent emails from a mailbox over the last weeks ($bounced of them bounced), never today. */
    private function sent(int $sent, int $bounced = 0, string $mailbox = 'main'): void
    {
        for ($i = 0; $i < $sent; $i++) {
            $log = new OutreachEmailLog();
            $log->forceFill([
                'usersId' => $this->admin()->id, 'leadId' => 9000 + $i, 'mailbox' => $mailbox, 'subjectUsed' => 'Hello', 'bodyUsed' => '<p>Hi</p>',
                'status' => $i < $bounced ? OutreachEmailLog::STATUS_BOUNCED : OutreachEmailLog::STATUS_SENT,
                'sentAt' => Carbon::parse(self::NOW, 'Asia/Manila')->subDays(2 + ($i % 12))->setTime(9, 0),
                'delete_status' => 'active',
            ])->save();
        }
    }

    private function lead(int $n): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJhealth' . $n, 'businessName' => 'Lantern Cafe ' . $n,
            'city' => 'San Juan', 'province' => 'La Union', 'category' => 'cafe', 'email' => 'hello' . $n . '@lantern' . $n . '.test',
            'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED, 'delete_status' => 'active',
        ])->save();

        return $lead->fresh();
    }

    private function flow(): OutreachFlow
    {
        return OutreachFlow::create([
            'usersId' => $this->admin()->id, 'name' => 'Cafe owners', 'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [
                ['id' => 's1', 'kind' => 'start', 'data' => ['onlyVerified' => false]],
                FlowStarters::send('s2', ['subject' => 'Quick question about {business_name}', 'body' => "Hi {business_name},\n\nMara"]),
                FlowStarters::end('s3'),
            ]])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP, 'sendTimes' => OutreachFlow::SEND_HOURS, 'source' => 'test', 'delete_status' => 'active',
        ]);
    }

    private function read(OutreachSetting $settings, bool $force = true): OutreachSenderHealth
    {
        return (new SenderHealth($settings))->refresh((new Mailboxes($settings))->main(), $force);
    }

    private function cap(OutreachSetting $settings): int
    {
        return (new Mailboxes($settings))->main()->cap();
    }

    // ==================== tests ====================

    public function test_a_healthy_mailbox_scores_high_from_its_parts_and_sends_at_its_full_pace(): void
    {
        $this->healthyDns();
        $settings = $this->seeds($this->sending());
        $this->flow();
        $this->seedTest(['mara.test@gmail.com' => 'inbox', 'mara.test@yahoo.com' => 'inbox'], '2026-11-29 10:00');
        $this->sent(30);

        $row = $this->read($settings);

        $this->assertGreaterThanOrEqual(80, $row->score);
        $this->assertSame(['good', 'none'], [$row->grade, $row->action]);
        $this->assertSame(100, $row->parts['placement']['score']);
        $this->assertSame(100, $row->parts['blocklists']['score']);
        $this->assertSame(100, $row->parts['results']['score']);
        $this->assertSame(100, $row->parts['content']['score']);
        $this->assertNull($row->parts['receivers']['score']);   // no DMARC report yet: left out, not counted as bad
        $this->assertSame('Kept by Google', collect($row->parts['setup']['items'])->firstWhere('label', 'Reverse DNS')['value']);
        $this->assertSame(20, $this->cap($settings));
        $this->assertSame(OutreachDecisionService::REASON_READY, (new OutreachDecisionService($settings, 'main'))->evaluateWindow()['reason']);

        $card = $this->actingAs($this->admin())->getJson(route('outreach.health.data'))->assertOk()->json('data');
        $this->assertSame('main', $card['cards'][0]['key']);
        $this->assertSame($row->score, $card['cards'][0]['score']);
        $this->assertCount(6, $card['cards'][0]['parts']);
        $this->assertCount(30, $card['cards'][0]['history']);
        $this->assertSame($row->score, $card['cards'][0]['history'][29]['score']);
        $this->assertSame(['count' => 2, 'names' => ['Gmail', 'Yahoo']], $card['seeds']);
        $this->assertArrayNotHasKey('data', $card['cards'][0]['parts'][0]);
        $this->assertStringNotContainsString('seed-pass', json_encode($card));
    }

    public function test_many_bounces_pause_the_mailbox_first_emails_wait_replies_still_go_and_full_pace_lifts_it(): void
    {
        $this->healthyDns();
        $settings = $this->sending();
        $flow = $this->flow();
        $lead = $this->lead(1);
        $this->artisan('outreach:flows')->assertExitCode(0);
        $this->assertSame(1, OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_READY)->count());

        $this->sent(25, 5);   // 20% bounced
        $row = $this->read($settings);

        $this->assertSame('pause', $row->action);
        $this->assertLessThanOrEqual(35, $row->score);
        $this->assertStringContainsString('Bounces are 20%', $row->actionWhy);
        $this->assertSame(0, $this->cap($settings));   // no new lead goes in
        $this->assertSame(OutreachDecisionService::REASON_HEALTH_PAUSED, (new OutreachDecisionService($settings, 'main'))->evaluateWindow()['reason']);
        $this->assertNull((new FlowSender($settings))->sendNext(true, 'main', true));   // no reply waiting

        $this->artisan('outreach:process-queue')->expectsOutputToContain('Paused by Sender health - only replies to people who wrote go out.')->assertExitCode(0);
        $this->assertSame([], FakeHealthMailer::$sent);

        $next = $this->actingAs($this->admin())->getJson(route('outreach.aiflows.runs', ['id' => $flow->id]))->assertOk()->json('data.runs.0.next');
        $this->assertTrue($next['held']);
        $this->assertStringStartsWith('Sender health paused this mailbox (Bounces are 20%', $next['why']);
        $this->actingAs($this->admin())->get(route('outreach.aiflows'))->assertOk()
            ->assertSee('Paused: only replies to people who wrote go out.');

        // the owner: "send at full pace anyway" for a day
        $this->actingAs($this->admin())->postJson(route('outreach.health.resume'), ['mailbox' => 'main'])->assertOk()
            ->assertJsonPath('data.cards.0.resumed', true);
        $this->assertSame(20, $this->cap($settings));
        $this->artisan('outreach:process-queue')->assertExitCode(0);
        $this->assertSame([$lead->email], array_column(FakeHealthMailer::$sent, 'to'));

        // and back to Sender health's pace
        $this->actingAs($this->admin())->postJson(route('outreach.health.resume'), ['mailbox' => 'main', 'stop' => 1])->assertOk();
        $this->assertSame(0, $this->cap($settings));
    }

    public function test_a_low_score_slows_down_at_once_and_speeds_up_one_step_a_day(): void
    {
        $this->healthyDns();
        $settings = $this->seeds($this->sending());
        $this->seedTest(['mara.test@gmail.com' => 'inbox', 'mara.test@yahoo.com' => 'spam'], '2026-11-30 10:00');

        $row = $this->read($settings);
        $this->assertSame('half', $row->action);
        $this->assertSame(55, $row->score);   // held down: half the test emails missed the inbox
        $this->assertSame('risk', $row->grade);
        $this->assertSame(10, $this->cap($settings));
        $this->assertSame(10, (new OutreachDecisionService($settings, 'main'))->dailyCap());
        $this->assertSame(20, (new OutreachDecisionService($settings))->dailyCap());   // the account as a whole is not a mailbox

        // the next test lands in both inboxes: the score is up, the pace waits a day
        $this->seedTest(['mara.test@gmail.com' => 'inbox', 'mara.test@yahoo.com' => 'inbox'], '2026-12-01 10:00');
        $row = $this->read($settings);
        $this->assertGreaterThanOrEqual(80, $row->score);
        $this->assertSame('half', $row->action);

        $this->travelTo(Carbon::parse('2026-12-02 11:00', 'Asia/Manila'));
        $this->assertSame('slow', $this->read($settings)->action);
        $this->assertSame(15, $this->cap($settings));

        $this->travelTo(Carbon::parse('2026-12-03 12:00', 'Asia/Manila'));
        $this->assertSame('none', $this->read($settings)->action);
        $this->assertSame(20, $this->cap($settings));
        $this->assertSame(3, OutreachSenderHealth::query()->count());   // one row a day: Dec 1, 2 and 3

        $card = $this->actingAs($this->admin())->getJson(route('outreach.health.data'))->assertOk()->json('data.cards.0');
        $this->assertSame(['Dec 1', 'Dec 3'], [$card['history'][27]['label'], $card['history'][29]['label']]);
        $this->assertNotNull($card['history'][27]['score']);
        $this->assertSame(OutreachSenderHealth::query()->where('day', '2026-12-03')->value('score'), $card['history'][29]['score']);
    }

    public function test_with_slowing_down_off_nothing_is_held_but_the_card_says_what_it_would_do(): void
    {
        $this->healthyDns();
        $settings = $this->sending();
        $settings->setHealthOptions(['autoSlow' => false]);
        $settings->save();
        $this->sent(25, 5);

        $row = $this->read($settings->fresh());
        $this->assertSame('none', $row->action);
        $this->assertSame(20, $this->cap($settings));

        $card = $this->actingAs($this->admin())->getJson(route('outreach.health.data'))->assertOk()->json('data.cards.0');
        $this->assertSame(['none', 'pause'], [$card['action'], $card['wanted']]);
        $this->assertStringContainsString('Bounces are 20%', $card['actionWhy']);
    }

    public function test_blocklists_read_each_answer_and_a_major_listing_pauses_the_mailbox(): void
    {
        $this->assertSame('listed', Blocklists::verdict('spamhaus', '127.0.0.2'));
        $this->assertSame('unknown', Blocklists::verdict('spamhaus', '127.255.255.254'));   // refused: a shared DNS server
        $this->assertSame('listed', Blocklists::verdict('spamhaus-dbl', '127.0.1.2'));
        $this->assertSame('unknown', Blocklists::verdict('spamhaus-dbl', '127.0.1.255'));
        $this->assertSame('clear', Blocklists::verdict('uribl', '127.0.0.4'));   // grey is not a listing
        $this->assertSame('listed', Blocklists::verdict('uribl', '127.0.0.2'));
        $this->assertSame('unknown', Blocklists::verdict('uribl', '127.0.0.1'));
        $this->assertSame('unknown', Blocklists::verdict('surbl', '127.0.0.1'));
        $this->assertSame('unknown', Blocklists::verdict('barracuda', '10.0.0.1'));
        $this->assertSame('Google', Blocklists::provider('smtp.gmail.com'));
        $this->assertSame('Amazon SES', Blocklists::provider('email-smtp.ap-southeast-1.amazonaws.com'));
        $this->assertSame('', Blocklists::provider('mail.sender.test'));

        // its own server: a name that points back, on no list, but Spamhaus will not answer this server
        $this->healthyDns();
        HealthDns::a('mail.sender.test', ['203.0.113.5']);
        HealthDns::ptr('203.0.113.5', ['mail.sender.test']);
        HealthDns::a('5.113.0.203.zen.spamhaus.org', ['127.255.255.254']);
        $settings = $this->sending(['smtpHost' => 'mail.sender.test']);

        $row = $this->read($settings);
        $this->assertSame('none', $row->action);
        $this->assertSame(100, $row->parts['blocklists']['score']);
        $server = $row->parts['blocklists']['items'][0];
        $this->assertSame(['Server 203.0.113.5 (mail.sender.test)', 'On none of 4 lists', 'Spamhaus ZEN would not answer this server.'],
            [$server['label'], $server['value'], $server['detail']]);
        $this->assertSame('Passes', collect($row->parts['setup']['items'])->firstWhere('label', 'Reverse DNS')['value']);

        // with a Spamhaus key it is asked through its own zone, and the server is on it
        $key = 'abcdefghij0123456789klmnop';
        HealthDns::a('5.113.0.203.' . $key . '.zen.dq.spamhaus.net', ['127.0.0.4']);
        $res = $this->actingAs($this->admin())->postJson(route('outreach.health.settings'), ['spamhausKey' => $key])->assertOk();
        $this->assertStringNotContainsString($key, $res->getContent());
        $this->assertTrue($res->json('data.spamhausKeySet'));
        $this->assertSame($key, $settings->fresh()->spamhausKey());
        $this->assertNotSame($key, OutreachSetting::query()->first()->getRawOriginal('spamhausKey'));   // kept encrypted

        $row = OutreachSenderHealth::query()->where('mailbox', 'main')->orderByDesc('id')->first();
        $this->assertSame('pause', $row->action);
        $this->assertSame(0, $row->parts['blocklists']['score']);
        $this->assertLessThanOrEqual(35, $row->score);
        $this->assertStringStartsWith('On Spamhaus ZEN', $row->actionWhy);
        $this->assertStringContainsString('203.0.113.5 is on Spamhaus ZEN', $row->parts['blocklists']['fix']);

        $this->actingAs($this->admin())->postJson(route('outreach.health.settings'), ['spamhausKey' => 'not a key!'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('outreach.health.settings'), ['clearSpamhausKey' => 1])->assertOk()
            ->assertJsonPath('data.spamhausKeySet', false);
    }

    public function test_dmarc_reports_in_a_zip_or_gzip_are_read_from_the_email_and_counted(): void
    {
        $xml = $this->dmarcXml();
        $settings = $this->sending();

        // a zip attached to the email, as Google sends it
        $zipPath = tempnam(sys_get_temp_dir(), 'dmarc');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('google.com!sender.test!1795910400!1795996799.xml', $xml);
        $zip->close();
        $zipBytes = file_get_contents($zipPath);
        @unlink($zipPath);

        $raw = implode("\r\n", [
            'From: noreply-dmarc-support@google.com',
            'To: mara@sender.test',
            'Subject: Report domain: sender.test Submitter: google.com Report-ID: 1122334455',
            'Message-ID: <dmarc-1@google.com>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="b1"',
            '',
            '--b1',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'This is an aggregate report.',
            '--b1',
            'Content-Type: application/zip; name="google.com!sender.test!1795910400!1795996799.zip"',
            'Content-Disposition: attachment; filename="google.com!sender.test!1795910400!1795996799.zip"',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($zipBytes), 76, "\r\n"),
            '--b1--',
            '',
        ]);

        $message = (new ImapClientService($settings))->parseRaw($raw, '7');
        $this->assertCount(1, $message['reports']);
        $this->assertStringContainsString('<feedback', $message['reports'][0]);
        $this->assertSame($xml, DmarcReader::unpack(gzencode($xml)));
        $this->assertNull(DmarcReader::unpack('<html>not a report</html>'));

        $userId = (int) $this->admin()->id;
        $this->assertSame(1, DmarcReader::store($userId, null, 'main', $message['reports']));
        $this->assertSame(1, DmarcReader::store($userId, null, 'main', [$xml]));   // the same report again: still one row
        $this->assertSame(1, OutreachDmarcReport::query()->count());

        $sum = DmarcReader::summary($userId, 'sender.test');
        $this->assertSame([1, 43, 40, 100.0], [$sum['reports'], $sum['messages'], $sum['ours'], $sum['rate']]);
        $this->assertSame([['ip' => '198.51.100.7', 'count' => 3]], $sum['strangers']);
        $this->assertSame('Google (Gmail)', $sum['reporters'][0]['name']);
        $this->assertSame(['203.0.113.5'], $sum['ourIps']);

        $this->healthyDns();
        $row = $this->read($settings);
        $this->assertSame(100, $row->parts['receivers']['score']);
        $this->assertSame('Not from your servers', collect($row->parts['receivers']['items'])->last()['label']);
    }

    public function test_inbox_tests_go_by_themselves_in_the_sending_hours_and_their_result_moves_the_score(): void
    {
        $this->app->instance(SeedCheckService::class, new FakeHealthSeedCheck());
        $this->healthyDns();
        $settings = $this->seeds($this->sending());
        $this->flow();

        // Saturday: not a sending day
        $this->travelTo(Carbon::parse('2026-12-05 16:30', 'Asia/Manila'));
        $this->artisan('outreach:sender-health')->assertExitCode(0);
        $this->assertSame(0, OutreachSeedTest::query()->count());

        // Monday late afternoon: past every hour one could be picked for
        $this->travelTo(Carbon::parse('2026-12-07 16:30', 'Asia/Manila'));
        $this->artisan('outreach:sender-health')->assertExitCode(0);
        $test = OutreachSeedTest::query()->sole();
        $this->assertSame(['main', true, OutreachSeedTest::STATUS_CHECKING], [$test->mailbox, $test->auto, $test->status]);
        $this->assertSame(['mara.test@gmail.com', 'mara.test@yahoo.com'], array_column(FakeHealthMailer::$sent, 'to'));
        $this->assertStringStartsWith('Quick question about ', FakeHealthMailer::$sent[0]['subject']);

        $this->travelTo(Carbon::parse('2026-12-07 16:31', 'Asia/Manila'));
        $this->artisan('outreach:sender-health')->assertExitCode(0);
        $this->assertSame(1, OutreachSeedTest::query()->count());   // one at a time

        // a few minutes later the copies are found, and the score is read again at once
        $this->travelTo(Carbon::parse('2026-12-07 16:40', 'Asia/Manila'));
        $this->artisan('outreach:sender-health')->assertExitCode(0);
        $this->assertSame(OutreachSeedTest::STATUS_DONE, $test->fresh()->status);
        $row = OutreachSenderHealth::query()->where('mailbox', 'main')->where('day', '2026-12-07')->sole();
        $this->assertSame(100, $row->parts['placement']['score']);
        $this->assertSame('Last test: 2 of 2 in the inbox.', $row->parts['placement']['summary']);

        // two a week: not again the next day
        $this->travelTo(Carbon::parse('2026-12-08 16:30', 'Asia/Manila'));
        $this->artisan('outreach:sender-health')->assertExitCode(0);
        $this->assertSame(1, OutreachSeedTest::query()->count());
        $card = $this->actingAs($this->admin())->getJson(route('outreach.health.data'))->assertOk()->json('data.cards.0');
        $this->assertStringStartsWith('Next after ', $card['nextTest']);

        // Test now, by hand
        $this->actingAs($this->admin())->postJson(route('outreach.health.test'), ['mailbox' => 'main'])->assertOk();
        $this->assertFalse(OutreachSeedTest::query()->orderByDesc('id')->first()->auto);
    }

    public function test_the_tab_opens_its_settings_save_and_a_test_needs_a_test_inbox(): void
    {
        $this->healthyDns();
        $settings = $this->sending();
        $this->flow();

        $this->actingAs($this->admin())->get(route('outreach.aiflows', ['tab' => 'health']))->assertOk()
            ->assertSee('id="paneHealth"', false)->assertSee('How the score is made');

        $this->actingAs($this->admin())->postJson(route('outreach.health.test'), ['mailbox' => 'main'])->assertStatus(422)
            ->assertJsonPath('message', 'Add a test inbox first: on the Flows tab, Spam check > Test inboxes.');
        $this->actingAs($this->admin())->postJson(route('outreach.health.test'), ['mailbox' => 'c999'])->assertStatus(404);

        $this->actingAs($this->admin())->postJson(route('outreach.health.settings'), ['testsPerWeek' => 9])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('outreach.health.settings'), ['testsPerWeek' => 3, 'autoTests' => 0])->assertOk()
            ->assertJsonPath('data.options', ['autoSlow' => true, 'autoTests' => false, 'testsPerWeek' => 3]);
        $this->assertSame(['autoSlow' => true, 'autoTests' => false, 'testsPerWeek' => 3], $settings->fresh()->healthOptions());

        $this->actingAs($this->admin())->postJson(route('outreach.health.check'), ['mailbox' => 'main'])->assertOk()
            ->assertJsonPath('data.cards.0.key', 'main');
    }

    private function dmarcXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" ?>
<feedback>
  <report_metadata>
    <org_name>google.com</org_name>
    <email>noreply-dmarc-support@google.com</email>
    <report_id>1122334455</report_id>
    <date_range><begin>1795910400</begin><end>1795996799</end></date_range>
  </report_metadata>
  <policy_published><domain>sender.test</domain><adkim>r</adkim><aspf>r</aspf><p>none</p><sp>none</sp><pct>100</pct></policy_published>
  <record>
    <row><source_ip>203.0.113.5</source_ip><count>40</count>
      <policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated></row>
    <identifiers><header_from>sender.test</header_from></identifiers>
    <auth_results><dkim><domain>sender.test</domain><result>pass</result></dkim><spf><domain>sender.test</domain><result>pass</result></spf></auth_results>
  </record>
  <record>
    <row><source_ip>198.51.100.7</source_ip><count>3</count>
      <policy_evaluated><disposition>none</disposition><dkim>fail</dkim><spf>fail</spf></policy_evaluated></row>
    <identifiers><header_from>sender.test</header_from></identifiers>
    <auth_results><spf><domain>elsewhere.test</domain><result>softfail</result></spf></auth_results>
  </record>
</feedback>';
    }
}

class HealthDns extends DnsAuthService
{
    public static array $records = [];

    public static function txt(string $name, array $values): void
    {
        self::$records[$name][DNS_TXT] = array_map(function ($v) use ($name) {
            return ['host' => $name, 'type' => 'TXT', 'txt' => $v, 'entries' => [$v]];
        }, $values);
    }

    public static function a(string $name, array $ips): void
    {
        self::$records[strtolower($name)][DNS_A] = array_map(function ($ip) use ($name) {
            return ['host' => $name, 'type' => 'A', 'ip' => $ip];
        }, $ips);
    }

    public static function mx(string $name, array $hosts): void
    {
        self::$records[$name][DNS_MX] = array_map(function ($h, $i) use ($name) {
            return ['host' => $name, 'type' => 'MX', 'pri' => ($i + 1) * 10, 'target' => $h];
        }, $hosts, array_keys($hosts));
    }

    public static function ns(string $name, array $hosts): void
    {
        self::$records[$name][DNS_NS] = array_map(function ($h) use ($name) {
            return ['host' => $name, 'type' => 'NS', 'target' => $h];
        }, $hosts);
    }

    public static function ptr(string $ip, array $names): void
    {
        $name = implode('.', array_reverse(explode('.', $ip))) . '.in-addr.arpa';
        self::$records[$name][DNS_PTR] = array_map(function ($n) use ($name) {
            return ['host' => $name, 'type' => 'PTR', 'target' => $n];
        }, $names);
    }

    protected function rawLookup(string $name, int $type): ?array
    {
        return self::$records[strtolower($name)][$type] ?? [];
    }
}

class FakeHealthMailer extends SmtpMailerService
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

        return ['success' => true, 'messageId' => 'health' . count(self::$sent) . '@sender.test', 'response' => '250 OK', 'error' => null];
    }
}

/** The test inboxes, looked into without a network: every copy is found in the inbox. */
class FakeHealthSeedCheck extends SeedCheckService
{
    public function check(OutreachSeedTest $test, OutreachSetting $settings): OutreachSeedTest
    {
        $test->results = array_map(function ($r) {
            return array_merge($r, ['result' => OutreachSeedTest::RESULT_INBOX]);
        }, (array) $test->results);
        $test->status = OutreachSeedTest::STATUS_DONE;
        $test->finishedAt = Carbon::now('Asia/Manila');
        $test->save();

        return $test;
    }
}
