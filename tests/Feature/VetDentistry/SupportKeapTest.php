<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Keap\KeapError;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Keap's REST v2 (faked): the paths, the key header, its errors, and the explorer's changes (checked, done once, logged). */
class SupportKeapTest extends SupportTestCase
{
    private const KEY = 'KeapAK-test-0000-secret-key-value';

    /** The made-up Keap account: contact 321 with tag 55; tag 101 can be applied; campaign 7 with sequence 3. */
    private function fakeKeap(array &$state, array $first = []): void
    {
        $state = ['tags' => ['55' => ['Newsletter', '2026-11-01T00:00:00Z']], 'notes' => []];
        $tagsOf = function () use (&$state) {
            return array_map(fn ($id, $t) => ['tag' => ['id' => (string) $id, 'name' => $t[0]], 'applied_time' => $t[1]], array_keys($state['tags']), $state['tags']);
        };
        Http::fake($first + [
            self::KEAP . 'contacts/model*' => Http::response(['custom_fields' => [['id' => '7', 'label' => 'Clinic name', 'field_name' => 'Clinic']]]),
            self::KEAP . 'contacts/321/tags*' => fn () => Http::response(['tags' => $tagsOf(), 'next_page_token' => '']),
            self::KEAP . 'contacts/321/notes*' => function (Request $r) use (&$state) {
                if ($r->method() === 'POST') {
                    $state['notes'][] = $r->data();

                    return Http::response(['id' => '9001'] + $r->data(), 201);
                }

                return Http::response(['notes' => [['id' => '9000', 'title' => 'Called', 'text' => 'Asked about the course.', 'create_time' => '2026-12-01T02:00:00Z']], 'next_page_token' => '']);
            },
            self::KEAP . 'contacts/321?*' => function () use (&$state) {
                return Http::response(['tag_ids' => array_map('strval', array_keys($state['tags']))] + $this->keapContact());
            },
            self::KEAP . 'contacts?*' => Http::response(['contacts' => [$this->keapContact()], 'next_page_token' => '']),
            self::KEAP . 'tags/101/contacts:applyTags' => function () use (&$state) {
                $state['tags']['101'] = ['Canine Course Buyer', '2027-01-05T02:00:00Z'];

                return Http::response(['results' => ['321' => 'SUCCESS']]);
            },
            self::KEAP . 'tags/55/contacts:removeTags' => function () use (&$state) {
                unset($state['tags']['55']);

                return Http::response(null, 204);
            },
            self::KEAP . 'tags?*' => Http::response(['tags' => [['id' => '101', 'name' => 'Canine Course Buyer', 'category' => ['id' => '2', 'name' => 'Courses']], ['id' => '55', 'name' => 'Newsletter']], 'next_page_token' => '']),
            self::KEAP . 'orders?*' => Http::response(['orders' => [['id' => '77', 'title' => 'Canine Dental Basics', 'status' => 'PAID', 'total' => ['amount' => 199, 'currency_code' => 'USD', 'formatted_amount' => '$199.00'],
                'total_paid' => ['formatted_amount' => '$199.00'], 'total_due' => ['formatted_amount' => '$0.00'], 'order_time' => '2027-01-04T01:00:00Z',
                'order_items' => [['name' => 'Canine Dental Basics', 'quantity' => 1, 'price_per_unit' => ['formatted_amount' => '$199.00']]]]], 'next_page_token' => '']),
            self::KEAP . 'subscriptions?*' => Http::response(['subscriptions' => [], 'next_page_token' => '']),
            self::KEAP . 'campaigns/7/sequences/3:addContacts' => Http::response(['add_to_sequence_results' => ['321' => 'SUCCESS']]),
            self::KEAP . 'campaigns/7/sequences?*' => Http::response(['sequences' => [['id' => '3', 'name' => 'Day 1 welcome', 'active_contact_count' => 12]], 'next_page_token' => '']),
            self::KEAP . 'campaigns?*' => Http::response(['campaigns' => [['id' => '7', 'name' => 'New course buyers', 'published_status' => true, 'active_contact_count' => 40]], 'next_page_token' => '']),
        ]);
    }

    private function sent(string $part, ?string $method = null): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_contains(urldecode($r->url()), $part) && (! $method || $r->method() === $method))->values();
    }

    public function test_the_explorer_reads_keap_v2_with_the_key_header_and_never_shows_the_key(): void
    {
        $this->withKeap();
        $state = [];
        $this->fakeKeap($state);
        $admin = $this->admin();

        $page = $this->actingAs($admin)->get(route('vd-support.keap', ['q' => 'rhea@clinic.example.test']))->assertOk()->assertSee('Find a contact');
        $this->secretNeverShown($page->getContent());

        $r = $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'rhea@clinic.example.test']))->assertOk();
        $this->assertSame(['321', 'Rhea Santos', 'rhea@clinic.example.test'], [$r->json('data.items.0.id'), $r->json('data.items.0.name'), $r->json('data.items.0.email')]);
        $find = $this->sent('/crm/rest/v2/contacts?')->first();
        $this->assertStringContainsString('filter=email==rhea@clinic.example.test', urldecode($find->url()));
        $this->assertSame(self::KEY, $find->header('X-Keap-API-Key')[0]);
        $this->assertSame([], $find->header('Authorization'));

        $c = $this->actingAs($admin)->getJson(route('vd-support.keap-contact', ['id' => '321']))->assertOk();
        $this->assertSame('Rhea Santos', $c->json('data.contact.name'));
        $this->assertSame([['id' => '7', 'label' => 'Clinic name', 'value' => 'Manila Vet Clinic']], $c->json('data.contact.custom_fields'));
        $this->assertSame('Newsletter', $c->json('data.contact.tags.0.name'));
        $this->assertSame('$199.00', $c->json('data.orders.0.total'));
        $this->assertSame('Canine Dental Basics', $c->json('data.orders.0.items.0.name'));
        $this->assertSame('Called', $c->json('data.notes.0.title'));
        $this->assertSame([], $c->json('data.subscriptions'));
        $this->assertCount(1, $this->sent('/v2/orders?'));
        $this->assertStringContainsString('filter=contact_id==321', urldecode($this->sent('/v2/orders?')->first()->url()));
        $this->assertTrue($this->sent('/v2/contacts/321?')->isNotEmpty());
        foreach ([$r, $c] as $res) {
            $this->secretNeverShown($res->getContent());
        }

        // the lists
        $tags = $this->actingAs($admin)->getJson(route('vd-support.keap-lists', ['what' => 'tags', 'q' => 'canine']))->assertOk();
        $this->assertSame(['101'], array_column($tags->json('data.items'), 'id'));
        $camp = $this->actingAs($admin)->getJson(route('vd-support.keap-lists', ['what' => 'campaigns']))->assertOk();
        $this->assertSame('Day 1 welcome', $camp->json('data.items.0.sequences.0.name'));

        // read again within a minute: from the cache; "Read again" asks Keap again
        $before = count(Http::recorded());
        $this->actingAs($admin)->getJson(route('vd-support.keap-contact', ['id' => '321']))->assertOk();
        $this->assertCount($before, Http::recorded());
        $this->actingAs($admin)->getJson(route('vd-support.keap-contact', ['id' => '321', 'fresh' => 1]))->assertOk();
        $this->assertGreaterThan($before, count(Http::recorded()));
    }

    public function test_keap_errors_say_why_and_a_rate_limit_waits(): void
    {
        $this->withKeap();
        $admin = $this->admin();

        $answer = Http::response(['message' => 'Invalid key'], 401);
        Http::fake([self::KEAP . '*' => function ($request) use (&$answer) {
            return $answer instanceof \Closure ? $answer($request) : $answer;
        }]);
        $r = $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'rhea@clinic.example.test']))->assertStatus(422);
        $this->assertStringContainsString('did not accept the key (401)', $r->json('message'));
        $this->assertStringContainsString('Invalid key', $r->json('message'));

        $answer = Http::response(['message' => 'Forbidden'], 403);
        $this->assertStringContainsString('403', $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'ben@clinic.example.test']))->json('message'));

        $answer = Http::failedConnection();
        $this->assertStringContainsString('did not answer in time', $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'cora@clinic.example.test']))->json('message'));
        try {
            KeapClient::make()->findByEmail('cora@clinic.example.test');
            $this->fail('no error');
        } catch (KeapError $e) {
            $this->assertTrue($e->unclear());
        }

        $answer = Http::response(['message' => 'Too many'], 429, ['Retry-After' => '45']);
        $r = $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'dan@clinic.example.test']))->assertStatus(429);
        $this->assertStringContainsString('Wait 45 seconds', $r->json('message'));
        $calls = count(Http::recorded());
        $r = $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'eve@clinic.example.test']))->assertStatus(429);
        $this->assertStringContainsString('slow down', $r->json('message'));
        $this->assertCount($calls, Http::recorded(), 'Keap is not asked again while it asked us to wait');

        // no key at all
        \App\Modules\VetDentistry\Models\VdSupportSetting::forget('keap.key');
        $this->assertStringContainsString('Service Account Key', $this->actingAs($admin)->getJson(route('vd-support.keap-search', ['q' => 'rhea@clinic.example.test']))->json('message'));
    }

    public function test_explorer_changes_are_checked_against_keap_done_once_and_logged(): void
    {
        $this->withKeap();
        $state = [];
        $this->fakeKeap($state);
        $admin = $this->admin();
        $act = fn (array $in) => $this->actingAs($admin)->postJson(route('vd-support.keap-act'), $in);

        $act(['action' => 'apply_tag', 'contactId' => '321', 'tagId' => '101'])->assertOk()
            ->assertJsonPath('message', 'Done: Apply the Keap tag "Canine Course Buyer" (101) to Keap contact 321.')
            ->assertJsonPath('data.contact.tags.0.name', 'Canine Course Buyer');
        $post = $this->sent('tags/101/contacts:applyTags', 'POST');
        $this->assertCount(1, $post);
        $this->assertSame(['contact_ids' => ['321']], $post[0]->data());
        $a = VdSupportAction::where('kind', 'keap_apply_tag')->firstOrFail();
        $this->assertSame(['done', 'person', $admin->id, null], [$a->status, $a->proposedBy, $a->approvedBy, $a->ticketId]);
        $this->assertTrue(VdSupportEvent::where('kind', 'action_done')->whereNull('ticketId')->exists());

        // refused before Keap is asked
        $this->assertStringContainsString('already', $act(['action' => 'apply_tag', 'contactId' => '321', 'tagId' => '101'])->assertStatus(422)->json('message'));
        $this->assertStringContainsString('no tag 999', $act(['action' => 'apply_tag', 'contactId' => '321', 'tagId' => '999'])->assertStatus(422)->json('message'));
        $this->assertStringContainsString('not a Keap contact id', $act(['action' => 'apply_tag', 'contactId' => '32x', 'tagId' => '101'])->assertStatus(422)->json('message'));
        $this->assertCount(1, $this->sent('applyTags'));

        $act(['action' => 'remove_tag', 'contactId' => '321', 'tagId' => '55'])->assertOk();
        $this->assertCount(1, $this->sent('tags/55/contacts:removeTags', 'POST'));

        $this->assertStringContainsString('not found', $act(['action' => 'add_sequence', 'contactId' => '321', 'campaignId' => '7', 'sequenceId' => '4'])->assertStatus(422)->json('message'));
        $act(['action' => 'add_sequence', 'contactId' => '321', 'campaignId' => '7', 'sequenceId' => '3'])->assertOk()
            ->assertJsonPath('message', 'Done: Add Keap contact 321 to the sequence "Day 1 welcome" of the campaign "New course buyers".');
        $this->assertSame(['contact_ids' => ['321']], $this->sent('campaigns/7/sequences/3:addContacts', 'POST')[0]->data());

        $act(['action' => 'add_note', 'contactId' => '321', 'title' => 'Support VD-000001', 'text' => 'Gave her the canine course.'])->assertOk();
        $this->assertSame([['title' => 'Support VD-000001', 'text' => "Gave her the canine course.\n\n(DS AXIS, approved by Test Admin)"]], $state['notes']);

        $this->assertSame(4, VdSupportAction::where('status', 'done')->count());
    }

    public function test_a_password_link_is_made_only_for_the_contacts_own_email_and_never_logged(): void
    {
        $this->withKeap();
        $site = $this->withCourseSite();
        $state = [];
        $link = 'https://learn.example.test/wp-login.php?action=rp&key=SECRETKEY123&login=rhea';
        $this->fakeKeap($state, [self::COURSE . 'password_link' => WpClient::fakeReply($site, ['url' => $link, 'expires_hours' => 24])]);
        $admin = $this->admin();

        $this->assertStringContainsString('this contact', $this->actingAs($admin)->postJson(route('vd-support.keap-act'), ['action' => 'password_link', 'contactId' => '321', 'email' => 'someone@else.example.test'])
            ->assertStatus(422)->json('message'));
        $this->assertStringContainsString('own email', $this->actingAs($admin)->postJson(route('vd-support.keap-act'), ['action' => 'password_link', 'email' => 'rhea@clinic.example.test'])
            ->assertStatus(422)->json('message'));
        $this->assertCount(0, $this->sent('password_link'));

        $r = $this->actingAs($admin)->postJson(route('vd-support.keap-act'), ['action' => 'password_link', 'contactId' => '321', 'email' => 'rhea@clinic.example.test'])->assertOk();
        $this->assertSame($link, $r->json('data.url'));
        $this->assertSame(24, $r->json('data.hours'));
        $e = VdSupportEvent::where('kind', 'password_link')->firstOrFail();
        $this->assertStringNotContainsString('SECRETKEY123', $e->message . json_encode($e->data));
    }

    public function test_the_key_is_tested_kept_encrypted_and_only_shown_masked(): void
    {
        $admin = $this->admin();
        Http::fake([self::KEAP . 'tags?*' => Http::response(['tags' => [['id' => '1', 'name' => 'A']], 'next_page_token' => 'x'])]);

        $this->actingAs($admin)->postJson(route('vd-support.settings-test'), ['what' => 'keap', 'keapKey' => 'KeapAK-new-key-9999-abcdefgh'])->assertOk()
            ->assertJsonPath('message', 'Keap answered: the key works. Press Save to keep it.');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v2/tags?page_size=1') && $r->header('X-Keap-API-Key')[0] === 'KeapAK-new-key-9999-abcdefgh');

        $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'keap', 'keapKey' => 'KeapAK-new-key-9999-abcdefgh', 'keapApp' => 'ab123'])->assertOk();
        $raw = $this->settingRaw('keap.key');
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString('KeapAK-new-key-9999', $raw);
        $this->assertSame('KeapAK-new-key-9999-abcdefgh', KeapClient::make() ? \App\Modules\VetDentistry\Models\VdSupportSetting::get('keap.key') : null);
        $this->assertSame('https://ab123.infusionsoft.com/Contact/manageContact.jsp?view=edit&ID=321', KeapClient::contactUrl('321'));

        $page = $this->actingAs($admin)->get(route('vd-support.settings'))->assertOk()->assertSee('Keap');
        $this->assertStringNotContainsString('KeapAK-new-key-9999-abcdefgh', $page->getContent());
        $this->assertStringContainsString('Keap••••••efgh', $page->getContent());

        $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'keap', 'removeKey' => 1])->assertOk();
        $this->assertFalse(KeapClient::configured());
    }
}
