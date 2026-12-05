@extends('layouts.master')

@section('title') Business Inquiries @endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Business Inquiries @endslot
@endcomponent

<div class="row mb-3 align-items-center">
    <div class="col-lg-8">
        <ul class="nav nav-tabs">
            @foreach(array_merge($statuses, ['all' => ['All', 'dark']]) as $key => [$label, $color])
                <li class="nav-item">
                    <a class="nav-link {{ $status === $key ? 'active' : '' }}" href="{{ route('resort-guru-inquiries.index', array_filter(['status' => $key, 'q' => $q])) }}">
                        {{ $label }} <span class="badge bg-{{ $key === 'all' ? 'secondary' : $color }} ms-1">{{ $counts[$key] ?? 0 }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
    <div class="col-lg-4 mt-3 mt-lg-0">
        <form method="GET" action="{{ route('resort-guru-inquiries.index') }}" class="d-flex gap-2">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="search" name="q" value="{{ $q }}" class="form-control" placeholder="Search name, email, phone, town">
            <button class="btn btn-primary"><i class="bx bx-search"></i></button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <p class="text-muted mb-3">Sent from the "List your business" form on the Tourist Guide PH site. Open one to see the details, set its status and keep notes.</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Business</th>
                        <th>Location</th>
                        <th>Contact</th>
                        <th>Received</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $r)
                        @php [$label, $color] = $statuses[$r->status] ?? [ucfirst($r->status), 'secondary']; @endphp
                        <tr>
                            <td>#{{ $r->id }}</td>
                            <td><strong>{{ $r->business_name }}</strong><br><small class="text-muted">{{ $types[$r->business_type] ?? $r->business_type }}</small></td>
                            <td>{{ $r->town }}@if($r->town && $r->province), @endif{{ $r->province }}</td>
                            <td>{{ $r->contact_name }}<br><small class="text-muted">{{ $r->email }}@if($r->phone) &middot; {{ $r->phone }}@endif</small></td>
                            <td><span title="{{ $r->created_at }}">{{ \Carbon\Carbon::parse($r->created_at)->diffForHumans() }}</span></td>
                            <td><span class="badge bg-{{ $color }}">{{ $label }}</span></td>
                            <td class="text-end"><a href="{{ route('resort-guru-inquiries.show', ['id' => $r->id]) }}" class="btn btn-sm btn-primary"><i class="bx bx-show"></i> Open</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">No {{ $status === 'all' ? '' : strtolower($statuses[$status][0] ?? '') }} inquiries{{ $q !== '' ? ' matching "' . $q . '"' : '' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    </div>
</div>
@endsection
