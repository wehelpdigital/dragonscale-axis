@extends('layouts.master')

@section('title') Post library · Studio @endsection

@section('css')
@include('studio._styles', ['fonts' => true])
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-posts.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Post library @endslot
    @endcomponent

    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    {{-- Built by public/studio-app/js/studio-posts.js (the previews are drawn like the Post designer: studio-design-library.js). --}}
    <div id="studio" class="pl-page">
        @if (empty($config['companies']) || count($config['companies']) === 0)
            <div class="card"><div class="card-body">
                <div class="st-empty"><i class="bx bx-buildings"></i><p class="text-dark mb-1">No companies yet.</p><small class="text-secondary d-block">Add a company in Studio &gt; Settings and its posts show here.</small></div>
            </div></div>
        @else
            <div class="card">
                <div class="card-body">
                    <div class="pl-head">
                        <div>
                            <h4 class="card-title mb-1">Posts by company and pillar</h4>
                            <p class="text-secondary mb-0 small">Every post is a small project: the words on the picture, a free photo, and a file for each platform with its own caption. Open one to edit it, change its design, and schedule it.</p>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            <button type="button" class="btn btn-light btn-sm" id="plPillarsBtn"><i class="bx bx-purchase-tag me-1"></i>Pillars</button>
                            <a class="btn btn-success btn-sm" id="plMakeBtn" href="{{ route('studio-make.index') }}"><i class="bx bxs-magic-wand me-1"></i>Make a post with AI</a>
                            <button type="button" class="btn btn-primary btn-sm" id="plNewBtn"><i class="bx bx-plus me-1"></i>New post</button>
                        </div>
                    </div>

                    <div class="pl-tabs" id="plTabs" role="tablist" aria-label="Companies"></div>

                    <div id="plStarter"></div>
                    <div id="plPhotos"></div>

                    <div class="pl-pillars" id="plPillars" role="tablist" aria-label="Pillars"></div>

                    <div class="st-bar pl-filters">
                        <div class="input-group input-group-sm pl-search">
                            <span class="input-group-text"><i class="bx bx-search"></i></span>
                            <input type="search" class="form-control" id="plSearch" placeholder="Search titles and words" aria-label="Search posts">
                        </div>
                        <div class="st-chips" id="plFilter">
                            <button type="button" class="st-chip is-on" data-filter="all">All</button>
                            <button type="button" class="st-chip" data-filter="new">Not scheduled yet</button>
                            <button type="button" class="st-chip" data-filter="scheduled">Scheduled</button>
                            <button type="button" class="st-chip" data-filter="edited">Edited designs</button>
                        </div>
                        <small class="text-secondary ms-auto" id="plTotal"></small>
                    </div>

                    <div class="pl-grid" id="plGrid"></div>
                    <div class="text-center mt-3"><button type="button" class="btn btn-light" id="plMore" hidden><i class="bx bx-chevron-down me-1"></i>Show more</button></div>
                </div>
            </div>
        @endif
    </div>

    {{-- New post --}}
    <div class="modal fade" id="plNewModal" tabindex="-1" aria-labelledby="plNewTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="plNewTitle"><i class="bx bx-plus-circle text-primary me-2"></i>New post</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="plNewBrand">Company <span class="text-danger">*</span></label>
                        <select class="form-select" id="plNewBrand"></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="plNewPillar">Pillar <span class="text-danger">*</span></label>
                        <select class="form-select" id="plNewPillar"></select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="plNewHead">Headline on the picture</label>
                        <input type="text" class="form-control" id="plNewHead" maxlength="240" placeholder="Put *one phrase* in asterisks to highlight it">
                        <small class="text-body-secondary">For a quote post, type the quote. You can change everything after.</small>
                    </div>
                    <div>
                        <span class="form-label d-block">Files</span>
                        <div class="d-flex flex-wrap gap-3" id="plNewPlatforms"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="plNewGo"><i class="bx bx-check me-1"></i>Create</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Pillars --}}
    <div class="modal fade" id="plPillarModal" tabindex="-1" aria-labelledby="plPillarTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="plPillarTitle"><i class="bx bx-purchase-tag text-primary me-2"></i>Pillars</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-secondary small">The kinds of posts you make. They are shared by every company. A pillar with posts under it cannot be deleted.</p>
                    <div id="plPillarList"></div>
                    <div class="pl-pillar-row pl-pillar-add mt-3">
                        <input type="color" class="form-control form-control-color" id="plPillarColor" value="#556ee6" aria-label="Colour of the new pillar">
                        <input type="text" class="form-control" id="plPillarName" maxlength="60" placeholder="New pillar, e.g. Behind the scenes" aria-label="Name of the new pillar">
                        <button type="button" class="btn btn-primary" id="plPillarAdd"><i class="bx bx-plus me-1"></i>Add</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>
    window.STUDIO_DESIGN = @json($config);
</script>
@include('studio._scripts', ['files' => ['studio-render', 'studio-calendar', 'studio-design', 'studio-design-blocks', 'studio-design-pack1', 'studio-design-pack2', 'studio-design-pack3', 'studio-design-pack4', 'studio-design-ph', 'studio-design-library', 'studio-posts']])
@endsection
