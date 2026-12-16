{{-- Visitor Behavior: title, tabs, date range and data source. Expects $tab, $rg, $source, $siteUrl, $canSwitch; optional $res, $noRange. --}}
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Visitor behavior @endslot
@endcomponent

@php
    $bhTabs = [
        'overview' => ['index', 'Overview', 'bx-pie-chart-alt-2'],
        'pages' => ['pages', 'Pages', 'bx-file'],
        'heatmap' => ['heatmap', 'Heatmaps', 'bx-target-lock'],
        'journeys' => ['journeys', 'Journeys', 'bx-git-branch'],
        'visits' => ['visits', 'Visits', 'bx-walk'],
        'actions' => ['actions', 'Actions', 'bx-pointer'],
        'live' => ['live', 'Live', 'bx-broadcast'],
        'search' => ['search', 'Search Console', 'bxl-google'],
        'setup' => ['setup', 'Tracking setup', 'bx-check-shield'],
    ];
    $bhKeep = array_filter(['range' => request('range'), 'from' => request('from'), 'to' => request('to')]);
    $bhHost = parse_url($siteUrl, PHP_URL_HOST) ?: $siteUrl;
    $bhPresets = ['1' => 'Today', '7' => 'Last 7 days', '28' => 'Last 28 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'custom' => 'Custom dates'];
@endphp

<style>
    .bh-tabs .nav-link { padding: .45rem .8rem; font-weight: 500; color: #495057; }
    .bh-tabs .nav-link.active { background: #556ee6; color: #fff; }
    .bh-tabs .nav-link i { margin-right: .3rem; }
    .bh-kpi .card-body { padding: 1rem 1.1rem; }
    .bh-kpi__label { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: #74788d; font-weight: 600; }
    .bh-kpi__value { font-size: 1.45rem; font-weight: 700; color: #343a40; line-height: 1.2; }
    .bh-kpi__sub { font-size: .78rem; color: #74788d; }
    .bh-bar { height: 6px; border-radius: 3px; background: #eef0f7; overflow: hidden; min-width: 60px; }
    .bh-bar > span { display: block; height: 100%; border-radius: 3px; background: #556ee6; }
    .bh-bar--warm > span { background: linear-gradient(90deg, #f1b44c, #f46a6a); }
    .bh-bar--green > span { background: #34c38f; }
    .bh-path { font-family: SFMono-Regular, Consolas, monospace; font-size: .78rem; color: #556ee6; word-break: break-all; }
    .bh-title { font-weight: 600; color: #343a40; }
    .bh-muted { color: #74788d; font-size: .78rem; }
    .bh-score { display: inline-flex; align-items: center; justify-content: center; min-width: 38px; height: 24px; border-radius: 12px; font-weight: 700; font-size: .78rem; color: #fff; }
    .bh-chip { display: inline-block; padding: .12rem .5rem; border-radius: 999px; background: #eef0f7; color: #495057; font-size: .72rem; margin: 0 .2rem .2rem 0; }
    .bh-table td, .bh-table th { vertical-align: middle; }
    .bh-table th a { color: inherit; }
    .bh-help { font-size: .8rem; color: #74788d; }
</style>

<div class="card mb-3">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <ul class="nav nav-pills bh-tabs flex-wrap">
                @foreach($bhTabs as $k => [$route, $label, $icon])
                    <li class="nav-item">
                        <a class="nav-link {{ $tab === $k ? 'active' : '' }}" href="{{ route('resort-guru-behavior.' . $route, $bhKeep) }}"><i class="bx {{ $icon }}"></i>{{ $label }}</a>
                    </li>
                @endforeach
            </ul>
            <div class="d-flex flex-wrap align-items-center gap-2">
                @unless($noRange ?? false)
                    <form method="GET" class="d-flex flex-wrap align-items-center gap-2" data-bh-range>
                        @foreach(request()->except(['range', 'from', 'to', 'page']) as $k => $v)
                            @if(is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                        @endforeach
                        <select name="range" class="form-select form-select-sm" style="width:auto" onchange="var f=this.form,c=this.value==='custom';f.querySelectorAll('[data-bh-custom]').forEach(function(e){e.classList.toggle('d-none',!c)});if(!c){f.querySelectorAll('[data-bh-custom] input').forEach(function(i){i.disabled=true});f.submit();}else{f.querySelectorAll('[data-bh-custom] input').forEach(function(i){i.disabled=false});this.disabled=true;}">
                            @foreach($bhPresets as $k => $label)
                                <option value="{{ $k }}" @selected($rg['range'] === (string) $k)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <span class="d-flex align-items-center gap-1 {{ $rg['range'] === 'custom' ? '' : 'd-none' }}" data-bh-custom>
                            <input type="date" name="from" value="{{ $rg['from'] }}" class="form-control form-control-sm" @disabled($rg['range'] !== 'custom')>
                            <span class="bh-muted">to</span>
                            <input type="date" name="to" value="{{ $rg['to'] }}" class="form-control form-control-sm" @disabled($rg['range'] !== 'custom')>
                            <button class="btn btn-sm btn-primary" onclick="this.form.querySelector('select[name=range]').disabled=true">Apply</button>
                        </span>
                    </form>
                @endunless
                @if($canSwitch)
                    <form method="POST" action="{{ route('resort-guru-behavior.source') }}" class="btn-group btn-group-sm" role="group" aria-label="Data source">
                        @csrf
                        <button name="src" value="local" class="btn {{ $source !== 'live' ? 'btn-dark' : 'btn-outline-dark' }}">Local site</button>
                        <button name="src" value="live" class="btn {{ $source === 'live' ? 'btn-dark' : 'btn-outline-dark' }}">Live site</button>
                    </form>
                @endif
            </div>
        </div>
        <div class="bh-muted mt-2">
            Recorded by <a href="{{ $siteUrl }}" target="_blank" rel="noopener">{{ $bhHost }}</a> itself (no cookies, no IP addresses){{ ($noRange ?? false) ? '' : ' · ' . \Carbon\Carbon::parse($rg['from'])->format('M j, Y') . ' to ' . \Carbon\Carbon::parse($rg['to'])->format('M j, Y') . ' · Philippine time' }}
        </div>
    </div>
</div>

@if(isset($res) && !($res['ok'] ?? false))
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bx bx-error-circle font-size-20"></i>
        <div><strong>No data from {{ $bhHost }}.</strong> {{ $res['error'] ?? 'Unknown error.' }} <a href="{{ route('resort-guru-behavior.setup') }}">Open the tracking setup</a>.</div>
    </div>
@endif
