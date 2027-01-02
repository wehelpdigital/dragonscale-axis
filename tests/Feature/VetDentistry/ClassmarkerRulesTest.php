<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Models\VdCmState;
use App\Modules\VetDentistry\Services\Classmarker\CmRules;
use App\Modules\VetDentistry\Services\Classmarker\StateLookup;
use App\Modules\VetDentistry\Services\Classmarker\XlsxWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/** The old Course Report Generator's rules: licenses, professions, the month, the state list and the AI's answers. */
class ClassmarkerRulesTest extends ClassmarkerTestCase
{
    public function test_licenses_are_cleaned_as_the_old_tool_did(): void
    {
        $cases = [
            '12345' => '12345',
            'VM12345' => '12345',          // the letters at the start
            '0012345' => '12345',          // the zeros at the start
            '12345-2' => '12345',          // a "-N" at the end
            'DVM0045-3' => '45',
            '0.5' => '0.5',                // a decimal keeps "0." before it
            '12.034' => '12.034',          // and its own zeros after the point
            '  RVT7788 ' => '7788',
            'LVT 0045' => '45',            // new: the space after the letters goes too
            'VM-12345' => '12345',         // new: the old "-N" rule ate the whole number
            'VM-0012345-2' => '12345',
            'RVT#889' => '889',
            'N/A' => null,                 // "N" goes, "/A" is no license
            'n/a' => null,
            'NA' => null,
            'None' => null,
            '' => null,
            '0' => null,                   // PHP's empty("0")
            '000' => null,
            '-2' => null,
        ];
        foreach ($cases as $raw => $want) {
            $this->assertSame($want, CmRules::cleanLicense((string) $raw), 'license "' . $raw . '"');
        }
        $this->assertNull(CmRules::cleanLicense(null));
        $this->assertFalse(CmRules::oddLicense('12345'));
        $this->assertFalse(CmRules::oddLicense('0.5'));
        $this->assertTrue(CmRules::oddLicense('AB/77'));
    }

    public function test_profession_is_v_for_a_veterinarian_else_vt_and_nothing_without_the_field(): void
    {
        $this->assertSame('V', CmRules::profession('Veterinarian'));
        $this->assertSame('V', CmRules::profession('  small animal VETERINARIAN, DVM '));
        $this->assertSame('VT', CmRules::profession('Licensed Veterinary Technician'));
        $this->assertSame('VT', CmRules::profession('Practice manager'));
        $this->assertSame('VT', CmRules::profession(''));   // the old isset('') was true
        $this->assertNull(CmRules::profession(null));       // isset(null) was not: "PROFESSION = "
    }

    public function test_the_month_is_the_previous_one_counted_in_the_report_time_zone(): void
    {
        // NOW is 2027-01-05 10:00 in Manila, still January 4 in New York
        $this->assertSame('America/New_York', CmRules::timezone());
        $this->assertSame('2026-12', CmRules::previousMonth());
        $this->assertSame(70.0, CmRules::passMark());
        $this->assertSame('DECEMBER 2026', CmRules::sheetName('2026-12'));
        $this->assertSame('NO NEW RESULTS FOR DECEMBER 2026', CmRules::noResultsMessage('2026-12'));
        [$start, $end] = CmRules::window('2026-12');
        $this->assertSame($this->at('2026-12-01 00:00:00'), $start->timestamp);
        $this->assertSame($this->at('2026-12-31 23:59:59'), $end->timestamp);
        // 11:30 PM on Dec 31 in New York is already January 1 in UTC: still December here, and its day
        $this->assertSame('12/31/2026', CmRules::dateFinished($this->at('2026-12-31 23:30')));
        $this->assertSame('1/1/2027', CmRules::dateFinished($this->at('2026-12-31 23:30'), 'UTC'));

        VdCmSetting::put('report.timezone', 'Asia/Manila');
        VdCmSetting::put('report.passMark', '75');
        $this->assertSame('Asia/Manila', CmRules::timezone());
        $this->assertSame(75.0, CmRules::passMark());
        [$start] = CmRules::window('2026-12');
        $this->assertSame(Carbon::parse('2026-12-01 00:00:00', 'Asia/Manila')->timestamp, $start->timestamp);
        VdCmSetting::put('report.timezone', 'Mars/Olympus');
        $this->assertSame('America/New_York', CmRules::timezone());

        $this->assertNull(CmRules::validMonth('2026-13'));
        $this->assertSame('2026-02', CmRules::validMonth('2026-02'));
        $this->assertSame('2026-12', CmRules::monthOr('nonsense'));
    }

    public function test_a_row_has_the_old_eight_columns(): void
    {
        $this->assertSame(['27209', '743363', '', '', '12345', '12/5/2026', 'STATE = TX', 'PROFESSION = V'],
            CmRules::row('27209', '743363', '12345', '12/5/2026', 'tx', 'V'));
        $this->assertSame(['27209', '743363', '', '', '45', '12/5/2026', 'STATE = N/A', 'PROFESSION = '],
            CmRules::row('27209', '743363', '45', '12/5/2026', null, null));
        $this->assertSame(['27209', '743363', '', '', 'NO NEW RESULTS FOR OCTOBER 2026', '', '', ''],
            CmRules::noResultsRow('27209', '743363', '2026-10'));
    }

    public function test_the_state_list_is_read_carefully_and_never_guessed(): void
    {
        $cases = [
            'Texas' => 'TX', 'texas ' => 'TX', 'TX' => 'TX', 'tx' => 'TX', 'N.Y.' => 'NY', 'N.Y' => 'NY',
            'New York (NY)' => 'NY', 'Washington' => 'WA', 'Washington, D.C.' => 'DC', 'Washington DC' => 'DC',
            'West Virginia' => 'WV', 'Virginia Beach, VA' => 'VA', 'Virginia' => 'VA', 'Arkansas' => 'AR', 'Kansas' => 'KS',
            'New Mexico' => 'NM', 'Mexico' => 'MX', 'Austin, TX' => 'TX', 'Toronto ON' => 'ON', 'Ontario, Canada' => 'ON',
            'Texas, USA' => 'TX', 'Kansas City, MO' => 'MO', 'Nova Scotia' => 'NS', 'England' => 'UK', 'Ont.' => 'ON',
            'Indianapolis, IN' => 'IN', 'BC Canada' => 'BC',
            // not in the list: left for the AI, never the first two letters
            'Ontaro' => null, 'Canada' => null, 'Sao Paulo' => null, 'Moved from Texas to Ohio' => null, 'Kansas City, Missouri' => null,
        ];
        foreach ($cases as $written => $want) {
            $this->assertSame($want, StateLookup::fromMap($written), 'state "' . $written . '"');
        }
    }

    public function test_the_ai_is_asked_once_per_spelling_and_the_admin_wins(): void
    {
        $this->withAi();
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response($this->aiAnswer([
            ['written' => 'Ontaro', 'code' => 'ON'],
            ['written' => 'Sao Paulo', 'code' => 'br'],
            ['written' => 'Somewhere far', 'code' => null],
        ]))]);

        $got = StateLookup::resolve(['Ontaro', 'Sao Paulo', 'Somewhere far', 'Texas', 'Ontaro', '']);
        $this->assertNull($got['note']);
        $this->assertSame(['code' => 'ON', 'source' => 'ai'], $got['codes']['ONTARO']);
        $this->assertSame(['code' => 'BR', 'source' => 'ai'], $got['codes']['SAO PAULO']);
        $this->assertSame(['code' => null, 'source' => 'ai'], $got['codes']['SOMEWHERE FAR']);
        $this->assertSame(['code' => 'TX', 'source' => 'map'], $got['codes']['TEXAS']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = json_decode($request->body(), true);
            $user = (string) ($body['messages'][0]['content'] ?? '');

            return str_contains($user, 'Ontaro') && str_contains($user, 'Sao Paulo') && ! str_contains($user, 'Texas');
        });
        $this->assertSame(3, VdCmState::active()->count()); // the list's answers are never stored

        // asked again: every answer is kept, nothing is sent
        $again = StateLookup::resolve(['ontaro', 'Somewhere far']);
        $this->assertSame('ON', $again['codes']['ONTARO']['code']);
        Http::assertSentCount(1);

        // the admin corrects one (and may even overrule the list)
        StateLookup::remember('Somewhere far', 'nv', 'admin', 1);
        StateLookup::remember('Texas', 'OK', 'admin', 1);
        $mine = StateLookup::resolve(['Somewhere far', 'Texas']);
        $this->assertSame(['code' => 'NV', 'source' => 'admin'], $mine['codes']['SOMEWHERE FAR']);
        $this->assertSame(['code' => 'OK', 'source' => 'admin'], $mine['codes']['TEXAS']);
        Http::assertSentCount(1);
    }

    public function test_without_the_ai_a_new_spelling_stays_unknown_and_says_why(): void
    {
        Http::fake();
        $got = StateLookup::resolve(['Ontaro']);
        $this->assertSame(['code' => null, 'source' => 'none'], $got['codes']['ONTARO']);
        $this->assertStringContainsString('not set up', (string) $got['note']);
        Http::assertNothingSent();
        $this->assertSame(0, VdCmState::count());

        // the AI fails: nothing is kept, so it is asked again next time
        $this->withAi();
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response(['error' => ['message' => 'overloaded']], 529)]);
        $failed = StateLookup::resolve(['Ontaro']);
        $this->assertNull($failed['codes']['ONTARO']['code']);
        $this->assertStringContainsString('could not read the states', (string) $failed['note']);
        $this->assertSame(0, VdCmState::count());
    }

    public function test_the_xlsx_sheet_is_inline_strings_with_no_header_and_empty_cells_left_out(): void
    {
        $xml = XlsxWriter::sheetXml([
            ['27209', '743363', '', '', '12345', '12/5/2026', 'STATE = TX', 'PROFESSION = V'],
            ['27209', '743363', '', '', 'A&B <1>', '1/2/2027', 'STATE = N/A', 'PROFESSION = '],
        ], ['E1:H1']);
        $this->assertStringContainsString('<row r="1"><c r="A1" t="inlineStr"><is><t>27209</t></is></c><c r="B1" t="inlineStr"><is><t>743363</t></is></c><c r="E1" t="inlineStr"><is><t>12345</t></is></c>', $xml);
        $this->assertStringNotContainsString('r="C1"', $xml);
        $this->assertStringContainsString('<t>A&amp;B &lt;1&gt;</t>', $xml);
        $this->assertStringContainsString('<c r="H2" t="inlineStr"><is><t xml:space="preserve">PROFESSION = </t></is></c>', $xml);
        $this->assertStringContainsString('<mergeCells count="1"><mergeCell ref="E1:H1"/></mergeCells>', $xml);
        $this->assertSame(['A', 'H', 'Z', 'AA', 'AB'], [XlsxWriter::column(0), XlsxWriter::column(7), XlsxWriter::column(25), XlsxWriter::column(26), XlsxWriter::column(27)]);

        $parts = $this->unzip(XlsxWriter::make('DECEMBER 2026', [['27209']]));
        $this->assertSame(['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'], array_keys($parts));
        $this->assertStringContainsString('<sheet name="DECEMBER 2026" sheetId="1" r:id="rId1"/>', $parts['xl/workbook.xml']);
        foreach ($parts as $name => $xmlPart) {
            $this->assertNotFalse(@simplexml_load_string($xmlPart), $name . ' is well-formed XML');
        }
    }
}
