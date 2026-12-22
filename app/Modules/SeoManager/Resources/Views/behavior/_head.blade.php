{{--
    SEO Manager > Visitor behavior: title, SEO Manager's page links, the website picker, the tabs, the date range
    and (TouristGuide.ph off production) the Local / Live switch. Expects $tab, $rg, $site, $groups, $isTg, $source,
    $siteUrl, $canSwitch, $keep, $seenAt; optional $res, $noRange.
--}}
@component('components.breadcrumb')
@slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
@slot('title') Visitor behavior @endslot
@endcomponent

@include('seo::_nav', ['active' => 'seo.behavior'])

@php
    $bhTabs = [
        'overview' => ['Overview', 'bx-pie-chart-alt-2'],
        'pages' => ['Pages', 'bx-file'],
        'heatmap' => ['Heatmaps', 'bx-target-lock'],
        'journeys' => ['Journeys', 'bx-git-branch'],
        'visits' => ['Visits', 'bx-walk'],
        'actions' => ['Actions', 'bx-pointer'],
        'live' => ['Live', 'bx-broadcast'],
        'search' => ['Search Console', 'bxl-google'],
        'setup' => ['Tracking setup', 'bx-check-shield'],
    ];
    $bhRoutes = \App\Modules\SeoManager\Http\Controllers\BehaviorController::TABS;
    $bhHost = parse_url($siteUrl, PHP_URL_HOST) ?: $siteUrl;
    $bhPresets = ['1' => 'Today', '7' => 'Last 7 days', '28' => 'Last 28 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'custom' => 'Custom dates'];
    // the picker opens the same tab for the other website (one page / one visit open their lists: $tab is pages / visits there)
    $bhPickRoute = $bhRoutes[$tab] ?? 'seo.behavior';
    $bhRangeKeep = array_diff_key($keep, ['siteId' => 1]);
@endphp

<style>
    .bh-tabs .nav-link { padding: .45rem .8rem; font-weight: 500; color: #495057; }
    .bh-tabs .nav-link.active { background: #556ee6; color: #fff; }
    .bh-tabs .nav-link i { margin-right: .3rem; }
    .bh-kpi .card-body { padding: 1rem 1.1rem; }
    .bh-kpi__label { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: #555b6d; font-weight: 600; }
    .bh-kpi__value { font-size: 1.45rem; font-weight: 700; color: #343a40; line-height: 1.2; }
    .bh-kpi__sub { font-size: .78rem; color: #555b6d; }
    .bh-bar { height: 6px; border-radius: 3px; background: #eef0f7; overflow: hidden; min-width: 60px; }
    .bh-bar > span { display: block; height: 100%; border-radius: 3px; background: #556ee6; }
    .bh-bar--warm > span { background: linear-gradient(90deg, #f1b44c, #f46a6a); }
    .bh-bar--green > span { background: #34c38f; }
    .bh-path { font-family: SFMono-Regular, Consolas, monospace; font-size: .78rem; color: #3b5bdb; word-break: break-all; }
    .bh-title { font-weight: 600; color: #343a40; }
    .bh-muted { color: #555b6d; font-size: .78rem; }
    .bh-score { display: inline-flex; align-items: center; justify-content: center; min-width: 38px; height: 24px; border-radius: 12px; font-weight: 700; font-size: .78rem; color: #fff; }
    .bh-chip { display: inline-block; padding: .12rem .5rem; border-radius: 999px; background: #eef0f7; color: #495057; font-size: .72rem; margin: 0 .2rem .2rem 0; }
    .bh-table td, .bh-table th { vertical-align: middle; }
    .bh-table th a { color: inherit; }
    .bh-help { font-size: .8rem; color: #555b6d; }
    .bh-site { min-width: 220px; max-width: 100%; }
</style>

<div class="card mb-3">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <form method="GET" action="{{ route($bhPickRoute) }}" class="d-flex flex-wrap align-items-center gap-2" aria-label="Which website">
                @foreach($bhRangeKeep as $k => $v)
                    <input type="hidden" name="{{ $k }}" value="{{ $v }}">
                @endforeach
                <label class="small text-secondary mb-0" for="bhSite">Website</label>
                <select name="siteId" id="bhSite" class="form-select form-select-sm bh-site" onchange="this.form.submit()">
                    @foreach($groups as $company => $list)
                        <optgroup label="{{ $company }}">
                            @foreach($list as $s)
                                <option value="{{ $s->id }}" @selected($s->id === $site->id)>{{ $s->name ?: $s->host }} · {{ $s->host }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <noscript><button class="btn btn-sm btn-light">Open</button></noscript>
            </form>
            <div class="d-flex flex-wrap align-items-center gap-2">
                @unless($noRange ?? false)
                    <form method="GET" class="d-flex flex-wrap align-items-center gap-2" data-bh-range>
                        @foreach(request()->except(['range', 'from', 'to', 'page', 'siteId']) as $k => $v)
                            @if(is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                        @endforeach
                        <input type="hidden" name="siteId" value="{{ $site->id }}">
                        <select name="range" class="form-select form-select-sm" style="width:auto" aria-label="Dates" onchange="var f=this.form,c=this.value==='custom';f.querySelectorAll('[data-bh-custom]').forEach(function(e){e.classList.toggle('d-none',!c)});if(!c){f.querySelectorAll('[data-bh-custom] input').forEach(function(i){i.disabled=true});f.submit();}else{f.querySelectorAll('[data-bh-custom] input').forEach(function(i){i.disabled=false});this.disabled=true;}">
                            @foreach($bhPresets as $k => $label)
                                <option value="{{ $k }}" @selected($rg['range'] === (string) $k)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <span class="d-flex align-items-center gap-1 {{ $rg['range'] === 'custom' ? '' : 'd-none' }}" data-bh-custom>
                            <input type="date" name="from" value="{{ $rg['from'] }}" class="form-control form-control-sm" aria-label="From" @disabled($rg['range'] !== 'custom')>
                            <span class="bh-muted">to</span>
                            <input type="date" name="to" value="{{ $rg['to'] }}" class="form-control form-control-sm" aria-label="To" @disabled($rg['range'] !== 'custom')>
                            <button class="btn btn-sm btn-primary" onclick="this.form.querySelector('select[name=range]').disabled=true">Apply</button>
                        </span>
                    </form>
                @endunless
                @if($canSwitch)
                    <form method="POST" action="{{ route('seo.behavior.source') }}" class="btn-group btn-group-sm" role="group" aria-label="Data source">
                        @csrf
                        <input type="hidden" name="siteId" value="{{ $site->id }}">
                        <button name="src" value="local" class="btn {{ $source !== 'live' ? 'btn-dark' : 'btn-outline-dark' }}">Local site</button>
                        <button name="src" value="live" class="btn {{ $source === 'live' ? 'btn-dark' : 'btn-outline-dark' }}">Live site</button>
                    </form>
                @endif
            </div>
        </div>
        <ul class="nav nav-pills bh-tabs flex-wrap">
            @foreach($bhTabs as $k => [$label, $icon])
                <li class="nav-item">
                    <a class="nav-link {{ $tab === $k ? 'active' : '' }}" href="{{ route($bhRoutes[$k], $keep) }}"><i class="bx {{ $icon }}"></i>{{ $label }}</a>
                </li>
            @endforeach
        </ul>
        <div class="bh-muted mt-2">
            @if($isTg)
                Recorded by <a href="{{ $siteUrl }}" target="_blank" rel="noopener">{{ $bhHost }}</a> itself (no cookies, no IP addresses)
            @else
                Recorded by DS AXIS's snippet on <a href="{{ $siteUrl }}" target="_blank" rel="noopener">{{ $bhHost }}</a> (no cookies, no IP addresses)
                · @if($seenAt) last visit seen {{ $seenAt->diffForHumans() }} @else <a href="{{ route('seo.behavior.setup', $keep) }}">not recording yet: add the snippet</a> @endif
            @endif
            {{ ($noRange ?? false) ? '' : ' · ' . \Carbon\Carbon::parse($rg['from'])->format('M j, Y') . ' to ' . \Carbon\Carbon::parse($rg['to'])->format('M j, Y') . ' · Philippine time' }}
        </div>
    </div>
</div>

@if(isset($res) && !($res['ok'] ?? false))
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bx bx-error-circle font-size-20"></i>
        <div class="text-dark"><strong>No data for {{ $bhHost }}.</strong> {{ $res['error'] ?? 'Unknown error.' }} <a href="{{ route('seo.behavior.setup', $keep) }}">Open the tracking setup</a>.</div>
    </div>
@endif
