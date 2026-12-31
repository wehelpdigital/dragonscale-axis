@extends('layouts.master')

@php
    use App\Models\SalesOrder;
    use App\Services\Sales\SalesLedger;
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $failed = array_filter($states, fn ($s) => ! empty($s['error']));
    $lastRead = collect($states)->pluck('lastTriedAt')->filter()->min();
    $statusQuery = fn (?string $status, bool $ignored = false) => array_filter(array_replace($query, ['status' => $status ? [$status] : null, 'page' => null, 'ignored' => $ignored ? 1 : null, 'refunds' => null]), fn ($v) => $v !== null && $v !== []);
    $refundsQuery = array_filter(array_replace($query, ['status' => null, 'page' => null, 'ignored' => null, 'refunds' => 1]), fn ($v) => $v !== null && $v !== []);
    $back = request()->fullUrl();
    $canIgnore = SalesLedger::canIgnore();
    $listed = array_filter($statuses, fn ($s) => empty($s['ignored']));
@endphp

@section('title') Sales &amp; Orders @endsection

@section('css')
@include('sales._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Sales &amp; Orders @endslot
        @slot('title') Orders @endslot
    @endcomponent

    <div id="so">
        @include('sales._flash')

        @if ($failed)
            <div class="alert alert-warning" role="alert">
                <i class="bx bx-error me-1"></i><span class="text-dark">Could not be read just now, so its newest sales may be missing:
                    {{ collect($failed)->map(fn ($s) => $s['label'].' ('.\Illuminate\Support\Str::limit($s['error'], 140).')')->implode('; ') }}.</span>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                @include('sales._head', ['tab' => 'orders'])
                <p class="text-secondary small mb-3">
                    Every sale of every business, from where it was made: LemonJuice.io's plans, hours and storage, anee.io's credits, TouristGuide.ph's Gold Points, Salpakan Generals on the web and in the app stores, and the e-commerce stores.
                    A sale paid by GCash or bank transfer waits for a person when the AI does not approve it: open it to see the screenshot and approve or reject it here, which gives the buyer what they paid for in that business.
                    Times are Philippine time. @if ($lastRead) Read {{ \Carbon\Carbon::parse($lastRead)->diffForHumans() }}. @endif
                </p>

                <div class="row g-2 mb-3">
                    <div class="col-6 col-lg">
                        <div class="stat"><i class="bx bx-wallet"></i><div><b>{{ $peso($kpis['sales']) }}</b><span>Paid sales{{ $f['tests'] ? ' (with tests)' : '' }}</span></div></div>
                    </div>
                    <div class="col-6 col-lg">
                        <div class="stat"><i class="bx bx-receipt"></i><div><b>{{ number_format($kpis['orders']) }}</b><span>Paid orders · average {{ $peso($kpis['average']) }}</span></div></div>
                    </div>
                    <div class="col-6 col-lg">
                        <a href="{{ route('sales-orders.index', $statusQuery(SalesOrder::REVIEW)) }}" class="stat {{ $kpis['review'] ? 'is-hot' : '' }}"><i class="bx bx-user-check"></i><div><b>{{ number_format($kpis['review']) }}</b><span>Need a person · {{ $peso($kpis['reviewPhp']) }}</span></div></a>
                    </div>
                    <div class="col-6 col-lg">
                        <a href="{{ route('sales-orders.index', $statusQuery(SalesOrder::PENDING)) }}" class="stat"><i class="bx bx-time-five"></i><div><b>{{ number_format($kpis['pending']) }}</b><span>Waiting for payment</span></div></a>
                    </div>
                    <div class="col-6 col-lg">
                        <a href="{{ route('sales-orders.index', $refundsQuery) }}" class="stat" title="Refunded in full or in part"><i class="bx bx-undo"></i><div><b>{{ number_format($kpis['refunded']) }}</b><span>Refunded · {{ $peso($kpis['refundedPhp']) }}{{ $kpis['partlyRefunded'] ? ' · '.number_format($kpis['partlyRefunded']).' in part' : '' }}</span></div></a>
                    </div>
                </div>
                @if ($kpis['noPhp'])
                    <p class="sub mt-n2 mb-3"><i class="bx bx-info-circle me-1"></i>{{ $kpis['noPhp'] }} paid {{ $kpis['noPhp'] === 1 ? 'sale is' : 'sales are' }} in another currency with no peso value yet: counted, not added to the total.</p>
                @endif
                @if ($kpis['partlyRefunded'])
                    <p class="sub mt-n2 mb-3"><i class="bx bx-undo me-1"></i>Paid sales count what was kept: the {{ $peso($kpis['partlyRefundedPhp']) }} sent back of {{ $kpis['partlyRefunded'] === 1 ? 'the sale' : 'the '.number_format($kpis['partlyRefunded']).' sales' }} refunded in part is taken off.</p>
                @endif
                @if (! empty($f['refunds']))
                    <p class="sub mt-n2 mb-3"><i class="bx bx-undo me-1"></i>Only the sales refunded, in full or in part. <a href="{{ route('sales-orders.index', array_filter(array_replace($query, ['refunds' => null, 'page' => null]), fn ($v) => $v !== null && $v !== [])) }}">Show every sale</a>.</p>
                @endif

                <div class="chips mb-3">
                    <a href="{{ route('sales-orders.index', $statusQuery(null)) }}" class="chip {{ ! $f['ignored'] && $f['status'] === [] ? 'is-on' : '' }}">All <span class="n">{{ number_format(array_sum(array_column($listed, 'n'))) }}</span></a>
                    @foreach ($statuses as $s)
                        @php
                            $isIgnoredTab = ! empty($s['ignored']);
                            $on = $isIgnoredTab ? $f['ignored'] : (! $f['ignored'] && $f['status'] === [$s['key']]);
                        @endphp
                        <a href="{{ route('sales-orders.index', $isIgnoredTab ? $statusQuery(null, true) : $statusQuery($s['key'])) }}" class="chip {{ $on ? 'is-on' : '' }} {{ $s['key'] === SalesOrder::REVIEW && $s['n'] > 0 ? 'is-hot' : '' }} {{ $isIgnoredTab ? 'is-aside' : '' }}">
                            <i class="bx {{ $s['icon'] }}" aria-hidden="true"></i>{{ $s['label'] }} <span class="n">{{ number_format($s['n']) }}</span>
                        </a>
                    @endforeach
                </div>
                @if (! empty($waitingElsewhere))
                    <p class="alert alert-warning text-dark py-2 mb-3" id="soWaitingElsewhere"><i class="bx bx-error me-1"></i>{{ $waitingElsewhere }} more {{ $waitingElsewhere === 1 ? 'sale needs' : 'sales need' }} a person but {{ $waitingElsewhere === 1 ? 'is' : 'are' }} not in this view (an older date or another filter). The sidebar's number counts {{ $waitingElsewhere === 1 ? 'it' : 'them' }} too.
                        <a href="{{ route('sales-orders.index', ['status' => [SalesOrder::REVIEW], 'range' => 'all']) }}" class="fw-semibold">Show every sale that needs a person</a>.</p>
                @endif
                @if ($f['ignored'])
                    <p class="sub mt-n2 mb-3"><i class="bx bx-hide me-1"></i>Ignored sales: left out of every other tab, the tiles, the report, the sidebar's number and the sales flows. Nothing changed in their business. One comes back by itself when it is paid, or when a new receipt comes in and needs a person.</p>
                @endif

                @include('sales._filters', ['action' => route('sales-orders.index'), 'withSort' => true])

                @if ($orders->isEmpty())
                    <div class="empty">
                        <i class="bx bx-receipt text-secondary"></i>
                        <p class="text-dark mb-1">No sales match.</p>
                        <small class="text-secondary">Try a longer time range or fewer filters.</small>
                    </div>
                @else
                    @if ($canIgnore)
                        <div class="so-bulk d-none" id="soBulk" role="region" aria-label="The ticked sales">
                            <span class="text-dark"><b id="soBulkN">0</b> ticked</span>
                            @if ($f['ignored'])
                                <button type="button" class="btn btn-sm btn-primary" id="soBulkBack"><i class="bx bx-show me-1"></i>Bring back</button>
                            @else
                                <button type="button" class="btn btn-sm btn-dark" id="soBulkIgnore"><i class="bx bx-hide me-1"></i>Ignore</button>
                            @endif
                            <button type="button" class="btn btn-sm btn-light" id="soBulkClear">Untick all</button>
                        </div>
                    @endif
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-2">
                            <thead class="table-light">
                                <tr>
                                    @if ($canIgnore)
                                        <th class="so-tick"><input type="checkbox" class="form-check-input" id="soTickAll" aria-label="Tick every sale on this page"></th>
                                    @endif
                                    <th>Order</th>
                                    <th>Company &amp; product</th>
                                    <th>Buyer</th>
                                    <th class="text-end">Amount</th>
                                    <th>Paid with</th>
                                    <th>Status</th>
                                    <th class="text-end"><span class="visually-hidden">Open</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($orders as $o)
                                    @php $open = route('sales-orders.show', ['id' => $o->id, 'back' => $back]); @endphp
                                    <tr class="{{ $o->status === SalesOrder::REVIEW && ! $o->isIgnored() ? 'is-review' : '' }}" data-id="{{ $o->id }}">
                                        @if ($canIgnore)
                                            <td class="so-tick">
                                                @if ($o->isIgnored() || $o->canIgnore())
                                                    <input type="checkbox" class="form-check-input so-tick-one" value="{{ $o->id }}" aria-label="Tick {{ $o->orderNo ?: 'sale '.$o->sourceId }}">
                                                @endif
                                            </td>
                                        @endif
                                        <td>
                                            <a href="{{ $open }}" class="mono text-dark fw-semibold">{{ $o->orderNo ?: '#'.$o->sourceId }}</a>
                                            <div class="sub">{{ $o->orderedAt?->format('M j, Y g:i A') ?? '—' }}</div>
                                        </td>
                                        <td>
                                            <span class="biz"><span class="dot" style="background: {{ SalesLedger::color($o->businessKey) }}"></span>{{ $o->company }}</span>
                                            <div class="text-dark small">{{ $o->product }}@if ($o->itemTitle) · {{ \Illuminate\Support\Str::limit($o->itemTitle, 60) }}@endif</div>
                                        </td>
                                        <td>
                                            <div class="text-dark">{{ $o->buyerName ?: '—' }}</div>
                                            @if ($o->buyerEmail)<div class="sub text-break">{{ $o->buyerEmail }}</div>@endif
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <b class="text-dark">{{ $o->money() }}</b>
                                            @if (strtoupper((string) $o->currency) !== 'PHP' && $o->amountPhp !== null)<div class="sub">{{ $peso($o->amountPhp) }}</div>@endif
                                            @if ($o->isPartlyRefunded())<div class="sub" title="{{ $o->keptMoney() }} kept"><i class="bx bx-undo" aria-hidden="true"></i> {{ $o->refundedMoney() }} refunded</div>@endif
                                            @if ($o->isTest)<div><span class="badge bg-warning text-dark">Test</span></div>@endif
                                        </td>
                                        <td>
                                            <div class="text-dark small">{{ $o->methodLabel() }}</div>
                                            @if ($o->payAccountLabel)<div class="sub">{{ $o->payAccountLabel }}</div>@endif
                                        </td>
                                        <td>
                                            <span class="badge {{ $o->statusBadge() }}"><i class="bx {{ $o->statusIcon() }} me-1" aria-hidden="true"></i>{{ $o->statusLabel() }}</span>
                                            @if ($o->paidAt && $o->status === SalesOrder::PAID)<div class="sub">{{ $o->paidAt->format('M j, g:i A') }}</div>@endif
                                            @if ($o->isIgnored())<div class="sub"><i class="bx bx-hide" aria-hidden="true"></i> Ignored {{ $o->ignoredAt->format('M j') }}{{ $o->ignoreNote ? ': '.\Illuminate\Support\Str::limit($o->ignoreNote, 60) : '' }}</div>@endif
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <a href="{{ $open }}" class="btn btn-sm {{ $o->status === SalesOrder::REVIEW && ! $o->isIgnored() ? 'btn-primary' : 'btn-light' }}">{{ $o->status === SalesOrder::REVIEW && ! $o->isIgnored() ? 'Check' : 'Open' }}</a>
                                            @if ($canIgnore && $o->isIgnored())
                                                <button type="button" class="btn btn-sm btn-light so-back" data-id="{{ $o->id }}" title="Bring it back to the list"><i class="bx bx-show"></i><span class="visually-hidden">Bring back</span></button>
                                            @elseif ($canIgnore && $o->canIgnore())
                                                <button type="button" class="btn btn-sm btn-light so-ignore" data-id="{{ $o->id }}" title="Ignore this sale"><i class="bx bx-hide"></i><span class="visually-hidden">Ignore</span></button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="sub">{{ number_format($orders->firstItem()) }}–{{ number_format($orders->lastItem()) }} of {{ number_format($orders->total()) }}</span>
                        {{ $orders->onEachSide(1)->links('pagination::bootstrap-5') }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    @if ($canIgnore)
        @include('sales._ignore_modal')
    @endif
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });
    $('#fRange').on('change', function () { $('.js-custom').toggleClass('d-none', this.value !== 'custom'); });
    $('#soSync').on('submit', function () { $(this).find('button').prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Reading…'); });

    // Ignore / bring back: one (the row's button) or the ticked ones
    const ticked = () => $('.so-tick-one:checked').map(function () { return parseInt(this.value, 10); }).get();
    const showBulk = () => {
        const n = ticked().length;
        $('#soBulkN').text(n);
        $('#soBulk').toggleClass('d-none', n === 0);
        $('#soTickAll').prop('checked', n > 0 && n === $('.so-tick-one').length);
    };
    $(document).on('change', '.so-tick-one', showBulk);
    $('#soTickAll').on('change', function () { $('.so-tick-one').prop('checked', this.checked); showBulk(); });
    $('#soBulkClear').on('click', function () { $('.so-tick-one').prop('checked', false); showBulk(); });

    let toIgnore = [];
    const askIgnore = (ids) => {
        toIgnore = ids;
        $('#ignoreCount').text(ids.length === 1 ? 'this sale' : ids.length + ' sales');
        $('#ignoreNote').val('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('ignoreModal')).show();
    };
    $(document).on('click', '.so-ignore', function () { askIgnore([parseInt($(this).data('id'), 10)]); });
    $('#soBulkIgnore').on('click', function () { const ids = ticked(); if (ids.length) { askIgnore(ids); } });

    const act = (url, data, $b) => {
        const html = $b.html();
        $b.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        return $.post(url, data)
            .done(function (r) { toastr.success(r.message, 'Done'); setTimeout(() => location.reload(), 800); })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'That did not go through.', 'Error!'); $b.prop('disabled', false).html(html); });
    };
    $('#confirmIgnore').on('click', function () {
        if (!toIgnore.length) { return; }
        act(@json(route('sales-orders.ignore')), { ids: toIgnore, note: $('#ignoreNote').val() }, $(this))
            .done(() => bootstrap.Modal.getOrCreateInstance(document.getElementById('ignoreModal')).hide());
    });
    $(document).on('click', '.so-back', function () { act(@json(route('sales-orders.unignore')), { ids: [parseInt($(this).data('id'), 10)] }, $(this)); });
    $('#soBulkBack').on('click', function () { const ids = ticked(); if (ids.length) { act(@json(route('sales-orders.unignore')), { ids: ids }, $(this)); } });
});
</script>
@endsection
