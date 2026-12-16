<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachSenderDomain;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\SenderDns;
use App\Modules\OutreachEngine\Services\SpamScore;
use App\Modules\OutreachEngine\Support\Businesses;

/**
 * Settings > "DNS & DMARC" per mailbox (2026-12-17): the mail provider and DNS host guessed
 * from MX / NS, the DMARC record built from the policy picked, the SPF record merged (never a
 * second one), DKIM looked for under the provider's selectors, the live records compared
 * (add / change / fix / already there), the next rollout step, and the card summary. DNS is
 * faked: no lookup leaves the test.
 */
class LeadFinderSenderDnsTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FakeDns::$records = [];
        FakeDns::$broken = false;
        $this->app->instance(DnsAuthService::class, new FakeDns());
        $this->actingAs($this->admin());
    }

    private function mainMailbox(string $from = 'john@johntugare.test'): OutreachSetting
    {
        return $this->settings([
            'smtpHost' => 'smtp.gmail.com', 'smtpPort' => 587, 'smtpUsername' => $from, 'smtpPassword' => 'app-password',
            'smtpFromEmail' => $from, 'smtpFromName' => 'John',
        ]);
    }

    private function company(string $name, string $from, string $mode = OutreachCompany::MAILBOX_OWN, ?int $userId = null): OutreachCompany
    {
        return OutreachCompany::create([
            'usersId' => $userId ?? $this->admin()->id, 'businessKey' => Businesses::guess($name, null), 'name' => $name, 'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF, 'mailboxMode' => $mode, 'fromName' => $name, 'fromEmail' => $from,
            'smtpHost' => 'smtp.example.test', 'smtpPort' => 587, 'smtpUsername' => $from, 'smtpPassword' => 'secret',
            'smtpEncryption' => 'tls', 'dailySendCap' => 20, 'delete_status' => 'active',
        ]);
    }

    private function google(string $domain = 'johntugare.test'): void
    {
        FakeDns::mx($domain, ['aspmx.l.google.com', 'alt1.aspmx.l.google.com']);
        FakeDns::ns($domain, ['kim.ns.cloudflare.com', 'rob.ns.cloudflare.com']);
        FakeDns::txt('google._domainkey.' . $domain, ['v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAs']);
    }

    private function record(array $data, string $what): ?array
    {
        return collect($data['records'])->firstWhere('what', $what);
    }

    public function test_the_window_guesses_where_the_mail_and_dns_are_and_lists_the_records_to_add(): void
    {
        $this->mainMailbox();
        $this->google();
        FakeDns::txt('johntugare.test', ['v=spf1 include:_spf.oldhost.test ~all', 'google-site-verification=abc']);

        $data = $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->json('data');
        $this->assertSame('johntugare.test', $data['domain']);
        $this->assertSame('google', $data['settings']['mailProvider']);
        $this->assertSame('cloudflare', $data['settings']['dnsHost']);
        $this->assertSame('none', $data['settings']['dmarcPolicy']);
        $this->assertSame('john@johntugare.test', $data['settings']['dmarcReportEmail']);
        $this->assertNotNull($data['checkedAt']); // read when opened
        $this->assertSame('v=DMARC1; p=none; rua=mailto:john@johntugare.test', $this->record($data, 'DMARC')['value']);
        $this->assertSame('_dmarc', $this->record($data, 'DMARC')['name']);
        $this->assertStringContainsString('dash.cloudflare.com', implode(' ', $data['hostSteps']));
        $this->assertStringContainsString('admin.google.com', implode(' ', $data['dkimSteps']));
        $this->assertStringContainsString('show up in its Inbox', $data['reportNote']);

        $res = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk();
        $data = $res->json('data');
        $this->assertNotNull($data['checkedAt']);
        $this->assertSame('pass', $data['check']['dkim']['status']);
        $this->assertSame('google', $data['check']['dkim']['selector']);
        $this->assertSame('fail', $data['check']['dmarc']['status']);
        $this->assertSame('missing', $data['summary']['state']);
        $this->assertStringContainsString('No DMARC yet', $data['stage']['now']);

        $dmarc = $this->record($data, 'DMARC');
        $this->assertSame('add', $dmarc['state']);

        // the provider is added to the SPF record that is there, keeping what it had
        $spf = $this->record($data, 'SPF');
        $this->assertSame('change', $spf['state']);
        $this->assertSame('@', $spf['name']);
        $this->assertSame('v=spf1 include:_spf.oldhost.test include:_spf.google.com ~all', $spf['value']);

        // the company cards show it, from what was last read (no lookup)
        $co = $this->company('TouristGuide', 'hello@touristguide.test');
        $this->company('Friday Tech Tambayan', '', OutreachCompany::MAILBOX_MAIN);
        $cards = collect($this->getJson(route('outreach.companies.data'))->assertOk()->json('data.companies'))->keyBy('id');
        $this->assertSame('unknown', $cards[$co->id]['dmarc']['state']);
        $this->assertSame('touristguide.test', $cards[$co->id]['dmarc']['domain']);
        $onMain = $cards->first(function ($c) { return $c['mailboxMode'] === OutreachCompany::MAILBOX_MAIN; });
        $this->assertSame('missing', $onMain['dmarc']['state']);
        $this->assertSame('johntugare.test', $onMain['dmarc']['domain']);

        $this->get(route('outreach.settings'))->assertOk()->assertSee('id="senderDnsModal"', false)->assertSee('DNS &amp; DMARC for the main mailbox', false);
    }

    public function test_a_policy_is_saved_compared_with_the_live_record_and_moved_up_step_by_step(): void
    {
        $this->mainMailbox();
        $this->google();
        FakeDns::txt('johntugare.test', ['v=spf1 include:_spf.google.com ~all']);
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=none; rua=mailto:john@johntugare.test']);

        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('monitoring', $data['summary']['state']);
        $this->assertSame('ok', $this->record($data, 'DMARC')['state']);
        $this->assertSame('ok', $this->record($data, 'SPF')['state']);
        $this->assertStringContainsString('"Quarantine" at 25%', $data['stage']['now']);
        $this->assertNull($data['stage']['caution']);

        // quarantine 25%, reports to their own address
        $data = $this->postJson(route('outreach.senderDns.save'), [
            'mailbox' => 'main', 'mailProvider' => 'google', 'dnsHost' => 'cloudflare', 'dkimSelector' => '',
            'dmarcPolicy' => 'quarantine', 'dmarcPct' => 25, 'dmarcReportEmail' => 'DMARC@johntugare.test',
        ])->assertOk()->json('data');
        $dmarc = $this->record($data, 'DMARC');
        $this->assertSame('v=DMARC1; p=quarantine; pct=25; rua=mailto:dmarc@johntugare.test', $dmarc['value']);
        $this->assertSame('change', $dmarc['state']);
        $this->assertNull($data['reportNote']);
        $this->assertNull($data['stage']['caution']);

        // once the record is changed there
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=quarantine; pct=25; rua=mailto:dmarc@johntugare.test']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('ok', $this->record($data, 'DMARC')['state']);
        $this->assertSame(['state' => 'partial', 'label' => 'DMARC: quarantine 25%', 'tone' => 'success'], $data['summary']);
        $this->assertStringContainsString('raise it to 100%', $data['stage']['now']);

        // reports to an address on another domain only arrive if that domain allows it
        $data = $this->postJson(route('outreach.senderDns.save'), [
            'mailbox' => 'main', 'mailProvider' => 'google', 'dnsHost' => 'cloudflare',
            'dmarcPolicy' => 'reject', 'dmarcPct' => 100, 'dmarcReportEmail' => 'me@gmail.test',
        ])->assertOk()->json('data');
        $this->assertSame('v=DMARC1; p=reject; rua=mailto:me@gmail.test', $this->record($data, 'DMARC')['value']);
        $this->assertStringContainsString('johntugare.test._report._dmarc.gmail.test', $data['reportNote']);

        // enforcing while DKIM is missing: a warning
        unset(FakeDns::$records['google._domainkey.johntugare.test']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertStringContainsString('DKIM does not pass yet', $data['stage']['caution']);

        // refused
        $base = ['mailbox' => 'main', 'mailProvider' => 'google', 'dnsHost' => 'cloudflare', 'dmarcPolicy' => 'none', 'dmarcPct' => 100];
        $this->postJson(route('outreach.senderDns.save'), ['dmarcPolicy' => 'block'] + $base)->assertStatus(422);
        $this->postJson(route('outreach.senderDns.save'), ['dmarcPct' => 0] + $base)->assertStatus(422);
        $this->postJson(route('outreach.senderDns.save'), ['dmarcPct' => 101] + $base)->assertStatus(422);
        $this->postJson(route('outreach.senderDns.save'), ['dkimSelector' => 'bad selector!'] + $base)->assertStatus(422);
        $this->postJson(route('outreach.senderDns.save'), ['mailProvider' => 'aol'] + $base)->assertStatus(422);
        $this->postJson(route('outreach.senderDns.save'), ['dmarcReportEmail' => 'not-an-address'] + $base)->assertStatus(422);
        $this->assertSame(1, OutreachSenderDomain::query()->count());
    }

    public function test_each_company_mailbox_has_its_own_domain_and_duplicates_are_flagged(): void
    {
        $this->mainMailbox();
        $co = $this->company('TouristGuide', 'hello@touristguide.test');
        FakeDns::mx('touristguide.test', ['mx1.hostinger.com', 'mx2.hostinger.com']);
        FakeDns::ns('touristguide.test', ['ns49.domaincontrol.com']);
        FakeDns::txt('_dmarc.touristguide.test', ['v=DMARC1; p=none', 'v=DMARC1; p=reject; rua=mailto:a@touristguide.test']);
        FakeDns::txt('hostingermail-b._domainkey.touristguide.test', ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA']);

        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'c' . $co->id])->assertOk()->json('data');
        $this->assertSame('touristguide.test', $data['domain']);
        $this->assertSame('hostinger', $data['settings']['mailProvider']);
        $this->assertSame('godaddy', $data['settings']['dnsHost']);
        $this->assertSame('hello@touristguide.test', $data['settings']['dmarcReportEmail']);
        $this->assertSame('hostingermail-b', $data['check']['dkim']['selector']);
        $this->assertSame('pass', $data['check']['dkim']['status']);
        $this->assertSame('fail', $data['check']['dmarc']['status']);
        $this->assertSame('duplicates', $data['summary']['state']);
        $this->assertSame('fix', $this->record($data, 'DMARC')['state']);
        $spf = $this->record($data, 'SPF');
        $this->assertSame('add', $spf['state']);
        $this->assertSame('v=spf1 include:_spf.mail.hostinger.com ~all', $spf['value']);
        $this->assertStringContainsString('godaddy.com', implode(' ', $data['hostSteps']));

        $card = collect($this->getJson(route('outreach.companies.data'))->json('data.companies'))->firstWhere('id', $co->id);
        $this->assertSame('danger', $card['dmarc']['tone']);

        // two mailboxes on one domain share the settings
        $this->company('Dragon Scale Games', 'games@touristguide.test');
        $this->assertSame(['Dragon Scale Games <games@touristguide.test>'],
            $this->getJson(route('outreach.senderDns', ['mailbox' => 'c' . $co->id]))->assertOk()->json('data.sharedWith'));
        $this->assertSame(1, OutreachSenderDomain::query()->count());
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'c' . OutreachCompany::query()->where('name', 'Dragon Scale Games')->value('id')]))
            ->assertOk()->assertJsonPath('data.summary.state', 'duplicates');

        // a company on the main mailbox opens the main mailbox's domain
        $onMain = $this->company('Friday Tech Tambayan', '', OutreachCompany::MAILBOX_MAIN);
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'c' . $onMain->id]))->assertOk()
            ->assertJsonPath('data.domain', 'johntugare.test')->assertJsonPath('data.onMain', true);

        // someone else's company, an unknown key, a mailbox with no address
        $other = $this->company('Ani-Senso', 'hi@anee.test', OutreachCompany::MAILBOX_OWN, $this->admin('other@example.test')->id);
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'c' . $other->id]))->assertStatus(404);
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'everything']))->assertStatus(404);
        OutreachSetting::query()->update(['smtpFromEmail' => null]);
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertStatus(422);
    }

    public function test_a_record_already_there_becomes_the_settings_and_is_never_weakened_by_accident(): void
    {
        $this->mainMailbox();
        $this->google();
        FakeDns::txt('johntugare.test', ['v=spf1 include:_spf.google.com -all']);
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=reject; pct=60; rua=mailto:reports@johntugare.test!10m,mailto:x@vendor.test; adkim=s']);

        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('reject', $data['settings']['dmarcPolicy']);
        $this->assertSame(60, $data['settings']['dmarcPct']);
        $this->assertContains(60, $data['percents']);
        $this->assertSame('reports@johntugare.test', $data['settings']['dmarcReportEmail']);
        $this->assertSame('ok', $this->record($data, 'DMARC')['state']);
        $this->assertSame(['state' => 'partial', 'label' => 'DMARC: reject 60%', 'tone' => 'success'], $data['summary']);

        // picking a weaker policy says so
        $data = $this->postJson(route('outreach.senderDns.save'), [
            'mailbox' => 'main', 'mailProvider' => 'google', 'dnsHost' => 'cloudflare', 'dmarcPolicy' => 'none', 'dmarcPct' => 100,
            'dmarcReportEmail' => 'reports@johntugare.test',
        ])->assertOk()->json('data');
        $this->assertSame('change', $this->record($data, 'DMARC')['state']);
        $this->assertStringContainsString('weaker than the record there', $this->record($data, 'DMARC')['note']);
        // its other tags stay
        $this->assertSame('v=DMARC1; p=none; rua=mailto:reports@johntugare.test; adkim=s', $this->record($data, 'DMARC')['value']);

        // a later check never overwrites what was picked
        $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->assertJsonPath('data.settings.dmarcPolicy', 'none');

        // enforcing with neither SPF nor DKIM passing
        FakeDns::$records = [];
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('missing', $data['summary']['state']);
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=reject']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertStringContainsString('nothing of yours passes it yet', $data['stage']['now']);
        $this->assertStringContainsString('SPF and DKIM do not pass yet', $data['stage']['caution']);
    }

    public function test_a_record_added_later_shows_without_pressing_check_again(): void
    {
        // (the user: "No DMARC record found ... even if i already set it up in the settings")
        $this->mainMailbox();
        $this->google();
        FakeDns::txt('johntugare.test', ['v=spf1 include:_spf.google.com ~all']);

        // opened: read at once
        $data = $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->json('data');
        $this->assertNotNull($data['checkedAt']);
        $this->assertSame('missing', $data['summary']['state']);
        $this->assertStringContainsString('No DMARC record found at _dmarc.johntugare.test', $data['check']['dmarc']['message']);
        $this->assertSame('fail', collect(SpamScore::sender('john@johntugare.test'))->firstWhere('key', 'dmarc')['status']);

        // the owner adds it where the DNS is kept
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=reject; rua=mailto:john@johntugare.test']);

        // opened again a minute later: the read is kept
        $this->travel(1)->minutes();
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->assertJsonPath('data.summary.state', 'missing');

        // saving reads again
        $data = $this->postJson(route('outreach.senderDns.save'), [
            'mailbox' => 'main', 'mailProvider' => 'google', 'dnsHost' => 'cloudflare', 'dmarcPolicy' => 'reject', 'dmarcPct' => 100,
            'dmarcReportEmail' => 'john@johntugare.test',
        ])->assertOk()->json('data');
        $this->assertSame('enforcing', $data['summary']['state']);
        $this->assertSame('ok', $this->record($data, 'DMARC')['state']);

        // taken away again: opened after 5 minutes, it reads again
        unset(FakeDns::$records['_dmarc.johntugare.test']);
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->assertJsonPath('data.summary.state', 'enforcing');
        $this->travel(6)->minutes();
        $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->assertJsonPath('data.summary.state', 'missing');

        // the company cards read a problem again after 10 minutes
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=reject; rua=mailto:john@johntugare.test']);
        $dns = app(SenderDns::class);
        $this->assertSame('missing', $dns->summaryFor($this->admin()->id, 'john@johntugare.test')['state']);
        $this->travel(11)->minutes();
        $this->assertSame('enforcing', $dns->summaryFor($this->admin()->id, 'john@johntugare.test')['state']);

        // the spam check keeps a missing record 5 minutes, not 6 hours
        $this->assertSame('pass', collect(SpamScore::sender('john@johntugare.test'))->firstWhere('key', 'dmarc')['status']);
    }

    public function test_email_to_the_domain_that_goes_to_the_website_is_flagged_with_the_mx_to_fix(): void
    {
        // (johntugare.com: its MX named johntugare.com, which had moved to the website's server)
        $settings = $this->mainMailbox('hello@johntugare.test');
        $settings->update(['imapHost' => 'mail.johntugare.test', 'imapPort' => 993, 'imapUsername' => 'hello@johntugare.test', 'imapPassword' => 'secret']);
        FakeDns::mx('johntugare.test', ['johntugare.test']);
        FakeDns::a('johntugare.test', ['103.133.1.1']);          // the website
        FakeDns::a('mail.johntugare.test', ['15.235.219.232']);  // the mail server it reads
        FakeDns::txt('_dmarc.johntugare.test', ['v=DMARC1; p=reject; rua=mailto:hello@johntugare.test']);
        $what = 'MX (where email to johntugare.test goes)';

        $data = $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->json('data');
        $this->assertSame('fail', $data['check']['mx']['status']);
        $this->assertStringContainsString('delivered to johntugare.test (103.133.1.1), which is your website\'s address, not the mail server this mailbox reads (mail.johntugare.test, 15.235.219.232)', $data['check']['mx']['message']);
        $mx = $this->record($data, $what);
        $this->assertSame(['fix', 'MX', '@', 'mail.johntugare.test'], [$mx['state'], $mx['type'], $mx['name'], $mx['value']]);
        $this->assertStringContainsString('now "johntugare.test", your website', $mx['note']);
        $this->assertStringContainsString('Email Routing', $mx['note']);
        $this->assertStringStartsWith('Answers do not arrive: Email to johntugare.test is delivered to johntugare.test', $data['stage']['caution']);
        $this->assertStringNotContainsString('Changed it already?', $data['check']['mx']['message']);

        // changed at the DNS host, but this server's DNS still keeps the old record (80 more minutes)
        FakeDns::$records['johntugare.test'][DNS_MX][0]['ttl'] = 4800;
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertStringEndsWith('Changed it already? DNS keeps the old record for a while: this server reads it again in about 1 hour 20 minutes, and email may go to the old place until DNS everywhere has the new one.', $data['check']['mx']['message']);
        $this->assertSame('a minute', \App\Modules\OutreachEngine\Services\MailRoute::duration(20));
        $this->assertSame('4 hours', \App\Modules\OutreachEngine\Services\MailRoute::duration(14400));

        // the MX fixed: saving reads again, nothing flagged
        FakeDns::mx('johntugare.test', ['mail.johntugare.test']);
        $data = $this->postJson(route('outreach.senderDns.save'), [
            'mailbox' => 'main', 'mailProvider' => 'other', 'dnsHost' => 'other', 'dmarcPolicy' => 'reject', 'dmarcPct' => 100,
            'dmarcReportEmail' => 'hello@johntugare.test',
        ])->assertOk()->json('data');
        $this->assertSame('pass', $data['check']['mx']['status']);
        $this->assertNull($this->record($data, $what));
        $this->assertStringNotContainsString('Answers do not arrive', (string) $data['stage']['caution']);

        // the website and the mail on one server (shared hosting): fine
        FakeDns::mx('johntugare.test', ['johntugare.test']);
        FakeDns::a('johntugare.test', ['15.235.219.232']);
        $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->assertJsonPath('data.check.mx.status', 'pass');

        // an MX that has no address
        FakeDns::mx('johntugare.test', ['mx.gone.test']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('fail', $data['check']['mx']['status']);
        $this->assertStringContainsString('mx.gone.test (its MX record), which has no address', $data['check']['mx']['message']);

        // Google Workspace reads on imap.gmail.com and receives on aspmx: never flagged
        $settings->update(['imapHost' => 'imap.gmail.com']);
        $this->google();
        FakeDns::a('aspmx.l.google.com', ['142.250.4.26']);
        FakeDns::a('imap.gmail.com', ['142.250.4.108']);
        FakeDns::a('johntugare.test', ['103.133.1.1']);
        $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->assertJsonPath('data.check.mx.status', 'pass');
    }

    public function test_a_server_that_cannot_look_records_up_says_so_instead_of_missing(): void
    {
        $this->mainMailbox();
        FakeDns::$broken = true;

        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('other', $data['settings']['mailProvider']);
        $this->assertSame('other', $data['settings']['dnsHost']);
        $this->assertSame('unread', $data['summary']['state']);
        $this->assertSame('add', $this->record($data, 'DMARC')['state']);
        $this->assertStringContainsString('could not read', $this->record($data, 'DMARC')['note']);
        $this->assertStringContainsString('could not read', $data['stage']['now']);
    }

    public function test_the_records_are_built_the_standard_way(): void
    {
        $this->assertSame('v=DMARC1; p=none', SenderDns::dmarcValue('none', 25, null));
        $this->assertSame('v=DMARC1; p=quarantine; pct=50; rua=mailto:d@x.test', SenderDns::dmarcValue('quarantine', 50, ' D@X.test '));
        $this->assertSame('v=DMARC1; p=reject; rua=mailto:d@x.test', SenderDns::dmarcValue('reject', 100, 'd@x.test'));
        $this->assertSame('v=DMARC1; p=none', SenderDns::dmarcValue('everything', 100, ''));
        $this->assertSame(['v' => 'DMARC1', 'p' => 'quarantine', 'pct' => '25'], SenderDns::tags('v=DMARC1;p=quarantine; pct=25;'));

        // a sending sub-domain: the names DNS panels want
        FakeDns::mx('news.example.com.ph', []);
        FakeDns::ns('news.example.com.ph', []);
        FakeDns::ns('example.com.ph', ['dns1.registrar-servers.com']);
        $this->mainMailbox('john@news.example.com.ph');
        $data = $this->getJson(route('outreach.senderDns', ['mailbox' => 'main']))->assertOk()->json('data');
        $this->assertSame('namecheap', $data['settings']['dnsHost']);
        $this->assertSame('_dmarc.news', $this->record($data, 'DMARC')['name']);
        $this->assertSame('_dmarc.news.example.com.ph', $this->record($data, 'DMARC')['fqdn']);

        // another provider: an SPF record that lets no server send is flagged
        FakeDns::txt('news.example.com.ph', ['v=spf1 -all']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('other', $data['settings']['mailProvider']);
        $this->assertSame('fix', $this->record($data, 'SPF')['state']);
        $this->assertSame('news', $this->record($data, 'SPF')['name']);
        $this->assertStringContainsString('lets no server send', $this->record($data, 'SPF')['note']);
        FakeDns::txt('news.example.com.ph', ['v=spf1 include:mail.someprovider.test ~all']);
        $data = $this->postJson(route('outreach.senderDns.check'), ['mailbox' => 'main'])->assertOk()->json('data');
        $this->assertSame('ok', $this->record($data, 'SPF')['state']);
    }
}

/** DNS answers from a table: name => type => records. */
class FakeDns extends DnsAuthService
{
    public static array $records = [];

    public static bool $broken = false;

    public static function txt(string $name, array $values): void
    {
        self::$records[$name][DNS_TXT] = array_map(function ($v) use ($name) {
            return ['host' => $name, 'type' => 'TXT', 'txt' => $v, 'entries' => [$v]];
        }, $values);
    }

    public static function a(string $name, array $ips): void
    {
        self::$records[$name][DNS_A] = array_map(function ($ip) use ($name) {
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

    protected function rawLookup(string $name, int $type): ?array
    {
        if (self::$broken) {
            return null;
        }

        return self::$records[strtolower($name)][$type] ?? [];
    }
}
