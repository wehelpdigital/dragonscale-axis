{{--
    One store's Store traffic page: the store, its owner, the owner's other stores, the dates, the Local / Live
    switch and the tabs. Expects $d (the site's store report, or null), $tab, $keep, $rg, $siblings, $site,
    $source, $canSwitch, $error; optional $noRange.
--}}
@php
    $stTabs = \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::TABS;
    $stHost = preg_replace('~^https?://~', '', $site);
    $stStore = $d['store'] ?? null;
    $stStatus = ['published' => ['Live', 'bg-success'], 'draft' => ['Draft', 'bg-warning text-dark'], 'hidden' => ['Hidden', 'bg-danger']];
    $stRange = array_diff_key($keep, ['id' => 1]);
@endphp

@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('li_2') Store traffic @endslot
@slot('li_2_link') {{ route('resort-guru-store-traffic.index', $stRange) }} @endslot
@slot('title') {{ $stStore['name'] ?? (!empty($keep['id']) ? 'Store #' . $keep['id'] : 'One store') }} @endslot
@endcomponent

<div class="mb-2">
    <a href="{{ route('resort-guru-store-traffic.index', $stRange) }}" class="st-muted"><i class="bx bx-arrow-back"></i> Every store</a>
    @if($stStore && $stStore['owner']['id'])
        <span class="st-muted mx-1">·</span>
        <a href="{{ route('resort-guru-store-traffic.index', ['owner' => $stStore['owner']['id']] + $stRange) }}" class="st-muted">{{ $stStore['owner']['name'] ?: 'This owner' }}'s stores</a>
    @endif
</div>

<div class="card mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-2">
            @if($stStore)
                @php [$stSl, $stSc] = $stStatus[$stStore['status']] ?? [ucfirst($stStore['status']), 'bg-secondary']; @endphp
                <div class="d-flex gap-3 align-items-center" style="min-width:0">
                    @if($stStore['cover'])
                        <img src="{{ $stStore['cover'] }}" alt="" class="st-cover" loading="lazy" referrerpolicy="no-referrer">
                    @else
                        <span class="st-cover d-inline-flex align-items-center justify-content-center"><i class="bx bx-store font-size-24 text-secondary"></i></span>
                    @endif
                    <div style="min-width:0">
                        <h4 class="mb-1 text-dark">{{ $stStore['name'] }} <span class="badge {{ $stSc }} align-middle font-size-12">{{ $stSl }}</span></h4>
                        <div class="st-muted">{{ $stStore['type'] }}{{ $stStore['place'] ? ' · ' . $stStore['place'] : '' }} · <a href="{{ $stStore['url'] }}" target="_blank" rel="noopener" class="st-path">{{ $stStore['path'] }}</a></div>
                        <div class="st-muted">
                            Owner:
                            @if($stStore['owner']['id'])
                                <a href="{{ route('resort-guru-owners.show', ['id' => $stStore['owner']['id']]) }}" class="text-primary">{{ $stStore['owner']['name'] ?: 'Client #' . $stStore['owner']['id'] }}</a>
                                {{ $stStore['owner']['email'] ? '· ' . $stStore['owner']['email'] : '' }}
                            @else
                                unknown
                            @endif
                            · {{ $stStore['products'] }} {{ $stStore['products'] === 1 ? 'product' : 'products' }}, {{ $stStore['photos'] }} {{ $stStore['photos'] === 1 ? 'photo' : 'photos' }}
                            @if($stStore['published_at']) · live since {{ \Carbon\Carbon::parse($stStore['published_at'])->setTimezone('Asia/Manila')->format('M j, Y') }} @endif
                        </div>
                        @if($stStore['status'] === 'hidden' && $stStore['hidden_reason'])
                            <div class="st-muted">Hidden: {{ $stStore['hidden_reason'] }}</div>
                        @elseif($stStore['status'] !== 'published')
                            <div class="st-muted">Not live yet: only the owner and the site's admins can open its page, so it gets no visitors.</div>
                        @endif
                    </div>
                </div>
            @else
                <div>
                    <h4 class="mb-1 text-dark">Store traffic</h4>
                    <p class="st-muted mb-0">One store's page on {{ $stHost }}.</p>
                </div>
            @endif
            <div class="d-flex flex-wrap align-items-center gap-2">
                @if(count($siblings) > 1)
                    <form method="GET" action="{{ route('resort-guru-store-traffic.show') }}" class="d-flex align-items-center gap-2" aria-label="The owner's other stores">
                        @foreach(array_diff_key($keep, ['id' => 1]) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                        <input type="hidden" name="tab" value="{{ $tab }}">
                        <select name="id" class="form-select form-select-sm st-site" onchange="this.form.submit()" aria-label="Store">
                            @foreach($siblings as $sib)
                                <option value="{{ $sib['id'] }}" @selected($sib['id'] === ($stStore['id'] ?? 0))>{{ $sib['name'] }}{{ $sib['status'] !== 'published' ? ' (' . ($stStatus[$sib['status']][0] ?? $sib['status']) . ')' : '' }}</option>
                            @endforeach
                        </select>
                        <noscript><button class="btn btn-sm btn-light">Open</button></noscript>
                    </form>
                @endif
                @unless($noRange ?? false)
                    @include('resortGuruAdmin.store-traffic._range', ['action' => url()->current()])
                @endunless
                @if($canSwitch)
                    <form method="POST" action="{{ route('seo.behavior.source') }}" class="btn-group btn-group-sm" role="group" aria-label="Which site">
                        @csrf
                        <button type="submit" name="src" value="local" class="btn {{ $source === 'live' ? 'btn-outline-secondary' : 'btn-secondary' }}">Local</button>
                        <button type="submit" name="src" value="live" class="btn {{ $source === 'live' ? 'btn-secondary' : 'btn-outline-secondary' }}">Live</button>
                    </form>
                @endif
            </div>
        </div>
        @if($stStore)
            <ul class="nav nav-pills st-tabs flex-wrap">
                @foreach($stTabs as $k => [$label, $icon])
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === $k ? 'active' : '' }}" href="{{ route('resort-guru-store-traffic.show', $keep + ['tab' => $k]) }}"><i class="bx {{ $icon }}"></i>{{ $label }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="st-muted mt-2">
            Recorded by <a href="{{ $site }}" target="_blank" rel="noopener">{{ $stHost }}</a> itself (no cookies, no names, no IP addresses: a visitor is a random id kept in their browser)
            {{ ($noRange ?? false) ? '' : ' · ' . \Carbon\Carbon::parse($rg['from'])->format('M j, Y') . ' to ' . \Carbon\Carbon::parse($rg['to'])->format('M j, Y') . ' · Philippine time' }}
        </div>
    </div>
</div>

@if($error)
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bx bx-error-circle font-size-20"></i>
        <div class="text-dark"><strong>{{ $stStore ? 'Not shown.' : 'No numbers from ' . $stHost . '.' }}</strong> {{ $error }}</div>
    </div>
@endif
