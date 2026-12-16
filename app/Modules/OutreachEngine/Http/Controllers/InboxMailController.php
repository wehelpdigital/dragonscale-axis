<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachInboxFolder;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Inbox\Conversations;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\SpamScore;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * The Lead Finder Inbox as a mailbox (2026-12-17), next to InboxController's conversations:
 *
 *  - compose(): a new email from any mailbox that can send, to a lead or any address. An
 *    address that is no lead yet becomes one ("contact": emailSource inbox, status contacted,
 *    so no flow ever cold-emails them), and the email opens its conversation.
 *  - forward(): one email of a conversation to another address (a colleague), kept in the
 *    conversation as "forwarded to"; it is no part of the lead's thread.
 *  - folders and the bulk actions (organize): read / unread, star, a folder, done / open,
 *    Trash / restore, delete forever (from the Trash only).
 *  - "Other mail": emails from addresses that match no lead. They can be answered (the sender
 *    becomes a contact and the emails their conversation) or deleted.
 *
 * Everything is the signed-in owner's only: ids are always looked up with forUser().
 */
class InboxMailController extends Controller
{
    const MAX_BULK = 300;

    const MAX_OTHER = 200;

    const ACTIONS = ['read', 'unread', 'star', 'unstar', 'folder', 'done', 'open', 'trash', 'restore', 'forget'];

    /** @var SettingsResolver */
    protected $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    // ==================== WRITING ====================

    /** Leads with an email for the "To" field: by name, email or town. */
    public function contacts(Request $request)
    {
        $userId = (int) Auth::id();
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['success' => true, 'data' => ['contacts' => []]]);
        }

        $like = '%' . addcslashes($q, '%_\\') . '%';
        $leads = OutreachLead::query()->active()->forUser($userId)->hasEmail()
            ->where(function ($w) use ($like) {
                $w->where('businessName', 'like', $like)->orWhere('email', 'like', $like)->orWhere('city', 'like', $like);
            })
            ->orderByRaw('CASE WHEN email LIKE ? THEN 0 ELSE 1 END', [addcslashes($q, '%_\\') . '%'])
            ->orderBy('businessName')->limit(8)
            ->get(['id', 'businessName', 'email', 'city', 'province', 'outreachStatus']);

        return response()->json(['success' => true, 'data' => ['contacts' => $leads->map(function (OutreachLead $lead) {
            return [
                'id' => (int) $lead->id,
                'name' => (string) ($lead->businessName ?: $lead->email),
                'email' => (string) $lead->email,
                'location' => $lead->display_location,
                'status' => (string) $lead->outreachStatus,
            ];
        })->values()]]);
    }

    /** A new email from the Inbox. */
    public function compose(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'mailbox' => 'required|string|max:20',
                'to' => 'required|email|max:190',
                'toName' => 'nullable|string|max:190',
                'leadId' => 'nullable|integer|min:1',
                'cc' => 'nullable|string|max:1000',
                'subject' => 'required|string|max:500',
                'body' => 'required|string|max:50000',
            ], [
                'mailbox.required' => 'Pick the mailbox it goes from.',
                'to.required' => 'Who is it to?',
                'to.email' => 'The "To" address is not an email address.',
                'subject.required' => 'Add a subject.',
                'body.required' => 'Write the email first.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $mailbox = $boxes->byKey((string) $request->input('mailbox'));
            $to = strtolower(trim((string) $request->input('to')));

            $why = $this->cannotSend($mailbox, $to, $userId);
            if ($why !== null) {
                return response()->json(['success' => false, 'message' => $why], 422);
            }

            [$cc, $ccError] = InboxController::copies((string) $request->input('cc', ''), $userId);
            if ($ccError !== null) {
                return response()->json(['success' => false, 'message' => $ccError], 422);
            }

            $lead = null;
            if ($request->filled('leadId')) {
                $lead = OutreachLead::query()->active()->forUser($userId)->where('id', (int) $request->input('leadId'))->first();
                $lead = $lead && strtolower(trim((string) $lead->email)) === $to ? $lead : null;
            }
            $lead = $lead ?: $this->leadByEmail($userId, $to);

            if ($lead && in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)) {
                return response()->json(['success' => false, 'message' => 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).'], 422);
            }

            $subject = trim((string) $request->input('subject'));
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $request->input('body')));
            $html = SpamScore::toHtml($text);
            $toName = trim((string) $request->input('toName', '')) ?: ($lead ? (string) $lead->businessName : '');

            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);
            $sent = $mailer->withCc($cc)->send($to, $toName, $subject, $html);

            if (empty($sent['success'])) {
                return response()->json(['success' => false, 'message' => $this->notSent($sent, $mailbox)], 422);
            }

            $now = Carbon::now('Asia/Manila');
            $created = false;

            if (!$lead) {
                $lead = $this->contactLead($userId, $to, $toName, OutreachLead::OUTREACH_CONTACTED);
                $created = true;
            } elseif (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED, OutreachLead::OUTREACH_FAILED], true)) {
                // written to by hand: no flow starts on them with a first email now
                $lead->update(['outreachStatus' => OutreachLead::OUTREACH_CONTACTED, 'lastContactedAt' => $now]);
            }

            OutreachInboundMessage::create([
                'usersId' => $userId,
                'leadId' => $lead->id,
                'messageUid' => null,
                'messageId' => $sent['messageId'] ?? null,
                'senderEmail' => $mailbox->address(),
                'senderName' => $mailbox->fromName(),
                'ccEmails' => $cc ? implode(', ', $cc) : null,
                'subject' => $subject,
                'bodyText' => $text,
                'bodyHtml' => $html,
                'direction' => OutreachInboundMessage::DIRECTION_OUTBOUND,
                'outKind' => OutreachInboundMessage::OUT_NEW,
                'isBounce' => false,
                'readAt' => $now,
                'isReplied' => false,
                'receivedAt' => $now,
                'mailbox' => $mailbox->key,
                'companyId' => $mailbox->companyId(),
                'delete_status' => 'active',
            ]);

            $conversation = Conversations::open($userId, (int) $lead->id, $mailbox->key, $mailbox->companyId(), OutreachConversation::SOURCE_COMPOSED, ['at' => $now]);
            if ($conversation) {
                Conversations::touched($conversation, $now);
            }

            $live = OutreachFlowRun::query()->active()->forUser($userId)->where('activeLeadId', $lead->id)->first();
            $liveFlow = $live ? OutreachFlow::query()->find($live->flowId, ['id', 'name']) : null;

            return response()->json([
                'success' => true,
                'message' => 'Sent to ' . $to . ' from ' . $mailbox->address() . '.'
                    . ($created ? ' They are now a contact in your leads.' : '')
                    // 2026-12-17: answers to a mailbox nothing reads never come in; say so now
                    . (!$mailbox->imapReady() ? ' Their answer will not show here: ' . $mailbox->address() . ' has no IMAP (reading) details yet (Lead Finder > Settings).' : '')
                    . ($liveFlow ? ' Note: they are in the flow "' . $liveFlow->name . '" too.' : ''),
                'data' => ['conversationId' => $conversation ? (int) $conversation->id : null, 'leadId' => (int) $lead->id, 'newContact' => $created],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sending a new Inbox email failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while sending the email.'], 500);
        }
    }

    /** Forward one email of a conversation to another address. */
    public function forward(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'conversationId' => 'required|integer|min:1',
                'entryId' => ['required', 'string', 'regex:/^(msg|log)-\d+$/'],
                'to' => 'required|email|max:190',
                'cc' => 'nullable|string|max:1000',
                'note' => 'nullable|string|max:20000',
            ], [
                'entryId.required' => 'Pick the email to forward.',
                'entryId.regex' => 'Pick the email to forward.',
                'to.required' => 'Who is it to?',
                'to.email' => 'The "To" address is not an email address.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $conversation = $this->conversation((int) $request->input('conversationId'), $userId);
            $lead = $conversation ? OutreachLead::query()->active()->forUser($userId)->where('id', $conversation->leadId)->first() : null;

            if (!$conversation || !$lead) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $key = $conversation->mailbox ?: 'main';
            $original = $this->entry((string) $request->input('entryId'), $userId, (int) $lead->id, $key);

            if (!$original) {
                return response()->json(['success' => false, 'message' => 'That email was not found in this conversation.'], 404);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $mailbox = $boxes->byKey($key);
            $to = strtolower(trim((string) $request->input('to')));

            $why = $this->cannotSend($mailbox, $to, $userId);
            if ($why !== null) {
                return response()->json(['success' => false, 'message' => $why], 422);
            }

            [$cc, $ccError] = InboxController::copies((string) $request->input('cc', ''), $userId);
            if ($ccError !== null) {
                return response()->json(['success' => false, 'message' => $ccError], 422);
            }

            $subject = mb_substr('Fwd: ' . preg_replace('/^(fwd?|fw):\s*/i', '', trim($original['subject']) ?: '(no subject)'), 0, 500);
            $note = trim(str_replace(["\r\n", "\r"], "\n", (string) $request->input('note', '')));
            $text = ($note !== '' ? $note . "\n\n" : '')
                . "---------- Forwarded message ----------\n"
                . 'From: ' . $original['from'] . "\n"
                . 'Date: ' . $original['date'] . "\n"
                . 'Subject: ' . ($original['subject'] ?: '(no subject)') . "\n"
                . 'To: ' . $original['to'] . "\n\n"
                . $original['body'];
            $html = SpamScore::toHtml($text);

            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);
            $sent = $mailer->withCc($cc)->send($to, '', $subject, $html);

            if (empty($sent['success'])) {
                return response()->json(['success' => false, 'message' => $this->notSent($sent, $mailbox)], 422);
            }

            $now = Carbon::now('Asia/Manila');

            OutreachInboundMessage::create([
                'usersId' => $userId,
                'leadId' => $lead->id,
                'messageUid' => null,
                'messageId' => $sent['messageId'] ?? null,
                'senderEmail' => $mailbox->address(),
                'senderName' => $mailbox->fromName(),
                'toEmail' => $to,
                'ccEmails' => $cc ? implode(', ', $cc) : null,
                'subject' => $subject,
                'bodyText' => $text,
                'bodyHtml' => $html,
                'direction' => OutreachInboundMessage::DIRECTION_OUTBOUND,
                'outKind' => OutreachInboundMessage::OUT_FORWARD,
                'isBounce' => false,
                'readAt' => $now,
                'isReplied' => false,
                'receivedAt' => $now,
                'mailbox' => $key,
                'companyId' => $conversation->companyId ?: $mailbox->companyId(),
                'delete_status' => 'active',
            ]);

            return response()->json(['success' => true, 'message' => 'Forwarded to ' . $to . ' from ' . $mailbox->address() . '.']);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Forwarding an Inbox email failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while forwarding the email.'], 500);
        }
    }

    // ==================== FOLDERS AND ORGANIZING ====================

    /** Make a folder, or rename / recolour one. */
    public function folderSave(Request $request)
    {
        $userId = (int) Auth::id();

        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer|min:1',
            'name' => 'required|string|max:60',
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [
            'name.required' => 'Give the folder a name.',
            'name.max' => 'A folder name can be at most 60 characters.',
            'color.regex' => 'Pick one of the colours.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $name = trim(preg_replace('/\s+/', ' ', (string) $request->input('name')));
        $color = strtolower((string) ($request->input('color') ?: OutreachInboxFolder::COLORS[0]));
        $folders = OutreachInboxFolder::query()->active()->forUser($userId);

        $same = (clone $folders)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($request->filled('id'), function ($q) use ($request) {
                $q->where('id', '!=', (int) $request->input('id'));
            })->exists();

        if ($same) {
            return response()->json(['success' => false, 'message' => 'There is already a folder called "' . $name . '".'], 422);
        }

        if ($request->filled('id')) {
            $folder = (clone $folders)->where('id', (int) $request->input('id'))->first();

            if (!$folder) {
                return response()->json(['success' => false, 'message' => 'That folder was not found.'], 404);
            }

            $folder->update(['name' => $name, 'color' => $color]);

            return response()->json(['success' => true, 'message' => 'Folder saved.', 'data' => ['id' => (int) $folder->id]]);
        }

        if ((clone $folders)->count() >= OutreachInboxFolder::MAX_FOLDERS) {
            return response()->json(['success' => false, 'message' => 'You have ' . OutreachInboxFolder::MAX_FOLDERS . ' folders, the most there can be. Delete one first.'], 422);
        }

        $folder = OutreachInboxFolder::create([
            'usersId' => $userId,
            'name' => $name,
            'color' => $color,
            'sortOrder' => (int) (clone $folders)->max('sortOrder') + 1,
            'delete_status' => 'active',
        ]);

        return response()->json(['success' => true, 'message' => 'Folder "' . $name . '" made.', 'data' => ['id' => (int) $folder->id]]);
    }

    /** Delete a folder; its conversations stay, without a folder. */
    public function folderDelete(Request $request)
    {
        $userId = (int) Auth::id();
        $folder = OutreachInboxFolder::query()->active()->forUser($userId)->where('id', (int) $request->input('id'))->first();

        if (!$folder) {
            return response()->json(['success' => false, 'message' => 'That folder was not found.'], 404);
        }

        $moved = OutreachConversation::query()->forUser($userId)->where('folderId', $folder->id)->update(['folderId' => null]);
        $folder->update(['delete_status' => 'deleted']);

        return response()->json(['success' => true, 'message' => 'Folder "' . $folder->name . '" deleted.'
            . ($moved ? ' Its ' . $moved . ' ' . ($moved === 1 ? 'conversation is' : 'conversations are') . ' still in your Inbox views.' : '')]);
    }

    /** One action on one or many conversations. */
    public function organize(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'ids' => 'required|array|min:1|max:' . self::MAX_BULK,
                'ids.*' => 'integer|min:1',
                'action' => 'required|in:' . implode(',', self::ACTIONS),
                'folderId' => 'nullable|integer|min:0',
            ], [
                'ids.required' => 'Tick at least one conversation.',
                'ids.max' => 'At most ' . self::MAX_BULK . ' conversations at a time.',
                'action.in' => 'That is not something the Inbox can do.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $conversations = OutreachConversation::query()->active()->forUser($userId)
                ->whereIn('id', array_map('intval', (array) $request->input('ids')))->get();

            if ($conversations->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'Those conversations were not found.'], 404);
            }

            $action = (string) $request->input('action');
            $now = Carbon::now('Asia/Manila');
            $ids = $conversations->pluck('id')->all();
            $n = $conversations->count();
            $what = $n === 1 ? '1 conversation' : $n . ' conversations';
            $query = OutreachConversation::query()->forUser($userId)->whereIn('id', $ids);

            switch ($action) {
                case 'read':
                    foreach ($conversations as $c) {
                        $this->messagesOf($c, $userId)->unread()->update(['readAt' => $now]);
                    }

                    return $this->done($what . ' marked as read.');

                case 'unread':
                    $marked = 0;
                    foreach ($conversations as $c) {
                        $newest = $this->messagesOf($c, $userId)->inbound()->where('isBounce', false)->orderByDesc('id')->first();
                        if ($newest) {
                            $newest->update(['readAt' => null]);
                            $marked++;
                        }
                    }

                    return $marked === 0
                        ? response()->json(['success' => false, 'message' => 'Nothing to mark: they have not written to this mailbox.'], 422)
                        : $this->done($marked . ' marked as unread.' . ($marked < $n ? ' (' . ($n - $marked) . ' never wrote to us, so there is nothing to mark.)' : ''));

                case 'star':
                case 'unstar':
                    $query->update(['starred' => $action === 'star']);

                    return $this->done($action === 'star' ? 'Starred.' : 'Star removed.');

                case 'folder':
                    $folderId = (int) $request->input('folderId', 0);
                    $folder = $folderId > 0 ? OutreachInboxFolder::query()->active()->forUser($userId)->where('id', $folderId)->first() : null;

                    if ($folderId > 0 && !$folder) {
                        return response()->json(['success' => false, 'message' => 'That folder was not found.'], 404);
                    }

                    $query->update(['folderId' => $folder ? $folder->id : null]);

                    return $this->done($folder ? $what . ' moved to "' . $folder->name . '".' : $what . ' taken out of its folder.');

                case 'done':
                    $query->update(['status' => OutreachConversation::STATUS_DONE, 'doneAt' => $now]);

                    return $this->done($what . ' marked done. If they write again it comes back to the Inbox.');

                case 'open':
                    $query->update(['status' => OutreachConversation::STATUS_OPEN, 'doneAt' => null]);

                    return $this->done($what . ' back in the Inbox.');

                case 'trash':
                    $query->update(['trashedAt' => $now]);

                    return $this->done($what . ' moved to the Trash. A new email from them brings it back.');

                case 'restore':
                    $query->update(['trashedAt' => null]);

                    return $this->done($what . ' restored.');

                case 'forget':
                    $gone = OutreachConversation::query()->forUser($userId)->whereIn('id', $ids)->whereNotNull('trashedAt')
                        ->update(['delete_status' => 'deleted']);

                    return $gone === 0
                        ? response()->json(['success' => false, 'message' => 'Only conversations in the Trash can be deleted for good.'], 422)
                        : $this->done($gone . ' deleted for good. Their emails stay on record with the lead.');
            }

            return response()->json(['success' => false, 'message' => 'That is not something the Inbox can do.'], 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Organizing Inbox conversations failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The conversations could not be updated.'], 500);
        }
    }

    // ==================== OTHER MAIL ====================

    /** Emails from addresses that match no lead, one row per sender and mailbox. */
    public function other(Request $request)
    {
        $userId = (int) Auth::id();
        $mailbox = (string) $request->query('mailbox', 'all');
        $search = trim((string) $request->query('search', ''));
        $boxes = new Mailboxes($this->resolver->forUser($userId));

        $messages = OutreachInboundMessage::query()->active()->forUser($userId)->whereNull('leadId')->inbound()
            ->when($mailbox !== 'all', function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox);
            })
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('senderEmail', 'like', $like)->orWhere('senderName', 'like', $like)
                        ->orWhere('subject', 'like', $like)->orWhere('bodyText', 'like', $like);
                });
            })
            ->orderByDesc('id')->limit(self::MAX_OTHER * 5)
            ->get(['id', 'senderEmail', 'senderName', 'subject', 'bodyText', 'bodyHtml', 'mailbox', 'companyId', 'isBounce', 'readAt', 'receivedAt', 'created_at']);

        $senders = [];
        foreach ($messages as $m) {
            $key = strtolower((string) $m->senderEmail) . '|' . ($m->mailbox ?: 'main');

            if (!isset($senders[$key])) {
                if (count($senders) >= self::MAX_OTHER) {
                    continue;
                }
                $at = $m->receivedAt ?: $m->created_at;
                $company = $m->companyId ? $boxes->company((int) $m->companyId) : null;
                $box = $boxes->byKey($m->mailbox ?: 'main');
                $senders[$key] = [
                    'key' => $key,
                    'email' => strtolower((string) $m->senderEmail),
                    'name' => (string) ($m->senderName ?: $m->senderEmail),
                    'mailbox' => $m->mailbox ?: 'main',
                    'mailboxName' => $box ? $box->label() : 'Old mailbox',
                    'companyName' => $company ? (string) $company->name : null,
                    'color' => $company ? $company->badgeColor() : '#74788d',
                    'subject' => (string) $m->subject,
                    'snippet' => $m->snippet,
                    'isBounce' => (bool) $m->isBounce,
                    'count' => 0,
                    'unreadCount' => 0,
                    'lastAt' => $at ? Carbon::parse($at)->format('Y-m-d H:i:s') : null,
                    'lastAtLabel' => $at ? $this->shortTime(Carbon::parse($at)) : '',
                ];
            }

            $senders[$key]['count']++;
            if ($m->readAt === null) {
                $senders[$key]['unreadCount']++;
            }
        }

        return response()->json(['success' => true, 'data' => ['senders' => array_values($senders)]]);
    }

    /** One sender's emails in "Other mail", oldest first. Opening it marks them read. */
    public function otherThread(Request $request)
    {
        $userId = (int) Auth::id();
        $messages = $this->otherMessages($request, $userId)->orderBy('id')->limit(200)->get();

        if ($messages->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Those emails were not found.'], 404);
        }

        $this->otherMessages($request, $userId)->unread()->update(['readAt' => Carbon::now('Asia/Manila')]);
        $known = (bool) $this->leadByEmail($userId, (string) $request->input('email'));

        return response()->json(['success' => true, 'data' => [
            'email' => strtolower((string) $request->input('email')),
            'name' => (string) ($messages->last()->senderName ?: $messages->last()->senderEmail),
            'blocked' => OutreachSuppression::blocks($userId, (string) $request->input('email')),
            'known' => $known,
            'entries' => $messages->map(function (OutreachInboundMessage $m) {
                $when = $m->receivedAt ?: $m->created_at;
                $source = trim((string) $m->bodyText) !== '' ? (string) $m->bodyText : (string) $m->bodyHtml;

                return [
                    'id' => 'msg-' . $m->id,
                    'subject' => (string) $m->subject,
                    'body' => mb_substr(FlowText::toPlain($source), 0, 40000),
                    'from' => (string) $m->senderEmail,
                    'fromName' => (string) $m->senderName,
                    'isBounce' => (bool) $m->isBounce,
                    'atLabel' => $when ? Carbon::parse($when)->timezone('Asia/Manila')->format('M j, Y g:i A') : '',
                ];
            })->values(),
        ]]);
    }

    /**
     * Answer a sender of "Other mail": they become a contact (a lead, status replied, so no
     * flow writes to them) and their emails into this mailbox their conversation.
     */
    public function otherClaim(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $email = strtolower(trim((string) $request->input('email')));
            $mailbox = (string) $request->input('mailbox', 'main');

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['success' => false, 'message' => 'That sender has no usable email address.'], 422);
            }

            $first = $this->otherMessages($request, $userId)->orderByDesc('id')->first();

            if (!$first) {
                return response()->json(['success' => false, 'message' => 'Those emails were not found.'], 404);
            }

            $lead = $this->leadByEmail($userId, $email)
                ?: $this->contactLead($userId, $email, (string) $first->senderName, OutreachLead::OUTREACH_REPLIED);

            // every email of theirs that matched no lead is theirs now (all mailboxes)
            OutreachInboundMessage::query()->forUser($userId)->whereNull('leadId')->whereRaw('LOWER(senderEmail) = ?', [$email])
                ->update(['leadId' => $lead->id]);

            $conversation = Conversations::open($userId, (int) $lead->id, $mailbox, $first->companyId ? (int) $first->companyId : null,
                OutreachConversation::SOURCE_REPLY, ['at' => $first->receivedAt ? Carbon::parse($first->receivedAt) : null]);

            return response()->json(['success' => true, 'message' => ($lead->businessName ?: $email) . ' is now a contact. Their emails are in the Inbox.',
                'data' => ['conversationId' => $conversation ? (int) $conversation->id : null, 'leadId' => (int) $lead->id]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Taking an Other mail sender into the Inbox failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'That could not be done.'], 500);
        }
    }

    /** Delete one sender's emails from "Other mail". */
    public function otherDelete(Request $request)
    {
        $userId = (int) Auth::id();
        $gone = $this->otherMessages($request, $userId)->update(['delete_status' => 'deleted']);

        return $gone === 0
            ? response()->json(['success' => false, 'message' => 'Those emails were not found.'], 404)
            : response()->json(['success' => true, 'message' => $gone . ' ' . ($gone === 1 ? 'email' : 'emails') . ' deleted.']);
    }

    // ==================== INTERNALS ====================

    /** Why this mailbox may not send to this address now, or null. */
    protected function cannotSend(?Mailbox $mailbox, string $to, int $userId): ?string
    {
        if (!$mailbox) {
            return 'That mailbox was not found.';
        }

        if ($mailbox->company && $mailbox->company->delete_status !== 'active') {
            return $mailbox->company->name . ' was deleted, so its mailbox cannot send.';
        }

        if (!$mailbox->smtpReady()) {
            return $mailbox->label() . ' cannot send yet. Add its SMTP details in Lead Finder > Settings.';
        }

        if (OutreachSuppression::blocks($userId, $to)) {
            return $to . ' is on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).';
        }

        return null;
    }

    protected function notSent(array $sent, Mailbox $mailbox): string
    {
        $why = trim((string) ($sent['error'] ?? ''));

        return 'Not sent: ' . ($why !== '' ? mb_substr($why, 0, 250) : 'the mail server did not take it.')
            . ' Check the sending details of ' . ($mailbox->isMain() ? 'the main mailbox (Settings > SMTP)' : ($mailbox->company ? $mailbox->company->name : 'this company') . ' (Settings > Companies)') . ', then send again.';
    }

    protected function leadByEmail(int $userId, string $email): ?OutreachLead
    {
        return OutreachLead::query()->active()->forUser($userId)->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->orderBy('id')->first();
    }

    /**
     * A lead for someone who is not from a search: written to (contacted) or writing to us
     * (replied) from the Inbox. Neither status lets a flow start on them.
     */
    protected function contactLead(int $userId, string $email, string $name, string $status): OutreachLead
    {
        $email = strtolower(trim($email));
        $now = Carbon::now('Asia/Manila');
        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $userId,
            'placeId' => 'inbox:' . $userId . ':' . sha1($email),
            'businessName' => mb_substr(trim($name) !== '' ? trim($name) : $email, 0, 255),
            'email' => $email,
            'emailSource' => 'inbox',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED,
            'outreachStatus' => $status,
            'lastContactedAt' => $status === OutreachLead::OUTREACH_CONTACTED ? $now : null,
            'repliedAt' => $status === OutreachLead::OUTREACH_REPLIED ? $now : null,
            'notes' => 'Added from the Inbox on ' . $now->format('M j, Y') . '.',
            'delete_status' => 'active',
        ])->save();

        return $lead;
    }

    protected function conversation(int $id, int $userId): ?OutreachConversation
    {
        return $id > 0 ? OutreachConversation::query()->active()->forUser($userId)->where('id', $id)->first() : null;
    }

    /** The emails in a conversation's thread that the lead sent or we sent from the Inbox. */
    protected function messagesOf(OutreachConversation $c, int $userId)
    {
        return OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $c->leadId)->where('mailbox', $c->mailbox ?: 'main');
    }

    /** "Other mail" of one sender (?email=) into one mailbox (?mailbox=). */
    protected function otherMessages(Request $request, int $userId)
    {
        return OutreachInboundMessage::query()->active()->forUser($userId)->whereNull('leadId')->inbound()
            ->whereRaw('LOWER(senderEmail) = ?', [strtolower(trim((string) $request->input('email')))])
            ->where('mailbox', (string) $request->input('mailbox', 'main'));
    }

    /**
     * One email of the conversation, ready to forward.
     *
     * @return array{subject: string, body: string, from: string, to: string, date: string}|null
     */
    protected function entry(string $entryId, int $userId, int $leadId, string $mailbox): ?array
    {
        [$type, $id] = explode('-', $entryId, 2);
        $lead = OutreachLead::query()->find($leadId, ['id', 'email', 'businessName']);

        if ($type === 'msg') {
            $m = OutreachInboundMessage::query()->active()->forUser($userId)->where('id', (int) $id)
                ->where('leadId', $leadId)->where('mailbox', $mailbox)->first();

            if (!$m) {
                return null;
            }

            $out = $m->direction === OutreachInboundMessage::DIRECTION_OUTBOUND;
            $when = $m->receivedAt ?: $m->created_at;
            $source = trim((string) $m->bodyText) !== '' ? (string) $m->bodyText : (string) $m->bodyHtml;

            return [
                'subject' => (string) $m->subject,
                'body' => FlowText::toPlain($source),
                'from' => trim(($m->senderName ? $m->senderName . ' ' : '') . '<' . $m->senderEmail . '>'),
                'to' => $out ? ((string) $m->toEmail ?: (string) optional($lead)->email) : '',
                'date' => $when ? Carbon::parse($when)->timezone('Asia/Manila')->format('D, M j, Y \a\t g:i A') : '',
            ];
        }

        $log = OutreachEmailLog::query()->active()->forUser($userId)->where('id', (int) $id)->where('leadId', $leadId)->where('mailbox', $mailbox)->first();

        if (!$log) {
            return null;
        }

        $when = $log->sentAt ?: $log->created_at;

        return [
            'subject' => (string) $log->subjectUsed,
            'body' => FlowText::toPlain((string) $log->bodyUsed),
            'from' => 'us (a flow email)',
            'to' => (string) optional($lead)->email,
            'date' => $when ? Carbon::parse($when)->timezone('Asia/Manila')->format('D, M j, Y \a\t g:i A') : '',
        ];
    }

    protected function done(string $message)
    {
        return response()->json(['success' => true, 'message' => $message]);
    }

    protected function shortTime(Carbon $when): string
    {
        $when = $when->copy()->timezone('Asia/Manila');
        $now = Carbon::now('Asia/Manila');

        if ($when->isSameDay($now)) {
            return $when->format('g:i A');
        }

        return $when->greaterThan($now->copy()->subDays(6)->startOfDay()) ? $when->format('D') : $when->format($when->year === $now->year ? 'M j' : 'M j, Y');
    }
}
