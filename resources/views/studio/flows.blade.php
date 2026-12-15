@extends('layouts.master')

@section('title') Flows · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-flows.css') }}" rel="stylesheet" type="text/css" />
{{-- 2026-12-15: the Reports tab (the shared DS AXIS chart look, then the tab's own bits) --}}
<link href="{{ \App\Services\Studio\StudioStorage::versioned('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-flows-report.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'brandId' => $brandId,
        'days' => $days,
        'platforms' => config('studio.platforms'),
        // the Reports tab: which tab opened, the places in their fixed colour order, the companies in theirs
        'tab' => $tab,
        'reportPlaces' => $reportPlaces,
        'companies' => $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
        // 2026-12-16: each place's colours (its tile, the ink on it, its line on a light / dark page), as on the Scheduler
        'places' => collect(\App\Services\Studio\StudioColors::places())->map(fn ($p) => \Illuminate\Support\Arr::only($p, ['fill', 'ink', 'line', 'lineDark', 'icon'])),
    ];
    $first = $brandId ? ($colors[$brandId] ?? null) : null;
    $vars = fn ($c) => $c ? '--fl-c: ' . $c['color'] . '; --fl-ink: ' . $c['ink'] . '; --fl-deep: ' . $c['deep'] . '; --fl-bright: ' . $c['bright'] . '; --fl-accent: ' . $c['accent'] . ';' : '';
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Flows @endslot
    @endcomponent

    {{-- One moving picture per company: Scheduled → Facebook Page → My profile → Groups → Clicks → Analysis. Every box can be clicked. --}}
    <div id="studio" class="fl-page" style="{{ $vars($first) }}">
        @if ($brands->isEmpty())
            <div class="card"><div class="card-body">
                <div class="st-empty"><i class="bx bx-buildings"></i><p class="text-dark mb-1">No companies yet.</p><small class="text-secondary d-block">Add a company in Studio &gt; Settings, connect its Facebook Page, and its flow shows here.</small><div class="mt-2"><a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-primary"><i class="bx bx-cog me-1"></i>Open Settings</a></div></div>
            </div></div>
        @else
            {{-- 2026-12-15: Flow (the moving picture, the default) and Reports (charts of the results so far). ?tab=reports opens Reports. --}}
            <ul class="nav nav-tabs fr-views mb-3" role="tablist" aria-label="Flows views">
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link{{ $tab === 'flow' ? ' active' : '' }}" id="flViewFlowTab" data-view="flow" role="tab" aria-controls="flViewFlow" aria-selected="{{ $tab === 'flow' ? 'true' : 'false' }}"><i class="bx bx-git-merge me-1"></i>Flow</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link{{ $tab === 'reports' ? ' active' : '' }}" id="flViewReportsTab" data-view="reports" role="tab" aria-controls="flViewReports" aria-selected="{{ $tab === 'reports' ? 'true' : 'false' }}"><i class="bx bx-bar-chart-alt-2 me-1"></i>Reports</button>
                </li>
            </ul>

            <div id="flViewFlow" role="tabpanel" aria-labelledby="flViewFlowTab" @if ($tab !== 'flow') hidden @endif>
            <div class="st-bar fl-top">
                <div class="fl-tabs" id="flTabs" role="tablist" aria-label="Companies">
                    @foreach ($brands as $b)
                        <button type="button" role="tab" class="fl-tab{{ $b->id === $brandId ? ' is-on' : '' }}" aria-selected="{{ $b->id === $brandId ? 'true' : 'false' }}" data-brand="{{ $b->id }}" style="{{ $vars($colors[$b->id] ?? null) }}">
                            <span class="st-brand">@include('studio._brand-logo', ['b' => $b])</span>
                            <span>{{ $b->name }}</span>
                            <span class="fl-tab-badge" hidden></span>
                        </button>
                    @endforeach
                </div>
                <div class="push d-flex flex-wrap gap-2 align-items-center">
                    <div class="st-chips" id="flRange">
                        @foreach ([7 => 'Last 7 days', 30 => '30 days', 90 => '90 days'] as $d => $label)
                            <button type="button" class="st-chip{{ $d === $days ? ' is-on' : '' }}" data-days="{{ $d }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    <small class="text-secondary fl-updated" id="flUpdated"></small>
                    <a href="{{ route('studio-scheduler.index') }}" class="btn btn-sm btn-light"><i class="bx bx-calendar me-1"></i>Scheduler</a>
                    @if ($routes['groups'])<a href="{{ $routes['groups'] }}" class="btn btn-sm btn-light"><i class="bx bx-group me-1"></i>Groups</a>@endif
                    <a href="{{ route('studio-analytics.index') }}" class="btn btn-sm btn-light"><i class="bx bx-bar-chart-alt-2 me-1"></i>Results</a>
                </div>
            </div>

            @unless ($parts['groups'] && $parts['links'])
                <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>Facebook Groups and link tracking are not installed on this server yet (php artisan migrate). The rest of the flow shows below.</div>
            @endunless

            <div class="card fl-card" id="flCard">
                <div class="card-body">
                    <div class="fl-head" id="flHead"></div>
                    <div class="alert alert-warning py-2 d-none fl-banner" id="flBanner"></div>
                    <div class="fl-wrap" id="flWrap">
                        <svg class="fl-lines" id="flLines" aria-hidden="true"></svg>
                        <div class="fl-cols" id="flCols"><div class="fl-skel-set" role="status"><span class="visually-hidden">Loading…</span>@for ($i = 0; $i < 6; $i++)<span class="fl-skel" aria-hidden="true"></span>@endfor</div></div>
                    </div>
                    <div class="fl-detail" id="flDetail" aria-live="polite"></div>
                </div>
            </div>
            </div>

            @include('studio._flows-report')
        @endif
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ \App\Services\Studio\StudioStorage::versioned('axis-charts/axis-charts.js') }}"></script>
<script>window.STUDIO_FLOWS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-flows', 'studio-flows-report']])
@endsection
