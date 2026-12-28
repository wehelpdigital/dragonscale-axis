<?php

namespace Tests\Feature\TouristGuide;

use App\Models\MailFlow;
use App\Models\MailFlowSend;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * TouristGuide.ph > Business inquiries > Email (2026-12-29): the email window on an inquiry writes
 * from TouristGuide.ph's own mailbox (its company in Mailbox > Settings, or the main mailbox when
 * it uses that), through the Mailbox (kept in Mailbox > Inbox, module "touristguide"), turns a New
 * inquiry into Contacted, and lists every email with the person: what was written, what they
 * wrote back and the Email flows' emails. SMTP is faked; the names and addresses are made up.
 */
class RgInquiryEmailTest extends TouristGuideTestCase
{
    /** The Lead Finder migrations that only change MySQL column defaults (raw ALTER). */
    private const MYSQL_ONLY_MIGRATIONS = [
        '2026_08_21_000020_widen_default_grid_radius.php',
        '2026_08_21_000030_set_default_grid_radius_to_ten_km.php',
        '2026_08_22_000010_widen_sweep_to_thirty_km.php',
    ];

    /** The Mailbox's models remember whether their tables are there, for the whole run. */
    private const TABLE_FLAGS = [
        \App\Modules\OutreachEngine\Models\OutreachCompany::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachConversation::class => ['tableExists', 'hasModuleColumn'],
        \App\Modules\OutreachEngine\Models\OutreachDmarcReport::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachFlow::class => ['tablesExist'],
        \App\Modules\OutreachEngine\Models\OutreachSenderDomain::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachSenderHealth::class => ['tableExists'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // the other TouristGuide tests run without these tables: never keep their answer, or give ours to them
        $this->forgetTableFlags();

        $this->travelTo(Carbon::parse('2026-12-29 10:00:00', 'Asia/Manila'));

        // the Mailbox's tables (Lead Finder's migrations) and the Email flows'
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', function () {
            return 'main';
        }, 0);
        DB::statement("ATTACH DATABASE ':memory:' AS information_schema");
        DB::statement('CREATE TABLE information_schema.STATISTICS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, INDEX_NAME TEXT)');
        $files = glob(base_path('app/Modules/OutreachEngine/Database/Migrations/*.php'));
        sort($files);
        foreach ($files as $file) {
            if (!in_array(basename($file), self::MYSQL_ONLY_MIGRATIONS, true)) {
                (require $file)->up();
            }
        }
        (require base_path('database/migrations/2026_12_23_800000_create_mailflow_tables.php'))->up();

        FakeInquiryMailer::$sent = [];
        FakeInquiryMailer::$fail = null;
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeInquiryMailer($params['settings']);
        });
        $this->app->instance(DnsAuthService::class, new NoInquiryDns());
    }

    protected function tearDown(): void
    {
        $this->forgetTableFlags();
        parent::tearDown();
    }

    private function forgetTableFlags(): void
    {
        foreach (self::TABLE_FLAGS as $class => $properties) {
            foreach ($properties as $property) {
                (new \ReflectionProperty($class, $property))->setValue(null, null);
            }
        }
    }

    // ==================== helpers ====================

    private function mainMailbox(): OutreachSetting
    {
        $settings = new OutreachSetting();
        $settings->forceFill([
            'usersId' => $this->admin()->id,
            'smtpHost' => 'smtp.main.test', 'smtpPort' => 587, 'smtpUsername' => 'john@main.test', 'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@main.test', 'smtpFromName' => 'John',
            'imapHost' => 'imap.main.test', 'imapPort' => 993, 'imapUsername' => 'john@main.test', 'imapPassword' => 'app-password',
            'delete_status' => 'active',
        ])->save();

        return $settings->fresh();
    }

    private function company(string $businessKey, string $name, array $over = []): OutreachCompany
    {
        $slug = strtolower(preg_replace('/[^a-z]/i', '', $name));

        return OutreachCompany::create(array_merge([
            'usersId' => $this->admin()->id, 'businessKey' => $businessKey, 'name' => $name, 'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF, 'mailboxMode' => OutreachCompany::MAILBOX_OWN,
            'fromName' => $name, 'fromEmail' => 'hello@' . $slug . '.test',
            'smtpHost' => 'smtp.' . $slug . '.test', 'smtpPort' => 587, 'smtpUsername' => 'hello@' . $slug . '.test',
            'smtpPassword' => 'company-secret', 'smtpEncryption' => 'tls',
            'imapHost' => 'imap.' . $slug . '.test', 'imapPort' => 993, 'imapUsername' => 'hello@' . $slug . '.test',
            'imapPassword' => 'company-secret', 'imapEncryption' => 'ssl',
            'dailySendCap' => 20, 'delete_status' => 'active',
        ], $over));
    }

    private function touristGuide(array $over = []): OutreachCompany
    {
        $this->company('aneeio', 'anee.io'); // another company's mailbox is never the one

        return $this->company('touristguideph', 'TouristGuide PH', $over);
    }

    private function inquiry(array $over = []): int
    {
        return (int) RgDb::table('rg_business_inquiries')->insertGetId(array_merge([
            'uuid' => (string) Str::uuid(), 'business_name' => 'Bahay Kubo Resort', 'business_type' => 'resort',
            'town' => 'San Juan', 'province' => 'La Union', 'contact_name' => 'Rafa Dizon', 'email' => 'Rafa@BahayKubo.test',
            'message' => 'Please list us.', 'status' => 'new', 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    private function send(int $id, array $over = [])
    {
        return $this->actingAs($this->admin())->postJson(route('resort-guru-inquiries.email'), array_merge([
            'id' => $id, 'subject' => 'Your listing on Tourist Guide PH', 'body' => "Hi Rafa,\n\nYour page is ready: www.touristguide.ph\n\nJohn",
        ], $over));
    }

    // ==================== sending ====================

    public function test_it_sends_from_touristguides_own_mailbox_and_keeps_it_in_the_inbox(): void
    {
        $this->mainMailbox();
        $tg = $this->touristGuide();
        $id = $this->inquiry();

        $r = $this->send($id, ['cc' => 'partner@ours.test'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'contacted')
            ->assertJsonPath('data.statusLabel', 'Contacted');
        $this->assertStringContainsString('Sent to rafa@bahaykubo.test from hello@touristguideph.test.', $r->json('message'));
        $this->assertStringContainsString('now Contacted', $r->json('message'));

        $this->assertCount(1, FakeInquiryMailer::$sent);
        $mail = FakeInquiryMailer::$sent[0];
        $this->assertSame('hello@touristguideph.test', $mail['from']);
        $this->assertSame('rafa@bahaykubo.test', $mail['to']);
        $this->assertSame('Rafa Dizon', $mail['toName']);
        $this->assertSame(['partner@ours.test'], $mail['cc']);
        $this->assertSame('Your listing on Tourist Guide PH', $mail['subject']);
        $this->assertStringContainsString('<a href="https://www.touristguide.ph"', $mail['body']);

        // the inquiry is followed up now
        $row = RgDb::table('rg_business_inquiries')->where('id', $id)->first();
        $this->assertSame('contacted', $row->status);
        $this->assertSame($this->admin()->id, (int) $row->handled_by);
        $this->assertNotNull($row->handled_at);

        // in the Mailbox: the email, the person as a contact no flow writes to, and their conversation
        $lead = OutreachLead::query()->whereRaw('LOWER(email) = ?', ['rafa@bahaykubo.test'])->firstOrFail();
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->outreachStatus);
        $message = OutreachInboundMessage::query()->where('leadId', $lead->id)->firstOrFail();
        $this->assertSame(OutreachInboundMessage::DIRECTION_OUTBOUND, $message->direction);
        $this->assertSame('c' . $tg->id, $message->mailbox);
        $this->assertSame((int) $tg->id, (int) $message->companyId);
        $this->assertSame('partner@ours.test', $message->ccEmails);
        $conversation = OutreachConversation::query()->where('leadId', $lead->id)->firstOrFail();
        $this->assertSame('c' . $tg->id, $conversation->mailbox);
        $this->assertSame(MailboxInbox::MODULE_TOURISTGUIDE, $conversation->module);
        $this->assertSame(OutreachConversation::SOURCE_COMPOSED, $conversation->source);
        $this->assertSame('Business inquiry #' . $id . ': Bahay Kubo Resort', $conversation->note);
        $this->assertSame('TouristGuide.ph', MailboxInbox::moduleLabel($conversation->module));
        $this->assertSame(route('mailbox.index', ['c' => $conversation->id]), $r->json('data.conversationUrl'));

        // the new list comes back with it
        $this->assertSame('out', $r->json('data.items.0.kind'));
        $this->assertSame('You wrote', $r->json('data.items.0.who'));
        $this->assertSame('Your listing on Tourist Guide PH', $r->json('data.items.0.subject'));
        $this->assertSame('TouristGuide PH', $r->json('data.items.0.mailbox'));
        $this->assertSame(route('mailbox.index', ['c' => $conversation->id]), $r->json('data.items.0.url'));
    }

    public function test_a_second_email_goes_into_the_same_conversation_and_keeps_a_status_past_new(): void
    {
        $this->mainMailbox();
        $this->touristGuide();
        $id = $this->inquiry(['status' => 'qualified']);

        $this->send($id)->assertOk()->assertJsonPath('data.status', 'qualified');
        $this->send($id, ['subject' => 'One more thing'])->assertOk();

        $this->assertCount(2, FakeInquiryMailer::$sent);
        $this->assertSame('qualified', RgDb::table('rg_business_inquiries')->where('id', $id)->value('status'));
        $this->assertSame(1, OutreachConversation::query()->count());
        $this->assertSame(1, OutreachLead::query()->count());
        $this->assertSame(2, OutreachInboundMessage::query()->count());
    }

    public function test_a_touristguide_company_on_the_main_mailbox_sends_from_it_as_its_own(): void
    {
        $this->mainMailbox();
        $tg = $this->touristGuide(['mailboxMode' => OutreachCompany::MAILBOX_MAIN]);
        $id = $this->inquiry();

        $this->actingAs($this->admin())->getJson(route('resort-guru-inquiries.emails', ['id' => $id]))->assertOk()
            ->assertJsonPath('data.mailbox.ok', true)
            ->assertJsonPath('data.mailbox.key', 'main')
            ->assertJsonPath('data.mailbox.usesMain', true)
            ->assertJsonPath('data.mailbox.from', 'john@main.test')
            ->assertJsonPath('data.mailbox.company', 'TouristGuide PH');

        $this->send($id)->assertOk();

        $this->assertSame('john@main.test', FakeInquiryMailer::$sent[0]['from']);
        $message = OutreachInboundMessage::query()->firstOrFail();
        $this->assertSame('main', $message->mailbox);
        $this->assertSame((int) $tg->id, (int) $message->companyId);
        $this->assertSame((int) $tg->id, (int) OutreachConversation::query()->value('companyId'));
    }

    public function test_without_a_touristguide_mailbox_nothing_is_sent_and_it_says_what_to_set_up(): void
    {
        $this->mainMailbox();
        $this->company('aneeio', 'anee.io');
        $id = $this->inquiry();

        $this->actingAs($this->admin())->getJson(route('resort-guru-inquiries.emails', ['id' => $id]))->assertOk()
            ->assertJsonPath('data.mailbox.ok', false)
            ->assertJsonPath('data.items', []);
        $this->assertStringContainsString('Company mailboxes', $this->getJson(route('resort-guru-inquiries.emails', ['id' => $id]))->json('data.mailbox.problem'));

        $this->send($id)->assertStatus(422)->assertJsonPath('success', false);

        // a TouristGuide.ph company whose mailbox has no sending details
        $this->company('touristguideph', 'TouristGuide PH', ['smtpHost' => null, 'smtpUsername' => null, 'smtpPassword' => null]);
        $r = $this->send($id)->assertStatus(422);
        $this->assertStringContainsString('cannot send yet', $r->json('message'));

        $this->assertSame([], FakeInquiryMailer::$sent);
        $this->assertSame('new', RgDb::table('rg_business_inquiries')->where('id', $id)->value('status'));
        $this->assertSame(0, OutreachInboundMessage::query()->count());
    }

    public function test_someone_on_the_do_not_email_list_is_not_written_to(): void
    {
        $this->mainMailbox();
        $this->touristGuide();
        $id = $this->inquiry();
        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJrafa', 'businessName' => 'Bahay Kubo Resort', 'email' => 'rafa@bahaykubo.test',
            'outreachStatus' => OutreachLead::OUTREACH_UNSUBSCRIBED, 'delete_status' => 'active',
        ])->save();

        $r = $this->send($id)->assertStatus(422);

        $this->assertStringContainsString('do-not-email list', $r->json('message'));
        $this->assertSame([], FakeInquiryMailer::$sent);
        $this->assertSame('new', RgDb::table('rg_business_inquiries')->where('id', $id)->value('status'));
    }

    public function test_a_mail_server_that_refuses_it_says_why_and_keeps_nothing(): void
    {
        $this->mainMailbox();
        $this->touristGuide();
        $id = $this->inquiry();
        FakeInquiryMailer::$fail = '535 Authentication failed';

        $r = $this->send($id)->assertStatus(422);

        $this->assertStringContainsString('535 Authentication failed', $r->json('message'));
        $this->assertStringContainsString('TouristGuide PH (Mailbox > Settings > Company mailboxes)', $r->json('message'));
        $this->assertSame(0, OutreachInboundMessage::query()->count());
        $this->assertSame('new', RgDb::table('rg_business_inquiries')->where('id', $id)->value('status'));
    }

    // ==================== the emails so far ====================

    public function test_the_history_has_what_was_sent_their_answers_and_the_email_flows_emails(): void
    {
        $this->mainMailbox();
        $tg = $this->touristGuide();
        $id = $this->inquiry();

        $flow = MailFlow::create(['audience' => 'touristguide', 'name' => 'Welcome new businesses', 'trigger' => 'inquiry', 'graph' => '{}', 'isOn' => true, 'delete_status' => 'active']);
        $flowSend = function (array $over) use ($flow) {
            return MailFlowSend::create(array_merge([
                'flowId' => $flow->id, 'audience' => 'touristguide', 'stepId' => 's1', 'toEmail' => 'rafa@bahaykubo.test',
                'subject' => 'Welcome to Tourist Guide PH', 'html' => '<html><head><style>p{color:red}</style></head><body><p>Hello Rafa,</p><p>Thanks &amp; welcome.</p></body></html>',
                'status' => 'sent', 'via' => 'c' . $flow->id, 'token' => Str::random(32), 'sentAt' => Carbon::now('Asia/Manila')->subDay(),
                'openedAt' => Carbon::now('Asia/Manila')->subHours(20), 'delete_status' => 'active',
            ], $over));
        };
        $welcome = $flowSend(['via' => 'c' . $tg->id]);
        $flowSend(['status' => 'test', 'subject' => 'A test of the flow']);
        $flowSend(['audience' => 'salpakan', 'subject' => 'Another audience']);
        $flowSend(['toEmail' => 'someone@else.test', 'subject' => 'Someone else']);

        $this->travelTo(Carbon::parse('2026-12-29 10:00:00', 'Asia/Manila'));
        $this->send($id)->assertOk();
        $lead = OutreachLead::query()->firstOrFail();
        $this->travelTo(Carbon::parse('2026-12-29 11:30:00', 'Asia/Manila'));
        OutreachInboundMessage::create([
            'usersId' => $this->admin()->id, 'leadId' => $lead->id, 'messageUid' => '7', 'messageId' => 'answer@bahaykubo.test',
            'senderEmail' => 'rafa@bahaykubo.test', 'senderName' => 'Rafa Dizon', 'subject' => 'Re: Your listing on Tourist Guide PH',
            'bodyText' => "Salamat! We will send photos.\n\nRafa", 'direction' => OutreachInboundMessage::DIRECTION_INBOUND,
            'isBounce' => false, 'isReplied' => false, 'receivedAt' => Carbon::now('Asia/Manila'),
            'mailbox' => 'c' . $tg->id, 'companyId' => $tg->id, 'delete_status' => 'active',
        ]);

        $r = $this->actingAs($this->admin())->getJson(route('resort-guru-inquiries.emails', ['id' => $id]))->assertOk()
            ->assertJsonPath('data.mailbox.ok', true)
            ->assertJsonPath('data.mailbox.from', 'hello@touristguideph.test')
            ->assertJsonPath('data.mailbox.canRead', true);
        $items = $r->json('data.items');

        $this->assertSame(['in', 'out', 'flow'], array_column($items, 'kind'));
        $this->assertSame('They wrote', $items[0]['who']);
        $this->assertStringContainsString('We will send photos.', $items[0]['text']);
        $this->assertSame('Email flow "Welcome new businesses"', $items[2]['who']);
        $this->assertSame('opened', $items[2]['status']);
        $this->assertSame((int) $welcome->id, $items[2]['sendId']);
        $this->assertSame('TouristGuide PH', $items[2]['mailbox']);
        $this->assertSame("Hello Rafa,\n\nThanks & welcome.", $items[2]['text']);
        $this->assertNotNull($items[0]['url']);
        $this->assertSame($items[0]['url'], $items[1]['url']);

        // the page shows them, with the window to write the next one
        $this->get(route('resort-guru-inquiries.show', ['id' => $id]))->assertOk()
            ->assertSee('Emails with Rafa Dizon')
            ->assertSee('id="inqEmailModal"', false)
            ->assertSee('class="btn btn-outline-primary w-100 mb-2 inq-email"', false)
            ->assertSee('data-email="Rafa@BahayKubo.test"', false)
            ->assertSee('We will send photos.');
    }

    public function test_the_list_opens_the_window_and_guests_get_nothing(): void
    {
        $id = $this->inquiry();

        $this->actingAs($this->admin())->get(route('resort-guru-inquiries.index'))->assertOk()
            ->assertSee('id="inqEmailModal"', false)
            ->assertSee('data-id="' . $id . '"', false)
            ->assertSee('data-inq-status="' . $id . '"', false);

        $this->getJson(route('resort-guru-inquiries.emails', ['id' => 999]))->assertNotFound();
        $this->send(999)->assertNotFound();

        auth()->logout();
        $this->get(route('resort-guru-inquiries.emails', ['id' => $id]))->assertRedirect(route('login'));
        $this->post(route('resort-guru-inquiries.email'), ['id' => $id, 'subject' => 'x', 'body' => 'y'])->assertRedirect(route('login'));
        $this->assertSame([], FakeInquiryMailer::$sent);
    }
}

/** The mail server, faked: what was sent, or a refusal. */
class FakeInquiryMailer extends SmtpMailerService
{
    public static array $sent = [];

    public static ?string $fail = null;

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
        if (self::$fail !== null) {
            $this->cc = [];

            return ['success' => false, 'messageId' => null, 'response' => null, 'error' => self::$fail];
        }

        $messageId = 'inq' . (count(self::$sent) + 1) . '@sender.test';
        self::$sent[] = [
            'from' => (string) $this->settings->smtpFromEmail,
            'to' => $toEmail,
            'toName' => $toName,
            'cc' => $this->cc,
            'subject' => $subject,
            'body' => $htmlBody,
            'messageId' => $messageId,
        ];
        $this->cc = [];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}

/** No DNS lookup leaves the test. */
class NoInquiryDns extends DnsAuthService
{
    protected function rawLookup(string $name, int $type): ?array
    {
        return [];
    }
}
