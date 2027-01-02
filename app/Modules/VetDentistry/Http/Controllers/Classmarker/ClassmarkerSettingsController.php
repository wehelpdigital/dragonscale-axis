<?php

namespace App\Modules\VetDentistry\Http\Controllers\Classmarker;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Models\VdCmState;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerError;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerFetch;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerStatus;
use App\Modules\VetDentistry\Services\Classmarker\CmRules;
use App\Modules\VetDentistry\Services\Classmarker\GoogleSheets;
use App\Modules\VetDentistry\Services\Classmarker\SheetError;
use App\Modules\VetDentistry\Services\Classmarker\StateLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Veterinary Dentistry > ClassMarker > Settings (/vd-classmarker-settings): the ClassMarker key and secret
 * (kept encrypted, shown masked), "Test connection", the pass mark, the time zone months are counted in,
 * reading by itself, the Google service account, and the states the AI read (to correct one).
 */
class ClassmarkerSettingsController extends Controller
{
    public function index()
    {
        return view('vd::classmarker.settings', [
            'apiKey' => VdCmSetting::masked('api.key'),
            'apiSecret' => VdCmSetting::masked('api.secret'),
            'passMark' => CmRules::passMark(),
            'timezone' => CmRules::timezone(),
            'timezones' => timezone_identifiers_list(),
            'auto' => VdCmSetting::get('fetch.auto', '1') === '1',
            'googleEmail' => VdCmSetting::get('google.email'),
            'googleReady' => GoogleSheets::ready(),
            'states' => VdCmState::active()->orderByRaw('code is not null')->orderBy('written')->get(),
            'fetch' => ClassmarkerFetch::state(),
            'calls' => ClassmarkerApi::callsThisHour(),
            'nextCallAt' => ClassmarkerApi::nextCallAt(),
        ]);
    }

    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'apiKey' => 'nullable|string|max:200',
            'apiSecret' => 'nullable|string|max:200',
            'passMark' => 'required|numeric|min:0|max:100',
            'timezone' => ['required', 'string', 'in:' . implode(',', timezone_identifiers_list())],
            'auto' => 'nullable|boolean',
        ], [
            'passMark.required' => 'Type the pass mark (70 before).',
            'passMark.numeric' => 'The pass mark is a number from 0 to 100.',
            'passMark.min' => 'The pass mark is a number from 0 to 100.',
            'passMark.max' => 'The pass mark is a number from 0 to 100.',
            'timezone.required' => 'Pick the time zone months are counted in.',
            'timezone.in' => 'Pick a time zone from the list.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        $by = Auth::id();
        foreach (['apiKey' => 'api.key', 'apiSecret' => 'api.secret'] as $field => $key) {
            $value = trim((string) $request->input($field, ''));
            if ($value !== '') {
                VdCmSetting::put($key, $value, true, $by);
                VdCmSetting::put('api.signature', null, false, $by); // a new key: find out again how it signs
            }
        }
        VdCmSetting::putMany([
            'report.passMark' => (string) (0 + $request->passMark),
            'report.timezone' => $request->timezone,
            'fetch.auto' => $request->boolean('auto') ? '1' : '0',
        ], $by);
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => 'Settings saved.']);
    }

    public function forgetKeys()
    {
        VdCmSetting::put('api.key', null, true, Auth::id());
        VdCmSetting::put('api.secret', null, true, Auth::id());
        VdCmSetting::put('api.signature', null, false, Auth::id());

        return response()->json(['success' => true, 'message' => 'The ClassMarker key and secret are removed.']);
    }

    /** "Test connection": GET /v1.json, and which courses' test and link the key can see. */
    public function test()
    {
        try {
            $account = ClassmarkerApi::make()->account();
        } catch (ClassmarkerError $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => ['reason' => $e->reason]], $e->reason === 'setup' ? 422 : 502);
        }
        $pairs = [];
        foreach ($account['links'] as $link) {
            foreach ($link['tests'] as $test) {
                $pairs[$link['id'] . ':' . $test['id']] = true;
            }
        }
        $found = $missing = [];
        foreach (VdCmCourse::active()->listed()->get() as $course) {
            if (isset($pairs[$course->linkId . ':' . $course->testId])) {
                $found[] = $course->name;
            } else {
                $missing[] = $course->name;
            }
        }
        $total = count($found) + count($missing);
        $message = 'Connected to ClassMarker. ' . count($found) . ' of ' . $total . ' course' . ($total === 1 ? '' : 's') . ' found in the account.';
        if ($missing) {
            $message .= ' Not found: ' . implode(', ', $missing) . ' (check their test and link IDs).';
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => ['links' => count($account['links']), 'found' => $found, 'missing' => $missing]]);
    }

    /** The Google service account: pasted JSON or the downloaded .json file. */
    public function googleSave(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'key' => 'nullable|string|max:20000',
            'keyFile' => 'nullable|file|max:64',
        ], [
            'key.max' => 'That is too long for a service account key.',
            'keyFile.max' => 'That file is too big for a service account key.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        $json = $request->hasFile('keyFile') ? (string) file_get_contents($request->file('keyFile')->getRealPath()) : (string) $request->input('key', '');
        if (trim($json) === '') {
            return response()->json(['success' => false, 'message' => 'Paste the service account JSON, or pick its file.'], 422);
        }
        try {
            $key = GoogleSheets::parseKey($json);
        } catch (SheetError $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        VdCmSetting::put('google.sa', json_encode($key), true, Auth::id());
        VdCmSetting::put('google.email', $key['client_email'], false, Auth::id());

        return response()->json(['success' => true, 'message' => 'Saved. Share each course\'s Google Sheet with ' . $key['client_email'] . ' as an Editor.', 'data' => ['email' => $key['client_email']]]);
    }

    public function googleRemove()
    {
        VdCmSetting::put('google.sa', null, true, Auth::id());
        VdCmSetting::put('google.email', null, false, Auth::id());

        return response()->json(['success' => true, 'message' => 'The Google service account is removed.']);
    }

    /** Set (or correct) the code of one spelling; used for everyone who wrote it. */
    public function stateSave(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'written' => 'required|string|max:191',
            'code' => ['nullable', 'string', 'regex:/^[A-Za-z]{2}$/'],
        ], [
            'written.required' => 'Which spelling is this for?',
            'code.regex' => 'The code is 2 letters, like TX or ON. Leave it empty if nobody knows.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        $row = StateLookup::remember($request->written, $request->input('code'), 'admin', Auth::id());
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => '"' . $row->written . '" is ' . ($row->code ?: 'not known (STATE = N/A)') . ' from now on.']);
    }

    /** Forget one answer: the AI is asked again the next time someone wrote it. */
    public function stateDelete(Request $request)
    {
        $row = VdCmState::active()->find((int) $request->input('id'));
        if (! $row) {
            return response()->json(['success' => false, 'message' => 'That answer is not here any more.'], 404);
        }
        $row->update(['delete_status' => 'deleted', 'updatedBy' => Auth::id()]);
        ClassmarkerStatus::forget();

        return response()->json(['success' => true, 'message' => '"' . $row->written . '" is forgotten. It is read again next time.']);
    }
}
