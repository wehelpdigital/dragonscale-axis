<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlySupportTicket;
use App\Models\User;
use App\Services\Meetly\MeetlyBadges;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Meetly > Support: the tickets Meetly's support form sends (POST /support),
 * open ones first, with filters; a ticket's page shows the message and the
 * client, and keeps its status (open / answered / closed) and internal notes.
 * Answers go out by email (the Reply by email button).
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

        $status = (string) $request->input('status');
        $ticket->update([
            'status' => $status,
            'internalNotes' => trim((string) $request->input('internalNotes', '')) ?: null,
            'answeredAt' => $status === MeetlySupportTicket::ANSWERED && ! $ticket->answeredAt ? MeetlyTime::now() : $ticket->answeredAt,
            'closedAt' => $status === MeetlySupportTicket::CLOSED ? ($ticket->closedAt ?? MeetlyTime::now()) : null,
            'handledBy' => (int) Auth::id(),
        ]);
        MeetlyBadges::forget();

        return redirect()->route('meetly-support.show', ['id' => $ticket->id])->with('success', 'Ticket saved.');
    }
}
