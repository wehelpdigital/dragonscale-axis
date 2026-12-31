<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlySupportTicket;
use App\Models\User;
use App\Services\Meetly\MeetlyBadges;
use App\Services\Meetly\MeetlySupport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Meetly > Support: the tickets Meetly's support form sends (POST /support),
 * open ones first, with filters; a ticket's page shows the thread and the
 * client, and keeps its status (open / answered / closed) and internal notes.
 * A reply written here goes to Meetly (ticket.message), which shows it on the
 * customer's Help & support page and e-mails them; their answer comes back
 * into the thread (MeetlySupport). A new status is sent as ticket.status.
 * A ticket is closed from its page (Close ticket) or several at once from the
 * list (ticked, Close them): close().
 */
class MeetlySupportController extends MeetlyController
{
    public function index(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Support');
        }

        $status = (string) $request->input('status', 'open');
        $category = (string) $request->input('category', '');
        $search = trim((string) $request->input('q', ''));

        $tickets = MeetlySupportTicket::active()
            ->when(isset(MeetlySupportTicket::STATUSES[$status]), fn ($q) => $q->where('status', $status))
            ->when(isset(config('meetly.support_categories')[$category]), fn ($q) => $q->where('category', $category))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('number', 'like', '%'.$search.'%')
                ->orWhere('subject', 'like', '%'.$search.'%')
                ->orWhere('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('ref', $search)))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 WHEN status = 'answered' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->paginate(30)->withQueryString();

        $counts = MeetlySupportTicket::active()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        return view('meetly.support', compact('tickets', 'counts', 'status', 'category', 'search'));
    }

    public function show(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Support');
        }
        $ticket = MeetlySupportTicket::active()->find($this->id($request->query('id')));
        if (! $ticket) {
            return redirect()->route('meetly-support.index')->with('error', 'That ticket was not found.');
        }

        return view('meetly.ticket', [
            'ticket' => $ticket,
            'messages' => MeetlySupport::messages($ticket),
            'threads' => MeetlySupport::installed(),
            'client' => $ticket->ref ? MeetlyClient::active()->where('ref', $ticket->ref)->first() : null,
            'handler' => $ticket->handledBy ? User::find($ticket->handledBy) : null,
        ]);
    }

    public function save(Request $request)
    {
        $ticket = MeetlySupportTicket::active()->find($this->id($request->input('id')));
        if (! $ticket) {
            return redirect()->route('meetly-support.index')->with('error', 'That ticket was not found.');
        }
        $validator = Validator::make($request->all(), [
            'status' => ['required', 'in:'.implode(',', array_keys(MeetlySupportTicket::STATUSES))],
            'internalNotes' => ['nullable', 'string', 'max:20000'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('meetly-support.show', ['id' => $ticket->id])->withErrors($validator)->with('error', $validator->errors()->first());
        }

        app(MeetlySupport::class)->setStatus($ticket, (string) $request->input('status'), $request->input('internalNotes'), true, (int) Auth::id());

        return redirect()->route('meetly-support.show', ['id' => $ticket->id])->with('success', 'Ticket saved.');
    }

    /**
     * Close one ticket (its page's Close ticket) or the ticked ones (the list's Close them),
     * 2026-12-31, the user: "for the support like in lemon juice, also have an option to close it
     * and have a check multiple to close as well and it should remove the counter as well". The
     * sidebar's number counts open tickets, so a closed one leaves it on the next page; Meetly
     * hears each as ticket.status (several: sent after the answer). Closed ones are skipped.
     */
    public function close(Request $request, MeetlySupport $support)
    {
        $single = ! $request->has('ids');
        $validator = Validator::make($request->all(), [
            'ids' => ['required_without:id', 'array', 'max:200'],
            'ids.*' => ['integer'],
            'id' => ['required_without:ids', 'integer'],
        ], [
            'ids.required_without' => 'Tick the tickets to close.',
            'id.required_without' => 'Tick the tickets to close.',
            'ids.max' => 'Close at most 200 tickets at once.',
        ]);
        if ($validator->fails()) {
            return $request->expectsJson()
                ? $this->fail($validator->errors()->first())
                : redirect()->route('meetly-support.index')->with('error', $validator->errors()->first());
        }

        $ids = $single ? [$this->id($request->input('id'))] : array_map(fn ($id) => $this->id($id), (array) $request->input('ids'));
        $ids = array_values(array_unique(array_filter($ids)));
        $tickets = MeetlySupportTicket::active()->whereIn('id', $ids)->where('status', '!=', MeetlySupportTicket::CLOSED)->get();
        foreach ($tickets as $ticket) {
            $support->setStatus($ticket, MeetlySupportTicket::CLOSED, null, false, (int) Auth::id(), $tickets->count() > 1);
        }
        MeetlyBadges::forget();

        $closed = $tickets->count();
        $skipped = count($ids) - $closed;
        $message = $closed === 0
            ? 'Nothing was closed: '.(count($ids) === 1 ? 'that ticket is' : 'those tickets are').' closed already or not there.'
            : ($closed === 1 ? 'Ticket '.$tickets->first()->number.' is closed.' : $closed.' tickets are closed.')
                .' The client'.($closed === 1 ? ' sees it' : 's see them').' as closed in Meetly.'
                .($skipped > 0 ? ' '.$skipped.' '.($skipped === 1 ? 'was' : 'were').' closed already.' : '');

        if ($request->expectsJson()) {
            return $closed === 0 ? $this->fail($message, 409, ['closed' => 0, 'skipped' => $skipped])
                : $this->json(['closed' => $closed, 'skipped' => $skipped], $message);
        }
        $back = $single && $ids !== [] ? redirect()->route('meetly-support.show', ['id' => $ids[0]]) : redirect()->route('meetly-support.index');

        return $back->with($closed === 0 ? 'error' : 'success', $message);
    }

    /** Staff answer on the thread: Meetly shows it to the customer and e-mails them. */
    public function reply(Request $request, MeetlySupport $support)
    {
        $ticket = MeetlySupportTicket::active()->find($this->id($request->input('id')));
        if (! $ticket) {
            return redirect()->route('meetly-support.index')->with('error', 'That ticket was not found.');
        }
        $back = redirect()->route('meetly-support.show', ['id' => $ticket->id]);
        if (! MeetlySupport::installed()) {
            return $back->with('error', 'Replies need the latest migration (meetly_support_messages).');
        }
        $validator = Validator::make($request->all(), ['body' => ['required', 'string', 'min:2', 'max:10000']], [
            'body.required' => 'Write the reply first.',
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator, 'reply')->withInput()->with('error', $validator->errors()->first());
        }

        $user = Auth::user();
        $event = $support->staffReply($ticket, (string) $request->input('body'), (string) ($user->name ?? 'LemonJuice support'), $user->email ?? null, (int) Auth::id())['event'];

        if ($event && $event->status === MeetlyEvent::DELIVERED) {
            return $back->with('success', 'Reply sent. The client sees it in Meetly and gets an e-mail.');
        }

        return $back->with('warning', 'Reply saved. Meetly did not take it yet ('.($event?->lastError ?: 'no answer')
            .'); it is sent again automatically.');
    }
}
