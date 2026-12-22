@extends('layouts.master')

@section('title') Visitor behavior · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Visitor behavior @endslot
    @endcomponent

    <div class="seo-page" id="seoBehavior">
        @include('seo::_nav', ['active' => 'seo.behavior'])
        <div class="card"><div class="card-body"><div class="seo-empty"><i class="bx bx-mouse"></i><p>Add a website first.</p>
            <small class="text-secondary">Then put its visitor behavior snippet on its pages to see what people read, click and do there.</small>
            <div class="seo-empty-acts mt-3"><a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm"><i class="bx bx-plus"></i>Add a website</a></div></div></div></div>
    </div>
@endsection

@section('script')
@include('seo::_js')
@endsection
