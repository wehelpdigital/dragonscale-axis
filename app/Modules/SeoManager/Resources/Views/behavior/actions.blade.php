@extends('layouts.master')

@section('title') Visitor behavior: actions · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $d = $res['data'] ?? null;
    $q = fn ($extra = []) => $keep + $extra;
@endphp

@if($d)
    <div class="row g-3 mb-3">
        @if($isTg)
        <div class="col-xl-5">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-1">Trip planner, step by step</h5>
                    <p class="bh-help mb-3">Visits that reached each step. The drop between two steps shows where people give up.</p>
                    @php $f0 = max(1, (int) ($d['funnel'][0]['n'] ?? 0)); $prevN = null; @endphp
                    @foreach($d['funnel'] as $i => $st)
                        @php $pct = round($st['n'] / $f0 * 100); $drop = $prevN ? round(100 - $st['n'] / max(1, $prevN) * 100) : null; @endphp
                        <div class="mb-2">
                            <div class="d-flex justify-content-between small">
                                <span><span class="text-secondary">{{ $i + 1 }}.</span> {{ $st['step'] }}</span>
                                <span><strong>{{ number_format($st['n']) }}</strong>@if($drop !== null && $drop > 0)<span class="text-danger ms-2" title="Lost since the step before">-{{ $drop }}%</span>@endif</span>
                            </div>
                            <div class="bh-bar mt-1" style="height:10px"><span style="width:{{ $pct }}%"></span></div>
                        </div>
                        @php $prevN = $st['n']; @endphp
                    @endforeach
                    @if(($d['funnel'][0]['n'] ?? 0) === 0)<p class="text-secondary small mb-0">Nobody has opened the planner in these dates.</p>@endif
                </div>
            </div>
        </div>
        @endif
        <div class="{{ $isTg ? 'col-xl-7' : 'col-12' }}">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-1">Everything visitors did</h5>
                    <p class="bh-help mb-3">Clicks on the main buttons, forms sent, searches, shares and more. Pick one to see the visits that did it.</p>
                    <div class="table-responsive" style="max-height:420px">
                        <table class="table table-sm bh-table mb-0">
                            <thead class="table-light"><tr><th>Action</th><th class="text-end">Times</th><th class="text-end">Visits</th><th></th></tr></thead>
                            <tbody>
                            @php $tMax = max(1, collect($d['totals'])->max('n')); @endphp
                            @forelse($d['totals'] as $e)
                                <tr>
                                    <td>{{ $I::eventLabel($e['name']) }}<div class="bh-bar mt-1"><span style="width:{{ round($e['n'] / $tMax * 100) }}%"></span></div></td>
                                    <td class="text-end">{{ number_format($e['n']) }}</td>
                                    <td class="text-end">{{ number_format($e['sessions']) }}</td>
                                    <td class="text-end"><a href="{{ route('seo.behavior.visits', $q(['event' => $e['name']])) }}" class="btn btn-sm btn-light">Visits</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-secondary">No actions recorded in these dates.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        @foreach($isTg ? [
            ['searches', 'What people search for', 'Words typed in the site search (kept when the visitor stops typing for a moment).'],
            ['no_results', 'Searches with no results', 'Pages or guides people expect but the site does not have yet.'],
            ['search_picks', 'Search results they opened', 'Which suggestion they picked.'],
        ] : [
            ['searches', 'What people search for', 'Words searched on the site (the search page\'s address: ?q=, ?s= or ?search=).'],
            ['forms', 'Other forms sent', 'Forms that are not a sign-up, sign-in, contact or newsletter form, by their name or id.'],
            ['downloads', 'Files downloaded', 'Links to PDFs, documents, sheets, archives and apps that were clicked.'],
        ] as [$key, $title, $help])
            <div class="col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <h5 class="card-title mb-1">{{ $title }}</h5>
                        <p class="bh-help mb-2">{{ $help }}</p>
                        <div class="table-responsive" style="max-height:360px">
                            <table class="table table-sm bh-table mb-0">
                                <tbody>
                                @forelse($d[$key] ?? [] as $r)
                                    <tr><td class="{{ $key === 'no_results' ? 'text-danger' : 'text-dark' }}">{{ $r['label'] ?: '(empty)' }}</td><td class="text-end text-nowrap">{{ number_format($r['n']) }}<span class="bh-muted"> · {{ $r['sessions'] }} {{ $r['sessions'] == 1 ? 'visit' : 'visits' }}</span></td></tr>
                                @empty
                                    <tr><td class="text-secondary">None yet.</td></tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-6">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    @if($isTg)
                    <h5 class="card-title mb-1">Main buttons, by page</h5>
                    <p class="bh-help mb-2">Where people click "Plan your trip", sign up, save a place or ask about listing their business.</p>
                    @else
                    <h5 class="card-title mb-1">Sign-ups, contacts and forms, by page</h5>
                    <p class="bh-help mb-2">Where people click sign up, sign in or contact (a phone number, an email address), send a form or download a file.</p>
                    @endif
                    <div class="table-responsive" style="max-height:380px">
                        <table class="table table-sm bh-table mb-0">
                            <thead class="table-light"><tr><th>Action</th><th>Page</th><th class="text-end">Times</th></tr></thead>
                            <tbody>
                            @forelse($d['cta'] as $r)
                                <tr>
                                    <td class="text-nowrap">{{ $I::eventLabel($r['name']) }}</td>
                                    <td><a href="{{ route('seo.behavior.page', $q(['path' => $r['path']])) }}" class="bh-path">{{ $r['path'] }}</a></td>
                                    <td class="text-end">{{ number_format($r['n']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-secondary">None yet.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-1">Rage clicks</h5>
                    <p class="bh-help mb-2">Three or more fast clicks on the same spot: usually something that looks clickable but is not, or a button that is slow to answer.</p>
                    <div class="table-responsive" style="max-height:380px">
                        <table class="table table-sm bh-table mb-0">
                            <thead class="table-light"><tr><th>Page</th><th>Element</th><th class="text-end">Times</th><th></th></tr></thead>
                            <tbody>
                            @forelse($d['rage'] as $r)
                                <tr>
                                    <td><span class="bh-path">{{ $r['path'] }}</span></td>
                                    <td>{{ \Illuminate\Support\Str::limit($r['text'] ?: '(no text)', 50) }}<div class="bh-muted text-truncate" style="max-width:240px" title="{{ $r['sel'] }}">{{ $r['sel'] }}</div></td>
                                    <td class="text-end">{{ number_format($r['n']) }}</td>
                                    <td class="text-end"><a href="{{ route('seo.behavior.heatmap', $q(['path' => $r['path']])) }}" class="btn btn-sm btn-light" title="Open the heatmap"><i class="bx bx-target-lock"></i></a></td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-secondary">No rage clicks. Good.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        @foreach(array_merge($isTg ? [
            ['destinations', 'Planner destinations', 'bx-map-pin'],
            ['saved', 'Saved to a trip', 'bx-bookmark'],
            ['map', 'Provinces opened on the map', 'bx-map-alt'],
        ] : [], [
            ['videos', 'Videos played', 'bx-play-circle'],
            ['outbound', 'Links that took people away', 'bx-link-external'],
        ]) as [$key, $title, $icon])
            <div class="col-md-6 col-xl">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <h6 class="mb-2"><i class="bx {{ $icon }} text-primary"></i> {{ $title }}</h6>
                        <ul class="list-unstyled mb-0 small">
                            @forelse($d[$key] ?? [] as $r)
                                <li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span class="text-truncate" title="{{ $r['label'] }}">{{ $r['label'] ?: '(none)' }}</span><strong>{{ number_format($r['n']) }}</strong></li>
                            @empty
                                <li class="text-secondary">None yet.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@endsection
