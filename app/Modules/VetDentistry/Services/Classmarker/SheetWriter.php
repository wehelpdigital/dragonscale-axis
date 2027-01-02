<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmReport;
use Carbon\Carbon;

/**
 * "Write to the Google Sheet": what the old updateGoogleSpreadsheet did to a course's sheet, in the same
 * steps, with one change of order (the template is copied before the old month tab is deleted, so a
 * failed copy loses nothing):
 *
 * With rows: copy the DEFAULT tab, delete the month's tab if there is one, name the copy "DECEMBER 2026",
 * clear A2:Z1000, write the rows (RAW) from A2, copy DEFAULT's row 1 format onto rows 1 .. n+1, then
 * delete row 1 (the template's own first row), so the rows start at row 1 with no header.
 *
 * Without rows: copy the NO RESULTS tab, delete the month's tab, name the copy, A1 = provider number,
 * B1 = program number, E1 = "NO NEW RESULTS FOR DECEMBER 2026", E1:H1 merged.
 */
final class SheetWriter
{
    public const WITH_ROWS = 'DEFAULT';

    public const WITHOUT_ROWS = 'NO RESULTS';

    /** @return string what was done, for the screen */
    public static function write(array $report, ?int $by = null): string
    {
        $course = $report['course'];
        try {
            $message = self::steps($report);
            VdCmReport::note($course->id, $report['month'], ['sheetAt' => Carbon::now(), 'sheetBy' => $by, 'sheetError' => null]);

            return $message;
        } catch (SheetError $e) {
            VdCmReport::note($course->id, $report['month'], ['sheetError' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }
    }

    private static function steps(array $report): string
    {
        $course = $report['course'];
        $id = trim((string) $course->spreadsheetId);
        if ($id === '') {
            throw new SheetError('This course has no Google Sheet ID. Add it with Edit.', 'setup');
        }
        $gs = GoogleSheets::make();
        $name = $report['sheetName'];
        $tabs = $gs->tabs($id);
        $template = $report['noResults'] ? self::WITHOUT_ROWS : self::WITH_ROWS;
        if (! isset($tabs[$template])) {
            throw new SheetError('The Google Sheet has no tab named "' . $template . '" (the pattern for a month ' . ($report['noResults'] ? 'without' : 'with') . ' results). Add it, or check the sheet ID.', 'no_template');
        }
        if ($template === $name) {
            throw new SheetError('The month tab cannot be the template itself.', 'no_template');
        }

        $copy = $gs->copyTo($id, $tabs[$template], $id);
        $requests = [];
        if (isset($tabs[$name])) {
            $requests[] = ['deleteSheet' => ['sheetId' => $tabs[$name]]];
        }
        $requests[] = ['updateSheetProperties' => ['properties' => ['sheetId' => $copy, 'title' => $name], 'fields' => 'title']];

        if ($report['noResults']) {
            $cell = fn (string $value, int $col, int $to) => ['updateCells' => [
                'rows' => [['values' => [['userEnteredValue' => ['stringValue' => $value]]]]],
                'fields' => 'userEnteredValue',
                'range' => ['sheetId' => $copy, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => $col, 'endColumnIndex' => $to],
            ]];
            $requests[] = $cell((string) $course->providerNumber, 0, 1);
            $requests[] = $cell((string) $course->programNumber, 1, 2);
            $requests[] = $cell(CmRules::noResultsMessage($report['month']), 4, 8);
            $requests[] = ['mergeCells' => ['range' => ['sheetId' => $copy, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 4, 'endColumnIndex' => 8], 'mergeType' => 'MERGE_ALL']];
            $gs->batch($id, $requests);

            return 'The "' . $name . '" tab now says ' . CmRules::noResultsMessage($report['month']) . '.';
        }

        $gs->batch($id, $requests);
        $quoted = "'" . str_replace("'", "''", $name) . "'";
        $gs->clear($id, $quoted . '!A2:Z1000');
        $values = array_values($report['cells']);
        $last = count($values) + 1;
        $gs->update($id, $quoted . '!A2:H' . $last, $values);

        $format = [];
        for ($i = 1; $i <= $last; $i++) {
            $format[] = ['copyPaste' => [
                'source' => ['sheetId' => $tabs[$template], 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => 8],
                'destination' => ['sheetId' => $copy, 'startRowIndex' => $i - 1, 'endRowIndex' => $i, 'startColumnIndex' => 0, 'endColumnIndex' => 8],
                'pasteType' => 'PASTE_FORMAT',
                'pasteOrientation' => 'NORMAL',
            ]];
        }
        $format[] = ['deleteDimension' => ['range' => ['sheetId' => $copy, 'dimension' => 'ROWS', 'startIndex' => 0, 'endIndex' => 1]]];
        $gs->batch($id, $format);

        return count($values) . ' row' . (count($values) === 1 ? '' : 's') . ' written to the "' . $name . '" tab.';
    }
}
