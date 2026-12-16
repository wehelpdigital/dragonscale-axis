@extends('layouts.master')

@section('title') Swipe file · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-swipes.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'installed' => $installed,
        'routes' => $routes,
        'platforms' => $platforms,
        'categories' => $categories,
        'colors' => $colors,
        'agent' => $agent,
        'version' => $version,
        'open' => $open,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Swipe file @endslot
    @endcomponent

    {{-- Posts saved from social sites with the "DS AXIS Swipe File" extension, by category. --}}
    <div id="studio" class="sw-page">
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show text-dark" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>The swipe file is not installed on this server yet (php artisan migrate).</div>
        @else
            <div class="st-bar">
                <div id="swAgent" class="d-flex flex-wrap align-items-center gap-2 small"></div>
                <div class="push d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-light" id="swAddLink"><i class="bx bx-link me-1"></i>Add a link</button>
                    <a class="btn btn-sm btn-primary" href="{{ $routes['download'] }}"><i class="bx bx-download me-1"></i>Download extension</a>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-3 col-lg-4">
                    <div class="card mb-3">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-3"><i class="bx bx-folder me-1"></i>Categories</h5>
                            <div id="swCats" class="sw-cats" role="list"></div>
                            <form id="swCatAdd" class="input-group input-group-sm mt-3" autocomplete="off">
                                <input type="text" class="form-control" id="swCatName" maxlength="60" placeholder="New category, e.g. Hooks" aria-label="New category">
                                <button type="submit" class="btn btn-light"><i class="bx bx-plus"></i><span class="visually-hidden">Add</span></button>
                            </form>
                        </div>
                    </div>

                    <div class="card mb-0" id="swSetup">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-extension me-1"></i>The extension</h5>
                            <p class="small text-secondary mb-2">The <b class="text-dark">DS AXIS Swipe File</b> Chrome extension puts a <b class="text-dark">Save</b> button on posts on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit, Pinterest and Threads.</p>
                            <ol class="st-steps small mb-2">
                                <li><a href="{{ $routes['download'] }}">Download the extension</a> (version {{ $version }}) and unzip it.</li>
                                <li>In Chrome, open <code>chrome://extensions</code>, switch on <b>Developer mode</b>, press <b>Load unpacked</b> and pick the unzipped folder.</li>
                                <li>Press <b data-key-word>Make extension key</b> below. Open the extension (the puzzle icon, then DS AXIS Swipe File), paste the key and press <b>Connect</b>.</li>
                            </ol>
                            <button type="button" class="btn btn-sm btn-light" id="swToken"><i class="bx bx-key me-1"></i><span data-key-word>Make extension key</span></button>
                            <div class="st-copy mt-2 d-none" id="swKeyBox"><code id="swKey"></code><button type="button" class="btn btn-sm btn-light" id="swKeyCopy" aria-label="Copy the key"><i class="bx bx-copy"></i></button></div>
                            <div class="small mt-2" id="swAgentMore"></div>
                            <div class="sw-how small mt-3">
                                <div class="st-sub mb-1">How to save</div>
                                <ul class="mb-0 ps-3 text-dark">
                                    <li>Point at a post: a round <b>Save</b> button shows on its right edge. Pick a category, add a note if you like, then Save. <span class="text-secondary">Shift + click saves straight into the last category.</span></li>
                                    <li><b>Right-click</b> on any post or page &gt; <b>Save to swipe file</b>.</li>
                                    <li><b>Alt + Shift + S</b> saves the post under the mouse.</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-9 col-lg-8">
                    <div class="card mb-0">
                        <div class="card-body">
                            <div class="sw-filters">
                                <div class="sw-search">
                                    <i class="bx bx-search"></i>
                                    <input type="search" class="form-control form-control-sm" id="swSearch" placeholder="Search words, authors, notes" aria-label="Search">
                                </div>
                                <select class="form-select form-select-sm" id="swPlatform" aria-label="Site">
                                    <option value="">Every site</option>
                                    @foreach ($platforms as $key => $p)
                                        <option value="{{ $key }}">{{ $p['label'] }}</option>
                                    @endforeach
                                </select>
                                <select class="form-select form-select-sm" id="swSort" aria-label="Order">
                                    <option value="new">Newest saved first</option>
                                    <option value="old">Oldest saved first</option>
                                    <option value="posted">Newest posted first</option>
                                </select>
                            </div>

                            <div class="sw-bulk" id="swBulk" hidden>
                                <span class="text-dark small"><b id="swBulkN">0</b> picked</span>
                                <select class="form-select form-select-sm" id="swBulkCat" aria-label="Move to"></select>
                                <button type="button" class="btn btn-sm btn-primary" id="swBulkMove"><i class="bx bx-folder-open me-1"></i>Move</button>
                                <button type="button" class="btn btn-sm btn-danger" id="swBulkDelete"><i class="bx bx-trash me-1"></i>Remove</button>
                                <button type="button" class="btn btn-sm btn-light" id="swBulkClear">Clear</button>
                            </div>

                            <div class="sw-summary small text-secondary" id="swSummary" aria-live="polite"></div>
                            <div class="sw-grid" id="swGrid"><div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div></div>
                            <div class="text-center mt-3"><button type="button" class="btn btn-light d-none" id="swMore"><i class="bx bx-chevron-down me-1"></i>Show more</button></div>
                        </div>
                    </div>
                </div>
            </div>
        @endunless
    </div>

    @if ($installed)
        {{-- One save: the whole screenshot, its words, the note and category --}}
        <div class="modal fade st-modal sw-modal" id="swModal" tabindex="-1" aria-labelledby="swModalTitle">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark text-truncate" id="swModalTitle"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="swModalBody"></div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-danger me-auto" id="swModalDelete"><i class="bx bx-trash me-1"></i>Remove</button>
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-primary" id="swModalSave"><i class="bx bx-save me-1"></i>Save</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- A post saved by hand (from a phone, or a site the extension does not read) --}}
        <div class="modal fade st-modal sw-modal" id="swAdd" tabindex="-1" aria-labelledby="swAddTitle">
            <div class="modal-dialog modal-lg">
                <form class="modal-content" id="swAddForm" autocomplete="off" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="swAddTitle"><i class="bx bx-link me-2"></i>Add a link</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="swAddUrl" class="form-label text-dark">The post's address <span class="text-danger">*</span></label>
                            <input type="url" class="form-control" id="swAddUrl" name="url" maxlength="1000" placeholder="https://www.facebook.com/…" required>
                        </div>
                        <div class="mb-3">
                            <label for="swAddTitleIn" class="form-label text-dark">Title</label>
                            <input type="text" class="form-control" id="swAddTitleIn" name="title" maxlength="300" placeholder="Optional">
                        </div>
                        <div class="mb-3">
                            <label for="swAddText" class="form-label text-dark">Its words</label>
                            <textarea class="form-control" id="swAddText" name="text" rows="4" maxlength="20000" placeholder="Optional: paste the post's words, so you can search them"></textarea>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label for="swAddCat" class="form-label text-dark">Category</label>
                                <select class="form-select" id="swAddCat" name="categoryId"></select>
                            </div>
                            <div class="col-md-7">
                                <label for="swAddNote" class="form-label text-dark">Your note</label>
                                <input type="text" class="form-control" id="swAddNote" name="note" maxlength="5000" placeholder="Why it is worth keeping">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="bx bx-bookmark-plus me-1"></i>Add</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- A category: its name, colour, or remove it --}}
        <div class="modal fade st-modal sw-modal" id="swCatModal" tabindex="-1" aria-labelledby="swCatTitle">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="swCatForm" autocomplete="off" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="swCatTitle"><i class="bx bx-folder me-2"></i>Category</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <label for="swCatEditName" class="form-label text-dark">Name</label>
                        <input type="text" class="form-control mb-3" id="swCatEditName" maxlength="60" required>
                        <div class="form-label text-dark">Colour</div>
                        <div class="sw-swatches" id="swCatColors" role="radiogroup" aria-label="Colour"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-danger me-auto" id="swCatDelete"><i class="bx bx-trash me-1"></i>Remove</button>
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@section('script')
<script>window.STUDIO_SWIPES = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-swipes']])
@endsection
