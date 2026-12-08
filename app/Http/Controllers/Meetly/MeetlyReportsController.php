<?php

namespace App\Http\Controllers\Meetly;

use App\Services\Meetly\MeetlySalesReport;
use Illuminate\Http\Request;

/**
 * Meetly > Sales report: paid Meetly checkouts between two dates, by day or
 * month, by item and by method, with every sale listed and a CSV download
 * (MeetlySalesReport; Meetly's /admin/sales shows the same numbers).
 */
class MeetlyReportsController extends MeetlyController
{
    public function __construct(private MeetlySalesReport $report) {}

    public function sales(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Sales report');
        }
        [$from, $to] = MeetlySalesReport::range($request->query('from'), $request->query('to'));

        return view('meetly.sales', ['report' => $this->report->build($from, $to, (string) $request->query('group', 'day'))]);
    }

    public function export(Request $request)
    {
        if (! $this->installed()) {
            return redirect()->route('meetly-reports.sales')->with('error', 'The Meetly tables are not installed yet.');
        }
        [$from, $to] = MeetlySalesReport::range($request->query('from'), $request->query('to'));
        $report = $this->report->build($from, $to, 'day');
        $name = 'meetly-sales-'.$report['from'].'-to-'.$report['to'].'.csv';

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values(MeetlySalesReport::CSV_COLUMNS));
            foreach ($report['lines'] as $line) {
                fputcsv($out, array_map(fn ($key) => MeetlySalesReport::cell($line[$key] ?? ''), array_keys(MeetlySalesReport::CSV_COLUMNS)));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
