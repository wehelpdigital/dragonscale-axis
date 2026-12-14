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
use App\Services\Linkedin\Flows\LinkedinFlowPlanner;
use App\Services\Linkedin\Flows\LinkedinFlowResults;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Decides the extension's next step. Called each time the extension asks
 * (POST /api/linkedin/v1/next); answers either one task or how long to wait.
 *
 * One step at a time, inside the admin's active hours, with a random pause
 * after every step that changes something on LinkedIn, and never past the
 * daily and weekly limits. Order: replies to comments and messages to people
 * who just connected first (they are time-sensitive), then the read-only
 * checks, then follow-ups, new connect requests, more searching, and last,
 * withdrawing old requests nobody answered.
 */
class LinkedinPlanner
{
    /** A campaign searches again once fewer than this many people are waiting. */
    private const QUEUE_LOW = 10;

    /** Pages of newest connections "Check who accepted" may read (40 each), newest first. */
    public const ACCEPTED_NOW_PAGES = 5;

    /** How many target customers "Check posts now" (the comment flow's page) looks at. */
    public const ENGAGE_NOW_PROFILES = 5;

    /** The first extension version that can page through the connections list (read_contacts). */
    public const CONTACTS_VERSION = '1.2.0';

    /** Connections read per page, and pages a day at most. */
    public const CONTACTS_PAGE = 40;

    public const CONTACT_PAGES_A_DAY = 5;

    /** The first extension version that can read the home feed (read_feed); 1.3.0 could read the page before the feed had opened. */
    public const FEED_VERSION = '1.3.1';

    /** Feed reads a day at most, minutes between two, and posts kept from one read. */
    public const FEED_READS_A_DAY = 8;

    public const FEED_GAP_MINUTES = 30;

    public const FEED_POSTS_PER_READ = 6;

    /**
     * The first extension version that, when LinkedIn answers a connect request with "too many
     * requests", presses the Connect button on the person's profile page instead (a tab opened for it).
     */
    public const INVITE_PAGE_VERSION = '1.6.0';

    public static function invitesFromProfilePage(LinkedinSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::INVITE_PAGE_VERSION, '>=');
    }

    private LinkedinSetting $s;

    private Carbon $now;

    /** @return array{task: ?array, wait: int, message: string} */
    public function next(LinkedinSetting $settings): array
    {
        $this->s = $settings;
        $this->now = LinkedinSetting::now();
        $this->expireLeases();

        if (LinkedinAgentTask::active()->forUser($this->s->usersId)->where('status', 'leased')->exists()) {
            return $this->wait(45, 'The extension is still doing the last step.');
        }
        if ($this->s->pausedUntil && $this->s->pausedUntil->gt($this->now)) {
            return $this->wait(min(900, max(60, $this->now->diffInSeconds($this->s->pausedUntil))),
                'Paused until ' . $this->s->pausedUntil->format('M j, g:i A') . ($this->s->pauseReason ? ': ' . $this->s->pauseReason : '.'));
        }
        // "Search now" on a search flow: one search page at once, whatever the hours and switches (it only reads).
        if (Cache::has(self::searchNowKey($this->s->usersId))) {
            if ($this->needsWhoami()) {
                return $this->lease('whoami', []);
            }
            $campaignId = (int) Cache::pull(self::searchNowKey($this->s->usersId));
            if ($task = $this->searchNow($campaignId)) {
                return $task;
            }
        }
        // "Check who accepted" (Flows, Prospects): the newest connections at once, page after page until
        // they are older than the oldest invite still waiting, whatever the hours and switches (it only reads).
        $acceptedKey = self::acceptedNowKey($this->s->usersId);
        if (is_array($ask = Cache::get($acceptedKey))) {
            if ($this->needsWhoami()) {
                return $this->lease('whoami', []);
            }
            Cache::forget($acceptedKey);
            $this->s->update(['lastConnectionsCheckAt' => $this->now]);

            return $this->lease('check_connections', ['count' => 40, 'start' => max(0, (int) ($ask['start'] ?? 0)), 'manual' => true,
                'pagesLeft' => max(1, (int) ($ask['pagesLeft'] ?? 1)), 'found' => (int) ($ask['found'] ?? 0), 'read' => (int) ($ask['read'] ?? 0)]);
        }
        // "Comment now" on one comment (the comment flow, Review): at the next step, whatever the hours and today's plan.
        $commentNowKey = self::commentNowKey($this->s->usersId);
        if (Cache::has($commentNowKey)) {
            if ($this->needsWhoami()) {
                return $this->lease('whoami', []);
            }
            if ($this->s->nextActionAt && $this->s->nextActionAt->gt($this->now)) {
                return $this->wait(max(30, (int) $this->now->diffInSeconds($this->s->nextActionAt)), 'Pausing between steps.');
            }
            $e = LinkedinEngagement::active()->forUser($this->s->usersId)->where('status', 'queued')->unlocked()->find((int) Cache::pull($commentNowKey));
            if ($e && trim((string) $e->commentText) !== '') {
                return $this->leaseComment($e);
            }
        }
        // "Reply now" on a reply to one of the comment flow's comments, and "Check replies now" on a
        // comment: at the next step, whatever the hours and today's plan.
        if ($task = $this->engageRepliesNow()) {
            return $task;
        }
        // "Check posts now" on the comment flow: a few target customers' recent posts, one per step at the
        // usual pause, whatever the hours and today's plan (it only reads; comments still wait for their times).
        $engageNowKey = self::engageNowKey($this->s->usersId);
        if (($left = (int) Cache::get($engageNowKey, 0)) > 0) {
            if ($this->needsWhoami()) {
                return $this->lease('whoami', []);
            }
            if ($this->s->nextActionAt && $this->s->nextActionAt->gt($this->now)) {
                return $this->wait(max(30, (int) $this->now->diffInSeconds($this->s->nextActionAt)), 'Pausing between steps.');
            }
            $task = $this->findPostToComment(true);
            // Reading a page of connections first does not use up one of the people asked for.
            if ($task && ($task['task']['type'] ?? '') === 'read_contacts') {
                Cache::put($engageNowKey, $left, now()->addHour());
            } else {
                $task && $left > 1 ? Cache::put($engageNowKey, $left - 1, now()->addHour()) : Cache::forget($engageNowKey);
            }
            if ($task) {
                return $task;
            }
        }
        // Since 2026-12-15 finding people, connect requests, messages, follow-ups and withdrawals run only
        // through people flows, and Engage only while the comment flow is on (engageEnabled follows it).
        $flowsOn = LinkedinFlows::anyOn($this->s->usersId);
        if (! $this->s->commentsEnabled && ! $this->s->engageEnabled && ! $flowsOn) {
            if ($this->needsWhoami()) {
                return $this->lease('whoami', []);
            }
            // The follower count for Studio > Page growth is still read once a day (inside the active hours).
            if ($this->s->withinActiveHours($this->now) && ! ($this->s->nextActionAt && $this->s->nextActionAt->gt($this->now)) && ($task = $this->myStats())) {
                return $task;
            }

            return $this->wait(600, 'Comment replies and every LinkedIn flow are switched off.');
        }
        if (! $this->s->withinActiveHours($this->now)) {
            return $this->wait(min(1800, $this->s->secondsUntilActive($this->now)), 'Outside your active hours.');
        }
        if ($this->needsWhoami()) {
            return $this->lease('whoami', []);
        }
        if ($this->s->nextActionAt && $this->s->nextActionAt->gt($this->now)) {
            return $this->wait(max(30, $this->now->diffInSeconds($this->s->nextActionAt)), 'Pausing between steps.');
        }

        $steps = [fn () => $this->myStats()];
        if ($this->s->commentsEnabled) {
            $steps[] = fn () => $this->replyToComment();
        }
        if (LinkedinEngageReplies::on($this->s)) {
            $steps[] = fn () => $this->answerEngageReply();
        }
        if ($flowsOn) {
            // LinkedIn flows (LinkedIn > Flows): their checks, then their steps, inside the same limits.
            $flows = new LinkedinFlowPlanner($this->s, $this->now, fn (string $type, array $payload, ?string $subjectType = null, ?int $subjectId = null) => $this->lease($type, $payload, $subjectType, $subjectId));
            $steps[] = fn () => $flows->checks();
            $steps[] = fn () => $flows->writes();
        }
        if ($this->s->commentsEnabled) {
            if ($this->messagesOn()) {
                $steps[] = fn () => $this->messageCommenter();
            }
        }
        if ($this->s->commentsEnabled) {
            $steps[] = fn () => $this->syncPosts();
            $steps[] = fn () => $this->fetchComments();
        }
        if ($this->s->engageEnabled) {
            $steps[] = fn () => $this->commentOnPost();
            if (LinkedinEngageReplies::on($this->s)) {
                $steps[] = fn () => $this->checkEngageReplies();
            }
            $steps[] = fn () => $this->findPostToComment();
        }
        if ($flowsOn) {
            // A search flow's LinkedIn search: the next page when its found people run low.
            $steps[] = fn () => $this->search();
        }
        foreach ($steps as $step) {
            if ($task = $step()) {
                return $task;
            }
        }

        return $this->wait(random_int(180, 360), 'Nothing to do right now.');
    }

    /** What is left of today's (and this week's) limits, for the dashboard. */
    public static function usage(LinkedinSetting $s): array
    {
        $now = LinkedinSetting::now();
        $today = $now->copy()->startOfDay();
        $id = $s->usersId;

        return [
            'invitesToday' => LinkedinActivity::countSince($id, ['invite_sent'], $today),
            'invitesWeek' => LinkedinActivity::countSince($id, ['invite_sent'], LinkedinDailyPlan::weekStart($now)),
            'messagesToday' => LinkedinActivity::countSince($id, ['message_sent', 'followup_sent', 'comment_dm_sent'], $today),
            // replies to comments on the admin's posts, and answers to replies under the admin's Engage comments
            'repliesToday' => LinkedinActivity::countSince($id, ['comment_replied', 'engage_replied'], $today),
            // Every search page asked for today, read or not, so a search that keeps failing cannot run all day.
            'searchesToday' => LinkedinAgentTask::active()->forUser($id)->where('type', 'search')->where('leasedAt', '>=', $today)->count(),
            'withdrawsToday' => LinkedinActivity::countSince($id, ['invite_withdrawn'], $today),
            'commentsToday' => LinkedinActivity::countSince($id, ['post_commented'], $today),
            'postChecksToday' => LinkedinAgentTask::active()->forUser($id)->where('type', 'fetch_profile_posts')->where('leasedAt', '>=', $today)->count(),
            'contactPagesToday' => LinkedinAgentTask::active()->forUser($id)->where('type', 'read_contacts')->where('leasedAt', '>=', $today)->count(),
            'feedReadsToday' => LinkedinAgentTask::active()->forUser($id)->where('type', 'read_feed')->where('leasedAt', '>=', $today)->count(),
            'replyChecksToday' => LinkedinAgentTask::active()->forUser($id)->where('type', 'engage_replies')->where('leasedAt', '>=', $today)->count(),
        ];
    }

    // ------------------------------------------------------------------

    private function expireLeases(): void
    {
        $stale = LinkedinAgentTask::active()->forUser($this->s->usersId)->where('status', 'leased')
            ->where('leasedAt', '<', $this->now->copy()->subMinutes(LinkedinAgentTask::LEASE_MINUTES))->get();
        foreach ($stale as $task) {
            $task->update(['status' => 'expired', 'finishedAt' => $this->now, 'errorCode' => 'no_report', 'error' => 'The extension did not report back in time.']);
            $this->release($task);
        }
    }

    private function release(LinkedinAgentTask $task): void
    {
        if ($task->subjectType === 'prospect' && $task->subjectId) {
            LinkedinProspect::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'comment' && $task->subjectId) {
            LinkedinComment::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'engagement' && $task->subjectId) {
            LinkedinEngagement::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'engage_reply' && $task->subjectId) {
            LinkedinEngageReply::where('id', $task->subjectId)->update(['lockedUntil' => null]);
        } elseif ($task->subjectType === 'flow_action' && $task->subjectId && LinkedinFlows::installed()) {
            // A flow step with no report: a write is never handed out again (it may have gone out), a read is.
            $a = \App\Models\LinkedinFlowAction::find($task->subjectId);
            if ($a && (int) $a->taskId === (int) $task->id) {
                (new LinkedinFlowResults($this->s, $this->now))->lost($a);
            }
        }
    }

    /** Today's read of the admin's own follower and connection counts (extension 1.8.0; Studio > Page growth). */
    private function myStats(): ?array
    {
        if (! LinkedinMyStats::due($this->s, $this->now)) {
            return null;
        }
        $this->s->update(['myStatsTriedAt' => $this->now]);

        return $this->lease('read_my_stats', []);
    }

    private function needsWhoami(): bool
    {
        return ! $this->s->meProfileId || ! $this->s->meSyncedAt || $this->s->meSyncedAt->lt($this->now->copy()->subDay());
    }

    private function usageNow(): array
    {
        return self::usage($this->s);
    }

    private function due(?Carbon $last, int $minutes): bool
    {
        if ($last === null) {
            return true;
        }
        // A little jitter, so the checks never land on the same minutes every day.
        $minutes = (int) round($minutes * (random_int(85, 115) / 100));

        return $last->lt($this->now->copy()->subMinutes(max(5, $minutes)));
    }

    private function lockMinutes(): Carbon
    {
        return $this->now->copy()->addMinutes(LinkedinAgentTask::LEASE_MINUTES + 2);
    }

    // ------------------------------------------------------------------
    // Comments
    // ------------------------------------------------------------------

    private function replyToComment(): ?array
    {
        if ($this->usageNow()['repliesToday'] >= (int) $this->s->dailyReplyLimit) {
            return null;
        }
        $comment = LinkedinComment::active()->forUser($this->s->usersId)->where('status', 'queued')
            ->whereNotNull('replyText')->where('replyText', '!=', '')->unlocked()->orderBy('commentedAt')->orderBy('id')->first();
        if (! $comment) {
            return null;
        }
        $post = LinkedinPost::find($comment->postId);
        if (! $post || ! $post->activityUrn) {
            $comment->update(['status' => 'failed', 'lastError' => 'The post could not be found on LinkedIn.']);

            return null;
        }
        $comment->update(['lockedUntil' => $this->lockMinutes()]);

        return $this->lease('reply_comment', [
            'commentId' => $comment->id,
            'activityUrn' => $post->activityUrn,
            'commentUrn' => $comment->commentUrn,
            'parentUrn' => $comment->parentUrn,
            'text' => $comment->replyText,
            'like' => (bool) $comment->likeIt,
            'authorName' => $comment->authorName,
        ], 'comment', $comment->id);
    }

    /** The Messages switch (Settings): off, nobody is messaged (welcome, follow-up, DMs to commenters). */
    private function messagesOn(): bool
    {
        return $this->s->messagesEnabled !== false;
    }

    private function messageCommenter(): ?array
    {
        if ($this->usageNow()['messagesToday'] >= (int) $this->s->dailyMessageLimit) {
            return null;
        }
        $comment = LinkedinComment::active()->forUser($this->s->usersId)->where('dmStatus', 'queued')
            ->whereNotNull('authorProfileId')->unlocked()->orderBy('repliedAt')->first();
        if (! $comment) {
            return null;
        }
        $comment->update(['lockedUntil' => $this->lockMinutes()]);

        return $this->lease('message', [
            'kind' => 'comment',
            'commentId' => $comment->id,
            'profileId' => $comment->authorProfileId,
            'publicId' => $comment->authorPublicId,
            'name' => $comment->authorName,
            'conversationUrn' => null,
            'text' => $comment->dmText,
            'step' => 'comment_dm',
        ], 'comment', $comment->id);
    }

    private function syncPosts(): ?array
    {
        if (! $this->due($this->s->lastPostsSyncAt, (int) $this->s->postsCheckMinutes)) {
            return null;
        }
        $this->s->update(['lastPostsSyncAt' => $this->now]);

        return $this->lease('sync_posts', ['count' => 20, 'lookbackDays' => (int) $this->s->commentLookbackDays]);
    }

    private function fetchComments(): ?array
    {
        $post = LinkedinPost::active()->forUser($this->s->usersId)->where('commentsDirty', true)->where('autoReply', true)
            ->whereNotNull('activityUrn')->where('publishedAt', '>=', $this->now->copy()->subDays((int) $this->s->commentLookbackDays))
            ->orderByDesc('publishedAt')->first();
        if (! $post) {
            return null;
        }

        return $this->lease('fetch_comments', ['postId' => $post->id, 'activityUrn' => $post->activityUrn, 'socialDetailUrn' => $post->socialDetailUrn, 'count' => 50], 'post', $post->id);
    }

    // ------------------------------------------------------------------
    // Engage: comments on target customers' posts
    // ------------------------------------------------------------------

    /** A comment that is ready, once the next of today's planned comment times has come. */
    private function commentOnPost(): ?array
    {
        $plan = LinkedinDailyPlan::current($this->s, $this->now);
        if (LinkedinDailyPlan::dueCount($plan['comments'] ?? [], $this->now, $plan['date']) <= $this->usageNow()['commentsToday']) {
            return null;
        }
        $stale = $this->now->copy()->subDays((int) $this->s->engageMaxPostAgeDays + 2);
        LinkedinEngagement::active()->forUser($this->s->usersId)->whereIn('status', ['queued', 'held'])->where('postedAt', '<', $stale)
            ->update(['status' => 'skipped', 'statusNote' => 'The post got too old before the comment went out']);
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->where('status', 'queued')
            ->whereNotNull('commentText')->where('commentText', '!=', '')->unlocked()->orderByDesc('postedAt')->first();

        return $e ? $this->leaseComment($e) : null;
    }

    private function leaseComment(LinkedinEngagement $e): array
    {
        $e->update(['lockedUntil' => $this->lockMinutes()]);

        return $this->lease('comment_post', [
            'engagementId' => $e->id,
            'activityUrn' => $e->activityUrn,
            'text' => $e->commentText,
            'like' => (bool) $e->likeIt,
            'authorName' => $e->authorName,
        ], 'engagement', $e->id);
    }

    public static function commentNowKey(int $userId): string
    {
        return 'linkedin-comment-now-' . $userId;
    }

    // ------------------------------------------------------------------
    // Engage: replies under the admin's comments (LinkedinEngageReplies)
    // ------------------------------------------------------------------

    /** "Reply now" (one reply) and "Check replies now" (one comment), asked for on the comment flow's page or Review. */
    private function engageRepliesNow(): ?array
    {
        $replyKey = self::engageReplyNowKey($this->s->usersId);
        $checkKey = self::engageRepliesNowKey($this->s->usersId);
        if (! Cache::has($replyKey) && ! Cache::has($checkKey)) {
            return null;
        }
        if (! LinkedinEngageReplies::supported($this->s)) {
            Cache::forget($replyKey);
            Cache::forget($checkKey);

            return null;
        }
        if ($this->needsWhoami()) {
            return $this->lease('whoami', []);
        }
        if ($this->s->nextActionAt && $this->s->nextActionAt->gt($this->now)) {
            return $this->wait(max(30, (int) $this->now->diffInSeconds($this->s->nextActionAt)), 'Pausing between steps.');
        }
        if (Cache::has($replyKey)) {
            $r = LinkedinEngageReply::active()->forUser($this->s->usersId)->where('status', 'queued')->unlocked()->find((int) Cache::pull($replyKey));
            if ($r && ($r->likeOnly || trim((string) $r->replyText) !== '')) {
                return $this->leaseEngageReply($r);
            }
        }
        if (Cache::has($checkKey)) {
            $e = LinkedinEngagement::active()->forUser($this->s->usersId)->where('status', 'commented')->unlocked()->find((int) Cache::pull($checkKey));
            if ($e) {
                return $this->leaseRepliesCheck($e);
            }
        }

        return null;
    }

    /** An answer to a reply under the admin's comment, once written and its little wait is over. */
    private function answerEngageReply(): ?array
    {
        if ($this->usageNow()['repliesToday'] >= (int) $this->s->dailyReplyLimit) {
            return null;
        }
        $r = LinkedinEngageReply::active()->forUser($this->s->usersId)->where('status', 'queued')
            ->where(fn ($q) => $q->where('likeOnly', true)->orWhere(fn ($w) => $w->whereNotNull('replyText')->where('replyText', '!=', '')))
            ->where(fn ($q) => $q->whereNull('dueAt')->orWhere('dueAt', '<=', $this->now))
            ->unlocked()->orderBy('dueAt')->orderBy('id')->first();

        return $r ? $this->leaseEngageReply($r) : null;
    }

    private function leaseEngageReply(LinkedinEngageReply $r): ?array
    {
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->find($r->engagementId);
        if (! $e || ! $e->activityUrn) {
            $r->update(['status' => 'failed', 'lastError' => 'The comment this reply was under is no longer known.']);

            return null;
        }
        $r->update(['lockedUntil' => $this->lockMinutes()]);

        return $this->lease('engage_reply', [
            'replyId' => $r->id,
            'engagementId' => $e->id,
            'activityUrn' => $e->activityUrn,
            'postUrl' => $e->postUrl,
            'myText' => $e->commentText,
            'myCommentUrn' => $e->commentUrn ?: $r->threadUrn,
            'myName' => $this->s->myName(),
            'replyUrn' => $r->commentUrn,
            'replyAuthor' => $r->authorName,
            'replyAuthorId' => $r->authorProfileId,
            'replyText' => $r->body,
            'text' => $r->likeOnly ? '' : (string) $r->replyText,
            'like' => (bool) $r->likeIt,
            'authorName' => $e->authorName,
        ], 'engage_reply', $r->id);
    }

    /** One commented post whose next look for replies has come. */
    private function checkEngageReplies(): ?array
    {
        if ($this->usageNow()['replyChecksToday'] >= LinkedinEngageReplies::CHECKS_A_DAY) {
            return null;
        }
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->where('status', 'commented')
            ->whereNotNull('repliesCheckAt')->where('repliesCheckAt', '<=', $this->now)
            ->where('commentedAt', '>=', $this->now->copy()->subDays(LinkedinEngageReplies::WATCH_DAYS + 1))
            ->unlocked()->orderBy('repliesCheckAt')->first();

        return $e ? $this->leaseRepliesCheck($e) : null;
    }

    private function leaseRepliesCheck(LinkedinEngagement $e): array
    {
        $e->update(['lockedUntil' => $this->lockMinutes()]);

        return $this->lease('engage_replies', [
            'engagementId' => $e->id,
            'activityUrn' => $e->activityUrn,
            'postUrl' => $e->postUrl,
            'myText' => $e->commentText,
            'myCommentUrn' => $e->commentUrn,
            'myName' => $this->s->myName(),
            'since' => $e->commentedAt?->toIso8601String(),
            'authorName' => $e->authorName,
        ], 'engagement', $e->id);
    }

    public static function engageReplyNowKey(int $userId): string
    {
        return 'linkedin-engage-reply-now-' . $userId;
    }

    public static function engageRepliesNowKey(int $userId): string
    {
        return 'linkedin-engage-replies-now-' . $userId;
    }

    /**
     * Finds posts to comment on, when more comments are planned today than are
     * ready, or at once when asked ($now: "Check posts now"). In order:
     * a campaign person's recent posts; the admin's home feed (many fresh
     * posts by connections in one read); one connection's recent posts; the
     * next page of the connections list. Profile checks never go past
     * "Profiles looked at a day"; feed reads have their own daily limit.
     */
    private function findPostToComment(bool $now = false): ?array
    {
        $usage = $this->usageNow();
        if (! $now) {
            $plan = LinkedinDailyPlan::current($this->s, $this->now);
            $left = count($plan['comments'] ?? []) - $usage['commentsToday'];
            $ready = LinkedinEngagement::active()->forUser($this->s->usersId)->whereIn('status', ['queued', 'held'])->count();
            if ($left <= 0 || $ready >= $left) {
                return null;
            }
        }
        $checks = $usage['postChecksToday'] < (int) $this->s->dailyPostChecks;

        // 1. The campaigns' people.
        $p = $checks ? self::engageProspects($this->s, $this->now)?->inRandomOrder()->first() : null;
        if ($p) {
            $p->update(['lockedUntil' => $this->lockMinutes()]);

            return $this->lease('fetch_profile_posts', [
                'prospectId' => $p->id,
                'profileId' => $p->profileId,
                'publicId' => $p->publicId,
                'name' => $p->displayName(),
                'count' => 10,
                'lookbackDays' => (int) $this->s->engageMaxPostAgeDays,
            ], 'prospect', $p->id);
        }
        if (! $this->s->engageContacts) {
            return null;
        }
        // 2. The home feed: fresh posts by connections, several in one read.
        if (self::canReadFeed($this->s, $this->now, $now)) {
            return $this->lease('read_feed', [
                'scrolls' => 4,
                'max' => self::FEED_POSTS_PER_READ,
                'lookbackDays' => (int) $this->s->engageMaxPostAgeDays,
            ]);
        }
        // 3. One connection's own recent posts.
        $c = $checks ? self::engageContactsFree($this->s, $this->now)->inRandomOrder()->first() : null;
        if ($c) {
            $c->update(['lockedUntil' => $this->lockMinutes()]);

            return $this->lease('fetch_profile_posts', [
                'contactId' => $c->id,
                'profileId' => $c->profileId,
                'publicId' => $c->publicId,
                'name' => $c->displayName(),
                'count' => 10,
                'lookbackDays' => (int) $this->s->engageMaxPostAgeDays,
            ], 'contact', $c->id);
        }
        // 4. More connections to look at later.
        if (self::canReadContacts($this->s, $this->now)) {
            return $this->lease('read_contacts', ['start' => (int) $this->s->contactsStart, 'count' => self::CONTACTS_PAGE]);
        }

        return null;
    }

    /**
     * Whether the home feed may be read now: the extension can (FEED_VERSION+),
     * today's feed reads are not used up, and the last one was a while ago so
     * there is something new (half an hour; five minutes when asked by hand).
     */
    public static function canReadFeed(LinkedinSetting $s, Carbon $now, bool $byHand = false): bool
    {
        if (! $s->engageContacts || version_compare((string) ($s->agentVersion ?: '0'), self::FEED_VERSION, '<')) {
            return false;
        }
        $reads = LinkedinAgentTask::active()->forUser($s->usersId)->where('type', 'read_feed');
        if ((clone $reads)->where('leasedAt', '>=', $now->copy()->startOfDay())->count() >= self::FEED_READS_A_DAY) {
            return false;
        }

        return ! (clone $reads)->where('leasedAt', '>', $now->copy()->subMinutes($byHand ? 5 : self::FEED_GAP_MINUTES))->exists();
    }

    /**
     * The admin's connections whose posts may be looked at now: not in a
     * campaign (those follow their campaign's setting), not looked at in the
     * last five days, not commented on in the last ten.
     */
    public static function engageContactsFree(LinkedinSetting $s, Carbon $now): \Illuminate\Database\Eloquent\Builder
    {
        return LinkedinFlows::withoutLive(LinkedinContact::active()->forUser($s->usersId), $s->usersId)->unlocked()
            ->whereNotIn('profileId', LinkedinProspect::where('usersId', $s->usersId)->select('profileId'))
            ->where(fn ($q) => $q->whereNull('postsCheckedAt')->orWhere('postsCheckedAt', '<', $now->copy()->subDays(5)))
            ->where(fn ($q) => $q->whereNull('lastEngagedAt')->orWhere('lastEngagedAt', '<', $now->copy()->subDays(10)));
    }

    /**
     * Whether the next page of the connections list may be read now: the
     * extension can page through it, the list was not read to the end in the
     * last week (or a pass is under way), and today's pages are not used up.
     */
    public static function canReadContacts(LinkedinSetting $s, Carbon $now): bool
    {
        if (! $s->engageContacts || ! self::extensionReadsContacts($s)) {
            return false;
        }
        $finished = (int) $s->contactsStart === 0 && $s->contactsSyncedAt && $s->contactsSyncedAt->gt($now->copy()->subDays(7));
        if ($finished) {
            return false;
        }

        return LinkedinAgentTask::active()->forUser($s->usersId)->where('type', 'read_contacts')
            ->where('leasedAt', '>=', $now->copy()->startOfDay())->count() < self::CONTACT_PAGES_A_DAY;
    }

    /** Whether the connected extension can page through the connections list (1.2.0 and later). */
    public static function extensionReadsContacts(LinkedinSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::CONTACTS_VERSION, '>=');
    }

    /**
     * The people of the search flows the comment flow comments on (LinkedinCampaign::commentable:
     * the flow is on, or "Keep commenting while this flow is off"), at the stage each one's Start
     * says (engageMode), however recently they were looked at. Null when there is none.
     */
    public static function engageStage(LinkedinSetting $s): ?\Illuminate\Database\Eloquent\Builder
    {
        $campaigns = LinkedinCampaign::active()->forUser($s->usersId)->commentable()->get(['id', 'engageMode']);
        if ($campaigns->isEmpty()) {
            return null;
        }

        return LinkedinProspect::active()->forUser($s->usersId)
            ->where(function ($q) use ($campaigns) {
                foreach ($campaigns as $c) {
                    $q->orWhere(fn ($w) => $w->where('campaignId', $c->id)->whereIn('status', LinkedinCampaign::ENGAGE_STATUSES[$c->engageMode] ?? []));
                }
            });
    }

    /**
     * Of those, the ones whose posts may be looked at now: not looked at in
     * the last five days nor commented on in the last ten.
     */
    public static function engageProspects(LinkedinSetting $s, Carbon $now): ?\Illuminate\Database\Eloquent\Builder
    {
        $q = self::engageStage($s);
        if ($q && LinkedinFlows::installed()) {
            // A search flow's people get comments as its Start says; anyone live in another flow is left to it.
            $q->whereNotIn('profileId', LinkedinFlows::leftToFlows($s->usersId));
        }

        return $q?->unlocked()
            ->where(fn ($q) => $q->whereNull('postsCheckedAt')->orWhere('postsCheckedAt', '<', $now->copy()->subDays(5)))
            ->where(fn ($q) => $q->whereNull('lastEngagedAt')->orWhere('lastEngagedAt', '<', $now->copy()->subDays(10)));
    }

    public static function engageNowKey(int $userId): string
    {
        return 'linkedin-engage-now-' . $userId;
    }

    /** "Check who accepted": the next page to read (key), whether one is under way (-state) and the last result (-result). */
    public static function acceptedNowKey(int $userId): string
    {
        return 'linkedin-accepted-now-' . $userId;
    }

    /** People invited in the last 60 days who have not accepted yet (the only ones an accepted check looks for). */
    public static function waitingInvites(LinkedinSetting $s, Carbon $now): \Illuminate\Database\Eloquent\Builder
    {
        return LinkedinProspect::active()->forUser($s->usersId)->whereIn('status', ['invited', 'withdrawn'])
            ->where('invitedAt', '>=', $now->copy()->subDays(60));
    }

    /**
     * Connect requests of the last 60 days still waiting: Prospects' (a flow's LinkedIn search)
     * and those a flow sent to someone not in Prospects (contacts, commenters).
     *
     * @return array{count: int, oldest: ?string}
     */
    public static function waiting(LinkedinSetting $s, Carbon $now): array
    {
        $prospects = self::waitingInvites($s, $now);
        $count = (clone $prospects)->count();
        $oldest = (clone $prospects)->min('invitedAt');
        if (LinkedinFlows::installed()) {
            $runs = \App\Models\LinkedinFlowRun::where('usersId', $s->usersId)->whereNotNull('activeKey')->whereNull('prospectId')
                ->whereNotNull('invitedAt')->whereNull('connectedAt')->where('invitedAt', '>=', $now->copy()->subDays(60));
            $count += (clone $runs)->count();
            $first = (clone $runs)->min('invitedAt');
            if ($first !== null && ($oldest === null || (string) $first < (string) $oldest)) {
                $oldest = $first;
            }
        }

        return ['count' => $count, 'oldest' => $oldest];
    }

    // ------------------------------------------------------------------
    // Outreach
    // ------------------------------------------------------------------

    private function search(): ?array
    {
        if ($this->usageNow()['searchesToday'] >= (int) $this->s->dailySearchLimit) {
            return null;
        }
        // At least ten minutes between two search pages of one search (and after a failed one).
        // Only the searches of people flows that are on (a search record runs only for its flow).
        $campaigns = LinkedinCampaign::active()->forUser($this->s->usersId)->running()->where('searchExhausted', false)
            ->whereIn('flowId', \App\Models\LinkedinFlow::active()->forUser($this->s->usersId)->people()->on()->select('id'))
            ->where(fn ($q) => $q->whereNull('lastSearchedAt')->orWhere('lastSearchedAt', '<', $this->now->copy()->subMinutes(10)))
            ->orderByRaw('CASE WHEN lastSearchedAt IS NULL THEN 0 ELSE 1 END')->orderBy('lastSearchedAt')->get();
        foreach ($campaigns as $campaign) {
            $base = LinkedinProspect::active()->forUser($this->s->usersId)->where('campaignId', $campaign->id);
            if ((clone $base)->count() >= (int) $campaign->maxProspects) {
                $campaign->update(['searchExhausted' => true]);
                continue;
            }
            if ((clone $base)->where('status', 'new')->count() >= self::QUEUE_LOW) {
                continue;
            }
            $campaign->update(['lastSearchedAt' => $this->now]);

            return $this->lease('search', [
                'campaignId' => $campaign->id,
                'url' => $campaign->searchUrl,
                'page' => max(1, (int) $campaign->nextSearchPage),
            ], 'campaign', $campaign->id);
        }

        return null;
    }

    public static function searchNowKey(int $userId): string
    {
        return 'linkedin-search-now-' . $userId;
    }

    /** One search page of this search record (a search flow's), at once (asked for with "Search now"). */
    private function searchNow(int $campaignId): ?array
    {
        $campaign = LinkedinCampaign::active()->forUser($this->s->usersId)->find($campaignId);
        if (! $campaign) {
            return null;
        }
        if ($campaign->searchExhausted) {
            if ($campaign->prospects()->exists()) {
                return null;
            }
            // Finished with nobody found: most likely the search could not be read. Start it over.
            $campaign->update(['searchExhausted' => false, 'nextSearchPage' => 1]);
        }
        $campaign->update(['lastSearchedAt' => $this->now]);

        return $this->lease('search', [
            'campaignId' => $campaign->id,
            'url' => $campaign->searchUrl,
            'page' => max(1, (int) $campaign->nextSearchPage),
            'test' => true,
        ], 'campaign', $campaign->id);
    }

    /**
     * Why the outreach is (or is not) moving right now, in plain words, for the
     * banner on Flows and the Dashboard. Reads only.
     *
     * @return array{level: string, title: string, detail: ?string, link: ?string}
     */
    public static function status(LinkedinSetting $s): array
    {
        $now = LinkedinSetting::now();
        $say = fn (string $level, string $title, ?string $detail = null, ?string $link = null) => compact('level', 'title', 'detail', 'link');

        if (! $s->agentTokenHash) {
            return $say('bad', 'The Chrome extension is not connected yet', 'Nothing can happen on LinkedIn until it is. In Settings > Chrome extension: download it, load it in Chrome, make a key and press Connect in the extension.', 'settings');
        }
        if (! $s->agentLastSeenAt) {
            return $say('bad', 'The Chrome extension has not checked in yet', 'Open Chrome and check the extension is switched on and connected: its popup should say "Running".', 'settings');
        }
        if (in_array($s->agentState, ['logged_out', 'challenge'], true)) {
            return $say('bad', LinkedinSetting::AGENT_STATES[$s->agentState], $s->agentMessage ?: 'Open LinkedIn in Chrome and sign in again.', 'settings');
        }
        if ($s->pausedUntil && $s->pausedUntil->gt($now)) {
            return $say('warn', 'Paused until ' . $s->pausedUntil->format('D, M j g:i A'), $s->pauseReason, 'settings');
        }
        if (! $s->agentOnline()) {
            return $say('warn', 'The extension last checked in ' . $s->agentLastSeenAt->diffForHumans($now), 'Steps only run while Chrome is open with the extension on. Is Chrome open?', 'settings');
        }
        if (! LinkedinFlows::anyOn($s->usersId)) {
            return $say('warn', 'No flow is on', 'Finding people, connect requests, messages and comments on people\'s posts all run in LinkedIn > Flows. Switch a flow on there.', 'flows');
        }
        if (! $s->withinActiveHours($now)) {
            $next = $s->nextActiveStart($now);

            return $say('warn', 'Outside your active hours', 'Your hours are ' . $s->activeDaysLabel() . ', ' . $s->activeFrom . '–' . $s->activeTo
                . ' (Philippine time), so nothing runs now' . ($next ? '; it starts again ' . $next->format('l, M j \a\t g:i A') : '')
                . '. To test a search right away, press Search now in a flow\'s Start step, or change your hours in Settings.', 'settings');
        }
        if ($s->agentState === 'error' && $s->agentMessage) {
            return $say('warn', 'The last step failed', $s->agentMessage);
        }
        $plan = LinkedinDailyPlan::summary($s);
        if ($plan['rest']) {
            return $say('warn', 'Day off today', ($plan['reason'] ?: 'No new connect requests today') . ($s->messagesEnabled === false ? '. Replies still go out; messages are paused (Settings > What runs).' : '. Replies and messages to new connections still go out.'));
        }

        $missed = $plan['missedInvites'] > 0
            ? ' ' . $plan['missedInvites'] . ' planned earlier today were left out while Chrome was off, so the rest of the day keeps its normal pace.'
            : '';

        return $say('ok', 'Running', ($plan['nextInvite']
            ? 'Next connect request around ' . $plan['nextInvite'] . ' (today: about ' . $plan['invites'] . ', between ' . $plan['start'] . ' and ' . $plan['end'] . ').'
            : 'Finding people and working through today\'s plan.') . $missed);
    }

    // ------------------------------------------------------------------

    private function lease(string $type, array $payload, ?string $subjectType = null, ?int $subjectId = null): array
    {
        // Every step knows whose account it runs in (the extension compares senders and commenters with it).
        $payload['me'] = $this->s->meProfileId;
        $payload['mePublicId'] = $this->s->mePublicId;
        $task = LinkedinAgentTask::create([
            'usersId' => $this->s->usersId,
            'type' => $type,
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'payload' => $payload,
            'status' => 'leased',
            'leasedAt' => $this->now,
            'delete_status' => 'active',
        ]);

        return [
            'task' => ['id' => $task->id, 'type' => $type, 'payload' => $payload],
            'wait' => 0,
            'message' => LinkedinAgentTask::TYPES[$type] ?? $type,
        ];
    }

    private function wait(int $seconds, string $message): array
    {
        return ['task' => null, 'wait' => max(30, min(1800, $seconds)), 'message' => $message];
    }
}
