<?php

namespace Tests\Feature\Dashboard;

use App\Support\CrmOldListMove;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM was removed on 2026-12-17: its pages and public doors are gone, and Joy, George and Herbert
 * go to anee.io's old-list onboarding as waiting people, without the onboarding ever being started.
 */
class CrmRemovedTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anisystem_media.token' => 'test-token', 'anisystem.url' => 'https://anee.test']);
        Schema::create('crm_leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('usersId')->default(1);
            $t->string('firstName', 100);
            $t->string('lastName', 100)->default('');
            $t->string('email')->nullable();
            $t->string('delete_status')->default('active');
            $t->timestamps();
        });
    }

    private function crmLead(string $first, ?string $email, string $last = 'Cruz'): int
    {
        return (int) DB::table('crm_leads')->insertGetId(['firstName' => $first, 'lastName' => $last, 'email' => $email,
            'delete_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_crm_pages_and_public_doors_are_gone(): void
    {
        foreach (['crm-leads', 'crm-business-contacts', 'crm-forms', 'crm-forms-triggers', 'public-form.show', 'api-docs.leads'] as $name) {
            $this->assertFalse(Route::has($name), $name . ' should be gone');
        }
        $this->actingAs($this->admin())->get('/crm-leads')->assertNotFound();
        $this->get('/f/some-form')->assertNotFound();
        $this->get('/api/leads/add?key=x')->assertNotFound();
        $this->get('/api/forms/x/submit')->assertNotFound();
    }

    public function test_joy_george_and_herbert_go_to_the_old_list_without_starting_it(): void
    {
        $joy = $this->crmLead('Joy', 'joy@example.com');
        $george = $this->crmLead(' george ', 'george@example.com', 'Santos');
        $herbert = $this->crmLead('Herbert', 'herbert@example.com');
        $other = $this->crmLead('Maria', 'maria@example.com');
        Http::fake([
            'anee.test/mother-api/newsletter/onboard' => Http::response(['success' => true, 'message' => 'ok', 'data' => ['state' => 'off']]),
            'anee.test/mother-api/newsletter/onboard/import' => Http::response(['success' => true, 'message' => '3 ready for the emails.', 'data' => []]),
        ]);

        $r = CrmOldListMove::run();

        $this->assertSame(3, $r['moved'], $r['message']);
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/onboard/import') && $q->hasHeader('X-Anee-Token', 'test-token')
            && $q['text'] === "joy@example.com, Joy Cruz\ngeorge@example.com, george Santos\nherbert@example.com, Herbert Cruz");
        Http::assertNotSent(fn (Request $q) => str_contains($q->url(), '/onboard/start') || str_contains($q->url(), '/onboard/settings'));
        foreach ([$joy, $george, $herbert] as $id) {
            $this->assertSame('deleted', DB::table('crm_leads')->where('id', $id)->value('delete_status'));
        }
        $this->assertSame('active', DB::table('crm_leads')->where('id', $other)->value('delete_status'));
    }

    public function test_nobody_moves_while_the_onboarding_is_on(): void
    {
        $joy = $this->crmLead('Joy', 'joy@example.com');
        Http::fake(['anee.test/mother-api/newsletter/onboard' => Http::response(['success' => true, 'message' => 'ok', 'data' => ['state' => 'on']])]);

        $r = CrmOldListMove::run();

        $this->assertSame(0, $r['moved']);
        $this->assertStringContainsString('switched on', $r['message']);
        Http::assertNotSent(fn (Request $q) => str_contains($q->url(), '/onboard/import'));
        $this->assertSame('active', DB::table('crm_leads')->where('id', $joy)->value('delete_status'));
    }

    public function test_a_failed_import_or_no_email_keeps_them_in_the_crm(): void
    {
        $joy = $this->crmLead('Joy', 'joy@example.com');
        $herbert = $this->crmLead('Herbert', null);
        Http::fake([
            'anee.test/mother-api/newsletter/onboard' => Http::response(['success' => true, 'message' => 'ok', 'data' => ['state' => 'off']]),
            'anee.test/mother-api/newsletter/onboard/import' => Http::response(['success' => false, 'message' => 'No email addresses found.'], 422),
        ]);

        $r = CrmOldListMove::run();

        $this->assertSame(0, $r['moved']);
        $this->assertSame('active', DB::table('crm_leads')->where('id', $joy)->value('delete_status'));
        $this->assertSame('active', DB::table('crm_leads')->where('id', $herbert)->value('delete_status'));
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/onboard/import') && ! str_contains((string) $q['text'], 'Herbert'));
    }
}
