<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Models\VdCmState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The courses (the old scrapers-config.json), the settings and "Test connection". */
class ClassmarkerCoursesTest extends ClassmarkerTestCase
{
    public function test_the_old_tools_courses_are_here(): void
    {
        $this->assertSame(15, VdCmCourse::active()->count());
        $canine = $this->course('Canine');
        $this->assertSame([522025, 189947, '27209', '743363', '1ABnVpX-3EB74kxlD9l1FyaE_y5VRJAoKgOQevg0QATQ', true],
            [$canine->testId, $canine->linkId, $canine->providerNumber, $canine->programNumber, $canine->spreadsheetId, $canine->isOn]);
        $jump = $this->course('Jump Start');
        $this->assertSame([1939498, 1218372, '916431'], [$jump->testId, $jump->linkId, $jump->programNumber]);
        $this->assertSame('Jump_Start', $jump->fileName());
        $this->assertSame(['Anesthesia', 'Canine', 'Concepts'], VdCmCourse::active()->listed()->limit(3)->pluck('name')->all()); // the old list's order
        $this->assertSame(15, VdCmCourse::where('providerNumber', '27209')->count());

        // running the seed again adds nothing
        (require base_path('app/Modules/VetDentistry/Database/Migrations/2027_01_02_200100_seed_vd_cm_courses.php'))->up();
        $this->assertSame(15, VdCmCourse::count());
    }

    public function test_a_course_is_added_changed_switched_and_removed(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.course-save'), ['name' => '', 'testId' => 'x', 'linkId' => 5, 'providerNumber' => '27209', 'programNumber' => '1'])
            ->assertStatus(422)->assertJson(['success' => false, 'message' => 'Give the course a name.']);
        $this->postJson(route('vd-classmarker.course-save'), ['name' => 'Twin', 'testId' => 522025, 'linkId' => 189947, 'providerNumber' => '27209', 'programNumber' => '1'])
            ->assertStatus(422)->assertJsonFragment(['message' => '"Canine" already uses this test and link.']);

        $made = $this->postJson(route('vd-classmarker.course-save'), [
            'name' => 'Oral Surgery', 'testId' => 3000001, 'linkId' => 4000001, 'providerNumber' => '27209', 'programNumber' => '1200300',
            'spreadsheetId' => 'https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz_0123456789-ab/edit#gid=0', 'isOn' => 1,
        ])->assertOk()->assertJson(['success' => true, 'message' => 'Course added.']);
        $course = VdCmCourse::find($made->json('data.id'));
        $this->assertSame(['1AbCdEfGhIjKlMnOpQrStUvWxYz_0123456789-ab', true, $this->admin()->id], [$course->spreadsheetId, $course->isOn, $course->createdBy]);
        $this->assertGreaterThan(150, $course->sortOrder); // at the end

        $this->postJson(route('vd-classmarker.course-save'), ['id' => $course->id, 'name' => 'Oral Surgery II', 'testId' => 3000001, 'linkId' => 4000001,
            'providerNumber' => '27209', 'programNumber' => '1200301', 'spreadsheetId' => ''])->assertOk()->assertJson(['message' => 'Course saved.']);
        $course->refresh();
        $this->assertSame(['Oral Surgery II', '1200301', null], [$course->name, $course->programNumber, $course->spreadsheetId]);

        $this->postJson(route('vd-classmarker.course-toggle'), ['id' => $course->id, 'isOn' => 0])->assertOk();
        $this->assertFalse($course->fresh()->isOn);
        $this->postJson(route('vd-classmarker.course-delete'), ['id' => $course->id])->assertOk();
        $this->assertSame('deleted', $course->fresh()->delete_status);
        $this->postJson(route('vd-classmarker.course-delete'), ['id' => $course->id])->assertNotFound();
    }

    public function test_the_settings_keep_the_keys_encrypted_and_show_them_masked(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.settings-save'), ['passMark' => 120, 'timezone' => 'America/New_York'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'The pass mark is a number from 0 to 100.']);
        $this->postJson(route('vd-classmarker.settings-save'), ['passMark' => 70, 'timezone' => 'Nowhere/Town'])->assertStatus(422);
        $this->postJson(route('vd-classmarker.settings-save'), [
            'apiKey' => 'cm-live-key-abcdef123456', 'apiSecret' => 'cm-live-secret-zyx987', 'passMark' => 72.5, 'timezone' => 'America/Chicago', 'auto' => 0,
        ])->assertOk();
        $raw = DB::table('vd_cm_settings')->where('settingKey', 'api.secret')->value('settingValue');
        $this->assertNotSame('cm-live-secret-zyx987', $raw);
        $this->assertStringNotContainsString('zyx987', (string) $raw);
        $this->assertSame('cm-live-secret-zyx987', VdCmSetting::get('api.secret'));
        $this->assertSame(['72.5', 'America/Chicago', '0'], [VdCmSetting::get('report.passMark'), VdCmSetting::get('report.timezone'), VdCmSetting::get('fetch.auto')]);

        // an empty box keeps what is saved
        $this->postJson(route('vd-classmarker.settings-save'), ['apiKey' => '', 'apiSecret' => '', 'passMark' => 70, 'timezone' => 'America/New_York', 'auto' => 1])->assertOk();
        $this->assertSame('cm-live-key-abcdef123456', VdCmSetting::get('api.key'));
        $page = $this->get(route('vd-classmarker.settings'))->assertOk();
        $page->assertSee('cm-l••••••••3456')->assertDontSee('cm-live-key-abcdef123456')->assertDontSee('cm-live-secret-zyx987');

        $this->postJson(route('vd-classmarker.settings-forget'))->assertOk();
        $this->assertNull(VdCmSetting::get('api.key'));
    }

    public function test_test_connection_says_which_courses_the_key_can_see(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.settings-test'))->assertStatus(422)->assertJson(['success' => false]);
        $this->keys();
        $links = [];
        foreach (VdCmCourse::active()->where('name', '!=', 'Pain')->get() as $c) {
            $links[] = ['link' => ['link_name' => $c->name . ' link', 'link_id' => $c->linkId, 'link_url_id' => 'abc',
                'assigned_tests' => [['test' => ['test_name' => $c->name, 'test_id' => $c->testId]]]]];
        }
        Http::fake(['https://api.classmarker.com/v1.json*' => Http::response(['status' => 'ok', 'request_path' => 'v1', 'server_timestamp' => 1, 'groups' => [], 'links' => $links])]);
        $this->postJson(route('vd-classmarker.settings-test'))->assertOk()
            ->assertJson(['success' => true, 'data' => ['links' => 14, 'missing' => ['Pain']]])
            ->assertJsonFragment(['message' => 'Connected to ClassMarker. 14 of 15 courses found in the account. Not found: Pain (check their test and link IDs).']);
    }

    public function test_the_states_page_lets_the_admin_correct_and_forget_an_answer(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.state-save'), ['written' => 'Ontaro', 'code' => 'Ontario'])->assertStatus(422);
        $this->postJson(route('vd-classmarker.state-save'), ['written' => 'Ontaro', 'code' => 'on'])->assertOk()
            ->assertJsonFragment(['message' => '"Ontaro" is ON from now on.']);
        $row = VdCmState::where('writtenKey', 'ONTARO')->first();
        $this->assertSame(['ON', 'admin'], [$row->code, $row->source]);
        $this->postJson(route('vd-classmarker.state-delete'), ['id' => $row->id])->assertOk();
        $this->assertSame(0, VdCmState::active()->count());
    }
}
