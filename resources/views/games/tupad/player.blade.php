@extends('layouts.master')

@php
    use App\Http\Controllers\Games\TupadController;
    $name = $player->username ?: 'Player #' . $player->remotePlayerId;
    $resultBadges = ['cleared' => 'bg-success', 'died' => 'bg-danger', 'quit' => 'bg-secondary'];
@endphp

@section('title') {{ $name }} @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('li_2_link') {{ route('games-tupad-players.index') }} @endslot
        @slot('title') {{ $name }} @endslot
    @endcomponent

    <div id="gs">
        <div class="mb-3">
            <a href="{{ route('games-tupad-players.index') }}" class="btn btn-sm btn-light"><i class="bx bx-arrow-back me-1"></i>All players</a>
        </div>

        <div class="row">
            {{-- Who they are --}}
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="avatar-md"><span class="avatar-title rounded-circle bg-warning-subtle text-warning fs-3"><i class="bx bx-run"></i></span></div>
                            <div class="min-w-0">
                                <h5 class="mb-1 text-dark text-truncate">{{ $name }}</h5>
                                <div class="sub">Player #{{ $player->remotePlayerId }} in {{ $gameName }}</div>
                                <div class="mt-1" id="gsBadges">
                                    <span class="badge bg-danger {{ $player->isBanned ? '' : 'd-none' }}" data-badge="isBanned">Banned</span>
                                    <span class="badge bg-info text-white {{ $player->adFree ? '' : 'd-none' }}" data-badge="adFree">No ads</span>
                                </div>
                            </div>
                        </div>
                        <dl class="kv mb-0">
                            <dt>Plays with</dt>
                            <dd>
                                @if ($player->googleSub)
                                    <i class="bx bxl-google text-primary"></i> Google{{ $player->email ? ': ' . $player->email : '' }}
                                @else
                                    This phone only <span class="sub">(not signed in with Google)</span>
                                @endif
                            </dd>
                            <dt>Character</dt><dd>{{ TupadController::CHARACTERS[$player->characterKey] ?? '—' }}</dd>
                            <dt>First played</dt><dd>{{ $player->registeredAt ? $player->registeredAt->format('M j, Y g:i A') : '—' }}</dd>
                            <dt>Last played</dt>
                            <dd>
                                @if ($player->lastActiveAt)
                                    {{ $player->lastActiveAt->format('M j, Y g:i A') }}
                                    <span class="sub">({{ $player->daysInactive() === 0 ? 'today' : $player->daysInactive() . ' days ago' }})</span>
                                @else
                                    <span class="text-secondary">—</span>
                                @endif
                            </dd>
                            <dt>Phone</dt><dd>{{ $player->lastPlatform ? $player->platformLabel() : '—' }}@if ($player->appVersion) <span class="sub">app v{{ $player->appVersion }}</span>@endif</dd>
                            <dt>Country</dt><dd>{{ $player->location() ?: '—' }}</dd>
                            <dt>Cloud save</dt>
                            <dd>
                                @if ($save)
                                    Saved {{ $player->saveUpdatedAt ? $player->saveUpdatedAt->format('M j, Y g:i A') : '' }}
                                    <div class="mt-1">
                                        @foreach (['money' => 'pesos', 'level_unlocked' => 'levels open', 'best' => 'best', 'total_trash' => 'trash', 'runs' => 'runs'] as $key => $label)
                                            @if (isset($save[$key]) && is_scalar($save[$key]))<span class="chip">{{ is_numeric($save[$key]) ? number_format((float) $save[$key]) : $save[$key] }} {{ $label }}</span>@endif
                                        @endforeach
                                    </div>
                                @else
                                    <span class="text-secondary">None yet</span> <span class="sub">(kept once they sign in with Google)</span>
                                @endif
                            </dd>
                        </dl>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-cog me-1"></i>Manage</h5>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" id="gsAdFree" data-flag="adFree" {{ $player->adFree ? 'checked' : '' }}>
                            <label class="form-check-label text-dark" for="gsAdFree">No ads <span class="sub d-block">For testers or a prize: the app stops showing them ads.</span></label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="gsBanned" data-flag="isBanned" {{ $player->isBanned ? 'checked' : '' }}>
                            <label class="form-check-label text-dark" for="gsBanned">Banned <span class="sub d-block">Off the rankings; the app can no longer report runs for them.</span></label>
                        </div>
                    </div>
                </div>
            </div>

            {{-- What they did --}}
            <div class="col-xl-8">
                <div class="row g-3 mb-3">
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-flag"></i><div><b>{{ number_format($player->levelReached) }}</b><span>furthest level</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-trophy"></i><div><b>{{ number_format($player->bestScore) }}</b><span>best score{{ $rank ? ' · #' . number_format($rank) : '' }}</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-run"></i><div><b>{{ number_format($player->gamesPlayed) }}</b><span>runs: {{ number_format($player->wins) }} cleared, {{ number_format($player->losses) }} caught</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-time-five"></i><div><b>{{ TupadController::duration((int) $player->secondsPlayed) }}</b><span>played over {{ number_format($totals['days']) }} {{ \Illuminate\Support\Str::plural('day', $totals['days']) }}</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-trash"></i><div><b>{{ number_format($player->trashCollected) }}</b><span>trash swept</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-money"></i><div><b>₱{{ number_format($player->moneyEarned) }}</b><span>earned in runs</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-tv"></i><div><b>{{ number_format($player->adsShown) }}</b><span>ads seen</span></div></div></div>
                    <div class="col-6 col-lg-3"><div class="stat"><i class="bx bx-mobile"></i><div><b>{{ number_format($totals['sessions']) }}</b><span>times the app opened</span></div></div></div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <div>
                                <h5 class="card-title text-dark mb-1">Play by day</h5>
                                <p class="sub mb-0">Runs, levels cleared and minutes on each day played (Philippine time). Up to the last 365 days played.</p>
                            </div>
                            <a href="{{ route('games-tupad-usage.index', ['player' => $player->remotePlayerId]) }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bx bx-list-ul me-1"></i>All their runs</a>
                        </div>
                        @if ($chart->isEmpty())
                            <div class="text-center py-4">
                                <i class="bx bx-run text-secondary" style="font-size: 2.5rem;"></i>
                                <p class="text-dark mt-2 mb-0">No play recorded yet.</p>
                            </div>
                        @else
                            <div id="gsPlayerChart" class="chart-box"></div>
                        @endif
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">Levels</h5>
                        <p class="sub mb-3">Each level they have played: tries, how often they cleared it, and their best score there.@if ($totals['flagged']) {{ $totals['flagged'] }} {{ \Illuminate\Support\Str::plural('run', $totals['flagged']) }} with an impossible score left out.@endif</p>
                        <div class="table-responsive" style="max-height: 22rem;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light"><tr><th>Level</th><th>Map</th><th class="text-end">Tries</th><th class="text-end">Cleared</th><th class="text-end">Best score</th></tr></thead>
                                <tbody>
                                @forelse ($levels as $level)
                                    <tr>
                                        <td class="text-dark fw-semibold">{{ $level->level }}</td>
                                        <td class="text-dark">{{ TupadController::mapLabel($level->mapKey) ?? '—' }}</td>
                                        <td class="text-end text-dark">{{ number_format($level->tries) }}</td>
                                        <td class="text-end">{!! $level->cleared > 0 ? '<span class="ok">' . number_format($level->cleared) . '</span>' : '<span class="text-secondary">0</span>' !!}</td>
                                        <td class="text-end text-dark">{{ number_format($level->best) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-center text-secondary py-3">No runs yet.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3">Last runs <span class="sub fw-normal">(up to 100)</span></h5>
                        <div class="table-responsive" style="max-height: 30rem;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light"><tr><th>Ended</th><th>Level</th><th>Result</th><th class="text-end">Score</th><th class="text-end">Trash</th><th class="text-end">Money</th><th class="text-end">Time</th></tr></thead>
                                <tbody>
                                @forelse ($runs as $run)
                                    <tr>
                                        <td class="text-dark">{{ $run->endedAt ? $run->endedAt->format('M j, g:i A') : '—' }}</td>
                                        <td class="text-dark">{{ $run->level }}<div class="sub">{{ TupadController::mapLabel($run->mapKey) }}</div></td>
                                        <td>
                                            <span class="badge {{ $resultBadges[$run->result] ?? 'bg-secondary' }}">{{ $run->resultLabel() }}</span>
                                            @if ($run->result === 'died' && $run->caughtBy)<div class="sub">by {{ TupadController::mapLabel($run->caughtBy) }}</div>@endif
                                            @if ($run->isFlagged)<span class="badge bg-warning text-dark" title="Too big for the time the run lasted: kept off the rankings">Flagged</span>@endif
                                        </td>
                                        <td class="text-end text-dark">{{ number_format($run->score) }}</td>
                                        <td class="text-end text-dark">{{ number_format($run->trash) }}</td>
                                        <td class="text-end text-dark">₱{{ number_format($run->money) }}</td>
                                        <td class="text-end text-dark">{{ TupadController::duration($run->seconds) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7" class="text-center text-secondary py-3">No runs yet.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3">Days played</h5>
                        <div class="table-responsive" style="max-height: 22rem;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="table-light"><tr><th>Day</th><th class="text-end">App opened</th><th class="text-end">Runs</th><th class="text-end">Cleared</th><th class="text-end">Minutes</th><th class="text-end">Ads</th><th>First – last seen</th></tr></thead>
                                <tbody>
                                @forelse ($activity as $day)
                                    <tr>
                                        <td class="text-dark">{{ $day->activityDate->format('D, M j, Y') }}</td>
                                        <td class="text-end text-dark">{{ number_format($day->sessions) }}</td>
                                        <td class="text-end text-dark">{{ number_format($day->matchesPlayed) }}</td>
                                        <td class="text-end text-dark">{{ number_format($day->matchesWon) }}</td>
                                        <td class="text-end text-dark">{{ number_format($day->minutesPlayed) }}</td>
                                        <td class="text-end text-dark">{{ number_format((int) $day->adsShown) }}</td>
                                        <td class="sub">{{ $day->firstSeenAt ? $day->firstSeenAt->format('g:i A') : '—' }} – {{ $day->lastSeenAt ? $day->lastSeenAt->format('g:i A') : '—' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="7" class="text-center text-secondary py-3">No days played yet.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('games.salpakan._script-helpers')

    $('[data-flag]').on('change', function () {
        const $box = $(this);
        const flag = $box.data('flag');
        const on = $box.is(':checked');
        if (flag === 'isBanned' && on && !confirm('Ban this player? They leave the rankings and the app can no longer report their runs.')) {
            $box.prop('checked', false);
            return;
        }
        $box.prop('disabled', true);
        $.ajax({ url: @json(route('games-tupad-players.flags')), type: 'POST', data: { _token: @json(csrf_token()), id: @json($player->id), flag: flag, on: on ? 1 : 0 } })
            .done((r) => { toastr.success(r.message, 'Saved'); $('[data-badge="' + flag + '"]').toggleClass('d-none', !r.on); })
            .fail((xhr) => { $box.prop('checked', !on); fail(xhr, 'That could not be saved.'); })
            .always(() => $box.prop('disabled', false));
    });

    const days = @json($chart);
    const el = document.querySelector('#gsPlayerChart');
    if (!el || !days.length) { return; }

    new ApexCharts(el, {
        chart: { height: 320, type: 'line', toolbar: { show: false }, zoom: { enabled: false } },
        series: [
            { name: 'Runs', type: 'column', data: days.map((d) => d.runs) },
            { name: 'Cleared', type: 'column', data: days.map((d) => d.cleared) },
            { name: 'Minutes', type: 'line', data: days.map((d) => d.minutes) }
        ],
        labels: days.map((d) => d.date),
        xaxis: { type: 'category', tickAmount: Math.min(12, days.length), labels: { rotate: -45 } },
        stroke: { width: [0, 0, 3], curve: 'smooth' },
        plotOptions: { bar: { columnWidth: '60%', borderRadius: 2 } },
        yaxis: [
            { seriesName: 'Runs', title: { text: 'Runs' }, min: 0, forceNiceScale: true },
            { seriesName: 'Runs', show: false },
            { seriesName: 'Minutes', opposite: true, title: { text: 'Minutes' }, min: 0 }
        ],
        tooltip: { shared: true, intersect: false },
        colors: ['#ff7a1a', '#34c38f', '#556ee6'],
        legend: { position: 'top' }
    }).render();
});
</script>
@endsection
