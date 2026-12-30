@extends('layouts.master')

@php
    $medals = [1 => '#f5b301', 2 => '#a7b1c2', 3 => '#cd7f32'];
@endphp

@section('title') {{ $gameName }} Rankings @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => false])
<style>
    #gs .rank { display: inline-flex; align-items: center; justify-content: center; width: 2.1rem; height: 2.1rem; border-radius: 50%;
        font-weight: 700; background: var(--bs-secondary-bg); color: var(--bs-emphasis-color); }
    #gs .rank.is-medal { color: #fff; text-shadow: 0 1px 1px rgba(0, 0, 0, .35); }
    #gs .board-tabs .nav-link { border-radius: 999px; padding: .35rem .9rem; }
    #gs tr.is-cut td { border-top: 2px dashed var(--bs-warning); }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('title') Rankings @endslot
    @endcomponent

    <div id="gs">
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-4"><div class="stat"><i class="bx bx-trophy"></i><div><b>{{ number_format($rows[0]['score'] ?? 0) }}</b><span>top {{ $board === 'level' ? 'score of the furthest player' : 'score on this board' }}{{ isset($rows[0]) ? ': ' . $rows[0]['name'] : '' }}</span></div></div></div>
            <div class="col-sm-6 col-xl-4"><div class="stat"><i class="bx bx-error"></i><div><b>{{ number_format($flaggedCount) }}</b><span>runs kept off for an impossible score ({{ number_format($flaggedRecent) }} in the last 30 days)</span></div></div></div>
            <div class="col-sm-6 col-xl-4"><div class="stat"><i class="bx bx-block"></i><div><b>{{ number_format($banned) }}</b><span>banned players (off every board)</span></div></div></div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Rankings</h4>
                        <p class="text-secondary mb-0 small">The leaderboard as players see it in the app (they see the top {{ $leaderboardSize }}; the line marks where theirs ends). Weeks start on Monday, days are Philippine time. A score too big for the time its run lasted is kept but never counts here.</p>
                    </div>
                    @if ($flaggedCount)
                        <a href="{{ route('games-tupad-usage.index', ['flagged' => 'only']) }}#gsRunsCard" class="btn btn-outline-warning"><i class="bx bx-error me-1"></i>See flagged runs</a>
                    @endif
                </div>

                <ul class="nav nav-pills board-tabs gap-1 mb-3">
                    @foreach ($boards as $key => $label)
                        <li class="nav-item"><a class="nav-link {{ $board === $key ? 'active' : '' }}" href="{{ route('games-tupad-rankings.index', ['board' => $key]) }}">{{ $label }}</a></li>
                    @endforeach
                </ul>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 4rem;">#</th>
                                <th>Player</th>
                                <th class="text-end">{{ $board === 'level' ? 'Furthest level' : 'Best score' }}</th>
                                <th class="text-end">{{ $board === 'level' ? 'Best score' : 'Furthest level' }}</th>
                                <th class="text-end">Runs</th>
                                <th>Last played</th>
                                <th>Country</th>
                            </tr>
                        </thead>
                        <tbody>
                        @forelse ($rows as $row)
                            @php $p = $players[$row['playerId']] ?? null; @endphp
                            <tr class="{{ $row['rank'] === $leaderboardSize + 1 ? 'is-cut' : '' }} {{ $p ? 'is-clickable' : '' }}" @if ($p) data-href="{{ route('games-tupad-players.show', ['id' => $p->id]) }}" @endif>
                                <td><span class="rank {{ isset($medals[$row['rank']]) ? 'is-medal' : '' }}" @if (isset($medals[$row['rank']])) style="background: {{ $medals[$row['rank']] }};" @endif>{{ $row['rank'] }}</span></td>
                                <td>
                                    <span class="fw-semibold text-dark">{{ $row['name'] }}</span>
                                    <div class="sub">#{{ $row['playerId'] }}@if ($row['character']) · {{ \App\Http\Controllers\Games\TupadController::CHARACTERS[$row['character']] ?? $row['character'] }}@endif
                                        @if ($p && $p->googleSub) · <i class="bx bxl-google"></i>@endif</div>
                                </td>
                                @if ($board === 'level')
                                    <td class="text-end"><span class="badge bg-warning text-dark fs-6">{{ $row['level'] }}</span></td>
                                    <td class="text-end text-dark">{{ number_format($row['score']) }}</td>
                                @else
                                    <td class="text-end text-dark fw-semibold fs-5">{{ number_format($row['score']) }}</td>
                                    <td class="text-end text-dark">{{ $row['level'] ?: '—' }}</td>
                                @endif
                                <td class="text-end text-dark">{{ $p ? number_format($p->gamesPlayed) : '—' }}</td>
                                <td class="text-dark">{{ $p && $p->lastActiveAt ? $p->lastActiveAt->format('M j, g:i A') : '—' }}</td>
                                <td class="text-dark">{{ $p ? ($p->country ?: $p->countryCode ?: '—') : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center py-5">
                                <i class="bx bx-trophy text-secondary" style="font-size: 2.5rem;"></i>
                                <p class="text-dark mt-2 mb-1">No one on this board yet.</p>
                                <small class="text-secondary">Scores appear as soon as players finish runs in the app.</small>
                            </td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>
$(document).ready(function () {
    $('#gs tr[data-href]').on('click', function () { window.location = $(this).data('href'); });
});
</script>
@endsection
