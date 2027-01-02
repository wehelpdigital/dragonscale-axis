<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Keap\KeapError;
use App\Modules\VetDentistry\Services\Support\SupportActions;
use App\Modules\VetDentistry\Services\Support\SupportCourse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Email support > Keap explorer: find a contact, see everything Keap has on them, and (each behind a
 * confirm window: the click is the person's approval, and it is logged) apply or remove a tag, add
 * them to a campaign sequence, add a note, or make the course site's password link for them.
 */
class SupportKeapController extends SupportBaseController
{
    public function index(Request $request)
    {
        return view('vd::support.keap', $this->top('keap') + [
            'q' => mb_substr((string) $request->query('q', ''), 0, 120), 'contactId' => preg_match('/^\d{1,20}$/', (string) $request->query('id')) ? (string) $request->query('id') : null,
            'urls' => ['search' => route('vd-support.keap-search'), 'contact' => route('vd-support.keap-contact'), 'lists' => route('vd-support.keap-lists'),
                'act' => route('vd-support.keap-act'), 'settings' => route('vd-support.settings'), 'access' => route('vd-support.access'), 'ticket' => route('vd-support.ticket')],
        ]);
    }

    public function search(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->fail('Type an email, a name or a Keap id (2 letters at least).');
        }
        try {
            $found = KeapClient::make()->search(mb_substr($q, 0, 120));
        } catch (KeapError $e) {
            return $this->fail($e->getMessage(), $e->reason === 'rate_limited' ? 429 : 422);
        }
        $emails = array_filter(array_column($found, 'email'));
        $tickets = $emails ? VdSupportTicket::active()->whereIn('customerEmail', $emails)->selectRaw('customerEmail, count(*) as n')->groupBy('customerEmail')->pluck('n', 'customerEmail')->all() : [];

        return $this->ok('', ['items' => array_map(fn ($c) => $c + ['tickets' => (int) ($tickets[$c['email']] ?? 0)], array_slice($found, 0, 50))]);
    }

    public function contact(Request $request)
    {
        $id = (string) $request->query('id', '');
        if (! preg_match('/^\d{1,20}$/', $id)) {
            return $this->fail('Which contact?');
        }
        try {
            $client = KeapClient::make();
            if ($request->boolean('fresh')) {
                $client->forgetContact($id);
            }
            $c = $client->contact($id);
            $extra = [];
            foreach (['orders' => fn () => $client->orders($id), 'subscriptions' => fn () => $client->subscriptions($id), 'notes' => fn () => $client->notes($id)] as $k => $get) {
                try {
                    $extra[$k] = $get();
                    $extra[$k . 'Error'] = null;
                } catch (KeapError $e) {
                    if ($e->reason === 'bad_key' || $e->reason === 'rate_limited') {
                        throw $e;
                    }
                    $extra[$k] = [];
                    $extra[$k . 'Error'] = $e->getMessage();
                }
            }
        } catch (KeapError $e) {
            return $this->fail($e->getMessage(), $e->reason === 'not_found' ? 404 : ($e->reason === 'rate_limited' ? 429 : 422));
        }
        $emails = array_column($c['emails'], 'email');
        $tickets = $emails ? VdSupportTicket::active()->whereIn('customerEmail', $emails)->orderByDesc('lastMessageAt')->limit(10)->get()
            ->map(fn ($t) => ['number' => $t->number, 'subject' => $t->subject, 'status' => VdSupportTicket::STATUSES[$t->status] ?? $t->status, 'url' => route('vd-support.ticket', ['id' => $t->id])])->values()->all() : [];

        return $this->ok('', ['contact' => $c + ['url' => KeapClient::contactUrl($id)], 'tickets' => $tickets, 'course' => SupportCourse::site() !== null] + $extra);
    }

    /** The tags (what=tags, with q) or the campaigns with their sequences (what=campaigns). */
    public function lists(Request $request)
    {
        $what = (string) $request->query('what', 'tags');
        try {
            $client = KeapClient::make();
            if ($what === 'campaigns') {
                return $this->ok('', ['items' => $client->campaigns(true, $request->boolean('fresh'))]);
            }
            $q = trim((string) $request->query('q', ''));
            if ($request->boolean('fresh')) {
                $client->tags(true);
            }
            $items = $q !== '' ? $client->searchTags($q, 200) : array_slice($client->tags(), 0, 500);

            return $this->ok('', ['items' => $items, 'total' => count($client->tags())]);
        } catch (KeapError $e) {
            return $this->fail($e->getMessage(), $e->reason === 'rate_limited' ? 429 : 422);
        }
    }

    public function act(Request $request)
    {
        $v = Validator::make($request->all(), [
            'action' => 'required|in:apply_tag,remove_tag,add_sequence,add_note,password_link', 'contactId' => 'nullable|regex:/^\d{1,20}$/',
            'tagId' => 'nullable|regex:/^\d{1,20}$/', 'campaignId' => 'nullable|regex:/^\d{1,20}$/', 'sequenceId' => 'nullable|regex:/^\d{1,20}$/',
            'title' => 'nullable|string|max:200', 'text' => 'nullable|string|max:5000', 'email' => 'nullable|email|max:190', 'ticketId' => 'nullable|integer',
        ], [
            'action.in' => 'Unknown action.', 'contactId.regex' => 'That is not a Keap contact id.', 'tagId.regex' => 'Pick a tag.',
            'campaignId.regex' => 'Pick a campaign.', 'sequenceId.regex' => 'Pick a sequence.', 'text.max' => 'The note is too long (5,000 letters at most).', 'email.email' => 'That is not an email address.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = Auth::user();
        $ticket = $request->filled('ticketId') ? $this->ticket($request->input('ticketId')) : null;
        $action = (string) $request->input('action');
        $cid = (string) $request->input('contactId', '');

        try {
            if ($action === 'password_link') {
                $email = strtolower(trim((string) $request->input('email', '')));
                if ($cid !== '') {
                    $emails = array_column(KeapClient::make()->contact($cid)['emails'], 'email');
                    if (! in_array($email, $emails, true)) {
                        return $this->fail('Pick one of this contact\'s emails.');
                    }
                } elseif (! $ticket || $email !== strtolower((string) $ticket->customerEmail)) {
                    return $this->fail('A password link is made only for a contact\'s or the ticket customer\'s own email.');
                }
                $link = SupportCourse::passwordLink($email);
                VdSupportEvent::log($ticket?->id, 'password_link', $user->name . ' made a password link for ' . $email . ' (it works ' . $link['expires_hours'] . ' hours).', ['email' => $email], $user->id);

                return $this->ok('Link made. Send it only to ' . $email . '.', ['url' => $link['url'], 'hours' => $link['expires_hours'], 'email' => $email]);
            }
            if ($cid === '') {
                return $this->fail('Which contact?');
            }
            $client = KeapClient::make();
            $contact = $client->contact($cid);
            $base = ['contactId' => $cid, 'email' => $contact['email']];
            switch ($action) {
                case 'apply_tag':
                case 'remove_tag':
                    $tagId = (string) $request->input('tagId', '');
                    $tag = $client->tag($tagId);
                    if (! $tag) {
                        return $this->fail('Keap has no tag ' . $tagId . '.');
                    }
                    $has = in_array($tagId, array_column($contact['tags'], 'id'), true);
                    if ($action === 'apply_tag' && $has) {
                        return $this->fail('They have the tag "' . $tag['name'] . '" already.');
                    }
                    if ($action === 'remove_tag' && ! $has) {
                        return $this->fail('They do not have the tag "' . $tag['name'] . '".');
                    }
                    $a = SupportActions::runNow($ticket, $action === 'apply_tag' ? 'keap_apply_tag' : 'keap_remove_tag', $base + ['tagId' => $tagId, 'tagName' => $tag['name']], $user);
                    break;
                case 'add_sequence':
                    $found = null;
                    foreach ($client->campaigns(true) as $c) {
                        foreach ($c['sequences'] ?? [] as $s) {
                            if ($c['id'] === (string) $request->input('campaignId') && $s['id'] === (string) $request->input('sequenceId')) {
                                $found = ['campaignId' => $c['id'], 'campaignName' => $c['name'], 'sequenceId' => $s['id'], 'sequenceName' => $s['name']];
                            }
                        }
                    }
                    if (! $found) {
                        return $this->fail('That campaign sequence was not found in Keap.');
                    }
                    $a = SupportActions::runNow($ticket, 'keap_add_to_sequence', $base + $found, $user);
                    break;
                case 'add_note':
                    $text = trim((string) $request->input('text', ''));
                    if ($text === '') {
                        return $this->fail('Write the note first.');
                    }
                    $a = SupportActions::runNow($ticket, 'keap_add_note', $base + ['title' => trim((string) $request->input('title', '')) ?: 'Note from DS AXIS', 'text' => $text], $user);
                    break;
                default:
                    return $this->fail('Unknown action.');
            }
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
        if ($a->status !== 'done') {
            return $this->fail(($a->status === 'unknown' ? 'Not sure it was done: ' : 'Not done: ') . $a->error);
        }
        try {
            $fresh = $client->contact($cid);
        } catch (\Throwable $e) {
            $fresh = null;
        }

        return $this->ok('Done: ' . $a->label . '.', ['contact' => $fresh ? $fresh + ['url' => KeapClient::contactUrl($cid)] : null]);
    }
}
