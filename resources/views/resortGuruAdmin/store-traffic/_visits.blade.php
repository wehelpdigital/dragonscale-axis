{{-- One store, Visits: every visit that opened the store's page, newest first. Expects $d, $keep, $visits, $vf. --}}
@php
    $I = \App\Support\RgInsights::class;
    $C = \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::class;
    $v = ($visits['ok'] ?? false) ? $visits['data'] : null;
    $storePath = $d['store']['path'];
    $vKeep = $keep + ['tab' => 'visits'];
    $filtered = array_filter(array_diff_key($vf, ['page' => 1]));
@endphp

@if(!($visits['ok'] ?? false))
    <div class="alert alert-warning text-dark"><strong>The visits did not load.</strong> {{ $visits['error'] ?? '' }}</div>
@else
<div class="card">
    <div class="card-body">
        <form method="GET" action="{{ route('resort-guru-store-traffic.show') }}" class="row g-2 align-items-end mb-3">
            @foreach($vKeep as $k => $val)<input type="hidden" name="{{ $k }}" value="{{ $val }}">@endforeach
            <div class="col-md-3">
                <label class="form-label small text-dark mb-1" for="stSource">How they found the site</label>
                <select id="stSource" name="source" class="form-select form-select-sm">
                    <option value="">Any way</option>
                    @foreach($I::SOURCE_LABELS as $k => $l)<option value="{{ $k }}" @selected($vf['source'] === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-dark mb-1" for="stDevice">Device</label>
                <select id="stDevice" name="device" class="form-select form-select-sm">
                    <option value="">Any</option>
                    @foreach($C::DEVICES as $k => [$l])<option value="{{ $k }}" @selected($vf['device'] === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small text-dark mb-1" for="stCountry">Country</label>
                <input id="stCountry" name="country" value="{{ $vf['country'] }}" maxlength="2" class="form-control form-control-sm" placeholder="PH">
            </div>
            <div class="col-md-5 d-flex gap-2 align-items-center">
                <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="returning" value="1" id="stRet" @checked($vf['returning'] === '1')><label class="form-check-label small text-dark" for="stRet">Back again only</label></div>
                <button class="btn btn-sm btn-primary">Show</button>
                @if($filtered)<a href="{{ route('resort-guru-store-traffic.show', $vKeep) }}" class="btn btn-sm btn-light">Clear</a>@endif
            </div>
        </form>

        <p class="st-help"><strong class="text-dark">{{ number_format($v['total']) }}</strong> {{ $v['total'] === 1 ? 'visit' : 'visits' }} that opened this store's page, newest first. Each visitor is a random id kept in their browser: no names, emails or IP addresses. The store's page is <span class="st-chip st-chip--this">marked</span> in what they saw.</p>

        <div class="table-responsive">
            <table class="table table-sm table-hover st-table mb-0">
                <thead class="table-light"><tr><th class="text-dark">Started</th><th class="text-dark">Visitor</th><th class="text-dark">Came from</th><th class="text-dark">Device</th><th class="text-dark">Pages they saw</th><th class="text-dark text-end">Time</th><th></th></tr></thead>
                <tbody>
                @forelse($v['rows'] as $s)
                    @php $started = \Carbon\Carbon::parse($s['started_at'], 'UTC')->setTimezone('Asia/Manila'); @endphp
                    <tr>
                        <td class="text-nowrap text-dark">{{ $started->format('M j, g:i A') }}<div class="st-muted">{{ $started->diffForHumans() }}</div></td>
                        <td class="text-nowrap">
                            <span class="badge {{ $s['is_new'] ? 'bg-info text-white' : 'bg-success' }}">{{ $s['is_new'] ? 'First visit' : 'Back again' }}</span>@if($s['member'])<span class="badge bg-warning text-dark ms-1">Signed in</span>@endif
                            <div class="st-muted">#{{ $s['vid'] }}{{ $s['country'] ? ' · ' . $C::countryName($s['country']) : '' }}</div>
                        </td>
                        <td class="text-dark">{{ $s['source_name'] ? ucfirst($s['source_name']) : ($I::SOURCE_LABELS[$s['source']] ?? $s['source']) }}<div class="st-muted">{{ $s['utm_campaign'] ?: ($s['referrer_host'] ?: ($s['source_name'] ? ($I::SOURCE_LABELS[$s['source']] ?? '') : '')) }}</div></td>
                        <td class="text-nowrap text-dark"><i class="bx {{ $C::DEVICES[$s['device']][1] ?? 'bx-devices' }}"></i> {{ $s['os'] }}<div class="st-muted">{{ $s['browser'] }}</div></td>
                        <td style="max-width:380px">
                            @foreach($s['paths'] as $i => $p)@if($i)<i class="bx bx-chevron-right text-secondary"></i>@endif<span class="st-chip st-path {{ $p === $storePath ? 'st-chip--this' : '' }}">{{ $p }}</span>@endforeach
                            @if($s['views'] > count($s['paths']))<span class="st-muted">+{{ $s['views'] - count($s['paths']) }} more</span>@endif
                        </td>
                        <td class="text-end text-dark">{{ $I::dur($s['engaged_s']) }}<div class="st-muted">{{ $s['views'] }} {{ $s['views'] === 1 ? 'page' : 'pages' }}</div></td>
                        <td class="text-end"><a href="{{ route('resort-guru-store-traffic.visit', $keep + ['visit' => $s['id']]) }}" class="btn btn-sm btn-light">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-secondary">{{ $filtered ? 'No visits match.' : 'No visits opened this page in these dates.' }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @php $pages = (int) ceil($v['total'] / max(1, (int) $v['per'])); $page = (int) $v['page']; @endphp
        @if($pages > 1)
            <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
                <li class="page-item {{ $page <= 1 ? 'disabled' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.show', $vKeep + $filtered + ['page' => $page - 1]) }}">Previous</a></li>
                @for($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++)
                    <li class="page-item {{ $i === $page ? 'active' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.show', $vKeep + $filtered + ['page' => $i]) }}">{{ $i }}</a></li>
                @endfor
                <li class="page-item {{ $page >= $pages ? 'disabled' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.show', $vKeep + $filtered + ['page' => $page + 1]) }}">Next</a></li>
            </ul></nav>
        @endif
    </div>
</div>
@endif
