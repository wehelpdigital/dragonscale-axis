<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinContact;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\Flows\LinkedinFlowResults;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Applies what the extension reports for a task (POST /api/linkedin/v1/report)
 * and sets the pause before the next step.
 *
 * Error codes the extension sends (error.code):
 *   logged_out, challenge, rate_limited            the whole agent pauses
 *   invite_limit                                   connect requests pause
 *   note_not_allowed                               resend without the note
 *   already_invited, already_connected, not_found,
 *   cannot_invite, not_connected                   that person is settled
 *   anything else                                  retried, up to 3 times
 */
class LinkedinResults
{
    public const MAX_ATTEMPTS = 3;

    private const PAUSES = [
        'logged_out' => [10, 'LinkedIn is signed out in Chrome. Sign in again and the extension picks up by itself.'],
        'challenge' => [720, 'LinkedIn asked for a security check. Open LinkedIn in Chrome, complete it, then press Resume in Settings.'],
        'rate_limited' => [360, 'LinkedIn is refusing requests for now; resting for six hours.'],
    ];

    private LinkedinSetting $s;

    private Carbon $now;

    /** @return array{wait: int} */
    public function apply(LinkedinSetting $settings, LinkedinAgentTask $task, bool $ok, array $result, ?array $error): array
    {
        $this->s = $settings;
        $this->now = LinkedinSetting::now();

        if (! in_array($task->status, ['leased', 'expired'], true)) {
            return ['wait' => 30];
        }

        $code = $ok ? null : Str::limit((string) ($error['code'] ?? 'error'), 40, '');
        $message = $ok ? null : Str::limit((string) ($error['message'] ?? 'The step failed.'), 480);

        $task->update([
            'status' => $ok ? 'done' : 'failed',
            'finishedAt' => $this->now,
            'result' => $this->summary($task->type, $result),
            'errorCode' => $code,
            'error' => $message,
        ]);

        if ($ok) {
            $method = 'on' . Str::studly($task->type);
            if (LinkedinFlowResults::handles($task)) {
                // A LinkedIn flow's step (payload flowActionId) or the flows' reply check.
                (new LinkedinFlowResults($this->s, $this->now))->done($task, $result);
            } elseif (method_exists($this, $method)) {
                $this->{$method}($task, $task->payload ?? [], $result);
            }
            $this->s->agentState = 'ok';
            $this->s->agentMessage = null;
        } else {
            $this->onError($task, $task->payload ?? [], (string) $code, (string) $message);
        }

        // The pause before the next step.
        if (! $ok) {
            $delay = random_int(90, 180);
        } elseif ($task->isWrite() && empty($result['skipped'])) {
            $delay = $this->s->randomDelay();
        } elseif ($task->type === 'search') {
            $delay = random_int(60, 150);
        } else {
            $delay = random_int(20, 60);
        }
        $this->s->nextActionAt = $this->now->copy()->addSeconds($delay);
        $this->s->save();

        return ['wait' => $delay];
    }

    /** What is kept of a result (lists are summarised, not stored). */
    private function summary(string $type, array $result): array
    {
        $out = [];
        foreach ($result as $key => $value) {
            if (is_array($value)) {
                $out[$key . 'Count'] = count($value);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = is_string($value) ? Str::limit($value, 200) : $value;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Successes
    // ------------------------------------------------------------------

    private function onWhoami(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $profileId = self::profileId($r['profileId'] ?? null);
        if ($profileId === null) {
            return;
        }
        $this->s->forceFill([
            'meProfileId' => $profileId,
            'mePublicId' => self::str($r['publicId'] ?? null, 120),
            'meFirstName' => self::str($r['firstName'] ?? null, 100),
            'meLastName' => self::str($r['lastName'] ?? null, 100),
            'meHeadline' => self::str($r['headline'] ?? null, 255),
            'mePictureUrl' => self::url($r['pictureUrl'] ?? null),
            'meSyncedAt' => $this->now,
        ]);
    }

    private function onSearch(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $campaign = LinkedinCampaign::active()->forUser($this->s->usersId)->find($payload['campaignId'] ?? 0);
        if (! $campaign) {
            return;
        }
        $items = is_array($r['items'] ?? null) ? $r['items'] : [];
        $exclude = $campaign->excludeList();
        $added = $known = $excluded = $connected = 0;

        foreach ($items as $item) {
            $profileId = self::profileId($item['profileId'] ?? null);
            if ($profileId === null || $profileId === $this->s->meProfileId) {
                continue;
            }
            $distance = self::distance($item['distance'] ?? null);
            if ($distance === 'F') {
                $connected++;
                continue;
            }
            if (LinkedinProspect::where('usersId', $this->s->usersId)->where('profileId', $profileId)->exists()) {
                $known++;
                continue;
            }
            [$first, $last, $full] = self::names($item);
            $headline = self::str($item['headline'] ?? null, 500);
            $hit = $this->excluded($exclude, $full . ' ' . $headline);
            $pending = ! empty($item['pending']);
            [, $company] = LinkedinMerge::splitHeadline($headline);

            LinkedinProspect::create([
                'usersId' => $this->s->usersId,
                'campaignId' => $campaign->id,
                'profileId' => $profileId,
                'publicId' => self::str($item['publicId'] ?? null, 120),
                'profileUrl' => self::url($item['profileUrl'] ?? null),
                'firstName' => $first,
                'lastName' => $last,
                'fullName' => $full,
                'headline' => $headline,
                'companyName' => self::str($item['company'] ?? null, 200) ?: ($company !== '' ? mb_substr($company, 0, 200) : null),
                'location' => self::str($item['location'] ?? null, 200),
                'pictureUrl' => self::url($item['pictureUrl'] ?? null),
                'networkDistance' => $distance,
                'status' => $pending ? 'invited' : ($hit !== null ? 'skipped' : 'new'),
                'statusNote' => $pending ? 'A connect request was already pending' : ($hit !== null ? 'Matched the exclude word "' . $hit . '"' : null),
                'invitedAt' => $pending ? $this->now : null,
                'delete_status' => 'active',
            ]);
            $hit !== null ? $excluded++ : $added++;
        }

        $page = max(1, (int) ($payload['page'] ?? $campaign->nextSearchPage));
        $exhausted = empty($r['hasMore']) || $items === [] || $page >= 100;
        $campaign->update([
            'nextSearchPage' => $page + 1,
            'lastSearchedAt' => $this->now,
            'searchExhausted' => $exhausted || $campaign->prospects()->count() >= (int) $campaign->maxProspects,
        ]);

        LinkedinActivity::log($this->s->usersId, 'search', $campaign->name . ': page ' . $page . ', ' . count($items) . ' found, ' . $added . ' added',
            ['campaignId' => $campaign->id], ['page' => $page, 'found' => count($items), 'added' => $added, 'known' => $known,
                'excluded' => $excluded, 'connected' => $connected, 'exhausted' => $exhausted]);
    }

    private function onInvite(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $p = $this->prospect($payload);
        if (! $p) {
            return;
        }
        // Extension 1.6.0 may send it from their profile page, where LinkedIn sometimes sends it at once, without the note.
        $withNote = ($payload['note'] ?? '') !== '' && empty($r['withoutNote']);
        $fromPage = ($r['via'] ?? '') === 'page';
        $p->update([
            'status' => 'invited',
            'invitedAt' => $this->now,
            'inviteNote' => $withNote ? $payload['note'] : null,
            'invitationId' => self::str($r['invitationId'] ?? null, 120),
            'statusNote' => $withNote ? ($fromPage ? 'Sent from their profile page' : null) : 'Sent without a note' . ($fromPage ? ', from their profile page' : ''),
            'attempts' => 0,
            'lastError' => null,
            'lockedUntil' => null,
        ]);
        LinkedinActivity::log($this->s->usersId, 'invite_sent', 'Connect request sent to ' . $p->displayName() . ($fromPage ? ' (from their profile page)' : ''),
            ['campaignId' => $p->campaignId, 'prospectId' => $p->id], ['withNote' => $withNote, 'via' => $fromPage ? 'page' : 'request']);
    }

    private function onCheckConnections(LinkedinAgentTask $task, array $payload, array $r): void
    {
        // The newest connections are also contacts Engage may comment on.
        LinkedinContact::remember($this->s, (array) ($r['items'] ?? []));
        $accepted = 0;
        $oldest = null;
        foreach ((array) ($r['items'] ?? []) as $item) {
            $when = self::time($item['connectedAt'] ?? null);
            if ($when && (! $oldest || $when->lt($oldest))) {
                $oldest = $when;
            }
            $profileId = self::profileId($item['profileId'] ?? null);
            $publicId = self::str($item['publicId'] ?? null, 120);
            if ($profileId === null && $publicId === null) {
                continue;
            }
            $p = LinkedinProspect::active()->forUser($this->s->usersId)
                ->where(fn ($q) => $q->when($profileId, fn ($q) => $q->where('profileId', $profileId))
                    ->when($publicId, fn ($q) => $q->orWhere('publicId', $publicId)))
                ->first();
            if (! $p) {
                continue;
            }
            $at = self::time($item['connectedAt'] ?? null) ?? $this->now;
            if (in_array($p->status, ['invited', 'withdrawn'], true)) {
                $p->update(['status' => 'connected', 'connectedAt' => $at, 'statusNote' => null, 'lockedUntil' => null]);
                LinkedinActivity::log($this->s->usersId, 'invite_accepted', $p->displayName() . ' accepted your connect request',
                    ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);
                $accepted++;
            } elseif ($p->status === 'new') {
                $p->update(['status' => 'skipped', 'connectedAt' => $at, 'statusNote' => 'Connected outside the campaign']);
            }
        }
        if (LinkedinFlows::installed()) {
            // People in a LinkedIn flow who accepted (or were connected already).
            $accepted += (new LinkedinFlowResults($this->s, $this->now))->connections((array) ($r['items'] ?? []));
        }
        if (! empty($payload['manual'])) {
            $this->acceptedCheckPage($payload, count((array) ($r['items'] ?? [])), $accepted, $oldest);
        }
    }

    /** The admin's own follower and connection counts (read_my_stats, 1.8.0): for Studio > Page growth. */
    private function onReadMyStats(LinkedinAgentTask $task, array $payload, array $r): void
    {
        LinkedinMyStats::store($this->s, $r, $this->now);
    }

    /**
     * "Check who accepted": another page of connections while this one was full and
     * still newer than the oldest invite waiting (nobody accepts before being
     * invited); else the result, for the page that asked.
     */
    private function acceptedCheckPage(array $payload, int $read, int $accepted, ?Carbon $oldestRead): void
    {
        $key = LinkedinPlanner::acceptedNowKey($this->s->usersId);
        $count = max(1, (int) ($payload['count'] ?? 40));
        $found = (int) ($payload['found'] ?? 0) + $accepted;
        $total = (int) ($payload['read'] ?? 0) + $read;
        $left = (int) ($payload['pagesLeft'] ?? 1) - 1;
        $oldestWaiting = LinkedinPlanner::waiting($this->s, $this->now)['oldest'];
        $more = $read >= $count && $left > 0 && $oldestWaiting !== null && $oldestRead !== null && $oldestRead->gte(Carbon::parse($oldestWaiting, $this->now->getTimezone()));
        if ($more) {
            Cache::put($key, ['start' => (int) ($payload['start'] ?? 0) + $count, 'pagesLeft' => $left, 'found' => $found, 'read' => $total], now()->addMinutes(30));

            return;
        }
        Cache::forget($key . '-state');
        Cache::put($key . '-result', ['at' => $this->now->format('Y-m-d H:i:s'), 'found' => $found, 'read' => $total,
            'waiting' => LinkedinPlanner::waiting($this->s, $this->now)['count']], now()->addDay());
    }

    private function onCheckReplies(LinkedinAgentTask $task, array $payload, array $r): void
    {
        foreach ((array) ($r['items'] ?? []) as $item) {
            $p = LinkedinProspect::active()->forUser($this->s->usersId)->find((int) ($item['prospectId'] ?? 0));
            if (! $p) {
                continue;
            }
            $conversation = self::str($item['conversationUrn'] ?? null, 255);
            if ($conversation && ! $p->conversationUrn) {
                $p->conversationUrn = $conversation;
            }
            if (! empty($item['replied']) && in_array($p->status, ['messaged', 'followed_up'], true)) {
                $this->markReplied($p, $item);
            }
            $p->save();
        }
    }

    private function markReplied(LinkedinProspect $p, array $item): void
    {
        $p->fill([
            'status' => 'replied',
            'repliedAt' => self::time($item['at'] ?? null) ?? $this->now,
            'replyText' => self::str($item['text'] ?? null, 5000),
            'lockedUntil' => null,
        ]);
        LinkedinActivity::log($this->s->usersId, 'reply_received', $p->displayName() . ' replied to your message',
            ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);
    }

    private function onMessage(LinkedinAgentTask $task, array $payload, array $r): void
    {
        if (($payload['kind'] ?? '') === 'comment') {
            $c = LinkedinComment::active()->forUser($this->s->usersId)->find((int) ($payload['commentId'] ?? 0));
            if ($c) {
                $c->update(['dmStatus' => 'sent', 'dmSentAt' => $this->now, 'lockedUntil' => null]);
                LinkedinActivity::log($this->s->usersId, 'comment_dm_sent', 'Message sent to ' . ($c->authorName ?: 'a commenter'),
                    ['postId' => $c->postId, 'commentId' => $c->id]);
            }

            return;
        }
        $p = $this->prospect($payload);
        if (! $p) {
            return;
        }
        $p->conversationUrn = self::str($r['conversationUrn'] ?? null, 255) ?: $p->conversationUrn;
        $p->lockedUntil = null;
        if (($r['skipped'] ?? null) === 'replied') {
            $this->markReplied($p, ['text' => $r['replyText'] ?? null, 'at' => $r['replyAt'] ?? null]);
            $p->save();

            return;
        }
        $followup = ($payload['step'] ?? '') === 'followup';
        $p->fill($followup
            ? ['status' => 'followed_up', 'followedUpAt' => $this->now]
            : ['status' => 'messaged', 'messagedAt' => $this->now, 'messageText' => (string) ($payload['text'] ?? '')]);
        $p->fill(['attempts' => 0, 'lastError' => null]);
        $p->save();
        LinkedinActivity::log($this->s->usersId, $followup ? 'followup_sent' : 'message_sent',
            ($followup ? 'Follow-up sent to ' : 'Message sent to ') . $p->displayName(), ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);
    }

    private function onWithdraw(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $p = $this->prospect($payload);
        if (! $p) {
            return;
        }
        $p->update(['status' => 'withdrawn', 'statusNote' => 'Withdrawn after ' . (int) $this->s->withdrawAfterDays . ' days without an answer', 'lockedUntil' => null]);
        LinkedinActivity::log($this->s->usersId, 'invite_withdrawn', 'Connect request to ' . $p->displayName() . ' withdrawn',
            ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);
    }

    private function onSyncPosts(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $since = $this->now->copy()->subDays((int) $this->s->commentLookbackDays);
        foreach ((array) ($r['items'] ?? []) as $item) {
            $activity = self::str($item['activityUrn'] ?? null, 120);
            if ($activity === null || ! str_starts_with($activity, 'urn:li:')) {
                continue;
            }
            $post = $this->matchPost($activity, $item);
            $postedAt = self::time($item['postedAt'] ?? null);
            if (! $post) {
                $post = LinkedinPost::create([
                    'usersId' => $this->s->usersId,
                    'source' => 'linkedin',
                    'body' => (string) self::str($item['text'] ?? '', 20000),
                    'status' => 'published',
                    'publishedAt' => $postedAt ?? $this->now,
                    'activityUrn' => $activity,
                    'autoReply' => true,
                    'delete_status' => 'active',
                ]);
            }
            $comments = max(0, (int) ($item['comments'] ?? 0));
            $post->fill([
                'activityUrn' => $activity,
                'socialDetailUrn' => self::str($item['socialDetailUrn'] ?? null, 255) ?: $post->socialDetailUrn,
                'shareUrl' => $post->shareUrl ?: self::url($item['url'] ?? null),
                'reactionsCount' => max(0, (int) ($item['reactions'] ?? 0)),
                'commentsCount' => $comments,
                'repostsCount' => max(0, (int) ($item['reposts'] ?? 0)),
                'impressionsCount' => isset($item['impressions']) ? max(0, (int) $item['impressions']) : $post->impressionsCount,
                'statsSyncedAt' => $this->now,
            ]);
            if ($post->publishedAt === null && $postedAt) {
                $post->publishedAt = $postedAt;
            }
            if ($comments > (int) $post->commentsSeenCount && $post->autoReply && ($post->publishedAt === null || $post->publishedAt->gte($since))) {
                $post->commentsDirty = true;
            }
            $post->save();
        }
    }

    private function matchPost(string $activity, array $item): ?LinkedinPost
    {
        $mine = LinkedinPost::active()->forUser($this->s->usersId);
        if ($post = (clone $mine)->where('activityUrn', $activity)->first()) {
            return $post;
        }
        $urns = array_values(array_filter([self::str($item['shareUrn'] ?? null, 120), self::str($item['ugcPostUrn'] ?? null, 120)]));
        if ($urns !== [] && ($post = (clone $mine)->whereIn('postUrn', $urns)->first())) {
            return $post;
        }
        // A post published from here before its feed id was known: the same opening words, within two days.
        $text = self::opening((string) ($item['text'] ?? ''));
        $postedAt = self::time($item['postedAt'] ?? null);
        if ($text === '' || ! $postedAt) {
            return null;
        }
        $candidates = (clone $mine)->where('source', 'axis')->where('status', 'published')->whereNull('activityUrn')
            ->whereBetween('publishedAt', [$postedAt->copy()->subDays(2), $postedAt->copy()->addDays(2)])->get();

        return $candidates->first(fn (LinkedinPost $p) => self::opening($p->body) === $text);
    }

    private static function opening(string $text): string
    {
        return mb_strtolower(mb_substr(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)), 0, 60));
    }

    private function onFetchComments(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $post = LinkedinPost::active()->forUser($this->s->usersId)->find((int) ($payload['postId'] ?? 0));
        if (! $post) {
            return;
        }
        $items = is_array($r['items'] ?? null) ? $r['items'] : [];
        (new LinkedinReplyEngine($this->s))->ingest($post, $items);
        $post->update(['commentsDirty' => false, 'commentsSeenCount' => max((int) $post->commentsCount, count($items))]);
    }

    /**
     * A page of the admin's connections list (read_contacts): kept as contacts,
     * and the next page is asked for next time; a short page is the end of
     * the list, so the next pass starts from the top again.
     */
    private function onReadContacts(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $items = (array) ($r['items'] ?? []);
        LinkedinContact::remember($this->s, $items);
        $start = max(0, (int) ($payload['start'] ?? 0));
        $count = max(1, (int) ($payload['count'] ?? 40));
        if (count($items) < $count) {
            $this->s->contactsStart = 0;
            $this->s->contactsSyncedAt = $this->now;
        } else {
            $this->s->contactsStart = $start + $count;
        }
    }

    /**
     * Posts by connections read from the home feed (read_feed): each author is
     * kept as a contact, and their post becomes a comment to write unless they
     * were commented on (or have a comment waiting) in the last ten days. A
     * campaign person follows their campaign: none if it does not comment.
     */
    private function onReadFeed(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $max = max(1, (int) ($payload['max'] ?? LinkedinPlanner::FEED_POSTS_PER_READ));
        $rest = $this->now->copy()->subDays(10);
        $made = 0;
        foreach ((array) ($r['items'] ?? []) as $item) {
            if ($made >= $max || ! is_array($item)) {
                break;
            }
            $profileId = self::profileId($item['profileId'] ?? null);
            if ($profileId === null || $profileId === $this->s->meProfileId) {
                continue;
            }
            $name = trim((string) self::str($item['authorName'] ?? null, 200));
            $first = (string) strtok($name, ' ');
            LinkedinContact::remember($this->s, [[
                'profileId' => $profileId, 'publicId' => $item['publicId'] ?? null, 'firstName' => $first,
                'lastName' => trim(mb_substr($name, mb_strlen($first))), 'headline' => $item['authorHeadline'] ?? null,
            ]]);
            if (LinkedinFlows::isLeftToFlow($this->s->usersId, $profileId)) {
                // In a LinkedIn flow that does its own commenting: the flow decides when (and whether) to comment.
                continue;
            }
            $prospect = LinkedinProspect::active()->forUser($this->s->usersId)->where('profileId', $profileId)->first();
            if ($prospect && ($prospect->campaign?->engageMode ?? 'off') === 'off') {
                continue;
            }
            $person = $prospect ?: LinkedinContact::active()->forUser($this->s->usersId)->where('profileId', $profileId)->first();
            if (! $person || ($person->lastEngagedAt && $person->lastEngagedAt->gt($rest))) {
                continue;
            }
            $recent = LinkedinEngagement::where('usersId', $this->s->usersId)->where('created_at', '>=', $rest)
                ->where($prospect ? 'prospectId' : 'contactId', $person->id)->whereIn('status', ['held', 'queued', 'commented'])->exists();
            if ($recent) {
                continue;
            }
            if (LinkedinEngage::choose($this->s, $person, [$item])) {
                $made++;
            }
        }
    }

    private function onFetchProfilePosts(LinkedinAgentTask $task, array $payload, array $r): void
    {
        if (! empty($payload['contactId'])) {
            $c = LinkedinContact::active()->forUser($this->s->usersId)->find((int) $payload['contactId']);
            if ($c) {
                $c->update(['postsCheckedAt' => $this->now, 'lockedUntil' => null]);
                LinkedinEngage::choose($this->s, $c, is_array($r['items'] ?? null) ? $r['items'] : []);
            }

            return;
        }
        $p = $this->prospect($payload);
        if (! $p) {
            return;
        }
        $p->update(['postsCheckedAt' => $this->now, 'lockedUntil' => null]);
        LinkedinEngage::choose($this->s, $p, is_array($r['items'] ?? null) ? $r['items'] : []);
    }

    private function onCommentPost(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->find((int) ($payload['engagementId'] ?? 0));
        if (! $e) {
            return;
        }
        $e->update([
            'status' => 'commented',
            'commentedAt' => $this->now,
            // looked at again later for replies under the comment (LinkedinEngageReplies)
            'repliesCheckAt' => LinkedinEngageReplies::firstCheck($this->now),
            'repliesMissed' => 0,
            'commentUrn' => self::str($r['commentUrn'] ?? null, 255),
            'liked' => ! empty($r['liked']),
            'attempts' => 0,
            'lastError' => null,
            'lockedUntil' => null,
        ]);
        if ($e->prospectId) {
            LinkedinProspect::where('id', $e->prospectId)->update(['lastEngagedAt' => $this->now]);
        }
        if ($e->contactId) {
            LinkedinContact::where('id', $e->contactId)->update(['lastEngagedAt' => $this->now]);
        }
        LinkedinActivity::log($this->s->usersId, 'post_commented', 'Commented on ' . ($e->authorName ?: 'a prospect') . '\'s post',
            ['campaignId' => $e->campaignId, 'prospectId' => $e->prospectId], ['liked' => ! empty($r['liked'])]);
    }

    /**
     * The thread under the admin's comment on someone's post (engage_replies): new replies are
     * kept to be answered; the next look is planned (less often as the comment gets older).
     * A post where the comment was not found MAX_MISSED times in a row is no longer looked at.
     */
    private function onEngageReplies(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->find((int) ($payload['engagementId'] ?? 0));
        if (! $e) {
            return;
        }
        $found = ! empty($r['found']);
        $update = ['repliesCheckedAt' => $this->now, 'repliesChecks' => (int) $e->repliesChecks + 1, 'lockedUntil' => null];
        if ($found) {
            $mine = LinkedinEngageReplies::commentUrn($r['commentUrn'] ?? null);
            if ($mine && ! $e->commentUrn) {
                $e->commentUrn = $mine;
                $update['commentUrn'] = $mine;
            }
            LinkedinEngageReplies::ingest($this->s, $e, is_array($r['items'] ?? null) ? $r['items'] : [], $mine);
            $update['repliesMissed'] = 0;
            $update['replyCount'] = LinkedinEngageReply::active()->where('engagementId', $e->id)->count();
            $update['repliesCheckAt'] = LinkedinEngageReplies::nextCheck($e, $this->now);
        } else {
            $update['repliesMissed'] = (int) $e->repliesMissed + 1;
            $update['repliesCheckAt'] = $update['repliesMissed'] >= LinkedinEngageReplies::MAX_MISSED ? null : LinkedinEngageReplies::nextCheck($e, $this->now);
        }
        $e->update($update);
    }

    /** An answer (and a like) on a reply under the admin's comment went out. */
    private function onEngageReply(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $row = LinkedinEngageReply::active()->forUser($this->s->usersId)->find((int) ($payload['replyId'] ?? 0));
        if (! $row) {
            return;
        }
        $liked = ! empty($r['liked']);
        // The extension found an answer of yours under theirs already (written by hand on LinkedIn).
        $byHand = ($r['skipped'] ?? null) === 'answered';
        $row->update([
            'status' => 'replied',
            'answeredAt' => $this->now,
            'answerUrn' => self::str($r['replyUrn'] ?? null, 255),
            'liked' => $liked,
            'statusNote' => $byHand ? 'You had already answered them on LinkedIn' . ($liked ? '; liked their reply' : '')
                : ($row->likeOnly ? ($liked ? 'Liked' : 'Their reply could not be liked') : ($liked ? $row->statusNote : 'Answered; their reply could not be liked')),
            'attempts' => 0,
            'lastError' => null,
            'lockedUntil' => null,
        ]);
        $e = LinkedinEngagement::find($row->engagementId);
        if ($e) {
            LinkedinEngageReplies::checkSoon($e, $this->now);
        }
        if (! $row->likeOnly) {
            LinkedinActivity::log($this->s->usersId, 'engage_replied', 'Answered ' . ($row->authorName ?: 'a reply') . ' under your comment on '
                . (($e?->authorName) ?: 'a') . '\'s post', ['campaignId' => $e?->campaignId, 'prospectId' => $e?->prospectId], ['replyId' => $row->id, 'liked' => $liked]);
        }
    }

    private function onReplyComment(LinkedinAgentTask $task, array $payload, array $r): void
    {
        $c = LinkedinComment::active()->forUser($this->s->usersId)->find((int) ($payload['commentId'] ?? 0));
        if (! $c) {
            return;
        }
        $c->update([
            'status' => 'replied',
            'repliedAt' => $this->now,
            'replyUrn' => self::str($r['replyUrn'] ?? null, 255),
            'dmStatus' => ($c->dmText && $c->dmStatus === null) ? 'queued' : $c->dmStatus,
            'attempts' => 0,
            'lastError' => null,
            'lockedUntil' => null,
        ]);
        LinkedinActivity::log($this->s->usersId, 'comment_replied', 'Replied to ' . ($c->authorName ?: 'a comment'), ['postId' => $c->postId, 'commentId' => $c->id]);
    }

    // ------------------------------------------------------------------
    // Failures
    // ------------------------------------------------------------------

    /**
     * Why connect requests rest after LinkedIn's "too many requests" (shown under "Paused until" in
     * Settings). 1.6.0 on, the extension has also tried the Connect button on their profile page:
     * either LinkedIn refused that too, or the extension could not finish it there (what it saw is
     * passed on, so it can be fixed; 2026-12-02 the invite box sat in a shadow root it did not see).
     */
    private function inviteRestReason(string $message): string
    {
        if (! LinkedinPlanner::invitesFromProfilePage($this->s)) {
            return 'LinkedIn said too many requests to a connect request; resting for six hours. Extension ' . LinkedinPlanner::INVITE_PAGE_VERSION
                . ' then presses Connect on their profile page instead: update it in Settings, then press Resume now.';
        }
        if (preg_match('/Connect button was refused too: "([^"]*)/u', $message, $m)) {
            return Str::limit('LinkedIn refused the connect request both ways (its request, then the Connect button on their profile page: "' . trim($m[1]) . '"); resting for six hours.', 250);
        }
        if (preg_match('/From their profile page: (.+?)\.?(?:\s+LinkedIn says:.*)?$/su', $message, $m)) {
            return Str::limit('LinkedIn said too many requests. Their profile page did not work either: ' . trim($m[1]), 250);
        }

        return 'LinkedIn refused the connect request both ways (its request and the Connect button on their profile page); resting for six hours.';
    }

    private function onError(LinkedinAgentTask $task, array $payload, string $code, string $message): void
    {
        if ($task->type === 'check_connections' && ! empty($payload['manual'])) {
            // "Check who accepted" ends here: the page that asked shows why.
            $key = LinkedinPlanner::acceptedNowKey($this->s->usersId);
            Cache::forget($key . '-state');
            Cache::put($key . '-result', ['at' => $this->now->format('Y-m-d H:i:s'), 'error' => Str::limit($message, 250),
                'found' => (int) ($payload['found'] ?? 0), 'read' => (int) ($payload['read'] ?? 0)], now()->addDay());
        }
        $this->s->agentState = 'error';
        $this->s->agentMessage = Str::limit((LinkedinAgentTask::TYPES[$task->type] ?? $task->type) . ': ' . $message, 250);

        if (isset(self::PAUSES[$code])) {
            [$minutes, $reason] = self::PAUSES[$code];
            if ($code === 'rate_limited' && $task->type === 'invite') {
                $reason = $this->inviteRestReason($message);
            }
            $this->s->agentState = in_array($code, ['logged_out', 'challenge'], true) ? $code : 'error';
            $this->s->pausedUntil = $this->now->copy()->addMinutes($minutes);
            $this->s->pauseReason = $reason;
            $this->unlock($task);
            if (LinkedinFlowResults::handles($task)) {
                (new LinkedinFlowResults($this->s, $this->now))->paused($task);
            }
            LinkedinActivity::log($this->s->usersId, 'paused', $reason, [], ['code' => $code, 'task' => $task->type]);

            return;
        }
        if (LinkedinFlowResults::handles($task)) {
            // A LinkedIn flow's step: settled there (a write whose answer was lost is never sent again).
            (new LinkedinFlowResults($this->s, $this->now))->failed($task, $code, $message);

            return;
        }
        if ($task->type === 'read_my_stats') {
            LinkedinMyStats::failed($this->s, $message, $this->now);

            return;
        }

        // A write LinkedIn answered unclearly (5xx, no readable answer) most likely went through:
        // LinkedIn's comment endpoint, for one, fails *after* creating the comment. Never sent twice.
        if ($code === 'write_unknown' && in_array($task->type, ['message', 'reply_comment', 'comment_post', 'engage_reply'], true)) {
            $this->unclearWrite($task, $payload, $message);

            return;
        }
        if ($task->type === 'invite' && ($p = $this->prospect($payload))) {
            $this->inviteFailed($p, $payload, $code, $message);

            return;
        }
        if ($task->type === 'withdraw' && ($p = $this->prospect($payload))) {
            $this->withdrawFailed($p, $code, $message);

            return;
        }
        if ($task->type === 'reply_comment' && ($c = LinkedinComment::find((int) ($payload['commentId'] ?? 0)))) {
            $this->countFailure($c, $code === 'not_found' ? 'skipped' : null, $code === 'not_found' ? 'The comment is gone from LinkedIn' : null, $message);

            return;
        }
        if ($task->type === 'comment_post' && ($e = LinkedinEngagement::find((int) ($payload['engagementId'] ?? 0)))) {
            $gone = in_array($code, ['not_found', 'cannot_comment'], true);
            // Extension 1.5.0+ types the comment into LinkedIn's own comment box on the post's page, as the
            // admin does by hand; a refusal there is about the words (or the account), not how it was sent.
            $note = match (true) {
                $code === 'not_found' => 'The post is gone from LinkedIn',
                str_contains($message, 'even from its own comment box') => 'LinkedIn refused it even from its own comment box, so it is likely the words: change the comment, then press Comment now.',
                default => 'LinkedIn would not take a comment on this post. Extension ' . LinkedinExtension::version() . ' types comments into LinkedIn\'s own comment box, as you do: update it in Settings, then press Comment now.',
            };
            $this->countFailure($e, $gone ? 'skipped' : null, $gone ? Str::limit($note, 250) : null, $message);

            return;
        }
        if ($task->type === 'engage_reply' && ($row = LinkedinEngageReply::find((int) ($payload['replyId'] ?? 0)))) {
            $gone = $code === 'not_found';
            $this->countFailure($row, $gone ? 'skipped' : null, $gone ? 'Their reply (or your comment) is gone from LinkedIn' : null, $message);
            if (! $gone && $row->fresh()->status === 'failed') {
                $row->update(['statusNote' => 'Could not be answered after ' . self::MAX_ATTEMPTS . ' tries: answer it on LinkedIn, or press Reply now to try again']);
            }

            return;
        }
        if ($task->type === 'engage_replies' && ($e = LinkedinEngagement::find((int) ($payload['engagementId'] ?? 0)))) {
            // Looked at again later; a post that keeps failing is let go like one where the comment is not found.
            $missed = (int) $e->repliesMissed + 1;
            $e->update(['lockedUntil' => null, 'repliesMissed' => $missed, 'repliesCheckedAt' => $this->now,
                'repliesCheckAt' => $missed >= LinkedinEngageReplies::MAX_MISSED ? null : LinkedinEngageReplies::nextCheck($e, $this->now)]);
            LinkedinActivity::log($this->s->usersId, 'error', Str::limit('Looking for replies to your comment failed: ' . $message, 250), [], ['code' => $code]);

            return;
        }
        if ($task->type === 'fetch_profile_posts' && ! empty($payload['contactId'])) {
            LinkedinContact::where('id', (int) $payload['contactId'])->where('usersId', $this->s->usersId)->update(['postsCheckedAt' => $this->now, 'lockedUntil' => null]);

            return;
        }
        if ($task->type === 'fetch_profile_posts' && ($p = $this->prospect($payload))) {
            // Not this person again for a few days.
            $p->update(['postsCheckedAt' => $this->now, 'lockedUntil' => null]);

            return;
        }
        if ($task->type === 'message' && ($payload['kind'] ?? '') === 'comment' && ($c = LinkedinComment::find((int) ($payload['commentId'] ?? 0)))) {
            $final = in_array($code, ['not_connected', 'not_found'], true) || $c->attempts + 1 >= self::MAX_ATTEMPTS;
            $c->update(['dmStatus' => $final ? ($code === 'not_connected' ? 'skipped' : 'failed') : 'queued', 'attempts' => $c->attempts + 1,
                'lastError' => Str::limit($code === 'not_connected' ? 'Not a 1st-degree connection, so no message was sent' : $message, 480), 'lockedUntil' => null]);

            return;
        }
        if ($task->type === 'message' && ($payload['step'] ?? '') === 'followup' && ($p = $this->prospect($payload))) {
            // A follow-up that cannot go is dropped after a few tries; the person stays "messaged".
            $attempts = (int) $p->attempts + 1;
            $p->update(['attempts' => $attempts, 'lastError' => Str::limit($message, 480), 'lockedUntil' => null]
                + ($attempts >= self::MAX_ATTEMPTS ? ['followedUpAt' => $this->now, 'statusNote' => Str::limit('Follow-up not sent: ' . $message, 250)] : []));

            return;
        }
        if ($task->type === 'message' && ($p = $this->prospect($payload))) {
            $this->countFailure($p, in_array($code, ['not_connected', 'not_found'], true) ? 'failed' : null, null, $message);

            return;
        }
        if ($task->type === 'search' && $code === 'unsupported_search' && ($campaign = LinkedinCampaign::find((int) ($payload['campaignId'] ?? 0)))) {
            // The search stops (a flow's other sources go on); saving the flow with a search that works starts it again.
            $campaign->update(['status' => 'paused']);
            LinkedinActivity::log($this->s->usersId, 'error', Str::limit(($campaign->flowId ? 'The LinkedIn search of the flow "' . $campaign->name . '" stopped: ' : 'Campaign "' . $campaign->name . '" paused: ') . $message, 250),
                ['campaignId' => $campaign->id], ['code' => $code]);

            return;
        }
        if ($task->type === 'fetch_comments' && ($post = LinkedinPost::find((int) ($payload['postId'] ?? 0)))) {
            // Tried again when the next post check sees more comments than were read.
            $post->update(['commentsDirty' => false]);
        }
        $this->unlock($task);
        LinkedinActivity::log($this->s->usersId, 'error', Str::limit((LinkedinAgentTask::TYPES[$task->type] ?? $task->type) . ' failed: ' . $message, 250), [], ['code' => $code]);
    }

    private function inviteFailed(LinkedinProspect $p, array $payload, string $code, string $message): void
    {
        switch ($code) {
            case 'invite_limit':
                $this->s->invitesPausedUntil = $this->now->copy()->addDays(3);
                $p->update(['lockedUntil' => null]);
                LinkedinActivity::log($this->s->usersId, 'paused', 'LinkedIn\'s weekly connect-request limit was reached; requests resume in three days.', [], ['code' => $code]);

                return;
            case 'note_not_allowed':
                $campaign = LinkedinCampaign::find($p->campaignId);
                $this->s->notesBlockedUntil = $this->now->copy()->addDays(7);
                $p->update($campaign && $campaign->sendWithoutNote
                    ? ['lastError' => 'note_not_allowed: LinkedIn did not accept a note; sending without one', 'lockedUntil' => null]
                    : ['status' => 'skipped', 'statusNote' => 'LinkedIn did not accept a note and the campaign sends none without it', 'lockedUntil' => null]);

                return;
            case 'already_invited':
                $p->update(['status' => 'invited', 'invitedAt' => $p->invitedAt ?? $this->now, 'statusNote' => 'A connect request was already pending', 'lockedUntil' => null]);

                return;
            case 'already_connected':
                $p->update(['status' => 'skipped', 'connectedAt' => $this->now, 'statusNote' => 'Already a connection', 'lockedUntil' => null]);

                return;
            case 'not_found':
            case 'cannot_invite':
                $p->update(['status' => 'skipped', 'statusNote' => Str::limit($code === 'not_found' ? 'The profile could not be found' : 'LinkedIn does not allow a connect request to this person (' . $message . ')', 250), 'lockedUntil' => null]);

                return;
        }
        $this->countFailure($p, null, null, $message);
    }

    /** A message or comment reply whose outcome LinkedIn left unclear: recorded as sent, with a note to check. */
    private function unclearWrite(LinkedinAgentTask $task, array $payload, string $message): void
    {
        $note = 'LinkedIn\'s answer was unclear; it most likely went through. Check on LinkedIn.';
        $handler = ['reply_comment' => 'onReplyComment', 'comment_post' => 'onCommentPost', 'engage_reply' => 'onEngageReply'][$task->type] ?? 'onMessage';
        $this->{$handler}($task, $payload, []);
        if ($task->type === 'comment_post') {
            LinkedinEngagement::where('id', (int) ($payload['engagementId'] ?? 0))->update(['lastError' => $note]);
        } elseif ($task->type === 'engage_reply') {
            LinkedinEngageReply::where('id', (int) ($payload['replyId'] ?? 0))->update(['lastError' => $note]);
        } elseif ($task->type === 'reply_comment' || ($payload['kind'] ?? '') === 'comment') {
            LinkedinComment::where('id', (int) ($payload['commentId'] ?? 0))->update(['lastError' => $note]);
        } else {
            LinkedinProspect::where('id', (int) ($payload['prospectId'] ?? 0))->update(['statusNote' => $note]);
        }
        $this->s->agentState = 'ok';
        $this->s->agentMessage = null;
    }

    private function withdrawFailed(LinkedinProspect $p, string $code, string $message): void
    {
        if ($code === 'already_connected') {
            // They accepted after all.
            $p->update(['status' => 'connected', 'connectedAt' => $p->connectedAt ?? $this->now, 'statusNote' => null, 'lockedUntil' => null]);
            LinkedinActivity::log($this->s->usersId, 'invite_accepted', $p->displayName() . ' accepted your connect request',
                ['campaignId' => $p->campaignId, 'prospectId' => $p->id]);

            return;
        }
        if ($code === 'not_found') {
            $p->update(['status' => 'withdrawn', 'statusNote' => 'No pending request was found (it may have been withdrawn on LinkedIn)', 'lockedUntil' => null]);

            return;
        }
        $attempts = (int) $p->attempts + 1;
        $p->update(['attempts' => $attempts, 'lastError' => Str::limit($message, 480), 'lockedUntil' => null]
            + ($attempts >= self::MAX_ATTEMPTS ? ['statusNote' => 'Could not withdraw automatically; withdraw it on LinkedIn if you like'] : []));
    }

    /** One more failed try; the row is given up (status $final, or failed) after MAX_ATTEMPTS or at once when $final is set. */
    private function countFailure($row, ?string $final, ?string $note, string $message): void
    {
        $attempts = (int) $row->attempts + 1;
        $status = $final ?? ($attempts >= self::MAX_ATTEMPTS ? 'failed' : $row->status);
        $update = ['attempts' => $attempts, 'lastError' => Str::limit($message, 480), 'lockedUntil' => null, 'status' => $status];
        if ($note !== null) {
            $update['statusNote'] = $note;
        }
        $row->update($update);
    }

    private function unlock(LinkedinAgentTask $task): void
    {
        if ($task->subjectType === 'prospect') {
            LinkedinProspect::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'comment') {
            LinkedinComment::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'engagement') {
            LinkedinEngagement::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'contact') {
            LinkedinContact::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'engage_reply') {
            LinkedinEngageReply::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        }
    }

    private function prospect(array $payload): ?LinkedinProspect
    {
        return LinkedinProspect::active()->forUser($this->s->usersId)->find((int) ($payload['prospectId'] ?? 0));
    }

    private function excluded(array $words, string $text): ?string
    {
        $text = mb_strtolower($text);
        foreach ($words as $word) {
            if ($word !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $text)) {
                return $word;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Reading what the extension sends (every value is untrusted)
    // ------------------------------------------------------------------

    /** LinkedIn's member id: "ACoAA..." (also accepted inside an urn). */
    public static function profileId($value): ?string
    {
        $value = trim((string) $value);
        if (preg_match('/(?:fsd_profile|fs_miniProfile|member|fs_profile):([A-Za-z0-9_-]{10,64})/', $value, $m)) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{10,64}$/', $value) ? $value : null;
    }

    public static function str($value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    public static function url($value): ?string
    {
        $value = self::str($value, 2000);
        if ($value === null || ! preg_match('#^https://#i', $value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
    }

    /** F, S or O from "DISTANCE_2", "2nd", "S" ... */
    public static function distance($value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return match (true) {
            in_array($value, ['F', '1', '1ST', 'DISTANCE_1', 'FIRST_DEGREE', 'SELF'], true) => 'F',
            in_array($value, ['S', '2', '2ND', 'DISTANCE_2', 'SECOND_DEGREE'], true) => 'S',
            in_array($value, ['O', '3', '3RD', '3RD+', 'DISTANCE_3', 'THIRD_DEGREE', 'OUT_OF_NETWORK'], true) => 'O',
            default => null,
        };
    }

    /** Milliseconds or seconds since 1970, or an ISO date, as Manila time. */
    public static function time($value): ?Carbon
    {
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }
        try {
            if (is_numeric($value)) {
                $n = (float) $value;
                $at = $n > 100000000000 ? Carbon::createFromTimestampMs((int) $n, LinkedinSetting::TZ) : Carbon::createFromTimestamp((int) $n, LinkedinSetting::TZ);
            } else {
                $at = Carbon::parse((string) $value)->setTimezone(LinkedinSetting::TZ);
            }
        } catch (\Throwable $e) {
            return null;
        }
        // Nothing from before LinkedIn existed or from the future.
        if ($at->year < 2003 || $at->gt(LinkedinSetting::now()->addDay())) {
            return null;
        }

        return $at;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} first, last and full name */
    private static function names(array $item): array
    {
        $first = self::str($item['firstName'] ?? null, 100);
        $last = self::str($item['lastName'] ?? null, 100);
        $full = self::str($item['name'] ?? null, 200);
        if ($full === null && ($first || $last)) {
            $full = trim($first . ' ' . $last);
        }
        if ($first === null && $full !== null) {
            $clean = trim((string) preg_split('/,|\s[|(]/u', $full)[0]);
            $parts = preg_split('/\s+/u', $clean) ?: [];
            $first = $parts[0] ?? null;
            $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : null;
        }

        return [$first, $last, $full];
    }
}
