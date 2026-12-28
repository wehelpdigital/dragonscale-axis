@extends('layouts.master')

@php
    use App\Models\SalesOrder;
    use App\Services\Sales\SalesLedger;
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $failed = array_filter($states, fn ($s) => ! empty($s['error']));
    $lastRead = collect($states)->pluck('lastTriedAt')->filter()->min();
    $statusQuery = fn (?string $status) => array_filter(array_replace($query, ['status' => $status ? [$status] : null, 'page' => null]), fn ($v) => $v !== null && $v !== []);
    $back = request()->fullUrl();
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
                        <a href="{{ route('sales-orders.index', $statusQuery(SalesOrder::REFUNDED)) }}" class="stat"><i class="bx bx-undo"></i><div><b>{{ number_format($kpis['refunded']) }}</b><span>Refunded · {{ $peso($kpis['refundedPhp']) }}</span></div></a>
                    </div>
                </div>
                @if ($kpis['noPhp'])
                    <p class="sub mt-n2 mb-3"><i class="bx bx-info-circle me-1"></i>{{ $kpis['noPhp'] }} paid {{ $kpis['noPhp'] === 1 ? 'sale is' : 'sales are' }} in another currency with no peso value yet: counted, not added to the total.</p>
                @endif

                <div class="chips mb-3">
                    <a href="{{ route('sales-orders.index', $statusQuery(null)) }}" class="chip {{ $f['status'] === [] ? 'is-on' : '' }}">All <span class="n">{{ number_format(array_sum(array_column($statuses, 'n'))) }}</span></a>
                    @foreach ($statuses as $s)
                        @php $on = $f['status'] === [$s['key']]; @endphp
                        <a href="{{ route('sales-orders.index', $statusQuery($s['key'])) }}" class="chip {{ $on ? 'is-on' : '' }} {{ $s['key'] === SalesOrder::REVIEW && $s['n'] > 0 ? 'is-hot' : '' }}">
                            <i class="bx {{ $s['icon'] }}" aria-hidden="true"></i>{{ $s['label'] }} <span class="n">{{ number_format($s['n']) }}</span>
                        </a>
                    @endforeach
                </div>

                @include('sales._filters', ['action' => route('sales-orders.index'), 'withSort' => true])

                @if ($orders->isEmpty())
                    <div class="empty">
                        <i class="bx bx-receipt text-secondary"></i>
                        <p class="text-dark mb-1">No sales match.</p>
                        <small class="text-secondary">Try a longer time range or fewer filters.</small>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-2">
                            <thead class="table-light">
                                <tr>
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
                                    <tr class="{{ $o->status === SalesOrder::REVIEW ? 'is-review' : '' }}">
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
                                            @if ($o->isTest)<div><span class="badge bg-warning text-dark">Test</span></div>@endif
                                        </td>
                                        <td>
                                            <div class="text-dark small">{{ $o->methodLabel() }}</div>
                                            @if ($o->payAccountLabel)<div class="sub">{{ $o->payAccountLabel }}</div>@endif
                                        </td>
                                        <td>
                                            <span class="badge {{ $o->statusBadge() }}"><i class="bx {{ $o->statusIcon() }} me-1" aria-hidden="true"></i>{{ $o->statusLabel() }}</span>
                                            @if ($o->paidAt && $o->status === SalesOrder::PAID)<div class="sub">{{ $o->paidAt->format('M j, g:i A') }}</div>@endif
                                        </td>
                                        <td class="text-end">
                                            <a href="{{ $open }}" class="btn btn-sm {{ $o->status === SalesOrder::REVIEW ? 'btn-primary' : 'btn-light' }}">{{ $o->status === SalesOrder::REVIEW ? 'Check' : 'Open' }}</a>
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
@endsection

@section('script')
<script>
$(function () {
    $('#fRange').on('change', function () { $('.js-custom').toggleClass('d-none', this.value !== 'custom'); });
    $('#soSync').on('submit', function () { $(this).find('button').prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Reading…'); });
});
</script>
@endsection
