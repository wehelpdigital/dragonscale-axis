<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudioShareSetting;
use App\Models\User;
use App\Services\FbComments\FbComments;
use App\Services\FbFriends\FbFriends;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioGroupFinder;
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
 *   {id: 'gf-<searchId>', type: 'group_search', url, term, max}          Facebook's group search (2026-12-08)
 *   {id: 'gj-<groupId>', type: 'group_join', url, groupName, minMembers, maxMembers, privacy, minPostsWeek, answer}
 *   {id: 'pp-<targetId>', type: 'profile_post', url, caption, mediaUrl, ...}   a scheduled Studio post on the admin's profile (1.4.0)
 *   {id: 'rp-<targetId>', type: 'reddit_post', url, subreddit, username, title, body, kind, flair, ...}   one to Reddit (1.4.0)
 *   {id: 'tp-<targetId>', type: 'tiktok_post', url, username, caption, who, comments, duet, stitch, aiGenerated, media, ...}   a video on TikTok (1.18.0, 2026-12-26)
 *   (all three: StudioExtensionPosts::dueTask / report)
 *   {id: 'fs-|fl-|fa-|fc-|fx-|fm-<n>', type: 'friend_scan' | 'friend_look' | 'friend_add' | 'friend_check' | 'friend_cancel' | 'friend_self', url, ...}
 *   the friend finder (FbFriends, extension 1.8.0, 2026-12-17)
 *   {id: 'mi-|mt-|ms-|ml-<n>', type: 'mp_inbox' | 'mp_thread' | 'mp_send' | 'mp_list', url, ...}
 *   the Marketplace manager (FbMarketplace, extension 1.12.0, 2026-12-23)
 *   {id: 'ca-|cp-|cr-|iv-<n>', type: 'fc_list' | 'fc_thread' | 'fc_reply' | 'fi_invite', url, ...}
 *   the Comments manager and Invite people (FbComments, extension 1.19.0, 2026-12-29)
 * While a group_join runs, the tab asks for the answers to the group's questions (POST /answers).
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
        // 2026-12-16: a group campaign's say counts (live)
        $groups = StudioGroupShares::installed() ? StudioGroupShares::live($s) : null;

        return response()->json(['success' => true, 'data' => [
            'account' => $user ? $user->name : 'your account',
            'enabled' => (bool) $s->enabled,
            'reviewFirst' => (bool) $s->reviewFirst,
            'hours' => $s->dayStart . '–' . $s->dayEnd,
            'dailyMax' => (int) $s->dailyMax,
            // 2026-12-04 (optional): Facebook Groups
            'groupsEnabled' => $groups ? $groups['enabled'] : false,
            'groupsDailyMax' => $groups ? $groups['dailyMax'] : 0,
            // 2026-12-08 (optional): finding and joining groups (2026-12-27: a Group finder batch is running)
            'joinEnabled' => StudioGroupFinder::installed() && StudioGroupFinder::on((int) $s->usersId),
            // 2026-12-17 (optional): Facebook > Friend finder (extension 1.8.0)
            'friendsEnabled' => FbFriends::hasWork($s),
            // 2026-12-23 (optional): Facebook > Marketplace manager (extension 1.12.0)
            'marketplaceEnabled' => FbMarketplace::hasWork($s),
            // 2026-12-29 (optional): Facebook > Comments manager and Invite people (extension 1.19.0)
            'commentsEnabled' => FbComments::hasWork($s),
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

    /** {taskId: gj-N, questions: [{i, type: text|choice|multi, q, options}]} → {answers, message} */
    public function answers(Request $request)
    {
        try {
            $data = StudioGroupFinder::answers($this->setting($request), $request->input('taskId'), (array) $request->input('questions', []));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => ['code' => 'not_found', 'message' => StudioErrors::say($e, 'DS AXIS could not answer.')]], 404);
        }

        return response()->json(['success' => true, 'data' => $data]);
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
