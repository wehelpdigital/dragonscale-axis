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
 *
 * The comments manager (2026-12-31): a comment no rule answers gets a reply
 * written by the AI for the admin to approve (status drafting, then held),
 * while commentsAiAll is on. Each comment keeps the conversation around it
 * (thread: the other comments on the post, and the one it answers), which the
 * AI reads before it writes.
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
        $around = LinkedinComment::managerReady() ? $this->conversation($items) : null;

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
            ] + ($around !== null ? ['thread' => self::threadFor($urn, LinkedinResults::str($item['parentUrn'] ?? null, 255), $around)] : []));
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
            if ($this->s->aiWritesEveryReply()) {
                // the comments manager: the AI writes it (linkedin:run), the admin approves it
                $comment->update(['status' => 'drafting', 'statusNote' => 'The AI writes a reply for you to approve']);
            }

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

    /**
     * Every comment the extension read on the post (the admin's own too), as the AI is shown them.
     *
     * @return list<array{urn: string, parent: ?string, name: string, text: string, mine: bool}>
     */
    private function conversation(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $urn = LinkedinResults::str($item['commentUrn'] ?? null, 255);
            $text = LinkedinResults::str($item['text'] ?? null, 5000);
            if ($urn === null || $text === null) {
                continue;
            }
            $authorId = LinkedinResults::profileId($item['authorProfileId'] ?? null);
            $out[] = [
                'urn' => $urn,
                'parent' => LinkedinResults::str($item['parentUrn'] ?? null, 255),
                'name' => LinkedinResults::str($item['authorName'] ?? null, 200) ?? 'A LinkedIn member',
                'text' => mb_substr($text, 0, 600),
                'mine' => ! empty($item['isMine']) || ($authorId !== null && $authorId === $this->s->meProfileId),
            ];
        }

        return $out;
    }

    /**
     * The conversation around one comment: the comment it answers first, then the other replies in
     * its thread, then the rest of the post's comments; itself left out, at most THREAD_MAX.
     *
     * @return list<array{name: string, text: string, mine: bool, reply: bool, answers: bool}>
     */
    public static function threadFor(string $urn, ?string $parent, array $around): array
    {
        $line = fn (array $c, bool $answers) => ['name' => $c['name'], 'text' => $c['text'], 'mine' => $c['mine'], 'reply' => $c['parent'] !== null, 'answers' => $answers];
        $first = [];
        $same = [];
        $rest = [];
        foreach ($around as $c) {
            if ($c['urn'] === $urn) {
                continue;
            }
            if ($parent !== null && $c['urn'] === $parent) {
                $first[] = $line($c, true);
            } elseif ($c['parent'] !== null && ($c['parent'] === ($parent ?? $urn))) {
                $same[] = $line($c, false);
            } else {
                $rest[] = $line($c, false);
            }
        }

        return array_slice(array_merge($first, $same, $rest), 0, self::THREAD_MAX);
    }

    /** The most comments kept around one comment for the AI. */
    public const THREAD_MAX = 20;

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
     * Writes the AI replies still missing: rules set to "Written by AI", and (2026-12-31, the
     * comments manager) every comment the AI writes for the admin to approve (status drafting).
     * Run by linkedin:run; returns how many were written.
     */
    public static function draftPending(int $limit = 10): int
    {
        $written = 0;
        $manager = LinkedinComment::managerReady();
        $pending = LinkedinComment::active()
            ->where(function ($q) use ($manager) {
                $q->where(fn ($r) => $r->whereIn('status', ['queued', 'held'])->whereNotNull('ruleId')
                    ->where(fn ($e) => $e->whereNull('replyText')->orWhere('replyText', '')));
                if ($manager) {
                    $q->orWhere('status', 'drafting');
                }
            })
            ->where('attempts', '<', LinkedinResults::MAX_ATTEMPTS)->orderBy('id')->limit($limit)->get();

        foreach ($pending as $comment) {
            $settings = LinkedinSetting::active()->forUser($comment->usersId)->first();
            $post = LinkedinPost::find($comment->postId);
            $drafting = $comment->status === 'drafting';
            $rule = $comment->ruleId ? LinkedinReplyRule::find($comment->ruleId) : null;
            if (! $settings || ! $post || (! $drafting && ! $rule)) {
                if ($drafting) {
                    $comment->update(['status' => 'held', 'statusNote' => 'Write the reply here']);
                }
                continue;
            }
            if (! $drafting && $rule->replyMode !== 'ai') {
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
                $w = $ai->replyInThread($comment, (string) $post->body, optional($rule)->aiInstructions, $comment->aiNote);
                $fresh = $comment->fresh();
                // approved, skipped or written by the admin while the AI was writing: theirs stays
                if (! $fresh || $fresh->status !== $comment->status || ($drafting === false && trim((string) $fresh->replyText) !== '')) {
                    continue;
                }
                $fresh->update(['replyText' => $w['reply'] !== '' ? $w['reply'] : null, 'lastError' => null]
                    + ($manager ? ['aiDraft' => $w['reply'] !== '' ? $w['reply'] : null, 'aiSkip' => $w['skip'], 'aiWhy' => $w['why'], 'draftedAt' => LinkedinSetting::now()] : [])
                    + ($drafting ? ['status' => 'held', 'statusNote' => $w['skip'] ? 'The AI advises skipping this one' : 'Written by the AI: check it, then approve'] : [])
                    // a rule that sends by itself: a comment the AI would skip (spam, a bot) waits for the admin instead
                    + (! $drafting && $w['skip'] && $fresh->status === 'queued' ? ['status' => 'held', 'statusNote' => 'The AI advises skipping this one: approve it or skip it'] : []));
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
