<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinContact;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;

/**
 * Comments on target customers' posts (LinkedIn > Engage).
 *
 * The extension reads a campaign prospect's recent posts, or, when the
 * campaigns' people have nothing to comment on, one of the admin's own
 * connections' (LinkedinContact); choose() keeps the newest one worth a comment. The comment is written by the AI from the
 * post itself (draftPending, run by linkedin:run so no request waits on a
 * provider); without AI, a saved "Comment on their post" message is offered
 * for the admin to approve, since a canned comment must never go out unseen.
 * The AI may decline a post (sensitive news, nothing to add): it is skipped.
 */
final class LinkedinEngage
{
    /** A post must have at least this much text to be worth a comment. */
    public const MIN_POST_LENGTH = 40;

    /**
     * The newest fresh post of the prospect's, as an engagement; null when none qualifies.
     *
     * @param  array<int, array>  $items  posts as the extension sends them
     */
    public static function choose(LinkedinSetting $s, LinkedinProspect|LinkedinContact $p, array $items): ?LinkedinEngagement
    {
        $since = LinkedinSetting::now()->subDays(max(1, (int) $s->engageMaxPostAgeDays));
        $best = null;
        $bestAt = null;
        foreach ($items as $item) {
            $activity = LinkedinResults::str($item['activityUrn'] ?? null, 120);
            $text = LinkedinResults::str($item['text'] ?? null, 3000);
            $at = LinkedinResults::time($item['postedAt'] ?? null);
            if (! $activity || ! preg_match('/^urn:li:activity:\d+$/', $activity) || ! $text || mb_strlen($text) < self::MIN_POST_LENGTH || ! $at || $at->lt($since)) {
                continue;
            }
            if (LinkedinEngagement::where('usersId', $s->usersId)->where('activityUrn', $activity)->exists()) {
                continue;
            }
            if ($bestAt === null || $at->gt($bestAt)) {
                $best = ['activity' => $activity, 'text' => $text, 'at' => $at, 'url' => LinkedinResults::url($item['url'] ?? null)];
                $bestAt = $at;
            }
        }
        if ($best === null) {
            return null;
        }

        $ai = (new LinkedinAi($s))->available();
        $template = $ai ? null : self::template($s, $p);
        // Only AI-written comments may go out by themselves.
        $auto = $s->engageApproval === 'auto' && $ai;

        $contact = $p instanceof LinkedinContact;

        return LinkedinEngagement::create([
            'usersId' => $s->usersId,
            'campaignId' => $contact ? null : $p->campaignId,
            'prospectId' => $contact ? null : $p->id,
            'contactId' => $contact ? $p->id : null,
            'activityUrn' => $best['activity'],
            'postUrl' => $best['url'] ?: 'https://www.linkedin.com/feed/update/' . $best['activity'] . '/',
            'postText' => $best['text'],
            'postedAt' => $best['at'],
            'authorName' => $p->displayName(),
            'authorHeadline' => $p->headline,
            'status' => $auto ? 'queued' : 'held',
            'statusNote' => $ai ? null : ($template ? 'A saved comment (no AI set up): check it fits the post' : 'No AI set up: write the comment'),
            'commentText' => $template,
            'likeIt' => (bool) $s->engageLike,
            'delete_status' => 'active',
        ]);
    }

    /** A random saved "Comment on their post" message, filled in for this person. */
    private static function template(LinkedinSetting $s, LinkedinProspect|LinkedinContact $p): ?string
    {
        $bodies = LinkedinTemplate::active()->forUser($s->usersId)->kind('post_comment')->pluck('body')->all();
        if ($bodies === []) {
            return null;
        }
        if ($p instanceof LinkedinContact) {
            // The merge fields are a prospect's: a connection fills the same ones.
            $p = new LinkedinProspect(['firstName' => $p->firstName, 'lastName' => $p->lastName, 'headline' => $p->headline]);
        }

        return LinkedinMerge::fit(LinkedinMerge::render((string) $bodies[array_rand($bodies)], LinkedinMerge::forProspect($p, $s)), 1250);
    }

    /** Why the AI left a post alone (LinkedinAi::SKIP or NOFIT). */
    public static function skipNote(string $answer): string
    {
        return $answer === LinkedinAi::NOFIT
            ? 'No natural way to bring in what you offer, so the AI left it alone'
            : 'The AI judged this post not right for a comment';
    }

    /** The note on a comment the AI has just written. */
    public static function writtenNote(LinkedinEngagement $e): ?string
    {
        return $e->status === 'held' ? 'Written by the AI: check it, then approve' : $e->statusNote;
    }

    /** Writes the AI comments still missing (linkedin:run); returns how many were written. */
    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $pending = LinkedinEngagement::active()->whereIn('status', ['queued', 'held'])
            ->where(fn ($q) => $q->whereNull('commentText')->orWhere('commentText', ''))
            ->where('attempts', '<', LinkedinResults::MAX_ATTEMPTS)->orderBy('id')->limit($limit)->get();

        foreach ($pending as $e) {
            $settings = LinkedinSetting::active()->forUser($e->usersId)->first();
            if (! $settings) {
                continue;
            }
            $ai = new LinkedinAi($settings);
            if (! $ai->available()) {
                if ($e->status === 'queued' || $e->statusNote === null) {
                    $e->update(['status' => 'held', 'statusNote' => 'No AI set up: write the comment']);
                }
                continue;
            }
            try {
                $text = $ai->commentOnPost($e, $settings->engageInstructions);
                if ($text === LinkedinAi::SKIP || $text === LinkedinAi::NOFIT) {
                    $e->update(['status' => 'skipped', 'statusNote' => self::skipNote($text)]);
                } else {
                    $e->update(['commentText' => $text, 'lastError' => null, 'statusNote' => self::writtenNote($e)]);
                    $written++;
                }
            } catch (\Throwable $ex) {
                $attempts = (int) $e->attempts + 1;
                $e->update([
                    'attempts' => $attempts,
                    'lastError' => mb_substr($ex->getMessage(), 0, 480),
                    'status' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'held' : $e->status,
                    'statusNote' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'The AI could not write a comment; write one here' : $e->statusNote,
                ]);
            }
        }

        return $written;
    }
}
