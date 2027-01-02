@extends('layouts.master')

@section('title') AI Event Creator @endsection

@section('css')
@include('vd::partials._css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') AI Event Creator @endslot
    @endcomponent

    <div class="vd">
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start gap-3">
                    <div class="me-auto">
                        <h4 class="card-title mb-1">Set the date and what the event is</h4>
                        <p class="text-dark mb-0">The AI writes the event's page, its Zoom topic and agenda, its Keap emails and the replay email. Building them on the website, in Zoom and in Keap comes next, once their details are set up.</p>
                    </div>
                    <button type="button" class="btn btn-primary" id="vdNewEvent" @disabled(! $installed)><i class="bx bx-plus me-1"></i>New event</button>
                </div>
                <div class="row g-2 mt-3">
                    @foreach (\App\Modules\VetDentistry\Services\Events\EventPlanner::STEPS as $key => $s)
                        <div class="col-sm-6 col-xl-3">
                            <div class="vd-tile">
                                <h5><i class="bx {{ $s['icon'] }}"></i>{{ $loop->iteration }}. {{ $s['label'] }}</h5>
                                <p class="mb-0">{{ $s['about'] }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h4 class="card-title">Coming</h4>
                @if ($upcoming->isEmpty())
                    <div class="vd-empty">
                        <i class="bx bx-calendar-event text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">No event coming.</p>
                        <small class="text-secondary">Press New event to add one.</small>
                    </div>
                @else
                    @include('vd::events._list', ['events' => $upcoming])
                @endif
            </div>
        </div>

        @if ($past->isNotEmpty())
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">Over or canceled</h4>
                @include('vd::events._list', ['events' => $past])
            </div>
        </div>
        @endif
    </div>
@endsection

@section('script')
@include('vd::partials._js')
@include('vd::events._form', ['event' => null])
<script>
    $(function () {
        const modal = new bootstrap.Modal('#vdEventModal');
        $('#vdNewEvent').on('click', function () { modal.show(); });
    });
</script>
@endsection
