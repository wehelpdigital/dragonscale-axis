{{-- Sales & Orders' header: the two tabs (the filters kept), the exports and Read again. $tab: orders | report; $query: the filters as a query. --}}
@php
    $back = request()->fullUrl();
@endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills so-tabs">
        <li class="nav-item"><a class="nav-link {{ $tab === 'orders' ? 'active' : '' }}" href="{{ route('sales-orders.index', $query) }}" @if ($tab === 'orders') aria-current="page" @endif><i class="bx bx-list-ul me-1"></i>Orders</a></li>
        <li class="nav-item"><a class="nav-link {{ $tab === 'report' ? 'active' : '' }}" href="{{ route('sales-orders.report', $query) }}" @if ($tab === 'report') aria-current="page" @endif><i class="bx bx-bar-chart-alt-2 me-1"></i>Report</a></li>
        @if (\Illuminate\Support\Facades\Route::has('sales-flows'))
            <li class="nav-item"><a class="nav-link" href="{{ route('sales-flows') }}"><i class="bx bx-envelope me-1"></i>Email flows</a></li>
        @endif
    </ul>
    <div class="d-flex flex-wrap gap-2">
        <div class="btn-group">
            <button type="button" class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-download me-1"></i>Export</button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><a class="dropdown-item" href="{{ route('sales-orders.export', $query + ['type' => 'rows']) }}"><i class="bx bx-spreadsheet me-1"></i>Every sale shown (CSV)</a></li>
                <li><a class="dropdown-item" href="{{ route('sales-orders.export', $query + ['type' => 'summary']) }}"><i class="bx bx-table me-1"></i>Paid sales by period and company (CSV)</a></li>
            </ul>
        </div>
        <form method="POST" action="{{ route('sales-orders.sync') }}" class="m-0" id="soSync">
            @csrf
            <input type="hidden" name="back" value="{{ $back }}">
            <button type="submit" class="btn btn-light" title="Read every business's sales again now"><i class="bx bx-refresh me-1"></i>Read again</button>
        </form>
    </div>
</div>
