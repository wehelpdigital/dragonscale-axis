@extends('layouts.master')

@section('title') Clients @endsection

@section('css')
<style>
    .rgc-tabs .nav-link { color: #495057; }
    .rgc-tabs .nav-link.active { font-weight: 600; }
    .rgc-tabs .badge { font-weight: 500; }
    .rgc-table td { vertical-align: middle; }
</style>
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Clients @endslot
@endcomponent

@php
    $roles = \App\Support\RgAccounts::ROLES;
    $roleBadges = \App\Support\RgAccounts::ROLE_BADGES;
    $statusBadges = \App\Support\RgAccounts::STATUS_BADGES;
    $counts = $result['counts'] ?? [];
    $link = fn (array $over) => route('resort-guru-owners.index', array_filter(array_merge(['q' => $filters['q'], 'role' => $filters['role'], 'status' => $filters['status']], $over), fn ($v) => $v !== '' && $v !== null && $v !== 1));
@endphp

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div>
                        <h4 class="card-title mb-1">Clients</h4>
                        <p class="text-secondary small mb-0">
                            The member accounts of <a href="{{ $site }}" target="_blank" rel="noopener" class="text-primary">{{ preg_replace('~^https?://~', '', $site) }}</a>, read from the site itself.
                            Open a client to change their account type: Regular client (the default), Store owner or Admin.
                        </p>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        @if($canSwitch)
                            <form method="POST" action="{{ route('seo.behavior.source') }}" class="btn-group btn-group-sm" role="group" aria-label="Which site">
                                @csrf
                                <button type="submit" name="src" value="local" class="btn {{ $source === 'live' ? 'btn-outline-secondary' : 'btn-secondary' }}">Local</button>
                                <button type="submit" name="src" value="live" class="btn {{ $source === 'live' ? 'btn-secondary' : 'btn-outline-secondary' }}">Live</button>
                            </form>
                        @endif
                        <a href="{{ route('resort-guru-owners.create') }}" class="btn btn-success btn-sm">
                            <i class="bx bx-plus me-1"></i> Add client
                        </a>
                    </div>
                </div>

                @if(session('success'))
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                @endif

                <ul class="nav nav-tabs rgc-tabs mt-3 mb-3">
                    <li class="nav-item">
                        <a class="nav-link {{ $filters['role'] === '' ? 'active' : '' }}" href="{{ $link(['role' => '', 'page' => null]) }}">
                            All <span class="badge bg-light text-dark ms-1">{{ number_format($counts['all'] ?? 0) }}</span>
                        </a>
                    </li>
                    @foreach($roles as $key => $label)
                        <li class="nav-item">
                            <a class="nav-link {{ $filters['role'] === $key ? 'active' : '' }}" href="{{ $link(['role' => $key, 'page' => null]) }}">
                                {{ $label === 'Admin' ? 'Admins' : $label . 's' }} <span class="badge bg-light text-dark ms-1">{{ number_format($counts[$key] ?? 0) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>

                <form method="GET" action="{{ route('resort-guru-owners.index') }}" class="row g-2 align-items-end mb-3">
                    @if($filters['role'] !== '')<input type="hidden" name="role" value="{{ $filters['role'] }}">@endif
                    <div class="col-md-5">
                        <label for="q" class="form-label small text-dark mb-1">Name or email</label>
                        <input type="search" id="q" name="q" value="{{ $filters['q'] }}" class="form-control form-control-sm" placeholder="Search clients">
                    </div>
                    <div class="col-md-3">
                        <label for="statusFilter" class="form-label small text-dark mb-1">Status</label>
                        <select id="statusFilter" name="status" class="form-select form-select-sm">
                            <option value="">Any status</option>
                            @foreach(\App\Support\RgAccounts::STATUSES as $key => $label)
                                <option value="{{ $key }}" {{ $filters['status'] === $key ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 d-flex gap-2">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-search me-1"></i>Search</button>
                        @if($filters['q'] !== '' || $filters['status'] !== '')
                            <a href="{{ $link(['q' => '', 'status' => '', 'page' => null]) }}" class="btn btn-light btn-sm">Clear</a>
                        @endif
                    </div>
                </form>

                @if($error)
                    <div class="alert alert-danger mb-0">
                        <i class="bx bx-error-circle me-1"></i><strong>The site's accounts could not be read.</strong> {{ $error }}
                    </div>
                @elseif(empty($result['accounts']))
                    <div class="text-center py-4">
                        <i class="bx bx-user-x text-secondary" style="font-size: 2.5rem;"></i>
                        <p class="text-dark mt-2 mb-1">No clients found.</p>
                        <small class="text-secondary">{{ $filters['q'] !== '' || $filters['role'] !== '' || $filters['status'] !== '' ? 'Try another search or tab.' : 'Accounts made on the site show here.' }}</small>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle rgc-table mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-dark">Client</th>
                                    <th class="text-dark">Account type</th>
                                    <th class="text-dark">Status</th>
                                    <th class="text-dark text-center">Businesses</th>
                                    <th class="text-dark text-center">Trips</th>
                                    <th class="text-dark">Last sign-in</th>
                                    <th class="text-dark">Joined</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($result['accounts'] as $a)
                                    <tr>
                                        <td>
                                            <a href="{{ route('resort-guru-owners.show', ['id' => $a['id']]) }}" class="text-dark fw-semibold">{{ $a['name'] }}</a>
                                            <div class="small text-secondary">{{ $a['email'] }}@if($a['signupMethod'] === 'google') <i class="bx bxl-google ms-1" title="Signed up with Google"></i>@endif</div>
                                        </td>
                                        <td><span class="badge {{ $roleBadges[$a['role']] ?? 'bg-secondary' }}">{{ $roles[$a['role']] ?? $a['role'] }}</span></td>
                                        <td><span class="badge {{ $statusBadges[$a['status']] ?? 'bg-secondary' }}">{{ ucfirst($a['status']) }}</span></td>
                                        <td class="text-center text-dark">
                                            {{ $a['businesses'] }}
                                            @if($a['businesses'] > 0)<div class="small text-secondary">{{ $a['published'] }} live · <a href="{{ route('resort-guru-store-traffic.index', ['owner' => $a['id']]) }}" class="text-primary" title="Who visits this client's store pages">traffic</a></div>@endif
                                        </td>
                                        <td class="text-center text-dark">{{ $a['trips'] }}</td>
                                        <td class="text-secondary small">{{ \App\Support\RgAccounts::when($a['lastLoginAt'], true) }}</td>
                                        <td class="text-secondary small">{{ $a['createdAt'] ? \Carbon\Carbon::parse($a['createdAt'])->setTimezone('Asia/Manila')->format('M j, Y') : '' }}</td>
                                        <td class="text-end">
                                            <a href="{{ route('resort-guru-owners.show', ['id' => $a['id']]) }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-show me-1"></i>Open</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if(($result['pages'] ?? 1) > 1)
                        @php $page = (int) $result['page']; $pages = (int) $result['pages']; @endphp
                        <div class="d-flex justify-content-between align-items-center mt-3">
                            <small class="text-secondary">{{ number_format($result['total']) }} clients · page {{ $page }} of {{ $pages }}</small>
                            <nav>
                                <ul class="pagination pagination-sm mb-0">
                                    <li class="page-item {{ $page <= 1 ? 'disabled' : '' }}"><a class="page-link" href="{{ $link(['page' => $page - 1]) }}">Previous</a></li>
                                    @for($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++)
                                        <li class="page-item {{ $p === $page ? 'active' : '' }}"><a class="page-link" href="{{ $link(['page' => $p]) }}">{{ $p }}</a></li>
                                    @endfor
                                    <li class="page-item {{ $page >= $pages ? 'disabled' : '' }}"><a class="page-link" href="{{ $link(['page' => $page + 1]) }}">Next</a></li>
                                </ul>
                            </nav>
                        </div>
                    @else
                        <small class="text-secondary d-block mt-3">{{ number_format($result['total']) }} {{ $result['total'] === 1 ? 'client' : 'clients' }}</small>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
