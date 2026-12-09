@extends('layouts.master')

@section('title') AI post maker · Studio @endsection

@section('css')
@include('studio._styles', ['fonts' => true])
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-posts.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-make.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio-posts.index') }}">Post library</a> @endslot
        @slot('title') AI post maker @endslot
    @endcomponent

    {{-- Built by public/studio-app/js/studio-make.js: brief → pick (designs + captions) → edit → every format (+ reel) → saved to the Post library. --}}
    <div id="studio" class="mk-page">
        <div id="mkApp">
            <div class="mk-steps" id="mkSteps"></div>
            <div id="mkBody"><div class="text-dark py-4"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div></div>
        </div>
    </div>

    {{-- Choose a photo from the library --}}
    <div class="modal fade" id="mkPickModal" tabindex="-1" aria-labelledby="mkPickTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="mkPickTitle"><i class="bx bx-image text-primary me-2"></i>Choose a photo</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="search" class="form-control mb-3" id="mkPickSearch" placeholder="Search your photos" aria-label="Search your photos">
                    <div class="pi-pick-grid" id="mkPickGrid"></div>
                    <small class="text-body-secondary d-block mt-2">Upload or make more photos in the <a href="{{ route('studio.index') }}" target="_blank" rel="noopener">Studio library</a>.</small>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>
    window.STUDIO_DESIGN = @json($config);
</script>
@include('studio._scripts', ['files' => ['studio-render', 'studio-calendar', 'studio-design', 'studio-design-blocks', 'studio-design-pack1', 'studio-design-pack2', 'studio-design-pack3', 'studio-design-pack4', 'studio-design-ph', 'studio-design-library', 'studio-music', 'studio-reel', 'studio-make']])
@endsection
