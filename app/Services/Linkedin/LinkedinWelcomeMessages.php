<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * The first message to each person who accepted a connect request, written by
 * the AI for them (campaigns with messageAi), ahead of time by linkedin:run, so
 * no request from the extension waits on the AI provider. It waits on the
 * prospect (welcomeDraft) until the campaign's delay after accepting has passed
 * (LinkedinPlanner::welcomeMessage). Only people who accepted in the last
 * WINDOW_DAYS get one: a "thanks for connecting" weeks later reads oddly. A
 * message the AI cannot write is marked "ai_message_failed" and none is sent.
 */
final class LinkedinWelcomeMessages
{
    /** Messages written ahead per campaign. */
    public const AHEAD = 3;

    /** Days after accepting that a welcome still makes sense. */
    public const WINDOW_DAYS = 7;

    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $now = LinkedinSetting::now();
        $campaigns = LinkedinCampaign::active()->running()->where('messageAi', true)->get();
        foreach ($campaigns->groupBy('usersId') as $userId => $list) {
            $s = LinkedinSetting::active()->forUser($userId)->first();
            if (! $s || ! $s->hasAi() || ! $s->outreachEnabled || $s->messagesEnabled === false) {
                continue;
            }
            $ai = new LinkedinAi($s);
            foreach ($list as $campaign) {
                foreach (self::waiting($campaign, $now)->limit(self::AHEAD)->get() as $p) {
                    if ($written >= $limit) {
                        return $written;
                    }
                    try {
                        $p->update(['welcomeDraft' => $ai->welcomeMessage($p, $campaign)]);
                        $written++;
                    } catch (\Throwable $e) {
                        $p->update(['lastError' => Str::limit('ai_message_failed: ' . $e->getMessage(), 480)]);
                    }
                }
            }
        }

        return $written;
    }

    /** People of the campaign who accepted lately and have no message written yet, the earliest first. */
    public static function waiting(LinkedinCampaign $campaign, Carbon $now): \Illuminate\Database\Eloquent\Builder
    {
        // People a LinkedIn flow took (flowRunId) get the flow's messages, not the campaign's.
        return LinkedinProspect::active()->forUser($campaign->usersId)->where('campaignId', $campaign->id)->where('status', 'connected')->whereNull('flowRunId')
            ->where('connectedAt', '>=', $now->copy()->subDays(self::WINDOW_DAYS))
            ->where(fn ($q) => $q->whereNull('welcomeDraft')->orWhere('welcomeDraft', ''))
            ->where(fn ($q) => $q->whereNull('lastError')->orWhere('lastError', 'not like', 'ai_message_failed%'))
            ->orderBy('connectedAt');
    }
}
