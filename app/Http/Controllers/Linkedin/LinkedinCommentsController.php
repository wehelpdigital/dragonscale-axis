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
 */
class LinkedinCommentsController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Comments');
        }

        return view('linkedin.comments', [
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
            default => $query->where('status', 'held'),
        };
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
                'post' => isset($posts[$c->postId]) ? ['id' => $c->postId, 'excerpt' => $posts[$c->postId]->excerpt(80), 'url' => $posts[$c->postId]->linkedinUrl()] : null,
            ])->values(),
            'counts' => [
                'review' => (int) ($counts['held'] ?? 0),
                'queued' => (int) ($counts['queued'] ?? 0),
                'replied' => (int) ($counts['replied'] ?? 0),
                'other' => (int) (($counts['new'] ?? 0) + ($counts['skipped'] ?? 0) + ($counts['failed'] ?? 0)),
            ],
        ]);
    }

    /** approve (with the text as edited) | skip | retry | draft (ask the AI now) */
    public function action(Request $request)
    {
        $comment = LinkedinComment::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $comment) {
            return $this->fail('Comment not found.', 404);
        }
        $action = (string) $request->input('action');

        if ($action === 'approve') {
            if (! in_array($comment->status, ['new', 'held', 'failed', 'skipped'], true)) {
                return $this->fail('This comment is already ' . strtolower(LinkedinComment::STATUSES[$comment->status] ?? $comment->status) . '.');
            }
            $text = trim(str_replace("\r\n", "\n", (string) $request->input('replyText', $comment->replyText)));
            if ($text === '') {
                return $this->fail('Write the reply first.');
            }
            if (mb_strlen($text) > 1250) {
                return $this->fail('A comment reply can be up to 1,250 characters.');
            }
            $comment->update(['status' => 'queued', 'replyText' => $text, 'likeIt' => $request->has('like') ? $request->boolean('like') : $comment->likeIt,
                'attempts' => 0, 'lastError' => null, 'statusNote' => 'Approved by you']);
            $hint = $this->settings()->commentsEnabled ? '' : ' Comment replies are switched off in Settings, so it waits until you switch them on.';

            return $this->json(null, 'Reply queued; the extension posts it shortly.' . $hint);
        }
        if ($action === 'skip') {
            if (in_array($comment->status, ['replied'], true)) {
                return $this->fail('This comment was already answered.');
            }
            $comment->update(['status' => 'skipped', 'statusNote' => 'Skipped by you', 'dmStatus' => $comment->dmStatus === 'queued' ? 'skipped' : $comment->dmStatus]);

            return $this->json(null, 'Skipped.');
        }
        if ($action === 'draft') {
            $post = LinkedinPost::find($comment->postId);
            $rule = $comment->ruleId ? LinkedinReplyRule::find($comment->ruleId) : null;
            try {
                $text = (new LinkedinAi($this->settings()))->replyToComment($comment, (string) optional($post)->body, optional($rule)->aiInstructions);
            } catch (\RuntimeException $e) {
                return $this->fail($e->getMessage(), 422);
            }

            return $this->json(['text' => $text], 'Draft written; check it, then approve.');
        }

        return $this->fail('Unknown action.');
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
