<?php

namespace Tests\Feature\Crm;

use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use App\Modules\Crm\Services\CrmContacts;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\OutreachTestCase;

/**
 * Base for the CRM module's tests (2027-01-02): Lead Finder's tables (OutreachTestCase makes
 * them on an in-memory SQLite database and refuses any other), the Email flows' and the CRM's.
 * The mailboxes send through a fake SMTP sender and DNS answers nothing; the names and
 * addresses are made up.
 *
 * Run with: vendor/bin/phpunit -c phpunit.crm.xml
 */
abstract class CrmTestCase extends OutreachTestCase
{
    /** The Mailbox's models remember whether their tables are there, for the whole run. */
    private const TABLE_FLAGS = [
        \App\Modules\OutreachEngine\Models\OutreachCompany::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachConversation::class => ['tableExists', 'hasModuleColumn'],
        \App\Modules\OutreachEngine\Models\OutreachDmarcReport::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachFlow::class => ['tablesExist'],
        \App\Modules\OutreachEngine\Models\OutreachSenderDomain::class => ['tableExists'],
        \App\Modules\OutreachEngine\Models\OutreachSenderHealth::class => ['tableExists'],
    ];

    private string $storage = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetTableFlags();

        (require base_path('database/migrations/2026_12_23_800000_create_mailflow_tables.php'))->up();
        (require base_path('app/Modules/Crm/Database/Migrations/2027_01_02_800000_create_crm_contacts_tables.php'))->up();
        Crm::forget();

        FakeCrmMailer::$sent = [];
        FakeCrmMailer::$fail = null;
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeCrmMailer($params['settings']);
        });
        $this->app->instance(DnsAuthService::class, new NoCrmDns());

        // the CSV files the import keeps for a while: never in the app's own storage folder
        $this->storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm-tests-' . Str::random(8);
        File::ensureDirectoryExists($this->storage . '/app');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        $this->forgetTableFlags();
        if ($this->storage !== '' && is_dir($this->storage)) {
            File::deleteDirectory($this->storage);
        }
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

    // ==================== Lead Finder ====================

    /** The main mailbox, able to send and read. */
    protected function mainMailbox(): OutreachSetting
    {
        return $this->settings([
            'smtpHost' => 'smtp.main.test', 'smtpPort' => 587, 'smtpUsername' => 'john@main.test', 'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@main.test', 'smtpFromName' => 'John',
            'imapHost' => 'imap.main.test', 'imapPort' => 993, 'imapUsername' => 'john@main.test', 'imapPassword' => 'app-password',
        ]);
    }

    /** A company of ours with its own mailbox (Mailbox > Settings > Company mailboxes). */
    protected function company(string $businessKey, string $name, array $over = []): OutreachCompany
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

    protected function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJcrm' . $n, 'businessName' => 'Lagoon Resort ' . $n,
            'city' => 'Bauang', 'province' => 'La Union', 'phone' => '0917 555 ' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'email' => 'owner' . $n . '@lagoon' . $n . '.test', 'emailSource' => OutreachLead::SOURCE_WEBSITE,
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED, 'outreachStatus' => OutreachLead::OUTREACH_CONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    /** A flow email Lead Finder sent to the lead ($daysAgo days ago). */
    protected function sent(OutreachLead $lead, int $daysAgo = 1, array $over = []): OutreachEmailLog
    {
        static $n = 0;
        $n++;
        $at = Carbon::now()->subDays($daysAgo);

        return OutreachEmailLog::create(array_merge([
            'usersId' => $lead->usersId, 'leadId' => $lead->id, 'messageId' => 'flow' . $n . '@ours.test', 'trackingId' => 'trk' . $n . Str::random(6),
            'subjectUsed' => 'A quick question, ' . $lead->businessName, 'bodyUsed' => 'Hello there', 'status' => OutreachEmailLog::STATUS_SENT,
            'sentAt' => $at, 'flowId' => 7, 'mailbox' => 'main', 'companyId' => null, 'delete_status' => 'active',
        ], $over));
    }

    /** Their answer, read from one of our mailboxes. */
    protected function reply(OutreachLead $lead, array $over = []): OutreachInboundMessage
    {
        $m = new OutreachInboundMessage();
        $m->forceFill(array_merge([
            'usersId' => $lead->usersId, 'leadId' => $lead->id, 'messageUid' => 'u' . Str::random(10), 'messageId' => Str::random(12) . '@them.test',
            'senderEmail' => $lead->email, 'senderName' => 'The owner', 'subject' => 'Re: A quick question', 'bodyText' => 'Yes, tell me more.',
            'direction' => OutreachInboundMessage::DIRECTION_INBOUND, 'isBounce' => false, 'receivedAt' => Carbon::now(),
            'mailbox' => 'main', 'delete_status' => 'active',
        ], $over))->save();

        return $m->fresh();
    }

    protected function suppress(string $email, string $reason = OutreachSuppression::REASON_UNSUBSCRIBED): OutreachSuppression
    {
        return OutreachSuppression::create(['usersId' => $this->admin()->id, 'email' => $email, 'reason' => $reason, 'delete_status' => 'active']);
    }

    /** One collector run over what changed. */
    protected function collect(): array
    {
        Crm::forget();

        return (new CrmCollector())->run(20);
    }

    // ==================== the CRM ====================

    protected function contact(array $data = [], array $companies = [], array $tags = []): CrmContact
    {
        [$c, $errors] = CrmContacts::save(array_merge(['email' => 'mira' . Str::random(5) . '@example.test', 'firstName' => 'Mira'], $data)
            + ['companies' => $companies, 'tags' => $tags], null, $this->admin()->id);
        $this->assertNotNull($c, implode(' ', $errors));

        return $c;
    }

    protected function tag(string $name): CrmTag
    {
        return CrmTag::create(['name' => $name, 'color' => '#556ee6', 'tagOrder' => 1, 'delete_status' => 'active']);
    }
}

/** SMTP that never leaves the test: what would have gone is kept. */
class FakeCrmMailer extends SmtpMailerService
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

        $messageId = 'crm' . (count(self::$sent) + 1) . '@sender.test';
        self::$sent[] = [
            'from' => (string) $this->settings->smtpFromEmail,
            'to' => $toEmail,
            'toName' => $toName,
            'cc' => $this->cc,
            'subject' => $subject,
            'body' => $htmlBody,
            'headers' => $headers,
            'messageId' => $messageId,
        ];
        $this->cc = [];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}

/** No DNS lookup leaves the test. */
class NoCrmDns extends DnsAuthService
{
    protected function rawLookup(string $name, int $type): ?array
    {
        return [];
    }
}
