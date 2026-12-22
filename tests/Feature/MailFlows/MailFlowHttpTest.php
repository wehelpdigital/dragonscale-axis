<?php

namespace Tests\Feature\MailFlows;

use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowEvent;
use App\Models\MailFlowRun;
use App\Models\MailFlowSend;
use App\Services\MailFlows\MailFlowEngine;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use App\Support\RgDb;
use Illuminate\Support\Str;

class MailFlowHttpTest extends MailFlowsTestCase
{
    private function eventBody(array $more = []): array
    {
        return array_replace_recursive([
            'uuid' => (string) Str::uuid(),
            'type' => 'account.created',
            'occurred_at' => now()->toIso8601String(),
            'account' => ['id' => 7, 'name' => 'Ben Reyes', 'email' => 'ben@example.test', 'kind' => 'traveler', 'business_enabled' => false, 'signed_up_with' => 'google'],
        ], $more);
    }

    public function test_the_events_api_needs_the_shared_key(): void
    {
        $this->postJson('/api/resort-guru/events', $this->eventBody())->assertStatus(401);
        $this->postJson('/api/resort-guru/events', $this->eventBody(), ['X-RG-Inquiry-Key' => 'wrong'])->assertStatus(401);
        $this->assertSame(0, MailFlowEvent::count());

        $this->postJson('/api/resort-guru/events', ['type' => 'nope'], ['X-RG-Inquiry-Key' => 'test-inquiry-key'])->assertStatus(422);
    }

    public function test_a_sign_up_on_the_site_starts_its_flow_once(): void
    {
        $this->useResend('touristguide');
        $traveler = $this->flow('touristguide', [self::start('traveler_signup'), self::email('e1', 'Welcome', 'Hi {first_name}')]);
        $business = $this->flow('touristguide', [self::start('business_signup'), self::email('e1', 'Your business page', 'Hi')]);
        $headers = ['X-RG-Inquiry-Key' => 'test-inquiry-key'];

        $body = $this->eventBody();
        $this->postJson('/api/resort-guru/events', $body, $headers)->assertOk()->assertJson(['ok' => true]);
        $this->postJson('/api/resort-guru/events', $body, $headers)->assertOk(); // the site sends it again: nothing new
        $this->assertSame(1, MailFlowEvent::count());
        $this->assertSame(1, MailFlowRun::where('flowId', $traveler->id)->count());
        $this->assertSame(0, MailFlowRun::where('flowId', $business->id)->count());
        $this->assertTrue((bool) MailFlowContact::where('email', 'ben@example.test')->firstOrFail()->data['traveler']);

        // a business owner, with their business
        $this->postJson('/api/resort-guru/events', $this->eventBody([
            'type' => 'account.created',
            'account' => ['id' => 8, 'name' => 'Carla Santos', 'email' => 'carla@example.test', 'kind' => 'business', 'business_enabled' => true],
            'business' => ['id' => 3, 'name' => 'Carla\'s Kitchen', 'type' => 'restaurant', 'town' => 'Coron', 'province' => 'Palawan', 'url' => 'https://touristguide.test/b/carlas-kitchen', 'status' => 'draft'],
        ]), $headers)->assertOk();
        $carla = MailFlowContact::where('email', 'carla@example.test')->firstOrFail();
        $this->assertSame(1, MailFlowRun::where('flowId', $business->id)->where('contactId', $carla->id)->count());
        $this->assertSame('Coron', $carla->data['town']);
        $this->assertSame('https://touristguide.test/b/carlas-kitchen', $carla->data['business_link']);
        $this->assertTrue((bool) $carla->data['business_enabled']);
    }

    public function test_a_business_inquiry_from_the_site_starts_the_inquiry_flow(): void
    {
        $this->useResend('touristguide');
        $this->fakeResend();
        $flow = $this->flow('touristguide', [self::start('inquiry'), self::email('e1', 'We got it, {first_name|there}', 'About {business_name} ({business_type}).', ['anyHour' => true])]);
        $uuid = (string) Str::uuid();
        $body = ['uuid' => $uuid, 'business_name' => 'Sea Breeze Inn', 'business_type' => 'vacation_rental', 'town' => 'Baler', 'province' => 'Aurora',
            'contact_name' => 'Dina Lopez', 'email' => 'dina@example.test', 'consent' => true];

        $this->postJson('/api/resort-guru/inquiries', $body, ['X-RG-Inquiry-Key' => 'test-inquiry-key'])->assertOk()->assertJson(['ok' => true]);
        $this->postJson('/api/resort-guru/inquiries', $body, ['X-RG-Inquiry-Key' => 'test-inquiry-key'])->assertOk();
        $this->assertSame(1, RgDb::table('rg_business_inquiries')->count());
        $this->assertSame(1, MailFlowRun::where('flowId', $flow->id)->count());

        (new MailFlowEngine())->run();
        $call = $this->resendCalls()[0];
        $this->assertSame('We got it, Dina', $call['subject']);
        $this->assertStringContainsString('About Sea Breeze Inn (vacation rental or homestay).', $call['html']);
    }

    public function test_opens_clicks_and_unsubscribe_from_an_email(): void
    {
        $this->useResend('touristguide');
        $this->fakeResend();
        $flow = $this->flow('touristguide', [self::start('inquiry'), self::email('e1', 'Hi', 'See https://touristguide.test/guide', ['anyHour' => true]),
            self::wait('w1', 1), self::email('e2', 'Again', 'Hello')]);
        MailFlows::event('touristguide', 'inquiry', 'eva@example.test', 'Eva', ['inquired' => true], 'inquiry-x');
        (new MailFlowEngine())->run();
        $send = MailFlowSend::firstOrFail();
        $t = $send->token;

        $this->get(route('mailflow.open', ['t' => $t]))->assertOk()->assertHeader('Content-Type', 'image/gif');
        $this->assertNotNull($send->fresh()->openedAt);

        $url = 'https://touristguide.test/guide';
        $this->get(route('mailflow.click', ['t' => $t, 'u' => $url, 's' => MailFlowSender::sign($t, $url)]))->assertRedirect($url);
        $this->assertSame(1, $send->fresh()->clicks);
        // a link that was not signed for this email goes nowhere (no open redirect)
        $this->get(route('mailflow.click', ['t' => $t, 'u' => 'https://evil.test', 's' => MailFlowSender::sign($t, $url)]))->assertNotFound();
        $this->get(route('mailflow.click', ['t' => $t, 'u' => 'javascript:alert(1)', 's' => MailFlowSender::sign($t, 'javascript:alert(1)')]))->assertNotFound();

        // the unsubscribe page asks; posting stops the person's runs
        $this->get(route('mailflow.unsubscribe', ['t' => $t]))->assertOk()->assertSee('eva@example.test');
        $this->post(route('mailflow.unsubscribe', ['t' => $t]))->assertOk();
        $contact = MailFlowContact::where('email', 'eva@example.test')->firstOrFail();
        $this->assertNotNull($contact->unsubscribedAt);
        $this->assertSame('stopped', MailFlowRun::firstOrFail()->status);

        // Gmail's one-click unsubscribe (no CSRF token, RFC 8058)
        $this->post(route('mailflow.unsubscribe', ['t' => $t]), ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Unsubscribed');
        $this->get(route('mailflow.open', ['t' => 'not-a-token']))->assertOk();
        $this->assertTrue($flow->exists);
    }

    public function test_guests_cannot_open_the_pages(): void
    {
        foreach (['resort-guru-email-flows', 'resort-guru-email-people', 'games-salpakan-email-flows', 'games-salpakan-email-flows-data'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->post(route('resort-guru-email-flow-create'))->assertRedirect(route('login'));
    }

    public function test_an_admin_makes_edits_and_switches_on_a_flow(): void
    {
        $admin = $this->admin();
        $this->useResend('salpakan');

        foreach (['resort-guru-email', 'games-salpakan-email'] as $p) {
            $this->actingAs($admin)->get(route($p . '-flows'))->assertOk()->assertSee('Email flows');
            $this->actingAs($admin)->get(route($p . '-people'))->assertOk();
            $this->actingAs($admin)->getJson(route($p . '-events'))->assertOk();
        }

        $r = $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-create'), ['template' => 'comeback'])->assertOk()->json();
        $flow = MailFlow::firstOrFail();
        $this->assertSame('salpakan', $flow->audience);
        $this->assertSame('inactive', $flow->trigger);
        $this->assertFalse((bool) $flow->isOn);
        $this->actingAs($admin)->get($r['data']['url'])->assertOk()->assertSee($flow->name);
        $this->actingAs($admin)->getJson(route('games-salpakan-email-flow-get', ['id' => $flow->id]))->assertOk()->assertJsonPath('success', true);

        // the other audience's pages never show it
        $this->actingAs($admin)->get(route('resort-guru-email-flow', ['id' => $flow->id]))->assertNotFound();

        // a broken flow saves but cannot be switched on
        $broken = MailFlowGraph::from(['steps' => [self::start('inactive'), self::wait('w1', 1)]])->toJson();
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-save'), ['id' => $flow->id, 'name' => 'Comeback', 'graph' => $broken])
            ->assertOk()->assertJsonPath('success', true);
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422);

        $good = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'We miss you', 'Come back: {play_link}')]])->toJson();
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-save'), ['id' => $flow->id, 'name' => 'Comeback', 'graph' => $good])->assertOk();
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-switch'), ['id' => $flow->id, 'on' => 1])->assertOk()->assertJsonPath('data.on', true);
        $flow->refresh();
        $this->assertTrue((bool) $flow->isOn);
        $this->assertNotNull($flow->startedAt);

        $this->actingAs($admin)->getJson(route('games-salpakan-email-flows-data'))->assertOk()->assertJsonPath('data.flows.0.on', true);

        // a preview of one email, with the sample person's words filled in
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-preview'), [
            'id' => $flow->id, 'step' => json_encode(self::email('e1', 'Hi {first_name}', 'Body')['data']),
        ])->assertOk()->assertJsonPath('success', true);

        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-copy'), ['id' => $flow->id])->assertOk();
        $this->assertSame(2, MailFlow::active()->count());
        $this->actingAs($admin)->postJson(route('games-salpakan-email-flow-delete'), ['id' => $flow->id])->assertOk();
        $this->assertSame('deleted', $flow->fresh()->delete_status);
    }

    public function test_the_settings_check_what_they_are_given(): void
    {
        $admin = $this->admin();
        $base = ['sender' => 'resend', 'resendFrom' => 'hello@example.test', 'fromName' => 'TouristGuide.ph', 'replyTo' => '', 'postalAddress' => '',
            'about' => '', 'sendFrom' => 8, 'sendUntil' => 20, 'dailyCap' => 100];

        $this->actingAs($admin)->postJson(route('resort-guru-email-settings'), array_merge($base, ['sendUntil' => 6]))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('resort-guru-email-settings'), array_merge($base, ['resendFrom' => 'not an email']))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('resort-guru-email-settings'), $base)->assertOk();
        $s = MailFlows::settings('touristguide');
        $this->assertSame(8, $s['sendFrom']);
        $this->assertSame(100, $s['dailyCap']);
        $this->assertSame('resend', MailFlowSender::sender('touristguide')['type']);
        // the other audience keeps its own
        $this->assertSame(300, MailFlows::settings('salpakan')['dailyCap']);
    }
}
