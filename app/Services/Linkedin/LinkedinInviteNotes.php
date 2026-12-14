<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Illuminate\Support\Str;

/**
 * Connect notes the AI writes for each person (campaigns with inviteAi), ahead
 * of time by linkedin:run, so no request from the extension waits on the AI
 * provider. The note waits on the prospect (inviteNote) until the connect
 * request goes out (LinkedinPlanner::invite). Nothing is written while LinkedIn
 * takes no notes (free accounts get only a few a month: notesBlockedUntil);
 * a note the AI cannot write is marked "ai_note_failed" and the request goes
 * without one.
 */
final class LinkedinInviteNotes
{
    /** Notes written ahead per campaign: the next people a request goes to. */
    public const AHEAD = 3;

    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $campaigns = LinkedinCampaign::active()->running()->where('inviteAi', true)->get();
        foreach ($campaigns->groupBy('usersId') as $userId => $list) {
            $s = LinkedinSetting::active()->forUser($userId)->first();
            $now = LinkedinSetting::now();
            if (! $s || ! $s->hasAi() || ! $s->outreachEnabled || ($s->notesBlockedUntil && $s->notesBlockedUntil->gt($now))) {
                continue;
            }
            $ai = new LinkedinAi($s);
            foreach ($list as $campaign) {
                foreach (self::waiting($campaign)->limit(self::AHEAD)->get() as $p) {
                    if ($written >= $limit) {
                        return $written;
                    }
                    try {
                        $p->update(['inviteNote' => $ai->inviteNote($p, $campaign)]);
                        $written++;
                    } catch (\Throwable $e) {
                        $p->update(['lastError' => Str::limit('ai_note_failed: ' . $e->getMessage(), 480)]);
                    }
                }
            }
        }

        return $written;
    }

    /** The campaign's next people without a note yet, in the order requests go out. */
    public static function waiting(LinkedinCampaign $campaign): \Illuminate\Database\Eloquent\Builder
    {
        // People a LinkedIn flow took (flowRunId) get the flow's connect request, not the campaign's.
        return LinkedinProspect::active()->forUser($campaign->usersId)->where('campaignId', $campaign->id)->where('status', 'new')->whereNull('flowRunId')
            ->where(fn ($q) => $q->whereNull('inviteNote')->orWhere('inviteNote', ''))
            ->where(fn ($q) => $q->whereNull('lastError')->orWhere(fn ($w) => $w->where('lastError', 'not like', 'ai_note_failed%')->where('lastError', 'not like', 'note_not_allowed%')))
            ->orderBy('id');
    }

    /** Whether the request to this person waits for its note (being written by linkedin:run, within a minute or so). */
    public static function waitsForNote(LinkedinSetting $s, LinkedinCampaign $campaign, LinkedinProspect $p, bool $notesBlocked): bool
    {
        return $campaign->inviteAi && ! $notesBlocked && $s->hasAi() && trim((string) $p->inviteNote) === ''
            && ! str_starts_with((string) $p->lastError, 'ai_note_failed') && ! str_starts_with((string) $p->lastError, 'note_not_allowed');
    }
}
