<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinActivity;
use App\Models\LinkedinComment;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinDailyPlan;
use App\Services\Linkedin\LinkedinEngageReplies;
use App\Services\Linkedin\LinkedinMerge;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;
use Closure;

/**
 * The flows' part of the extension's next step (LinkedinPlanner calls it, inside the active
 * hours and after the pause between steps). Hands out the LinkedIn steps the flows want done
 * (linkedin_flow_actions "ready"), each inside the same limits as the campaigns:
 *
 *   connect requests  today's random plan times, daily and weekly limits, "too many requests" rests
 *   comments          today's planned comment times (they go out as Engage comments)
 *   messages, AI replies  the daily message limit, and only while Messages is on
 *   replies to their comments  the daily reply limit
 *   views, follows, likes  VIEWS_A_DAY / FOLLOWS_A_DAY / LIKES_A_DAY, not on a day off
 *   looking for their post  "Profiles looked at a day"
 *
 * and the read-only checks the flows need: replies to the flows' messages (every "Check for
 * replies" minutes), who accepted (every "Check connections" minutes), replies under a flow's
 * comment. A write is handed out once (status leased) and never again.
 */
class LinkedinFlowPlanner
{
    /** @param Closure(string, array, ?string, ?int): array $lease LinkedinPlanner::lease */
    public function __construct(private LinkedinSetting $s, private Carbon $now, private Closure $lease)
    {
    }

    /** The read-only checks that are due. */
    public function checks(): ?array
    {
        return $this->replies() ?? $this->connections() ?? $this->commentReplies();
    }

    /** The next LinkedIn step a flow wants done, if one is ready and allowed now. */
    public function writes(): ?array
    {
        $usage = LinkedinPlanner::usage($this->s);
        $plan = LinkedinDailyPlan::current($this->s, $this->now);
        $runs = $this->liveRuns();

        // Messages and AI replies (only while Messages is on).
        if ($this->s->messagesEnabled !== false && $usage['messagesToday'] < (int) $this->s->dailyMessageLimit) {
            $a = $this->ready(['message', 'ai_reply'], $runs);
            if ($a && ($task = $this->message($a))) {
                return $task;
            }
        }
        // Replies to their comments on my posts, when Comments does not send them itself.
        if (! $this->s->commentsEnabled && $usage['repliesToday'] < (int) $this->s->dailyReplyLimit) {
            $leasedIds = LinkedinFlowAction::where('usersId', $this->s->usersId)->where('kind', 'reply_comment')->where('status', 'leased')->whereIn('runId', $runs)->pluck('commentId');
            $c = LinkedinComment::active()->forUser($this->s->usersId)->whereIn('id', $leasedIds)->where('status', 'queued')
                ->whereNotNull('replyText')->where('replyText', '!=', '')->unlocked()->first();
            if ($c && ($task = $this->replyComment($c))) {
                return $task;
            }
        }
        // Comments on their posts: at one of today's planned comment times.
        if (LinkedinDailyPlan::dueCount($plan['comments'] ?? [], $this->now, $plan['date']) > $usage['commentsToday']) {
            $e = LinkedinEngagement::active()->forUser($this->s->usersId)->whereNotNull('flowRunId')->where('status', 'queued')
                ->whereNotNull('commentText')->where('commentText', '!=', '')->unlocked()->orderBy('id')->first();
            if ($e) {
                $e->update(['lockedUntil' => $this->lockUntil()]);

                return ($this->lease)('comment_post', [
                    'engagementId' => $e->id,
                    'activityUrn' => $e->activityUrn,
                    'text' => $e->commentText,
                    'like' => (bool) $e->likeIt,
                    'authorName' => $e->authorName,
                ], 'engagement', $e->id);
            }
        }
        // Connect requests: at one of today's planned times, inside the limits.
        $invitesOk = ! ($this->s->invitesPausedUntil && $this->s->invitesPausedUntil->gt($this->now))
            && $usage['invitesToday'] < (int) $this->s->dailyInviteLimit && $usage['invitesWeek'] < (int) $this->s->weeklyInviteLimit
            && LinkedinDailyPlan::dueCount($plan['invites'] ?? [], $this->now, $plan['date']) > $usage['invitesToday'];
        if ($invitesOk && ($a = $this->readyConnect($runs))) {
            return $this->hand($a, 'invite', $this->person($a) + [
                'note' => ($this->s->notesBlockedUntil && $this->s->notesBlockedUntil->gt($this->now)) ? '' : LinkedinMerge::fit(trim((string) $a->text), 300),
            ]);
        }
        if ($usage['withdrawsToday'] < max(1, (int) $this->s->dailyWithdrawLimit) && ($a = $this->ready(['withdraw'], $runs))) {
            $run = LinkedinFlowRun::find($a->runId);
            $p = $run && $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;

            return $this->hand($a, 'withdraw', $this->person($a) + ['invitationId' => $p?->invitationId]);
        }
        // Views, follows and likes: the extension 1.8.0, not on a day off, a few a day.
        if (LinkedinFlows::supported($this->s) && empty($plan['rest'])) {
            $today = $this->now->copy()->startOfDay();
            $caps = [
                'view_profile' => [LinkedinActivity::countSince($this->s->usersId, ['profile_viewed'], $today), LinkedinFlows::VIEWS_A_DAY],
                'follow' => [LinkedinActivity::countSince($this->s->usersId, ['profile_followed'], $today), LinkedinFlows::FOLLOWS_A_DAY],
                'like_post' => [LinkedinActivity::countSince($this->s->usersId, ['post_liked'], $today), LinkedinFlows::LIKES_A_DAY],
            ];
            $kinds = array_keys(array_filter($caps, fn ($c) => $c[0] < $c[1]));
            if ($kinds !== [] && ($a = $this->ready($kinds, $runs))) {
                return $a->kind === 'like_post'
                    ? $this->hand($a, 'like_post', ['activityUrn' => $a->activityUrn, 'authorName' => LinkedinFlowRun::find($a->runId)?->name])
                    : $this->hand($a, $a->kind, $this->person($a));
            }
        }
        // Looking for their recent post (a read, counted with "Profiles looked at a day").
        if ($usage['postChecksToday'] < max(1, (int) $this->s->dailyPostChecks) && ($a = $this->ready(['find_post'], $runs))) {
            return $this->hand($a, 'fetch_profile_posts', $this->person($a) + ['count' => 10, 'lookbackDays' => max(1, (int) ($a->note ?: 14))]);
        }

        return null;
    }

    // ------------------------------------------------------------------

    /** Their replies to the flows' messages (people messaged in the last 30 days), every "Check for replies" minutes. */
    private function replies(): ?array
    {
        $last = $this->s->flowRepliesCheckAt;
        if ($last && $last->gt($this->now->copy()->subMinutes(max(10, (int) $this->s->repliesCheckMinutes)))) {
            return null;
        }
        $runs = LinkedinFlowRun::where('usersId', $this->s->usersId)->whereNotNull('activeKey')->whereIn('flowId', $this->onFlows())
            ->whereNotNull('lastSentAt')->where('lastSentAt', '>=', $this->now->copy()->subDays(30))->orderByDesc('lastSentAt')->limit(40)->get();
        if ($runs->isEmpty()) {
            return null;
        }
        $this->s->update(['flowRepliesCheckAt' => $this->now]);

        return ($this->lease)('check_replies', ['flowReplies' => true, 'all' => true, 'people' => $runs->map(fn (LinkedinFlowRun $r) => [
            'prospectId' => $r->id,
            'profileId' => $r->profileId,
            'conversationUrn' => $r->conversationUrn,
            'since' => ($r->replyAt && $r->replyAt->gt($r->lastSentAt) ? $r->replyAt : $r->lastSentAt->copy()->subMinute())->toIso8601String(),
        ])->values()->all()], null, null);
    }

    /** Who accepted: the newest connections, when a flow waits for an accept (every "Check connections" minutes). */
    private function connections(): ?array
    {
        $last = $this->s->lastConnectionsCheckAt;
        if ($last && $last->gt($this->now->copy()->subMinutes(max(20, (int) $this->s->connectionsCheckMinutes)))) {
            return null;
        }
        $waiting = LinkedinFlowRun::where('usersId', $this->s->usersId)->whereNotNull('activeKey')->whereIn('flowId', $this->onFlows())
            ->whereNull('connectedAt')->whereNotNull('invitedAt')->where('invitedAt', '>=', $this->now->copy()->subDays(60))->exists();
        if (! $waiting) {
            return null;
        }
        $this->s->update(['lastConnectionsCheckAt' => $this->now]);

        return ($this->lease)('check_connections', ['count' => 40], null, null);
    }

    /** Replies under a flow's comment on someone's post, for "Did they answer my comment?" (when the comment flow's "Answer replies" does not look itself). */
    private function commentReplies(): ?array
    {
        if (LinkedinEngageReplies::on($this->s) || ! LinkedinEngageReplies::supported($this->s)) {
            return null;
        }
        $ids = LinkedinFlowRun::where('usersId', $this->s->usersId)->whereNotNull('activeKey')->whereIn('flowId', $this->onFlows())
            ->where('currentKind', 'comment_answered')->whereNotNull('engagementId')->pluck('engagementId');
        if ($ids->isEmpty()) {
            return null;
        }
        $e = LinkedinEngagement::active()->forUser($this->s->usersId)->whereIn('id', $ids)->where('status', 'commented')
            ->where(fn ($q) => $q->whereNull('repliesCheckAt')->orWhere('repliesCheckAt', '<=', $this->now))->unlocked()->orderBy('repliesCheckAt')->first();
        if (! $e) {
            return null;
        }
        $e->update(['lockedUntil' => $this->lockUntil()]);

        return ($this->lease)('engage_replies', [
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

    private function message(LinkedinFlowAction $a): ?array
    {
        $run = LinkedinFlowRun::find($a->runId);
        if (! $run) {
            return null;
        }

        return $this->hand($a, 'message', [
            'kind' => 'flow',
            'profileId' => $run->profileId,
            'publicId' => $run->publicId,
            'name' => $run->name,
            'conversationUrn' => $run->conversationUrn,
            'text' => LinkedinMerge::fit((string) $a->text, 8000),
            'step' => 'flow',
        ] + ($a->kind === 'message' && $run->lastSentAt
            // A nudge after no reply: the extension looks at the conversation first and sends nothing if they answered.
            ? ['onlyIfNoReplySince' => ($run->replyAt && $run->replyAt->gt($run->lastSentAt) ? $run->replyAt : $run->lastSentAt)->toIso8601String()] : []));
    }

    private function replyComment(LinkedinComment $c): ?array
    {
        $post = LinkedinPost::find($c->postId);
        if (! $post || ! $post->activityUrn) {
            $c->update(['status' => 'failed', 'lastError' => 'The post could not be found on LinkedIn.']);

            return null;
        }
        $c->update(['lockedUntil' => $this->lockUntil()]);

        return ($this->lease)('reply_comment', [
            'commentId' => $c->id,
            'activityUrn' => $post->activityUrn,
            'commentUrn' => $c->commentUrn,
            'parentUrn' => $c->parentUrn,
            'text' => $c->replyText,
            'like' => (bool) $c->likeIt,
            'authorName' => $c->authorName,
        ], 'comment', $c->id);
    }

    /** Hands an action to the extension (once): the task's payload carries flowActionId. */
    private function hand(LinkedinFlowAction $a, string $type, array $payload): array
    {
        $task = ($this->lease)($type, ['flowActionId' => $a->id] + $payload, 'flow_action', $a->id);
        $a->update(['status' => 'leased', 'leasedAt' => $this->now, 'taskId' => $task['task']['id'] ?? null, 'attempts' => (int) $a->attempts]);

        return $task;
    }

    private function person(LinkedinFlowAction $a): array
    {
        $run = LinkedinFlowRun::find($a->runId);

        return [
            'profileId' => $run?->profileId,
            'publicId' => $run?->publicId,
            'profileUrl' => $run ? $run->linkedinUrl() : null,
            'name' => $run?->name,
        ];
    }

    /** The first ready action of these kinds whose time has come, of a person live in a flow that is on. */
    private function ready(array $kinds, $runIds): ?LinkedinFlowAction
    {
        return $this->readyQuery($kinds, $runIds)->first();
    }

    private function readyQuery(array $kinds, $runIds)
    {
        return LinkedinFlowAction::where('usersId', $this->s->usersId)->where('status', 'ready')->whereIn('kind', $kinds)
            ->whereIn('runId', $runIds)->where(fn ($q) => $q->whereNull('dueAt')->orWhere('dueAt', '<=', $this->now))
            ->orderBy('dueAt')->orderBy('id');
    }

    /**
     * The next connect request that may go now. While LinkedIn takes no notes (notesBlockedUntil)
     * every request goes without one, except those of a step set to wait for notes (as the
     * campaigns without "send without a note" did): those stay back.
     */
    private function readyConnect($runIds): ?LinkedinFlowAction
    {
        if (! ($this->s->notesBlockedUntil && $this->s->notesBlockedUntil->gt($this->now))) {
            return $this->ready(['connect'], $runIds);
        }
        $graphs = [];
        foreach ($this->readyQuery(['connect'], $runIds)->limit(40)->get() as $a) {
            $graphs[$a->flowId] ??= LinkedinFlowGraph::from(LinkedinFlow::find($a->flowId)?->graph);
            $d = (array) ($graphs[$a->flowId]->node($a->nodeId)['data'] ?? []);
            if (($d['note'] ?? 'none') !== 'none' && ($d['withoutNote'] ?? 'send') === 'wait') {
                continue;
            }

            return $a;
        }

        return null;
    }

    /** Runs live in a flow that is on (a sub-select). */
    private function liveRuns()
    {
        return LinkedinFlowRun::where('usersId', $this->s->usersId)->whereIn('status', ['active', 'approval'])->whereIn('flowId', $this->onFlows())->select('id');
    }

    private function onFlows()
    {
        return LinkedinFlow::active()->forUser($this->s->usersId)->on()->select('id');
    }

    private function lockUntil(): Carbon
    {
        return $this->now->copy()->addMinutes(\App\Models\LinkedinAgentTask::LEASE_MINUTES + 2);
    }
}
