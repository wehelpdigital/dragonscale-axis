<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdCmReport;
use App\Modules\VetDentistry\Models\VdCmSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** "Write to the Google Sheet": the old updateGoogleSpreadsheet's steps, through Google's REST API. */
class ClassmarkerSheetTest extends ClassmarkerTestCase
{
    private const SHEET = '1ABnVpX-3EB74kxlD9l1FyaE_y5VRJAoKgOQevg0QATQ';

    /** @var array<int, array{0: string, 1: string, 2: mixed}> */
    private array $calls = [];

    private function fakeGoogle(array $tabs, int $status = 200): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            'https://sheets.googleapis.com/*' => function (Request $r) use ($tabs, $status) {
                $path = rawurldecode((string) parse_url($r->url(), PHP_URL_PATH));
                $this->calls[] = [$r->method(), Str::after($path, '/v4/spreadsheets/'), json_decode($r->body(), true)];
                if ($status !== 200) {
                    return Http::response(['error' => ['code' => $status, 'message' => 'The caller does not have permission', 'status' => 'PERMISSION_DENIED']], $status);
                }
                if ($r->method() === 'GET') {
                    return Http::response(['sheets' => array_map(fn ($title, $id) => ['properties' => ['sheetId' => $id, 'title' => $title]], array_keys($tabs), $tabs)]);
                }
                if (str_ends_with($path, ':copyTo')) {
                    return Http::response(['sheetId' => 77, 'title' => 'Copy of DEFAULT', 'index' => 3]);
                }

                return Http::response(['spreadsheetId' => self::SHEET]);
            },
        ]);
    }

    private function saveKey(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.google-save'), ['key' => '{"type": "user"}'])->assertStatus(422);
        $this->postJson(route('vd-classmarker.google-save'), ['key' => json_encode($this->serviceAccount())])->assertOk()
            ->assertJson(['data' => ['email' => 'reports@vd-reports-test.iam.gserviceaccount.com']]);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) \Illuminate\Support\Facades\DB::table('vd_cm_settings')->where('settingKey', 'google.sa')->value('settingValue'));
    }

    public function test_a_month_with_rows_is_written_like_the_old_tool(): void
    {
        $this->keep(['first' => 'Pat', 'extra_info2' => '12345', 'time_finished' => $this->at('2026-12-05 15:00')]);
        $this->keep(['first' => 'Lee', 'extra_info2' => '678', 'extra_info' => 'Ohio', 'extra_info3' => 'Tech', 'time_finished' => $this->at('2026-12-06 15:00')]);
        $this->saveKey();
        $this->fakeGoogle(['DEFAULT' => 0, 'NO RESULTS' => 5, 'NOVEMBER 2026' => 8, 'DECEMBER 2026' => 9]);

        $this->postJson(route('vd-classmarker.sheet'), ['course' => $this->course()->id, 'month' => '2026-12'])->assertOk()
            ->assertJson(['success' => true, 'message' => '2 rows written to the "DECEMBER 2026" tab.']);

        $steps = array_map(fn ($c) => $c[0] . ' ' . $c[1], $this->calls);
        $this->assertSame([
            'GET ' . self::SHEET,
            'POST ' . self::SHEET . '/sheets/0:copyTo',
            'POST ' . self::SHEET . ':batchUpdate',
            'POST ' . self::SHEET . "/values/'DECEMBER 2026'!A2:Z1000:clear",
            'PUT ' . self::SHEET . "/values/'DECEMBER 2026'!A2:H3",
            'POST ' . self::SHEET . ':batchUpdate',
        ], $steps);
        $this->assertSame(['destinationSpreadsheetId' => self::SHEET], $this->calls[1][2]);
        $this->assertSame([
            ['deleteSheet' => ['sheetId' => 9]],
            ['updateSheetProperties' => ['properties' => ['sheetId' => 77, 'title' => 'DECEMBER 2026'], 'fields' => 'title']],
        ], $this->calls[2][2]['requests']);
        $this->assertSame([
            ['27209', '743363', '', '', '12345', '12/5/2026', 'STATE = TX', 'PROFESSION = V'],
            ['27209', '743363', '', '', '678', '12/6/2026', 'STATE = OH', 'PROFESSION = VT'],
        ], $this->calls[4][2]['values']);
        $format = $this->calls[5][2]['requests'];
        $this->assertCount(4, $format); // DEFAULT's row 1 format onto rows 1..3, then row 1 deleted
        $this->assertSame(['sheetId' => 0, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => 8], $format[0]['copyPaste']['source']);
        $this->assertSame([0, 1, 2], array_map(fn ($r) => $r['copyPaste']['destination']['startRowIndex'], array_slice($format, 0, 3)));
        $this->assertSame('PASTE_FORMAT', $format[2]['copyPaste']['pasteType']);
        $this->assertSame(['deleteDimension' => ['range' => ['sheetId' => 77, 'dimension' => 'ROWS', 'startIndex' => 0, 'endIndex' => 1]]], $format[3]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'sheets.googleapis.com') && $r->hasHeader('Authorization', 'Bearer ya29.test-token'));
        Http::assertSent(function ($r) {
            if ($r->url() !== 'https://oauth2.googleapis.com/token') {
                return false;
            }
            $claims = json_decode(base64_decode(strtr(explode('.', $r['assertion'])[1], '-_', '+/')), true);

            return $claims['scope'] === 'https://www.googleapis.com/auth/spreadsheets' && $claims['iss'] === 'reports@vd-reports-test.iam.gserviceaccount.com';
        });
        $this->assertNotNull(VdCmReport::where('courseId', $this->course()->id)->where('month', '2026-12')->value('sheetAt'));
    }

    public function test_a_month_without_rows_is_the_no_results_tab(): void
    {
        $this->saveKey();
        $this->fakeGoogle(['DEFAULT' => 0, 'NO RESULTS' => 5]);
        $this->postJson(route('vd-classmarker.sheet'), ['course' => $this->course()->id, 'month' => '2026-10'])->assertOk()
            ->assertJsonFragment(['message' => 'The "OCTOBER 2026" tab now says NO NEW RESULTS FOR OCTOBER 2026.']);
        $this->assertSame(['GET', 'POST', 'POST'], array_column($this->calls, 0));
        $this->assertSame(self::SHEET . '/sheets/5:copyTo', $this->calls[1][1]);
        $requests = $this->calls[2][2]['requests'];
        $this->assertSame(['sheetId' => 77, 'title' => 'OCTOBER 2026'], $requests[0]['updateSheetProperties']['properties']);
        $values = array_map(fn ($r) => $r['updateCells']['rows'][0]['values'][0]['userEnteredValue']['stringValue'] ?? null, array_slice($requests, 1, 3));
        $this->assertSame(['27209', '743363', 'NO NEW RESULTS FOR OCTOBER 2026'], $values);
        $this->assertSame([4, 8], [$requests[3]['updateCells']['range']['startColumnIndex'], $requests[3]['updateCells']['range']['endColumnIndex']]);
        $this->assertSame('MERGE_ALL', $requests[4]['mergeCells']['mergeType']);
    }

    public function test_the_errors_say_what_to_do(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('vd-classmarker.sheet'), ['course' => $this->course()->id, 'month' => '2026-12'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Add a Google service account in ClassMarker > Settings first.']);

        $this->saveKey();
        $this->fakeGoogle(['Sheet1' => 0]);
        $this->postJson(route('vd-classmarker.sheet'), ['course' => $this->course()->id, 'month' => '2026-10'])->assertStatus(502)
            ->assertJson(['data' => ['reason' => 'no_template']]);
        $this->assertCount(1, $this->calls); // nothing was changed
        $this->assertStringContainsString('no tab named "NO RESULTS"', (string) VdCmReport::where('month', '2026-10')->value('sheetError'));
    }

    public function test_a_sheet_not_shared_with_the_service_account_says_so(): void
    {
        $this->saveKey();
        $this->fakeGoogle([], 403);
        $this->postJson(route('vd-classmarker.sheet'), ['course' => $this->course()->id, 'month' => '2026-12'])->assertStatus(502)
            ->assertJsonFragment(['message' => 'The Google Sheet is not shared with reports@vd-reports-test.iam.gserviceaccount.com. Open the sheet, press Share and add that address as an Editor.']);

        $this->get(route('vd-classmarker.settings'))->assertOk()->assertSee('reports@vd-reports-test.iam.gserviceaccount.com');
        $this->postJson(route('vd-classmarker.google-remove'))->assertOk();
        $this->assertNull(VdCmSetting::get('google.sa'));
    }
}
