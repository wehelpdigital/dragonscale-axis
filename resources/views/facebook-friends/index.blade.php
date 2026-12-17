@extends('layouts.master')

@section('title') Friend finder · Facebook @endsection

@section('css')
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder @endslot
    @endcomponent

    <div class="fbf">
        @include('facebook-friends._top')

        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @if ($installed)
            {{-- What runs now, today's numbers, the extension and the AI --}}
            @include('facebook-friends._status')

            <div class="fbf-head">
                <div>
                    <h4>Batches</h4>
                    <p class="text-secondary small">A batch is a set of groups to search, who to look for and a goal. Make one, run it, and follow it on its own page. One runs at a time.</p>
                </div>
                <div class="ms-auto d-flex align-items-center gap-2">
                    <small class="text-secondary" id="fbfUpdated"></small>
                    <button type="button" class="btn btn-primary" id="fbfNew"><i class="bx bx-plus me-1"></i>New batch</button>
                </div>
            </div>

            <div class="row g-3 mb-4" id="fbfBatches" aria-live="polite">
                <div class="col-12 text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the batches…</div>
            </div>

            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-3">Lately</h5>
                    <ul class="fbf-log" id="fbfLog"></ul>
                </div>
            </div>

            @include('facebook-friends._batch-form')
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ asset('fbf-app/fbf-common.js') }}?v=1.0.0"></script>
<script>window.FBF_PAGE = @json($pageData);</script>
<script src="{{ asset('fbf-app/fbf-batches.js') }}?v=1.0.1"></script>
@endif
@endsection
