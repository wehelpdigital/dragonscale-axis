@extends('layouts.master')

@php
    use App\Http\Controllers\Meetly\MeetlySubscriptionsController;
    use App\Services\Meetly\MeetlyTime;
@endphp

@section('title') LemonJuice.io Subscriptions @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Subscriptions @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="row g-3 mb-3">
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-refresh"></i><div><b>{{ number_format($counts['active']) }}</b><span>Running paid plans</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat {{ $counts['expiring'] > 0 ? 'is-hot' : '' }}"><i class="bx bx-time-five"></i><div><b>{{ number_format($counts['expiring']) }}</b><span>Ending in 7 days</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-user-x"></i><div><b>{{ number_format($counts['lapsed']) }}</b><span>Lapsed (90 days)</span></div></div></div>
            <div class="col-6 col-xl-3"><div class="stat"><i class="bx bx-wallet"></i><div><b>₱{{ number_format($monthly) }}</b><span>A month of running plans (list prices)</span></div></div></div>
        </div>

        <div class="card">
            <div class="card-body">
                <h4 class="card-title mb-1 text-dark">Subscriptions</h4>
                <p class="text-secondary small mb-3">Paid plans as Meetly last described each client.
                    @if ($running)
                        Running now: {{ collect($running)->map(fn ($n, $key) => ($plans[$key]['name'] ?? ucfirst($key)) . ' ' . $n)->implode(' · ') }}.
                    @endif
                </p>

                <div class="chips mb-3">
                    @foreach (MeetlySubscriptionsController::VIEWS as $key => $label)
                        <a href="{{ route('meetly-subscriptions.index', array_filter(['view' => $key, 'plan' => $filters['plan'], 'q' => $filters['search']])) }}" class="chip {{ $filters['view'] === $key ? 'is-on' : '' }} {{ $key === 'expiring' && $counts[$key] > 0 ? 'is-hot' : '' }}">{{ $label }} <span class="n">{{ $counts[$key] }}</span></a>
                    @endforeach
                </div>

                <form method="GET" action="{{ route('meetly-subscriptions.index') }}" class="filters row g-2 mb-3">
                    <input type="hidden" name="view" value="{{ $filters['view'] }}">
                    <div class="col-md-5 col-xl-4">
                        <label class="form-label" for="fQ">Search</label>
                        <input type="text" class="form-control" id="fQ" name="q" value="{{ $filters['search'] }}" placeholder="Name, email or ref">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fPlan">Plan</label>
                        <select class="form-select" id="fPlan" name="plan">
                            <option value="">Any paid plan</option>
                            @foreach ($plans as $key => $plan)
                                @continue($key === 'free')
                                <option value="{{ $key }}" @selected($filters['plan'] === $key)>{{ $plan['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bx bx-filter-alt me-1"></i>Filter</button>
                    </div>
                </form>

                @if ($clients->isEmpty())
                    <div class="empty">No subscriptions here.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th>Client</th><th>Plan</th><th>{{ $filters['view'] === 'lapsed' ? 'Ended' : 'Ends' }}</th><th>Last payment</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($clients as $c)
                                    @php $last = $lastPaid[$c->ref] ?? null; @endphp
                                    <tr>
                                        <td><a href="{{ route('meetly-clients.show', ['ref' => $c->ref]) }}" class="text-dark fw-semibold">{{ $c->name ?: $c->ref }}</a><div class="sub">{{ $c->email ?: '—' }} · <span class="mono">{{ $c->ref }}</span></div></td>
                                        <td class="text-dark">{{ $plans[$c->plan]['name'] ?? ucfirst((string) $c->plan) }}</td>
                                        <td class="text-dark">{{ $c->planEndsAt ? MeetlyTime::show($c->planEndsAt, '', 'M j, Y') : 'No end date' }}
                                            @if ($c->planEndsAt)<div class="sub">{{ MeetlyTime::parse($c->planEndsAt)->diffForHumans() }}</div>@endif</td>
                                        <td>@if ($last)<a href="{{ route('meetly-payments.show', ['id' => $last->id]) }}" class="text-dark">₱{{ number_format((float) $last->amount, 2) }}</a><div class="sub">{{ $last->title }} · {{ MeetlyTime::show($last->paidAt, '', 'M j, Y') }}</div>@else<span class="text-secondary">None here (comped or set by an admin)</span>@endif</td>
                                        <td><span class="badge {{ \App\Models\MeetlyClient::STATUS_BADGES[$c->status] ?? 'bg-secondary' }}">{{ \App\Models\MeetlyClient::STATUSES[$c->status] ?? $c->status }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $clients->links() }}</div>
                @endif
            </div>
        </div>
    </div>
@endsection
