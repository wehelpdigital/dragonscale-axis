<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Models\User;
use App\Services\Meetly\MeetlyCallbacks;
use App\Services\Meetly\MeetlyPaymentException;
use App\Services\Meetly\MeetlyPayments;
use App\Services\Meetly\MeetlySettings;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Meetly > Payments: every checkout, the review queue first, with filters
 * (status, method, dates, search). A payment's page shows the GCash receipt,
 * the reference and number the buyer typed, the AI's verdict and reasons (or
 * the PayPal order), and the events sent to Meetly; a person approves,
 * rejects with a note the buyer reads, has the receipt read again, or
 * resends the payment to Meetly. Approve / reject send payment.updated.
 */
class MeetlyPaymentsController extends MeetlyController
{
    private const PER_PAGE = 30;

    public function __construct(private MeetlyPayments $payments) {}

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Payments');
        }

        $status = (string) $request->input('status', '');
        $method = (string) $request->input('method', '');
        $from = (string) $request->input('from', '');
        $to = (string) $request->input('to', '');
        $search = trim((string) $request->input('q', ''));
        $ref = trim((string) $request->input('ref', ''));
        $date = fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;

        $query = MeetlyPayment::active()
            ->when(isset(MeetlyPayment::STATUSES[$status]), fn ($q) => $q->where('status', $status))
            ->when(isset(MeetlyPayment::METHODS[$method]), fn ($q) => $q->where('method', $method))
            ->when($method === 'none', fn ($q) => $q->whereNull('method'))
            ->when($date($from), fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($date($to), fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'))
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

        $counts = MeetlyPayment::active()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();

        return view('meetly.payments', [
            'payments' => $query->paginate(self::PER_PAGE)->withQueryString(),
            'counts' => $counts,
            'paidTotal' => (float) MeetlyPayment::active()->real()->where('status', MeetlyPayment::PAID)->sum(DB::raw(MeetlyPayment::PESOS)),
            'paypalSandbox' => MeetlySettings::pay()['paypalSandbox'],
            'filters' => compact('status', 'method', 'from', 'to', 'search', 'ref'),
        ]);
    }

    public function show(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Payment');
        }
        $payment = MeetlyPayment::active()->find($this->id($request->query('id')));
        if (! $payment) {
            return redirect()->route('meetly-payments.index')->with('error', 'That payment was not found.');
        }

        return view('meetly.payment', [
            'payment' => $payment,
            'client' => MeetlyClient::where('ref', $payment->ref)->first(),
            'reviewer' => $payment->reviewedBy ? User::find($payment->reviewedBy) : null,
            'events' => MeetlyEvent::active()->where('paymentId', $payment->id)->orderByDesc('id')->get(),
            'view' => MeetlyPayments::view($payment),
            'can' => [
                'approve' => in_array($payment->status, [MeetlyPayment::REVIEW, MeetlyPayment::REJECTED], true)
                    || ($payment->status === MeetlyPayment::PENDING && ($payment->proofPath || $payment->paypalCaptureId)),
                'reject' => in_array($payment->status, [MeetlyPayment::PENDING, MeetlyPayment::REVIEW], true),
                'recheck' => $payment->status === MeetlyPayment::REVIEW && in_array($payment->method, MeetlyPayment::TRANSFERS, true) && $payment->proofPath,
                'resend' => in_array($payment->status, MeetlyPayment::NOTIFY, true),
                'refund' => $payment->status === MeetlyPayment::PAID,
            ],
        ]);
    }

    /** The buyer's receipt, for admins only (it carries names and numbers). */
    public function proof(Request $request)
    {
        $payment = MeetlyPayment::active()->find($this->id($request->query('id')));
        abort_unless($payment && $payment->proofPath && Storage::disk('public')->exists($payment->proofPath), 404);

        return response(Storage::disk('public')->get($payment->proofPath), 200, [
            'Content-Type' => $payment->proofMime ?: 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function approve(Request $request)
    {
        return $this->act($request, fn (MeetlyPayment $p) => $this->payments->approve($p, (int) Auth::id(), $request->input('note'), $request->input('adminNote')),
            'Approved: the payment is paid and Meetly was told.');
    }

    public function reject(Request $request)
    {
        if (trim((string) $request->input('note', '')) === '') {
            return back()->with('error', 'Say why, in words the buyer will read.');
        }

        return $this->act($request, fn (MeetlyPayment $p) => $this->payments->reject($p, (int) Auth::id(), (string) $request->input('note'), $request->input('adminNote')),
            'Rejected. The buyer sees your note in Meetly.');
    }

    /**
     * The money was sent back, all of what is left or part of it (amount): the payment becomes refunded, or stays
     * paid with part refunded. LemonJuice takes back what it gave, or the same share of it, by itself.
     */
    public function refund(Request $request)
    {
        $raw = trim((string) $request->input('amount', ''));
        if ($raw !== '' && ! is_numeric($raw)) {
            return back()->with('error', 'Type the amount sent back as a number, like 100 or 99.50.');
        }
        $amount = $raw === '' ? null : (float) $raw;
        $payment = MeetlyPayment::active()->find($this->id($request->input('id')));
        $part = $payment && $amount !== null && round($amount, 2) < $payment->refundable();

        return $this->act($request, fn (MeetlyPayment $p) => $this->payments->refund($p, (int) Auth::id(), $request->input('note'), $request->input('adminNote'), false, false, $amount),
            $part
                ? 'Refunded '.MeetlyPayment::money($amount, $payment->currency).' of '.$payment->amountLabel().' and Meetly was told. '.MeetlyPayments::partRefundTakesBack($payment)
                : 'Refunded and Meetly was told. '.($payment ? MeetlyPayments::refundTakesBack($payment) : ''));
    }

    public function recheck(Request $request)
    {
        return $this->act($request, fn (MeetlyPayment $p) => $this->payments->recheck($p, (int) Auth::id()), 'The receipt was read again.');
    }

    public function resend(Request $request, MeetlyCallbacks $callbacks)
    {
        $payment = MeetlyPayment::active()->find($this->id($request->input('id')));
        if (! $payment) {
            return redirect()->route('meetly-payments.index')->with('error', 'That payment was not found.');
        }
        $event = $callbacks->resendPayment($payment, (int) Auth::id());

        return $this->said(redirect()->route('meetly-payments.show', ['id' => $payment->id]), $event, 'Sent to Meetly again.');
    }

    /** Deliver one waiting or failed event now. */
    public function retryEvent(Request $request, MeetlyCallbacks $callbacks)
    {
        $event = MeetlyEvent::active()->find($this->id($request->input('id')));
        if (! $event) {
            return back()->with('error', 'That event was not found.');
        }
        if ($event->status === MeetlyEvent::DELIVERED) {
            return back()->with('success', 'Meetly already has that event.');
        }
        $event = $callbacks->deliver($event);

        return $this->said(back(), $event, 'Delivered.');
    }

    private function act(Request $request, callable $do, string $success)
    {
        $payment = MeetlyPayment::active()->find($this->id($request->input('id')));
        if (! $payment) {
            return redirect()->route('meetly-payments.index')->with('error', 'That payment was not found.');
        }
        $back = redirect()->route('meetly-payments.show', ['id' => $payment->id]);

        try {
            $payment = $do($payment);
        } catch (MeetlyPaymentException $e) {
            return $back->with('error', $e->getMessage());
        }

        if (in_array($payment->status, MeetlyPayment::NOTIFY, true) && $payment->callbackStatus && $payment->callbackStatus !== MeetlyEvent::DELIVERED) {
            return $back->with('warning', str_replace(' and Meetly was told', '', $success).' Meetly did not take the event yet ('
                .($payment->callbackLastError ?: 'no answer').'); it is sent again automatically.');
        }

        return $back->with('success', $success);
    }

    private function said($redirect, ?MeetlyEvent $event, string $success)
    {
        if (! $event) {
            return $redirect->with('error', 'The event could not be made.');
        }
        if ($event->status === MeetlyEvent::DELIVERED) {
            return $redirect->with('success', $success);
        }

        return $redirect->with('warning', 'Meetly did not take it ('.($event->lastError ?: 'no answer').').'
            .($event->nextAttemptAt ? ' Tried again at '.MeetlyTime::show($event->nextAttemptAt, '', 'g:i A').'.' : ''));
    }
}
