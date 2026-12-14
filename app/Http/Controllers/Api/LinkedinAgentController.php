<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LinkedinAgentToken;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinPlanner;
use App\Services\Linkedin\LinkedinResults;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What the Chrome extension calls (routes/api.php, /api/linkedin/v1, behind
 * LinkedinAgentToken):
 *
 *   GET  ping     the key works; who it belongs to and what is switched on
 *   POST next     the next step to do, or how long to wait
 *   POST report   how a step went: {taskId, ok, result, error: {code, message}}
 *   POST state    LinkedIn's state in Chrome: {state: ok|logged_out|challenge, message}
 *   POST seen     what the extension saw of a comment the admin posted by hand: {seen: {path, status, body, copied, ...}}
 *
 * Answers {success, data} or {success: false, error: {code, message}}.
 */
class LinkedinAgentController extends Controller
{
    public function ping(Request $request)
    {
        $s = $this->setting($request);

        return response()->json(['success' => true, 'data' => [
            'account' => optional(\App\Models\User::find($s->usersId))->name,
            'linkedinName' => $s->myName() ?: null,
            // "Outreach" in the extension's popup: a people flow is on (campaigns live in Flows since 2026-12-15)
            'outreachEnabled' => \App\Services\Linkedin\Flows\LinkedinFlows::peopleOn((int) $s->usersId),
            'commentsEnabled' => (bool) $s->commentsEnabled,
            'activeHours' => $s->activeFrom . '–' . $s->activeTo,
            'serverTime' => LinkedinSetting::now()->toIso8601String(),
        ]]);
    }

    public function next(Request $request)
    {
        $s = $this->setting($request);

        // One planner at a time per admin, so two quick calls never hand out two steps.
        $lock = Cache::lock('linkedin-planner-' . $s->usersId, 20);
        if (! $lock->get()) {
            return response()->json(['success' => true, 'data' => ['task' => null, 'wait' => 30, 'message' => 'Busy, ask again shortly.']]);
        }
        try {
            $answer = (new LinkedinPlanner())->next($s->fresh());
        } finally {
            $lock->release();
        }

        return response()->json(['success' => true, 'data' => $answer]);
    }

    public function report(Request $request)
    {
        $s = $this->setting($request);
        $taskId = (int) $request->input('taskId');
        $task = LinkedinAgentTask::active()->forUser($s->usersId)->find($taskId);
        if (! $task) {
            return LinkedinAgentToken::error('unknown_task', 'There is no such step.', 404);
        }
        $result = $request->input('result');
        $error = $request->input('error');

        $answer = (new LinkedinResults())->apply($s->fresh(), $task, (bool) $request->boolean('ok'),
            is_array($result) ? $result : [], is_array($error) ? $error : null);

        return response()->json(['success' => true, 'data' => $answer]);
    }

    public function state(Request $request)
    {
        $s = $this->setting($request);
        $state = (string) $request->input('state');
        if (! in_array($state, ['ok', 'logged_out', 'challenge'], true)) {
            return LinkedinAgentToken::error('bad_state', 'Unknown state.', 422);
        }
        $s->forceFill([
            'agentState' => $state,
            'agentMessage' => $state === 'ok' ? null : mb_substr((string) $request->input('message', LinkedinSetting::AGENT_STATES[$state]), 0, 250),
        ])->save();

        return response()->json(['success' => true, 'data' => ['state' => $state]]);
    }

    /**
     * The last comment the admin posted by hand, as the extension saw it (no words: the body's
     * shape only). LinkedIn > Engage shows it, so a comment LinkedIn refuses from the extension
     * can be fixed from what LinkedIn's own page does.
     */
    public function seen(Request $request)
    {
        $s = $this->setting($request);
        $in = $request->input('seen');
        if (! is_array($in) || ! is_string($in['path'] ?? null) || ! str_starts_with($in['path'], '/')) {
            return LinkedinAgentToken::error('bad_seen', 'Nothing usable was sent.', 422);
        }
        $str = fn ($v, int $n) => mb_substr(is_scalar($v) ? (string) $v : '', 0, $n);
        $s->forceFill(['agentCommentSeen' => [
            'path' => $str($in['path'], 400),
            'method' => $str($in['method'] ?? 'POST', 8),
            'status' => (int) ($in['status'] ?? 0),
            'contentType' => $str($in['contentType'] ?? '', 120),
            'headerNames' => array_slice(array_map(fn ($h) => $str($h, 60), array_filter((array) ($in['headerNames'] ?? []), 'is_string')), 0, 30),
            'body' => $str($in['body'] ?? '', 4000),
            'typed' => (bool) ($in['typed'] ?? false),
            'copied' => (bool) ($in['copied'] ?? false),
            'page' => $str($in['page'] ?? '', 200),
            'version' => $str($request->header('X-Agent-Version', ''), 20),
            'at' => LinkedinSetting::now()->format('Y-m-d H:i:s'),
        ]])->save();

        return response()->json(['success' => true, 'data' => ['kept' => true]]);
    }

    private function setting(Request $request): LinkedinSetting
    {
        return $request->attributes->get('linkedinSetting');
    }
}
