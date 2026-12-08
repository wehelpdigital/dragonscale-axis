<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlySupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * A customer's answer on their ticket, from Meetly's Help & support page
 * (signed, MeetlyApiToken):
 *
 *   POST /api/meetly/v1/support/{number}/messages  {ref, name, email, body} → {id, ticketId, status}
 *
 * The ref must be the ticket's (an e-mail match for a ticket sent without
 * signing in), so one client can never write on another's ticket. The ticket
 * opens again.
 */
class MeetlySupportApiController extends Controller
{
    public function message(Request $request, MeetlySupport $support, string $number): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ref' => ['nullable', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'string', 'max:191'],
            'body' => ['required', 'string', 'min:2', 'max:10000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $ticket = MeetlySupportTicket::active()->where('number', $number)->first();
        $ref = trim((string) $request->input('ref', ''));
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $owner = $ticket && ($ticket->ref
            ? $ref !== '' && hash_equals((string) $ticket->ref, $ref)
            : $email !== '' && hash_equals(mb_strtolower((string) $ticket->email), $email));
        if (! $owner) {
            return response()->json(['message' => 'That ticket was not found.'], 404);
        }
        if (! MeetlySupport::installed()) {
            return response()->json(['message' => 'Replies need the latest DS AXIS migration (meetly_support_messages).'], 503);
        }

        $message = $support->customerReply($ticket, (string) $request->input('body'), $request->input('name'), $request->input('email'));

        return response()->json(['data' => ['id' => $message->id, 'ticketId' => $ticket->id, 'status' => $ticket->fresh()->status]]);
    }
}
