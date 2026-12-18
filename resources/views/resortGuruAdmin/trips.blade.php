@extends('layouts.master')

@section('title') TouristGuidePh trips @endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Trips &amp; travelers @endslot
@endcomponent

@if($missing)
    <div class="alert alert-warning">The trip planner tables are not in the shared database yet. Run the TouristGuidePh migrations first.</div>
@else
<div class="row">
    @foreach([['Trips', $stats['trips'], 'bx-map-alt', 'primary'], ['Shared trips', $stats['shared'], 'bx-share-alt', 'success'], ['Travelers', $stats['travelers'], 'bx-walk', 'info'], ['AI plans, 30 days', $stats['ai_runs_30'], 'bx-bulb', 'warning']] as [$label, $value, $icon, $color])
        <div class="col-md-6 col-xl-3">
            <div class="card mini-stats-wid"><div class="card-body"><div class="d-flex">
                <div class="flex-grow-1"><p class="text-muted fw-medium">{{ $label }}</p><h4 class="mb-0">{{ number_format($value) }}</h4></div>
                <div class="avatar-sm rounded-circle bg-{{ $color }} align-self-center mini-stat-icon"><span class="avatar-title rounded-circle bg-{{ $color }}"><i class="bx {{ $icon }} font-size-24"></i></span></div>
            </div></div></div>
        </div>
    @endforeach
</div>

<div class="row">
    <div class="col-xl-8">
        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="card-title mb-0"><i class="bx bx-map-alt me-2"></i>Trips</h5>
                    <form class="d-flex gap-2" method="GET">
                        <input type="search" name="q" value="{{ $q }}" class="form-control form-control-sm" placeholder="Trip, name or email">
                        <button class="btn btn-sm btn-primary">Search</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light"><tr><th>Trip</th><th>Owner</th><th>Days</th><th>Stops</th><th>Plan</th><th>Updated</th></tr></thead>
                        <tbody>
                            @forelse($trips as $t)
                                <tr>
                                    <td>
                                        <strong>{{ $t->title }}</strong>
                                        @if($t->is_public)<a href="{{ $siteUrl }}/trip/{{ $t->share_token }}" target="_blank" class="badge bg-success ms-1">Shared &rarr;</a>@endif
                                    </td>
                                    <td>{{ $t->owner_name }}<div class="text-muted small">{{ $t->owner_email }} · {{ $t->account_type === 'traveler' ? 'traveler' : 'business' }}</div></td>
                                    <td>{{ $t->days }}</td>
                                    <td>{{ $t->items }}</td>
                                    <td><span class="badge bg-light text-dark">{{ $t->plan_source === 'ai' ? 'AI' : ($t->plan_source === 'arranged' ? 'Arranged' : 'Manual') }}</span></td>
                                    <td class="text-muted small">{{ \Carbon\Carbon::parse($t->updated_at)->diffForHumans() }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">No trips yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $trips->links() }}</div>
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title mb-3"><i class="bx bx-map-pin me-2"></i>Most-planned towns</h5>
                <ul class="list-group list-group-flush">
                    @forelse($topPlaces as $p)
                        <li class="list-group-item d-flex justify-content-between px-0"><span>{{ $p->place }}</span><span class="fw-semibold">{{ $p->n }}</span></li>
                    @empty
                        <li class="list-group-item px-0 text-muted">Nothing saved yet.</li>
                    @endforelse
                </ul>
            </div>
        </div>
        <div class="card">
            <div class="card-body">
                <h5 class="card-title mb-3"><i class="bx bx-walk me-2"></i>Newest travelers</h5>
                <ul class="list-group list-group-flush">
                    @forelse($travelers as $tr)
                        <li class="list-group-item px-0"><strong>{{ $tr->name }}</strong><div class="text-muted small">{{ $tr->email }} · {{ \Carbon\Carbon::parse($tr->created_at)->diffForHumans() }}</div></li>
                    @empty
                        <li class="list-group-item px-0 text-muted">No traveler accounts yet.</li>
                    @endforelse
                </ul>
                <p class="text-muted small mt-3 mb-0">AI planner, last 30 days: {{ number_format($stats['ai_runs_30']) }} plans, {{ number_format($stats['ai_tokens_30']) }} tokens. Day-to-day moderation is in the site's own admin at /admin.</p>
            </div>
        </div>
    </div>
</div>
@endif
@endsection
