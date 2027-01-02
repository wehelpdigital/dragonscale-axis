<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportTemplate;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Support\SupportActions;
use App\Modules\VetDentistry\Services\Support\SupportAi;
use App\Modules\VetDentistry\Services\Support\SupportCourse;
use App\Modules\VetDentistry\Services\Support\SupportHtml;
use App\Modules\VetDentistry\Services\Support\SupportMail;
use App\Modules\VetDentistry\Services\Support\SupportMerge;
use App\Modules\VetDentistry\Services\Support\SupportSend;
use App\Modules\VetDentistry\Services\Support\SupportSettings;
use App\Modules\VetDentistry\Services\Support\SupportTickets;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** Email support > Tickets: the list, a ticket's page, and everything done on it (every send and change after approval). */
class SupportTicketsController extends SupportBaseController
{
    private const PER_PAGE = 25;

    public function index(Request $request)
    {
        return view('vd::support.tickets', $this->top('tickets') + [
            'users' => $this->users(),
            'mailReady' => $this->installed() && SupportMail::canRead(),
            'mailOn' => $this->installed() && (bool) SupportSettings::get('mail.on'),
            'urls' => ['data' => route('vd-support.data'), 'ticket' => route('vd-support.ticket'), 'new' => route('vd-support.new'), 'settings' => route('vd-support.settings')],
        ]);
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('Email support is not installed yet (php artisan migrate).', 503);
        }
        $me = (int) Auth::id();
        $f = $request->only(['status', 'assignee', 'q', 'unread', 'priority']);
        $page = max(1, (int) $request->query('page', 1));
        $q = SupportTickets::query($f, $me)->orderByRaw("case when status in ('new','open') and lastFrom = 'customer' then 0 else 1 end")->orderByDesc('lastMessageAt')->orderByDesc('id');
        $rows = $q->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE + 1)->get();
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE);
        $ids = $rows->pluck('id')->all();
        $last = [];
        foreach (VdSupportMessage::active()->whereIn('ticketId', $ids)->whereIn('kind', ['in', 'out'])->orderByDesc('id')->get(['ticketId', 'kind', 'bodyText', 'bodyHtml']) as $m) {
            $last[$m->ticketId] ??= SupportHtml::preview(SupportHtml::text($m->bodyText, $m->bodyHtml), 150);
        }
        $ai = VdSupportDraft::active()->whereIn('ticketId', $ids)->where('status', 'draft')->where('source', 'ai')->pluck('ticketId')->flip()->all();
        $users = User::whereIn('id', $rows->pluck('assigneeId')->filter()->unique())->pluck('name', 'id')->all();

        return $this->ok('', [
            'items' => $rows->map(fn (VdSupportTicket $t) => [
                'id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'name' => $t->customerName, 'email' => $t->customerEmail,
                'status' => $t->status, 'statusLabel' => VdSupportTicket::STATUSES[$t->status] ?? $t->status, 'priority' => $t->priority,
                'assignee' => $t->assigneeId ? ($users[$t->assigneeId] ?? 'Someone') : null, 'tags' => array_values((array) $t->tags),
                'at' => $t->lastMessageAt ? $this->when($t->lastMessageAt) : '', 'lastFrom' => $t->lastFrom, 'unread' => (bool) $t->unread,
                'preview' => $last[$t->id] ?? '', 'count' => (int) $t->messageCount, 'aiReady' => isset($ai[$t->id]), 'aiState' => $t->aiState,
                'url' => route('vd-support.ticket', ['id' => $t->id]),
            ])->values(),
            'more' => $more,
            'counts' => SupportTickets::counts($me),
        ]);
    }

    /** "New email": a ticket we start, with its first email as a draft (sent after Approve on its page). */
    public function create(Request $request)
    {
        $v = Validator::make($request->all(), [
            'email' => 'required|email|max:190', 'name' => 'nullable|string|max:190', 'subject' => 'required|string|max:200', 'body' => 'nullable|string|max:20000',
        ], [
            'email.required' => 'Write the customer\'s email address.', 'email.email' => 'That is not an email address.',
            'subject.required' => 'Write a subject.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = Auth::user();
        $t = SupportTickets::open(['customerEmail' => $request->input('email'), 'customerName' => $request->input('name'), 'subject' => $request->input('subject'),
            'status' => 'open', 'lastFrom' => 'agent', 'unread' => false, 'assigneeId' => $user->id], $user->id);
        VdSupportEvent::log($t->id, 'created', $user->name . ' started this ticket to ' . $t->customerEmail . '.', [], $user->id);
        SupportSend::saveDraft($t, $user, ['subject' => SupportTickets::outSubject($t, $request->input('subject'), false), 'body' => (string) $request->input('body', '')]);

        return $this->ok('Ticket ' . $t->number . ' started. Check the email and press Approve and send.', ['url' => route('vd-support.ticket', ['id' => $t->id])]);
    }

    public function show(Request $request)
    {
        if (! $this->installed()) {
            return view('vd::support.tickets', $this->top('tickets') + ['users' => [], 'mailReady' => false, 'mailOn' => false, 'urls' => []]);
        }
        $t = $this->ticket($request->query('id'));
        if (! $t) {
            return redirect()->route('vd-support.index')->with('error', 'That ticket was not found.');
        }

        return view('vd::support.ticket', $this->top('tickets') + [
            'ticket' => $t,
            'users' => $this->users(),
            'fields' => SupportMerge::fields(),
            'aiReady' => SupportAi::available(),
            'urls' => [
                'data' => route('vd-support.ticket-data', ['id' => $t->id]), 'act' => route('vd-support.ticket-act'), 'panels' => route('vd-support.ticket-panels', ['id' => $t->id]),
                'list' => route('vd-support.index'), 'ticket' => route('vd-support.ticket'), 'keapAct' => route('vd-support.keap-act'), 'accessAct' => route('vd-support.access-act'),
                'keap' => route('vd-support.keap'), 'access' => route('vd-support.access'), 'settings' => route('vd-support.settings'), 'templates' => route('vd-support.templates'),
                'lists' => route('vd-support.keap-lists'), 'prompts' => route('vd-support.prompts'),
            ],
        ]);
    }

    public function showData(Request $request)
    {
        $t = $this->ticket($request->query('id'));
        if (! $t) {
            return $this->fail('That ticket was not found.', 404);
        }
        if ($t->unread && $request->boolean('seen')) {
            $t->forceFill(['unread' => false])->save();
            SupportTickets::forgetCounts();
        }

        return $this->ok('', $this->payload($t));
    }

    /** The customer's Keap contact and course access (the slow part, loaded after the page). */
    public function panels(Request $request)
    {
        $t = $this->ticket($request->query('id'));
        if (! $t) {
            return $this->fail('That ticket was not found.', 404);
        }
        $fresh = $request->boolean('fresh');
        $keap = ['ready' => KeapClient::configured(), 'contacts' => [], 'contact' => null, 'orders' => [], 'error' => null];
        if ($keap['ready']) {
            try {
                $client = KeapClient::make();
                $keap['contacts'] = $client->findByEmail((string) $t->customerEmail);
                $id = (string) ($t->keapContactId ?: ($keap['contacts'][0]['id'] ?? ''));
                if ($id !== '') {
                    if ($fresh) {
                        $client->forgetContact($id);
                    }
                    $keap['contact'] = $client->contact($id);
                    $keap['contact']['url'] = KeapClient::contactUrl($id);
                    if ($t->keapContactId !== $id) {
                        $t->forceFill(['keapContactId' => $id])->save();
                    }
                    try {
                        $keap['orders'] = array_slice($client->orders($id), 0, 5);
                    } catch (\Throwable $e) {
                        $keap['ordersError'] = $e->getMessage();
                    }
                }
            } catch (\Throwable $e) {
                $keap['error'] = $e->getMessage();
            }
        }
        $course = ['ready' => SupportCourse::site() !== null, 'missing' => SupportCourse::missing(), 'data' => null, 'error' => null];
        if ($course['ready']) {
            try {
                $course['data'] = SupportCourse::lookup((string) $t->customerEmail, $fresh);
            } catch (\Throwable $e) {
                $course['error'] = $e->getMessage();
            }
        }

        return $this->ok('', ['keap' => $keap, 'course' => $course]);
    }

    public function act(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'required|integer', 'action' => 'required|string|max:30',
            'body' => 'nullable|string|max:20000', 'subject' => 'nullable|string|max:255', 'text' => 'nullable|string|max:20000', 'note' => 'nullable|string|max:500',
            'actionIds' => 'nullable|array', 'actionIds.*' => 'integer',
        ], [
            'id.required' => 'Which ticket?', 'body.max' => 'The reply is too long (20,000 letters at most).', 'text.max' => 'The note is too long.', 'note.max' => 'The note for the AI is too long (500 letters at most).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $t = $this->ticket($request->input('id'));
        if (! $t) {
            return $this->fail('That ticket was not found.', 404);
        }
        $user = Auth::user();
        $action = (string) $request->input('action');

        try {
            switch ($action) {
                case 'status':
                    $s = (string) $request->input('status');
                    if (! array_key_exists($s, VdSupportTicket::STATUSES)) {
                        return $this->fail('Pick a status.');
                    }
                    SupportTickets::setStatus($t, $s, $user->id, 'by ' . $user->name);

                    return $this->ok('Status: ' . VdSupportTicket::STATUSES[$s] . '.', $this->payload($t->refresh()));
                case 'priority':
                    $p = (string) $request->input('priority');
                    if (! array_key_exists($p, VdSupportTicket::PRIORITIES) || $p === $t->priority) {
                        return $this->fail('Pick a priority.');
                    }
                    VdSupportEvent::log($t->id, 'priority', $user->name . ' set the priority to ' . VdSupportTicket::PRIORITIES[$p] . '.', [], $user->id);
                    $t->forceFill(['priority' => $p])->save();

                    return $this->ok('Priority: ' . VdSupportTicket::PRIORITIES[$p] . '.', $this->payload($t));
                case 'assign':
                    $to = (int) $request->input('assigneeId', 0);
                    $who = $to ? User::find($to) : null;
                    if ($to && ! $who) {
                        return $this->fail('That person was not found.');
                    }
                    $t->forceFill(['assigneeId' => $who?->id])->save();
                    VdSupportEvent::log($t->id, 'assigned', $who ? $user->name . ' gave the ticket to ' . $who->name . '.' : $user->name . ' took the ticket off everyone.', [], $user->id);

                    return $this->ok($who ? 'Given to ' . $who->name . '.' : 'Not given to anyone.', $this->payload($t));
                case 'tags':
                    $tags = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 30), preg_split('/,/', (string) $request->input('tags', ''))))));
                    $t->forceFill(['tags' => array_slice($tags, 0, 12)])->save();
                    VdSupportEvent::log($t->id, 'tags', $user->name . ' set the tags: ' . ($tags ? implode(', ', $tags) : 'none') . '.', [], $user->id);

                    return $this->ok('Tags saved.', $this->payload($t));
                case 'note':
                    $text = trim((string) $request->input('text'));
                    if ($text === '') {
                        return $this->fail('Write the note first.');
                    }
                    VdSupportMessage::create(['ticketId' => $t->id, 'kind' => 'note', 'fromName' => $user->name, 'bodyText' => $text, 'at' => Carbon::now('Asia/Manila'),
                        'usersId' => $user->id, 'delete_status' => 'active']);
                    VdSupportEvent::log($t->id, 'note', $user->name . ' added an internal note.', [], $user->id);

                    return $this->ok('Note added (the customer does not see it).', $this->payload($t));
                case 'read':
                    $t->forceFill(['unread' => $request->boolean('unread')])->save();
                    SupportTickets::forgetCounts();

                    return $this->ok($t->unread ? 'Marked as unread.' : 'Marked as read.', $this->payload($t));
                case 'save':
                    $d = SupportSend::saveDraft($t, $user, $request->only(['draftId', 'subject', 'body', 'cc']));

                    return $this->ok('Draft saved. It is not sent until you press Approve and send.', $this->payload($t) + ['savedDraft' => $d->id]);
                case 'send':
                    $d = $this->draft($t, $request->input('draftId'));
                    if (! $d || in_array($d->status, ['draft', 'failed'], true)) {
                        $d = SupportSend::saveDraft($t, $user, $request->only(['draftId', 'subject', 'body', 'cc']));
                    }
                    $r = SupportSend::approve($t, $d, $user, [
                        'actionIds' => (array) $request->input('actionIds', []), 'statusAfter' => $request->input('statusAfter'),
                        'confirmed' => $request->boolean('confirmed'), 'again' => $request->boolean('again'),
                    ]);
                    $t->refresh();
                    if (! $r['ok']) {
                        return $this->fail($r['message'], 422, $this->payload($t) + ['needsConfirm' => (bool) ($r['needsConfirm'] ?? false), 'unknown' => $r['unknown'] ?? []]);
                    }

                    return $this->ok($r['message'], $this->payload($t));
                case 'discard':
                    $d = $this->draft($t, $request->input('draftId'));
                    if (! $d || ! SupportSend::discard($t, $d, $user)) {
                        return $this->fail('There is no draft to throw away.');
                    }

                    return $this->ok('Draft thrown away.', $this->payload($t));
                case 'sent':
                    $d = $this->draft($t, $request->input('draftId'));
                    if (! $d || ! SupportSend::markSent($t, $d, $user)) {
                        return $this->fail('Only a reply whose sending was unclear can be marked as gone.');
                    }

                    return $this->ok('Marked as sent.', $this->payload($t));
                case 'ai':
                    @set_time_limit(300);
                    $d = SupportAi::draft($t, $user, (string) $request->input('note', ''));
                    $n = VdSupportAction::where('draftId', $d->id)->count();

                    return $this->ok('The AI wrote a reply' . ($n ? ' and proposed ' . $n . ' change' . ($n === 1 ? '' : 's') : '') . '. Read it, change it if needed, then approve.', $this->payload($t->refresh()));
                case 'action_approve':
                case 'action_retry':
                    $a = $this->action($t, $request->input('actionId'));
                    if (! $a) {
                        return $this->fail('That change was not found.', 404);
                    }
                    $a = SupportActions::run($a, $user, $action === 'action_retry');

                    return $a->status === 'done' ? $this->ok('Done: ' . $a->label . '.', $this->payload($t->refresh()))
                        : $this->fail(($a->status === 'unknown' ? 'Not sure it was done: ' : 'Not done: ') . $a->error, 422, $this->payload($t->refresh()));
                case 'action_reject':
                    $a = $this->action($t, $request->input('actionId'));
                    if (! $a) {
                        return $this->fail('That change was not found.', 404);
                    }
                    SupportActions::reject($a, $user);

                    return $this->ok('Rejected: nothing was changed.', $this->payload($t));
                case 'action_done':
                    $a = $this->action($t, $request->input('actionId'));
                    if (! $a) {
                        return $this->fail('That change was not found.', 404);
                    }
                    SupportActions::markDone($a, $user);

                    return $this->ok('Marked as done.', $this->payload($t));
                case 'template':
                    $tpl = VdSupportTemplate::active()->find((int) $request->input('templateId'));
                    if (! $tpl) {
                        return $this->fail('That template was not found.', 404);
                    }
                    $body = SupportMerge::render((string) $tpl->body, $t, $user);
                    $subject = trim((string) $tpl->subject) !== '' ? SupportMerge::render((string) $tpl->subject, $t, $user) : null;

                    return $this->ok('', ['body' => $body['text'], 'subject' => $subject ? SupportTickets::outSubject($t, $subject['text']) : null,
                        'unknown' => array_values(array_unique(array_merge($body['unknown'], $subject['unknown'] ?? []))), 'empty' => $body['empty'], 'notes' => $body['notes']]);
                case 'preview':
                    $r = SupportMerge::render((string) $request->input('body', ''), $t, $user);

                    return $this->ok('', $r);
                case 'delete':
                    $t->forceFill(['delete_status' => 'deleted'])->save();
                    VdSupportEvent::log($t->id, 'deleted', $user->name . ' deleted the ticket.', [], $user->id);
                    SupportTickets::forgetCounts();

                    return $this->ok('Ticket deleted.', ['url' => route('vd-support.index')]);
            }
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage(), 422, $this->payload($t->refresh()));
        }

        return $this->fail('Unknown action.');
    }

    public function waiting()
    {
        return $this->ok('', ['count' => SupportTickets::waitingCount()]);
    }

    // ---------------------------------------------------------------- the ticket's JSON

    private function payload(VdSupportTicket $t): array
    {
        $userNames = User::query()->pluck('name', 'id')->all();
        $messages = VdSupportMessage::active()->where('ticketId', $t->id)->orderBy('at')->orderBy('id')->get()->map(fn (VdSupportMessage $m) => [
            'id' => $m->id, 'kind' => $m->kind, 'fromEmail' => $m->fromEmail, 'fromName' => $m->fromName, 'toEmail' => $m->toEmail,
            'cc' => array_values((array) ($m->cc ?? [])), 'subject' => $m->subject, 'at' => $this->when($m->at ?? $m->created_at),
            'html' => $m->kind === 'in' && $m->bodyHtml ? SupportHtml::clean($m->bodyHtml) : null,
            'text' => $m->kind === 'in' && $m->bodyHtml && trim((string) $m->bodyText) === '' ? SupportHtml::htmlToText((string) $m->bodyHtml) : (string) $m->bodyText,
            'by' => $m->usersId ? ($userNames[$m->usersId] ?? null) : null, 'approvedBy' => $m->approvedBy ? ($userNames[$m->approvedBy] ?? null) : null,
        ])->values();
        $d = SupportTickets::currentDraft($t);
        $actions = VdSupportAction::active()->where('ticketId', $t->id)->orderByDesc('id')->limit(60)->get()->map(fn (VdSupportAction $a) => [
            'id' => $a->id, 'kind' => $a->kind, 'label' => $a->label, 'why' => $a->why, 'status' => $a->status, 'error' => $a->error,
            'said' => is_array($a->result) ? ($a->result['said'] ?? null) : null, 'by' => $a->proposedBy, 'draftId' => $a->draftId,
            'approvedBy' => $a->approvedBy ? ($userNames[$a->approvedBy] ?? null) : null, 'at' => $this->when($a->approvedAt ?? $a->created_at),
        ])->values();
        $events = VdSupportEvent::active()->where('ticketId', $t->id)->orderByDesc('id')->limit(80)->get()->map(fn (VdSupportEvent $e) => [
            'kind' => $e->kind, 'message' => $e->message, 'by' => $e->usersId ? ($userNames[$e->usersId] ?? null) : null, 'at' => $this->when($e->created_at),
        ])->values();
        $others = VdSupportTicket::active()->where('customerEmail', $t->customerEmail)->where('id', '!=', $t->id)->orderByDesc('lastMessageAt')->limit(8)->get()
            ->map(fn ($o) => ['number' => $o->number, 'subject' => $o->subject, 'status' => VdSupportTicket::STATUSES[$o->status] ?? $o->status,
                'url' => route('vd-support.ticket', ['id' => $o->id]), 'at' => $o->lastMessageAt ? $this->when($o->lastMessageAt) : ''])->values();
        $follow = $t->followUpOf ? VdSupportTicket::find($t->followUpOf) : null;

        return [
            'ticket' => [
                'id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'email' => $t->customerEmail, 'name' => $t->customerName,
                'firstName' => $t->firstName(), 'status' => $t->status, 'priority' => $t->priority, 'assigneeId' => $t->assigneeId,
                'tags' => array_values((array) $t->tags), 'unread' => (bool) $t->unread, 'created' => $this->when($t->created_at),
                'lastFrom' => $t->lastFrom, 'aiState' => $t->aiState, 'aiError' => $t->aiError, 'keapContactId' => $t->keapContactId,
                'followUpOf' => $follow ? ['number' => $follow->number, 'url' => route('vd-support.ticket', ['id' => $follow->id])] : null,
                'subjectOut' => SupportTickets::outSubject($t, null, $messages->contains(fn ($m) => in_array($m['kind'], ['in', 'out'], true))),
            ],
            'messages' => $messages,
            'draft' => $d ? [
                'id' => $d->id, 'source' => $d->source, 'status' => $d->status, 'subject' => $d->subject, 'body' => (string) $d->body,
                'cc' => implode(', ', (array) ($d->cc ?? [])), 'summary' => $d->summary, 'note' => $d->note, 'error' => $d->error,
                'research' => array_values(array_map(fn ($i) => ['tool' => $i['tool'] ?? '', 'ok' => (bool) ($i['ok'] ?? false), 'summary' => (string) ($i['summary'] ?? ''),
                    'error' => $i['error'] ?? null, 'args' => $i['args'] ?? []], (array) ($d->research ?? []))),
                'approvedBy' => $d->approvedBy ? ($userNames[$d->approvedBy] ?? null) : null, 'attempts' => (int) $d->attempts,
                'at' => $this->when($d->updated_at), 'forOlder' => $d->source === 'ai' && $d->forMessage && $messages->where('kind', 'in')->max('id') > $d->forMessage,
                'unknown' => SupportMerge::unknown((string) $d->body . ' ' . (string) $d->subject),
            ] : null,
            'actions' => $actions,
            'events' => $events,
            'others' => $others,
            'templates' => VdSupportTemplate::active()->where('isOn', true)->orderBy('templateOrder')->orderBy('name')->get(['id', 'name'])->values(),
            'mail' => ['canSend' => SupportMail::canSend(), 'signature' => (string) SupportSettings::get('mail.signature', ''), 'from' => SupportSettings::address()],
            'ai' => ['ready' => SupportAi::available()],
        ];
    }

    private function draft(VdSupportTicket $t, $id): ?VdSupportDraft
    {
        if ($id && ctype_digit((string) $id)) {
            return VdSupportDraft::active()->where('ticketId', $t->id)->find((int) $id);
        }

        return SupportTickets::currentDraft($t);
    }

    private function action(VdSupportTicket $t, $id): ?VdSupportAction
    {
        return ctype_digit((string) $id) ? VdSupportAction::active()->where('ticketId', $t->id)->find((int) $id) : null;
    }

    private function users(): array
    {
        return User::query()->where(fn ($q) => $q->whereNull('delete_status')->orWhere('delete_status', 'active'))->orderBy('name')->get(['id', 'name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->all();
    }

    private function when($at): string
    {
        if (! $at) {
            return '';
        }
        $at = Carbon::parse($at)->timezone('Asia/Manila');
        $now = Carbon::now('Asia/Manila');

        return $at->isSameDay($now) ? $at->format('g:i A') : ($at->year === $now->year ? $at->format('M j, g:i A') : $at->format('M j, Y'));
    }
}
