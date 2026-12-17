@extends('layouts.master')

@section('title') Drafts · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-drafts.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Drafts @endslot
    @endcomponent

    {{--
        2026-12-18 (the user: "add a feature to save a post to drafts in the new post and have a module to go
        back to those"): the posts kept with "Save to drafts" in the Scheduler's New post, finished or not.
        One card per post (one made for several companies is one card), what it still needs, Continue
        (the composer again, /studio-scheduler?draft=) and Delete. Built by public/studio-app/js/studio-drafts.js.
    --}}
    <div id="studio" class="dr-page">
        <div class="st-bar">
            <div class="st-chips" id="drBrands" role="group" aria-label="Company">
                <button type="button" class="st-chip dr-brand is-on" data-brand="" aria-pressed="true">All companies <span class="dr-n" data-n=""></span></button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip dr-brand" data-brand="{{ $b->id }}" aria-pressed="false"><span class="st-brand">@include('studio._brand-logo', ['b' => $b])</span>{{ $b->name }} <span class="dr-n" data-n="{{ $b->id }}"></span></button>
                @endforeach
            </div>
            <div class="push d-flex flex-wrap gap-2 align-items-center">
                <div class="dr-search"><i class="bx bx-search" aria-hidden="true"></i><input type="search" class="form-control form-control-sm" id="drQ" placeholder="Search the drafts" aria-label="Search the drafts"></div>
                <select class="form-select form-select-sm dr-sort" id="drSort" aria-label="Order">
                    <option value="saved">Last saved first</option>
                    <option value="oldest">Oldest first</option>
                </select>
                <a href="{{ route('studio-scheduler.index') }}" class="btn btn-sm btn-light"><i class="bx bx-calendar me-1"></i>Scheduler</a>
                <a href="{{ route('studio-scheduler.index') }}?new=1" class="btn btn-sm btn-primary"><i class="bx bx-plus me-1"></i>New post</a>
            </div>
        </div>

        <p class="text-secondary small mb-3">Posts kept with <b class="text-dark">Save to drafts</b> in the Scheduler's New post, finished or not. <b class="text-dark">Continue</b> opens one where you left it, to finish and schedule it.</p>

        <div class="row g-3" id="drList" aria-live="polite">
            <div class="col-12 text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the drafts…</div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_DRAFTS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-drafts']])
@endsection
