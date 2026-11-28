<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinReplyRule;
use App\Models\LinkedinSetting;
use Illuminate\Support\Collection;

/**
 * Comments on the admin's posts: stores the ones the extension found, picks
 * the first reply rule that matches each, and writes the reply (saved reply
 * with merge fields now; AI replies a moment later, by linkedin:run, so the
 * extension's report never waits on a provider).
 *
 * Never answered automatically: the admin's own comments, comments already
 * answered on LinkedIn, comments written before auto-reply was switched on,
 * and a second comment by the same person on the same post.
 */
class LinkedinReplyEngine
{
    public function __construct(private LinkedinSetting $s)
    {
    }

    /** @param array<int, array> $items comments as the extension sends them */
    public function ingest(LinkedinPost $post, array $items): int
    {
        $rules = LinkedinReplyRule::active()->forUser($this->s->usersId)->enabled()->orderBy('priority')->orderBy('id')->get();
        $added = 0;

        foreach ($items as $item) {
            $urn = LinkedinResults::str($item['commentUrn'] ?? null, 255);
            $text = LinkedinResults::str($item['text'] ?? null, 5000);
            if ($urn === null || $text === null) {
                continue;
            }
            $authorId = LinkedinResults::profileId($item['authorProfileId'] ?? null);
            if (! empty($item['isMine']) || ($authorId !== null && $authorId === $this->s->meProfileId)) {
                continue;
            }
            if (LinkedinComment::where('usersId', $this->s->usersId)->where('commentUrn', $urn)->exists()) {
                continue;
            }

            $comment = LinkedinComment::create([
                'usersId' => $this->s->usersId,
                'postId' => $post->id,
                'commentUrn' => $urn,
                'parentUrn' => LinkedinResults::str($item['parentUrn'] ?? null, 255),
                'authorProfileId' => $authorId,
                'authorPublicId' => LinkedinResults::str($item['authorPublicId'] ?? null, 120),
                'authorName' => LinkedinResults::str($item['authorName'] ?? null, 200),
                'authorHeadline' => LinkedinResults::str($item['authorHeadline'] ?? null, 500),
                'authorDistance' => LinkedinResults::distance($item['authorDistance'] ?? null),
                'body' => $text,
                'commentedAt' => LinkedinResults::time($item['createdAt'] ?? null) ?? LinkedinSetting::now(),
                'status' => 'new',
                'delete_status' => 'active',
            ]);
            $added++;
            LinkedinActivity::log($this->s->usersId, 'comment_found', ($comment->authorName ?: 'Someone') . ' commented on "' . $post->excerpt(60) . '"',
                ['postId' => $post->id, 'commentId' => $comment->id]);

            $this->decide($comment, $post, $rules, ! empty($item['repliedByMe']));
        }

        return $added;
    }

    private function decide(LinkedinComment $comment, LinkedinPost $post, Collection $rules, bool $answered): void
    {
        $note = match (true) {
            $answered => 'You already replied on LinkedIn',
            ! $post->autoReply => 'Auto-reply is off for this post',
            $this->s->commentsEnabledAt !== null && $comment->commentedAt !== null && $comment->commentedAt->lt($this->s->commentsEnabledAt) => 'Written before auto-reply was switched on',
            $this->answeringAlready($comment) => 'Already answering this person on this post',
            default => null,
        };
        if ($note !== null) {
            $comment->update(['status' => $answered ? 'replied' : 'new', 'statusNote' => $note]);

            return;
        }

        $rule = $rules->first(fn (LinkedinReplyRule $r) => $r->matches((string) $comment->body));
        if (! $rule) {
            return;
        }
        $vars = LinkedinMerge::forComment($comment, $this->s);
        $reply = $rule->replyMode === 'template' && trim((string) $rule->replyBody) !== ''
            ? LinkedinMerge::fit(LinkedinMerge::render((string) $rule->replyBody, $vars), 1250)
            : null;
        // Comments seldom say how far away the commenter is; when unknown, the extension checks before sending.
        $dm = trim((string) $rule->dmBody) !== '' && in_array($comment->authorDistance, ['F', null], true) && $comment->authorProfileId
            ? LinkedinMerge::fit(LinkedinMerge::render((string) $rule->dmBody, $vars), 8000)
            : null;

        $comment->update([
            'ruleId' => $rule->id,
            'status' => $rule->approval === 'auto' ? 'queued' : 'held',
            'statusNote' => 'Rule: ' . $rule->name,
            'replyText' => $reply,
            'likeIt' => (bool) $rule->likeComment,
            'dmText' => $dm,
        ]);
    }

    private function answeringAlready(LinkedinComment $comment): bool
    {
        if (! $comment->authorProfileId) {
            return false;
        }

        return LinkedinComment::active()->forUser($this->s->usersId)->where('postId', $comment->postId)
            ->where('authorProfileId', $comment->authorProfileId)->where('id', '!=', $comment->id)
            ->whereIn('status', ['held', 'queued', 'replied'])->exists();
    }

    /**
     * Writes the AI replies still missing (rules set to "Written by AI").
     * Run by linkedin:run; returns how many were written.
     */
    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $pending = LinkedinComment::active()->whereIn('status', ['queued', 'held'])
            ->where(fn ($q) => $q->whereNull('replyText')->orWhere('replyText', ''))
            ->whereNotNull('ruleId')->where('attempts', '<', LinkedinResults::MAX_ATTEMPTS)->orderBy('id')->limit($limit)->get();

        foreach ($pending as $comment) {
            $settings = LinkedinSetting::active()->forUser($comment->usersId)->first();
            $rule = LinkedinReplyRule::find($comment->ruleId);
            $post = LinkedinPost::find($comment->postId);
            if (! $settings || ! $rule || ! $post) {
                continue;
            }
            if ($rule->replyMode !== 'ai') {
                // A saved-reply rule whose text was empty: nothing to send without the admin.
                $comment->update(['status' => 'held', 'statusNote' => 'The rule has no reply text; write one here']);
                continue;
            }
            $ai = new LinkedinAi($settings);
            if (! $ai->available()) {
                $comment->update(['status' => 'held', 'statusNote' => 'AI is not set up in Settings; write the reply here']);
                continue;
            }
            try {
                $comment->update(['replyText' => $ai->replyToComment($comment, (string) $post->body, $rule->aiInstructions), 'lastError' => null]);
                $written++;
            } catch (\Throwable $e) {
                $attempts = (int) $comment->attempts + 1;
                $comment->update([
                    'attempts' => $attempts,
                    'lastError' => mb_substr($e->getMessage(), 0, 480),
                    'status' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'held' : $comment->status,
                    'statusNote' => $attempts >= LinkedinResults::MAX_ATTEMPTS ? 'The AI could not write a reply; write one here' : $comment->statusNote,
                ]);
            }
        }

        return $written;
    }
}
