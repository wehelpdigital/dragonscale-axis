@extends('layouts.master')

@section('title') Logs · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-logs.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'brand' => $brandId,
        'type' => $type,
        'status' => $status,
        'days' => $days,
        'q' => $q,
    ];
    $types = ['all' => ['All', 'bx-list-ul'], 'post' => ['Posts', 'bx-calendar-event'], 'profile' => ['My profile', 'bx-user-circle'], 'group' => ['Groups', 'bx-group']];
    if (! $parts['profile']) {
        unset($types['profile']);
    }
    if (! $parts['groups']) {
        unset($types['group']);
    }
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Logs @endslot
    @endcomponent

    {{-- Every post on every platform, every share to my profile and every share into a group, newest first. A row opens to show where it is posted. --}}
    <div id="studio" class="lg-page">
        <div class="st-bar">
            <div class="st-chips" id="lgBrands" role="group" aria-label="Company">
                <button type="button" class="st-chip{{ $brandId ? '' : ' is-on' }}" data-brand="">All companies</button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip lg-brand{{ $brandId === $b->id ? ' is-on' : '' }}" data-brand="{{ $b->id }}">
                        <span class="st-brand">@include('studio._brand-logo', ['b' => $b])</span>{{ $b->name }}
                    </button>
                @endforeach
            </div>
            <div class="push d-flex flex-wrap gap-2 align-items-center">
                <a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-light"><i class="bx bx-git-branch me-1"></i>Flows</a>
                <a href="{{ route('studio-scheduler.index') }}" class="btn btn-sm btn-light"><i class="bx bx-calendar me-1"></i>Scheduler</a>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="lg-filters">
                    <div class="st-chips" id="lgTypes" role="group" aria-label="What">
                        @foreach ($types as $key => [$label, $icon])
                            <button type="button" class="st-chip{{ $type === $key ? ' is-on' : '' }}" data-type="{{ $key }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }} <span class="lg-count" data-count="{{ $key }}"></span></button>
                        @endforeach
                    </div>
                    <div class="lg-right">
                        <select class="form-select form-select-sm" id="lgStatus" aria-label="Status">
                            @foreach (['all' => 'Any status', 'done' => 'Went out', 'upcoming' => 'On its way', 'problem' => 'Needs a look'] as $key => $label)
                                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select class="form-select form-select-sm" id="lgDays" aria-label="Time">
                            @foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 12 months'] as $d => $label)
                                <option value="{{ $d }}" @selected($days === $d)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="lg-search">
                            <i class="bx bx-search"></i>
                            <input type="search" class="form-control form-control-sm" id="lgSearch" value="{{ $q }}" placeholder="Search words or a group" aria-label="Search">
                        </div>
                    </div>
                </div>

                @unless ($parts['groups'])
                    <div class="alert alert-warning text-dark py-2"><i class="bx bx-info-circle me-1"></i>Facebook Groups are not installed on this server yet (php artisan migrate). Posts and profile shares show below.</div>
                @endunless

                <div class="lg-summary text-secondary" id="lgSummary" aria-live="polite"></div>
                <div class="lg-list" id="lgList"><div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div></div>
                <div class="text-center mt-3"><button type="button" class="btn btn-light d-none" id="lgMore"><i class="bx bx-chevron-down me-1"></i>Show more</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_LOGS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-logs']])
@endsection
