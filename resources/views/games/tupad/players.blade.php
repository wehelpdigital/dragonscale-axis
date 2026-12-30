@extends('layouts.master')

@section('title') {{ $gameName }} Players @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('title') Players @endslot
    @endcomponent

    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert"><i class="bx bx-error-circle me-2"></i>{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    @endif

    <div id="gs">
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl"><div class="stat"><i class="bx bx-group"></i><div><b>{{ number_format($stats['players']) }}</b><span>players</span></div></div></div>
            <div class="col-sm-6 col-xl"><div class="stat"><i class="bx bx-run"></i><div><b>{{ number_format($stats['today']) }}</b><span>played today</span></div></div></div>
            <div class="col-sm-6 col-xl"><div class="stat"><i class="bx bx-calendar-week"></i><div><b>{{ number_format($stats['active7']) }}</b><span>played in the last 7 days</span></div></div></div>
            <div class="col-sm-6 col-xl"><div class="stat"><i class="bx bx-user-plus"></i><div><b>{{ number_format($stats['new7']) }}</b><span>new in the last 7 days</span></div></div></div>
            <div class="col-sm-6 col-xl"><div class="stat"><i class="bx bxl-google"></i><div><b>{{ number_format($stats['google']) }}</b><span>signed in with Google</span></div></div></div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Players</h4>
                        <p class="text-secondary mb-0 small">Everyone who has opened {{ $gameName }}: a player is made the first time the app starts on a phone, and keeps that phone's progress. "Sign in with Google" links an account so the progress follows them to another phone. The app reports straight to AXIS, so this is live. Times are Philippine time.</p>
                    </div>
                    <a href="{{ route('games-tupad-players.export') }}" class="btn btn-outline-success" id="gsExport"><i class="bx bx-download me-1"></i>Export CSV</a>
                </div>

                <div class="filters row g-2 mb-3" id="gsFilters">
                    <div class="col-md-4 col-xl-3">
                        <label class="form-label" for="fSearch">Search</label>
                        <input type="text" class="form-control" id="fSearch" data-filter="searchFilter" placeholder="Name, email or player ID">
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fSignIn">Plays with</label>
                        <select class="form-select" id="fSignIn" data-filter="signIn">
                            <option value="">Any</option>
                            @foreach ($signIns as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fCharacter">Character</label>
                        <select class="form-select" id="fCharacter" data-filter="character">
                            <option value="">Any</option>
                            @foreach ($characters as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fCountry">Country</label>
                        <select class="form-select" id="fCountry" data-filter="country">
                            <option value="">Any</option>
                            @foreach ($countries as $code => $name)
                                <option value="{{ $code }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-3">
                        <label class="form-label" for="fLevel">Has reached</label>
                        <select class="form-select" id="fLevel" data-filter="minLevel">
                            <option value="">Any level</option>
                            @foreach ([2, 3, 5, 8, 10, 15, 20, 25] as $level)
                                <option value="{{ $level }}">Level {{ $level }} or further</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-3">
                        <label class="form-label" for="fInactive">Has not played for</label>
                        <select class="form-select" id="fInactive" data-filter="inactiveDays">
                            <option value="">Any time</option>
                            @foreach ([3, 7, 14, 30, 60] as $days)
                                <option value="{{ $days }}">{{ $days }}+ days</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fRegFrom">First played from</label>
                        <input type="date" class="form-control" id="fRegFrom" data-filter="registeredFrom">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fRegTo">First played to</label>
                        <input type="date" class="form-control" id="fRegTo" data-filter="registeredTo">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fActFrom">Last played from</label>
                        <input type="date" class="form-control" id="fActFrom" data-filter="activeFrom">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fActTo">Last played to</label>
                        <input type="date" class="form-control" id="fActTo" data-filter="activeTo">
                    </div>
                    <div class="col-md-3 col-xl-1 d-flex align-items-end">
                        <button type="button" class="btn btn-outline-secondary w-100" id="gsClear"><i class="bx bx-x me-1"></i>Clear</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table id="gsPlayers" class="table table-hover align-middle nowrap w-100">
                        <thead class="table-light">
                            <tr>
                                <th>Player</th>
                                <th>Last played</th>
                                <th>Level</th>
                                <th>Best score</th>
                                <th>Runs</th>
                                <th>Time played</th>
                                <th>Ads seen</th>
                                <th>Phone</th>
                                <th>Country</th>
                                <th>First played</th>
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
$(document).ready(function () {
@include('games.salpakan._script-helpers')

    const $filters = $('#gsFilters');
    const exportBase = @json(route('games-tupad-players.export'));

    const table = $('#gsPlayers').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        searching: false,
        order: [[1, 'desc']],
        pageLength: 25,
        ajax: {
            url: @json(route('games-tupad-players.data')),
            data: (d) => Object.assign(d, filterValues($filters)),
            error: () => toastr.error('The players could not be loaded.', 'Error!')
        },
        columns: [
            { data: 'username', name: 'username', render: (d, t, row) => {
                let html = '<a href="' + esc(row.showUrl) + '" class="fw-semibold text-dark">' + esc(d || 'Player #' + row.remotePlayerId) + '</a>';
                html += '<div class="sub">#' + esc(row.remotePlayerId) + (row.characterLabel ? ' · ' + esc(row.characterLabel) : '') + '</div>';
                html += row.googleSub
                    ? '<span class="badge bg-primary-subtle text-primary me-1"><i class="bx bxl-google"></i> ' + esc(row.email || 'Google') + '</span>'
                    : '<span class="badge bg-light text-dark me-1">This phone only</span>';
                if (row.isBanned) { html += '<span class="badge bg-danger me-1">Banned</span>'; }
                if (row.adFree) { html += '<span class="badge bg-info text-white">No ads</span>'; }
                return html;
            } },
            { data: 'lastActiveFormatted', name: 'lastActiveAt', render: (d, t, row) => d
                ? '<span class="text-dark">' + esc(d) + '</span><div class="sub">' + (row.daysInactive === 0 ? 'today' : num(row.daysInactive) + ' days ago') + '</div>'
                : dash },
            { data: 'levelReached', name: 'levelReached', render: (d) => d > 0 ? '<span class="badge bg-warning text-dark fs-6">' + num(d) + '</span>' : dash },
            { data: 'bestScore', name: 'bestScore', render: (d) => d > 0 ? '<span class="text-dark fw-semibold">' + num(d) + '</span>' : dash },
            { data: 'gamesPlayed', name: 'gamesPlayed', render: (d, t, row) => '<span class="text-dark">' + num(d) + '</span><div class="sub">' + num(row.wins) + ' cleared · ' + num(row.losses) + ' caught</div>' },
            { data: 'timePlayed', name: 'secondsPlayed', render: (d, t, row) => '<span class="text-dark">' + esc(d) + '</span><div class="sub">' + num(row.trashCollected) + ' trash</div>' },
            { data: 'adsShown', name: 'adsShown', render: (d) => '<span class="text-dark">' + num(d) + '</span>' },
            { data: 'platformLabel', name: 'lastPlatform', render: (d, t, row) => (d ? '<span class="text-dark">' + esc(d) + '</span>' : dash) + (row.appVersion ? '<div class="sub">v' + esc(row.appVersion) + '</div>' : '') },
            { data: 'location', name: 'countryCode', render: (d) => d ? '<span class="text-dark">' + esc(d) + '</span>' : dash },
            { data: 'registeredFormatted', name: 'registeredAt', render: (d) => d ? '<span class="text-dark">' + esc(d) + '</span>' : dash },
            { data: null, orderable: false, render: (d, t, row) => '<a href="' + esc(row.showUrl) + '" class="btn btn-sm btn-outline-primary" title="Open player"><i class="bx bx-show"></i></a>' }
        ]
    });

    const reload = () => {
        table.ajax.reload();
        $('#gsExport').attr('href', exportBase + '?' + $.param(filterValues($filters)));
    };
    let timer = null;
    $('#fSearch').on('keyup', () => { clearTimeout(timer); timer = setTimeout(reload, 400); });
    $filters.find('select, input[type=date]').on('change', reload);
    $('#gsClear').on('click', () => { $filters.find('input, select').val(''); reload(); });
});
</script>
@endsection
