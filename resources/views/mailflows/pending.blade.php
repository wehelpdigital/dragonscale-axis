@extends('layouts.master')

@section('title') Email flows - {{ $a['name'] }} @endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') {{ $a['crumb'] }} @endslot
        @slot('title') Email flows @endslot
    @endcomponent
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bx bx-envelope text-secondary" style="font-size: 2.5rem;"></i>
            <p class="text-dark mt-2 mb-1">Email flows are not set up on this server yet.</p>
            <small class="text-secondary">Its tables come with the next deploy (php artisan migrate).</small>
        </div>
    </div>
@endsection
