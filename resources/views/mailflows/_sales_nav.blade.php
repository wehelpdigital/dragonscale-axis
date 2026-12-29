{{--
    Sales & Orders > Email flows: the module's tabs, then one pill per company (its flows switched on),
    and what to keep in mind for this company. $a (the audience), $companies (MailFlowsController::salesCompanies).
--}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills">
        <li class="nav-item"><a class="nav-link" href="{{ route('sales-orders.index') }}"><i class="bx bx-list-ul me-1"></i>Orders</a></li>
        <li class="nav-item"><a class="nav-link" href="{{ route('sales-orders.report') }}"><i class="bx bx-bar-chart-alt-2 me-1"></i>Report</a></li>
        <li class="nav-item"><a class="nav-link active" href="{{ route('sales-flows') }}" aria-current="page"><i class="bx bx-envelope me-1"></i>Email flows</a></li>
    </ul>
</div>
<div class="card">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center gap-2" role="navigation" aria-label="Companies">
            <span class="text-secondary small me-1">Company:</span>
            @foreach ($companies as $c)
                <a href="{{ $c['url'] }}" class="btn btn-sm {{ $c['key'] === $a['key'] ? 'btn-dark' : 'btn-light' }}" @if ($c['key'] === $a['key']) aria-current="page" @endif>
                    <span class="d-inline-block rounded-circle me-1 align-middle" style="width:.6rem;height:.6rem;background: {{ $c['color'] }}" aria-hidden="true"></span>{{ $c['name'] }}
                    @if ($c['on'])<span class="badge bg-success ms-1" title="Flows switched on">{{ $c['on'] }} on</span>@endif
                </a>
            @endforeach
        </div>
        @php $note = collect($companies)->firstWhere('key', $a['key'])['note'] ?? ''; @endphp
        @if ($note !== '')
            <p class="text-dark small mb-0 mt-2"><i class="bx bx-info-circle text-primary me-1"></i>{{ $note }}</p>
        @endif
    </div>
</div>
