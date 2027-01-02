<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdCmReport;
use App\Modules\VetDentistry\Models\VdCmState;
use App\Modules\VetDentistry\Services\Classmarker\MonthReport;
use Illuminate\Support\Facades\Http;

/** A course's month as the old tool built it, the admin's changes, the pages and the files. */
class ClassmarkerReportTest extends ClassmarkerTestCase
{
    /** December 2026 for Canine: made-up people, one case of each rule. */
    private function december(): array
    {
        return [
            'pat' => $this->keep(['first' => 'Pat', 'last' => 'Doe', 'percentage' => 85, 'time_finished' => $this->at('2026-12-05 15:00'),
                'extra_info' => 'Texas', 'extra_info2' => 'VM-0012345-2', 'extra_info3' => 'Veterinarian']),
            'cy' => $this->keep(['first' => 'Cy', 'last' => 'Toe', 'percentage' => 75, 'time_finished' => $this->at('2026-12-18 09:00'),
                'extra_info' => '', 'extra_info2' => '2233', 'extra_info3' => null]),
            // 11:30 PM on the last day in New York is already January in UTC and in Manila: still December
            'lee' => $this->keep(['first' => 'Lee', 'last' => 'Roe', 'percentage' => 70, 'time_finished' => $this->at('2026-12-31 23:30'),
                'extra_info' => 'Ontaro', 'extra_info2' => 'LVT 0045', 'extra_info3' => 'Veterinary Technician']),
            'sam' => $this->keep(['first' => 'Sam', 'last' => 'Poe', 'percentage' => 69.99, 'time_finished' => $this->at('2026-12-06 10:00')]),
            'kim' => $this->keep(['first' => 'Kim', 'last' => 'Loe', 'percentage' => 90, 'time_finished' => $this->at('2026-12-07 10:00'), 'extra_info2' => 'N/A']),
            // outside the month (by a second), another course
            'ada' => $this->keep(['first' => 'Ada', 'last' => 'Moe', 'percentage' => 95, 'time_finished' => $this->at('2026-11-30 23:59:59'), 'extra_info' => 'Ohio', 'extra_info2' => '9988']),
            'bo' => $this->keep(['first' => 'Bo', 'last' => 'Zoe', 'percentage' => 88, 'time_finished' => $this->at('2027-01-01 00:00:00')]),
            'other' => $this->keep(['first' => 'Oz', 'last' => 'Other', 'test_id' => 111111, 'link_id' => 222222, 'time_finished' => $this->at('2026-12-09 10:00')]),
        ];
    }

    private function fakeAi(): void
    {
        $this->withAi();
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response($this->aiAnswer([['written' => 'Ontaro', 'code' => 'ON']]))]);
    }

    public function test_the_month_is_built_by_the_old_rules(): void
    {
        $people = $this->december();
        $this->fakeAi();
        $report = MonthReport::build($this->course(), '2026-12');

        $this->assertSame(['inMonth' => 5, 'passing' => 4, 'belowPass' => 1, 'noLicense' => 1, 'excluded' => 0, 'added' => 0, 'inReport' => 3, 'flagged' => 1], $report['counts']);
        $this->assertSame([
            ['27209', '743363', '', '', '12345', '12/5/2026', 'STATE = TX', 'PROFESSION = V'],
            ['27209', '743363', '', '', '2233', '12/18/2026', 'STATE = N/A', 'PROFESSION = '],
            ['27209', '743363', '', '', '45', '12/31/2026', 'STATE = ON', 'PROFESSION = VT'],
        ], $report['cells']);
        $this->assertSame('DECEMBER 2026', $report['sheetName']);
        $this->assertFalse($report['noResults']);
        $this->assertSame([], $report['merges']);

        [$pat, $cy, $lee] = $report['rows'];
        $this->assertContains(['info', 'License changed from “VM-0012345-2” to “12345”.'], $pat['flags']);
        $this->assertSame('info', $pat['level']);
        $this->assertSame('danger', $cy['level']);
        $this->assertContains(['danger', 'No state given. The file says STATE = N/A.'], $cy['flags']);
        $this->assertContains(['warning', 'No profession given. The file says “PROFESSION = ” with nothing after it.'], $cy['flags']);
        $this->assertContains(['info', 'State “Ontaro” read by the AI as ON.'], $lee['flags']);
        $this->assertSame(['below', 'license'], array_column($report['left'], 'why'));
        $this->assertSame([$people['sam']['link_result_id'], $people['kim']['link_result_id']], array_column($report['left'], 'id'));
        Http::assertSentCount(1);

        // a higher pass mark
        \App\Modules\VetDentistry\Models\VdCmSetting::put('report.passMark', '80');
        $strict = MonthReport::build($this->course(), '2026-12');
        $this->assertSame(['belowPass' => 3, 'inReport' => 1], array_intersect_key($strict['counts'], ['inReport' => 1, 'belowPass' => 1]));
        Http::assertSentCount(1); // "Ontaro" was kept

        // months in Manila's time: Lee's 11:30 PM New York result is a January one there
        \App\Modules\VetDentistry\Models\VdCmSetting::put('report.passMark', '70');
        \App\Modules\VetDentistry\Models\VdCmSetting::put('report.timezone', 'Asia/Manila');
        $manila = MonthReport::build($this->course(), '2026-12');
        $this->assertNotContains($people['lee']['link_result_id'], array_column($manila['rows'], 'id'));
        $this->assertContains($people['lee']['link_result_id'], array_column(MonthReport::build($this->course(), '2027-01')['rows'], 'id'));
    }

    public function test_a_month_without_anyone_is_the_old_no_results_row(): void
    {
        $this->december();
        $report = MonthReport::build($this->course(), '2026-10');
        $this->assertTrue($report['noResults']);
        $this->assertSame([['27209', '743363', '', '', 'NO NEW RESULTS FOR OCTOBER 2026', '', '', '']], $report['cells']);
        $this->assertSame(['E1:H1'], $report['merges']);
    }

    public function test_the_admin_changes_rows_and_they_are_kept_for_that_month(): void
    {
        $people = $this->december();
        $this->fakeAi();
        $course = $this->course();
        $this->actingAs($this->admin());
        $post = fn (string $route, array $data) => $this->postJson(route($route), $data + ['course' => $course->id, 'month' => '2026-12']);

        // Cy's state typed in; the same license as the rules made is not a change
        $post('vd-classmarker.row-save', ['id' => $people['cy']['link_result_id'], 'license' => '2233', 'state' => 'nv', 'profession' => 'V'])
            ->assertOk()->assertJson(['success' => true]);
        $row = MonthReport::build($course, '2026-12')['rows'][1];
        $this->assertSame(['27209', '743363', '', '', '2233', '12/18/2026', 'STATE = NV', 'PROFESSION = V'], $row['cells']);
        $this->assertSame(['state', 'profession'], $row['edited']);

        // Pat taken out, Kim put in with a license
        $post('vd-classmarker.row-exclude', ['id' => $people['pat']['link_result_id'], 'excluded' => 1])->assertOk();
        $post('vd-classmarker.row-save', ['id' => $people['kim']['link_result_id'], 'add' => 1, 'license' => ''])->assertStatus(422);
        $post('vd-classmarker.row-save', ['id' => $people['kim']['link_result_id'], 'add' => 1, 'license' => '7788'])->assertOk();
        $report = MonthReport::build($course, '2026-12');
        $this->assertSame(['noLicense' => 0, 'excluded' => 1, 'added' => 1, 'inReport' => 3, 'flagged' => 0],
            array_intersect_key($report['counts'], ['excluded' => 1, 'added' => 1, 'inReport' => 1, 'noLicense' => 1, 'flagged' => 1]));
        $this->assertSame(['7788', '2233', '45'], array_column($report['cells'], 4)); // by the time finished

        // Lee's "Ontaro" corrected for everyone
        $post('vd-classmarker.row-save', ['id' => $people['lee']['link_result_id'], 'state' => 'QC', 'rememberState' => 1])
            ->assertOk()->assertJsonFragment(['message' => 'Saved. "Ontaro" is QC for everyone from now on.']);
        $this->assertSame(['QC', 'admin'], [VdCmState::where('writtenKey', 'ONTARO')->value('code'), VdCmState::where('writtenKey', 'ONTARO')->value('source')]);
        $this->assertSame('STATE = QC', MonthReport::build($course, '2026-12')['rows'][3]['cells'][6]);

        // bad input and other months are refused
        $post('vd-classmarker.row-save', ['id' => $people['lee']['link_result_id'], 'state' => 'Quebec'])->assertStatus(422);
        $post('vd-classmarker.row-save', ['id' => $people['lee']['link_result_id'], 'license' => '=HYPERLINK("x")'])->assertStatus(422);
        $this->postJson(route('vd-classmarker.row-save'), ['course' => $course->id, 'month' => '2026-11', 'id' => $people['lee']['link_result_id'], 'license' => '1'])->assertNotFound();

        // undo puts Pat back as the rules make it
        $post('vd-classmarker.row-reset', ['id' => $people['pat']['link_result_id']])->assertOk();
        $this->assertSame(0, MonthReport::build($course, '2026-12')['counts']['excluded']);
        // the changes belong to December only
        $this->assertSame(1, MonthReport::build($course, '2026-11')['counts']['inReport']);
    }

    public function test_the_pages_show_the_courses_the_review_and_the_settings(): void
    {
        $this->december();
        $this->fakeAi();
        $this->get(route('vd-classmarker.index'))->assertRedirect();

        $this->actingAs($this->admin());
        $this->get(route('vd-classmarker.index'))->assertOk()
            ->assertSee('Courses')->assertSee('Canine')->assertSee('Jump Start')->assertSee('December 2026')
            ->assertSee('3 in the file')->assertSee('1 to check')->assertSee('Add your ClassMarker API key');
        $this->get(route('vd-classmarker.index', ['month' => '2026-11']))->assertOk()->assertSee('November 2026');

        $this->get(route('vd-classmarker.report', ['course' => $this->course()->id, 'month' => '2026-12']))->assertOk()
            ->assertSee('Pat Doe')->assertSee('STATE = TX')->assertSee('PROFESSION = VT')->assertSee('12/31/2026')
            ->assertSee('Left out of the file')->assertSee('Kim Loe')->assertSee('Put in with a license')
            ->assertSee('DECEMBER 2026')->assertDontSee('Oz Other')->assertDontSee('Ada Moe');
        $this->get(route('vd-classmarker.report', ['course' => 999999]))->assertRedirect(route('vd-classmarker.index'));
        $this->get(route('vd-classmarker.report', ['course' => $this->course('Pain')->id, 'month' => '2026-12']))->assertOk()
            ->assertSee('Nobody is in this month');

        $this->get(route('vd-classmarker.settings'))->assertOk()->assertSee('API key')->assertSee('America/New_York')->assertSee('Ontaro');
    }

    public function test_the_xlsx_and_csv_are_the_months_rows_with_no_header(): void
    {
        $this->december();
        $this->fakeAi();
        $this->actingAs($this->admin());
        $course = $this->course();

        $res = $this->get(route('vd-classmarker.download', ['course' => $course->id, 'month' => '2026-12', 'format' => 'xlsx']));
        $res->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('filename="Canine_Report_2026-12.xlsx"', (string) $res->headers->get('Content-Disposition'));
        $bytes = $res->getContent();
        $this->assertStringContainsString('<sheet name="DECEMBER 2026"', $this->unzip($bytes)['xl/workbook.xml']);
        $this->assertSame([
            'A1' => '27209', 'B1' => '743363', 'E1' => '12345', 'F1' => '12/5/2026', 'G1' => 'STATE = TX', 'H1' => 'PROFESSION = V',
            'A2' => '27209', 'B2' => '743363', 'E2' => '2233', 'F2' => '12/18/2026', 'G2' => 'STATE = N/A', 'H2' => 'PROFESSION = ',
            'A3' => '27209', 'B3' => '743363', 'E3' => '45', 'F3' => '12/31/2026', 'G3' => 'STATE = ON', 'H3' => 'PROFESSION = VT',
        ], $this->cells($bytes));
        $this->assertStringNotContainsString('<mergeCells', $this->unzip($bytes)['xl/worksheets/sheet1.xml']);
        $file = VdCmReport::where('courseId', $course->id)->where('month', '2026-12')->first();
        $this->assertSame([3, 'xlsx'], [$file->rowCount, $file->downloadFormat]);

        $csv = $this->get(route('vd-classmarker.download', ['course' => $course->id, 'month' => '2026-12', 'format' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('filename="Canine_Report_2026-12.csv"', (string) $csv->headers->get('Content-Disposition'));
        $this->assertSame(
            "27209,743363,,,12345,12/5/2026,\"STATE = TX\",\"PROFESSION = V\"\n"
            . "27209,743363,,,2233,12/18/2026,\"STATE = N/A\",\"PROFESSION = \"\n"
            . "27209,743363,,,45,12/31/2026,\"STATE = ON\",\"PROFESSION = VT\"\n",
            $csv->getContent());

        // a month with nobody: the NO RESULTS row, E1:H1 merged
        $empty = $this->get(route('vd-classmarker.download', ['course' => $course->id, 'month' => '2026-10']))->getContent();
        $this->assertSame(['A1' => '27209', 'B1' => '743363', 'E1' => 'NO NEW RESULTS FOR OCTOBER 2026'], $this->cells($empty));
        $this->assertStringContainsString('<mergeCells count="1"><mergeCell ref="E1:H1"/></mergeCells>', $this->unzip($empty)['xl/worksheets/sheet1.xml']);
        $this->assertStringContainsString('<sheet name="OCTOBER 2026"', $this->unzip($empty)['xl/workbook.xml']);
    }

    public function test_download_all_is_every_switched_on_course_none_skipped(): void
    {
        $this->december();
        $this->fakeAi();
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.course-toggle'), ['id' => $this->course('Tech')->id, 'isOn' => 0])->assertOk();

        $res = $this->get(route('vd-classmarker.download-all', ['month' => '2026-12']));
        $res->assertOk();
        $this->assertSame('application/zip', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('filename="Course_Reports_2026-12.zip"', (string) $res->headers->get('Content-Disposition'));
        $files = $this->unzip($res->getContent());
        $this->assertCount(14, $files);
        $this->assertArrayHasKey('Jump_Start_Report_2026-12.xlsx', $files);
        $this->assertArrayNotHasKey('Tech_Report_2026-12.xlsx', $files);
        $this->assertSame('12345', $this->cells($files['Canine_Report_2026-12.xlsx'])['E1']);
        $this->assertSame(['A1' => '27209', 'B1' => '1011440', 'E1' => 'NO NEW RESULTS FOR DECEMBER 2026'], $this->cells($files['Feline_Report_2026-12.xlsx']));
        $this->assertSame(14, VdCmReport::where('month', '2026-12')->where('downloadFormat', 'zip')->count());
    }
}
