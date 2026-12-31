<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinReplyRule;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinMerge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * LinkedIn > Comments: the comments found on the admin's posts (approve, edit,
 * skip, or reply by hand), the rules that answer them, and which posts are
 * answered. The posts themselves are made in Studio's scheduler.
 *
 * (2026-12-31) A comments manager like Facebook's: a comment no rule answers gets
 * a reply the AI writes after reading the post and the comments around it (the
 * "AI writes a reply for every comment" switch, commentsAiAll), for the admin to
 * approve, change, write again with a note, or skip; "Approve every reply shown"
 * approves them together. A reply approved in the admin's own words is kept in
 * Studio > My writing (StudioVoice::addComment, platform linkedin), from which the
 * AI learns how they answer people.
 */
class LinkedinCommentsController extends LinkedinController
{
    /** Statuses whose reply the admin can still change and approve. */
    private const OPEN = ['new', 'held', 'drafting', 'failed', 'skipped'];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Comments');
        }
        $tab = (string) $request->query('tab', 'review');

        return view('linkedin.comments', [
            'tab' => in_array($tab, ['review', 'queued', 'replied', 'other', 'all'], true) ? $tab : 'review',
            'manager' => LinkedinComment::managerReady(),
            'settings' => $this->settings(),
            'statuses' => LinkedinComment::STATUSES,
            'fields' => LinkedinMerge::FIELDS,
            // Your own recent LinkedIn posts (read by the extension), each with its "Answer comments" switch.
            'posts' => LinkedinPost::active()->forUser($this->userId())->where('status', 'published')->whereNotNull('activityUrn')
                ->orderByDesc('publishedAt')->limit(30)->get(),
        ]);
    }

    /** One post's "Answer comments" switch. */
    public function autoReply(Request $request)
    {
        $post = LinkedinPost::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $post->update(['autoReply' => $request->boolean('on')]);

        return $this->json(['autoReply' => (bool) $post->autoReply], $post->autoReply ? 'Comments on this post are answered.' : 'Comments on this post are left alone.');
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $tab = (string) $request->query('tab', 'review');
        $query = LinkedinComment::active()->forUser($this->userId());
        match ($tab) {
            'queued' => $query->where('status', 'queued'),
            'replied' => $query->where('status', 'replied'),
            'other' => $query->whereIn('status', ['new', 'skipped', 'failed']),
            'all' => $query,
            default => $query->whereIn('status', ['held', 'drafting']),
        };
        $manager = LinkedinComment::managerReady();
        $rows = $query->orderByDesc('commentedAt')->orderByDesc('id')->limit(100)->get();
        $posts = LinkedinPost::whereIn('id', $rows->pluck('postId')->unique())->get()->keyBy('id');
        $rules = LinkedinReplyRule::whereIn('id', $rows->pluck('ruleId')->filter()->unique())->pluck('name', 'id');
        $counts = LinkedinComment::active()->forUser($this->userId())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return $this->json([
            'comments' => $rows->map(fn (LinkedinComment $c) => [
                'id' => $c->id,
                'authorName' => $c->authorName ?: 'LinkedIn member',
                'authorHeadline' => $c->authorHeadline,
                'authorUrl' => $c->authorPublicId ? 'https://www.linkedin.com/in/' . rawurlencode($c->authorPublicId) . '/' : null,
                'distance' => $c->authorDistance,
                'body' => $c->body,
                'isReply' => $c->parentUrn !== null,
                'when' => $c->commentedAt ? $c->commentedAt->format('M j, g:i A') : '',
                'status' => $c->status,
                'statusLabel' => LinkedinComment::STATUSES[$c->status] ?? $c->status,
                'statusBadge' => LinkedinComment::STATUS_BADGES[$c->status] ?? 'bg-secondary',
                'statusNote' => $c->statusNote,
                'rule' => $rules[$c->ruleId] ?? null,
                'replyText' => $c->replyText,
                'repliedAt' => $c->repliedAt ? $c->repliedAt->format('M j, g:i A') : null,
                'likeIt' => (bool) $c->likeIt,
                'dmText' => $c->dmText,
                'dmStatus' => $c->dmStatus,
                'lastError' => $c->lastError,
                'post' => isset($posts[$c->postId]) ? ['id' => $c->postId, 'excerpt' => $posts[$c->postId]->excerpt(80), 'url' => $posts[$c->postId]->linkedinUrl(),
                    'text' => $posts[$c->postId]->excerpt(400)] : null,
                // (2026-12-31) the conversation the AI read, and what it thought
                'thread' => $manager ? array_values(array_map(fn ($x) => [
                    'name' => (string) ($x['name'] ?? ''), 'text' => (string) ($x['text'] ?? ''), 'mine' => ! empty($x['mine']),
                    'reply' => ! empty($x['reply']), 'answers' => ! empty($x['answers']),
                ], array_filter((array) ($c->thread ?? []), 'is_array'))) : [],
                'aiSkip' => $manager && (bool) $c->aiSkip,
                'aiWhy' => $manager ? $c->aiWhy : null,
                'aiNote' => $manager ? $c->aiNote : null,
                'aiWritten' => $manager && $c->aiDraft !== null && trim((string) $c->replyText) === trim((string) $c->aiDraft),
            ])->values(),
            'aiAll' => $this->settings()->aiWritesEveryReply(),
            'counts' => [
                'review' => (int) (($counts['held'] ?? 0) + ($counts['drafting'] ?? 0)),
                'queued' => (int) ($counts['queued'] ?? 0),
                'replied' => (int) ($counts['replied'] ?? 0),
                'other' => (int) (($counts['new'] ?? 0) + ($counts['skipped'] ?? 0) + ($counts['failed'] ?? 0)),
            ],
        ]);
    }

    /**
     * approve (with the text as edited) | skip | retry | draft (ask the AI now, with an optional note)
     * | approve_all (ids: the replies shown, as they are written)
     */
    public function action(Request $request)
    {
        $action = (string) $request->input('action');
        if ($action === 'approve_all') {
            return $this->approveAll($request);
        }
        $comment = LinkedinComment::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $comment) {
            return $this->fail('Comment not found.', 404);
        }

        if ($action === 'approve') {
            if (! in_array($comment->status, self::OPEN, true)) {
                return $this->fail('This comment is already ' . strtolower(LinkedinComment::STATUSES[$comment->status] ?? $comment->status) . '.');
            }
            $text = trim(str_replace("\r\n", "\n", (string) $request->input('replyText', $comment->replyText)));
            if ($text === '') {
                return $this->fail('Write the reply first.');
            }
            if (mb_strlen($text) > 1250) {
                return $this->fail('A comment reply can be up to 1,250 characters.');
            }
            // your own words (changed from what the AI or the rule wrote, or written with none): the AI learns from them
            $was = (LinkedinComment::managerReady() ? $comment->aiDraft : null) ?? (trim((string) $comment->replyText) !== '' ? (string) $comment->replyText : null);
            $edited = $was === null || ! self::sameWords($was, $text);
            $comment->update(['status' => 'queued', 'replyText' => $text, 'likeIt' => $request->has('like') ? $request->boolean('like') : $comment->likeIt,
                'attempts' => 0, 'lastError' => null, 'statusNote' => $edited ? 'Approved by you, in your words' : 'Approved by you']);
            $learned = $edited && class_exists(\App\Services\Studio\StudioVoice::class)
                && \App\Services\Studio\StudioVoice::addComment($this->userId(), $text, (int) $comment->id, $this->contextFor($comment), 'linkedin');
            $hint = $this->settings()->commentsEnabled ? '' : ' Comment replies are switched off in Settings, so it waits until you switch them on.';

            return $this->json(['learned' => $learned], 'Reply queued; the extension posts it shortly.'
                . ($learned ? ' Your words are kept in Studio > My writing, so the AI learns how you answer.' : '') . $hint);
        }
        if ($action === 'skip') {
            if (in_array($comment->status, ['replied'], true)) {
                return $this->fail('This comment was already answered.');
            }
            $comment->update(['status' => 'skipped', 'statusNote' => 'Skipped by you', 'dmStatus' => $comment->dmStatus === 'queued' ? 'skipped' : $comment->dmStatus]);

            return $this->json(null, 'Skipped.');
        }
        if ($action === 'draft') {
            if (! in_array($comment->status, self::OPEN, true)) {
                return $this->fail($comment->status === 'replied' ? 'This comment was already answered.' : 'Its reply is approved already: cancel it first to write another.');
            }
            $note = mb_substr(trim((string) $request->input('note')), 0, 500);
            $post = LinkedinPost::find($comment->postId);
            $rule = $comment->ruleId ? LinkedinReplyRule::find($comment->ruleId) : null;
            try {
                $w = (new LinkedinAi($this->settings()))->replyInThread($comment, (string) optional($post)->body, optional($rule)->aiInstructions, $note !== '' ? $note : null);
            } catch (\RuntimeException $e) {
                return $this->fail($e->getMessage(), 422);
            }
            if (LinkedinComment::managerReady()) {
                $comment->update(['replyText' => $w['reply'] !== '' ? $w['reply'] : $comment->replyText, 'aiDraft' => $w['reply'] !== '' ? $w['reply'] : null,
                    'aiSkip' => $w['skip'], 'aiWhy' => $w['why'], 'aiNote' => $note !== '' ? $note : null, 'draftedAt' => \App\Models\LinkedinSetting::now(),
                    'lastError' => null, 'attempts' => 0]
                    + ($comment->status !== 'held' ? ['status' => 'held', 'statusNote' => $w['skip'] ? 'The AI advises skipping this one' : 'Written by the AI: check it, then approve'] : []));
            }

            return $this->json(['text' => $w['reply'], 'skip' => $w['skip'], 'why' => $w['why']],
                $w['skip'] ? 'The AI advises skipping this one' . ($w['why'] ? ': ' . $w['why'] : '') . '. A reply is written in case you want it.' : 'Reply written; check it, then approve.');
        }

        return $this->fail('Unknown action.');
    }

    /** Approve every reply shown, as it is written (the ones without words are left). */
    private function approveAll(Request $request)
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', (array) $request->input('ids', [])))), 0, 100);
        if (! $ids) {
            return $this->fail('Pick the replies to approve.');
        }
        $rows = LinkedinComment::active()->forUser($this->userId())->whereIn('id', $ids)->whereIn('status', self::OPEN)->get();
        $done = 0;
        $empty = 0;
        foreach ($rows as $c) {
            $text = trim((string) $c->replyText);
            if ($text === '' || mb_strlen($text) > 1250) {
                $empty++;
                continue;
            }
            $c->update(['status' => 'queued', 'attempts' => 0, 'lastError' => null, 'statusNote' => 'Approved by you']);
            $done++;
        }
        if (! $done) {
            return $this->fail($empty ? 'None of them has a reply written yet.' : 'Those replies are approved or answered already.');
        }
        $hint = $this->settings()->commentsEnabled ? '' : ' Comment replies are switched off in Settings, so they wait until you switch them on.';

        return $this->json(['approved' => $done], ($done === 1 ? '1 reply is' : $done . ' replies are') . ' queued; the extension posts them one by one.'
            . ($empty ? ' ' . ($empty === 1 ? '1 has' : $empty . ' have') . ' no reply yet and waits.' : '') . $hint);
    }

    /** The "AI writes a reply for every comment" switch. */
    public function aiAll(Request $request)
    {
        if (! LinkedinComment::managerReady()) {
            return $this->fail('The comments manager is not set up here yet (its migration has not run).', 503);
        }
        $s = $this->settings();
        $s->update(['commentsAiAll' => $request->boolean('on')]);
        $on = $s->aiWritesEveryReply();

        return $this->json(['aiAll' => $on], $on
            ? 'The AI writes a reply for every new comment no rule answers; they wait in To approve for your OK.' . ($s->hasAi() ? '' : ' Set up the AI in Settings first.')
            : 'Off: comments no rule answers are only listed, for you to answer.');
    }

    /** What a reply answered, kept beside it in My writing: the post (shortened) and the comment. */
    private function contextFor(LinkedinComment $c): string
    {
        $post = trim((string) optional(LinkedinPost::find($c->postId))->body);
        $first = trim((string) strtok(trim((string) $c->authorName), ' ')) ?: 'someone';

        return trim(($post !== '' ? 'LinkedIn post: ' . mb_substr($post, 0, 600) . (mb_strlen($post) > 600 ? ' […]' : '') . "\n" : '')
            . 'Comment by ' . $first . ': ' . mb_substr(trim((string) $c->body), 0, 800));
    }

    private static function sameWords(string $a, string $b): bool
    {
        $n = fn ($s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));

        return $n($a) === $n($b);
    }

    // ------------------------------------------------------------------
    // Rules
    // ------------------------------------------------------------------

    public function rules()
    {
        return $this->json(LinkedinReplyRule::active()->forUser($this->userId())->orderBy('priority')->orderBy('id')->get()
            ->map(fn (LinkedinReplyRule $r) => $r->only(['id', 'name', 'isActive', 'priority', 'matchType', 'keywords', 'replyMode', 'replyBody', 'aiInstructions', 'approval', 'likeComment', 'dmBody']))
            ->values());
    }

    public function saveRule(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'name' => 'required|string|max:120',
            'isActive' => 'nullable|boolean',
            'priority' => 'required|integer|min:1|max:999',
            'matchType' => 'required|in:any,keywords',
            'keywords' => 'nullable|required_if:matchType,keywords|string|max:500',
            'replyMode' => 'required|in:template,ai',
            'replyBody' => 'nullable|required_if:replyMode,template|string|max:1250',
            'aiInstructions' => 'nullable|string|max:2000',
            'approval' => 'required|in:review,auto',
            'likeComment' => 'nullable|boolean',
            'dmBody' => 'nullable|string|max:8000',
        ], [
            'name.required' => 'Give the rule a name.',
            'keywords.required_if' => 'List the keywords this rule looks for.',
            'replyBody.required_if' => 'Write the reply this rule sends.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }
        $rule = $request->filled('id')
            ? LinkedinReplyRule::active()->forUser($this->userId())->find((int) $request->input('id'))
            : new LinkedinReplyRule(['usersId' => $this->userId(), 'delete_status' => 'active']);
        if (! $rule) {
            return $this->fail('Rule not found.', 404);
        }
        $rule->fill([
            'name' => trim((string) $request->input('name')),
            'isActive' => $request->boolean('isActive', true),
            'priority' => (int) $request->input('priority'),
            'matchType' => (string) $request->input('matchType'),
            'keywords' => trim((string) $request->input('keywords')) ?: null,
            'replyMode' => (string) $request->input('replyMode'),
            'replyBody' => trim((string) $request->input('replyBody')) ?: null,
            'aiInstructions' => trim((string) $request->input('aiInstructions')) ?: null,
            'approval' => (string) $request->input('approval'),
            'likeComment' => $request->boolean('likeComment'),
            'dmBody' => trim((string) $request->input('dmBody')) ?: null,
        ])->save();

        return $this->json(['id' => $rule->id], 'Rule saved. It applies to comments found from now on.');
    }

    public function deleteRule(Request $request)
    {
        $rule = LinkedinReplyRule::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $rule) {
            return $this->fail('Rule not found.', 404);
        }
        $rule->update(['delete_status' => 'deleted', 'isActive' => false]);

        return $this->json(null, 'Rule deleted.');
    }
}
