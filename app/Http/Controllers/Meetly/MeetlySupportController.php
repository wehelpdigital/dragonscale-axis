<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlySupportTicket;
use App\Models\User;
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
