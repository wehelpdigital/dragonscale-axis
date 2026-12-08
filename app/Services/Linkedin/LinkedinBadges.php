<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinEngagement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The sidebar's counts (cached a minute, zero on any error): comment replies
 * and comments on prospects' posts waiting for the admin's approval.
 * "review" on the LinkedIn group is their sum.
 */
final class LinkedinBadges
{
    public static function counts(): array
    {
        $none = ['review' => 0, 'replies' => 0, 'engage' => 0];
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
                // answers to replies under the admin's Engage comments, waiting for approval
                $engage += Schema::hasTable('linkedin_engage_replies') ? \App\Models\LinkedinEngageReply::active()->forUser($userId)->where('status', 'held')->count() : 0;

                return ['review' => $replies + $engage, 'replies' => $replies, 'engage' => $engage];
            });
        } catch (\Throwable $e) {
            return $none;
        }
    }
}
