<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachInboxFolder;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\CompanyTagger;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\Inbox\Conversations;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Services\Inbox\Waiting;
use App\Modules\OutreachEngine\Services\Inbox\WhereItIs;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\MailRoute;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\SpamScore;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * The Inbox: the conversations the owner carries on by hand, per mailbox (the main one,
 * or a company's own). A conversation is opened when a flow hands a lead over ("Hand over
 * to me"), when a lead replies and no flow takes the reply, or by the owner. The flow's
 * own emails (the first contact and follow-ups) show folded in each thread: the Inbox is
 * for what comes after them.
 *
 * From a conversation the lead can be moved into another flow, of another company and
 * mailbox (FlowEngine::moveLead): a resort owner who said no to John Tugare can go into
 * TouristGuide.ph's flow, which emails them from its own address at its own slow pace.
 *
 * Replies typed here go out of the conversation's mailbox and are stored as outbound
 * outreach_inbound_messages rows, not email logs, so a human answering never uses up the
 * automated daily limit. Every body is shown as plain text (a reply comes from a stranger).
 *
 * Like a mailbox (2026-12-17): views (Inbox = open, Starred, Sent, Done, Moved, All mail,
 * Trash, and the owner's folders), search through the emails too, copies (Cc). New emails,
 * forwards, folders, the bulk actions and "Other mail" are InboxMailController's.
 *
 * webhook() is the one unauthenticated action in the module. It carries no session and
 * no CSRF token, so it proves itself with a shared secret derived from the settings row
 * id and the app key - no new column, nothing extra to leak.
 */
class InboxController extends Controller
{
    /** Conversations listed in one page of the sidebar. */
    const MAX_THREADS = 300;

    /** Messages pulled per side when building one conversation. */
    const MAX_THREAD_ENTRIES = 200;

    /** Longest body returned to the browser per entry - a mail loop can produce enormous text. */
    const MAX_BODY_CHARS = 40000;

    /** Largest webhook payload accepted, in bytes. Anything larger is refused unread. */
    const MAX_WEBHOOK_BYTES = 262144;

    /** Namespace for the webhook HMAC, so the digest cannot be reused for anything else. */
    const WEBHOOK_SECRET_PREFIX = 'outreach-webhook:';

    /** Subject lines that mean "this never reached a human". */
    const BOUNCE_SUBJECT_PATTERN = '/undeliverable|delivery status notification|returned mail|delivery has failed|mail delivery failed|failure notice/i';

    const STATUSES = ['open', 'done', 'moved', 'all'];

    /** The list's views; "folder" takes a folderId. */
    const VIEWS = ['inbox', 'starred', 'sent', 'done', 'moved', 'all', 'trash', 'folder'];

    /** Most addresses in Cc. */
    const MAX_CC = 5;

    /** A mailbox the automatic check (every minute) has not read for this long: it is not running. */
    const CHECK_LATE_MINUTES = 10;

    /** @var \App\Modules\OutreachEngine\Services\SettingsResolver */
    protected $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /**
     * The shared secret for one settings row, or null when the row was never saved.
     *
     * Derived rather than stored: the app key already is a secret, the settings id is
     * already unique per account, and an HMAC of the two needs no extra column and
     * cannot be read out of the database on its own.
     */
    public static function webhookToken(?OutreachSetting $settings): ?string
    {
        if (!$settings || empty($settings->id)) {
            return null;
        }

        return hash_hmac('sha256', self::WEBHOOK_SECRET_PREFIX . $settings->id, (string) config('app.key'));
    }

    /**
     * The full webhook URL for the settings screen's copy box, or null before the first
     * save. The settings id travels in the query string so the endpoint can look up one
     * row instead of hashing its way through every account.
     */
    public static function webhookUrl(?OutreachSetting $settings): ?string
    {
        $token = self::webhookToken($settings);

        if ($token === null) {
            return null;
        }

        return route('mailbox.webhook') . '?s=' . $settings->id . '&token=' . $token;
    }

    /**
     * The Inbox's old Lead Finder address (/outreach-inbox, until 2026-12-23): a 302 to
     * Mailbox > Inbox with the same query (?c=, ?lead=, ?mailbox=).
     */
    public function legacy(Request $request)
    {
        return redirect()->route('mailbox.index', $request->query());
    }

    /** The Inbox page (Mailbox > Inbox). The conversations and threads load over AJAX. */
    public function index(Request $request)
    {
        $userId = (int) Auth::id();
        $boxes = new Mailboxes($this->resolver->forUser($userId));
        $all = $boxes->all();

        return view('outreach::inbox', [
            // with each company's signature, for a new email from the Inbox
            'mailboxes' => array_values(array_map(function (Mailbox $m) {
                return $m->present() + ['signature' => $m->company ? (string) $m->company->signature : ''];
            }, $all)),
            'anyImap' => collect($all)->contains(function (Mailbox $m) {
                return $m->imapReady();
            }),
            'anySmtp' => collect($all)->contains(function (Mailbox $m) {
                return $m->smtpReady();
            }),
            'ready' => OutreachConversation::tableExists(),
            'openConversationId' => $request->filled('c') ? (int) $request->query('c') : null,
            'openLeadId' => $request->filled('lead') ? (int) $request->query('lead') : null,
            'startMailbox' => (string) $request->query('mailbox', 'all'),
        ]);
    }

    /**
     * The conversations, newest first, for a mailbox ('all' or a key) and a status
     * (open, done, moved, all), with the counts for the pills and tabs.
     */
    public function threads(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $boxes = new Mailboxes($this->resolver->forUser($userId));

            if (!OutreachConversation::tableExists()) {
                return response()->json(['success' => true, 'message' => 'No conversations yet.', 'data' => [
                    'threads' => [], 'counts' => ['statuses' => [], 'mailboxes' => [], 'views' => []], 'folders' => [], 'unreadTotal' => 0, 'unmatchedCount' => 0]]);
            }

            $mailbox = (string) $request->query('mailbox', 'all');
            $status = in_array($request->query('status'), self::STATUSES, true) ? (string) $request->query('status') : 'open';
            // ?view= (the page) wins over the older ?status=
            $view = in_array($request->query('view'), self::VIEWS, true) ? (string) $request->query('view')
                : ['open' => 'inbox', 'done' => 'done', 'moved' => 'moved', 'all' => 'all'][$status];
            $folderId = (int) $request->query('folderId', 0);
            $search = trim((string) $request->query('search', ''));

            $all = OutreachConversation::query()->active()->forUser($userId);
            // Everything but the Trash
            $base = (clone $all)->whereNull('trashedAt');

            // Unread replies per lead and mailbox. The unread set is small: it is read
            // whole and matched to the conversations here.
            $unread = [];
            OutreachInboundMessage::query()->active()->forUser($userId)->unread()->where('isBounce', false)->whereNotNull('leadId')
                ->selectRaw('leadId, mailbox, COUNT(*) as n')->groupBy('leadId', 'mailbox')->get()
                ->each(function ($row) use (&$unread) {
                    $unread[(int) $row->leadId . '|' . ($row->mailbox ?: 'main')] = (int) $row->n;
                });

            // The pills: open conversations and their unread replies per mailbox.
            $perMailbox = [];
            $unreadTotal = 0;
            (clone $base)->where('status', OutreachConversation::STATUS_OPEN)->get(['leadId', 'mailbox'])
                ->each(function ($c) use (&$perMailbox, &$unreadTotal, $unread) {
                    $key = $c->mailbox ?: 'main';
                    $n = $unread[(int) $c->leadId . '|' . $key] ?? 0;
                    $perMailbox[$key]['open'] = ($perMailbox[$key]['open'] ?? 0) + 1;
                    $perMailbox[$key]['unread'] = ($perMailbox[$key]['unread'] ?? 0) + $n;
                    $unreadTotal += $n;
                });

            $inMailbox = function ($q) use ($mailbox) {
                if ($mailbox !== 'all') {
                    $q->where('mailbox', $mailbox);
                }
            };

            $statusCounts = ['open' => 0, 'done' => 0, 'moved' => 0, 'all' => 0];
            (clone $base)->where($inMailbox)->selectRaw('status, COUNT(*) as n')->groupBy('status')->get()
                ->each(function ($row) use (&$statusCounts) {
                    $statusCounts[(string) $row->status] = (int) $row->n;
                    $statusCounts['all'] += (int) $row->n;
                });

            $viewCounts = [
                'inbox' => $statusCounts['open'],
                'done' => $statusCounts['done'],
                'moved' => $statusCounts['moved'],
                'all' => $statusCounts['all'],
                'starred' => (clone $base)->where($inMailbox)->where('starred', true)->count(),
                'sent' => (clone $base)->where($inMailbox)->whereExists($this->sentByMe($userId))->count(),
                'trash' => (clone $all)->where($inMailbox)->whereNotNull('trashedAt')->count(),
            ];

            $conversations = $this->inView(clone $all, $view, $folderId, $userId)
                ->where($inMailbox)
                ->when($search !== '', function ($q) use ($search, $userId) {
                    $like = '%' . addcslashes($search, '%_\\') . '%';
                    // the lead, or anything in its emails
                    $q->where(function ($w) use ($like, $userId) {
                        $w->whereIn('leadId', OutreachLead::query()->forUser($userId)->where(function ($w) use ($like) {
                            $w->where('businessName', 'like', $like)->orWhere('email', 'like', $like)->orWhere('city', 'like', $like);
                        })->select('id'))
                            ->orWhereIn('leadId', OutreachInboundMessage::query()->active()->forUser($userId)->whereNotNull('leadId')
                                ->where(function ($w) use ($like) {
                                    $w->where('subject', 'like', $like)->orWhere('bodyText', 'like', $like)->orWhere('toEmail', 'like', $like);
                                })->select('leadId'))
                            ->orWhereIn('leadId', OutreachEmailLog::query()->active()->forUser($userId)->whereNotNull('leadId')
                                ->where('subjectUsed', 'like', $like)->select('leadId'));
                    });
                })
                ->orderByRaw('COALESCE(lastMessageAt, handedAt, created_at) DESC')->orderByDesc('id')
                ->limit(self::MAX_THREADS)->get();
            $folders = $this->folderList($userId, $mailbox, $unread);

            $leadIds = $conversations->pluck('leadId')->map(function ($id) {
                return (int) $id;
            })->unique()->values()->all();

            $leads = empty($leadIds) ? collect() : OutreachLead::query()->inInbox()->forUser($userId)->whereIn('id', $leadIds)->get()->keyBy('id');
            $flowNames = $this->flowNames($userId, $conversations->pluck('flowId')->merge($conversations->pluck('movedToFlowId'))->filter()->all());
            $latest = $this->latestPerConversation($userId, $leadIds);
            $labels = OutreachConversation::sourceLabels();
            $onlyUnread = $request->boolean('unreadOnly');

            $threads = [];

            foreach ($conversations as $c) {
                $lead = $leads->get((int) $c->leadId);

                if (!$lead) {
                    continue;   // the lead was deleted
                }

                $key = $c->mailbox ?: 'main';
                $n = $unread[(int) $c->leadId . '|' . $key] ?? 0;

                if ($onlyUnread && $n === 0) {
                    continue;
                }

                $company = $c->companyId ? $boxes->company((int) $c->companyId) : null;
                $last = $latest[(int) $c->leadId . '|' . $key] ?? null;
                $at = $c->lastMessageAt ?: ($c->handedAt ?: $c->created_at);
                $folder = $c->folderId ? ($folders[(int) $c->folderId] ?? null) : null;

                $threads[] = [
                    'id' => (int) $c->id,
                    'leadId' => (int) $lead->id,
                    'businessName' => (string) ($lead->businessName ?: $lead->email),
                    'email' => (string) $lead->email,
                    'location' => $lead->display_location,
                    'mailbox' => $key,
                    'mailboxName' => $this->mailboxName($boxes, $key),
                    'companyName' => $company ? (string) $company->name : null,
                    'color' => $company ? $company->badgeColor() : '#74788d',
                    'status' => (string) $c->status,
                    'source' => (string) $c->source,
                    'sourceLabel' => $labels[$c->source] ?? 'Conversation',
                    // the module that put it in the Inbox (MailboxInbox)
                    'module' => $c->moduleKey(),
                    'moduleLabel' => MailboxInbox::moduleLabel($c->moduleKey()),
                    'note' => (string) $c->note,
                    'flowName' => $c->flowId ? ($flowNames[(int) $c->flowId] ?? null) : null,
                    'movedToFlowName' => $c->movedToFlowId ? ($flowNames[(int) $c->movedToFlowId] ?? null) : null,
                    'unreadCount' => $n,
                    'lastAt' => $at ? Carbon::parse($at)->format('Y-m-d H:i:s') : null,
                    'lastAtLabel' => $at ? $this->shortTime(Carbon::parse($at)) : '',
                    'lastDirection' => $last['direction'] ?? null,
                    'subject' => $last['subject'] ?? '',
                    'snippet' => $last['snippet'] ?? ((string) $c->note),
                    'starred' => (bool) $c->starred,
                    'trashed' => $c->trashedAt !== null,
                    'folderId' => $folder ? (int) $folder['id'] : null,
                    'folderName' => $folder ? $folder['name'] : null,
                    'folderColor' => $folder ? $folder['color'] : null,
                    'leadStatus' => (string) $lead->outreachStatus,
                    'kind' => (string) $lead->display_category,
                ];
            }

            return response()->json([
                'success' => true,
                'message' => count($threads) . ' ' . (count($threads) === 1 ? 'conversation' : 'conversations') . '.',
                'data' => [
                    'threads' => $threads,
                    'view' => $view,
                    'counts' => ['statuses' => $statusCounts, 'mailboxes' => $perMailbox, 'views' => $viewCounts],
                    'folders' => array_values($folders),
                    'unreadTotal' => $unreadTotal,
                    'unmatchedCount' => $this->unmatchedCount($userId),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Loading inbox conversations failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while loading your conversations.'], 500);
        }
    }

    /**
     * What waits for an answer (Services/Inbox/Waiting), read fresh: the top bar's envelope asks
     * every minute on every page, the Inbox page each time its list loads.
     */
    public function waiting()
    {
        return response()->json(['success' => true, 'data' => Waiting::summary((int) Auth::id(), true)]);
    }

    /**
     * One conversation, oldest first: the flow's emails (folded on the page), what came
     * back, and what was typed here, all in this conversation's mailbox. Read-only: opening
     * it does not mark it read (markRead does).
     */
    public function thread(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);

            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $lead = OutreachLead::query()->inInbox()->forUser($userId)->where('id', (int) $conversation->leadId)->first();

            if (!$lead) {
                return response()->json(['success' => false, 'message' => 'The lead of this conversation was deleted.'], 404);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $key = $conversation->mailbox ?: 'main';
            $mailbox = $boxes->byKey($key);

            $logs = OutreachEmailLog::query()->active()->forUser($userId)->where('leadId', $lead->id)->where('mailbox', $key)
                ->orderByDesc('id')->limit(self::MAX_THREAD_ENTRIES)->get();
            $messages = OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $lead->id)->where('mailbox', $key)
                ->orderByDesc('id')->limit(self::MAX_THREAD_ENTRIES)->get();
            $flowNames = $this->flowNames($userId, $logs->pluck('flowId')->merge([$conversation->flowId, $conversation->movedToFlowId])->filter()->all());

            $fromEmail = $mailbox ? $mailbox->address() : '';
            $fromName = $mailbox ? $mailbox->fromName() : '';
            $entries = [];

            foreach ($logs as $log) {
                $when = $log->sentAt ?: $log->created_at;
                $entries[] = [
                    'type' => 'flow',
                    'id' => 'log-' . $log->id,
                    'subject' => (string) $log->subjectUsed,
                    'body' => $this->plainBody((string) $log->bodyUsed),
                    'from' => $fromEmail,
                    'fromName' => $fromName,
                    'flowName' => $log->flowId ? ($flowNames[(int) $log->flowId] ?? 'A flow') : 'Email Flow',
                    'status' => (string) $log->status,
                    'isBounce' => false,
                    'errorMessage' => $log->errorMessage ? mb_substr((string) $log->errorMessage, 0, 500) : null,
                    // The open tracker: how often the lead's email app showed it, and when last.
                    'opens' => $log->openedAt ? max(1, (int) $log->openCount) : 0,
                    'openedLabel' => $log->lastOpenedAt ? $this->humanTime(Carbon::parse($log->lastOpenedAt)) : '',
                    'at' => $when ? $when->format('Y-m-d H:i:s') : null,
                    'atLabel' => $when ? $this->humanTime($when) : '',
                    'sortKey' => $when ? $when->getTimestamp() : 0,
                ];
            }

            foreach ($messages as $message) {
                $when = $message->receivedAt ?: $message->created_at;
                $isOutbound = $message->direction === OutreachInboundMessage::DIRECTION_OUTBOUND;
                $source = trim((string) $message->bodyText) !== '' ? (string) $message->bodyText : (string) $message->bodyHtml;
                $plain = $this->plainBody($source);

                $entries[] = [
                    'type' => $isOutbound ? 'reply' : 'received',
                    'id' => 'msg-' . $message->id,
                    'subject' => (string) $message->subject,
                    'body' => $plain,
                    'newPart' => $isOutbound ? $plain : FlowText::newPart($plain),
                    'from' => (string) $message->senderEmail,
                    'fromName' => (string) $message->senderName,
                    // sent from the Inbox: a reply, a new email or a forward (to toEmail), and its copies
                    'outKind' => $isOutbound ? ((string) $message->outKind ?: OutreachInboundMessage::OUT_REPLY) : null,
                    'to' => $isOutbound ? ((string) $message->toEmail ?: (string) $lead->email) : null,
                    'cc' => (string) $message->ccEmails,
                    'status' => $isOutbound ? 'sent' : 'received',
                    'isBounce' => (bool) $message->isBounce,
                    'unread' => $message->isUnread(),
                    'at' => $when ? $when->format('Y-m-d H:i:s') : null,
                    'atLabel' => $when ? $this->humanTime($when) : '',
                    'sortKey' => $when ? $when->getTimestamp() : 0,
                ];
            }

            // Markers: when the flow handed it over, and when it went into another flow.
            if ($conversation->handedAt && $conversation->source !== OutreachConversation::SOURCE_REPLY) {
                $entries[] = $this->marker('handed', $conversation->handedAt,
                    (OutreachConversation::sourceLabels()[$conversation->source] ?? 'Opened')
                    . ($conversation->flowId && isset($flowNames[(int) $conversation->flowId]) ? ' by "' . $flowNames[(int) $conversation->flowId] . '"' : '')
                    . ($conversation->note ? ': ' . $conversation->note : '.'));
            }

            if ($conversation->movedAt) {
                $entries[] = $this->marker('moved', $conversation->movedAt, 'Moved into the flow "'
                    . ($flowNames[(int) $conversation->movedToFlowId] ?? 'another flow') . '".');
            }

            // Time order; in the same second an email goes before the marker it caused.
            usort($entries, function ($a, $b) {
                if ($a['sortKey'] !== $b['sortKey']) {
                    return $a['sortKey'] < $b['sortKey'] ? -1 : 1;
                }

                return [$a['type'] === 'marker' ? 1 : 0, $a['id']] <=> [$b['type'] === 'marker' ? 1 : 0, $b['id']];
            });

            $company = $conversation->companyId ? $boxes->company((int) $conversation->companyId) : null;
            [$canReply, $reason] = $this->replyCheck($lead, $mailbox, $userId);
            $live = OutreachFlowRun::query()->active()->forUser($userId)->where('activeLeadId', $lead->id)->first();
            $liveFlow = $live ? OutreachFlow::query()->where('id', $live->flowId)->first(['id', 'name', 'companyId']) : null;

            return response()->json([
                'success' => true,
                'message' => count($entries) . ' ' . (count($entries) === 1 ? 'entry' : 'entries') . '.',
                'data' => [
                    'conversation' => [
                        'id' => (int) $conversation->id,
                        'status' => (string) $conversation->status,
                        'source' => (string) $conversation->source,
                        'sourceLabel' => OutreachConversation::sourceLabels()[$conversation->source] ?? 'Conversation',
                        'module' => $conversation->moduleKey(),
                        'moduleLabel' => MailboxInbox::moduleLabel($conversation->moduleKey()),
                        'note' => (string) $conversation->note,
                        'mailbox' => $key,
                        'mailboxName' => $this->mailboxName($boxes, $key),
                        'companyName' => $company ? (string) $company->name : null,
                        'color' => $company ? $company->badgeColor() : '#74788d',
                        'flowName' => $conversation->flowId ? ($flowNames[(int) $conversation->flowId] ?? null) : null,
                        'movedToFlowName' => $conversation->movedToFlowId ? ($flowNames[(int) $conversation->movedToFlowId] ?? null) : null,
                        'starred' => (bool) $conversation->starred,
                        'folderId' => $conversation->folderId ? (int) $conversation->folderId : null,
                        'trashed' => $conversation->trashedAt !== null,
                    ],
                    'lead' => [
                        'id' => (int) $lead->id,
                        'businessName' => (string) ($lead->businessName ?: $lead->email),
                        'email' => (string) $lead->email,
                        'phone' => (string) $lead->phone,
                        'website' => (string) $lead->website,
                        'location' => $lead->display_location,
                        'outreachStatus' => (string) $lead->outreachStatus,
                        'statusBadge' => $lead->outreach_status_badge,
                        'companies' => CompanyTagger::forLead($userId, $lead->batchId)->map(function ($c) {
                            return ['id' => (int) $c->id, 'name' => (string) $c->name, 'color' => $c->badgeColor()];
                        })->values(),
                    ],
                    'entries' => $entries,
                    'compose' => [
                        'canReply' => $canReply,
                        'reason' => $reason,
                        'fromLabel' => $mailbox ? $mailbox->label() : 'This mailbox is gone',
                        'fromName' => $fromName,
                        'fromEmail' => $fromEmail,
                        'subject' => $this->suggestedReplySubject($messages, $logs),
                        'signature' => $company ? (string) $company->signature : '',
                        'liveFlow' => $liveFlow ? [
                            'name' => (string) $liveFlow->name,
                            'sameMailbox' => $boxes->forFlow($liveFlow)->key === $key,
                        ] : null,
                    ],
                    'unreadCount' => $messages->filter(function ($m) {
                        return $m->isUnread();
                    })->count(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Loading an inbox conversation failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while loading the conversation.'], 500);
        }
    }

    /**
     * Send a reply from the conversation's mailbox. Typed as plain text (a blank line is a
     * new paragraph), sent as simple HTML with a plain text part, threaded onto their
     * newest email. Stored as an outbound message, outside the automated daily limit.
     */
    public function reply(Request $request)
    {
        try {
            $userId = (int) Auth::id();

            $validator = Validator::make($request->all(), [
                'conversationId' => 'required|integer|min:1',
                'subject' => 'required|string|max:500',
                'body' => 'required|string|max:50000',
                'cc' => 'nullable|string|max:1000',
            ], [
                'conversationId.required' => 'No conversation was selected.',
                'subject.required' => 'A subject line is required.',
                'body.required' => 'The reply cannot be empty.',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            [$cc, $ccError] = self::copies((string) $request->input('cc', ''), $userId);

            if ($ccError !== null) {
                return response()->json(['success' => false, 'message' => $ccError], 422);
            }

            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);
            $lead = $conversation ? $this->findOwnedLead((int) $conversation->leadId, $userId) : null;

            if (!$conversation || !$lead) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $key = $conversation->mailbox ?: 'main';
            $mailbox = $boxes->byKey($key);
            [$canReply, $reason] = $this->replyCheck($lead, $mailbox, $userId);

            if (!$canReply) {
                return response()->json(['success' => false, 'message' => $reason], 422);
            }

            $subject = trim((string) $request->input('subject'));
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $request->input('body')));
            $html = SpamScore::toHtml($text);
            [$inReplyTo, $references] = $this->threadReferences($userId, (int) $lead->id, $key);

            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);
            $sent = $mailer->withCc($cc)->send((string) $lead->email, (string) $lead->businessName, $subject, $html, $inReplyTo, $references);

            if (empty($sent['success'])) {
                Log::warning('[OutreachEngine] Inbox reply to lead ' . $lead->id . ' failed: ' . (string) ($sent['error'] ?? ''));

                $why = trim((string) ($sent['error'] ?? ''));

                return response()->json(['success' => false, 'message' => 'Not sent: ' . ($why !== '' ? mb_substr($why, 0, 250) : 'the mail server did not take it.')
                    . ' Your words are kept here; check the sending details of ' . ($mailbox->isMain() ? 'the main mailbox (Mailbox > Settings > Sending)' : ($mailbox->company ? $mailbox->company->name : 'this company') . ' (Mailbox > Settings > Company mailboxes)') . ', then send again.'], 422);
            }

            $now = Carbon::now('Asia/Manila');

            $row = OutreachInboundMessage::create([
                'usersId' => $userId,
                'leadId' => $lead->id,
                'uidValidity' => null,
                // No UID: a null keeps our own replies out of unique(usersId, messageUid),
                // which belongs to the IMAP reader.
                'messageUid' => null,
                'messageId' => $sent['messageId'] ?? null,
                'inReplyTo' => $inReplyTo,
                'senderEmail' => $mailbox->address(),
                'senderName' => $mailbox->fromName(),
                'ccEmails' => $cc ? implode(', ', $cc) : null,
                'subject' => $subject,
                'bodyText' => $text,
                'bodyHtml' => $html,
                'direction' => OutreachInboundMessage::DIRECTION_OUTBOUND,
                'outKind' => OutreachInboundMessage::OUT_REPLY,
                'isBounce' => false,
                'readAt' => $now,
                'isReplied' => false,
                'receivedAt' => $now,
                'mailbox' => $key,
                'companyId' => $conversation->companyId ?: $mailbox->companyId(),
                'delete_status' => 'active',
            ]);

            // Everything they sent into this mailbox has now been answered, and seen.
            OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $lead->id)->where('mailbox', $key)
                ->inbound()->update(['isReplied' => true]);
            OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $lead->id)->where('mailbox', $key)
                ->unread()->update(['readAt' => $now]);

            Conversations::touched($conversation, $now);

            return response()->json([
                'success' => true,
                'message' => 'Sent to ' . $lead->email . ' from ' . $mailbox->address() . '.',
                'data' => ['messageRowId' => (int) $row->id, 'at' => $now->format('Y-m-d H:i:s'), 'atLabel' => $this->humanTime($now)],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sending an inbox reply failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while sending the reply.'], 500);
        }
    }

    /** Read every mailbox (or one: ?mailbox=key) now instead of waiting for the automatic check (every minute). */
    public function fetchNow(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $only = (string) $request->input('mailbox', 'all');
            $limit = max(1, min((int) $request->input('limit', 50), 200));

            $stored = 0;
            $reports = 0;
            $read = 0;
            $errors = [];
            $unread = [];
            $lines = [];

            foreach ($boxes->all() as $key => $mailbox) {
                if ($only !== 'all' && $only !== $key) {
                    continue;
                }
                if (!$mailbox->imapReady()) {
                    // it sends but nothing reads its replies: say so, or the owner waits for nothing
                    if ($mailbox->smtpReady()) {
                        $unread[] = $mailbox->company ? (string) $mailbox->company->name : 'the main mailbox';
                    }
                    continue;
                }

                $read++;
                $before = $mailbox->lastCheck();
                $imap = app()->makeWith(ImapClientService::class, ['settings' => $mailbox->settings]);
                $result = (new InboundProcessor($mailbox->settings, $imap, $mailbox))->run($userId, $limit);
                $stored += (int) ($result['stored'] ?? 0);
                $reports += (int) ($result['reports'] ?? 0);
                $mailbox->recordCheck(!empty($result['error']) ? (string) $result['error'] : null);
                $lines = array_merge($lines, $this->checkLines($userId, $mailbox, $imap, $result, $before['at']));

                if (!empty($result['error'])) {
                    $errors[] = $mailbox->label() . ': ' . $result['error'];
                }
            }

            $notRead = $unread ? ' Replies to ' . implode(', ', $unread) . ' are not read: '
                . (count($unread) === 1 ? 'it has' : 'they have') . ' no IMAP (reading) details yet (Mailbox > Settings > '
                . (in_array('the main mailbox', $unread, true) ? 'Reading' : 'Company mailboxes') . ').' : '';

            if ($read === 0) {
                return response()->json(['success' => false, 'message' => ($unread ? ltrim($notRead) : 'No mailbox can be read yet. Add the reading (IMAP) details in Mailbox > Settings (Reading, or Company mailboxes).')], 422);
            }

            $readOk = $read - count($errors);
            $message = $stored > 0 ? $stored . ' new ' . ($stored === 1 ? 'message' : 'messages') . '.'
                : ($readOk > 0 ? 'Checked ' . ($readOk === 1 ? 'the mailbox' : $readOk . ' mailboxes') . ': nothing new.' : 'Could not check:');
            $message .= $reports > 0 ? ' ' . $reports . ' DMARC ' . ($reports === 1 ? 'report' : 'reports') . ' went to the Trash.' : '';

            return response()->json([
                'success' => empty($errors) || $stored > 0,
                'message' => $message . (!empty($errors) ? ' ' . implode(' ', $errors) : '') . $notRead,
                'data' => ['stored' => $stored, 'mailboxes' => $read, 'errors' => $errors, 'notRead' => $unread, 'lines' => $lines],
            ], empty($errors) || $stored > 0 ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Manual inbox check failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while checking the mailboxes.'], 500);
        }
    }

    /**
     * What "Check for replies" saw in one mailbox (2026-12-17, the user: "i sent an email to ...
     * and did not receive anything in the inbox module"): the account it signs in as, the
     * emails in the folder in the window and how many were new, where the newest ones are (an
     * email that came in but went to Other mail or a flow is not in the list), and an automatic
     * check (every minute) that has not run lately.
     *
     * @return string[]
     */
    protected function checkLines(int $userId, Mailbox $mailbox, ImapClientService $imap, array $result, ?Carbon $lastBefore): array
    {
        $who = trim((string) $mailbox->settings->imapUsername);
        $other = $who !== '' && mb_strtolower($who) !== $mailbox->address();
        // the account it reads, when that is not the address it sends from
        $head = $mailbox->label() . ($other ? ' (signed in as ' . $who . ')' : '') . ': ';

        if (!empty($result['error'])) {
            return [$head . 'could not check: ' . $result['error']];
        }

        $days = InboundProcessor::RECENT_DAYS;
        $found = $result['found'] ?? null;
        $new = (int) ($result['stored'] ?? 0);
        $lines = [$head . ($found !== null ? $found . ' ' . ($found === 1 ? 'email' : 'emails') . ' in ' . $imap->folderName() . ' in the last ' . $days . ' days, ' : '')
            . ($new === 0 ? 'nothing new.' : $new . ' new.')];

        // email to its address goes to another server (its MX names the website, say)
        $lost = MailRoute::lostFor($mailbox);
        if ($lost) {
            $lines[] = 'Answers do not arrive: ' . $lost;
        }

        $newest = OutreachInboundMessage::query()->active()->forUser($userId)->where('mailbox', $mailbox->key)
            ->where('direction', OutreachInboundMessage::DIRECTION_INBOUND)
            ->where('created_at', '>=', Carbon::now('Asia/Manila')->subDays($days)->format('Y-m-d H:i:s'))
            ->orderByDesc('id')->limit(3)->get();

        foreach ($newest as $row) {
            $at = $row->receivedAt ? $this->shortTime(Carbon::parse($row->receivedAt)) : '';
            $lines[] = '· ' . $row->senderEmail . ($row->subject ? ' "' . FlowText::clip((string) $row->subject, 50) . '"' : '') . ($at !== '' ? ', ' . $at : '')
                . ': ' . WhereItIs::stored($userId, $mailbox->key, $row)['short'] . '.';
        }

        if ($found === 0) {
            $lines[] = 'Nothing at all came into ' . $imap->folderName() . ' in the last ' . $days . ' days: '
                . ($other ? 'check that ' . $who . ' is the account that gets ' . $mailbox->address() . '\'s mail.'
                    : 'mail sent to ' . $mailbox->address() . ' is not reaching it (another folder, or a forward?).');
        }

        // The automatic check reads every mailbox every minute; one not read for a while means it is not running.
        if (!$lastBefore || $lastBefore->lt(Carbon::now('Asia/Manila')->subMinutes(self::CHECK_LATE_MINUTES))) {
            $lines[] = 'The automatic check (every minute) had ' . ($lastBefore ? 'not read it since ' . $this->shortTime($lastBefore) : 'never read it')
                . ': new mail only comes in when you press Check for replies until the scheduler runs again.';
        }

        return $lines;
    }

    /** Mark a conversation's replies as read. */
    public function markRead(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);

            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $marked = OutreachInboundMessage::query()->active()->forUser($userId)
                ->where('leadId', $conversation->leadId)->where('mailbox', $conversation->mailbox ?: 'main')
                ->unread()->update(['readAt' => Carbon::now('Asia/Manila')]);

            return response()->json(['success' => true, 'message' => $marked === 0 ? 'Nothing left to mark.' : $marked . ' marked as read.',
                'data' => ['conversationId' => (int) $conversation->id, 'marked' => $marked]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Marking a conversation read failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'An error occurred while updating the conversation.'], 500);
        }
    }

    /** Put a conversation away (done) or bring it back (open). A new reply opens it again by itself. */
    public function status(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);
            $to = (string) $request->input('status');

            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            if (!in_array($to, [OutreachConversation::STATUS_OPEN, OutreachConversation::STATUS_DONE], true)) {
                return response()->json(['success' => false, 'message' => 'Choose open or done.'], 422);
            }

            $conversation->update([
                'status' => $to,
                'doneAt' => $to === OutreachConversation::STATUS_DONE ? Carbon::now('Asia/Manila') : null,
            ]);

            return response()->json(['success' => true, 'message' => $to === OutreachConversation::STATUS_DONE
                ? 'Marked done. If they write again it comes back to Open.' : 'Back in Open.']);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Changing a conversation status failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The conversation could not be updated.'], 500);
        }
    }

    /**
     * Open a lead's conversation from elsewhere (?lead= on the Inbox page): its newest
     * conversation, or a new one in the mailbox that last wrote to them.
     */
    public function open(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $lead = $this->findOwnedLead((int) $request->input('leadId'), $userId);

            if (!$lead || !OutreachConversation::tableExists()) {
                return response()->json(['success' => false, 'message' => 'That lead was not found.'], 404);
            }

            $existing = OutreachConversation::query()->active()->forUser($userId)->where('leadId', $lead->id)
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
                ->orderByRaw('COALESCE(lastMessageAt, handedAt, created_at) DESC')->first();

            if ($existing) {
                return response()->json(['success' => true, 'message' => 'Opened.', 'data' => ['conversationId' => (int) $existing->id, 'status' => $existing->status, 'mailbox' => $existing->mailbox]]);
            }

            $log = OutreachEmailLog::query()->active()->forUser($userId)->where('leadId', $lead->id)->orderByDesc('id')->first(['mailbox', 'companyId']);
            $message = OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $lead->id)->orderByDesc('id')->first(['mailbox', 'companyId']);
            $from = $message ?: $log;

            $conversation = Conversations::open($userId, (int) $lead->id, $from ? ($from->mailbox ?: 'main') : 'main',
                $from && $from->companyId ? (int) $from->companyId : null, OutreachConversation::SOURCE_MANUAL, ['module' => MailboxInbox::MODULE_MAILBOX]);

            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'The conversation could not be opened.'], 500);
            }

            return response()->json(['success' => true, 'message' => 'Opened.', 'data' => ['conversationId' => (int) $conversation->id, 'status' => $conversation->status, 'mailbox' => $conversation->mailbox]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Opening a conversation failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The conversation could not be opened.'], 500);
        }
    }

    /**
     * The flows this conversation's lead can be moved into, per company: the companies its
     * search is tagged with first, flows it has already been through greyed out.
     */
    public function moveOptions(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);
            $lead = $conversation ? $this->findOwnedLead((int) $conversation->leadId, $userId) : null;

            if (!$conversation || !$lead) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $tagged = CompanyTagger::forLead($userId, $lead->batchId)->pluck('id')->map(function ($id) {
                return (int) $id;
            })->all();
            $ran = OutreachFlowRun::query()->forUser($userId)->where('leadId', $lead->id)->pluck('flowId')->map(function ($id) {
                return (int) $id;
            })->all();

            $flows = [];
            foreach (OutreachFlow::query()->active()->forUser($userId)->orderBy('name')->get(['id', 'name', 'status', 'companyId']) as $flow) {
                $company = $flow->companyId ? $boxes->company((int) $flow->companyId) : null;
                $mailbox = $boxes->forFlow($flow);
                $companyId = $company && $company->delete_status === 'active' ? (int) $company->id : null;

                $flows[] = [
                    'id' => (int) $flow->id,
                    'name' => (string) $flow->name,
                    'on' => $flow->isOn(),
                    'companyId' => $companyId,
                    'companyName' => $companyId ? (string) $company->name : 'No company',
                    'color' => $companyId ? $company->badgeColor() : '#74788d',
                    'mailbox' => $mailbox->key,
                    'mailboxLabel' => $mailbox->label(),
                    'ready' => $mailbox->smtpReady(),
                    'capToday' => $mailbox->cap(),
                    'alreadyRan' => in_array((int) $flow->id, $ran, true),
                    'suggested' => $companyId !== null && in_array($companyId, $tagged, true) && $companyId !== (int) $conversation->companyId,
                    'sameCompany' => $companyId !== null && $companyId === (int) $conversation->companyId,
                ];
            }

            usort($flows, function ($a, $b) {
                return [$a['alreadyRan'] ? 1 : 0, $a['suggested'] ? 0 : 1, $a['sameCompany'] ? 1 : 0, $a['on'] ? 0 : 1, mb_strtolower($a['name'])]
                    <=> [$b['alreadyRan'] ? 1 : 0, $b['suggested'] ? 0 : 1, $b['sameCompany'] ? 1 : 0, $b['on'] ? 0 : 1, mb_strtolower($b['name'])];
            });

            $blocked = in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
                || OutreachSuppression::blocks($userId, (string) $lead->email);

            return response()->json(['success' => true, 'data' => [
                'lead' => ['id' => (int) $lead->id, 'businessName' => (string) ($lead->businessName ?: $lead->email), 'email' => (string) $lead->email],
                'blocked' => $blocked ? 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced), so no flow may email them.' : null,
                'flows' => $flows,
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Loading the move options failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The flows could not be loaded.'], 500);
        }
    }

    /** Move the conversation's lead into another flow (usually another company's). */
    public function move(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);
            $lead = $conversation ? $this->findOwnedLead((int) $conversation->leadId, $userId) : null;
            $flow = OutreachFlow::query()->active()->forUser($userId)->where('id', (int) $request->input('flowId'))->first();

            if (!$conversation || !$lead) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            if (!$flow) {
                return response()->json(['success' => false, 'message' => 'Pick a flow.'], 422);
            }

            $result = (new FlowEngine($this->resolver->forUser($userId)))->moveLead($lead, $flow, $conversation);

            return response()->json(['success' => (bool) $result['ok'], 'message' => (string) $result['message'],
                'data' => ['runId' => !empty($result['run']) ? (int) $result['run']->id : null]], $result['ok'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Moving a lead from the Inbox failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The lead could not be moved.'], 500);
        }
    }

    /**
     * The spam scorer's server half, asked a moment after typing stops: SpamAssassin's
     * score for the reply as it would go out of this mailbox. The page scores the words
     * itself, instantly. (The sending domain's SPF / DMARC / MX are no longer shown here,
     * 2026-12-17, the user: "make the spam score simpler ... it eats up a lot of space";
     * they are in Settings, each mailbox's DNS & DMARC window.)
     */
    public function spamCheck(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $conversation = $this->findConversation((int) $request->input('conversationId'), $userId);

            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'That conversation was not found.'], 404);
            }

            $subject = mb_substr(trim((string) $request->input('subject', '')), 0, 500);
            $text = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string) $request->input('body', ''))), 0, 50000);

            if ($text === '') {
                return response()->json(['success' => true, 'data' => ['assassin' => null]]);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $mailbox = $boxes->byKey($conversation->mailbox ?: 'main') ?? $boxes->main();
            $fromEmail = $mailbox->address();

            return response()->json(['success' => true, 'data' => [
                'assassin' => $request->boolean('skipAssassin') ? null : SpamScore::assassin($mailbox->fromName(), $fromEmail, $subject, $text),
                'spamAt' => SpamScore::SPAM_AT,
                'checkAt' => SpamScore::CHECK_AT,
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Inbox spam check failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The spam check could not run.'], 500);
        }
    }

    /**
     * Accept a pushed inbound message from a mail provider. UNAUTHENTICATED.
     *
     * Nothing here trusts the payload until the shared secret matches, and the body is
     * refused outright above a fixed size so a hostile caller cannot make the app
     * allocate its way out of memory before the check even runs.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function webhook(Request $request)
    {
        try {
            $declared = (int) $request->header('Content-Length', 0);

            if ($declared > self::MAX_WEBHOOK_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payload too large.',
                ], 413);
            }

            $settings = $this->authenticateWebhook($request);

            if (!$settings) {
                // Deliberately vague: a caller with the wrong token learns nothing about
                // whether the account exists.
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden.',
                ], 403);
            }

            $raw = (string) $request->getContent();

            if (strlen($raw) > self::MAX_WEBHOOK_BYTES) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payload too large.',
                ], 413);
            }

            $payload = $request->all();

            // Laravel only decodes the body when the provider labelled it as JSON, and
            // plenty of them post JSON under text/plain. Decoding again costs nothing when
            // the body was already parsed and rescues the payload when it was not.
            if ($raw !== '') {
                $decoded = json_decode($raw, true);

                if (is_array($decoded)) {
                    $payload = array_merge($payload, $decoded);
                }
            }

            $message = $this->normalizeWebhookPayload($payload);

            if ($message['from'] === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'The payload has no sender address.',
                ], 422);
            }

            $processor = new InboundProcessor($settings, new ImapClientService($settings));
            $stored = $processor->ingest((int) $settings->usersId, $message);

            return response()->json([
                'success' => true,
                'message' => $stored ? 'Message stored.' : 'Message ignored (duplicate or unusable).',
                'data' => [
                    'stored' => (bool) $stored,
                    'messageRowId' => $stored ? (int) $stored->id : null,
                    'matchedLead' => $stored ? $stored->leadId : null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Inbound webhook failed: ' . $e->getMessage());

            // A 500 tells the provider to retry, which is what we want when the fault is
            // ours; a 200 here would drop a real reply on the floor.
            return response()->json([
                'success' => false,
                'message' => 'Webhook processing failed.',
            ], 500);
        }
    }

    // ==================== INTERNALS ====================

    /** The conversations of one view of the list. */
    protected function inView($query, string $view, int $folderId, int $userId)
    {
        if ($view === 'trash') {
            return $query->whereNotNull('trashedAt');
        }

        $query->whereNull('trashedAt');

        switch ($view) {
            case 'inbox':
                return $query->where('status', OutreachConversation::STATUS_OPEN);
            case 'done':
                return $query->where('status', OutreachConversation::STATUS_DONE);
            case 'moved':
                return $query->where('status', OutreachConversation::STATUS_MOVED);
            case 'starred':
                return $query->where('starred', true);
            case 'sent':
                return $query->whereExists($this->sentByMe($userId));
            case 'folder':
                return $query->where('folderId', $folderId > 0 ? $folderId : -1);
            default:
                return $query;
        }
    }

    /** A where-exists: something was sent from the Inbox in this conversation (its lead and mailbox). */
    protected function sentByMe(int $userId): \Closure
    {
        return function ($q) use ($userId) {
            $q->selectRaw('1')->from('outreach_inbound_messages')
                ->whereColumn('outreach_inbound_messages.leadId', 'outreach_conversations.leadId')
                ->whereColumn('outreach_inbound_messages.mailbox', 'outreach_conversations.mailbox')
                ->where('outreach_inbound_messages.usersId', $userId)
                ->where('outreach_inbound_messages.direction', OutreachInboundMessage::DIRECTION_OUTBOUND)
                ->where('outreach_inbound_messages.delete_status', 'active');
        };
    }

    /**
     * The owner's folders with how many conversations (not in the Trash) and unread replies
     * each holds, in this mailbox view.
     *
     * @param  array<string, int>  $unread  "leadId|mailbox" => unread replies
     * @return array<int, array{id: int, name: string, color: string, count: int, unread: int}>
     */
    protected function folderList(int $userId, string $mailbox, array $unread): array
    {
        if (!Schema::hasTable('outreach_inbox_folders')) {
            return [];
        }

        $folders = [];
        foreach (OutreachInboxFolder::query()->active()->forUser($userId)->ordered()->get() as $folder) {
            $folders[(int) $folder->id] = ['id' => (int) $folder->id, 'name' => (string) $folder->name,
                'color' => (string) ($folder->color ?: '#556ee6'), 'count' => 0, 'unread' => 0];
        }

        if (empty($folders)) {
            return [];
        }

        OutreachConversation::query()->active()->forUser($userId)->whereNull('trashedAt')->whereIn('folderId', array_keys($folders))
            ->when($mailbox !== 'all', function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox);
            })->get(['folderId', 'leadId', 'mailbox'])
            ->each(function ($c) use (&$folders, $unread) {
                $folders[(int) $c->folderId]['count']++;
                $folders[(int) $c->folderId]['unread'] += $unread[(int) $c->leadId . '|' . ($c->mailbox ?: 'main')] ?? 0;
            });

        return $folders;
    }

    /**
     * Resolve the settings row a webhook call is speaking for, or null.
     *
     * The copyable URL carries ?s=<settings id>, which makes this one indexed lookup.
     * Without it every active row is tried, because a provider that strips query strings
     * down to a single token should still work.
     *
     * @return \App\Modules\OutreachEngine\Models\OutreachSetting|null
     */
    protected function authenticateWebhook(Request $request)
    {
        $token = (string) $request->query('token', $request->header('X-Outreach-Token', ''));
        $token = trim($token);

        if ($token === '') {
            return null;
        }

        $settingsId = (int) $request->query('s', 0);

        if ($settingsId > 0) {
            $settings = OutreachSetting::query()->active()->where('id', $settingsId)->first();

            if (!$settings) {
                return null;
            }

            $expected = self::webhookToken($settings);

            return ($expected !== null && hash_equals($expected, $token)) ? $settings : null;
        }

        // No id supplied: walk the (small) set of configured accounts. hash_equals still
        // does the comparing, so no single account leaks through response timing.
        $candidates = OutreachSetting::query()->active()->orderBy('id')->get();

        foreach ($candidates as $candidate) {
            $expected = self::webhookToken($candidate);

            if ($expected !== null && hash_equals($expected, $token)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Map a provider payload onto the shape InboundProcessor::ingest() expects.
     *
     * Field names differ per provider, so each slot accepts the handful of spellings the
     * common ones use. Nothing is trusted beyond being cast to a string.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    protected function normalizeWebhookPayload(array $payload): array
    {
        $from = $this->firstString($payload, ['from', 'sender', 'senderEmail', 'from_email', 'From']);
        $fromName = $this->firstString($payload, ['fromName', 'senderName', 'from_name', 'name']);

        // "Display Name <a@b.com>" - keep the address, and salvage the name when the
        // payload did not send one separately.
        if (preg_match('/^(.*)<([^>]+)>\s*$/', $from, $matches)) {
            $candidateName = trim(trim($matches[1]), '"\' ');
            $from = trim($matches[2]);

            if ($fromName === '' && $candidateName !== '') {
                $fromName = $candidateName;
            }
        }

        // {"sender": {"email": ..., "name": ...}} - firstString took the address out of
        // the nested object, so the name it sat next to is fetched separately.
        if ($fromName === '') {
            foreach (['from', 'sender'] as $key) {
                if (is_array($payload[$key] ?? null) && !empty($payload[$key]['name'])) {
                    $fromName = trim((string) $payload[$key]['name']);
                    break;
                }
            }
        }

        $from = strtolower(trim($from));
        $subject = $this->firstString($payload, ['subject', 'Subject', 'title']);
        $text = $this->firstString($payload, ['text', 'bodyText', 'plain', 'body-plain', 'TextBody']);
        $html = $this->firstString($payload, ['html', 'bodyHtml', 'body-html', 'HtmlBody']);

        if ($text === '' && $html !== '') {
            $text = $this->plainBody($html);
        }

        $isBounce = (bool) ($payload['isBounce'] ?? $payload['is_bounce'] ?? false);

        if (!$isBounce) {
            $isBounce = (bool) preg_match('/(mailer-daemon|postmaster)/i', $from)
                || (bool) preg_match(self::BOUNCE_SUBJECT_PATTERN, $subject);
        }

        return [
            // No IMAP UID exists for a pushed message; a null keeps it clear of the
            // (usersId, messageUid) unique index the poller owns.
            'uid' => '',
            'uidValidity' => null,
            'messageId' => $this->firstString($payload, ['messageId', 'message_id', 'Message-Id', 'MessageID']),
            'inReplyTo' => $this->firstString($payload, ['inReplyTo', 'in_reply_to', 'In-Reply-To']),
            'references' => $this->firstString($payload, ['references', 'References']),
            'from' => $from,
            'fromName' => $fromName,
            'subject' => $subject,
            'text' => $this->clip($text, InboundProcessor::MAX_BODY_CHARS),
            'html' => $this->clip($html, InboundProcessor::MAX_BODY_CHARS),
            'date' => $this->firstString($payload, ['date', 'Date', 'receivedAt', 'timestamp']),
            'isBounce' => $isBounce,
            'direction' => OutreachInboundMessage::DIRECTION_INBOUND,
        ];
    }

    /**
     * First non-empty scalar among a list of possible keys.
     *
     * @param  array<string,mixed>  $payload
     * @param  array<int,string>  $keys
     */
    protected function firstString(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];

            if (is_array($value)) {
                // Some providers send {"from": {"email": "...", "name": "..."}}.
                $value = $value['email'] ?? $value['address'] ?? $value['value'] ?? null;
            }

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * The user's own lead, or null. Never trust an id on its own.
     *
     * @return \App\Modules\OutreachEngine\Models\OutreachLead|null
     */
    protected function findOwnedLead(int $leadId, int $userId)
    {
        return OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->where('id', $leadId)
            ->first();
    }

    /** The user's own active conversation, or null. */
    protected function findConversation(int $id, int $userId): ?OutreachConversation
    {
        if ($id <= 0 || !OutreachConversation::tableExists()) {
            return null;
        }

        return OutreachConversation::query()->active()->forUser($userId)->where('id', $id)->first();
    }

    /**
     * Can a reply go out to this lead from this mailbox?
     *
     * @return array{0: bool, 1: ?string}
     */
    protected function replyCheck(OutreachLead $lead, ?Mailbox $mailbox, int $userId): array
    {
        if (!$lead->hasValidEmail()) {
            return [false, 'This lead has no valid email address.'];
        }

        if (!$mailbox) {
            return [false, 'This conversation\'s mailbox is gone (its company was deleted or now uses the main mailbox).'];
        }

        if ($mailbox->company && $mailbox->company->delete_status !== 'active') {
            return [false, $mailbox->company->name . ' was deleted, so its mailbox cannot send.'];
        }

        if (!$mailbox->smtpReady()) {
            return [false, $mailbox->label() . ' cannot send yet. Add its SMTP details in Mailbox > Settings.'];
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($userId, (string) $lead->email)) {
            return [false, 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).'];
        }

        return [true, null];
    }

    /**
     * In-Reply-To and References for a reply: their newest email into this mailbox (else
     * our newest), after the conversation's earlier message ids.
     *
     * @return array{0: ?string, 1: string[]}
     */
    protected function threadReferences(int $userId, int $leadId, string $mailbox): array
    {
        $chain = [];

        foreach (OutreachEmailLog::query()->active()->forUser($userId)->where('leadId', $leadId)->where('mailbox', $mailbox)
            ->whereNotNull('messageId')->orderByDesc('id')->limit(10)->get(['id', 'messageId', 'sentAt', 'created_at']) as $log) {
            $when = $log->sentAt ?: $log->created_at;
            $chain[($when ? $when->getTimestamp() : 0) . '-l' . $log->id] = (string) $log->messageId;
        }

        $inReplyTo = null;
        foreach (OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $leadId)->where('mailbox', $mailbox)
            ->where('isBounce', false)->whereNotNull('messageId')
            ->where(function ($q) {
                // a forward went to someone else: not part of the lead's thread
                $q->whereNull('outKind')->orWhere('outKind', '!=', OutreachInboundMessage::OUT_FORWARD);
            })
            ->orderByDesc('id')->limit(10)
            ->get(['id', 'messageId', 'direction', 'receivedAt', 'created_at']) as $message) {
            $when = $message->receivedAt ?: $message->created_at;
            $chain[($when ? $when->getTimestamp() : 0) . '-m' . $message->id] = (string) $message->messageId;

            if ($inReplyTo === null && $message->direction === OutreachInboundMessage::DIRECTION_INBOUND) {
                $inReplyTo = (string) $message->messageId;
            }
        }

        ksort($chain, SORT_NATURAL);
        $chain = array_values(array_unique(array_filter($chain)));

        if ($inReplyTo === null && !empty($chain)) {
            $inReplyTo = end($chain);
        }

        return [$inReplyTo, array_slice($chain, -10)];
    }

    /**
     * "a@x.com, b@y.com" as checked copies (Cc): at most MAX_CC valid addresses, none on the
     * do-not-email list.
     *
     * @return array{0: string[], 1: ?string} the addresses, or an error to show
     */
    public static function copies(string $raw, int $userId): array
    {
        $list = array_values(array_unique(array_filter(array_map(function ($address) {
            return strtolower(trim($address));
        }, preg_split('/[\s,;]+/', $raw)))));

        if (count($list) > self::MAX_CC) {
            return [[], 'At most ' . self::MAX_CC . ' addresses in Cc.'];
        }

        foreach ($list as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return [[], '"' . mb_substr($address, 0, 80) . '" in Cc is not an email address.'];
            }

            if (OutreachSuppression::blocks($userId, $address)) {
                return [[], $address . ' is on the do-not-email list.'];
            }
        }

        return [$list, null];
    }

    /** @return array<int, string> flow id => name */
    protected function flowNames(int $userId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return empty($ids) ? [] : OutreachFlow::query()->forUser($userId)->whereIn('id', $ids)->pluck('name', 'id')
            ->map(function ($name) {
                return (string) $name;
            })->all();
    }

    /**
     * The newest message per lead and mailbox, for the list's preview line: what came
     * back or was typed here, else the flow's newest email.
     *
     * @return array<string, array{subject: string, snippet: string, direction: string}>
     */
    protected function latestPerConversation(int $userId, array $leadIds): array
    {
        if (empty($leadIds)) {
            return [];
        }

        $latest = [];

        foreach (OutreachInboundMessage::query()->active()->forUser($userId)->whereIn('leadId', $leadIds)->orderByDesc('id')
            ->limit(self::MAX_THREADS * 4)->get(['id', 'leadId', 'mailbox', 'subject', 'bodyText', 'bodyHtml', 'direction']) as $message) {
            $key = (int) $message->leadId . '|' . ($message->mailbox ?: 'main');

            if (!isset($latest[$key])) {
                $latest[$key] = ['subject' => (string) $message->subject, 'snippet' => $message->snippet, 'direction' => (string) $message->direction];
            }
        }

        foreach (OutreachEmailLog::query()->active()->forUser($userId)->whereIn('leadId', $leadIds)->orderByDesc('id')
            ->limit(self::MAX_THREADS * 4)->get(['id', 'leadId', 'mailbox', 'subjectUsed', 'bodyUsed']) as $log) {
            $key = (int) $log->leadId . '|' . ($log->mailbox ?: 'main');

            if (!isset($latest[$key])) {
                $latest[$key] = ['subject' => (string) $log->subjectUsed,
                    'snippet' => 'Flow email: ' . FlowText::clip(preg_replace('/\s+/', ' ', FlowText::toPlain((string) $log->bodyUsed)), 110),
                    'direction' => 'flow'];
            }
        }

        return $latest;
    }

    protected function mailboxName(Mailboxes $boxes, string $key): string
    {
        $mailbox = $boxes->byKey($key);

        if ($mailbox) {
            return $mailbox->label();
        }

        if (preg_match('/^c(\d+)$/', $key, $m) && ($company = $boxes->company((int) $m[1]))) {
            return $company->name . ' (old mailbox)';
        }

        return 'Old mailbox';
    }

    protected function marker(string $kind, $at, string $text): array
    {
        $when = Carbon::parse($at);

        return [
            'type' => 'marker',
            'kind' => $kind,
            'id' => 'mk-' . $kind,
            'text' => $text,
            'at' => $when->format('Y-m-d H:i:s'),
            'atLabel' => $this->humanTime($when),
            'sortKey' => $when->getTimestamp(),
        ];
    }

    /** "3:04 PM" today, "Mon" this week, "Aug 21" before. */
    protected function shortTime(Carbon $when): string
    {
        $when = $when->copy()->timezone('Asia/Manila');
        $now = Carbon::now('Asia/Manila');

        if ($when->isSameDay($now)) {
            return $when->format('g:i A');
        }

        if ($when->greaterThan($now->copy()->subDays(6)->startOfDay())) {
            return $when->format('D');
        }

        return $when->format($when->year === $now->year ? 'M j' : 'M j, Y');
    }

    /**
     * How many stored messages could not be tied to a lead - mail from an address that
     * matches nothing we scraped. Surfaced so it is visibly parked, not lost.
     */
    protected function unmatchedCount(int $userId): int
    {
        return OutreachInboundMessage::query()
            ->active()
            ->forUser($userId)
            ->whereNull('leadId')
            ->count();
    }

    /**
     * Prefilled reply subject: the newest subject on the thread, with one "Re: " on it.
     *
     * @param  \Illuminate\Support\Collection  $messages
     * @param  \Illuminate\Support\Collection  $logs
     */
    protected function suggestedReplySubject($messages, $logs): string
    {
        $subject = '';

        $newestInbound = $messages->first(function ($message) {
            return $message->direction === OutreachInboundMessage::DIRECTION_INBOUND;
        });

        if ($newestInbound) {
            $subject = (string) $newestInbound->subject;
        } elseif ($logs->isNotEmpty()) {
            $subject = (string) $logs->first()->subjectUsed;
        }

        $subject = trim($subject);

        if ($subject === '') {
            return 'Re: our message';
        }

        return preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . $subject;
    }

    /**
     * HTML flattened to readable plain text.
     *
     * Script and style blocks go first: strip_tags drops the tags but keeps whatever was
     * between them, which would otherwise dump a stylesheet into the middle of a reply.
     */
    protected function plainBody(string $body): string
    {
        if (trim($body) === '') {
            return '';
        }

        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body);
        $text = preg_replace('#<br\s*/?>#i', "\n", (string) $text);
        $text = preg_replace('#</(p|div|tr|h[1-6]|li)>#i', "\n", (string) $text);
        $text = strip_tags((string) $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        // Trailing spaces on a line are what a stripped <style> block leaves behind; clear
        // them before collapsing blank lines, or they keep the blank lines alive.
        $text = preg_replace("/ *\n */", "\n", (string) $text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);

        return $this->clip(trim((string) $text), self::MAX_BODY_CHARS);
    }

    /**
     * Hard length limit with a visible marker, so a truncated body never reads as a
     * complete one.
     */
    protected function clip(string $value, int $limit): string
    {
        if ($limit <= 0 || mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit) . "\n\n[truncated]";
    }

    /**
     * "Aug 21, 2026 3:04 PM" in Manila time, whatever timezone the value carries.
     *
     * @param  \Carbon\Carbon  $when
     */
    protected function humanTime($when): string
    {
        return Carbon::parse($when)->timezone('Asia/Manila')->format('M j, Y g:i A');
    }

    /**
     * A raw aggregate value from the database as a Carbon, or null.
     *
     * @param  mixed  $value
     * @return \Carbon\Carbon|null
     */
    protected function toCarbon($value)
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
