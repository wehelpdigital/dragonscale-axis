@extends('layouts.master')

@php
    $t = $report['totals'];
    $peso = fn ($amount) => '₱' . number_format((float) $amount, 2);
    $maxRow = max(1, collect($report['rows'])->max('amount') ?: 1);
@endphp

@section('title') LemonJuice.io Sales report @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
<style>
    #ml .bar { height: .45rem; border-radius: 999px; background: var(--bs-primary); min-width: 2px; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Sales report @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="card">
            <div class="card-body">
                <form method="GET" action="{{ route('meetly-reports.sales') }}" class="filters row g-2 align-items-end">
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fFrom">From</label>
                        <input type="date" class="form-control" id="fFrom" name="from" value="{{ $report['from'] }}">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fTo">To</label>
                        <input type="date" class="form-control" id="fTo" name="to" value="{{ $report['to'] }}">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="fGroup">Group by</label>
                        <select class="form-select" id="fGroup" name="group">
                            <option value="day" @selected($report['group'] === 'day')>Day</option>
                            <option value="month" @selected($report['group'] === 'month')>Month</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="bx bx-filter-alt me-1"></i>Show</button>
                    </div>
                    <div class="col-12 col-md-auto ms-md-auto">
                        <a href="{{ route('meetly-reports.sales-export', ['from' => $report['from'], 'to' => $report['to']]) }}" class="btn btn-outline-secondary w-100"><i class="bx bx-download me-1"></i>Download CSV</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-wallet"></i><div><b>{{ $peso($t['paidAmount']) }}</b><span>{{ number_format($t['paidCount']) }} paid {{ $t['paidCount'] === 1 ? 'order' : 'orders' }}</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-receipt"></i><div><b>{{ $peso($t['averageOrder']) }}</b><span>Average order</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-x-circle"></i><div><b>{{ number_format($t['rejectedCount']) }}</b><span>Rejected ({{ $peso($t['rejectedAmount']) }})</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-undo"></i><div><b>{{ number_format($t['refundedCount']) }}</b><span>Refunded ({{ $peso($t['refundedAmount']) }})</span></div></div></div>
        </div>

        <div class="row g-3">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">By {{ $report['group'] }}</div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light"><tr><th>{{ $report['group'] === 'month' ? 'Month' : 'Day' }}</th><th class="text-end">Orders</th><th class="text-end">Sales</th><th class="text-end">Plans</th><th class="text-end">Webinar &amp; storage</th><th class="text-end">GCash</th><th class="text-end">Bank</th><th class="text-end">PayPal</th><th style="width: 18%"></th></tr></thead>
                                <tbody>
                                    @foreach ($report['rows'] as $row)
                                        <tr class="{{ $row['count'] === 0 ? 'text-secondary' : '' }}">
                                            <td class="text-dark">{{ $row['label'] }}</td>
                                            <td class="text-end">{{ $row['count'] }}</td>
                                            <td class="text-end text-dark fw-semibold">{{ $peso($row['amount']) }}</td>
                                            <td class="text-end">{{ $peso($row['plans']) }}</td>
                                            <td class="text-end">{{ $peso($row['extras']) }}</td>
                                            <td class="text-end">{{ $peso($row['gcash']) }}</td>
                                            <td class="text-end">{{ $peso($row['bank']) }}</td>
                                            <td class="text-end">{{ $peso($row['paypal']) }}</td>
                                            <td>@if ($row['amount'] > 0)<div class="bar" style="width: {{ round(100 * $row['amount'] / $maxRow) }}%"></div>@endif</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">By item</div>
                        @forelse ($report['byItem'] as $item)
                            <div class="d-flex justify-content-between mb-2"><span class="text-dark">{{ $item['label'] }} <span class="sub">× {{ $item['count'] }}</span></span><b class="text-dark">{{ $peso($item['amount']) }}</b></div>
                        @empty
                            <p class="text-secondary mb-0">No sales in this range.</p>
                        @endforelse
                    </div>
                </div>
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">By method</div>
                        @forelse ($report['byMethod'] as $method)
                            <div class="d-flex justify-content-between mb-2"><span class="text-dark">{{ $method['label'] }} <span class="sub">× {{ $method['count'] }}</span></span><b class="text-dark">{{ $peso($method['amount']) }}</b></div>
                        @empty
                            <p class="text-secondary mb-0">No sales in this range.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="sec-title">Every sale ({{ count($report['lines']) }})</div>
                @if (empty($report['lines']))
                    <div class="empty">No sales between {{ $report['from'] }} and {{ $report['to'] }}.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th>Paid</th><th>Item</th><th>Client</th><th>Method</th><th>Reference</th><th class="text-end">Amount</th></tr></thead>
                            <tbody>
                                @foreach (array_slice($report['lines'], 0, 200) as $line)
                                    <tr>
                                        <td class="text-secondary">{{ $line['date'] }}</td>
                                        <td class="text-dark">{{ $line['title'] }}@if ($line['status'] !== 'paid') <span class="badge bg-secondary">{{ ucfirst($line['status']) }}</span>@endif</td>
                                        <td>@if ($line['ref'])<a href="{{ route('meetly-clients.show', ['ref' => $line['ref']]) }}" class="text-dark">{{ $line['name'] ?: $line['ref'] }}</a>@else{{ $line['name'] }}@endif<div class="sub">{{ $line['email'] }}</div></td>
                                        <td class="text-dark">{{ $line['method'] ?: '—' }}</td>
                                        <td class="mono">{{ $line['reference'] ?: '—' }}</td>
                                        <td class="text-end text-dark">{{ \App\Models\MeetlyPayment::money($line['amount'], $line['currency']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if (count($report['lines']) > 200)
                        <p class="sub mt-2 mb-0">Showing the newest 200. The CSV has all {{ count($report['lines']) }}.</p>
                    @endif
                @endif
            </div>
        </div>
    </div>
@endsection
