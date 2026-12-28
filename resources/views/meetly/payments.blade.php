@extends('layouts.master')

@php use App\Models\MeetlyPayment; use App\Services\Meetly\MeetlyTime; @endphp

@section('title') LemonJuice.io Payments @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Payments @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        @if ($paypalSandbox)
            <div class="alert alert-warning" role="alert">
                <i class="bx bx-test-tube me-1"></i>PayPal is in test mode: it takes fake money from PayPal's Sandbox only, and real buyers cannot pay with PayPal. Switch the test off in <a href="{{ route('settings-payments.index') }}" class="alert-link">Settings &rsaquo; Payments</a>.
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Payments</h4>
                        <p class="text-secondary small mb-0">Every Meetly checkout. Payments that need a person come first. Paid so far: <b class="text-dark">₱{{ number_format($paidTotal, 2) }}</b> (tests with PayPal's Sandbox left out). Times are Philippine time.</p>
                    </div>
                </div>

                <div class="chips mb-3">
                    @php $q = array_filter(['method' => $filters['method'], 'from' => $filters['from'], 'to' => $filters['to'], 'q' => $filters['search'], 'ref' => $filters['ref']]); @endphp
                    <a href="{{ route('meetly-payments.index', $q) }}" class="chip {{ $filters['status'] === '' ? 'is-on' : '' }}">All <span class="n">{{ array_sum($counts) }}</span></a>
                    @foreach (MeetlyPayment::STATUSES as $key => $label)
                        <a href="{{ route('meetly-payments.index', $q + ['status' => $key]) }}" class="chip {{ $filters['status'] === $key ? 'is-on' : '' }} {{ $key === 'review' && ($counts[$key] ?? 0) > 0 ? 'is-hot' : '' }}">{{ $label }} <span class="n">{{ $counts[$key] ?? 0 }}</span></a>
                    @endforeach
                </div>

                <form method="GET" action="{{ route('meetly-payments.index') }}" class="filters row g-2 mb-3">
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                    @if ($filters['ref'] !== '')<input type="hidden" name="ref" value="{{ $filters['ref'] }}">@endif
                    <div class="col-md-4 col-xl-3">
                        <label class="form-label" for="fQ">Search</label>
                        <input type="text" class="form-control" id="fQ" name="q" value="{{ $filters['search'] }}" placeholder="Name, email, reference, number, token">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="fMethod">Method</label>
                        <select class="form-select" id="fMethod" name="method">
                            <option value="">Any</option>
                            @foreach (MeetlyPayment::METHODS as $key => $label)
                                <option value="{{ $key }}" @selected($filters['method'] === $key)>{{ $label }}</option>
                            @endforeach
                            <option value="none" @selected($filters['method'] === 'none')>Not chosen yet</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="fFrom">Created from</label>
                        <input type="date" class="form-control" id="fFrom" name="from" value="{{ $filters['from'] }}">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="fTo">Created to</label>
                        <input type="date" class="form-control" id="fTo" name="to" value="{{ $filters['to'] }}">
                    </div>
                    <div class="col-6 col-md-2 col-xl-3 d-flex align-items-end gap-2">
                        <button type="submit" class="btn btn-primary flex-fill"><i class="bx bx-filter-alt me-1"></i>Filter</button>
                        <a href="{{ route('meetly-payments.index') }}" class="btn btn-outline-secondary"><i class="bx bx-x"></i></a>
                    </div>
                </form>

                @if ($filters['ref'] !== '')
                    <p class="text-dark small">Only client <span class="mono">{{ $filters['ref'] }}</span>. <a href="{{ route('meetly-payments.index') }}">Show everyone</a></p>
                @endif

                @if ($payments->isEmpty())
                    <div class="empty">No payments match.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr><th>Payment</th><th>Client</th><th class="text-end">Amount</th><th>Method</th><th>Reference</th><th>AI</th><th>Status</th><th>Meetly told</th><th>Created</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($payments as $p)
                                    <tr class="{{ $p->status === 'review' ? 'is-review' : '' }}">
                                        <td><a href="{{ route('meetly-payments.show', ['id' => $p->id]) }}" class="fw-semibold text-dark">{{ $p->title }}</a>@if ($p->isTest) <span class="badge bg-warning text-dark" title="PayPal's Sandbox: fake money">Test</span>@endif<div class="sub mono">{{ \Illuminate\Support\Str::limit($p->token, 12, '…') }}</div></td>
                                        <td class="text-dark">{{ $p->name ?: $p->ref }}<div class="sub">{{ $p->email }}</div></td>
                                        <td class="text-end text-dark">₱{{ number_format((float) $p->amount, 2) }}</td>
                                        <td class="text-dark">{{ $p->methodLabel() ?? '—' }}</td>
                                        <td class="text-dark mono">{{ $p->reference ?: '—' }}@if ($p->senderNumber)<div class="sub">{{ $p->senderNumber }}</div>@endif</td>
                                        <td>
                                            @if ($p->aiStatus === 'pass')<span class="badge bg-success">passed</span>
                                            @elseif ($p->aiStatus === 'fail')<span class="badge bg-danger">failed</span>
                                            @elseif ($p->aiStatus === 'unsure')<span class="badge bg-warning text-dark">unsure</span>
                                            @elseif ($p->aiStatus === 'paypal_hold')<span class="badge bg-info text-white">PayPal holding</span>
                                            @elseif ($p->aiStatus)<span class="badge bg-light text-dark">{{ $p->aiStatus }}</span>
                                            @else <span class="text-secondary">—</span>
                                            @endif
                                        </td>
                                        <td><span class="badge {{ $p->statusBadge() }}">{{ $p->statusLabel() }}</span></td>
                                        <td>
                                            @if ($p->callbackStatus === 'delivered')<span class="badge bg-success">delivered</span>
                                            @elseif ($p->callbackStatus === 'pending')<span class="badge bg-warning text-dark">retrying</span>
                                            @elseif ($p->callbackStatus === 'failed')<span class="badge bg-danger">failed</span>
                                            @else <span class="text-secondary">—</span>
                                            @endif
                                        </td>
                                        <td class="text-secondary">{{ MeetlyTime::show($p->created_at) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $payments->links() }}</div>
                @endif
            </div>
        </div>
    </div>
@endsection
