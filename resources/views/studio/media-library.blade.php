@extends('layouts.master')

@section('title') Media library · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-media-library.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'filters' => $filters,
        'views' => $views,
        'days' => $days,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Media library @endslot
    @endcomponent

    {{-- Every file with where it is used: clear out what nothing needs any more, one or many at a time. --}}
    <div id="studio" class="ml-page">
        <div class="ml-stats">
            <button type="button" class="ml-stat" data-go="all">
                <span class="ic bg-primary"><i class="bx bx-images"></i></span>
                <span class="t"><small>Your files</small><b id="mlStatFiles">–</b><em id="mlStatBytes"></em></span>
            </button>
            <button type="button" class="ml-stat" data-go="unused">
                <span class="ic bg-success"><i class="bx bx-check-circle"></i></span>
                <span class="t"><small>Not used</small><b id="mlStatUnused">–</b><em id="mlStatUnusedBytes"></em></span>
            </button>
            <button type="button" class="ml-stat" data-go="trash">
                <span class="ic bg-secondary"><i class="bx bx-trash"></i></span>
                <span class="t"><small>Recently deleted</small><b id="mlStatTrash">–</b><em id="mlStatTrashBytes"></em></span>
            </button>
            <div class="ml-links">
                <a href="{{ route('studio-exports.index') }}" class="btn btn-sm btn-light"><i class="bx bx-export me-1"></i>Exports</a>
                <a href="{{ route('studio.index') }}" class="btn btn-sm btn-light"><i class="bx bx-film me-1"></i>Create &amp; edit</a>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="ml-filters">
                    <div class="st-chips" id="mlViews" role="group" aria-label="Which files">
                        @foreach ($views as $key => $label)
                            <button type="button" class="st-chip{{ $filters['view'] === $key ? ' is-on' : '' }}" data-view="{{ $key }}">{{ $label }} <span class="ml-count" data-count="{{ $key }}"></span></button>
                        @endforeach
                    </div>
                    <div class="ml-right">
                        <select class="form-select form-select-sm" id="mlKind" aria-label="Kind">
                            @foreach (['all' => 'Every kind', 'video' => 'Videos', 'image' => 'Photos', 'audio' => 'Music & sounds'] as $key => $label)
                                <option value="{{ $key }}" @selected($filters['kind'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select class="form-select form-select-sm" id="mlSource" aria-label="Where it came from">
                            <option value="all">From anywhere</option>
                            @foreach ($sources as $key => $label)
                                <option value="{{ $key }}" @selected($filters['source'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <select class="form-select form-select-sm" id="mlSort" aria-label="Order">
                            @foreach ($sorts as $key => $label)
                                <option value="{{ $key }}" @selected($filters['sort'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <div class="ml-search">
                            <i class="bx bx-search"></i>
                            <input type="search" class="form-control form-control-sm" id="mlSearch" value="{{ $filters['q'] }}" placeholder="Search names" aria-label="Search">
                        </div>
                    </div>
                </div>

                <div class="ml-note text-dark" data-for="unused"><i class="bx bx-info-circle me-1"></i>Nothing needs these: they are not in a project or design, not in a post that is waiting, a draft or can be retried, not in the Post library and not in Meet. Videos that already went out count as not used: the posts stay up.</div>
                <div class="ml-note text-dark" data-for="trash"><i class="bx bx-info-circle me-1"></i>Deleted files wait here for {{ $days }} days, then they are removed for good. Put one back, or delete it forever now to free the space.</div>

                <div class="ml-bulk" id="mlBulk">
                    <label class="ml-all"><input type="checkbox" class="form-check-input" id="mlAll"> <span>Select all <span id="mlAllN"></span></span></label>
                    <span class="ml-sel text-secondary" id="mlSel"></span>
                    <div class="ml-bulk-acts">
                        <button type="button" class="btn btn-sm btn-danger" data-bulk="delete" disabled><i class="bx bx-trash me-1"></i>Delete</button>
                        <button type="button" class="btn btn-sm btn-success" data-bulk="restore" disabled><i class="bx bx-undo me-1"></i>Put back</button>
                        <button type="button" class="btn btn-sm btn-danger" data-bulk="forever" disabled><i class="bx bx-x-circle me-1"></i>Delete forever</button>
                        <button type="button" class="btn btn-sm btn-light" data-bulk="clear" disabled>Clear</button>
                    </div>
                </div>

                <div class="ml-summary text-secondary" id="mlSummary" aria-live="polite"></div>
                <div class="st-grid ml-grid" id="mlList"><div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div></div>
                <div class="text-center mt-3"><button type="button" class="btn btn-light d-none" id="mlMore"><i class="bx bx-chevron-down me-1"></i>Show more</button></div>
            </div>
        </div>
    </div>

    {{-- One file: see it, where it is used, and what to do with it --}}
    <div class="modal fade st-modal" id="mlModal" tabindex="-1" aria-labelledby="mlModalTitle">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark text-truncate" id="mlModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="mlModalBody"></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_MEDIA_LIBRARY = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-media-library']])
@endsection
