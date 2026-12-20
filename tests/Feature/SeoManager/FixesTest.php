<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSite;
use App\Support\RgDb;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Approve changes a page only where DS AXIS keeps it (anee.io's as_site_pages, TouristGuide.ph's
 * rg_* tables), reads it back, logs before / after and can be undone. Everywhere else Approve makes
 * a "do it by hand" task and claims nothing.
 */
class FixesTest extends SeoTestCase
{
    private function issue(SeoSite $site, array $over = []): SeoIssue
    {
        static $n = 0;
        $n++;

        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'fp' . $n, 'code' => 'title_long', 'category' => 'content',
            'severity' => 'low', 'title' => 'Title too long', 'detail' => 'Google cuts it.', 'status' => SeoIssue::OPEN,
            'fixType' => 'manual', 'fixField' => 'title', 'delete_status' => 'active',
        ], $over));
    }

    private function aneePage(string $title = 'Abono sa palay: ang buong gabay para sa mga magsasaka ng palay sa Pilipinas ngayong tag-ulan at tag-araw'): int
    {
        return DB::table('as_site_pages')->insertGetId([
            'section' => 'crops', 'slug' => 'palay', 'title' => 'Palay', 'metaTitle' => $title, 'metaDescription' => null,
            'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_approve_changes_an_anee_page_reads_it_back_logs_it_and_undo_puts_it_back(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io');
        $old = 'Abono sa palay: ang buong gabay para sa mga magsasaka ng palay sa Pilipinas ngayong tag-ulan at tag-araw';
        $rowId = $this->aneePage($old);
        $url = 'https://anee.io/crops/palay';
        $issue = $this->issue($site, ['url' => $url, 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages', 'currentValue' => $old,
            'proposedValue' => 'Abono sa palay: gabay para sa magsasaka', 'proposedBy' => 'ai']);
        $sameField = $this->issue($site, ['url' => $url, 'code' => 'low_ctr', 'subject' => 'abono sa palay', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages']);

        $res = $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $issue->id])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.applied', true);

        $row = DB::table('as_site_pages')->find($rowId);
        $this->assertSame('Abono sa palay: gabay para sa magsasaka', $row->metaTitle);
        $this->assertSame('Test Admin', $row->editedBy);
        $this->assertNotNull($row->editedAt);
        $this->assertSame(SeoIssue::APPLIED, $issue->fresh()->status);
        $this->assertSame(SeoIssue::APPLIED, $sameField->fresh()->status);

        $log = SeoFixLog::find($res->json('data.logId'));
        $this->assertSame($old, $log->before);
        $this->assertSame('Abono sa palay: gabay para sa magsasaka', $log->after);
        $this->assertSame('as_site_pages', $log->target['table']);
        $this->assertSame($rowId, (int) $log->target['id']);

        // the Changes list shows it
        $this->actingAs($admin)->getJson('/seo-fixes-data')->assertOk()->assertJsonPath('data.0.id', $log->id);

        $this->actingAs($admin)->postJson('/seo-fixes-undo', ['id' => $log->id])->assertOk();
        $this->assertSame($old, DB::table('as_site_pages')->where('id', $rowId)->value('metaTitle'));
        $this->assertNotNull($log->fresh()->undoneAt);
        $this->assertSame(SeoIssue::OPEN, $issue->fresh()->status);
        $this->assertSame(SeoIssue::OPEN, $sameField->fresh()->status);

        // a second undo is refused
        $this->actingAs($admin)->postJson('/seo-fixes-undo', ['id' => $log->id])->assertStatus(422);
    }

    public function test_undo_is_refused_when_the_page_was_changed_again_since(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io');
        $rowId = $this->aneePage('Old title');
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/palay', 'code' => 'title_short', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages']);

        $logId = $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $issue->id, 'value' => 'Abono sa palay: kailan at gaano karami'])
            ->assertOk()->json('data.logId');
        $this->assertSame('you', $issue->fresh()->proposedBy);
        DB::table('as_site_pages')->where('id', $rowId)->update(['metaTitle' => 'Someone else wrote this']);

        $this->actingAs($admin)->postJson('/seo-fixes-undo', ['id' => $logId])->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertSame('Someone else wrote this', DB::table('as_site_pages')->where('id', $rowId)->value('metaTitle'));
        $this->assertNull(SeoFixLog::find($logId)->undoneAt);
    }

    public function test_approve_changes_a_touristguide_keyword_page_through_rgdb(): void
    {
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $pageId = RgDb::table('rg_seo_pages')->insertGetId(['slug' => 'batangas-resorts', 'meta_description' => null]);
        $issue = $this->issue($site, ['url' => 'https://touristguide.ph/batangas-resorts/', 'code' => 'desc_missing', 'fixField' => 'description',
            'fixType' => 'auto', 'fixer' => 'touristguideph.rg_seo_pages']);
        $desc = 'Find the best resorts in Batangas for every budget: beach, pool and family stays with prices, photos and how to get there from Manila.';

        $this->actingAs($this->admin())->postJson('/seo-issues-approve', ['id' => $issue->id, 'value' => $desc])
            ->assertOk()->assertJsonPath('data.applied', true);

        $this->assertSame($desc, RgDb::table('rg_seo_pages')->where('id', $pageId)->value('meta_description'));
        $log = SeoFixLog::first();
        $this->assertSame('touristguideph.rg_seo_pages', $log->fixer);
        $this->assertSame('', (string) $log->before);

        // undo puts the empty value back as NULL (the column is nullable)
        $this->actingAs($this->admin())->postJson('/seo-fixes-undo', ['id' => $log->id])->assertOk();
        $this->assertNull(RgDb::table('rg_seo_pages')->where('id', $pageId)->value('meta_description'));
    }

    public function test_on_a_site_ds_axis_cannot_edit_approve_makes_a_task_and_changes_nothing(): void
    {
        $admin = $this->admin();
        $site = $this->site('johntugare', 'https://johntugare.com');
        $issue = $this->issue($site, ['url' => 'https://johntugare.com/about', 'proposedValue' => 'About John Tugare: web developer in the Philippines', 'proposedBy' => 'ai']);

        $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $issue->id])
            ->assertOk()->assertJsonPath('data.applied', false)
            ->assertJsonPath('message', 'DS AXIS cannot change this site\'s pages itself, so it is on the to-do list with the change to make.');

        $issue->refresh();
        $this->assertSame(SeoIssue::MANUAL, $issue->status);
        $this->assertSame('About John Tugare: web developer in the Philippines', $issue->proposedValue);
        $this->assertSame(0, SeoFixLog::count());

        // it is still open, with the change to make; Mark done closes it
        $this->actingAs($admin)->getJson('/seo-issues-data')->assertOk()->assertJsonPath('data.rows.0.id', $issue->id)->assertJsonPath('data.counts.open', 1);
        $this->actingAs($admin)->postJson('/seo-issues-done', ['id' => $issue->id])->assertOk();
        $this->assertSame(SeoIssue::DONE, $issue->fresh()->status);
        $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $issue->id])->assertStatus(422);
    }

    public function test_a_problem_shown_as_by_hand_is_never_written_even_on_an_editable_site(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $rowId = $this->aneePage('Old title');
        // the check saw it as by hand (the page was not found then); the card said so
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/palay', 'code' => 'title_short', 'fixType' => 'manual', 'fixer' => null,
            'proposedValue' => 'Abono sa palay: kailan at gaano karami']);

        $this->actingAs($this->admin())->postJson('/seo-issues-approve', ['id' => $issue->id])
            ->assertOk()->assertJsonPath('data.applied', false);

        $this->assertSame('Old title', DB::table('as_site_pages')->where('id', $rowId)->value('metaTitle'));
        $this->assertSame(SeoIssue::MANUAL, $issue->fresh()->status);
        $this->assertSame(0, SeoFixLog::count());
    }

    public function test_an_auto_fix_whose_page_row_is_gone_becomes_a_task_and_is_never_claimed_as_fixed(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/missing-crop', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages',
            'proposedValue' => 'A new title']);

        $this->actingAs($this->admin())->postJson('/seo-issues-approve', ['id' => $issue->id])
            ->assertOk()->assertJsonPath('data.applied', false);

        $issue->refresh();
        $this->assertSame(SeoIssue::MANUAL, $issue->status);
        $this->assertSame('manual', $issue->fixType);
        $this->assertSame(0, SeoFixLog::count());
    }

    public function test_a_change_that_does_not_stick_is_put_back_and_reported(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $rowId = $this->aneePage('Old title');
        // the database quietly keeps the old value (a trigger here; a read-only replica or a filter in real life)
        DB::unprepared("CREATE TRIGGER keep_title AFTER UPDATE ON as_site_pages WHEN NEW.metaTitle LIKE 'Blocked%'
            BEGIN UPDATE as_site_pages SET metaTitle = OLD.metaTitle WHERE id = NEW.id; END");
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/palay', 'code' => 'title_short', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages']);

        $this->actingAs($this->admin())->postJson('/seo-issues-approve', ['id' => $issue->id, 'value' => 'Blocked new title for palay'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame('Old title', DB::table('as_site_pages')->where('id', $rowId)->value('metaTitle'));
        $this->assertSame(SeoIssue::OPEN, $issue->fresh()->status);
        $this->assertSame(0, SeoFixLog::count());
    }

    public function test_a_value_too_long_for_the_page_is_refused_before_anything_is_written(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $rowId = $this->aneePage('Old title');
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/palay', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages']);

        $this->actingAs($this->admin())->postJson('/seo-issues-approve', ['id' => $issue->id, 'value' => str_repeat('a', 121)])
            ->assertStatus(422);
        $this->assertSame('Old title', DB::table('as_site_pages')->where('id', $rowId)->value('metaTitle'));
    }

    public function test_the_sidebar_number_counts_things_to_do_and_follows_changes(): void
    {
        $admin = $this->admin();
        $site = $this->site('johntugare', 'https://johntugare.com');
        $a = $this->issue($site);
        $other = $this->site('anee', 'https://anee.io', ['usersId' => $this->admin('other@example.test')->id]);
        $this->issue($other);
        $this->assertSame(0, \App\Modules\SeoManager\Support\SeoBadge::count($admin->id), 'not in the plan yet');
        $this->artisan('seo:work');

        $this->assertSame(1, \App\Modules\SeoManager\Support\SeoBadge::count($admin->id));
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $a->id])->assertOk();
        $this->assertSame(0, \App\Modules\SeoManager\Support\SeoBadge::count($admin->id));
        $this->assertSame(0, \App\Modules\SeoManager\Support\SeoBadge::count(null));
    }

    public function test_write_it_with_ai_fills_the_proposed_value(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->aneePage('Palay');
        $issue = $this->issue($site, ['url' => 'https://anee.io/crops/palay', 'code' => 'title_short', 'fixType' => 'auto', 'fixer' => 'anee.as_site_pages']);

        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $issue->id])->assertStatus(422);   // no key yet

        $this->withClaude();
        Http::fake(['api.anthropic.com/*' => Http::response(self::claudeAnswer([
            'proposedValue' => 'Paano magtanim ng palay: gabay mula punla hanggang ani', 'instructions' => 'Change the page title.',
        ]))]);
        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $issue->id])->assertOk();

        $issue->refresh();
        $this->assertSame('Paano magtanim ng palay: gabay mula punla hanggang ani', $issue->proposedValue);
        $this->assertSame('ai', $issue->proposedBy);
        $this->assertSame(SeoIssue::OPEN, $issue->status);   // nothing applied until Approve
        Http::assertSent(fn (Request $r) => $r['output_config']['effort'] === 'low');
    }
}
