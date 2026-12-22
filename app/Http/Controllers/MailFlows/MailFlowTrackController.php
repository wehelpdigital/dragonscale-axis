<?php

namespace App\Http\Controllers\MailFlows;

use App\Http\Controllers\Controller;
use App\Models\MailFlowContact;
use App\Models\MailFlowSend;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use Illuminate\Http\Request;

/**
 * Email flows' public addresses (no sign-in): the open pixel, the counted links and the
 * unsubscribe page. The random token of each email is the only key; it can only count that
 * email's opens and clicks, or stop emails to that one person.
 */
class MailFlowTrackController extends Controller
{
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function open(Request $request)
    {
        $send = $this->send($request);
        if ($send && $send->status === 'sent') {
            $send->opens = $send->opens + 1;
            $send->openedAt = $send->openedAt ?? now();
            $send->save();
        }

        return response(base64_decode(self::PIXEL), 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, max-age=0']);
    }

    public function click(Request $request)
    {
        $url = (string) $request->query('u', '');
        $token = (string) $request->query('t', '');
        if (! preg_match('#^https?://#i', $url) || ! hash_equals(MailFlowSender::sign($token, $url), (string) $request->query('s', ''))) {
            abort(404);
        }
        $send = $this->send($request);
        if ($send && $send->status === 'sent') {
            $send->clicks = $send->clicks + 1;
            $send->clickedAt = $send->clickedAt ?? now();
            // a click means it was opened, even when the pictures were off
            $send->openedAt = $send->openedAt ?? now();
            $send->save();
        }

        return redirect()->away($url);
    }

    public function unsubscribe(Request $request)
    {
        $send = $this->send($request);
        $contact = $send ? MailFlowContact::find($send->contactId) : null;
        $name = $send ? MailFlows::audience($send->audience)['name'] : 'our emails';
        $done = false;
        if ($request->isMethod('post') && $contact) {
            if (! $contact->unsubscribedAt) {
                $contact->unsubscribedAt = now();
                $contact->save();
                MailFlows::stopPerson($contact, 'Unsubscribed');
            }
            $done = true;
            // Gmail's and Yahoo's one-click unsubscribe (RFC 8058) only needs the 200
            if ($request->input('List-Unsubscribe') === 'One-Click') {
                return response('Unsubscribed', 200);
            }
        }

        return response()->view('mailflows.unsubscribe', [
            'found' => (bool) $contact,
            'done' => $done || ($contact && $contact->unsubscribedAt),
            'name' => $name,
            'email' => $contact?->email,
            'token' => (string) $request->query('t', ''),
        ]);
    }

    private function send(Request $request): ?MailFlowSend
    {
        $t = (string) $request->query('t', '');
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $t) || ! MailFlows::installed()) {
            return null;
        }

        return MailFlowSend::where('token', $t)->first();
    }
}
