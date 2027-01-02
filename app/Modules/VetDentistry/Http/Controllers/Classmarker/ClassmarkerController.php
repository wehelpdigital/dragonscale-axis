<?php

namespace App\Modules\VetDentistry\Http\Controllers\Classmarker;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmReport;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerError;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerFetch;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerStatus;
use App\Modules\VetDentistry\Services\Classmarker\CmRules;
use App\Modules\VetDentistry\Services\Classmarker\GoogleSheets;
use App\Modules\VetDentistry\Services\Classmarker\MonthReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Veterinary Dentistry > ClassMarker: the courses and the month (/vd-classmarker), adding, changing,
 * switching and removing a course, and "Get the results".
 */
class ClassmarkerController extends Controller
{
    public function index(Request $request)
    {
        $tz = CmRules::timezone();
        $month = CmRules::monthOr($request->query('month'), $tz);
        $courses = VdCmCourse::active()->listed()->get();
        $reports = VdCmReport::active()->where('month', $month)->whereIn('courseId', $courses->pluck('id'))->get()->keyBy('courseId');
        // every course's new spellings of a state in one AI call, so the counts below are right
        $aiNote = MonthReport::readStates($courses, $month);
        $rows = [];
        foreach ($courses as $course) {
            $report = MonthReport::build($course, $month, false);
            $rows[] = ['course' => $course, 'counts' => $report['counts'], 'file' => $reports[$course->id] ?? null];
        }
        $fetch = ClassmarkerFetch::state();

        return view('vd::classmarker.index', [
            'month' => $month,
            'monthLabel' => CmRules::monthLabel($month),
            'sheetName' => CmRules::sheetName($month),
            'previousMonth' => CmRules::previousMonth(null, $tz),
            'thisMonth' => Carbon::now($tz)->format('Y-m'),
            'tz' => $tz,
            'passMark' => CmRules::passMark(),
            'rows' => $rows,
            'apiReady' => ClassmarkerApi::ready(),
            'googleReady' => GoogleSheets::ready(),
            'googleEmail' => VdCmSetting::get('google.email'),
            'fetch' => $fetch,
            'coverage' => ClassmarkerFetch::coverage($month),
            'calls' => ClassmarkerApi::callsThisHour(),
            'nextCallAt' => ClassmarkerApi::nextCallAt(),
            'aiNote' => $aiNote,
        ]);
    }

    /** Add (no id) or change a course. */
    public function saveCourse(Request $request)
    {
        $sheet = self::sheetId((string) $request->input('spreadsheetId', ''));
        $request->merge(['spreadsheetId' => $sheet]);
        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'name' => 'required|string|max:120',
            'testId' => 'required|integer|min:1',
            'linkId' => 'required|integer|min:1',
            'providerNumber' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'programNumber' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'spreadsheetId' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9_\-]{10,120}$/'],
            'sortOrder' => 'nullable|integer|min:0|max:100000',
            'isOn' => 'nullable|boolean',
        ], [
            'name.required' => 'Give the course a name.',
            'testId.required' => 'Type the ClassMarker test ID.',
            'testId.integer' => 'The test ID is a number (ClassMarker shows it in the test\'s address).',
            'linkId.required' => 'Type the ClassMarker link ID.',
            'linkId.integer' => 'The link ID is a number.',
            'providerNumber.required' => 'Type the provider number (column A, 27209 for every course so far).',
            'providerNumber.regex' => 'The provider number has letters and numbers only.',
            'programNumber.required' => 'Type the program number (column B).',
            'programNumber.regex' => 'The program number has letters and numbers only.',
            'spreadsheetId.regex' => 'That is not a Google Sheet ID. Paste the sheet\'s address or the part between /d/ and /edit.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        $id = (int) $request->input('id');
        $course = $id ? VdCmCourse::active()->find($id) : null;
        if ($id && ! $course) {
            return response()->json(['success' => false, 'message' => 'That course is not here any more.'], 404);
        }
        $twin = VdCmCourse::active()->where('testId', (int) $request->testId)->where('linkId', (int) $request->linkId)
            ->when($course, fn ($q) => $q->where('id', '!=', $course->id))->first();
        if ($twin) {
            return response()->json(['success' => false, 'message' => '"' . $twin->name . '" already uses this test and link.'], 422);
        }
        $values = [
            'name' => trim($request->name),
            'testId' => (int) $request->testId,
            'linkId' => (int) $request->linkId,
            'providerNumber' => trim($request->providerNumber),
            'programNumber' => trim($request->programNumber),
            'spreadsheetId' => $sheet !== '' ? $sheet : null,
            'sortOrder' => $request->filled('sortOrder') ? (int) $request->sortOrder : ($course->sortOrder ?? ((int) VdCmCourse::active()->max('sortOrder') + 10)),
            'isOn' => $request->has('isOn') ? $request->boolean('isOn') : ($course->isOn ?? true),
            'updatedBy' => Auth::id(),
        ];
        if ($course) {
            $course->update($values);
        } else {
            $course = VdCmCourse::create($values + ['createdBy' => Auth::id(), 'delete_status' => 'active']);
        }
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => $id ? 'Course saved.' : 'Course added.', 'data' => ['id' => $course->id]]);
    }

    public function deleteCourse(Request $request)
    {
        $course = VdCmCourse::active()->find((int) $request->input('id'));
        if (! $course) {
            return response()->json(['success' => false, 'message' => 'That course is not here any more.'], 404);
        }
        $course->update(['delete_status' => 'deleted', 'updatedBy' => Auth::id()]);
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => '"' . $course->name . '" removed. Its results stay kept.']);
    }

    public function toggleCourse(Request $request)
    {
        $course = VdCmCourse::active()->find((int) $request->input('id'));
        if (! $course) {
            return response()->json(['success' => false, 'message' => 'That course is not here any more.'], 404);
        }
        $course->update(['isOn' => $request->boolean('isOn'), 'updatedBy' => Auth::id()]);
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => $course->isOn ? '"' . $course->name . '" is on: it is in "Download all".' : '"' . $course->name . '" is off: it is left out of "Download all".']);
    }

    /** "Get the results": reads ClassMarker now (from the month's start when it is not here yet). */
    public function fetch(Request $request)
    {
        $month = CmRules::validMonth($request->input('month'));
        try {
            $from = $month ? CmRules::window($month)[0]->timestamp : null;
            $r = ClassmarkerFetch::run($from);
        } catch (ClassmarkerError $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => ['reason' => $e->reason, 'retryAt' => $e->retryAt]], $e->reason === 'setup' ? 422 : 502);
        }
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => $r['message'], 'data' => $r]);
    }

    /** A Google Sheets address or its ID -> the ID. */
    public static function sheetId(string $value): string
    {
        $value = trim($value);
        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_\-]+)~', $value, $m)) {
            return $m[1];
        }

        return $value;
    }
}
