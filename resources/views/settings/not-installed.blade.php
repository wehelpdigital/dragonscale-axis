@extends('layouts.master')

@section('title') {{ $title ?? 'Settings' }} @endsection

@section('css')
@include('sales._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') {{ $li ?? 'Settings' }} @endslot
        @slot('title') {{ $title ?? 'Settings' }} @endslot
    @endcomponent

    <div id="so">
        <div class="card"><div class="card-body">
            <div class="text-center py-5">
                <i class="bx bx-data text-secondary" style="font-size: 2.5rem;"></i>
                <p class="text-dark mt-2 mb-1">This page's tables are not installed yet (run the deploy migrations).</p>
                <small class="text-secondary">It fills in once the migration has run on this host.</small>
            </div>
        </div></div>
    </div>
@endsection
