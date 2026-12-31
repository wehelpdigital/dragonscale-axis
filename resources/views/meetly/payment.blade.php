@extends('layouts.master')

@php
    use App\Services\Meetly\MeetlyTime;
    $ai = is_array($payment->aiVerdict) ? $payment->aiVerdict : null;
    $verdictLabels = ['pass' => 'Every check passed', 'fail' => 'Something does not match', 'unsure' => 'Could not confirm everything', 'error' => 'Could not read it', 'skipped' => 'Not checked by the AI', 'running' => 'Checking…'];
@endphp

@section('title') {{ $payment->title }} · LemonJuice.io @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io Payments @endslot
        @slot('title') Payment #{{ $payment->id }} @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h4 class="text-dark mb-1">{{ $payment->title }} <span class="badge {{ $payment->statusBadge() }} align-middle">{{ $payment->statusLabel() }}</span>@if ($payment->isTest) <span class="badge bg-warning text-dark align-middle" title="PayPal's Sandbox: fake money, not a sale">Test</span>@endif</h4>
                <div class="text-secondary"><span class="text-dark fw-semibold">{{ $payment->amountLabel() }}</span> · {{ $payment->methodLabel() ?? 'no method chosen yet' }} · <span class="mono">{{ $payment->token }}</span></div>
            </div>
            <a href="{{ route('meetly-payments.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i>All payments</a>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Checkout</div>
                        <div class="facts">
                            <div><span>Client</span><b>@if ($client)<a href="{{ route('meetly-clients.show', ['ref' => $client->ref]) }}">{{ $payment->name ?: $client->name ?: $payment->ref }}</a>@else{{ $payment->name ?: $payment->ref }}@endif</b></div>
                            <div><span>Email</span><b>{{ $payment->email ?: '—' }}</b></div>
                            <div><span>Meetly ref</span><b class="mono">{{ $payment->ref }}</b></div>
                            <div><span>Item</span><b>{{ \App\Services\Meetly\MeetlyPayments::itemLabel($payment) }}</b></div>
                            <div><span>Amount</span><b>{{ $payment->amountLabel() }} {{ $payment->currency }}@if ($payment->amountPhp !== null && strtoupper((string) $payment->currency) !== 'PHP') <span class="text-secondary fw-normal">(about ₱{{ number_format($payment->pesos(), 2) }})</span>@endif</b></div>
                            <div><span>Created</span><b>{{ MeetlyTime::show($payment->created_at) }}</b></div>
                            <div><span>Expires</span><b>{{ MeetlyTime::show($payment->expiresAt) }}</b></div>
                            <div><span>Paid</span><b>{{ MeetlyTime::show($payment->paidAt) }}</b></div>
                            @if ((float) $payment->refundedAmount > 0)
                                <div><span>Refunded</span><b>{{ \App\Models\MeetlyPayment::money($payment->refundedAmount, $payment->currency) }}@if ($payment->status === \App\Models\MeetlyPayment::PAID) <span class="text-secondary fw-normal">of {{ $payment->amountLabel() }}</span>@endif</b></div>
                            @endif
                            <div><span>Reviewed</span><b>{{ MeetlyTime::show($payment->reviewedAt) }}@if ($reviewer) <small class="text-secondary">by {{ $reviewer->name }}</small>@endif</b></div>
                            <div><span>Buyer IP</span><b>{{ $payment->ip ?: '—' }}</b></div>
                            <div><span>In /ecom-orders</span><b>@if ($payment->ecomOrderId)<a href="{{ route('ecom-orders') }}">{{ \App\Services\Meetly\MeetlyEcomOrderLogger::orderNumber($payment) }}</a>@elseif ($payment->ecomError)<span class="text-danger">{{ $payment->ecomError }}</span>@else — @endif</b></div>
                        </div>
                    </div>
                </div>

                @if (in_array($payment->method, \App\Models\MeetlyPayment::TRANSFERS, true) || $payment->proofPath)
                    @php $sentTo = \App\Services\Meetly\MeetlyReceiptCheck::account($payment); @endphp
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">{{ $payment->method === 'bank' ? 'Bank transfer receipt' : 'GCash receipt' }}</div>
                            <div class="row g-3">
                                <div class="col-md-6 proof">
                                    @if ($payment->proofPath)
                                        <img src="{{ route('meetly-payments.proof', ['id' => $payment->id]) }}" alt="The buyer's receipt" id="mlProof">
                                        <div class="sub mt-1">Click to zoom.</div>
                                    @else
                                        <p class="text-secondary mb-0">No receipt uploaded.</p>
                                    @endif
                                </div>
                                <div class="col-md-6">
                                    <div class="facts" style="grid-template-columns: 1fr;">
                                        <div><span>Sent to</span><b>{{ $sentTo['method'] === 'bank' ? trim(($sentTo['bankName'] ?? 'Bank').' · '.$sentTo['accountName']) : 'GCash · '.$sentTo['accountName'] }} <span class="mono">{{ \App\Models\PayAccount::spaced($sentTo['accountNumber'], $sentTo['method'] !== 'bank') }}</span>@if (! $payment->payAccount) <small class="text-secondary">(the main GCash account: paid before Settings › Payments)</small>@endif</b></div>
                                        <div><span>Reference the buyer typed</span><b class="mono">{{ $payment->reference ?: '—' }}</b></div>
                                        <div><span>Paid from (number)</span><b class="mono">{{ $payment->senderNumber ? \App\Services\Meetly\MeetlySettings::spacedNumber($payment->senderNumber) : '—' }}</b></div>
                                        <div><span>Sender name</span><b>{{ $payment->senderName ?: '—' }}</b></div>
                                        @if (! empty($ai['read']))
                                            <div><span>The AI read</span><b class="small">₱{{ number_format((float) ($ai['read']['amount'] ?? 0), 2) }} to {{ $ai['read']['recipientName'] ?: '?' }} {{ $ai['read']['recipientNumber'] ?: '' }}, ref {{ $ai['read']['ref'] ?: '?' }}, {{ $ai['read']['dateTime'] ?: 'no date' }}</b></div>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <div class="sec-title mt-3">AI verdict</div>
                            @if ($ai)
                                <span class="verdict {{ $ai['verdict'] ?? 'skipped' }}"><b>{{ $verdictLabels[$ai['verdict'] ?? ''] ?? ($ai['verdict'] ?? '') }}.</b> {{ $ai['summary'] ?? '' }}</span>
                                @if (! empty($ai['checks']))
                                    <div class="checks">
                                        @foreach ($ai['checks'] as $c)
                                            <div class="check">
                                                <i class="{{ ($c['ok'] ?? null) === true ? 'y' : (($c['ok'] ?? null) === false ? 'n' : 'q') }}">{{ ($c['ok'] ?? null) === true ? '✓' : (($c['ok'] ?? null) === false ? '✕' : '?') }}</i>
                                                <div><span class="text-dark">{{ $c['label'] ?? '' }}</span>@if (empty($c['hard'])) <span class="badge bg-light text-dark">advice</span>@endif<small>{{ $c['detail'] ?? '' }}</small></div>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                @if (! empty($ai['read']['notes']))<p class="text-secondary small mt-2 mb-0">AI note: {{ $ai['read']['notes'] }}</p>@endif
                            @elseif ($payment->aiStatus === 'running')
                                <span class="verdict running">The AI is reading the receipt…</span>
                            @else
                                <p class="text-secondary mb-0">Not read by the AI.</p>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($payment->paypalOrderId)
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">PayPal</div>
                            <div class="facts">
                                <div><span>Order</span><b class="mono">{{ $payment->paypalOrderId }}</b></div>
                                <div><span>Account</span><b>{{ $payment->paypalMode === 'sandbox' ? 'PayPal\'s Sandbox (test, fake money)' : ($payment->paypalMode === 'live' ? 'Live' : '—') }}</b></div>
                                <div><span>Capture</span><b class="mono">{{ $payment->paypalCaptureId ?: '—' }}</b></div>
                                <div><span>Payer</span><b>{{ $payment->paypalPayer ?: '—' }}</b></div>
                                <div><span>Last asked</span><b>{{ MeetlyTime::show($payment->paypalCheckedAt) }}</b></div>
                            </div>
                        </div>
                    </div>
                @endif

                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="sec-title mb-0">Delivery to Meetly (payment.updated)</div>
                            @if ($can['resend'])
                                <form method="POST" action="{{ route('meetly-payments.resend') }}">@csrf<input type="hidden" name="id" value="{{ $payment->id }}">
                                    <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bx bx-send me-1"></i>Resend to Meetly</button></form>
                            @endif
                        </div>
                        @if ($events->isEmpty())
                            <p class="text-secondary mb-0">Nothing sent yet: Meetly hears about a payment when it becomes paid, rejected or needs review.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light"><tr><th>Event</th><th>Status sent</th><th>Delivery</th><th>Attempts</th><th>Next try</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach ($events as $e)
                                            <tr>
                                                <td class="mono text-dark">{{ $e->eventId }}<div class="sub">{{ MeetlyTime::show($e->created_at) }}</div></td>
                                                <td class="text-dark">{{ $e->payload()['data']['status'] ?? '—' }}</td>
                                                <td><span class="badge {{ $e->statusBadge() }}">{{ $e->statusLabel() }}</span>
                                                    @if ($e->lastError)<div class="sub text-danger">{{ $e->lastError }}</div>@endif
                                                    @if ($e->deliveredAt)<div class="sub">{{ MeetlyTime::show($e->deliveredAt) }}</div>@endif</td>
                                                <td class="text-dark">{{ $e->attempts }}@if ($e->lastHttpStatus) <span class="sub">(HTTP {{ $e->lastHttpStatus }})</span>@endif</td>
                                                <td class="text-secondary">{{ $e->nextAttemptAt ? MeetlyTime::show($e->nextAttemptAt) : '—' }}</td>
                                                <td>@if ($e->status !== 'delivered')
                                                    <form method="POST" action="{{ route('meetly-events.retry') }}">@csrf<input type="hidden" name="id" value="{{ $e->id }}">
                                                        <button type="submit" class="btn btn-sm btn-outline-warning py-0">Send now</button></form>
                                                @endif</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Notes</div>
                        <div class="mb-2"><span class="text-secondary small d-block">Shown to the buyer</span><span class="text-dark">{{ $payment->note ?: '—' }}</span></div>
                        <div><span class="text-secondary small d-block">Internal</span><pre class="notes">{{ $payment->adminNote ?: '—' }}</pre></div>
                    </div>
                </div>

                @if ($can['approve'])
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">Approve</div>
                            <p class="text-secondary small">The payment becomes paid, is logged in /ecom-orders, and Meetly applies it (the plan, the webinar time or the storage).</p>
                            <form method="POST" action="{{ route('meetly-payments.approve') }}" onsubmit="return confirm('Approve this payment of {{ $payment->amountLabel() }}?');">
                                @csrf
                                <input type="hidden" name="id" value="{{ $payment->id }}">
                                <label class="form-label text-dark" for="mlApproveNote">Note for the buyer (optional)</label>
                                <input type="text" class="form-control mb-2" id="mlApproveNote" name="note" maxlength="1000">
                                <label class="form-label text-dark" for="mlApproveAdmin">Internal note (optional)</label>
                                <input type="text" class="form-control" id="mlApproveAdmin" name="adminNote" maxlength="5000">
                                <button type="submit" class="btn btn-success mt-3"><i class="bx bx-check-circle me-1"></i>Approve payment</button>
                            </form>
                        </div>
                    </div>
                @endif

                @if ($can['reject'])
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">Reject</div>
                            <form method="POST" action="{{ route('meetly-payments.reject') }}">
                                @csrf
                                <input type="hidden" name="id" value="{{ $payment->id }}">
                                <label class="form-label text-dark" for="mlRejectNote">Why, for the buyer <span class="text-danger">*</span></label>
                                <textarea class="form-control mb-2" id="mlRejectNote" name="note" rows="3" maxlength="1000" required placeholder="e.g. The receipt shows ₱200, the plan is ₱899. Please send the rest or contact us."></textarea>
                                <label class="form-label text-dark" for="mlRejectAdmin">Internal note (optional)</label>
                                <input type="text" class="form-control" id="mlRejectAdmin" name="adminNote" maxlength="5000">
                                <button type="submit" class="btn btn-danger mt-3"><i class="bx bx-x-circle me-1"></i>Reject payment</button>
                            </form>
                        </div>
                    </div>
                @endif

                @if ($can['refund'])
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">Refund</div>
                            @php $refundable = \App\Models\MeetlyPayment::money($payment->refundable(), $payment->currency); @endphp
                            <p class="text-secondary small mb-2">Send the money back first ({{ $payment->methodLabel() ?? 'the way it was paid' }}), then mark it here: all {{ $refundable }}{{ (float) $payment->refundedAmount > 0 ? ' still paid' : '' }}, or part of it. All of it makes the payment and its /ecom-orders order refunded; Meetly is told either way.</p>
                            <p class="text-secondary small mb-2">{{ \App\Services\Meetly\MeetlyPayments::refundTakesBack($payment) }}</p>
                            <p class="text-secondary small">Part of it: {{ \App\Services\Meetly\MeetlyPayments::partRefundTakesBack($payment) }}</p>
                            <form method="POST" action="{{ route('meetly-payments.refund') }}" onsubmit="var a = this.amount.value; return confirm(a ? 'Mark ' + a + ' of this payment as refunded? It cannot be undone.' : 'Mark all {{ $refundable }} of this payment as refunded? It cannot be undone.');">
                                @csrf
                                <input type="hidden" name="id" value="{{ $payment->id }}">
                                <label class="form-label text-dark" for="mlRefundAmount">Amount sent back ({{ $payment->currency ?: 'PHP' }})</label>
                                <input type="number" class="form-control mb-1" id="mlRefundAmount" name="amount" min="0.01" max="{{ number_format($payment->refundable(), 2, '.', '') }}" step="0.01" placeholder="{{ number_format($payment->refundable(), 2, '.', '') }}">
                                <div class="form-text mb-2">Leave it empty to refund all {{ $refundable }}.</div>
                                <label class="form-label text-dark" for="mlRefundNote">Note for the buyer (optional)</label>
                                <input type="text" class="form-control mb-2" id="mlRefundNote" name="note" maxlength="1000" placeholder="e.g. Sent back to your GCash on Dec 31.">
                                <label class="form-label text-dark" for="mlRefundAdmin">Internal note (optional)</label>
                                <input type="text" class="form-control" id="mlRefundAdmin" name="adminNote" maxlength="4000">
                                <button type="submit" class="btn btn-outline-danger mt-3"><i class="bx bx-undo me-1"></i>Mark as refunded</button>
                            </form>
                        </div>
                    </div>
                @endif

                @if ($can['recheck'])
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">Read the receipt again</div>
                            <p class="text-secondary small">The AI reads it once more (after you changed the GCash settings, say).</p>
                            <form method="POST" action="{{ route('meetly-payments.recheck') }}">@csrf<input type="hidden" name="id" value="{{ $payment->id }}">
                                <button type="submit" class="btn btn-outline-primary"><i class="bx bx-refresh me-1"></i>Check again</button></form>
                        </div>
                    </div>
                @endif

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">What Meetly reads (Payment)</div>
                        <pre class="notes mono">{{ json_encode($view, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>
                </div>
            </div>
        </div>
        <div class="ml-zoom" id="mlZoom"><img alt="Receipt, zoomed"></div>
    </div>
@endsection

@section('script')
<script>
$(function () {
    const $zoom = $('#mlZoom');
    $('#mlProof').on('click', function () { $zoom.find('img').attr('src', this.src); $zoom.addClass('is-on'); });
    $zoom.on('click', () => $zoom.removeClass('is-on'));
    $(document).on('keydown', (e) => { if (e.key === 'Escape') { $zoom.removeClass('is-on'); } });
});
</script>
@endsection
