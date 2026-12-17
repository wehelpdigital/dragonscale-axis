@extends('layouts.master')

@section('title') My writing · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-writing.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') My writing @endslot
    @endcomponent

    {{--
        2026-12-18 (the user: "custom posts are technically saved for learning in the library of the AI
        writer so that it slowly learns and follows how i personally create my posts"): the posts tagged
        Custom in the Scheduler or the Post library, and posts pasted here. The AI reads them (StudioVoice):
        notes on the way of writing, and a few of them as examples each time it writes a caption.
        Built by public/studio-app/js/studio-writing.js.
    --}}
    <div id="studio" class="wr-page">
        <div class="st-bar">
            <div class="st-chips" id="wrBrands" role="group" aria-label="Company">
                <button type="button" class="st-chip is-on" data-brand="" aria-pressed="true">All companies <span class="wr-n" data-n=""></span></button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip wr-brand" data-brand="{{ $b->id }}" aria-pressed="false"><span class="st-brand">@include('studio._brand-logo', ['b' => $b])</span>{{ $b->name }} <span class="wr-n" data-n="{{ $b->id }}"></span></button>
                @endforeach
            </div>
            <div class="push d-flex flex-wrap gap-2 align-items-center">
                <a href="{{ route('studio-scheduler.index') }}" class="btn btn-sm btn-light"><i class="bx bx-calendar me-1"></i>Scheduler</a>
                <a href="{{ route('studio-posts.index') }}" class="btn btn-sm btn-light"><i class="bx bx-library me-1"></i>Post library</a>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <h4 class="card-title mb-0 me-auto"><i class="bx bx-brain text-primary me-1"></i>What the AI learned</h4>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="wrLearn"><i class="bx bx-refresh me-1"></i>Learn again</button>
                        </div>
                        <div id="wrNotes" aria-live="polite"></div>
                        <div class="wr-how mt-3">
                            <b class="text-dark d-block mb-1">How it works</b>
                            <ul class="text-secondary small mb-0 ps-3">
                                <li>Tag a post you wrote <span class="wr-tag"><i class="bx bx-pen"></i>Custom</span> in the Scheduler (Words step) or on a Post library post, or paste one below.</li>
                                <li>Each time the AI writes a caption, it reads up to 4 of them (the same company and platform first) and follows these notes.</li>
                                <li>New posts are read again on their own within about ten minutes, or now with <b>Learn again</b>.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-3"><i class="bx bx-plus-circle text-primary me-1"></i>Add a post you wrote</h4>
                        <form id="wrAdd" autocomplete="off">
                            <div class="row g-2 mb-2">
                                <div class="col-sm-6">
                                    <label for="wrBrand" class="form-label small text-dark mb-1">Company</label>
                                    <select class="form-select form-select-sm" id="wrBrand">
                                        <option value="">Any company</option>
                                        @foreach ($brands as $b)
                                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-6">
                                    <label for="wrPlatform" class="form-label small text-dark mb-1">Written for</label>
                                    <select class="form-select form-select-sm" id="wrPlatform"></select>
                                </div>
                            </div>
                            <label for="wrText" class="form-label small text-dark mb-1">The post</label>
                            <textarea class="form-control" id="wrText" rows="7" maxlength="20000" placeholder="Paste a post you wrote yourself, the way it went out." data-textstyle></textarea>
                            <div class="d-flex align-items-center gap-2 mt-2">
                                <small class="text-secondary me-auto" id="wrCount"></small>
                                <button type="submit" class="btn btn-primary btn-sm" id="wrSave"><i class="bx bx-save me-1"></i>Keep it</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <h4 class="card-title mb-0 me-auto">Posts it learns from <span class="badge bg-light text-dark" id="wrTotal"></span></h4>
                            <div class="sc-search wr-search"><i class="bx bx-search"></i><input type="search" class="form-control form-control-sm" id="wrQ" placeholder="Search" aria-label="Search the posts"></div>
                        </div>
                        <div id="wrList" aria-live="polite"><div class="text-secondary small py-4 text-center"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_WRITING = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-writing']])
@endsection
