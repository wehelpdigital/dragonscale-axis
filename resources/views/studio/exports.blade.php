@extends('layouts.master')

@section('title') Exports · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-exports.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'filters' => $filters,
        'made' => $made,
        'states' => $states,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Exports @endslot
    @endcomponent

    {{-- Every video and photo the Studio finished, newest first: each to watch, download, schedule, or open where it was made. --}}
    <div id="studio" class="ex-page">
        <div class="st-bar">
            <div class="st-chips" id="exBrands" role="group" aria-label="Company">
                <button type="button" class="st-chip{{ $filters['brand'] === '' ? ' is-on' : '' }}" data-brand="">All companies</button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip ex-brand{{ $filters['brand'] === $b->id ? ' is-on' : '' }}" data-brand="{{ $b->id }}">
                        <span class="st-brand">@include('studio._brand-logo', ['b' => $b])</span>{{ $b->name }}
                    </button>
                @endforeach
                <button type="button" class="st-chip{{ $filters['brand'] === 'none' ? ' is-on' : '' }}" data-brand="none">No company</button>
            </div>
            <div class="push d-flex flex-wrap gap-2 align-items-center">
                <a href="{{ route('studio.index') }}" class="btn btn-sm btn-light"><i class="bx bx-film me-1"></i>Create &amp; edit</a>
                <a href="{{ route('studio-scheduler.index') }}" class="btn btn-sm btn-light"><i class="bx bx-calendar me-1"></i>Scheduler</a>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="ex-filters">
                    <div class="st-chips" id="exMade" role="group" aria-label="Made in">
                        <button type="button" class="st-chip{{ $filters['made'] === 'all' ? ' is-on' : '' }}" data-made="all"><i class="bx bx-export me-1"></i>All exports <span class="ex-count" data-count="all"></span></button>
                        @foreach ($made as $key => [$label, $icon])
                            <button type="button" class="st-chip{{ $filters['made'] === $key ? ' is-on' : '' }}" data-made="{{ $key }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }} <span class="ex-count" data-count="{{ $key }}"></span></button>
                        @endforeach
                    </div>
                    <div class="ex-right">
                        <select class="form-select form-select-sm" id="exKind" aria-label="Videos or photos">
                            @foreach (['all' => 'Videos and photos', 'video' => 'Videos', 'image' => 'Photos'] as $key => $label)
                                <option value="{{ $key }}" @selected($filters['kind'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select class="form-select form-select-sm" id="exState" aria-label="Scheduled or not">
                            <option value="all" @selected($filters['state'] === 'all')>Any status</option>
                            @foreach ($states as $key => $label)
                                <option value="{{ $key }}" @selected($filters['state'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="ex-search">
                            <i class="bx bx-search"></i>
                            <input type="search" class="form-control form-control-sm" id="exSearch" value="{{ $filters['q'] }}" placeholder="Search a name or project" aria-label="Search">
                        </div>
                    </div>
                </div>

                <div class="alert alert-info text-dark py-2 d-flex align-items-center gap-2{{ $filters['project'] ? '' : ' d-none' }}" id="exProject">
                    <i class="bx bx-film"></i>
                    <span class="flex-fill">Only the exports of <b>{{ $projectName ?? 'one project' }}</b>.</span>
                    <button type="button" class="btn btn-sm btn-light" id="exProjectAll">Show every export</button>
                </div>

                <div class="ex-summary text-secondary" id="exSummary" aria-live="polite"></div>
                <div class="st-grid ex-grid" id="exList"><div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div></div>
                <div class="text-center mt-3"><button type="button" class="btn btn-light d-none" id="exMore"><i class="bx bx-chevron-down me-1"></i>Show more</button></div>
            </div>
        </div>
    </div>

    {{-- One export: watch it, where it went, download / schedule --}}
    <div class="modal fade st-modal" id="exModal" tabindex="-1" aria-labelledby="exModalTitle">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark text-truncate" id="exModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="exModalBody"></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_EXPORTS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-exports']])
@endsection
