<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmReport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use ZipArchive;

/**
 * The month's files: one course's .xlsx (the worksheet named like "DECEMBER 2026", no header row, the
 * 8 columns) or .csv (the same rows), and every switched-on course's .xlsx in one .zip (a course with
 * no row gets its "NO NEW RESULTS FOR ..." file, as the old tool made one from its NO RESULTS tab).
 */
final class ReportFiles
{
    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @return array{name: string, bytes: string, mime: string} */
    public static function xlsx(array $report): array
    {
        return [
            'name' => self::fileName($report['course'], $report['month'], 'xlsx'),
            'bytes' => XlsxWriter::make($report['sheetName'], $report['cells'], $report['merges']),
            'mime' => self::XLSX,
        ];
    }

    /** @return array{name: string, bytes: string, mime: string} */
    public static function csv(array $report): array
    {
        $out = fopen('php://temp', 'w+');
        foreach ($report['cells'] as $cells) {
            fputcsv($out, array_map([self::class, 'csvCell'], $cells));
        }
        rewind($out);
        $bytes = (string) stream_get_contents($out);
        fclose($out);

        return ['name' => self::fileName($report['course'], $report['month'], 'csv'), 'bytes' => $bytes, 'mime' => 'text/csv; charset=UTF-8'];
    }

    /**
     * Every course's .xlsx for $month in one .zip.
     *
     * @param  Collection<int, VdCmCourse>  $courses
     * @return array{name: string, bytes: string, mime: string, files: int}
     */
    public static function zip(string $month, Collection $courses, ?int $by = null): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('This server cannot make .zip files (PHP zip is missing).');
        }
        $path = tempnam(sys_get_temp_dir(), 'vdz');
        $zip = new ZipArchive();
        if ($path === false || $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The .zip file could not be made.');
        }
        $names = [];
        MonthReport::readStates($courses, $month);
        foreach ($courses as $course) {
            $report = MonthReport::build($course, $month);
            $file = self::xlsx($report);
            $name = $file['name'];
            if (isset($names[strtolower($name)])) {
                $name = preg_replace('/\.xlsx$/', '_' . $course->id . '.xlsx', $name);
            }
            $names[strtolower($name)] = true;
            $zip->addFromString($name, $file['bytes']);
            self::noteDownload($report, 'zip', $by);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return ['name' => 'Course_Reports_' . $month . '.zip', 'bytes' => $bytes, 'mime' => 'application/zip', 'files' => count($names)];
    }

    /** "Jump_Start_Report_2026-12.xlsx". */
    public static function fileName(VdCmCourse $course, string $month, string $ext): string
    {
        return $course->fileName() . '_Report_' . $month . '.' . $ext;
    }

    public static function noteDownload(array $report, string $format, ?int $by = null): void
    {
        VdCmReport::note($report['course']->id, $report['month'], [
            'rowCount' => $report['noResults'] ? 0 : count($report['cells']),
            'downloadedAt' => Carbon::now(),
            'downloadedBy' => $by,
            'downloadFormat' => $format,
        ]);
    }

    /** A cell a spreadsheet would read as a formula gets a ' in front (only when someone typed one). */
    public static function csvCell($value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+@\t\r]|^-[^0-9]/', $value) ? "'" . $value : $value;
    }
}
