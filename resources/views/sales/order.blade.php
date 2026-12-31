@extends('layouts.master')

@php
    use App\Models\SalesOrder;
    use App\Services\Sales\SalesLedger;
    $d = $detail;
    $ai = $d['ai'];
    $verdictLabels = ['pass' => 'Every check passed', 'fail' => 'Something does not match', 'unsure' => 'Could not confirm everything', 'error' => 'Could not read it', 'skipped' => 'Not checked by the AI', 'running' => 'Checking…'];
    $when = fn ($at) => $at ? $at->format('M j, Y g:i A') : '—';
@endphp

@section('title') {{ $order->orderNo ?: 'Sale' }} · Sales &amp; Orders @endsection

@section('css')
@include('sales._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Sales &amp; Orders @endslot
        @slot('title') {{ $order->orderNo ?: 'Sale #'.$order->sourceId }} @endslot
    @endcomponent

    <div id="so">
        @include('sales._flash')

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <a href="{{ $back }}" class="btn btn-light btn-sm"><i class="bx bx-arrow-back me-1"></i>Back to the list</a>
            @if ($d['link'])
                <a href="{{ $d['link'] }}" class="btn btn-outline-primary btn-sm"><i class="bx bx-link-external me-1"></i>{{ $d['linkLabel'] ?: 'Open in '.$sourceLabel }}</a>
            @endif
        </div>

        @if (! empty($d['error']))
            <div class="alert alert-warning" role="alert"><i class="bx bx-error me-1"></i><span class="text-dark">{{ $d['error'] }}</span></div>
        @endif
        @if ($order->delete_status !== 'active')
            <div class="alert alert-warning" role="alert"><i class="bx bx-error me-1"></i><span class="text-dark">This sale is no longer in {{ $sourceLabel }} (removed there).</span></div>
        @endif
        @if ($order->isIgnored())
            <div class="alert alert-secondary d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert">
                <span class="text-dark"><i class="bx bx-hide me-1"></i><b>Ignored</b> {{ $when($order->ignoredAt) }}{{ $ignoredBy ? ' by '.$ignoredBy : '' }}{{ $order->ignoreNote ? ': “'.$order->ignoreNote.'”' : '' }}.
                    It is left out of the lists, the counts and the sales flows, and comes back by itself if it is paid or a new receipt comes in.</span>
                <button type="button" class="btn btn-sm btn-light" id="soUnignore"><i class="bx bx-show me-1"></i>Bring it back</button>
            </div>
        @endif

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <span class="biz mb-1"><span class="dot" style="background: {{ SalesLedger::color($order->businessKey) }}"></span>{{ $order->company }}</span>
                                <h4 class="text-dark mb-0">{{ $order->money() }}
                                    @if (strtoupper((string) $order->currency) !== 'PHP' && $order->amountPhp !== null)<small class="text-secondary fs-6">≈ ₱{{ number_format((float) $order->amountPhp, 2) }}</small>@endif
                                </h4>
                                @if ($order->isPartlyRefunded())
                                    <div class="text-dark small"><i class="bx bx-undo" aria-hidden="true"></i> Refunded in part: {{ $order->refundedMoney() }} sent back, {{ $order->keptMoney() }} kept</div>
                                @endif
                                <div class="text-dark">{{ $order->product }}@if ($order->itemTitle) · {{ $order->itemTitle }}@endif</div>
                            </div>
                            <div class="text-end">
                                <span class="badge {{ $order->statusBadge() }} fs-6"><i class="bx {{ $order->statusIcon() }} me-1" aria-hidden="true"></i>{{ $order->statusLabel() }}</span>
                                @if ($order->isTest)<div class="mt-1"><span class="badge bg-warning text-dark"><i class="bx bx-test-tube me-1"></i>Test: left out of the totals</span></div>@endif
                                @if ($order->sourceStatus)<div class="sub mt-1">In {{ $sourceLabel }}: {{ $order->sourceStatus }}</div>@endif
                            </div>
                        </div>

                        <div class="facts mb-3">
                            <div><span>Order</span><b class="mono">{{ $order->orderNo ?: '#'.$order->sourceId }}</b></div>
                            <div><span>Buyer</span><b>{{ $order->buyerName ?: '—' }}</b></div>
                            <div><span>Email</span><b class="text-break">{{ $order->buyerEmail ?: '—' }}</b></div>
                            <div><span>Paid with</span><b>{{ $order->methodLabel() }}</b></div>
                            @if ($order->payAccountLabel)<div><span>Paid into</span><b>{{ $order->payAccountLabel }}</b></div>@endif
                            @if ($order->reference)<div><span>Reference</span><b class="mono">{{ $order->reference }}</b></div>@endif
                            <div><span>Sold through</span><b>{{ $order->channelLabel() }}</b></div>
                            <div><span>Ordered</span><b>{{ $when($order->orderedAt) }}</b></div>
                            <div><span>Paid</span><b>{{ $when($order->paidAt) }}</b></div>
                            @if ($order->decidedAt)<div><span>Decided</span><b>{{ $when($order->decidedAt) }}</b></div>@endif
                            @php
                                // A business's own facts can repeat what is shown above (its item, its reference): once is enough.
                                $shown = array_filter([(string) $order->reference, (string) $order->itemTitle], fn ($v) => trim($v) !== '');
                            @endphp
                            @foreach ($d['facts'] as [$label, $value])
                                @continue(in_array(trim((string) $value), $shown, true))
                                <div><span>{{ $label }}</span><b>{{ $value !== '' && $value !== null ? $value : '—' }}</b></div>
                            @endforeach
                        </div>

                        @if ($canApprove || $canReject)
                            <div class="sec-title">Decide</div>
                            @if ($d['gives'])<p class="text-dark small mb-2"><i class="bx bx-gift me-1"></i>{{ $d['gives'] }}</p>@endif
                            <div class="d-flex flex-wrap gap-2">
                                @if ($canApprove)
                                    <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#approveModal"><i class="bx bx-check me-1"></i>Approve</button>
                                @endif
                                @if ($canReject)
                                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectModal"><i class="bx bx-x me-1"></i>Reject</button>
                                @endif
                            </div>
                        @elseif (in_array($order->status, [SalesOrder::REVIEW, SalesOrder::PENDING], true) && $d['link'])
                            <p class="text-secondary small mb-0"><i class="bx bx-info-circle me-1"></i>This sale is decided in {{ $sourceLabel }} itself: <a href="{{ $d['link'] }}">{{ $d['linkLabel'] ?: 'open it there' }}</a>.</p>
                        @endif
                        @if ($canIgnore)
                            <div class="mt-3 pt-3 border-top">
                                <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#ignoreModal"><i class="bx bx-hide me-1"></i>Ignore this sale</button>
                                <small class="text-secondary d-block mt-1">Takes it out of the lists, the counts and the sales flows (a test, a mistake, a buyer who will not pay). It waits in the Ignored tab.</small>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="sec-title">Payment screenshot</div>
                        @if ($d['proofUrl'] && $d['proofIsPdf'])
                            <a href="{{ $d['proofUrl'] }}" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm"><i class="bx bxs-file-pdf me-1"></i>Open the receipt (PDF)</a>
                        @elseif ($d['proofUrl'])
                            <div class="proof"><img src="{{ $d['proofUrl'] }}" alt="The buyer's payment screenshot" id="soProof"></div>
                            <small class="text-secondary">Click it to see it bigger.</small>
                        @else
                            <p class="text-secondary mb-0">{{ in_array($order->method, ['gcash', 'bank'], true) ? 'No screenshot sent yet.' : 'None: '.$order->methodLabel().' confirms the payment itself.' }}</p>
                        @endif

                        <div class="sec-title mt-3">AI verdict</div>
                        @if ($ai)
                            <span class="verdict {{ in_array($ai['verdict'], array_keys($verdictLabels), true) ? $ai['verdict'] : 'skipped' }}"><b>{{ $verdictLabels[$ai['verdict']] ?? ucfirst($ai['verdict']) }}.</b> {{ $ai['summary'] }}</span>
                            @if (! empty($ai['checks']))
                                <div class="checks">
                                    @foreach ($ai['checks'] as $c)
                                        @php $ok = $c['ok'] ?? null; @endphp
                                        <div class="check">
                                            <i class="{{ $ok === true ? 'y' : ($ok === false ? 'n' : 'q') }}" aria-hidden="true">{{ $ok === true ? '✓' : ($ok === false ? '✕' : '?') }}</i>
                                            <div><span class="text-dark">{{ $c['label'] ?? '' }}</span>
                                                <span class="visually-hidden">{{ $ok === true ? 'passed' : ($ok === false ? 'failed' : 'unsure') }}</span>
                                                @if (array_key_exists('hard', $c) && empty($c['hard'])) <span class="badge bg-light text-dark">advice</span>@endif
                                                <small>{{ $c['detail'] ?? '' }}</small></div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        @else
                            <p class="text-secondary mb-0">Not read by the AI.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if ($canApprove)
        <div class="modal fade" id="approveModal" tabindex="-1" aria-labelledby="approveTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="approveTitle"><i class="bx bx-check-circle text-success me-2"></i>Approve this sale?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-2">{{ $order->money() }} from <b>{{ $order->buyerName ?: $order->buyerEmail ?: 'the buyer' }}</b> for {{ $order->product }}@if ($order->itemTitle) · {{ $order->itemTitle }}@endif.</p>
                        @if ($d['gives'])<p class="text-secondary small">{{ $d['gives'] }}</p>@endif
                        <label class="form-label text-dark" for="approveNote">Note (optional, kept with the payment)</label>
                        <textarea class="form-control" id="approveNote" rows="2" maxlength="1000"></textarea>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-success" id="confirmApprove"><i class="bx bx-check me-1"></i>Approve</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($canReject)
        <div class="modal fade" id="rejectModal" tabindex="-1" aria-labelledby="rejectTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="rejectTitle"><i class="bx bx-x-circle text-danger me-2"></i>Reject this sale?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-2">The buyer is told why and nothing is given.</p>
                        <label class="form-label text-dark" for="rejectReason">Why (the buyer reads this) <span class="text-danger">*</span></label>
                        <textarea class="form-control" id="rejectReason" rows="3" maxlength="1000" placeholder="e.g. The amount on the receipt is ₱500, not ₱1,000. Please send the rest and upload both receipts."></textarea>
                        <div class="invalid-feedback">Say why, in words the buyer will read.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirmReject"><i class="bx bx-x me-1"></i>Reject</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($canIgnore)
        @include('sales._ignore_modal')
    @endif

    <div class="so-zoom" id="soZoom" role="dialog" aria-label="Payment screenshot"><img src="" alt="The buyer's payment screenshot"></div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });
    const id = @json($order->id);
    const busy = ($b, text) => $b.data('html', $b.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + text);
    const done = ($b) => $b.prop('disabled', false).html($b.data('html'));

    function decide(url, data, $b, $modal) {
        busy($b, 'Working…');
        $.post(url, Object.assign({ id: id }, data))
            .done(function (r) {
                bootstrap.Modal.getOrCreateInstance($modal[0]).hide();
                toastr.success(r.message, 'Done');
                setTimeout(() => location.reload(), 900);
            })
            .fail(function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'That did not go through.', 'Error!');
                done($b);
            });
    }

    $('#confirmApprove').on('click', function () {
        decide(@json(route('sales-orders.approve')), { note: $('#approveNote').val() }, $(this), $('#approveModal'));
    });
    $('#confirmReject').on('click', function () {
        const reason = $.trim($('#rejectReason').val());
        $('#rejectReason').toggleClass('is-invalid', reason.length < 3);
        if (reason.length < 3) { $('#rejectReason').trigger('focus'); return; }
        decide(@json(route('sales-orders.reject')), { reason: reason }, $(this), $('#rejectModal'));
    });

    $('#confirmIgnore').on('click', function () {
        decide(@json(route('sales-orders.ignore')), { note: $('#ignoreNote').val() }, $(this), $('#ignoreModal'));
    });
    $('#soUnignore').on('click', function () {
        const $b = $(this);
        busy($b, 'Bringing it back…');
        $.post(@json(route('sales-orders.unignore')), { id: id })
            .done(function (r) { toastr.success(r.message, 'Done'); setTimeout(() => location.reload(), 900); })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'That did not go through.', 'Error!'); done($b); });
    });

    const $zoom = $('#soZoom');
    $('#soProof').on('click', function () { $zoom.find('img').attr('src', this.src); $zoom.addClass('is-on'); });
    $zoom.on('click', () => $zoom.removeClass('is-on'));
    $(document).on('keydown', (e) => { if (e.key === 'Escape') { $zoom.removeClass('is-on'); } });
});
</script>
@endsection
