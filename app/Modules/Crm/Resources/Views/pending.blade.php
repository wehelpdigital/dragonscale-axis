@extends('layouts.master')

@section('title') CRM @endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Marketing @endslot
        @slot('title') CRM @endslot
    @endcomponent
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bx bx-data text-secondary" style="font-size: 2.6rem;"></i>
            <p class="text-dark mt-2 mb-1">The CRM's tables are not there yet.</p>
            <small class="text-secondary">They are made by the next deploy (php artisan migrate). Nothing else is needed.</small>
        </div>
    </div>
@endsection
