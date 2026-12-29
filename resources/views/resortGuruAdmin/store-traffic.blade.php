@extends('layouts.master')

@section('title') Store traffic @endsection

@section('css')
@include('resortGuruAdmin.store-traffic._css')
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Store traffic @endslot
@endcomponent

@php
    $I = \App\Support\RgInsights::class;
    $host = preg_replace('~^https?://~', '', $site);
    $owner = $result['owner'] ?? null;
    $t = $result['totals'] ?? [];
    $base = array_filter(['q' => $filters['q'], 'owner' => $filters['owner'] ?: null, 'status' => $filters['status']], fn ($v) => $v !== '' && $v !== null) + $keep;
    $sort = $result['sort'] ?? $filters['sort'];
    $dir = $result['dir'] ?? 'desc';
    $sortLink = fn (string $col) => route('resort-guru-store-traffic.index', $base + ['sort' => $col, 'dir' => $sort === $col && $dir === 'desc' ? 'asc' : 'desc']);
    $arrow = fn (string $col) => $sort === $col ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
    $statusBadge = ['published' => ['Live', 'bg-success'], 'draft' => ['Draft', 'bg-warning text-dark'], 'hidden' => ['Hidden', 'bg-danger']];
    $n = fn ($v) => number_format((int) $v);
@endphp

<div class="card mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h4 class="card-title mb-1">Store traffic</h4>
                <p class="text-secondary small mb-0">
                    How people use the store owners' pages on <a href="{{ $site }}" target="_blank" rel="noopener" class="text-primary">{{ $host }}</a>: who visits, from where, what they tap, and where each store's card is shown.
                    Recorded by the site itself: no cookies, no names, no IP addresses.
                </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                @include('resortGuruAdmin.store-traffic._range', ['action' => route('resort-guru-store-traffic.index')])
                @if($canSwitch)
                    <form method="POST" action="{{ route('seo.behavior.source') }}" class="btn-group btn-group-sm" role="group" aria-label="Which site">
                        @csrf
                        <button type="submit" name="src" value="local" class="btn {{ $source === 'live' ? 'btn-outline-secondary' : 'btn-secondary' }}">Local</button>
                        <button type="submit" name="src" value="live" class="btn {{ $source === 'live' ? 'btn-secondary' : 'btn-outline-secondary' }}">Live</button>
                    </form>
                @endif
            </div>
        </div>

        @if($owner)
            <div class="alert alert-light border d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 mb-2">
                <div class="text-dark">
                    <i class="bx bx-user me-1"></i>
                    @if(!empty($owner['missing']))
                        The stores of client #{{ $owner['id'] }} (no such account on the site).
                    @else
                        The stores of <strong>{{ $owner['name'] }}</strong> <span class="text-secondary">{{ $owner['email'] }}</span>
                    @endif
                </div>
                <div class="d-flex gap-2">
                    @if(empty($owner['missing']))
                        <a href="{{ route('resort-guru-owners.show', ['id' => $owner['id']]) }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-id-card me-1"></i>Open the client</a>
                    @endif
                    <a href="{{ route('resort-guru-store-traffic.index', $keep) }}" class="btn btn-sm btn-light">Every store</a>
                </div>
            </div>
        @endif

        <form method="GET" action="{{ route('resort-guru-store-traffic.index') }}" class="row g-2 align-items-end">
            @foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            @if($filters['owner'])<input type="hidden" name="owner" value="{{ $filters['owner'] }}">@endif
            <div class="col-md-5">
                <label for="stQ" class="form-label small text-dark mb-1">Search</label>
                <input type="search" id="stQ" name="q" value="{{ $filters['q'] }}" maxlength="120" class="form-control form-control-sm" placeholder="Store, town, province, owner's name or email">
            </div>
            <div class="col-md-3">
                <label for="stStatus" class="form-label small text-dark mb-1">Status</label>
                <select id="stStatus" name="status" class="form-select form-select-sm">
                    <option value="">Every status</option>
                    @foreach($statusBadge as $k => [$label])<option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button class="btn btn-sm btn-primary"><i class="bx bx-search me-1"></i>Show</button>
                @if($filters['q'] !== '' || $filters['status'] !== '')
                    <a href="{{ route('resort-guru-store-traffic.index', array_filter(['owner' => $filters['owner'] ?: null]) + $keep) }}" class="btn btn-sm btn-light">Clear</a>
                @endif
            </div>
        </form>
        <div class="st-muted mt-2">{{ \Carbon\Carbon::parse($rg['from'])->format('M j, Y') }} to {{ \Carbon\Carbon::parse($rg['to'])->format('M j, Y') }} · Philippine time</div>
    </div>
</div>

@if($error)
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bx bx-error-circle font-size-20"></i>
        <div class="text-dark"><strong>No numbers from {{ $host }}.</strong> {{ $error }}</div>
    </div>
@endif

@if($result)
    @if(empty($result['ready']))
        <div class="alert alert-info text-dark">The site has no business accounts yet (its business tables are not there).</div>
    @endif

    <div class="row g-3 mb-3">
        @foreach([
            ['Stores', $n($t['stores'] ?? 0), $n($t['published'] ?? 0) . ' live · ' . $n($t['owners'] ?? 0) . ' ' . (($t['owners'] ?? 0) === 1 ? 'owner' : 'owners')],
            ['Page views', $n($t['views'] ?? 0), $n($t['page_views'] ?? 0) . ' counted by the site, one a visit'],
            ['Visitors', $n($t['visitors'] ?? 0), 'different people on these pages'],
            ['Contact taps', $n($t['contacts'] ?? 0), 'call, Messenger, website, directions, email'],
            ['Card shown', $n($t['impressions'] ?? 0), 'on the guides and in the trip builder'],
            ['Card clicks', $n($t['clicks'] ?? 0), ($t['impressions'] ?? 0) ? round(($t['clicks'] ?? 0) / $t['impressions'] * 100, 1) . '% of the times shown' : 'no card shown yet'],
        ] as [$label, $value, $sub])
            <div class="col-xl-2 col-md-4 col-6">
                <div class="card st-kpi mb-0 h-100"><div class="card-body">
                    <div class="st-kpi__label">{{ $label }}</div>
                    <div class="st-kpi__value">{{ $value }}</div>
                    <div class="st-kpi__sub">{{ $sub }}</div>
                </div></div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-body">
            @if(empty($result['rows']))
                <div class="st-empty">
                    <i class="bx bx-store text-secondary" style="font-size: 2.5rem;"></i>
                    <p class="text-dark mt-2 mb-1">No stores found.</p>
                    <small class="text-secondary">{{ $filters['q'] !== '' || $filters['status'] !== '' ? 'Try another search or status.' : 'A store owner adds a business on the site under My businesses; it shows here at once.' }}</small>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle st-table mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-dark" style="min-width: 17rem;"><a href="{{ $sortLink('name') }}">Store{{ $arrow('name') }}</a></th>
                                <th class="text-dark" style="min-width: 11rem;">Owner</th>
                                <th class="text-dark text-end text-nowrap"><a href="{{ $sortLink('views') }}">Page views{{ $arrow('views') }}</a></th>
                                <th class="text-dark text-end"><a href="{{ $sortLink('visitors') }}">Visitors{{ $arrow('visitors') }}</a></th>
                                <th class="text-dark text-end"><a href="{{ $sortLink('avg_s') }}">Time on page{{ $arrow('avg_s') }}</a></th>
                                <th class="text-dark text-end"><a href="{{ $sortLink('contacts') }}">Contact taps{{ $arrow('contacts') }}</a></th>
                                <th class="text-dark text-end"><a href="{{ $sortLink('impressions') }}">Card shown{{ $arrow('impressions') }}</a></th>
                                <th class="text-dark text-end"><a href="{{ $sortLink('clicks') }}">Card clicks{{ $arrow('clicks') }}</a></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($result['rows'] as $s)
                                @php [$sl, $sc] = $statusBadge[$s['status']] ?? [ucfirst($s['status']), 'bg-secondary']; @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('resort-guru-store-traffic.show', ['id' => $s['id']] + $keep) }}" class="text-dark fw-semibold">{{ $s['name'] }}</a>
                                        <span class="badge {{ $sc }} ms-1">{{ $sl }}</span>
                                        <div class="small text-secondary">{{ $s['type'] }}{{ $s['place'] ? ' · ' . $s['place'] : '' }}</div>
                                        <a href="{{ $s['url'] }}" target="_blank" rel="noopener" class="st-path">{{ $s['path'] }}</a>
                                    </td>
                                    <td>
                                        @if($s['owner']['id'])
                                            <a href="{{ route('resort-guru-store-traffic.index', ['owner' => $s['owner']['id']] + $keep) }}" class="text-dark" title="Only this owner's stores">{{ $s['owner']['name'] ?: 'Client #' . $s['owner']['id'] }}</a>
                                            <div class="small text-secondary text-break">{{ $s['owner']['email'] }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end text-dark">{{ $n($s['views']) }}<div class="st-muted">{{ $n($s['page_views']) }} counted</div></td>
                                    <td class="text-end text-dark">{{ $n($s['visitors']) }}</td>
                                    <td class="text-end text-dark text-nowrap">{{ $s['views'] ? $I::dur($s['avg_s']) : '-' }}<div class="st-muted">{{ $s['views'] ? round($s['avg_scroll']) . '% scrolled' : '' }}</div></td>
                                    <td class="text-end text-dark">{{ $n($s['contacts']) }}</td>
                                    <td class="text-end text-dark">{{ $n($s['impressions']) }}</td>
                                    <td class="text-end text-dark">{{ $n($s['clicks']) }}<div class="st-muted">{{ $s['impressions'] ? $s['ctr'] . '%' : '' }}</div></td>
                                    <td class="text-end">
                                        <a href="{{ route('resort-guru-store-traffic.show', ['id' => $s['id']] + $keep) }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bx bx-line-chart me-1"></i>Traffic</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @php $pages = (int) ceil(($result['total'] ?? 0) / max(1, (int) ($result['per'] ?? 50))); $page = (int) ($result['page'] ?? 1); @endphp
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                    <small class="text-secondary">
                        {{ $n($result['total']) }} {{ $result['total'] === 1 ? 'store' : 'stores' }}{{ $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' }}.
                        Page views and visitors are from the site's recording; "counted" is the site's own count, once per visit, without robots or the owner.
                    </small>
                    @if($pages > 1)
                        <nav><ul class="pagination pagination-sm mb-0">
                            <li class="page-item {{ $page <= 1 ? 'disabled' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.index', $base + ['sort' => $sort, 'dir' => $dir, 'page' => $page - 1]) }}">Previous</a></li>
                            @for($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++)
                                <li class="page-item {{ $p === $page ? 'active' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.index', $base + ['sort' => $sort, 'dir' => $dir, 'page' => $p]) }}">{{ $p }}</a></li>
                            @endfor
                            <li class="page-item {{ $page >= $pages ? 'disabled' : '' }}"><a class="page-link" href="{{ route('resort-guru-store-traffic.index', $base + ['sort' => $sort, 'dir' => $dir, 'page' => $page + 1]) }}">Next</a></li>
                        </ul></nav>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endif
@endsection
