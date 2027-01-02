<?php

namespace Tests\Feature\Crm;

use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowRun;
use App\Models\MailFlowSend;
use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactLead;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmContacts;
use App\Modules\Crm\Services\CrmFlows;
use App\Modules\Crm\Services\CrmMail;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Services\MailFlows\MailFlowEngine;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowTemplates;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * Emailing the CRM's people (2027-01-02): one email from a company's own mailbox (through the
 * Mailbox), "Email them" to many, and the Email flows per company (crm_{businessKey}): put in
 * by hand, or by a new contact, a tag or a group. Nobody the CRM may not email goes in or gets
 * the next email. Resend and SMTP are faked.
 */
class CrmFlowsTest extends CrmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        config(['services.resend.key' => 'test-resend-key']);
        Http::fake(['api.resend.com/*' => function () {
            static $n = 0;

            return Http::response(['id' => 'resend-' . (++$n)], 200);
        }]);
    }

    private function resend(string $businessKey): string
    {
        $audience = CrmFlows::audienceOf($businessKey);
        MailFlows::saveSettings($audience, ['sender' => 'resend', 'resendFrom' => 'news@' . $businessKey . '.test', 'fromName' => 'Test Sender']);

        return $audience;
    }

    /** The emails sent to Resend so far. */
    private function resendCalls(): array
    {
        return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'api.resend.com'))
            ->map(fn ($p) => json_decode((string) $p[0]->body(), true))->values()->all();
    }

    private function flow(string $audience, array $start, array $more = [], bool $on = true): MailFlow
    {
        $steps = array_merge([['id' => 's1', 'kind' => 'start', 'data' => array_merge(['trigger' => 'manual', 'perDay' => 200], $start)]], $more ?: [
            ['id' => 's2', 'kind' => 'email', 'data' => ['mode' => 'write', 'subject' => 'Hello {first_name}', 'body' => "Hi {first_name} of {business_name},\n\nA new offer.", 'instruction' => '', 'button' => '', 'buttonUrl' => '', 'anyHour' => false]],
            ['id' => 's3', 'kind' => 'end', 'data' => ['outcome' => 'Sent']],
        ]);
        $g = MailFlowGraph::from(['version' => 1, 'steps' => $steps]);

        return MailFlow::create(['usersId' => $this->admin()->id, 'audience' => $audience, 'name' => 'Offer', 'trigger' => $g->trigger(),
            'graph' => $g->toJson(), 'isOn' => $on, 'startedAt' => $on ? Carbon::now() : null, 'delete_status' => 'active']);
    }

    private function engine(): array
    {
        return (new MailFlowEngine())->run();
    }

    // ==================== the companies as audiences ====================

    public function test_every_company_of_ours_is_an_audience_that_fits_the_tables(): void
    {
        $this->assertCount(count(Crm::companies()), CrmFlows::audiences());
        foreach (array_keys(Crm::companies()) as $key) {
            $audience = CrmFlows::audienceOf($key);
            $this->assertLessThanOrEqual(20, strlen($audience), $audience);
            $this->assertTrue(CrmFlows::is($audience));
            $this->assertTrue(MailFlows::valid($audience));
            $this->assertSame($key, CrmFlows::businessOf($audience));
            $this->assertTrue(Route::has('crm-email-' . $key . '-flows'), $key);
        }
        $this->assertSame('crm_anee', CrmFlows::audienceOf('anee'));
        $ftt = CrmFlows::audienceOf('fridaytechtambayan');
        $this->assertSame(20, strlen($ftt));
        $this->assertStringStartsWith('crm_fridaytecht', $ftt);
        $this->assertFalse(CrmFlows::is('crm_madeup'));
        $this->assertFalse(MailFlows::valid('crm_madeup'));

        // a low daily limit to start with (the same mailboxes as the cold emails)
        $this->assertSame(CrmFlows::DAILY_CAP, MailFlows::settings('crm_anee')['dailyCap']);
        $this->assertSame(300, MailFlows::settings('touristguide')['dailyCap']);

        // ready-made flows to start from, each one that can be switched on as it is (the tag one once its tag is picked)
        $templates = MailFlowTemplates::for('crm_anee');
        $this->assertNotEmpty($templates);
        foreach ($templates as $key => $t) {
            $g = MailFlowGraph::from($t['graph'])->validate(['audience' => 'crm_anee']);
            $this->assertSame($key === 'tagged' ? ['Pick the tag.'] : [], array_column($g->errors(), 'message'), $key);
        }

        $this->get(route('crm-email-anee-flows'))->assertOk()->assertSee('anee.io');
        $this->get(route('crm-email-fridaytechtambayan-flows'))->assertOk()->assertSee('Friday Tech Tambayan');
    }

    public function test_the_flow_editor_works_for_a_crm_company(): void
    {
        $this->resend('anee');
        $vip = $this->tag('VIP');
        $this->contact(['email' => 'ana@farm.test'], ['anee'], [$vip->id]);

        $url = $this->postJson(route('crm-email-anee-flow-create'), ['template' => 'tagged'])->assertOk()->json('data.url');
        $flow = MailFlow::where('audience', 'crm_anee')->firstOrFail();
        $this->get($url)->assertOk();

        $get = $this->getJson(route('crm-email-anee-flow-get', ['id' => $flow->id]))->assertOk();
        $this->assertTrue($get->json('data.context.crm'));
        $this->assertContains(['value' => (string) $vip->id, 'label' => 'VIP'], $get->json('data.context.tags'));
        $this->assertSame(['Pick the tag.'], array_column($get->json('data.errors'), 'message'));

        // switched on only once its tag is picked
        $this->postJson(route('crm-email-anee-flow-switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422);
        $graph = $get->json('data.graph');
        $graph['steps'][0]['data']['tagId'] = $vip->id;
        $this->postJson(route('crm-email-anee-flow-save'), ['id' => $flow->id, 'name' => 'VIP welcome', 'graph' => json_encode($graph)])->assertOk();
        $check = $this->postJson(route('crm-email-anee-flow-check'), ['graph' => json_encode($graph)])->assertOk();
        $this->assertSame([], $check->json('data.errors'));
        $this->assertSame(1, $check->json('data.reach'));
        $this->postJson(route('crm-email-anee-flow-switch'), ['id' => $flow->id, 'on' => 1])->assertOk();

        $email = collect($graph['steps'])->firstWhere('kind', 'email');
        $preview = $this->postJson(route('crm-email-anee-flow-preview'), ['step' => json_encode($email['data'])])->assertOk();
        $this->assertSame('Maria, here is what I promised', $preview->json('data.subject')); // the sample contact's words

        $this->get(route('crm-email-anee-people'))->assertOk();
    }

    // ==================== one email ====================

    public function test_one_email_goes_from_the_companys_own_mailbox_through_the_mailbox(): void
    {
        $this->mainMailbox();
        $anee = $this->company('anee', 'anee.io');
        $lead = $this->lead(1, ['email' => 'lito@farm.test']);
        $c = $this->contact(['email' => 'lito@farm.test', 'firstName' => 'Lito', 'businessName' => 'Lito Farms'], ['anee']);
        CrmContactLead::create(['contactId' => $c->id, 'leadId' => $lead->id, 'usersId' => $this->admin()->id]);

        $r = $this->postJson(route('crm.contact.email'), ['id' => $c->id, 'business' => 'anee', 'cc' => 'team@ours.test',
            'subject' => 'For {business_name}', 'body' => "Hi {first_name},\n\nSee {site_link} for the rice calculator."])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertCount(1, FakeCrmMailer::$sent);
        $mail = FakeCrmMailer::$sent[0];
        $this->assertSame('hello@aneeio.test', $mail['from']);
        $this->assertSame('lito@farm.test', $mail['to']);
        $this->assertSame(['team@ours.test'], $mail['cc']);
        $this->assertSame('For Lito Farms', $mail['subject']);
        $this->assertStringContainsString('Hi Lito,', $mail['body']);
        $this->assertStringContainsString('https://anee.io', $mail['body']);

        // kept in Mailbox > Inbox as the CRM's, on the lead it came from
        $conversation = OutreachConversation::query()->where('leadId', $lead->id)->firstOrFail();
        $this->assertSame(MailboxInbox::MODULE_CRM, $conversation->module);
        $this->assertSame('c' . $anee->id, $conversation->mailbox);
        $this->assertSame('CRM', MailboxInbox::moduleLabel($conversation->module));
        $this->assertSame(route('mailbox.index', ['c' => $conversation->id]), $r->json('data.conversationUrl'));

        $c = $c->fresh();
        $this->assertNotNull($c->lastEmailedAt);
        $this->assertSame('delivered', $c->emailStatus);
        $this->assertTrue(CrmActivity::where('contactId', $c->id)->where('type', 'emailed')->exists());

        // the history shows it
        $history = $this->getJson(route('crm.contact.email-info', ['id' => $c->id]))->assertOk()->json('data.history');
        $this->assertSame('For Lito Farms', $history[0]['subject']);

        // a new address (no lead yet) gets one, linked to the contact
        $d = $this->contact(['email' => 'new@farm.test', 'firstName' => 'Nena'], ['anee']);
        $this->postJson(route('crm.contact.email'), ['id' => $d->id, 'business' => 'anee', 'subject' => 'Hello', 'body' => 'Hi {first_name}'])->assertOk();
        $this->assertTrue(CrmContactLead::where('contactId', $d->id)->exists());
        $this->assertSame(2, count(FakeCrmMailer::$sent));
    }

    public function test_an_email_that_cannot_go_says_why_and_sends_nothing(): void
    {
        $this->mainMailbox();
        $this->company('anee', 'anee.io');
        $c = $this->contact(['email' => 'lito@farm.test', 'firstName' => 'Lito'], ['anee']);
        $send = fn (array $in) => $this->postJson(route('crm.contact.email'), array_merge(['id' => $c->id, 'business' => 'anee', 'subject' => 'Hello', 'body' => 'Hi'], $in));

        $send(['body' => 'Hi {first_name}, your {farm_size}'])->assertStatus(422)->assertJsonPath('message',
            'These merge fields are not known: {farm_size}. Take them out, or add the field in CRM > Fields & tags.');
        $send(['business' => 'touristguideph'])->assertStatus(422)->assertJsonPath('message',
            'TouristGuide.ph has no mailbox yet. Add the company TouristGuide.ph in Mailbox > Settings > Company mailboxes, with its sending (SMTP) details.');
        $send(['subject' => ''])->assertStatus(422);

        CrmContacts::setDoNotEmail($c, true, 'Asked us to stop', null);
        $send([])->assertStatus(422)->assertJsonPath('message', 'Not sent: Marked "Do not email": Asked us to stop');

        CrmContacts::setDoNotEmail($c->fresh(), false, null, null);
        $this->suppress('LITO@farm.test');
        $send([])->assertStatus(422)->assertJsonPath('message', 'Not sent: On Lead Finder\'s do-not-email list (unsubscribed).');

        $this->assertCount(0, FakeCrmMailer::$sent);

        // the company the main mailbox writes for (John Tugare) sends from it
        $this->assertSame([], CrmMail::unknownTokens('Hi {first_name} {site_link} {email}'));
        $main = collect(CrmMail::mailboxes($c))->firstWhere('business', 'johntugare');
        $this->assertTrue($main['ok']);
        $this->assertTrue($main['usesMain']);
        $this->assertSame('main', $main['mailbox']);
    }

    // ==================== flows ====================

    public function test_people_put_in_by_hand_get_the_flows_email_and_the_ones_who_cannot_are_left_out(): void
    {
        $audience = $this->resend('anee');
        $flow = $this->flow($audience, ['trigger' => 'manual']);
        $a = $this->contact(['email' => 'ana@farm.test', 'firstName' => 'Ana', 'businessName' => 'Ana Farms'], ['anee']);
        $b = $this->contact(['email' => 'ben@farm.test', 'firstName' => 'Ben'], []); // not anee's yet: becomes one
        $c = $this->contact(['email' => 'cora@farm.test', 'firstName' => 'Cora'], ['anee']);
        CrmContacts::setDoNotEmail($c, true, 'Asked us to stop', null);

        $r = $this->postJson(route('crm.flow-put'), ['flowId' => $flow->id, 'ids' => [$a->id, $b->id, $c->id]])->assertOk();
        $this->assertSame(2, $r->json('data.put'));
        $this->assertStringContainsString('1 left out: Marked "Do not email": Asked us to stop.', $r->json('message'));
        $this->assertContains('anee', $b->fresh()->businessKeys());

        // again: they are in it already
        $this->assertSame(2, $this->postJson(route('crm.flow-put'), ['flowId' => $flow->id, 'ids' => [$a->id, $b->id]])->json('data.already'));

        $out = $this->engine();
        $this->assertSame(2, $out['sent']);
        $calls = collect($this->resendCalls())->keyBy(fn ($m) => $m['to'][0]);
        $this->assertSame('Hello Ana', $calls['ana@farm.test']['subject']);
        $this->assertStringContainsString('Ana Farms', $calls['ana@farm.test']['html']);
        $this->assertStringContainsString('/mail-unsubscribe', $calls['ana@farm.test']['html']);
        $this->assertSame(2, MailFlowSend::where('audience', $audience)->where('status', 'sent')->count());

        // the CRM counts them (the collector reads the CRM's own flow emails)
        $this->collect();
        $this->assertSame(1, (int) $a->fresh()->emailsSent);
        $this->assertSame('delivered', $a->fresh()->emailStatus);

        // a flow of another module cannot be used from the CRM
        $other = MailFlow::create(['audience' => 'touristguide', 'name' => 'TG', 'trigger' => 'manual', 'graph' => $flow->graph, 'isOn' => true, 'delete_status' => 'active']);
        $this->postJson(route('crm.flow-put'), ['flowId' => $other->id, 'ids' => [$a->id]])->assertStatus(422);
    }

    public function test_a_switched_off_flow_keeps_them_waiting(): void
    {
        $audience = $this->resend('anee');
        $flow = $this->flow($audience, ['trigger' => 'manual'], [], false);
        $a = $this->contact(['email' => 'ana@farm.test'], ['anee']);

        $r = $this->postJson(route('crm.flow-put'), ['flowId' => $flow->id, 'all' => 1, 'f' => json_encode(['companies' => ['anee']])])->assertOk();
        $this->assertStringContainsString('The flow is switched off: they wait until you switch it on.', $r->json('message'));
        $this->assertSame(0, $this->engine()['sent']);
    }

    public function test_the_engine_stops_someone_the_crm_may_no_longer_email(): void
    {
        $audience = $this->resend('anee');
        $flow = $this->flow($audience, ['trigger' => 'manual'], [
            ['id' => 's2', 'kind' => 'wait', 'data' => ['amount' => 1, 'unit' => 'days']],
            ['id' => 's3', 'kind' => 'email', 'data' => ['mode' => 'write', 'subject' => 'Day two', 'body' => 'Hi', 'instruction' => '', 'button' => '', 'buttonUrl' => '', 'anyHour' => true]],
            ['id' => 's4', 'kind' => 'end', 'data' => ['outcome' => '']],
        ]);
        $a = $this->contact(['email' => 'ana@farm.test'], ['anee']);
        $b = $this->contact(['email' => 'ben@farm.test'], ['anee']);
        $c = $this->contact(['email' => 'cora@farm.test'], ['anee']);
        CrmFlows::put($flow, [$a, $b, $c], null);
        $this->engine();

        // before the second email: Ana asks to stop and Ben is no longer anee's
        CrmContacts::setDoNotEmail($a->fresh(), true, 'Asked us to stop', null);
        CrmContacts::removeCompany($b->fresh(), 'anee', null);
        $this->travel(25)->hours();
        $this->engine();

        $runs = MailFlowRun::where('flowId', $flow->id)->get()->keyBy(fn ($r) => MailFlowContact::find($r->contactId)->email);
        $this->assertSame('stopped', $runs['ana@farm.test']->status);
        $this->assertSame('stopped', $runs['ben@farm.test']->status);
        $this->assertSame('They are no longer a contact of anee.io.', $runs['ben@farm.test']->outcome);
        $this->assertSame('done', $runs['cora@farm.test']->status);
        $this->assertSame(['cora@farm.test'], array_column(array_column($this->resendCalls(), 'to'), 0));

        // deleting a contact takes it out of every CRM flow at once
        $flow2 = $this->flow($audience, ['trigger' => 'manual'], [
            ['id' => 's2', 'kind' => 'wait', 'data' => ['amount' => 1, 'unit' => 'days']],
            ['id' => 's3', 'kind' => 'end', 'data' => ['outcome' => '']],
        ]);
        CrmFlows::put($flow2, [$c->fresh()], null);
        CrmContacts::delete($c->fresh(), null);
        $this->assertSame('stopped', MailFlowRun::where('flowId', $flow2->id)->value('status'));
    }

    public function test_the_triggers_a_new_contact_a_tag_and_a_group(): void
    {
        $audience = $this->resend('touristguideph');
        $vip = $this->tag('VIP');
        $old = $this->contact(['email' => 'old@inn.test'], ['touristguideph']);
        $live = $this->contact(['email' => 'live@inn.test'], ['touristguideph']);
        CrmContact::whereKey($live->id)->update(['emailStatus' => 'opened']);
        $leadTagged = $this->contact(['email' => 'lead@inn.test'], ['touristguideph'], [Crm::leadTag()->id]);
        $this->travel(1)->minutes();

        $newContact = $this->flow($audience, ['trigger' => 'new_contact']);
        $tagged = $this->flow($audience, ['trigger' => 'tagged', 'tagId' => $vip->id]);
        $liveGroup = $this->flow($audience, ['trigger' => 'newsletter', 'segment' => 'live']);
        $leadGroup = $this->flow($audience, ['trigger' => 'newsletter', 'segment' => 'leads']);
        $this->travel(1)->minutes();

        $fresh = $this->contact(['email' => 'fresh@inn.test'], ['touristguideph']);
        CrmContacts::addTag($old, (int) $vip->id, 'manual', null);
        $elsewhere = $this->contact(['email' => 'other@farm.test'], ['anee'], [$vip->id]); // another company's

        $this->engine();
        $in = fn (MailFlow $f) => MailFlowRun::where('flowId', $f->id)->get()->map(fn ($r) => MailFlowContact::find($r->contactId)->email)->sort()->values()->all();
        $this->assertSame(['fresh@inn.test'], $in($newContact));
        $this->assertSame(['old@inn.test'], $in($tagged));
        $this->assertSame(['live@inn.test'], $in($liveGroup));
        $this->assertSame(['lead@inn.test'], $in($leadGroup));

        // the Start step's count in the editor
        $this->assertSame(1, CrmFlows::preview($audience, ['trigger' => 'newsletter', 'segment' => 'live']));
        $this->assertSame(1, CrmFlows::preview($audience, ['trigger' => 'tagged', 'tagId' => $vip->id]));
        $this->assertSame(4, CrmFlows::preview($audience, ['trigger' => 'manual']));

        // a tag or a group flow without its tag cannot be switched on
        $g = MailFlowGraph::from(['version' => 1, 'steps' => [['id' => 's1', 'kind' => 'start', 'data' => ['trigger' => 'newsletter', 'segment' => 'tag']],
            ['id' => 's2', 'kind' => 'end', 'data' => []]]]);
        $this->assertContains('Pick the tag.', array_column($g->validate(['audience' => $audience])->errors(), 'message'));
    }

    public function test_email_them_sends_one_email_to_the_ticked_people_as_a_flow_of_its_own(): void
    {
        $a = $this->contact(['email' => 'ana@farm.test', 'firstName' => 'Ana'], ['anee']);
        $b = $this->contact(['email' => 'ben@farm.test', 'firstName' => 'Ben'], ['anee']);
        $c = $this->contact(['email' => 'cora@farm.test', 'firstName' => 'Cora'], ['anee']);
        CrmContact::whereKey($c->id)->update(['emailStatus' => 'bounced']);

        // nothing can send anee.io's emails yet
        $this->postJson(route('crm.contacts.email-many'), ['business' => 'anee', 'subject' => 'News', 'body' => 'Hi', 'ids' => [$a->id]])
            ->assertStatus(422);

        $audience = $this->resend('anee');
        $this->postJson(route('crm.contacts.email-many'), ['business' => 'anee', 'subject' => 'News', 'body' => 'Hi {size}', 'ids' => [$a->id]])
            ->assertStatus(422)->assertJsonPath('message', 'These merge fields are not known: {size}. Take them out, or add the field in CRM > Fields & tags.');

        $r = $this->postJson(route('crm.contacts.email-many'), ['business' => 'anee', 'subject' => 'Rice prices this week', 'body' => "Hi {first_name},\n\nHere they are.",
            'all' => 1, 'f' => json_encode(['companies' => ['anee']])])->assertOk();
        $this->assertSame(2, $r->json('data.put'));
        $this->assertStringContainsString('up to 60 a day', $r->json('message'));
        $flow = MailFlow::where('audience', $audience)->firstOrFail();
        $this->assertTrue((bool) $flow->isOn);
        $this->assertSame('Email: Rice prices this week', $flow->name);

        $this->engine();
        $this->assertEqualsCanonicalizing(['ana@farm.test', 'ben@farm.test'], array_column(array_column($this->resendCalls(), 'to'), 0));
        $this->assertStringContainsString('Hi Ana,', collect($this->resendCalls())->firstWhere('to.0', 'ana@farm.test')['html']);
    }

    public function test_an_unsubscribe_from_a_companys_crm_emails_is_kept(): void
    {
        $audience = $this->resend('anee');
        $a = $this->contact(['email' => 'ana@farm.test'], ['anee', 'touristguideph']);
        MailFlowContact::create(['audience' => $audience, 'email' => 'ana@farm.test', 'name' => 'Ana', 'unsubscribedAt' => Carbon::now()->subDay(),
            'delete_status' => 'active']);

        $this->assertStringStartsWith('They unsubscribed from anee.io\'s emails', CrmContacts::whyNot($a, 'anee'));
        $this->assertNull(CrmContacts::whyNot($a, 'touristguideph'));
        $flow = $this->flow($audience, ['trigger' => 'manual']);
        $this->assertSame(0, CrmFlows::put($flow, [$a], null)['put']);
    }
}
