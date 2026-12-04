<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudioShareSetting;
use App\Models\User;
use App\Services\Studio\StudioGroupShares;
use Illuminate\Http\Request;

/**
 * The "DS AXIS Facebook Sharer" Chrome extension: it asks for its next step
 * and reports how it went. One step at a time (StudioGroupShares::next):
 *   {id: 'test' | <profile share id>, type: 'share', ...}   share to the admin's profile
 *   {id: 'gv-<groupId>', type: 'group_verify', url}          is the admin a member of the group?
 *   {id: 'gs-<shareId>', type: 'group_share', url, postUrl, text, dryRun, groupName}
 *   {id: 'gc-<shareId>', type: 'group_check', url, pendingUrl, match, postUrl}
 *   {id: 'pm-g<shareId>' | 'pm-p<profileShareId>', type: 'post_metrics', url, kind: group|profile}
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
        $groups = StudioGroupShares::installed() ? StudioGroupShares::cfg($s) : null;

        return response()->json(['success' => true, 'data' => [
            'account' => $user ? $user->name : 'your account',
            'enabled' => (bool) $s->enabled,
            'reviewFirst' => (bool) $s->reviewFirst,
            'hours' => $s->dayStart . '–' . $s->dayEnd,
            'dailyMax' => (int) $s->dailyMax,
            // 2026-12-04 (optional): Facebook Groups
            'groupsEnabled' => $groups ? $groups['enabled'] : false,
            'groupsDailyMax' => $groups ? $groups['dailyMax'] : 0,
        ]]);
    }

    public function next(Request $request)
    {
        return response()->json(['success' => true, 'data' => StudioGroupShares::next($this->setting($request))]);
    }

    /** {taskId, ok, error?: {code, message}, result?: {...}} */
    public function report(Request $request)
    {
        $taskId = $request->input('taskId');
        if (! StudioGroupShares::validTaskId($taskId)) {
            return response()->json(['success' => false, 'error' => ['code' => 'bad_request', 'message' => 'Which step is this?']], 422);
        }
        $message = StudioGroupShares::report($this->setting($request), $taskId, $request->boolean('ok'),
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
