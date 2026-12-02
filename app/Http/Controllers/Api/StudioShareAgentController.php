<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudioShareSetting;
use App\Models\User;
use App\Services\Studio\StudioProfileShares;
use Illuminate\Http\Request;

/**
 * The "DS AXIS Facebook Sharer" Chrome extension: it asks for its next step
 * (a Page post to share to the admin's own profile) and reports how it went.
 * Every answer: {success, data} or {success: false, error: {code, message}}.
 */
class StudioShareAgentController extends Controller
{
    private function setting(Request $request): StudioShareSetting
    {
        return $request->attributes->get('studioShareSetting');
    }

    public function ping(Request $request)
    {
        $s = $this->setting($request);
        $user = User::find($s->usersId);

        return response()->json(['success' => true, 'data' => [
            'account' => $user ? $user->name : 'your account',
            'enabled' => (bool) $s->enabled,
            'reviewFirst' => (bool) $s->reviewFirst,
            'hours' => $s->dayStart . '–' . $s->dayEnd,
            'dailyMax' => (int) $s->dailyMax,
        ]]);
    }

    public function next(Request $request)
    {
        return response()->json(['success' => true, 'data' => StudioProfileShares::next($this->setting($request))]);
    }

    /** {taskId, ok, error?: {code, message}, result?: {steps: []}} */
    public function report(Request $request)
    {
        $taskId = $request->input('taskId');
        if (! is_scalar($taskId) || ($taskId !== 'test' && ! ctype_digit((string) $taskId))) {
            return response()->json(['success' => false, 'error' => ['code' => 'bad_request', 'message' => 'Which step is this?']], 422);
        }
        $message = StudioProfileShares::report($this->setting($request), $taskId, $request->boolean('ok'),
            (array) $request->input('error', []), (array) $request->input('result', []));
        if ($message === null) {
            return response()->json(['success' => false, 'error' => ['code' => 'not_found', 'message' => 'DS AXIS no longer has this share.']], 404);
        }

        return response()->json(['success' => true, 'data' => ['message' => $message, 'wait' => 60]]);
    }

    /** {state: logged_out|challenge|ok, message} */
    public function state(Request $request)
    {
        $state = (string) $request->input('state');
        if (! in_array($state, ['logged_out', 'challenge', 'ok'], true)) {
            return response()->json(['success' => false, 'error' => ['code' => 'bad_request', 'message' => 'Unknown state.']], 422);
        }
        $this->setting($request)->forceFill(['agentState' => $state, 'agentMessage' => mb_substr((string) $request->input('message'), 0, 255) ?: null])->save();

        return response()->json(['success' => true, 'data' => null]);
    }
}
