<?php

namespace App\Http\Controllers\Facebook;

use App\Http\Controllers\Controller;
use App\Models\FbcComment;
use App\Models\FbcInvite;
use App\Models\FbcLog;
use App\Models\StudioShareSetting;
use App\Services\FbComments\FbcPace;
use App\Services\FbComments\FbComments;
use App\Services\FbComments\FbcInvites;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioVoice;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook > Comments manager (2026-12-29): the comments on John Tugare's posts read from
 * Facebook's professional dashboard by the Sharer extension (1.19.0), each with a Taglish reply
 * the AI wrote in his own way of answering; To approve (approve as it is, edit then approve,
 * write again with a note, skip), Replying (approved, waiting for its time or being written),
 * Done, Skipped. A reply approved in his own words is kept in Studio > My writing. Invite people
 * (fb-invites) works through the professional dashboard's Invite people page; Settings holds
 * the hours, the numbers and what the AI should know. The extension's side is FbComments
 * (through /api/studio-share/v1/*), the AI's FbcAi and FbcPace (fb:comments, every minute).
 */
class FbCommentsController extends Controller
{
    private const PER_PAGE = 30;

    private function uid(): int
    {
        return (int) Auth::id();
    }

    private function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function routes(): array
    {
        $out = [];
        foreach (['index', 'data', 'action', 'invites', 'invites-data', 'settings', 'settings-save'] as $r) {
            $out[lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $r))))] = route('fb-comments.' . $r);
        }
        $out['studioSettings'] = route('studio-settings.index');
        $out['writing'] = route('studio-writing.index');

        return $out;
    }

    private function page(string $view, string $tab, array $extra = [])
    {
        $installed = FbComments::installed();

        return view('facebook.comments.' . $view, array_merge(['installed' => $installed, 'tab' => $tab, 'urls' => $this->routes()], $installed ? $extra : []));
    }

    // ==================== pages ====================

    public function index(Request $request)
    {
        $focus = null;
        if (FbComments::installed() && $request->filled('id')) {
            $c = FbcComment::active()->forUser($this->uid())->find((int) $request->query('id'));
            if ($c) {
                $focus = ['id' => $c->id, 'tab' => collect(FbcComment::TABS)->search(fn ($s) => in_array($c->status, $s, true)) ?: 'review'];
            }
        }

        return $this->page('index', 'comments', ['focus' => $focus]);
    }

    public function invites()
    {
        return $this->page('invites', 'invites');
    }

    public function settings()
    {
        return $this->page('settings', 'settings', ['settings' => FbComments::installed() ? FbComments::settings($this->uid()) : FbComments::DEFAULTS, 'ai' => StudioText::available(),
            'hard' => FbcPace::HARD]);
    }

    // ==================== the status shared by the pages ====================

    private function status(int $uid): array
    {
        $now = FbComments::now();
        $c = FbComments::settings($uid);
        $row = FbComments::row($uid);
        $ss = StudioShareSetting::active()->forUser($uid)->first();
        $plan = FbcPace::today($row, $c, $now);
        $nextReply = null;
        if (FbcComment::active()->forUser($uid)->where('status', 'queued')->exists()) {
            $at = FbcPace::replyAt($row, $c, $plan, $now);
            $nextReply = $at ? ($at->lte($now) ? 'now' : $at->copy()->timezone('Asia/Manila')->format('g:i A')) : 'tomorrow';
        }
        $friendsLeft = FbcInvites::friendsLeft($uid, $c, $plan, $now);
        $nextVisit = null;
        if ($c['invites']) {
            $at = FbcPace::inviteAt($row, $c, $plan, $now, $friendsLeft > 0);
            $nextVisit = $at ? ($at->lte($now) ? 'now' : $at->copy()->timezone('Asia/Manila')->format('g:i A')) : 'tomorrow';
        }
        $paused = $row->pausedUntil && $row->pausedUntil->gt($now);

        return [
            'enabled' => $c['enabled'],
            'invites' => $c['invites'],
            'hours' => $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00',
            'inHours' => FbComments::inHours($c, $now),
            'paused' => $paused ? ['until' => $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A'), 'why' => $row->pauseReason] : null,
            'ai' => StudioText::available(),
            'extension' => [
                'connected' => (bool) ($ss && $ss->agentTokenHash),
                'version' => $ss && $ss->agentVersion ? (string) $ss->agentVersion : null,
                'needs' => FbComments::MIN_AGENT,
                'can' => FbComments::agentCan($ss),
                'seen' => $ss && $ss->agentSeenAt ? $ss->agentSeenAt->diffForHumans() : null,
                'seenRecently' => $ss && $ss->agentSeenAt && $ss->agentSeenAt->gt($now->copy()->subMinutes(10)),
                'state' => $ss ? $ss->agentState : null,
                'message' => $ss ? $ss->agentMessage : null,
            ],
            'read' => [
                'at' => $row->lastReadAt ? $row->lastReadAt->diffForHumans() : null,
                'note' => $row->lastReadNote,
                'next' => $row->nextReadAt && $row->nextReadAt->gt($now) ? $row->nextReadAt->copy()->timezone('Asia/Manila')->format('g:i A') : null,
                'asked' => (bool) $row->readAsked,
            ],
            'plan' => [
                'by' => $plan['by'],
                'why' => $plan['why'],
                'replies' => (int) $plan['replies'],
                'repliesDone' => FbcPace::repliesToday($uid, $now),
                'perHour' => (int) $plan['perHour'],
                'gap' => $plan['gapMin'] . '–' . $plan['gapMax'] . ' min',
                'windows' => array_map(fn ($w) => date('g:i A', strtotime($w['from'])) . '–' . date('g:i A', strtotime($w['to'])), $plan['windows']),
                'invites' => (int) $plan['invites'],
                'invitesDone' => FbcPace::invitesToday($uid, $now),
                'friends' => (int) $plan['friends'],
                'friendsDone' => FbcPace::invitesToday($uid, $now, 'friend'),
                'perVisit' => (int) $plan['perVisit'],
            ],
            'nextReply' => $nextReply,
            'nextVisit' => $nextVisit,
            'lastVisit' => ['at' => $row->lastInviteAt ? $row->lastInviteAt->diffForHumans() : null, 'note' => $row->lastInviteNote],
            'counts' => FbComments::counts($uid)['tabs'],
            'learned' => StudioVoice::installed() ? \App\Models\StudioVoiceSample::active()->forUser($uid)->where('source', 'comment')->count() : 0,
        ];
    }

    private function item(FbcComment $c): array
    {
        $post = trim((string) $c->postText);

        return [
            'id' => $c->id,
            'status' => $c->status,
            'statusLabel' => FbcComment::STATUSES[$c->status] ?? $c->status,
            'author' => $c->authorName,
            'authorUrl' => $c->authorUrl,
            'text' => $c->text,
            'media' => (bool) $c->hasMedia,
            'when' => $c->whenText,
            'found' => $c->foundAt ? $c->foundAt->diffForHumans() : null,
            'post' => $post !== '' ? mb_substr($post, 0, 700) . (mb_strlen($post) > 700 ? '…' : '') : null,
            'postAuthor' => $c->postAuthor,
            'postUrl' => $c->postUrl,
            'commentUrl' => $c->commentUrl ?: $c->postUrl,
            'draft' => $c->draft,
            'reply' => $c->reply,
            'edited' => (bool) $c->edited,
            'aiSkip' => (bool) $c->aiSkip,
            'aiWhy' => $c->aiWhy,
            'aiNote' => $c->aiNote,
            'error' => $c->lastError,
            'approved' => $c->approvedAt ? $c->approvedAt->diffForHumans() : null,
            'replied' => $c->repliedAt ? $c->repliedAt->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null,
            'replyUrl' => $c->replyUrl,
            'via' => $c->replyVia,
        ];
    }

    /** ?tab=review|queued|done|skipped&q=&page=&id= → {items, more, status, log} */
    public function data(Request $request)
    {
        if (! FbComments::installed()) {
            return $this->fail('The Comments manager is not installed yet (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        $tab = array_key_exists((string) $request->query('tab'), FbcComment::TABS) ? (string) $request->query('tab') : 'review';
        $page = max(1, (int) $request->query('page', 1));
        $q = FbcComment::active()->forUser($uid);
        if ($request->filled('id')) {
            $q->whereKey((int) $request->query('id'));
        } else {
            $q->whereIn('status', FbcComment::TABS[$tab]);
            $words = trim((string) $request->query('q'));
            if ($words !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($words, 0, 100)) . '%';
                $q->where(fn ($w) => $w->where('authorName', 'like', $like)->orWhere('text', 'like', $like)->orWhere('draft', 'like', $like)
                    ->orWhere('reply', 'like', $like)->orWhere('postText', 'like', $like));
            }
        }
        $order = match ($tab) {
            'done' => fn ($x) => $x->orderByDesc('repliedAt')->orderByDesc('id'),
            'queued' => fn ($x) => $x->orderBy('approvedAt')->orderBy('id'),
            'skipped' => fn ($x) => $x->orderByDesc('skippedAt')->orderByDesc('id'),
            default => fn ($x) => $x->orderByRaw("CASE WHEN status = 'review' THEN 0 ELSE 1 END")->orderByDesc('foundAt')->orderByDesc('id'),
        };
        $rows = $order($q)->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE + 1)->get();

        return $this->ok([
            'items' => $rows->take(self::PER_PAGE)->map(fn ($c) => $this->item($c))->values(),
            'more' => $rows->count() > self::PER_PAGE,
            'status' => $this->status($uid),
            'log' => FbcLog::forUser($uid)->orderByDesc('id')->limit(30)->get()->map(fn ($l) => [
                'kind' => $l->kind, 'message' => $l->message, 'at' => $l->created_at ? $l->created_at->diffForHumans() : '', 'commentId' => $l->commentId,
            ]),
        ]);
    }

    /**
     * {action, id?, reply?, note?, ids?}: approve (with the words shown), skip, back (to To approve),
     * rewrite (the AI writes again, with a note), there (a reply that may have gone is there), retry,
     * approveAll (every reply shown with words), readNow, switch (on / off).
     */
    public function action(Request $request)
    {
        if (! FbComments::installed()) {
            return $this->fail('The Comments manager is not installed yet (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        $action = (string) $request->input('action');
        if ($action === 'readNow') {
            FbComments::readNow($uid);

            return $this->ok(null, 'The extension reads the Comments manager at its next step (within a few minutes, while Chrome is open).');
        }
        if ($action === 'switch') {
            $what = $request->input('what') === 'invites' ? 'invites' : 'enabled';
            $on = $request->boolean('on');
            FbComments::saveSettings($uid, [$what => $on]);

            return $this->ok(['status' => $this->status($uid)], $what === 'invites'
                ? ($on ? 'Invite people is on: a few people are invited at a time, at the day\'s pace.' : 'Invite people is off.')
                : ($on ? 'The Comments manager is on: the comments on your posts are read and the AI writes replies for your OK.' : 'The Comments manager is off: nothing is read or written (approved replies wait).'));
        }
        if ($action === 'approveAll') {
            $ids = array_slice(array_map('intval', (array) $request->input('ids', [])), 0, 100);
            $n = 0;
            $learned = 0;
            foreach (FbcComment::active()->forUser($uid)->whereIn('id', $ids)->where('status', 'review')->whereNotNull('draft')->get() as $c) {
                try {
                    $r = FbComments::approve($c, (string) $c->draft);
                    $n++;
                    $learned += $r['learned'] ? 1 : 0;
                } catch (\RuntimeException $e) {
                    // left in To approve
                }
            }

            return $this->ok(['approved' => $n], $n ? $n . ' repl' . ($n === 1 ? 'y' : 'ies') . ' approved: they go out one at a time, at the day\'s pace.' : 'There was no reply with words to approve.');
        }
        $c = FbcComment::active()->forUser($uid)->find((int) $request->input('id'));
        if (! $c) {
            return $this->fail('That comment was not found.', 404);
        }
        try {
            switch ($action) {
                case 'approve':
                    $v = Validator::make($request->all(), ['reply' => 'required|string|max:2000'], ['reply.required' => 'Write the reply first.', 'reply.max' => 'A reply can be 2,000 letters at most.']);
                    if ($v->fails()) {
                        return $this->fail($v->errors()->first());
                    }
                    $r = FbComments::approve($c, (string) $request->input('reply'));

                    return $this->ok(['item' => $this->item($c->fresh()), 'status' => $this->status($uid)], 'Approved: it goes out at the day\'s pace.'
                        . ($r['learned'] ? ' Your words were kept in My writing, for the AI to learn from.' : ''));
                case 'skip':
                    FbComments::skip($c);

                    return $this->ok(['status' => $this->status($uid)], 'Skipped: no reply goes to this comment.');
                case 'back':
                    FbComments::back($c);

                    return $this->ok(['status' => $this->status($uid)], 'Back in To approve.');
                case 'there':
                    FbComments::confirmDone($c);

                    return $this->ok(['status' => $this->status($uid)], 'Marked as replied.');
                case 'retry':
                    if (! in_array($c->status, ['unsure', 'failed'], true)) {
                        return $this->fail('Only a reply that did not go can be tried again.');
                    }
                    FbComments::approve($c, (string) ($c->reply ?: $c->draft));

                    return $this->ok(['status' => $this->status($uid)], 'It is tried again at the day\'s pace (if your reply is under the comment already, it is not written twice).');
                case 'rewrite':
                    if (! StudioText::available()) {
                        return $this->fail('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
                    }
                    FbComments::rewrite($c, mb_substr(trim((string) $request->input('note')), 0, 400));

                    return $this->ok(['item' => $this->item($c->fresh()), 'status' => $this->status($uid)], 'The AI writes it again within a minute or two.');
            }
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->fail('Unknown action.');
    }

    /** {status, people: the newest invited, numbers} */
    public function invitesData()
    {
        if (! FbComments::installed()) {
            return $this->fail('The Comments manager is not installed yet (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        $now = FbComments::now();

        return $this->ok([
            'status' => $this->status($uid),
            'numbers' => FbComments::inviteCounts($uid, $now),
            'people' => FbcInvite::active()->forUser($uid)->orderByDesc('id')->limit(100)->get()->map(fn ($p) => [
                'name' => $p->name, 'url' => $p->url, 'kind' => $p->kind, 'state' => $p->state,
                'at' => $p->doneAt ? $p->doneAt->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null,
            ]),
            'log' => FbcLog::forUser($uid)->whereIn('kind', ['invite', 'limit', 'error', 'plan'])->orderByDesc('id')->limit(20)->get()->map(fn ($l) => [
                'kind' => $l->kind, 'message' => $l->message, 'at' => $l->created_at ? $l->created_at->diffForHumans() : '',
            ]),
        ]);
    }

    public function settingsSave(Request $request)
    {
        if (! FbComments::installed()) {
            return $this->fail('The Comments manager is not installed yet (php artisan migrate).', 503);
        }
        $v = Validator::make($request->all(), [
            'dayStart' => 'required|integer|min:5|max:20',
            'dayEnd' => 'required|integer|min:8|max:24',
            'readEvery' => 'required|integer|min:15|max:360',
            'repliesPerDay' => 'required|integer|min:1|max:' . FbcPace::HARD['replies'],
            'gapMin' => 'required|integer|min:2|max:120',
            'gapMax' => 'required|integer|min:3|max:240',
            'perHour' => 'required|integer|min:1|max:' . FbcPace::HARD['perHour'],
            'about' => 'nullable|string|max:2000',
            'invitesPerDay' => 'required|integer|min:1|max:' . FbcPace::HARD['invites'],
            'perVisit' => 'required|integer|min:1|max:10',
            'friendsPerDay' => 'required|integer|min:0|max:' . FbcPace::HARD['friends'],
        ], [
            '*.required' => 'Fill in every number.',
            '*.integer' => 'Use whole numbers.',
            '*.min' => 'One of the numbers is too small (:attribute).',
            '*.max' => 'One of the numbers is too big (:attribute, at most :max).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ((int) $request->input('dayEnd') <= (int) $request->input('dayStart') + 2) {
            return $this->fail('The hours need at least three hours between the start and the end.');
        }
        if ((int) $request->input('gapMax') <= (int) $request->input('gapMin')) {
            return $this->fail('The longest gap must be longer than the shortest one.');
        }
        $values = $request->only(['dayStart', 'dayEnd', 'readEvery', 'repliesPerDay', 'gapMin', 'gapMax', 'perHour', 'about', 'invitesPerDay', 'perVisit', 'friendsPerDay']);
        foreach (['aiPace', 'addFriends'] as $k) {
            $values[$k] = $request->boolean($k);
        }
        $values['about'] = (string) ($values['about'] ?? '');
        $saved = FbComments::saveSettings($this->uid(), $values);

        return $this->ok(['settings' => $saved], 'Saved. Today\'s pace is planned again within these numbers.');
    }
}
