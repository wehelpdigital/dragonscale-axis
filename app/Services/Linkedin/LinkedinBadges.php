<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinEngagement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The sidebar's counts (cached a minute, zero on any error): comment replies (Comments)
 * and, on Flows, everything the flows hold for the admin: AI messages, replies and
 * comments waiting for an OK, flow people who need the admin, the flows' unseen
 * notices, and the comment flow's comments and answers waiting for an OK ("engage",
 * also counted in "flows"). "review" on the LinkedIn group is replies + flows.
 */
final class LinkedinBadges
{
    public static function counts(): array
    {
        $none = ['review' => 0, 'replies' => 0, 'engage' => 0, 'flows' => 0];
        $userId = (int) Auth::id();
        if ($userId < 1) {
            return $none;
        }
        try {
            return Cache::remember('linkedin-badges-' . $userId, 60, function () use ($userId, $none) {
                if (! Schema::hasTable('linkedin_comments')) {
                    return $none;
                }
                $replies = LinkedinComment::active()->forUser($userId)->where('status', 'held')->count();
                $engage = Schema::hasTable('linkedin_engagements') ? LinkedinEngagement::active()->forUser($userId)->where('status', 'held')->count() : 0;
                // answers to replies under the comment flow's comments, waiting for approval
                $engage += Schema::hasTable('linkedin_engage_replies') ? \App\Models\LinkedinEngageReply::active()->forUser($userId)->where('status', 'held')->count() : 0;

                // LinkedIn flows: AI messages, replies and comments waiting for an OK, people who need the admin,
                // and the flows' notices not seen yet (the same number as the Review button)
                $flows = Schema::hasTable('linkedin_flow_actions')
                    ? \App\Models\LinkedinFlowAction::where('usersId', $userId)->where('status', 'approval')->count()
                        + \App\Models\LinkedinFlowRun::where('usersId', $userId)->where('status', 'needs_you')->count()
                        + \App\Models\LinkedinFlowEvent::where('usersId', $userId)->where('type', 'notice')->whereNull('seenAt')->count()
                    : 0;

                // the comment flow (what Engage was) is a flow too: its waiting comments and answers count on Flows
                $flows += $engage;

                return ['review' => $replies + $flows, 'replies' => $replies, 'engage' => $engage, 'flows' => $flows];
            });
        } catch (\Throwable $e) {
            return $none;
        }
    }
}
