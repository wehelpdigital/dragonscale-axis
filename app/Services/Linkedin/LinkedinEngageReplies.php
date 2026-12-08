<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinSetting;
use Carbon\Carbon;

/**
 * Replies to the admin's Engage comments (2026-12-08: "if someone replies to
 * your comment, read the comment, reply and react to it"): the comments Engage
 * posted on prospects' and connections' posts, not the admin's own posts
 * (those are LinkedinPlanner::replyToComment). 2026-12-09: "we want to track
 * those (maybe up to 10 days only)".
 *
 * Each post the admin commented on is looked at again for WATCH_DAYS
 * (engage_replies, extension 1.7.0+): soon after the comment, then less often,
 * with one last look near the end.
 * The extension sends the thread under the admin's comment, oldest first; each
 * reply by someone else is kept once (LinkedinEngageReply). Its answer is
 * written by the AI after reading the reply (draftPending, run by
 * linkedin:run) and goes out, with a like on their reply, a little later
 * (engage_reply): never within seconds, as a person would not either.
 *
 * Never answered: a reply the admin already answered on LinkedIn, one older
 * than TOO_OLD_DAYS when found, or one past ANSWERS_PER_THREAD answers in the
 * thread (the admin carries on by hand). When someone writes twice before the
 * answer goes out, only their newest is answered (the AI sees both). A reply
 * that is only emoji gets a like and no words.
 */
final class LinkedinEngageReplies
{
    /** Days after the comment that its post is looked at for replies. */
    public const WATCH_DAYS = 10;

    /** Answers the admin gives in one thread at most, so no endless back-and-forth. */
    public const ANSWERS_PER_THREAD = 3;

    /** A reply found this many days after it was written is left alone. */
    public const TOO_OLD_DAYS = 5;

    /**
     * Looks for replies a day at most (each is one read of a post's comments).
     * About 13 looks per comment over WATCH_DAYS, at 8-10 comments a day.
     */
    public const CHECKS_A_DAY = 150;

    /** Looks in a row that did not find the admin's comment before the post is no longer watched. */
    public const MAX_MISSED = 3;

    /** Minutes a found reply waits before it is answered: [min, max]. */
    public const ANSWER_AFTER_MINUTES = [15, 60];

    /** The first extension version that reads and answers these replies. */
    public const VERSION = '1.7.0';

    public static function supported(LinkedinSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::VERSION, '>=');
    }

    /** Whether replies to Engage comments are looked for and answered now. */
    public static function on(LinkedinSetting $s): bool
    {
        return $s->engageEnabled && $s->engageReplies !== false && self::supported($s);
    }

    /** The first look, an hour and a half to three after the comment went out. */
    public static function firstCheck(Carbon $now): Carbon
    {
        return $now->copy()->addMinutes(random_int(90, 180));
    }

    /** When the post stops being looked at: WATCH_DAYS after the comment. */
    public static function watchEnds(LinkedinEngagement $e, Carbon $now): Carbon
    {
        return ($e->commentedAt ?? $now)->copy()->addDays(self::WATCH_DAYS);
    }

    /**
     * The next look at the post: every 3-5 hours on the comment's first day,
     * 8-12 on the next two, about once a day until the end of the first week,
     * then every day and a half to two; when that would pass the end, one last
     * look just before it; null once WATCH_DAYS are over.
     */
    public static function nextCheck(LinkedinEngagement $e, Carbon $now): ?Carbon
    {
        $at = $e->commentedAt ?? $now;
        $hours = abs($at->diffInMinutes($now)) / 60;
        $minutes = match (true) {
            $hours < 24 => random_int(180, 300),
            $hours < 72 => random_int(480, 720),
            $hours < 168 => random_int(1200, 1680),
            default => random_int(2160, 2880),
        };
        $next = $now->copy()->addMinutes($minutes);
        $end = self::watchEnds($e, $now);
        if ($next->lte($end)) {
            return $next;
        }

        return $end->gt($now->copy()->addHours(4)) ? $end->subMinutes(random_int(0, 90)) : null;
    }

    /** After an answer went out: look again within a few hours (they may answer back), if still watched. */
    public static function checkSoon(LinkedinEngagement $e, Carbon $now): void
    {
        $soon = $now->copy()->addMinutes(random_int(120, 240));
        if ($soon->gt(self::watchEnds($e, $now))) {
            return;
        }
        if ($e->repliesCheckAt === null || $e->repliesCheckAt->gt($soon)) {
            $e->update(['repliesCheckAt' => $soon, 'repliesMissed' => 0]);
        }
    }

    /**
     * The thread under the admin's comment, as the extension read it (oldest
     * first): new replies are kept and given an answer to write. Returns how
     * many were new.
     *
     * @param  array<int, array>  $items
     */
    public static function ingest(LinkedinSetting $s, LinkedinEngagement $e, array $items, ?string $threadUrn = null): int
    {
        $now = LinkedinSetting::now();
        $myName = self::plain($s->myName());
        $thread = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = LinkedinResults::str($item['authorName'] ?? null, 200);
            $profileId = LinkedinResults::profileId($item['authorProfileId'] ?? null);
            $publicId = LinkedinResults::str($item['authorPublicId'] ?? null, 120);
            $mine = ! empty($item['isMine'])
                || ($profileId !== null && $profileId === $s->meProfileId)
                || ($publicId !== null && $s->mePublicId && strcasecmp($publicId, (string) $s->mePublicId) === 0)
                || ($name !== null && $myName !== '' && self::plain($name) === $myName);
            $thread[] = [
                'mine' => $mine,
                'urn' => self::commentUrn($item['commentUrn'] ?? null),
                'name' => $name,
                'profileId' => $profileId,
                'publicId' => $publicId && ! preg_match('/^ACoAA/', $publicId) ? $publicId : null,
                'headline' => LinkedinResults::str($item['authorHeadline'] ?? null, 500),
                'text' => LinkedinResults::str($item['text'] ?? null, 3000),
                'at' => LinkedinResults::time($item['createdAt'] ?? null),
            ];
        }
        $lastMine = null;
        foreach ($thread as $i => $t) {
            if ($t['mine']) {
                $lastMine = $i;
            }
        }

        $added = 0;
        foreach ($thread as $i => $t) {
            if ($t['mine'] || $t['text'] === null || ($t['name'] === null && $t['profileId'] === null)) {
                continue;
            }
            $answeredOnLinkedin = $lastMine !== null && $lastMine > $i;
            $known = self::find($e, $t);
            if ($known) {
                $fill = [];
                if (! $known->commentUrn && $t['urn']) {
                    $fill['commentUrn'] = $t['urn'];
                }
                // Answered by hand on LinkedIn while ours waited: nothing more to send.
                if ($answeredOnLinkedin && in_array($known->status, ['held', 'queued'], true) && ! $known->answeredAt) {
                    $fill += ['status' => 'replied', 'statusNote' => 'You answered on LinkedIn'];
                }
                if ($fill) {
                    $known->update($fill);
                }
                continue;
            }

            [$status, $note, $likeOnly] = self::decide($s, $e, $t, $answeredOnLinkedin, $now);
            LinkedinEngageReply::create([
                'usersId' => $s->usersId,
                'engagementId' => $e->id,
                'commentUrn' => $t['urn'],
                'threadUrn' => $threadUrn ?: $e->commentUrn,
                'authorProfileId' => $t['profileId'],
                'authorPublicId' => $t['publicId'],
                'authorName' => $t['name'],
                'authorHeadline' => $t['headline'],
                'body' => $t['text'],
                'repliedAt' => $t['at'],
                'status' => $status,
                'statusNote' => $note,
                'likeOnly' => $likeOnly,
                'likeIt' => true,
                'dueAt' => in_array($status, ['held', 'queued'], true)
                    ? $now->copy()->addMinutes(random_int(self::ANSWER_AFTER_MINUTES[0], self::ANSWER_AFTER_MINUTES[1])) : null,
                'delete_status' => 'active',
            ]);
            $added++;
            LinkedinActivity::log($s->usersId, 'engage_reply_found', ($t['name'] ?: 'Someone') . ' replied to your comment on '
                . ($e->authorName ?: 'a') . '\'s post', ['campaignId' => $e->campaignId, 'prospectId' => $e->prospectId], ['engagementId' => $e->id]);
        }

        return $added;
    }

    /**
     * What a new reply gets: [status, note, likeOnly].
     *
     * @return array{0: string, 1: ?string, 2: bool}
     */
    private static function decide(LinkedinSetting $s, LinkedinEngagement $e, array $t, bool $answeredOnLinkedin, Carbon $now): array
    {
        if ($answeredOnLinkedin) {
            return ['replied', 'You answered on LinkedIn', false];
        }
        if ($t['at'] && $t['at']->lt($now->copy()->subDays(self::TOO_OLD_DAYS))) {
            return ['skipped', 'Written over ' . self::TOO_OLD_DAYS . ' days before it was found: too late to answer now', false];
        }
        if (! preg_match('/[\p{L}\p{N}]/u', (string) $t['text'])) {
            return ['queued', 'Only an emoji: it gets a like, no words', true];
        }
        $open = LinkedinEngageReply::active()->where('engagementId', $e->id)->whereIn('status', ['held', 'queued'])->where('likeOnly', false);
        $answers = LinkedinEngageReply::active()->where('engagementId', $e->id)->where('status', 'replied')->whereNotNull('answeredAt')->where('likeOnly', false)->count()
            + (clone $open)->count();
        // Someone who writes again before the answer went out: only the newest is answered (the AI sees both).
        $same = (clone $open)->where(fn ($q) => $t['profileId']
            ? $q->where('authorProfileId', $t['profileId'])
            : $q->where('authorName', $t['name']))->get();
        foreach ($same as $older) {
            $older->update(['status' => 'skipped', 'statusNote' => 'They wrote again; their newest reply is answered', 'lockedUntil' => null]);
            $answers--;
        }
        if ($answers >= self::ANSWERS_PER_THREAD) {
            return ['skipped', 'You already answered ' . self::ANSWERS_PER_THREAD . ' times in this thread: carry on by hand if you like', false];
        }
        $ai = (new LinkedinAi($s))->available();
        if (! $ai) {
            return ['held', 'No AI set up: write the answer', false];
        }

        return [$s->engageApproval === 'auto' ? 'queued' : 'held', null, false];
    }

    /** The row already kept for this reply: the same id, else the same person with the same words. */
    private static function find(LinkedinEngagement $e, array $t): ?LinkedinEngageReply
    {
        $rows = LinkedinEngageReply::where('engagementId', $e->id)->get();
        if ($t['urn']) {
            $hit = $rows->first(fn ($r) => $r->commentUrn === $t['urn']);
            if ($hit) {
                return $hit;
            }
        }
        $words = self::letters((string) $t['text']);
        $start = mb_substr($words, 0, 40);

        return $rows->first(function (LinkedinEngageReply $r) use ($t, $words, $start) {
            $samePerson = ($t['profileId'] && $r->authorProfileId === $t['profileId']) || ($t['name'] && self::plain((string) $r->authorName) === self::plain($t['name']));
            if (! $samePerson) {
                return false;
            }
            $theirs = self::letters((string) $r->body);
            if ($theirs === '' || $words === '') {
                return $theirs === $words;
            }

            // Read once from LinkedIn's API and once from its page, the same words may carry a little more around them.
            return str_contains($words, mb_substr($theirs, 0, 40)) || str_contains($theirs, $start);
        });
    }

    /** "urn:li:comment:(activity:1,2)" (or LinkedIn's longer forms, kept as given) when it looks like a comment id. */
    public static function commentUrn($value): ?string
    {
        $value = LinkedinResults::str($value, 255);

        return $value !== null && preg_match('/^urn:li:(fsd_)?comment:\(/', $value) ? $value : null;
    }

    /**
     * The post's address that opens the admin's comment (and their reply) on
     * LinkedIn, as its notifications do: ?commentUrn=…&replyUrn=… (with the
     * newer dash ids too). Without the ids, the post's own page.
     */
    public static function permalink(LinkedinEngagement $e, ?LinkedinEngageReply $r = null): string
    {
        $url = 'https://www.linkedin.com/feed/update/' . $e->activityUrn . '/';
        $q = [];
        $mine = $e->commentUrn ?: $r?->threadUrn;
        if ($mine) {
            $q['commentUrn'] = $mine;
            if ($dash = self::dashComment($mine)) {
                $q['dashCommentUrn'] = $dash;
            }
        }
        if ($mine && $r && $r->commentUrn) {
            $q['replyUrn'] = $r->commentUrn;
            if ($dash = self::dashComment($r->commentUrn)) {
                $q['dashReplyUrn'] = $dash;
            }
        }

        return $q ? $url . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : $url;
    }

    /** "urn:li:comment:(activity:1,2)" as LinkedIn's newer "urn:li:fsd_comment:(2,urn:li:activity:1)". */
    private static function dashComment(string $urn): ?string
    {
        return preg_match('/^urn:li:comment:\((?:urn:li:)?(activity|ugcPost|share):(\d+),(\d+)\)$/', $urn, $m)
            ? 'urn:li:fsd_comment:(' . $m[3] . ',urn:li:' . $m[1] . ':' . $m[2] . ')'
            : null;
    }

    private static function plain(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    private static function letters(string $s): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $s));
    }

    /** The emoji-only and the given-up rows aside, the answers still to write (linkedin:run); returns how many were written. */
    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $pending = LinkedinEngageReply::active()->whereIn('status', ['queued', 'held'])->where('likeOnly', false)
            ->where(fn ($q) => $q->whereNull('replyText')->orWhere('replyText', ''))
            ->where('attempts', '<', LinkedinResults::MAX_ATTEMPTS)->orderBy('id')->limit($limit)->get();

        foreach ($pending as $r) {
            $settings = LinkedinSetting::active()->forUser($r->usersId)->first();
            $e = LinkedinEngagement::find($r->engagementId);
            if (! $settings || ! $e) {
                continue;
            }
            $ai = new LinkedinAi($settings);
            if (! $ai->available()) {
                if ($r->status === 'queued' || $r->statusNote === null) {
                    $r->update(['status' => 'held', 'statusNote' => 'No AI set up: write the answer']);
                }
                continue;
            }
            try {
                $text = $ai->answerReply($r, $e, $settings->engageInstructions);
                if ($text === LinkedinAi::SKIP) {
                    $r->update(['status' => 'skipped', 'statusNote' => 'The AI judged this reply not one to answer (spam, hostile or sensitive)']);
                } else {
                    $r->update(['replyText' => $text, 'lastError' => null, 'statusNote' => $r->status === 'held' ? 'Written by the AI: check it, then approve' : $r->statusNote]);
                    $written++;
                }
            } catch (\Throwable $ex) {
                $attempts = (int) $r->attempts + 1;
                $r->update([
                    'attempts' => $attempts,
                    'lastError' => mb_substr($ex->getMessage(), 0, 480),
                    'status' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'held' : $r->status,
                    'statusNote' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'The AI could not write an answer; write one here' : $r->statusNote,
                ]);
            }
        }

        return $written;
    }

    /** The conversation under the admin's comment so far, oldest first, for the AI: [who, words] pairs. */
    public static function conversation(LinkedinEngageReply $r): array
    {
        $out = [];
        $rows = LinkedinEngageReply::active()->where('engagementId', $r->engagementId)->where('id', '!=', $r->id)
            ->orderByRaw('CASE WHEN repliedAt IS NULL THEN 1 ELSE 0 END')->orderBy('repliedAt')->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($row->repliedAt && $r->repliedAt && $row->repliedAt->gt($r->repliedAt)) {
                continue;
            }
            $out[] = [$row->authorName ?: 'Someone', (string) $row->body];
            if ($row->status === 'replied' && $row->answeredAt && trim((string) $row->replyText) !== '') {
                $out[] = ['Me', (string) $row->replyText];
            }
        }

        return $out;
    }
}
