@extends('layouts.master')

@section('title') LinkedIn {{ $page }} @endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') {{ $page }} @endslot
    @endcomponent

    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bx bxl-linkedin-square text-secondary" style="font-size: 3rem;"></i>
            <h5 class="text-dark mt-3">The LinkedIn module is not installed on this server yet</h5>
            <p class="text-secondary mb-0">Its tables are made by the migration <code>2026_11_28_100000_create_linkedin_module_tables</code> (<code>php artisan migrate</code>).</p>
        </div>
    </div>
@endsection
