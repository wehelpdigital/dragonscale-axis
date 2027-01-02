@extends('layouts.master')

@section('title') Veterinary Dentistry @endsection

@section('css')
@include('vd::partials._css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Dashboard @endslot
    @endcomponent

    <div class="vd">
        <div class="vd-hero d-flex align-items-center gap-3">
            <img src="{{ URL::asset('images/ventures/vetdentistry.svg') }}" alt="" width="48" height="48">
            <div>
                <h4>{{ $company }}</h4>
                <p>Group posts, the website's SEO, email support, events and ClassMarker rosters, in one place.</p>
            </div>
        </div>

        @if (empty($cards))
            <div class="card"><div class="card-body vd-empty">
                <i class="bx bx-lock-alt text-secondary"></i>
                <p class="text-dark mt-2 mb-1">No part of Veterinary Dentistry is open to your account yet.</p>
                <small class="text-secondary">An admin can tick them for you on Admin Users.</small>
            </div></div>
        @endif

        <div class="row g-3">
            @isset($cards['poster'])
            <div class="col-md-6 col-xl-4">
                <div class="vd-tile">
                    <h5><i class="bx bx-group"></i>Studio &amp; Group Poster</h5>
                    <p>Design posts, keep them in the library, and post or schedule them into the Facebook groups you pick, through the Sharer extension.</p>
                    <div class="d-flex gap-4 mb-3">
                        <div><div class="vd-num">{{ $cards['poster']['scheduled'] }}</div><div class="vd-label">posts waiting</div></div>
                        <div><div class="vd-num">{{ $cards['poster']['groups'] }}</div><div class="vd-label">groups to post in</div></div>
                    </div>
                    <a href="{{ route('vd.poster') }}" class="btn btn-primary btn-sm vd-go align-self-start"><i class="bx bx-right-arrow-alt me-1"></i>Open the Group Poster</a>
                </div>
            </div>
            @endisset

            @isset($cards['seo'])
            <div class="col-md-6 col-xl-4">
                <div class="vd-tile">
                    <h5><i class="bx bx-search-alt"></i>SEO Manager</h5>
                    <p>The main WordPress website: the AI scans it and its traffic, makes batches of fixes, changes the pages you approve through the plugin, and shows what the fixes did.</p>
                    <p class="mb-3">
                        @if (! $cards['seo']['site'])
                            <span class="badge bg-warning text-dark">No website yet</span>
                        @elseif ($cards['seo']['site']->status !== 'connected')
                            <span class="badge bg-warning text-dark">Plugin not connected</span>
                        @elseif (! $cards['seo']['seo'])
                            <span class="badge bg-info text-white">Not in SEO Manager yet</span>
                        @else
                            <span class="badge bg-success">In SEO Manager</span>
                        @endif
                    </p>
                    <a href="{{ route('vd.seo') }}" class="btn btn-primary btn-sm vd-go align-self-start"><i class="bx bx-right-arrow-alt me-1"></i>Open SEO</a>
                </div>
            </div>
            @endisset

            @isset($cards['support'])
            <div class="col-md-6 col-xl-4">
                <div class="vd-tile">
                    <h5><i class="bx bx-support"></i>Email support</h5>
                    <p>The support mailbox as tickets: the AI writes the answer from Keap and the course site, and nothing goes to a customer before you approve it.</p>
                    @if ($cards['support']['waiting'] !== null)
                        <div class="mb-3"><div class="vd-num">{{ $cards['support']['waiting'] }}</div><div class="vd-label">tickets waiting for an answer</div></div>
                    @endif
                    @if (Route::has('vd-support.index'))
                        <a href="{{ route('vd-support.index') }}" class="btn btn-primary btn-sm vd-go align-self-start"><i class="bx bx-right-arrow-alt me-1"></i>Open the tickets</a>
                    @endif
                </div>
            </div>
            @endisset

            @isset($cards['events'])
            <div class="col-md-6 col-xl-4">
                <div class="vd-tile">
                    <h5><i class="bx bx-calendar-event"></i>AI Event Creator</h5>
                    <p>Set the date and what the event is: its page, the Zoom meeting, the Keap flow, and the numbers and the replay after it.</p>
                    @if ($cards['events']['next'])
                        <p class="mb-3"><span class="text-secondary">Next:</span> <strong class="text-dark">{{ $cards['events']['next']->title }}</strong>, {{ $cards['events']['next']->startsAt?->format('M j, Y g:i A') }}</p>
                    @endif
                    @if (Route::has('vd-events.index'))
                        <a href="{{ route('vd-events.index') }}" class="btn btn-primary btn-sm vd-go align-self-start"><i class="bx bx-right-arrow-alt me-1"></i>Open the events</a>
                    @endif
                </div>
            </div>
            @endisset

            @isset($cards['classmarker'])
            <div class="col-md-6 col-xl-4">
                <div class="vd-tile">
                    <h5><i class="bx bx-spreadsheet"></i>ClassMarker</h5>
                    <p>Each month's RACE CE roster per course from the ClassMarker results, checked and ready to download.</p>
                    @if (Route::has('vd-classmarker.index'))
                        <a href="{{ route('vd-classmarker.index') }}" class="btn btn-primary btn-sm vd-go align-self-start"><i class="bx bx-right-arrow-alt me-1"></i>Open ClassMarker</a>
                    @endif
                </div>
            </div>
            @endisset
        </div>

        @if (\App\Support\ModuleAccess::canAny(['vd.seo', 'vd.support']))
        <div class="card mt-4">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <h4 class="card-title mb-0">WordPress sites</h4>
                    <a href="{{ route('vd-wordpress.index') }}" class="btn btn-light btn-sm ms-auto"><i class="bx bxl-wordpress me-1"></i>Manage</a>
                </div>
                @if ($sites->isEmpty())
                    <p class="text-dark mb-1">No WordPress site is connected yet.</p>
                    <small class="text-secondary">Add the main website (for SEO) and the course site (for course access in support), then install their plugins.</small>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th class="text-dark">Site</th><th class="text-dark">Which</th><th class="text-dark">Plugin</th><th class="text-dark">Last seen</th></tr></thead>
                            <tbody>
                            @foreach ($sites as $s)
                                <tr>
                                    <td><strong class="text-dark">{{ $s->name }}</strong><br><small class="text-secondary">{{ $s->url }}</small></td>
                                    <td class="text-dark">{{ \App\Modules\VetDentistry\Models\VdWpSite::ROLES[$s->role] ?? $s->role }}</td>
                                    <td>@if ($s->status === 'connected')<span class="badge bg-success">Connected</span>@elseif ($s->status === 'error')<span class="badge bg-danger">Not answering</span>@else<span class="badge bg-warning text-dark">Not connected</span>@endif</td>
                                    <td class="text-secondary">{{ \App\Modules\VetDentistry\Services\WordPress\WpSites::ago($s->lastSeenAt) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
        @endif
    </div>
@endsection
