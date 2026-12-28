@extends('layouts.master')

@section('title') LemonJuice.io Clients @endsection

@section('css')
@include('meetly._styles', ['tables' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Clients @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="row g-3 mb-3">
            <div class="col-6 col-md-3"><div class="stat"><i class="bx bx-group"></i><div><b>{{ number_format($stats['clients']) }}</b><span>Clients</span></div></div></div>
            <div class="col-6 col-md-3"><div class="stat"><i class="bx bx-badge-check"></i><div><b>{{ number_format($stats['paying']) }}</b><span>On a paid plan</span></div></div></div>
            <div class="col-6 col-md-3"><div class="stat"><i class="bx bx-user-plus"></i><div><b>{{ number_format($stats['new7']) }}</b><span>Signed up · 7 days</span></div></div></div>
            <div class="col-6 col-md-3"><div class="stat"><i class="bx bx-block"></i><div><b>{{ number_format($stats['suspended']) }}</b><span>Suspended</span></div></div></div>
        </div>

        <div class="card">
            <div class="card-body">
                <h4 class="card-title mb-1 text-dark">Clients</h4>
                <p class="text-secondary mb-3 small">Every Meetly account as Meetly last described it (it sends each change). Open a client to see their live usage, set a plan, suspend or add webinar time. Times are Philippine time.</p>

                @if ($stats['clients'] === 0)
                    <div class="empty mb-3">No Meetly clients yet — they appear here once Meetly is linked and sends them.</div>
                @endif

                <div class="filters row g-2 mb-3" id="mlFilters">
                    <div class="col-md-5 col-xl-4">
                        <label class="form-label" for="fSearch">Search</label>
                        <input type="text" class="form-control" id="fSearch" data-filter="searchFilter" placeholder="Name, email or ref">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fPlan">Plan</label>
                        <select class="form-select" id="fPlan" data-filter="plan">
                            <option value="">Any</option>
                            @foreach ($plans as $key => $plan)
                                <option value="{{ $key }}">{{ $plan['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2 col-xl-2">
                        <label class="form-label" for="fStatus">Status</label>
                        <select class="form-select" id="fStatus" data-filter="status">
                            <option value="">Any</option>
                            @foreach (\App\Models\MeetlyClient::STATUSES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2 col-xl-2 d-flex align-items-end">
                        <button type="button" class="btn btn-outline-secondary w-100" id="mlClear"><i class="bx bx-x me-1"></i>Clear</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table id="mlClients" class="table table-hover align-middle nowrap w-100">
                        <thead class="table-light">
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Plan</th>
                                <th>Ends</th>
                                <th>Status</th>
                                <th>Last seen</th>
                                <th class="text-end">Lifetime paid</th>
                                <th></th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/datatables.net/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive/js/dataTables.responsive.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive-bs4/js/responsive.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
@include('meetly._script-helpers')

    const $filters = $('#mlFilters');
    const table = $('#mlClients').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        searching: false,
        order: [[5, 'desc']],
        pageLength: 25,
        ajax: {
            url: @json(route('meetly-clients.data')),
            data: (d) => Object.assign(d, filterValues($filters)),
            error: () => toastr.error('The clients could not be loaded.', 'Error!')
        },
        columns: [
            { data: 'name', name: 'meetly_clients.name', render: (d, t, r) => '<a href="' + esc(r.url) + '" class="fw-semibold text-dark">' + esc(d || r.ref) + '</a><div class="sub mono">' + esc(r.ref) + '</div>' },
            { data: 'email', name: 'meetly_clients.email', render: (d) => d ? '<span class="text-dark">' + esc(d) + '</span>' : dash },
            { data: 'plan', name: 'meetly_clients.plan', render: (d, t, r) => '<span class="text-dark">' + esc(r.planLabel) + '</span>' + (r.planExpired ? '<div class="sub">ended → Free</div>' : '') },
            { data: 'planEndsAt', name: 'meetly_clients.planEndsAt', render: (d, t, r) => r.endsFormatted ? '<span class="text-dark">' + esc(r.endsFormatted) + '</span>' : dash },
            { data: 'status', name: 'meetly_clients.status', render: (d, t, r) => badge(r.statusBadge, r.statusLabel) },
            { data: 'lastSeenAt', name: 'meetly_clients.lastSeenAt', render: (d, t, r) => r.lastSeenFormatted ? '<span class="text-dark">' + esc(r.lastSeenFormatted) + '</span>' : dash },
            { data: 'lifetimePaid', name: 'lifetimePaid', className: 'text-end', render: (d, t, r) => '<span class="text-dark">' + esc(r.paidFormatted) + '</span>' },
            { data: null, orderable: false, render: (d, t, r) => '<a href="' + esc(r.url) + '" class="btn btn-sm btn-outline-primary">Open</a>' }
        ]
    });

    let timer = null;
    $('#fSearch').on('keyup', () => { clearTimeout(timer); timer = setTimeout(() => table.ajax.reload(), 400); });
    $filters.find('select').on('change', () => table.ajax.reload());
    $('#mlClear').on('click', () => { $filters.find('input, select').val(''); table.ajax.reload(); });
});
</script>
@endsection
