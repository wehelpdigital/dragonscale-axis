{{-- One store, Overview: its visitors, where they came from, when, what they tapped, where its card is shown. Expects $d, $keep. --}}
@php
    $C = \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::class;
    $I = \App\Support\RgInsights::class;
    $k = $d['kpis'];
    $st = $d['stats']['totals'];
    $p = $d['previous'] ?? [];
    $n = fn ($v) => number_format((int) $v);
    $badge = function ($delta) {
        if (!$delta) return '';
        [$text, $tone] = $delta;
        $cls = ['success' => 'bg-success', 'danger' => 'bg-danger', 'info' => 'bg-info text-white', 'secondary' => 'bg-light text-dark'][$tone] ?? 'bg-light text-dark';
        return '<span class="badge ' . $cls . ' ms-1" title="Against the same number of days before">' . e($text) . '</span>';
    };
    $who = $d['who'];
    $sessions = max(1, (int) $k['sessions']);
    $bars = function (array $rows, callable $label, int $total) {
        $max = max(1, ...array_map(fn ($r) => (int) $r['n'], $rows ?: [['n' => 1]]));
        return array_map(fn ($r) => ['label' => $label($r), 'n' => (int) $r['n'], 'share' => $total ? round($r['n'] / $total * 100, 1) : 0, 'w' => round($r['n'] / $max * 100)], $rows);
    };
    $devName = fn ($r) => \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::DEVICES[$r['k']][0] ?? ($r['k'] ? ucfirst($r['k']) : 'Unknown');
    $srcName = fn ($r) => $r['name'] ? ucfirst($r['name']) : ($I::SOURCE_LABELS[$r['source']] ?? ucfirst((string) $r['source']));
    $contacts = collect($C::CONTACTS)->map(fn ($c, $key) => ['label' => $c[0], 'icon' => $c[1], 'n' => (int) ($st[$key] ?? 0)])->values()->all();
    $contactMax = max(1, ...array_column($contacts, 'n'));
    $guides = $d['shown_on']['guides'] ?? [];
    $trips = $d['shown_on']['trips'] ?? [];
    // the hours: Monday first, Philippine time; one hue from light to dark (few to most)
    $hours = $d['hours'];
    $hMax = 0;
    foreach ($hours as $row) { $hMax = max($hMax, ...$row); }
    $ramp = ['#f3f5f9', '#dbeafc', '#a9cdf6', '#6aabf1', '#338ced', '#1b64be', '#0e3d7e'];
    $shade = fn (int $v) => $v <= 0 || $hMax <= 0 ? $ramp[0] : $ramp[min(6, max(1, (int) ceil($v / $hMax * 6)))];
    $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];
    $hourName = fn (int $h) => ($h % 12 ?: 12) . ($h < 12 ? ' am' : ' pm');
    $busiest = null;
    foreach ($hours as $dw => $row) { foreach ($row as $h => $v) { if ($v > 0 && (!$busiest || $v > $busiest[2])) $busiest = [$dw, $h, $v]; } }
@endphp

@if(!empty($d['capped']))
    <div class="alert alert-info text-dark py-2"><i class="bx bx-info-circle me-1"></i>A busy page: the numbers about the visitors are from its newest {{ $n($k['views']) }} views in these dates. Pick fewer days for all of them.</div>
@endif

<div class="row g-3 mb-3">
    @foreach([
        ['Visitors', $n($k['visitors']), $n($k['new_visitors']) . ' first time · ' . $n($k['returning_visitors']) . ' back again', $I::delta($k['visitors'], $p['visitors'] ?? 0)],
        ['Page views', $n($k['views']), $n($st['page_views']) . ' counted by the site, one a visit', $I::delta($k['views'], $p['views'] ?? 0)],
        ['Time on the page', $k['views'] ? $I::dur($k['avg_s']) : '-', $k['read_rate'] . '% read it (30 s+ and half the page)', $I::delta($k['avg_s'], $p['avg_s'] ?? 0)],
        ['Scrolled', $k['views'] ? round($k['avg_scroll']) . '%' : '-', $k['bounce_rate'] . '% of visits that started here left at once', null],
        ['Contact taps', $n($st['contacts']), $k['visitors'] ? round($st['contacts'] / max(1, $k['visitors']) * 100, 1) . ' for every 100 visitors' : 'call, Messenger, website, directions, email', $I::delta($st['contacts'], $p['contacts'] ?? 0)],
        ['Card on the guides', $n($st['impressions']), $n($st['clicks']) . ' clicks (' . $st['ctr'] . '%) · ' . $n($st['trip_adds']) . ' added to trips', $I::delta($st['impressions'], $p['impressions'] ?? 0)],
    ] as [$label, $value, $sub, $delta])
        <div class="col-xl-2 col-md-4 col-6">
            <div class="card st-kpi mb-0 h-100"><div class="card-body">
                <div class="st-kpi__label">{{ $label }}</div>
                <div class="st-kpi__value">{{ $value }}{!! $badge($delta) !!}</div>
                <div class="st-kpi__sub">{{ $sub }}</div>
            </div></div>
        </div>
    @endforeach
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <h5 class="card-title mb-0">Visitors and page views, a day</h5>
                <button type="button" class="btn btn-sm btn-light" data-st-table="stDailyTable" aria-expanded="false"><i class="bx bx-table me-1"></i>Table</button>
            </div>
            <div id="stDaily" style="min-height:280px"></div>
        </div></div>
    </div>
    <div class="col-xl-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <h5 class="card-title mb-0">Contact taps and card clicks, a day</h5>
                <button type="button" class="btn btn-sm btn-light" data-st-table="stDailyTable" aria-expanded="false"><i class="bx bx-table me-1"></i>Table</button>
            </div>
            <div id="stTaps" style="min-height:280px"></div>
        </div></div>
    </div>
    <div class="col-12 d-none" id="stDailyTable">
        <div class="card mb-0"><div class="card-body">
            <h5 class="card-title mb-2">Day by day</h5>
            <div class="table-responsive" style="max-height:360px">
                <table class="table table-sm st-table mb-0">
                    <thead class="table-light"><tr><th class="text-dark">Day</th><th class="text-dark text-end">Visitors</th><th class="text-dark text-end">Page views</th><th class="text-dark text-end">Counted by the site</th><th class="text-dark text-end">Contact taps</th><th class="text-dark text-end">Card shown</th><th class="text-dark text-end">Card clicks</th></tr></thead>
                    <tbody>
                        @php $statDays = collect($d['stats']['days'])->keyBy('d'); @endphp
                        @foreach(array_reverse($d['days']) as $row)
                            @php $sd = $statDays[$row['d']] ?? []; @endphp
                            <tr>
                                <td class="text-dark text-nowrap">{{ \Carbon\Carbon::parse($row['d'])->format('D, M j') }}</td>
                                <td class="text-end text-dark">{{ $n($row['visitors']) }}</td>
                                <td class="text-end text-dark">{{ $n($row['views']) }}</td>
                                <td class="text-end text-dark">{{ $n($sd['page_views'] ?? 0) }}</td>
                                <td class="text-end text-dark">{{ $n($sd['contacts'] ?? 0) }}</td>
                                <td class="text-end text-dark">{{ $n($sd['impressions'] ?? 0) }}</td>
                                <td class="text-end text-dark">{{ $n($sd['clicks'] ?? 0) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
</div>

<h5 class="text-dark mb-2 mt-1"><i class="bx bx-group me-1"></i>Who visits</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-3 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">Country</h6>
            <ul class="st-list">
                @forelse($bars($who['countries'], fn ($r) => $C::countryName($r['k']), $sessions) as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span class="text-truncate">{{ $r['label'] }}</span><span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ $r['share'] }}%</span></span></div><div class="st-bar mt-1"><span style="width:{{ $r['w'] }}%"></span></div></li>
                @empty
                    <li class="text-secondary">No visits in these dates.</li>
                @endforelse
            </ul>
            <p class="st-help mt-2 mb-0">Visits, from the visitor's internet address at the time (the address itself is not kept).</p>
        </div></div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">Device</h6>
            <ul class="st-list mb-3">
                @forelse($bars($who['devices'], $devName, $sessions) as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span>{{ $r['label'] }}</span><span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ $r['share'] }}%</span></span></div><div class="st-bar mt-1"><span style="width:{{ $r['w'] }}%"></span></div></li>
                @empty
                    <li class="text-secondary">No visits in these dates.</li>
                @endforelse
            </ul>
            <h6 class="card-title mb-2">System and browser</h6>
            <div>
                @foreach($who['os'] as $r)<span class="st-chip">{{ $r['k'] ?: 'Unknown' }} · {{ $n($r['n']) }}</span>@endforeach
            </div>
            <div class="mt-1">
                @foreach($who['browsers'] as $r)<span class="st-chip">{{ $r['k'] ?: 'Unknown' }} · {{ $n($r['n']) }}</span>@endforeach
            </div>
        </div></div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">First time or back again</h6>
            @php $newRows = [['label' => 'First visit to the site', 'n' => $who['new']['new']], ['label' => 'Back again', 'n' => $who['new']['returning']]]; @endphp
            <ul class="st-list mb-3">
                @foreach($newRows as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span>{{ $r['label'] }}</span><span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ round($r['n'] / $sessions * 100, 1) }}%</span></span></div><div class="st-bar mt-1"><span style="width:{{ round($r['n'] / $sessions * 100) }}%"></span></div></li>
                @endforeach
            </ul>
            <h6 class="card-title mb-2">Signed in</h6>
            <ul class="st-list">
                @foreach([['label' => 'Signed in to the site', 'n' => $who['members']['members']], ['label' => 'Not signed in', 'n' => $who['members']['guests']]] as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span>{{ $r['label'] }}</span><span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ round($r['n'] / $sessions * 100, 1) }}%</span></span></div><div class="st-bar mt-1"><span style="width:{{ round($r['n'] / $sessions * 100) }}%"></span></div></li>
                @endforeach
            </ul>
            <p class="st-help mt-2 mb-0">Per visit. The site keeps no names: a signed-in visitor is counted, never named (the owner looking at their own page counts too).</p>
        </div></div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">How far down they read</h6>
            <ul class="st-list mb-3">
                @foreach($d['reach'] as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span>{{ $r['pct'] === 100 ? 'To the end' : $r['pct'] . '% down the page' }}</span><span class="text-nowrap fw-semibold">{{ $r['share'] }}%</span></div><div class="st-bar mt-1"><span style="width:{{ $r['share'] }}%"></span></div></li>
                @endforeach
            </ul>
            <p class="st-help mb-0">The share of page views that got at least that far. <a href="{{ route('resort-guru-store-traffic.show', $keep + ['tab' => 'heatmap', 'mode' => 'scroll']) }}">See it on the page</a>.</p>
        </div></div>
    </div>
</div>

<h5 class="text-dark mb-2"><i class="bx bx-transfer-alt me-1"></i>Where they came from, and where they went</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-3 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">How they found the site</h6>
            <ul class="st-list">
                @forelse($bars($d['sources'], $srcName, $sessions) as $r)
                    <li><div class="d-flex justify-content-between gap-2"><span class="text-truncate">{{ $r['label'] }}</span><span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ $r['share'] }}%</span></span></div><div class="st-bar mt-1"><span style="width:{{ $r['w'] }}%"></span></div></li>
                @empty
                    <li class="text-secondary">No visits in these dates.</li>
                @endforelse
            </ul>
            @if(!empty($d['referrers']))
                <h6 class="card-title mb-1 mt-3">Websites that sent them</h6>
                <div>@foreach($d['referrers'] as $r)<span class="st-chip">{{ $r['k'] }} · {{ $n($r['n']) }}</span>@endforeach</div>
            @endif
            @if(!empty($d['campaigns']))
                <h6 class="card-title mb-1 mt-3">Campaign links</h6>
                <div>@foreach($d['campaigns'] as $r)<span class="st-chip">{{ $r['k'] }} · {{ $n($r['n']) }}</span>@endforeach</div>
            @endif
        </div></div>
    </div>
    <div class="col-xl-5 col-md-6">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">The page they were on just before</h6>
            <ul class="st-list">
                <li class="d-flex justify-content-between gap-2"><span class="text-dark">Came straight to this page <span class="st-muted">(from outside the site, or typed it)</span></span><span class="text-nowrap fw-semibold">{{ $n($d['came_from']['straight']) }}</span></li>
                @foreach($d['came_from']['rows'] as $r)
                    <li class="d-flex justify-content-between gap-2">
                        <span style="min-width:0"><span class="d-block text-truncate text-dark">{{ $r['title'] ?: $r['path'] }}</span><a href="{{ $site . $r['path'] }}" target="_blank" rel="noopener" class="st-path">{{ $r['path'] }}</a></span>
                        <span class="text-nowrap fw-semibold">{{ $n($r['n']) }}</span>
                    </li>
                @endforeach
            </ul>
        </div></div>
    </div>
    <div class="col-xl-4 col-md-12">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">Where they went next</h6>
            <ul class="st-list">
                <li class="d-flex justify-content-between gap-2"><span class="text-dark">Left the site <span class="st-muted">(or called, messaged or went to the map)</span></span><span class="text-nowrap fw-semibold">{{ $n($d['went_next']['left']) }}</span></li>
                @foreach($d['went_next']['rows'] as $r)
                    <li class="d-flex justify-content-between gap-2">
                        <span style="min-width:0"><span class="d-block text-truncate text-dark">{{ $r['title'] ?: $r['path'] }}</span><a href="{{ $site . $r['path'] }}" target="_blank" rel="noopener" class="st-path">{{ $r['path'] }}</a></span>
                        <span class="text-nowrap fw-semibold">{{ $n($r['n']) }}</span>
                    </li>
                @endforeach
            </ul>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-7">
        <div class="card mb-0 h-100"><div class="card-body">
            <h5 class="card-title mb-1">When they visit</h5>
            <p class="st-help mb-2">
                Page views by day of the week and hour, Philippine time.
                @if($busiest) Busiest: {{ ['Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'][$busiest[0]] }} at {{ $hourName($busiest[1]) }} ({{ $n($busiest[2]) }} {{ $busiest[2] === 1 ? 'view' : 'views' }}). @endif
            </p>
            <div class="table-responsive">
                <table class="st-hours" aria-label="Page views by day and hour">
                    <thead><tr><th class="st-day"></th>@for($h = 0; $h < 24; $h++)<th scope="col">{{ $h % 3 === 0 ? $hourName($h) : '' }}</th>@endfor</tr></thead>
                    <tbody>
                        @foreach($dayNames as $dw => $dn)
                            <tr>
                                <th scope="row" class="st-day">{{ $dn }}</th>
                                @for($h = 0; $h < 24; $h++)
                                    @php $v = (int) ($hours[$dw][$h] ?? 0); @endphp
                                    <td style="background:{{ $shade($v) }}" title="{{ $dn }} {{ $hourName($h) }}: {{ $v }} {{ $v === 1 ? 'view' : 'views' }}"><span class="visually-hidden">{{ $dn }} {{ $hourName($h) }}: {{ $v }}</span></td>
                                @endfor
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="st-muted mt-2">Few <span class="st-legend">@foreach(array_slice($ramp, 1) as $c)<span style="background:{{ $c }}"></span>@endforeach</span> Most{{ $hMax ? ' (' . $n($hMax) . ' in one hour)' : '' }}</div>
        </div></div>
    </div>
    <div class="col-xl-5">
        <div class="card mb-0 h-100"><div class="card-body">
            <h5 class="card-title mb-2">What they tapped</h5>
            <ul class="st-list mb-3">
                @foreach($contacts as $c)
                    <li><div class="d-flex justify-content-between gap-2"><span><i class="bx {{ $c['icon'] }} me-1 text-secondary"></i>{{ $c['label'] }}</span><span class="text-nowrap fw-semibold">{{ $n($c['n']) }}</span></div><div class="st-bar mt-1"><span style="width:{{ round($c['n'] / $contactMax * 100) }}%"></span></div></li>
                @endforeach
            </ul>
            <h6 class="card-title mb-1">Most clicked on the page</h6>
            <ul class="st-list">
                @forelse(array_slice($d['elements']['rows'], 0, 8) as $r)
                    <li class="d-flex justify-content-between gap-2">
                        <span class="text-truncate" title="{{ $r['href'] }}">@if($r['rage'])<span class="badge bg-danger me-1">rage {{ $r['rage'] }}</span>@endif{{ $r['text'] ?: ($r['href'] ?: '(no text)') }}</span>
                        <span class="text-nowrap">{{ $n($r['n']) }} <span class="st-muted">{{ $r['share'] }}%</span></span>
                    </li>
                @empty
                    <li class="text-secondary">No clicks recorded in these dates.</li>
                @endforelse
            </ul>
            <p class="st-help mt-2 mb-0">The contact taps are the site's own count of the page's buttons. <a href="{{ route('resort-guru-store-traffic.show', $keep + ['tab' => 'heatmap']) }}">Where people clicked on the page</a>.</p>
        </div></div>
    </div>
</div>

<h5 class="text-dark mb-2"><i class="bx bx-map-pin me-1"></i>Where the store is shown</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-8">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">On the guides</h6>
            @if(empty($guides))
                <p class="text-secondary small mb-0">Not on a guide page yet. The site places a live store on the guides of its town and its kind of business by itself.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm st-table mb-0">
                        <thead class="table-light"><tr><th class="text-dark">Guide page</th><th class="text-dark text-end">Card shown</th><th class="text-dark text-end">Clicks</th><th class="text-dark text-end">Click rate</th><th></th></tr></thead>
                        <tbody>
                            @foreach($guides as $g)
                                <tr>
                                    <td style="max-width:420px">
                                        <span class="text-dark">{{ $g['title'] }}</span>
                                        @if(!$g['placed'])<span class="badge bg-light text-dark ms-1" title="It was shown here in these dates, and is not placed here now">Not there now</span>@elseif(!$g['live'])<span class="badge bg-warning text-dark ms-1">Guide not live</span>@endif
                                        @if($g['path'])<div><a href="{{ $g['url'] }}" target="_blank" rel="noopener" class="st-path">{{ $g['path'] }}</a></div>@endif
                                        @if($g['reason'])<div class="st-muted">{{ $g['source'] === 'ai' ? 'The AI: ' : '' }}{{ $g['reason'] }}</div>@endif
                                    </td>
                                    <td class="text-end text-dark">{{ $n($g['impressions']) }}</td>
                                    <td class="text-end text-dark">{{ $n($g['clicks']) }}</td>
                                    <td class="text-end text-dark">{{ $g['impressions'] ? $g['ctr'] . '%' : '-' }}</td>
                                    <td class="text-end">@if($g['path'])<a href="{{ route('resort-guru-store-traffic.show', $keep + ['tab' => 'heatmap', 'path' => $g['path']]) }}" class="btn btn-sm btn-light text-nowrap" title="Where people clicked on this guide"><i class="bx bx-target-lock me-1"></i>Heatmap</a>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div></div>
    </div>
    <div class="col-xl-4">
        <div class="card mb-0 h-100"><div class="card-body">
            <h6 class="card-title mb-2">In the trip builder</h6>
            <ul class="st-list">
                @forelse($trips as $t)
                    <li>
                        <div class="d-flex justify-content-between gap-2"><span class="text-dark">{{ $t['province'] }}@if(!$t['placed']) <span class="badge bg-light text-dark ms-1">Not there now</span>@endif</span><span class="text-nowrap">{{ $n($t['impressions']) }} shown</span></div>
                        <div class="st-muted">{{ $n($t['clicks']) }} clicks · {{ $n($t['trip_adds']) }} added to trips{{ $t['places'] ? ' · ' . implode(', ', array_map(fn ($x) => preg_replace('~^Trip builder:\s*~', '', $x), $t['places'])) : '' }}</div>
                    </li>
                @empty
                    <li class="text-secondary">Not offered in the trip builder yet.</li>
                @endforelse
            </ul>
        </div></div>
    </div>
</div>

@if(!empty($d['events']))
    <div class="card mb-3"><div class="card-body">
        <h6 class="card-title mb-2">Other things they did on the page</h6>
        <div>@foreach($d['events'] as $e)<span class="st-chip">{{ $I::EVENT_LABELS[$e['name']] ?? ucfirst(str_replace('_', ' ', $e['name'])) }}{{ $e['label'] ? ': ' . \Illuminate\Support\Str::limit($e['label'], 40) : '' }} · {{ $n($e['n']) }}</span>@endforeach</div>
    </div></div>
@endif
