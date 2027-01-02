<?php

namespace App\Modules\VetDentistry\Http\Controllers\Classmarker;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmReport;
use App\Modules\VetDentistry\Models\VdCmReportRow;
use App\Modules\VetDentistry\Models\VdCmResult;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerFetch;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerStatus;
use App\Modules\VetDentistry\Services\Classmarker\CmRules;
use App\Modules\VetDentistry\Services\Classmarker\GoogleSheets;
use App\Modules\VetDentistry\Services\Classmarker\MonthReport;
use App\Modules\VetDentistry\Services\Classmarker\ReportFiles;
use App\Modules\VetDentistry\Services\Classmarker\SheetError;
use App\Modules\VetDentistry\Services\Classmarker\SheetWriter;
use App\Modules\VetDentistry\Services\Classmarker\StateLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Veterinary Dentistry > ClassMarker > a course's month: the review page (/vd-classmarker-report), the
 * changes to a row, the downloads (.xlsx, .csv, every course's .zip) and "Write to the Google Sheet".
 * Before a report or a download, what is missing of the month is read from ClassMarker first (at most
 * every 10 minutes; ClassmarkerFetch::ensure).
 */
class ClassmarkerReportController extends Controller
{
    public function report(Request $request)
    {
        $course = VdCmCourse::active()->find((int) $request->query('course'));
        if (! $course) {
            return redirect()->route('vd-classmarker.index')->with('error', 'That course is not here any more.');
        }
        $month = CmRules::monthOr($request->query('month'));
        $fetchNote = ClassmarkerFetch::ensure($month);
        $report = MonthReport::build($course, $month);

        return view('vd::classmarker.report', [
            'course' => $course,
            'month' => $month,
            'report' => $report,
            'fetchNote' => $fetchNote,
            'file' => VdCmReport::active()->where('courseId', $course->id)->where('month', $month)->first(),
            'apiReady' => ClassmarkerApi::ready(),
            'googleReady' => GoogleSheets::ready(),
            'googleEmail' => VdCmSetting::get('google.email'),
            'courses' => VdCmCourse::active()->listed()->get(['id', 'name']),
        ]);
    }

    /** A row's license, state or profession typed in (a result with no license: put in with one). */
    public function saveRow(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'course' => 'required|integer',
            'month' => ['required', 'regex:/^(19|20)\d\d-(0[1-9]|1[0-2])$/'],
            'id' => 'required|integer',
            'license' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9.\-\/ ]*$/'],
            'state' => ['nullable', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'profession' => 'nullable|in:V,VT',
            'rememberState' => 'nullable|boolean',
            'add' => 'nullable|boolean',
        ], [
            'license.regex' => 'The license has letters, numbers, dots and dashes only, and starts with a letter or number.',
            'license.max' => 'That license is too long.',
            'state.regex' => 'The state is a 2-letter code, like TX or ON.',
            'profession.in' => 'The profession is V (veterinarian) or VT (anything else).',
            'month.regex' => 'That is not a month.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        [$course, $result, $error] = $this->rowOf($request);
        if ($error) {
            return $error;
        }
        $license = trim((string) $request->input('license', ''));
        $state = strtoupper(trim((string) $request->input('state', '')));
        $profession = (string) $request->input('profession', '');
        if ($request->boolean('add') && $license === '') {
            return response()->json(['success' => false, 'message' => 'Type the license number to put this person in the report.'], 422);
        }
        $written = trim((string) $result->extraInfo);
        $remember = $request->boolean('rememberState') && $written !== '' && $state !== '';
        if ($remember) {
            StateLookup::remember($written, $state, 'admin', Auth::id());
        }
        // what the rules give already is not a change
        if ($license !== '' && $license === (string) CmRules::cleanLicense($result->extraInfo2)) {
            $license = '';
        }
        if (! $remember && $state !== '' && $written !== '' && $state === (string) StateLookup::one($written, false)) {
            $state = '';
        }
        if ($profession !== '' && $profession === (string) CmRules::profession($result->extraInfo3)) {
            $profession = '';
        }
        $row = $this->override($course, $request->month, $result);
        $row->fill([
            'license' => $license !== '' ? $license : null,
            'state' => ($state !== '' && ! $remember) ? $state : null,
            'profession' => $profession !== '' ? $profession : null,
            'added' => $request->boolean('add') || ($row->added && $license !== ''),
            'updatedBy' => Auth::id(),
            'delete_status' => 'active',
        ])->save();
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => $remember
            ? 'Saved. "' . $written . '" is ' . $state . ' for everyone from now on.'
            : 'Saved.']);
    }

    /** Take a row out of the file, or put it back. */
    public function excludeRow(Request $request)
    {
        [$course, $result, $error] = $this->rowOf($request);
        if ($error) {
            return $error;
        }
        $row = $this->override($course, (string) $request->input('month'), $result);
        $row->fill(['excluded' => $request->boolean('excluded'), 'updatedBy' => Auth::id(), 'delete_status' => 'active'])->save();
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => $row->excluded ? 'Taken out of the file.' : 'Put back in the file.']);
    }

    /** Undo every change to a row (it is as the rules make it again). */
    public function resetRow(Request $request)
    {
        [$course, $result, $error] = $this->rowOf($request);
        if ($error) {
            return $error;
        }
        VdCmReportRow::where('courseId', $course->id)->where('month', (string) $request->input('month'))->where('linkResultId', $result->linkResultId)
            ->update(['license' => null, 'state' => null, 'profession' => null, 'excluded' => false, 'added' => false, 'updatedBy' => Auth::id(), 'delete_status' => 'deleted']);
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => 'Your changes to this row are undone.']);
    }

    /** /vd-classmarker-download?course=ID&month=2026-12&format=xlsx|csv */
    public function download(Request $request)
    {
        $course = VdCmCourse::active()->find((int) $request->query('course'));
        if (! $course) {
            return redirect()->route('vd-classmarker.index')->with('error', 'That course is not here any more.');
        }
        $month = CmRules::monthOr($request->query('month'));
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        ClassmarkerFetch::ensure($month);
        $report = MonthReport::build($course, $month);
        $file = $format === 'csv' ? ReportFiles::csv($report) : ReportFiles::xlsx($report);
        ReportFiles::noteDownload($report, $format, Auth::id());

        return $this->send($file);
    }

    /** /vd-classmarker-download-all?month=2026-12: every switched-on course's .xlsx in one .zip. */
    public function downloadAll(Request $request)
    {
        $month = CmRules::monthOr($request->query('month'));
        $courses = VdCmCourse::active()->on()->listed()->get();
        if ($courses->isEmpty()) {
            return redirect()->route('vd-classmarker.index', ['month' => $month])->with('error', 'No course is switched on.');
        }
        ClassmarkerFetch::ensure($month);
        $file = ReportFiles::zip($month, $courses, Auth::id());

        return $this->send($file);
    }

    /** "Write to the Google Sheet" for one course's month. */
    public function sheet(Request $request)
    {
        $course = VdCmCourse::active()->find((int) $request->input('course'));
        if (! $course) {
            return response()->json(['success' => false, 'message' => 'That course is not here any more.'], 404);
        }
        $month = CmRules::validMonth($request->input('month'));
        if (! $month) {
            return response()->json(['success' => false, 'message' => 'Pick a month first.'], 422);
        }
        try {
            $message = SheetWriter::write(MonthReport::build($course, $month), Auth::id());
        } catch (SheetError $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => ['reason' => $e->reason]], in_array($e->reason, ['setup', 'key'], true) ? 422 : 502);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    /** @return array{0: ?VdCmCourse, 1: ?VdCmResult, 2: ?\Illuminate\Http\JsonResponse} */
    private function rowOf(Request $request): array
    {
        $course = VdCmCourse::active()->find((int) $request->input('course'));
        $month = CmRules::validMonth($request->input('month'));
        if (! $course || ! $month) {
            return [null, null, response()->json(['success' => false, 'message' => 'That course or month is not here any more.'], 404)];
        }
        [$start, $end] = CmRules::window($month);
        $result = VdCmResult::active()->ofCourse($course)->where('linkResultId', (int) $request->input('id'))
            ->whereBetween('timeFinished', [$start->timestamp, $end->timestamp])->first();
        if (! $result) {
            return [null, null, response()->json(['success' => false, 'message' => 'That result is not in this course\'s month.'], 404)];
        }

        return [$course, $result, null];
    }

    private function override(VdCmCourse $course, string $month, VdCmResult $result): VdCmReportRow
    {
        $row = VdCmReportRow::firstOrNew(['courseId' => $course->id, 'month' => $month, 'linkResultId' => $result->linkResultId]);
        if ($row->exists && $row->delete_status !== 'active') {
            $row->fill(['license' => null, 'state' => null, 'profession' => null, 'excluded' => false, 'added' => false]);
        }

        return $row;
    }

    private function send(array $file)
    {
        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="' . $file['name'] . '"',
            'Content-Length' => (string) strlen($file['bytes']),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
