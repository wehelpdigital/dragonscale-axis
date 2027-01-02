<?php

namespace Tests\Feature\Crm;

use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Models\CrmView;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmQuery;
use Carbon\Carbon;

/**
 * CRM > Contacts (2027-01-02): adding and changing people, custom fields, companies and tags,
 * the filters, ticking many and doing one thing to all of them, saved views, the timeline and
 * the pages themselves.
 */
class CrmContactsTest extends CrmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    private function field(string $label, string $type = 'text', array $more = []): CrmField
    {
        $r = $this->postJson(route('crm.field.save'), array_merge(['label' => $label, 'type' => $type], $more))->assertOk();

        return CrmField::findOrFail($r->json('data.id'));
    }

    private function ids(array $f): array
    {
        return CrmQuery::build(CrmQuery::clean($f))->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    // ==================== one contact ====================

    public function test_a_contact_is_added_by_hand_with_its_fields_companies_and_tags(): void
    {
        $size = $this->field('Number of rooms', 'number');
        $kind = $this->field('Plan', 'select', ['options' => "Free\nGold\nPlatinum"]);
        $vip = $this->tag('VIP');

        $r = $this->postJson(route('crm.contact.save'), [
            'email' => ' Mira.Santos@Example.TEST ', 'firstName' => 'Mira', 'lastName' => 'Santos', 'businessName' => 'Casa Mira',
            'website' => 'casamira.test', 'fields' => json_encode([$size->fieldKey => '1,200', $kind->fieldKey => 'Gold', 'made_up' => 'x']),
            'companies' => ['touristguideph', 'not-ours'], 'tags' => [$vip->id],
        ])->assertOk()->assertJsonPath('success', true);

        $c = CrmContact::findOrFail($r->json('data.id'));
        $this->assertSame('mira.santos@example.test', $c->email);
        $this->assertSame('https://casamira.test', $c->website);
        $this->assertSame([$size->fieldKey => '1200', $kind->fieldKey => 'Gold'], $c->fields);
        $this->assertSame(['touristguideph'], $c->businessKeys());
        $this->assertSame([(int) $vip->id], $c->tagIds());
        $this->assertSame(CrmContact::SOURCE_MANUAL, $c->source);
        $this->assertSame((int) $this->admin()->id, (int) $c->createdBy);
        $this->assertTrue(CrmActivity::where('contactId', $c->id)->where('type', 'created')->exists());

        // the same address again is refused; a wrong field value says which
        $this->postJson(route('crm.contact.save'), ['email' => 'MIRA.SANTOS@example.test'])->assertStatus(422)
            ->assertJsonPath('success', false)->assertJsonPath('data.errors.email', 'mira.santos@example.test is already a contact (Mira Santos).');
        $bad = $this->postJson(route('crm.contact.save'), ['id' => $c->id, 'fields' => [$kind->fieldKey => 'Diamond']])->assertStatus(422);
        $this->assertSame('Plan is one of: Free, Gold, Platinum.', $bad->json('data.errors')['fields.' . $kind->fieldKey] ?? null);
        $this->postJson(route('crm.contact.save'), ['email' => 'not an address'])->assertStatus(422);
        $this->postJson(route('crm.contact.save'), [])->assertStatus(422)
            ->assertJsonPath('message', 'Give at least an email, a name, a business or a phone.');

        // a change: only what was sent, and the timeline says what
        $this->postJson(route('crm.contact.save'), ['id' => $c->id, 'jobTitle' => 'Owner', 'fields' => [$size->fieldKey => '']])->assertOk();
        $c = $c->fresh();
        $this->assertSame('Owner', $c->jobTitle);
        $this->assertSame('Santos', $c->lastName);
        $this->assertSame([$kind->fieldKey => 'Gold'], $c->fields);
        $this->assertStringContainsString('Job title', (string) CrmActivity::where('contactId', $c->id)->where('type', 'field')->value('title'));

        // deleted: gone from the list, and the address can come back as a new one
        $this->postJson(route('crm.contact.delete'), ['id' => $c->id])->assertOk();
        $this->assertSame('deleted', $c->fresh()->delete_status);
        $this->assertSame([], $this->ids([]));
        $this->postJson(route('crm.contact.save'), ['email' => 'mira.santos@example.test', 'firstName' => 'Mira'])->assertOk();
        $this->assertSame('active', $c->fresh()->delete_status); // the same row, back
        $this->assertSame(1, CrmContact::count());
    }

    public function test_notes_and_the_timeline(): void
    {
        $c = $this->contact(['firstName' => 'Nilo']);
        $this->postJson(route('crm.contact.note'), ['id' => $c->id, 'body' => 'Called: wants the Gold plan in March.'])->assertOk();
        $this->postJson(route('crm.contact.note'), ['id' => $c->id, 'body' => '  '])->assertStatus(422);

        $items = $this->getJson(route('crm.contact.timeline', ['id' => $c->id]))->assertOk()->json('data.items');
        $note = collect($items)->firstWhere('type', 'note');
        $this->assertSame('Called: wants the Gold plan in March.', $note['body']);
        $this->assertSame('Test Admin', $note['by']);
        $this->assertTrue($note['canDelete']);
        $this->assertCount(1, $this->getJson(route('crm.contact.timeline', ['id' => $c->id, 'type' => 'note']))->json('data.items'));

        $this->postJson(route('crm.contact.note-delete'), ['noteId' => $note['id']])->assertOk();
        $this->assertCount(0, $this->getJson(route('crm.contact.timeline', ['id' => $c->id, 'type' => 'note']))->json('data.items'));
        // only notes can be deleted
        $created = CrmActivity::where('contactId', $c->id)->where('type', 'created')->firstOrFail();
        $this->postJson(route('crm.contact.note-delete'), ['noteId' => $created->id])->assertStatus(404);
    }

    // ==================== the list ====================

    public function test_the_filters(): void
    {
        $vip = $this->tag('VIP');
        $resort = $this->tag('Resort');
        $size = $this->field('Rooms', 'number');
        $plan = $this->field('Plan');

        $a = $this->contact(['email' => 'ana@alpha.test', 'firstName' => 'Ana', 'businessName' => 'Alpha Inn', 'town' => 'San Juan', 'fields' => [$size->fieldKey => 40, $plan->fieldKey => 'Gold']], ['touristguideph'], [$vip->id, $resort->id]);
        $b = $this->contact(['email' => 'ben@beta.test', 'firstName' => 'Ben', 'businessName' => 'Beta Farm', 'fields' => [$size->fieldKey => 8]], ['anee'], [$resort->id]);
        $c = $this->contact(['email' => 'cora@gamma.test', 'firstName' => 'Cora'], [], []);
        $d = $this->contact(['email' => 'dan@delta.test', 'firstName' => 'Dan'], ['touristguideph', 'anee']);
        CrmContact::whereKey($a->id)->update(['emailStatus' => 'opened', 'source' => 'leadfinder']);
        CrmContact::whereKey($b->id)->update(['emailStatus' => 'replied']);
        CrmContact::whereKey($c->id)->update(['emailStatus' => 'bounced']);
        CrmContact::whereKey($d->id)->update(['doNotEmail' => true, 'created_at' => Carbon::now()->subDays(40)]);

        $this->assertSame([$a->id, $b->id, $c->id, $d->id], $this->ids([]));
        $this->assertSame([$b->id], $this->ids(['q' => 'beta']));
        $this->assertSame([$a->id], $this->ids(['q' => 'ana san juan']));
        $this->assertSame([$a->id, $d->id], $this->ids(['companies' => ['touristguideph']]));
        $this->assertSame([$c->id], $this->ids(['companies' => ['none']]));
        $this->assertSame([$b->id, $c->id, $d->id], $this->ids(['companies' => ['anee', 'none']]));
        $this->assertSame([$a->id, $b->id], $this->ids(['tags' => [$resort->id]]));
        $this->assertSame([$a->id], $this->ids(['tags' => [$resort->id, $vip->id], 'tagMode' => 'all']));
        $this->assertSame([$c->id, $d->id], $this->ids(['tags' => [$resort->id], 'tagMode' => 'none']));
        $this->assertSame([$a->id, $b->id], $this->ids(['statuses' => ['live']]));
        $this->assertSame([$c->id], $this->ids(['statuses' => ['bounced']]));
        $this->assertSame([$a->id], $this->ids(['sources' => ['leadfinder']]));
        $this->assertSame([$a->id, $b->id], $this->ids(['canEmail' => 'yes']));
        $this->assertSame([$c->id, $d->id], $this->ids(['canEmail' => 'no']));
        $this->assertSame([$d->id], $this->ids(['addedTo' => Carbon::now()->subDays(30)->format('Y-m-d')]));
        $this->assertSame([$a->id, $b->id, $c->id], $this->ids(['addedFrom' => Carbon::now()->subDays(1)->format('Y-m-d')]));

        // conditions on the details and the custom fields
        $this->assertSame([$a->id], $this->ids(['conditions' => [['field' => 'fields.' . $size->fieldKey, 'op' => 'gt', 'value' => '10']]]));
        $this->assertSame([$b->id], $this->ids(['conditions' => [['field' => 'fields.' . $size->fieldKey, 'op' => 'lt', 'value' => '10']]]));
        $this->assertSame([$a->id], $this->ids(['conditions' => [['field' => 'fields.' . $plan->fieldKey, 'op' => 'is', 'value' => 'Gold']]]));
        $this->assertSame([$b->id, $c->id, $d->id], $this->ids(['conditions' => [['field' => 'fields.' . $plan->fieldKey, 'op' => 'empty']]]));
        $this->assertSame([$a->id, $b->id], $this->ids(['conditions' => [['field' => 'businessName', 'op' => 'notempty']]]));
        $this->assertSame([$b->id], $this->ids(['conditions' => [['field' => 'businessName', 'op' => 'contains', 'value' => 'farm']]]));
        $this->assertSame([$a->id, $c->id, $d->id], $this->ids(['conditions' => [['field' => 'businessName', 'op' => 'notcontains', 'value' => 'farm']]]));
        // an unknown field or a made-up key is left out, never put in the SQL
        $this->assertCount(4, $this->ids(['conditions' => [['field' => 'password', 'op' => 'is', 'value' => 'x'], ['field' => "fields.x') OR 1=1 --", 'op' => 'is', 'value' => 'x']]]));

        // the page's data: the same filters, a page at a time, why each cannot be emailed
        $r = $this->getJson(route('crm.contacts.data', ['f' => json_encode(['companies' => ['touristguideph']]), 'per' => 25]))->assertOk();
        $this->assertSame(2, $r->json('data.total'));
        $this->assertSame(1, $r->json('data.canEmail'));
        $rows = collect($r->json('data.rows'))->keyBy('id');
        $this->assertNull($rows[$a->id]['cannot']);
        $this->assertTrue($rows[$a->id]['live']);
        $this->assertSame('Do not email', $rows[$d->id]['cannot']);
        $this->assertSame([(int) $vip->id, (int) $resort->id], $rows[$a->id]['tags']);
    }

    public function test_saved_views(): void
    {
        $f = ['companies' => ['anee'], 'statuses' => ['live'], 'q' => 'farm'];
        $r = $this->postJson(route('crm.view.save'), ['name' => 'Farm leads', 'f' => json_encode($f + ['ids' => [1, 2]])])->assertOk();
        $view = CrmView::findOrFail($r->json('data.view.id'));
        $this->assertEquals($f, array_intersect_key((array) $view->filters, $f));
        $this->assertArrayNotHasKey('ids', (array) $view->filters);

        // the same name again changes it
        $this->postJson(route('crm.view.save'), ['name' => 'Farm leads', 'f' => json_encode(['q' => 'rice'])])->assertOk();
        $this->assertSame(1, CrmView::active()->count());
        $this->assertSame(['q' => 'rice'], (array) $view->fresh()->filters);

        $this->postJson(route('crm.view.delete'), ['viewId' => $view->id])->assertOk();
        $this->assertSame(0, CrmView::active()->count());
        $this->postJson(route('crm.view.save'), ['name' => ' '])->assertStatus(422);
    }

    // ==================== many at once ====================

    public function test_bulk_actions_on_the_ticked_ones_and_on_all_that_match(): void
    {
        $plan = $this->field('Plan');
        $one = $this->contact(['email' => 'one@example.test'], ['anee']);
        $two = $this->contact(['email' => 'two@example.test'], ['anee']);
        $three = $this->contact(['email' => 'three@example.test'], ['touristguideph']);
        $bulk = fn (array $in) => $this->postJson(route('crm.contacts.bulk'), $in);

        // a new tag made on the way, on the ticked ones
        $r = $bulk(['action' => 'tag_add', 'newTag' => 'Webinar 2027', 'ids' => [$one->id, $two->id]])->assertOk();
        $this->assertSame(2, $r->json('data.changed'));
        $tag = CrmTag::where('name', 'Webinar 2027')->firstOrFail();
        $this->assertSame((int) $tag->id, $r->json('data.tag.id'));
        $this->assertSame([(int) $tag->id], $one->fresh()->tagIds());
        $this->assertSame([], $three->fresh()->tagIds());

        // all that match the filters (anee's people), the ticks left out
        $r = $bulk(['action' => 'company_add', 'business' => 'meetly', 'all' => 1, 'f' => json_encode(['companies' => ['anee']])])->assertOk();
        $this->assertSame('2 of 2 contacts are now LemonJuice.io\'s.', $r->json('message'));
        $this->assertContains('meetly', $two->fresh()->businessKeys());
        $this->assertNotContains('meetly', $three->fresh()->businessKeys());

        $bulk(['action' => 'company_remove', 'business' => 'anee', 'ids' => [$one->id]])->assertOk();
        $this->assertSame(['meetly'], $one->fresh()->businessKeys());

        $bulk(['action' => 'field_set', 'field' => 'fields.' . $plan->fieldKey, 'value' => 'Gold', 'ids' => [$one->id, $three->id]])->assertOk();
        $this->assertSame('Gold', $three->fresh()->fields[$plan->fieldKey]);
        $bulk(['action' => 'field_set', 'field' => 'jobTitle', 'value' => 'Owner', 'ids' => [$two->id]])->assertOk();
        $this->assertSame('Owner', $two->fresh()->jobTitle);
        $bulk(['action' => 'field_set', 'field' => 'email', 'value' => 'same@example.test', 'all' => 1])->assertStatus(422); // never every address at once

        $bulk(['action' => 'tag_remove', 'tagId' => $tag->id, 'ids' => [$two->id]])->assertOk();
        $this->assertSame([], $two->fresh()->tagIds());

        $bulk(['action' => 'donotemail', 'why' => 'Asked on the phone', 'ids' => [$one->id]])->assertOk();
        $this->assertTrue((bool) $one->fresh()->doNotEmail);
        $this->assertSame('Asked on the phone', $one->fresh()->doNotEmailWhy);
        $bulk(['action' => 'allow', 'ids' => [$one->id]])->assertOk();
        $this->assertFalse((bool) $one->fresh()->doNotEmail);

        $r = $bulk(['action' => 'delete', 'ids' => [$two->id, $three->id]])->assertOk();
        $this->assertSame(2, $r->json('data.changed'));
        $this->assertSame([$one->id], $this->ids([]));

        $bulk(['action' => 'made_up', 'ids' => [$one->id]])->assertStatus(422);
        $bulk(['action' => 'tag_add', 'ids' => [$one->id]])->assertStatus(422)->assertJsonPath('message', 'Pick the tag.');
        $bulk(['action' => 'delete', 'ids' => []])->assertStatus(422)->assertJsonPath('message', 'No contacts are picked.');
    }

    // ==================== fields, tags, settings ====================

    public function test_custom_fields_and_tags_are_set_up(): void
    {
        $a = $this->field('Number of rooms', 'number');
        $this->assertSame('number_of_rooms', $a->fieldKey);
        $b = $this->field('Number of rooms', 'text'); // the same name again gets a key of its own
        $this->assertSame('number_of_rooms_b', $b->fieldKey);
        $c = $this->field('Email'); // a word the emails use already
        $this->assertSame('email_b', $c->fieldKey);
        $this->postJson(route('crm.field.save'), ['label' => 'Plan', 'type' => 'select', 'options' => 'Only one'])->assertStatus(422);
        $this->postJson(route('crm.field.save'), ['label' => 'Plan', 'type' => 'made_up'])->assertStatus(422);

        // renamed: the key stays (emails use it)
        $this->postJson(route('crm.field.save'), ['id' => $a->id, 'label' => 'Rooms', 'type' => 'number'])->assertOk();
        $this->assertSame(['Rooms', 'number_of_rooms'], [$a->fresh()->label, $a->fresh()->fieldKey]);
        $this->assertContains('{number_of_rooms}', array_column(Crm::tokens(), 'token'));

        $this->postJson(route('crm.field.move'), ['order' => [$c->id, $a->id, $b->id]])->assertOk();
        $this->assertSame([$c->id, $a->id, $b->id], Crm::fields()->pluck('id')->map(fn ($v) => (int) $v)->all());

        $this->postJson(route('crm.field.delete'), ['id' => $b->id])->assertOk();
        $this->assertSame(2, Crm::fields()->count());
        $this->assertSame('number_of_rooms_b', $this->field('Number of rooms b')->fieldKey); // its key is free again

        $t = $this->postJson(route('crm.tag.save'), ['name' => 'Hot', 'color' => '#ff0000'])->assertOk()->json('data.tag');
        $this->postJson(route('crm.tag.save'), ['name' => 'Hot'])->assertStatus(422);
        $this->postJson(route('crm.tag.save'), ['id' => $t['id'], 'name' => 'Very hot', 'color' => 'red'])->assertOk();
        $this->assertSame('Very hot', CrmTag::find($t['id'])->name);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', CrmTag::find($t['id'])->color);

        $someone = $this->contact([], [], [$t['id']]);
        $this->postJson(route('crm.tag.delete'), ['id' => $t['id']])->assertOk()->assertJsonPath('message', 'Deleted the tag "Very hot" (taken off 1 contact).');
        $this->assertSame([], $someone->fresh()->tagIds());

        $lead = Crm::leadTag();
        $this->postJson(route('crm.tag.delete'), ['id' => $lead->id])->assertStatus(422);
        $this->assertSame('active', $lead->fresh()->delete_status);
    }

    public function test_the_settings_are_saved(): void
    {
        $this->postJson(route('crm.settings.save'), ['collect' => '1', 'collectReplied' => '1', 'collectOpened' => '1', 'deliveredDays' => 7,
            'noCompanyBusiness' => 'anee', 'tagLead' => '0'])->assertOk();
        $s = Crm::settings();
        $this->assertTrue($s['collect']);
        $this->assertFalse($s['collectDelivered']);
        $this->assertFalse($s['tagLead']);
        $this->assertSame(7, $s['deliveredDays']);
        $this->assertSame('anee', $s['noCompanyBusiness']);

        $this->postJson(route('crm.settings.save'), ['deliveredDays' => 90])->assertStatus(422);
        $this->postJson(route('crm.settings.save'), ['deliveredDays' => 3, 'noCompanyBusiness' => 'not-ours'])->assertOk();
        $this->assertSame('', Crm::settings()['noCompanyBusiness']);
    }

    // ==================== the pages ====================

    public function test_the_pages_open(): void
    {
        $this->mainMailbox();
        $c = $this->contact(['firstName' => 'Rosa', 'businessName' => 'Rosa\'s Cafe'], ['anee'], [Crm::leadTag()->id]);
        $this->field('Plan', 'select', ['options' => "Free\nGold"]);

        $this->get(route('crm'))->assertRedirect(route('crm.contacts'));
        $this->get(route('crm.contacts'))->assertOk()->assertSee('Contacts')->assertSee('anee.io');
        $this->get(route('crm.contacts', ['company' => 'anee', 'status' => 'live']))->assertOk();
        $this->get(route('crm.contact', ['id' => $c->id]))->assertOk()->assertSee('Rosa')->assertSee('Cafe');
        $this->get(route('crm.contact', ['id' => 999]))->assertNotFound();
        $this->get(route('crm.fields'))->assertOk()->assertSee('Plan')->assertSee('Lead');
        $this->get(route('crm.settings'))->assertOk()->assertSee('Lead Finder');
        $this->get(route('crm.flows'))->assertRedirect();
        $first = $this->get(route('crm.flows'))->headers->get('Location');
        $this->get($first)->assertOk()->assertSee('CRM');

        $info = $this->getJson(route('crm.contact.email-info', ['id' => $c->id]))->assertOk();
        $this->assertSame('anee', $info->json('data.mailboxes.0.business')); // theirs first
        $this->assertNotEmpty($info->json('data.tokens'));
        $this->getJson(route('crm.flow-options'))->assertOk()->assertJsonPath('data.installed', true);
    }

    public function test_the_sidebar_shows_the_crm_under_marketing(): void
    {
        $html = $this->get(route('crm.contacts'))->assertOk()->getContent();
        $this->assertStringContainsString(route('crm.contacts'), $html);
        $this->assertStringContainsString('images/ventures/crm.svg', $html);
    }
}
