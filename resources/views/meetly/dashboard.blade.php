@extends('layouts.master')

@section('title') Meetly Dashboard @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meetly @endslot
        @slot('title') Dashboard @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        @unless ($linked)
            <div class="alert alert-warning"><i class="bx bx-link me-1"></i><span class="text-dark">Meetly is not linked yet (MEETLY_APP_URL / MEETLY_API_TOKEN), so events cannot be sent and its API answers 503. See <a href="{{ route('meetly-settings.index') }}">Settings &rsaquo; Connection</a>.</span></div>
        @endunless

        <div class="row g-3 mb-3">
            <div class="col-6 col-md-4 col-xl-2"><div class="stat"><i class="bx bx-badge-check"></i><div><b>{{ number_format($payingTotal) }}</b><span>Paying clients</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-2"><div class="stat"><i class="bx bx-trending-up"></i><div><b>₱{{ number_format($mrr, 2) }}</b><span>MRR estimate</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-2"><div class="stat"><i class="bx bx-wallet"></i><div><b>₱{{ number_format($revenueMonth, 2) }}</b><span>Revenue this month ({{ $paidMonth }} paid · {{ number_format($creditsMonth) }} credits)</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-2">
                <a href="{{ route('meetly-payments.index', ['status' => 'review']) }}" class="d-block h-100">
                    <div class="stat {{ $reviews > 0 ? 'is-hot' : '' }}"><i class="bx bx-receipt"></i><div><b>{{ number_format($reviews) }} @if ($reviews > 0)<span class="badge bg-danger align-middle">review</span>@endif</b><span>Awaiting review</span></div></div>
                </a>
            </div>
            <div class="col-6 col-md-4 col-xl-2"><div class="stat"><i class="bx bx-user-plus"></i><div><b>{{ number_format($signups7) }}</b><span>New sign-ups · 7 days ({{ $signupsMonth }} this month)</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-2"><div class="stat"><i class="bx bx-group"></i><div><b>{{ number_format($clients) }}</b><span>Clients ({{ $suspended }} suspended)</span></div></div></div>
        </div>

        <div class="row g-3">
            <div class="col-xl-5">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">Paying clients by plan</h4>
                        <p class="text-secondary small mb-3">Clients on a paid plan that has not ended and is not suspended. MRR = clients × the plan's monthly list price (yearly payers counted at the monthly price).</p>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light"><tr><th>Plan</th><th class="text-end">Clients</th><th class="text-end">Monthly price</th><th class="text-end">MRR</th></tr></thead>
                                <tbody>
                                    @foreach ($paying as $key => $row)
                                        <tr>
                                            <td class="text-dark fw-semibold">{{ $row['name'] }}</td>
                                            <td class="text-end text-dark">{{ number_format($row['count']) }}</td>
                                            <td class="text-end text-secondary">₱{{ number_format($row['price'], 2) }}</td>
                                            <td class="text-end text-dark">₱{{ number_format($row['mrr'], 2) }}</td>
                                        </tr>
                                    @endforeach
                                    @if ($otherPaying > 0)
                                        <tr><td class="text-secondary">Other plan keys</td><td class="text-end text-dark">{{ number_format($otherPaying) }}</td><td colspan="2" class="text-end text-secondary">not priced</td></tr>
                                    @endif
                                </tbody>
                                <tfoot><tr><th class="text-dark">Total</th><th class="text-end text-dark">{{ number_format($payingTotal) }}</th><th></th><th class="text-end text-dark">₱{{ number_format($mrr, 2) }}</th></tr></tfoot>
                            </table>
                        </div>
                        <p class="text-secondary small mt-3 mb-1">Credits sold this month: <b class="text-dark">{{ number_format($creditsMonth) }}</b> for <b class="text-dark">₱{{ number_format($creditsRevenueMonth, 2) }}</b> (1 credit = 1 person for 1 hour in a room of more than 10 people).</p>
                        <p class="text-secondary small mb-0">All-time paid: <b class="text-dark">₱{{ number_format($revenueAll, 2) }}</b> · Checkouts waiting for payment: <b class="text-dark">{{ number_format($pending) }}</b> · Open tickets: <a href="{{ route('meetly-support.index') }}" class="fw-semibold">{{ number_format($openTickets) }}</a></p>
                    </div>
                </div>
            </div>

            <div class="col-xl-7">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <h4 class="card-title text-dark mb-1">Link status</h4>
                                <p class="text-secondary small mb-0">{{ $appUrl !== '' ? $appUrl : 'MEETLY_APP_URL is not set' }}</p>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="mlPing" @disabled(! $linked)><i class="bx bx-pulse me-1"></i>Check now</button>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="sec-title">Meetly health</div>
                                <div id="mlHealth">
                                    @if ($lastHealth)
                                        @if ($lastHealth['ok'] ?? false)
                                            <span class="badge bg-success">Answering</span>
                                            <div class="sub mt-1">{{ $lastHealth['data']['users'] ?? 0 }} users · {{ $lastHealth['data']['payingUsers'] ?? 0 }} paying · version {{ $lastHealth['data']['version'] ?? '?' }}</div>
                                        @else
                                            <span class="badge bg-danger">Not answering</span>
                                            <div class="sub mt-1">{{ $lastHealth['message'] ?? '' }}</div>
                                        @endif
                                        <div class="sub">Checked {{ \App\Services\Meetly\MeetlyTime::show($lastHealth['at'] ?? null) }}</div>
                                    @else
                                        <span class="badge bg-light text-dark">Not checked yet</span>
                                    @endif
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="sec-title">Events to Meetly</div>
                                @if ($lastEvent)
                                    <div class="text-dark">Last event: <span class="mono">{{ $lastEvent->type }}</span> <span class="badge {{ $lastEvent->statusBadge() }}">{{ $lastEvent->statusLabel() }}</span></div>
                                    <div class="sub">{{ \App\Services\Meetly\MeetlyTime::show($lastEvent->created_at) }}@if ($lastEvent->lastError) · {{ $lastEvent->lastError }}@endif</div>
                                    <div class="sub">Last delivered: {{ $lastDelivered ? \App\Services\Meetly\MeetlyTime::show($lastDelivered->deliveredAt) : 'never' }}</div>
                                @else
                                    <div class="text-secondary">No events sent yet.</div>
                                @endif
                                <div class="mt-2">
                                    @if ($eventsWaiting > 0)<span class="badge bg-warning text-dark">{{ $eventsWaiting }} waiting to retry</span>@endif
                                    @if ($eventsFailed > 0)<span class="badge bg-danger">{{ $eventsFailed }} failed</span>@endif
                                    @if ($eventsWaiting === 0 && $eventsFailed === 0 && $lastEvent)<span class="badge bg-success">All delivered</span>@endif
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mt-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="card-title text-dark mb-0">Recent payments</h4>
                    <a href="{{ route('meetly-payments.index') }}" class="btn btn-sm btn-outline-secondary">All payments</a>
                </div>
                @if ($recent->isEmpty())
                    <div class="empty">No checkouts yet. They appear here once Meetly sends its first one.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th>Payment</th><th>Client</th><th class="text-end">Amount</th><th>Method</th><th>Status</th><th>Created</th></tr></thead>
                            <tbody>
                                @foreach ($recent as $p)
                                    <tr class="{{ $p->status === 'review' ? 'is-review' : '' }}">
                                        <td><a href="{{ route('meetly-payments.show', ['id' => $p->id]) }}" class="fw-semibold text-dark">{{ $p->title }}</a></td>
                                        <td class="text-dark">{{ $p->name ?: $p->ref }}<div class="sub">{{ $p->email }}</div></td>
                                        <td class="text-end text-dark">₱{{ number_format((float) $p->amount, 2) }}</td>
                                        <td class="text-dark">{{ $p->methodLabel() ?? '—' }}</td>
                                        <td><span class="badge {{ $p->statusBadge() }}">{{ $p->statusLabel() }}</span></td>
                                        <td class="text-secondary">{{ \App\Services\Meetly\MeetlyTime::show($p->created_at) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
@include('meetly._script-helpers')

    const paint = (r) => {
        const d = r.data || {};
        $('#mlHealth').html('<span class="badge bg-success">Answering</span>'
            + '<div class="sub mt-1">' + num(d.users) + ' users · ' + num(d.payingUsers) + ' paying · version ' + esc(d.version || '?') + '</div>'
            + '<div class="sub">LiveKit ' + (d.livekit ? 'on' : 'off') + ' · Meetly sees AXIS: ' + (d.mother ? 'yes' : 'no') + '</div>'
            + '<div class="sub">Checked just now</div>');
    };
    const ping = (quiet) => {
        const $b = $('#mlPing');
        busy($b, true, 'Checking…');
        $.post(@json(route('meetly-settings.test')))
            .done((r) => { paint(r); if (!quiet) { toastr.success('Meetly answered.'); } })
            .fail((x) => {
                $('#mlHealth').html('<span class="badge bg-danger">Not answering</span><div class="sub mt-1">' + esc((x.responseJSON && x.responseJSON.message) || 'Meetly is not reachable.') + '</div>');
                if (!quiet) { fail(x, 'Meetly is not reachable.'); }
            })
            .always(() => busy($b, false));
    };
    $('#mlPing').on('click', () => ping(false));
    @if ($linked)
        ping(true);
    @endif
});
</script>
@endsection
