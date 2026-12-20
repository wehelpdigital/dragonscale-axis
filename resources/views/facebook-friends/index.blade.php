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

            <div class="d-flex flex-wrap flex-lg-nowrap align-items-baseline gap-2 mb-3">
                <p class="text-secondary small mb-0">Two divisions find people, each in its own way, with its own batches and flow. One batch of each can run at the same time:
                    they share one daily number of friend requests, the same gaps and days off, and the same cancelling when no answer comes, so together they send no more than one would.</p>
                <small class="text-secondary ms-auto text-nowrap" id="fbfUpdated"></small>
            </div>

            {{-- A part per division, with its own batches --}}
            @foreach ($pageData['sources'] as $key => $division)
                <section class="fbf-division mb-4" aria-labelledby="fbfDivision-{{ $key }}">
                    <div class="fbf-head">
                        <div class="d-flex gap-3">
                            <span class="fbf-division-icon" aria-hidden="true"><i class="bx {{ $division['icon'] }}"></i></span>
                            <div>
                                <h4 id="fbfDivision-{{ $key }}">{{ $division['label'] }}</h4>
                                <p class="text-secondary small">{{ $division['hint'] }}</p>
                            </div>
                        </div>
                        <div class="ms-auto">
                            <button type="button" class="btn btn-primary" data-act="new" data-source="{{ $key }}"><i class="bx bx-plus me-1"></i>New batch</button>
                        </div>
                    </div>
                    <div class="row g-3" id="fbfBatches-{{ $key }}" aria-live="polite">
                        <div class="col-12 text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the batches…</div>
                    </div>
                </section>
            @endforeach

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
<script src="{{ asset('fbf-app/fbf-common.js') }}?v=1.1.0"></script>
<script>window.FBF_PAGE = @json($pageData);</script>
<script src="{{ asset('fbf-app/fbf-batches.js') }}?v=1.1.0"></script>
@endif
@endsection
