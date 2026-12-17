@extends('layouts.master')

@section('title') SEO Manager @endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') SEO Manager @endslot
        @slot('title') Not installed yet @endslot
    @endcomponent
    <div class="card"><div class="card-body">
        <div class="text-center py-4">
            <i class="bx bx-data text-secondary" style="font-size: 2.5rem;"></i>
            <p class="text-dark mt-2 mb-1">SEO Manager's tables are not on this server yet.</p>
            <small class="text-secondary">Run <code>php artisan migrate</code> (production does it on deploy).</small>
        </div>
    </div></div>
@endsection
