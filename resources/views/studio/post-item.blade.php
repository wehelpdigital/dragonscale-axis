@extends('layouts.master')

@section('title') {{ $post->title }} · Post library · Studio @endsection

@section('css')
@include('studio._styles', ['fonts' => true])
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-posts.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio-posts.index', ['brand' => $post->brandId]) }}">Post library</a> @endslot
        @slot('title') {{ $post->brand?->name }} post @endslot
    @endcomponent

    {{-- Built by public/studio-app/js/studio-post-item.js: the files are drawn like the Post designer (studio-design-library.js). --}}
    <div id="studio" class="pi-page">
        <div class="pi-top">
            <a href="{{ route('studio-posts.index', ['brand' => $post->brandId]) }}" class="btn btn-light btn-sm"><i class="bx bx-arrow-back me-1"></i>{{ $post->brand?->name }} posts</a>
            <input type="text" class="form-control pi-title" id="piTitle" maxlength="150" aria-label="Post title (only you see it)">
            <select class="form-select w-auto" id="piPillar" aria-label="Pillar"></select>
            <span class="pi-occasion" id="piOccasion" hidden></span>
            {{-- 2026-12-18: "Custom" (the admin wrote it): its captions go to Studio > My writing, for the AI writer to learn from --}}
            <button type="button" class="btn btn-light pi-custom" id="piCustom" aria-pressed="false" title="You wrote it: its captions go to My writing, and the AI writer learns your way of writing from them"><i class="bx bx-pen me-1"></i>Custom</button>
            <button type="button" class="btn btn-primary" id="piSave"><i class="bx bx-save me-1"></i>Save</button>
            <div class="dropdown">
                <button type="button" class="btn btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More"><i class="bx bx-dots-horizontal-rounded"></i></button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><button type="button" class="dropdown-item" id="piDuplicate"><i class="bx bx-copy me-2"></i>Duplicate</button></li>
                    <li><button type="button" class="dropdown-item text-danger" id="piDelete"><i class="bx bx-trash me-2"></i>Delete</button></li>
                </ul>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <h4 class="card-title mb-0 me-auto">Files and captions</h4>
                            {{-- 2026-12-14: a picture post, or words only (the captions go out with no picture) --}}
                            <div class="btn-group btn-group-sm" role="radiogroup" aria-label="What the post shows" id="piFormat">
                                <input type="radio" class="btn-check" name="piFormat" id="piFormatPicture" value="picture"><label class="btn btn-outline-primary" for="piFormatPicture"><i class="bx bx-image me-1"></i>Picture</label>
                                <input type="radio" class="btn-check" name="piFormat" id="piFormatWords" value="words"><label class="btn btn-outline-primary" for="piFormatWords"><i class="bx bx-text me-1"></i>Text only</label>
                            </div>
                            <label class="text-secondary small" for="piTemplate">Layout</label>
                            <select class="form-select form-select-sm w-auto" id="piTemplate"></select>
                            <div class="dropdown">
                                <button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-plus me-1"></i>File</button>
                                <ul class="dropdown-menu dropdown-menu-end" id="piAddFile"></ul>
                            </div>
                        </div>
                        <div id="piFiles"></div>
                    </div>
                </div>

                {{-- 2026-12-09: the post's design, moving, as a 9:16 reel (studio-reel.js) --}}
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <h4 class="card-title mb-0 me-auto"><i class="bx bx-movie-play text-primary me-1"></i>Reel</h4>
                            <button type="button" class="btn btn-sm btn-primary" id="piReelMake"><i class="bx bx-movie-play me-1"></i>Make a reel</button>
                        </div>
                        <div id="piReel"></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title">On the picture</h4>
                        <p class="pi-hint mb-3">Short, so a stranger scrolling gets it in two seconds. Put <b>*one phrase*</b> of the headline in asterisks: it takes the company's highlight colour.</p>
                        <div id="piWords"></div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title">Photo</h4>
                        <div id="piPhoto"></div>
                    </div>
                </div>

                <div class="card" id="schedule">
                    <div class="card-body">
                        <h4 class="card-title mb-1">Schedule</h4>
                        <p class="pi-hint mb-3">Each picture is drawn and saved to your Studio library, then the Scheduler opens with this post's pictures, reel and captions ready: you pick where it goes (any company), where it gets shared, and when. A CC BY photo's or track's credit is added at the end of each caption.</p>
                        <div id="piSchedule"></div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title">Why this post</h4>
                        <div class="mb-3">
                            <label class="form-label" for="piThinking">The thinking behind it</label>
                            <textarea class="form-control" id="piThinking" rows="5" maxlength="4000"></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="piSources">Sources <small class="text-body-secondary">(one address a line)</small></label>
                            <textarea class="form-control" id="piSources" rows="3"></textarea>
                            <div class="pi-sources small mt-1" id="piSourceLinks"></div>
                        </div>
                        <div>
                            <label class="form-label" for="piAlt">Photo description <small class="text-body-secondary">(for people who cannot see it)</small></label>
                            <input type="text" class="form-control" id="piAlt" maxlength="300">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Choose a photo from the library --}}
    <div class="modal fade" id="piPickModal" tabindex="-1" aria-labelledby="piPickTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="piPickTitle"><i class="bx bx-image text-primary me-2"></i><span id="piPickWhat">Choose a photo</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="search" class="form-control mb-3" id="piPickSearch" placeholder="Search your photos" aria-label="Search your photos">
                    <div class="pi-pick-grid" id="piPickGrid"></div>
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
@include('studio._scripts', ['files' => ['studio-render', 'studio-calendar', 'studio-design', 'studio-design-blocks', 'studio-design-pack1', 'studio-design-pack2', 'studio-design-pack3', 'studio-design-pack4', 'studio-design-ph', 'studio-design-library', 'studio-music', 'studio-reel', 'studio-post-item']])
@endsection
