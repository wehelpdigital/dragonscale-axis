<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Support\SupportWorker;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** The course access checker (the Course Connector plugin and Keap, faked): look up, give access by tag or directly, from a ticket too. */
class SupportAccessTest extends SupportTestCase
{
    /** $state: tags (the Keap contact's), access (the course site's answer), enrolled. */
    private function fake(array &$state): void
    {
        $site = $this->withCourseSite();
        $this->withKeap();
        $state = ['tags' => ['55'], 'access' => false];
        $course = function () use (&$state) {
            return $this->lookupAnswer($state['access']);
        };
        Http::fake([
            self::COURSE . 'user_lookup' => function ($r) use ($site, $course) {
                return WpClient::fakeReply($site, $course())($r);
            },
            self::COURSE . 'sync_tags' => function ($r) use ($site, &$state, $course) {
                $state['access'] = in_array('101', $state['tags'], true);

                return WpClient::fakeReply($site, ['tags' => $state['tags'], 'courses' => $course()['courses']])($r);
            },
            self::COURSE . 'enroll' => function ($r) use ($site, &$state) {
                $state['access'] = true;

                return WpClient::fakeReply($site, ['enrolled' => true, 'already' => false])($r);
            },
            self::COURSE . 'unenroll' => function ($r) use ($site, &$state) {
                $state['access'] = false;

                return WpClient::fakeReply($site, ['removed' => true])($r);
            },
            self::KEAP . 'contacts/321/tags*' => function () use (&$state) {
                return Http::response(['tags' => array_map(fn ($id) => ['tag' => ['id' => $id, 'name' => $id === '101' ? 'Canine Course Buyer' : 'Newsletter'], 'applied_time' => '2026-11-01T00:00:00Z'], $state['tags']), 'next_page_token' => '']);
            },
            self::KEAP . 'contacts/model*' => Http::response(['custom_fields' => []]),
            self::KEAP . 'contacts/321?*' => Http::response($this->keapContact()),
            self::KEAP . 'contacts?*' => Http::response(['contacts' => [$this->keapContact()], 'next_page_token' => '']),
            self::KEAP . 'tags/101/contacts:applyTags' => function () use (&$state) {
                $state['tags'][] = '101';

                return Http::response(['results' => ['321' => 'SUCCESS']]);
            },
            self::KEAP . 'tags?*' => Http::response(['tags' => [['id' => '101', 'name' => 'Canine Course Buyer'], ['id' => '55', 'name' => 'Newsletter']], 'next_page_token' => '']),
        ]);
    }

    private function sent(string $part): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_contains($r->url(), $part))->values();
    }

    public function test_the_checker_shows_each_course_with_the_keap_tags_behind_it(): void
    {
        $state = [];
        $this->fake($state);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('vd-support.access', ['email' => 'rhea@clinic.example.test']))->assertOk()->assertSee('Check their access');
        $r = $this->actingAs($admin)->getJson(route('vd-support.access-lookup', ['email' => 'rhea@clinic.example.test']))->assertOk();
        $this->assertSame('rhea', $r->json('data.course.user.login'));
        $this->assertSame([false, ['101']], [$r->json('data.course.courses.0.access'), $r->json('data.course.courses.0.tags_needed')]);
        $this->assertSame(['321', ['55'], 'Canine Course Buyer'], [$r->json('data.keap.contactId'), $r->json('data.keap.tagIds'), $r->json('data.keap.names.101')]);
        $this->assertSame(['email' => 'rhea@clinic.example.test'], json_decode($this->sent('user_lookup')->first()->body(), true));

        $this->assertSame('Type an email address.', $this->actingAs($admin)->getJson(route('vd-support.access-lookup', ['email' => 'nope']))->assertStatus(422)->json('message'));
    }

    public function test_give_access_applies_the_missing_tag_then_the_course_site_reads_the_tags(): void
    {
        $state = [];
        $this->fake($state);
        $admin = $this->admin();

        $r = $this->actingAs($admin)->postJson(route('vd-support.access-act'), ['action' => 'give_tags', 'email' => 'rhea@clinic.example.test', 'courseId' => 501])->assertOk();
        $this->assertSame('Done: rhea@clinic.example.test can open "Canine Dental Basics" now.', $r->json('message'));
        $this->assertSame(['done', 'done'], array_column($r->json('data.steps'), 'status'));
        $this->assertTrue($r->json('data.course.courses.0.access'));

        $this->assertCount(1, $this->sent('applyTags'));
        $this->assertSame(['contact_ids' => ['321']], $this->sent('tags/101/contacts:applyTags')->first()->data());
        $this->assertCount(1, $this->sent('sync_tags'));
        $this->assertSame(['keap_apply_tag', 'wp_sync_tags'], VdSupportAction::orderBy('id')->pluck('kind')->all());
        $this->assertTrue(VdSupportAction::all()->every(fn ($a) => $a->status === 'done' && $a->approvedBy === $admin->id));

        // they have the tag now: nothing to apply, only the course site reads the tags again
        $this->actingAs($admin)->postJson(route('vd-support.access-act'), ['action' => 'give_tags', 'email' => 'rhea@clinic.example.test', 'courseId' => 501])->assertOk();
        $this->assertCount(1, $this->sent('applyTags'));
        $this->assertCount(2, $this->sent('sync_tags'));

        $this->assertStringContainsString('not on the course site', $this->actingAs($admin)->postJson(route('vd-support.access-act'), ['action' => 'enroll', 'email' => 'rhea@clinic.example.test', 'courseId' => 999])
            ->assertStatus(422)->json('message'));
    }

    public function test_enrol_directly_and_remove_access_from_a_ticket_are_logged_on_it(): void
    {
        $state = [];
        $this->fake($state);
        $admin = $this->admin();
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Course', 'Please give me the course.');
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $t = VdSupportTicket::firstOrFail();

        $this->actingAs($admin)->postJson(route('vd-support.access-act'), ['action' => 'enroll', 'email' => 'rhea@clinic.example.test', 'courseId' => 501, 'ticketId' => $t->id])->assertOk()
            ->assertJsonPath('message', 'Done: rhea@clinic.example.test can open "Canine Dental Basics".');
        $body = json_decode($this->sent('/enroll')->first()->body(), true);
        $this->assertSame(['rhea@clinic.example.test', 501], [$body['email'], $body['course_id']]);
        $this->assertStringContainsString($t->number, $body['note']);

        $this->actingAs($admin)->postJson(route('vd-support.access-act'), ['action' => 'unenroll', 'email' => 'rhea@clinic.example.test', 'courseId' => 501, 'ticketId' => $t->id])->assertOk();
        $this->assertCount(1, $this->sent('/unenroll'));
        $this->assertSame(2, VdSupportAction::where('ticketId', $t->id)->where('status', 'done')->count());
        $this->assertSame(2, VdSupportEvent::where('ticketId', $t->id)->where('kind', 'action_done')->count());

        // the ticket's panels show the course and the Keap contact
        $p = $this->actingAs($admin)->getJson(route('vd-support.ticket-panels', ['id' => $t->id]))->assertOk();
        $this->assertSame('Canine Dental Basics', $p->json('data.course.data.courses.0.title'));
        $this->assertSame('321', $p->json('data.keap.contact.id'), json_encode($p->json('data.keap')));
        $this->assertSame('321', $t->refresh()->keapContactId);
    }

    public function test_without_a_course_site_every_page_says_so_and_links_to_the_wordpress_page(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->get(route('vd-support.access'))->assertOk()->assertSee('No course site is connected yet');
        if (\Illuminate\Support\Facades\Route::has('vd-wordpress.index')) {
            $page->assertSee(route('vd-wordpress.index'), false);
        }
        $r = $this->actingAs($admin)->getJson(route('vd-support.access-lookup', ['email' => 'rhea@clinic.example.test']))->assertStatus(422);
        $this->assertStringContainsString('No course site', $r->json('message'));
        $this->assertArrayHasKey('url', $r->json('data.missing'));

        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Course', 'Hello');
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $t = VdSupportTicket::firstOrFail();
        $p = $this->actingAs($admin)->getJson(route('vd-support.ticket-panels', ['id' => $t->id]))->assertOk();
        $this->assertFalse($p->json('data.course.ready'));
        $this->assertFalse($p->json('data.keap.ready'));
        Http::assertNothingSent();
    }

    public function test_a_course_site_error_says_why(): void
    {
        $site = $this->withCourseSite();
        Http::fake([self::COURSE . '*' => WpClient::fakeReply($site, [], false, 200, ['code' => 'not_found', 'message' => 'No user has that email.'])]);
        $r = $this->actingAs($this->admin())->getJson(route('vd-support.access-lookup', ['email' => 'rhea@clinic.example.test']))->assertStatus(422);
        $this->assertStringContainsString('The course site:', $r->json('message'));
    }
}
