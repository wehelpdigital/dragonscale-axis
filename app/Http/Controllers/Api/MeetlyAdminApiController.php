<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportTicket;
use App\Models\User;
use App\Services\Meetly\MeetlyCallbacks;
use App\Services\Meetly\MeetlyClients;
use App\Services\Meetly\MeetlyPaymentException;
use App\Services\Meetly\MeetlyPayments;
use App\Services\Meetly\MeetlySalesReport;
use App\Services\Meetly\MeetlySupport;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * /api/meetly/v1/admin: what Meetly's own /admin reads and does here, signed
 * like every Meetly call (MeetlyApiToken). DS AXIS stays the source of truth
 * for payments and tickets; these reuse the same services as Meetly > Payments
 * and Meetly > Support, so a payment approved in Meetly's /admin sends
 * payment.updated exactly like one approved here.
 *
 *   GET  /admin/overview                    counts for Meetly's admin dashboard
 *   GET  /admin/payments                    ?status&method&q&from&to&ref&page
 *   GET  /admin/payments/{token}            one checkout, the AI's reading, its events
 *   GET  /admin/payments/{token}/proof      the GCash or bank transfer receipt (image)
 *   POST /admin/payments/{token}/approve    {note?, adminNote?, by}
 *   POST /admin/payments/{token}/reject     {note, adminNote?, by}
 *   POST /admin/payments/{token}/recheck    {by}
 *   GET  /admin/tickets                     ?status&category&q&page (no status: all)
 *   GET  /admin/tickets/{id}                the ticket, its thread and internal notes
 *   POST /admin/tickets/{id}/reply          {body, by} → ticket.message to Meetly
 *   POST /admin/tickets/{id}/status         {status, internalNotes?, by} → ticket.status
 *   GET  /admin/sales                       ?from&to&group=day|month (MeetlySalesReport)
 *   POST /admin/clients/{ref}/status        {status, reason, by} → client.status
 *
 * `by` = {name, email} of the Meetly admin; payments record it in the admin
 * note ("From Meetly admin by …"), reviewedBy stays 0 (no DS AXIS user).
 * Events caused by these calls are delivered after the response: Meetly is
 * waiting on us.
 */
class MeetlyAdminApiController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private MeetlyPayments $payments, private MeetlySupport $support) {}

    public function overview(): JsonResponse
    {
        $count = fn (string $status) => MeetlyPayment::active()->where('status', $status)->count();
        // Real money only (PayPal Sandbox tests left out).
        $paid = fn ($from, $to) => MeetlyPayment::active()->real()->where('status', MeetlyPayment::PAID)
            ->whereBetween('paidAt', [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);
        $month = MeetlyTime::now()->startOfMonth();
        $lastMonth = $month->copy()->subMonthNoOverflow();

        return response()->json(['data' => [
            'reviews' => $count(MeetlyPayment::REVIEW),
            'pending' => $count(MeetlyPayment::PENDING),
            'openTickets' => MeetlySupportTicket::active()->where('status', MeetlySupportTicket::OPEN)->count(),
            'answeredTickets' => MeetlySupportTicket::active()->where('status', MeetlySupportTicket::ANSWERED)->count(),
            'clients' => MeetlyClient::active()->count(),
            'paying' => MeetlyClient::active()->paying()->count(),
            'suspended' => MeetlyClient::active()->where('status', MeetlyClient::SUSPENDED)->count(),
            'paidThisMonth' => ['count' => $paid($month, MeetlyTime::now())->count(), 'amount' => round((float) $paid($month, MeetlyTime::now())->sum(DB::raw(MeetlyPayment::PESOS)), 2)],
            'paidLastMonth' => ['count' => $paid($lastMonth, $month->copy()->subSecond())->count(), 'amount' => round((float) $paid($lastMonth, $month->copy()->subSecond())->sum(DB::raw(MeetlyPayment::PESOS)), 2)],
            'failedEvents' => MeetlyEvent::active()->where('status', MeetlyEvent::FAILED)->count(),
        ]]);
    }

    public function payments(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', '');
        $method = (string) $request->query('method', '');
        $search = trim((string) $request->query('q', ''));
        $ref = trim((string) $request->query('ref', ''));
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($key, '')) ? (string) $request->query($key) : null;
        $from = $date('from');
        $to = $date('to');

        $query = MeetlyPayment::active()
            ->when(isset(MeetlyPayment::STATUSES[$status]), fn ($q) => $q->where('status', $status))
            ->when(isset(MeetlyPayment::METHODS[$method]), fn ($q) => $q->where('method', $method))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'))
            ->when($ref !== '', fn ($q) => $q->where('ref', $ref))
            ->when($search !== '', function ($q) use ($search) {
                $digits = preg_replace('/\D/', '', $search);
                $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('ref', $search)
                    ->orWhere('token', $search)
                    ->orWhere('title', 'like', '%'.$search.'%')
                    ->orWhere('reference', 'like', '%'.$search.'%')
                    ->orWhere('paypalOrderId', $search)
                    ->when($digits !== '', fn ($q) => $q->orWhere('senderNumber', 'like', '%'.$digits.'%')));
            })
            ->orderByRaw("CASE WHEN status = 'review' THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        $page = $query->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));
        $counts = MeetlyPayment::active()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        return response()->json(['data' => [
            'items' => collect($page->items())->map(fn (MeetlyPayment $p) => self::paymentItem($p))->values()->all(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'total' => $page->total(),
            'counts' => $counts,
        ]]);
    }

    public function payment(string $token): JsonResponse
    {
        $payment = $this->findPayment($token);
        if (! $payment) {
            return $this->notFound('That checkout was not found.');
        }

        return response()->json(['data' => [
            'payment' => self::paymentView($payment),
            'events' => MeetlyEvent::active()->where('paymentId', $payment->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (MeetlyEvent $e) => [
                    'type' => $e->type,
                    'status' => $e->status,
                    'delivery' => $e->statusLabel(),
                    'lastError' => $e->lastError,
                    'createdAt' => MeetlyTime::iso($e->created_at),
                ])->values()->all(),
        ]]);
    }

    /** The buyer's receipt (it carries names and numbers: never cached). */
    public function proof(string $token)
    {
        $payment = $this->findPayment($token);
        $mime = $payment?->proofMime ?: 'image/jpeg';
        if (! $payment || ! $payment->proofPath || ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ! Storage::disk('public')->exists($payment->proofPath)) {
            return $this->notFound('This checkout has no receipt.');
        }

        return response(Storage::disk('public')->get($payment->proofPath), 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approve(Request $request, string $token): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->byRules() + [
            'note' => ['nullable', 'string', 'max:1000'],
            'adminNote' => ['nullable', 'string', 'max:4000'],
        ]);

        return $this->review($request, $token, $validator, fn (MeetlyPayment $p) => $this->payments->approve(
            $p, 0, $request->input('note'), $this->adminNote($p, $request, 'Approved'), true
        ));
    }

    public function reject(Request $request, string $token): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->byRules() + [
            'note' => ['required', 'string', 'max:1000'],
            'adminNote' => ['nullable', 'string', 'max:4000'],
        ], ['note.required' => 'Say why, in words the buyer will read.']);

        return $this->review($request, $token, $validator, fn (MeetlyPayment $p) => $this->payments->reject(
            $p, 0, (string) $request->input('note'), $this->adminNote($p, $request, 'Rejected'), true
        ));
    }

    public function recheck(Request $request, string $token): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->byRules());

        return $this->review($request, $token, $validator, fn (MeetlyPayment $p) => $this->payments->recheck($p, 0, true));
    }

    public function tickets(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', '');
        $category = (string) $request->query('category', '');
        $search = trim((string) $request->query('q', ''));
        $threads = MeetlySupport::installed();

        $query = MeetlySupportTicket::active()
            ->when(isset(MeetlySupportTicket::STATUSES[$status]), fn ($q) => $q->where('status', $status))
            ->when(isset(config('meetly.support_categories')[$category]), fn ($q) => $q->where('category', $category))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('number', 'like', '%'.$search.'%')
                ->orWhere('subject', 'like', '%'.$search.'%')
                ->orWhere('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('ref', $search)))
            ->when($threads, fn ($q) => $q->withCount(['messages' => fn ($m) => $m->where('delete_status', 'active')])
                ->withMax(['messages' => fn ($m) => $m->where('delete_status', 'active')], 'created_at'))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 WHEN status = 'answered' THEN 1 ELSE 2 END")
            ->orderByDesc('id');

        $page = $query->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));
        $counts = MeetlySupportTicket::active()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        return response()->json(['data' => [
            'items' => collect($page->items())->map(fn (MeetlySupportTicket $t) => MeetlySupport::listItem(
                $t, (int) ($t->messages_count ?? 0), $t->messages_max_created_at ?? null
            ))->values()->all(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'total' => $page->total(),
            'counts' => $counts,
        ]]);
    }

    public function ticket(int $id): JsonResponse
    {
        $ticket = MeetlySupportTicket::active()->find($id);
        if (! $ticket) {
            return $this->notFound('That ticket was not found.');
        }

        return response()->json(['data' => $this->thread($ticket)]);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $ticket = MeetlySupportTicket::active()->find($id);
        if (! $ticket) {
            return $this->notFound('That ticket was not found.');
        }
        $validator = Validator::make($request->all(), $this->byRules() + ['body' => ['required', 'string', 'min:2', 'max:10000']]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }
        if (! MeetlySupport::installed()) {
            return response()->json(['message' => 'Replies need the latest DS AXIS migration (meetly_support_messages).'], 503);
        }

        $by = (array) $request->input('by');
        $this->support->staffReply($ticket, (string) $request->input('body'), (string) $by['name'], $by['email'] ?? null, null, 'meetly', true);

        return response()->json(['data' => $this->thread($ticket->fresh())]);
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $ticket = MeetlySupportTicket::active()->find($id);
        if (! $ticket) {
            return $this->notFound('That ticket was not found.');
        }
        $validator = Validator::make($request->all(), $this->byRules() + [
            'status' => ['required', 'string', 'in:'.implode(',', array_keys(MeetlySupportTicket::STATUSES))],
            'internalNotes' => ['nullable', 'string', 'max:20000'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $this->support->setStatus($ticket, (string) $request->input('status'), $request->input('internalNotes'), $request->exists('internalNotes'), null, true);

        return response()->json(['data' => $this->thread($ticket->fresh())]);
    }

    public function sales(Request $request, MeetlySalesReport $report): JsonResponse
    {
        [$from, $to] = MeetlySalesReport::range($request->query('from'), $request->query('to'));

        return response()->json(['data' => $report->build($from, $to, (string) $request->query('group', 'day'))]);
    }

    /** Suspend or reactivate from Meetly's /admin (the status is decided here, so Meetly asks first). */
    public function clientStatus(Request $request, MeetlyClients $clients, MeetlyCallbacks $callbacks, string $ref): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->byRules() + [
            'status' => ['required', 'string', 'in:'.MeetlyClient::ACTIVE.','.MeetlyClient::SUSPENDED],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $status = (string) $request->input('status');
        $reason = trim((string) $request->input('reason'));
        $client = $clients->ensure($ref, null, null);
        $client->update([
            'status' => $status,
            'statusReason' => $status === MeetlyClient::SUSPENDED ? mb_substr($reason, 0, 500) : null,
        ]);
        $callbacks->emit('client.status', ['ref' => $client->ref, 'status' => $status, 'reason' => $reason], null, $client->ref, true);

        return response()->json(['data' => ['ref' => $client->ref, 'status' => $status]]);
    }

    // ------------------------------------------------------------------

    /** A payment in a list. */
    public static function paymentItem(MeetlyPayment $payment): array
    {
        return [
            'token' => $payment->token,
            'ref' => $payment->ref,
            'name' => $payment->name,
            'email' => $payment->email,
            'title' => $payment->title,
            'itemType' => $payment->itemType,
            'amount' => round((float) $payment->amount, 2),
            'currency' => (string) ($payment->currency ?: 'PHP'),
            'status' => $payment->status,
            'method' => $payment->method,
            'reference' => $payment->reference,
            // PayPal's Sandbox took it (fake money): no sale, in no money total.
            'test' => (bool) $payment->isTest,
            'createdAt' => MeetlyTime::iso($payment->created_at),
            'paidAt' => MeetlyTime::iso($payment->paidAt),
        ];
    }

    /** A payment with everything a reviewer needs (the buyer's numbers included: admins only). */
    public static function paymentView(MeetlyPayment $payment): array
    {
        $ai = is_array($payment->aiVerdict) ? $payment->aiVerdict : null;
        $hasProof = (bool) $payment->proofPath;

        return self::paymentItem($payment) + [
            'senderNumber' => $payment->senderNumber,
            'senderName' => $payment->senderName,
            // The GCash or bank account it was sent to (Settings > Payments), as it was then.
            'payAccount' => in_array($payment->method, MeetlyPayment::TRANSFERS, true) ? array_intersect_key(\App\Services\Meetly\MeetlyReceiptCheck::account($payment),
                array_flip(['method', 'bankName', 'accountName', 'accountNumber'])) : null,
            'paypalPayer' => $payment->paypalPayer,
            'note' => $payment->note,
            'adminNote' => $payment->adminNote,
            'aiVerdict' => $ai ? [
                'verdict' => $ai['verdict'] ?? null,
                'summary' => $ai['summary'] ?? null,
                'checks' => array_values(array_map(fn ($c) => [
                    'label' => (string) ($c['label'] ?? ''),
                    'ok' => $c['ok'] ?? null,
                    'detail' => (string) ($c['detail'] ?? ''),
                    'hard' => (bool) ($c['hard'] ?? false),
                ], array_filter((array) ($ai['checks'] ?? []), 'is_array'))),
                'notes' => $ai['notes'] ?? ($ai['read']['notes'] ?? null),
            ] : null,
            'hasProof' => $hasProof,
            'reviewedAt' => MeetlyTime::iso($payment->reviewedAt),
            'reviewedBy' => $payment->reviewedBy ? User::find($payment->reviewedBy)?->name : ($payment->reviewedAt ? 'LemonJuice admin' : null),
            'callbackStatus' => $payment->callbackStatus,
            'can' => [
                'approve' => in_array($payment->status, [MeetlyPayment::REVIEW, MeetlyPayment::REJECTED], true)
                    || ($payment->status === MeetlyPayment::PENDING && ($hasProof || $payment->paypalCaptureId)),
                'reject' => in_array($payment->status, [MeetlyPayment::PENDING, MeetlyPayment::REVIEW], true),
                'recheck' => $payment->status === MeetlyPayment::REVIEW && in_array($payment->method, MeetlyPayment::TRANSFERS, true) && $hasProof,
            ],
        ];
    }

    private function review(Request $request, string $token, $validator, callable $step): JsonResponse
    {
        $payment = $this->findPayment($token);
        if (! $payment) {
            return $this->notFound('That checkout was not found.');
        }
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        try {
            $payment = $step($payment);
        } catch (MeetlyPaymentException $e) {
            return response()->json(array_filter(['message' => $e->getMessage(), 'errors' => $e->errors ?: null]), $e->status);
        }

        return response()->json(['data' => self::paymentView($payment)]);
    }

    /** The reviewer's note, the earlier note kept, and who did it in Meetly. */
    private function adminNote(MeetlyPayment $payment, Request $request, string $did): string
    {
        $by = (array) $request->input('by');
        $who = trim((string) ($by['name'] ?? '')).(! empty($by['email']) ? ' ('.trim((string) $by['email']).')' : '');
        $lines = array_filter([
            trim((string) $payment->adminNote),
            trim((string) $request->input('adminNote', '')),
            $did.' from LemonJuice admin by '.$who.' on '.MeetlyTime::now()->format('M j, Y g:i A').'.',
        ], fn ($line) => $line !== '');

        return mb_substr(implode("\n", $lines), -5000);
    }

    private function thread(MeetlySupportTicket $ticket): array
    {
        return [
            'ref' => $ticket->ref,
            'number' => $ticket->number,
            'ticket' => MeetlySupport::ticketView($ticket),
            'messages' => MeetlySupport::messages($ticket)->map(fn ($m) => MeetlySupport::messageView($m))->values()->all(),
        ];
    }

    private function findPayment(string $token): ?MeetlyPayment
    {
        return MeetlyPayment::active()->where('token', $token)->first();
    }

    private function byRules(): array
    {
        return [
            'by' => ['required', 'array'],
            'by.name' => ['required', 'string', 'max:150'],
            'by.email' => ['nullable', 'string', 'max:191'],
        ];
    }

    private function invalid($validator): JsonResponse
    {
        return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 404);
    }
}
