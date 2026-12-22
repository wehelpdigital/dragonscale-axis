@extends('layouts.master')

@section('title') Visitor behavior: journeys · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $d = $res['data'] ?? null;
    $link = fn ($p) => '<a class="bh-path" href="' . e(route('seo.behavior.page', $keep + ['path' => $p])) . '">' . e($p) . '</a>';
@endphp

@if($d)
<div class="row g-3 mb-3">
    <div class="col-xl-7">
        <div class="card h-100 mb-0"><div class="card-body">
            <h5 class="card-title mb-1">Most common paths through the site</h5>
            <p class="bh-help mb-3">The first pages of each visit, in order (up to four). A single page means the visit ended there.</p>
            @php $maxJ = max(1, $d['journeys'][0]['n'] ?? 1); @endphp
            @forelse($d['journeys'] as $j)
                <div class="mb-2 pb-2 border-bottom">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            @foreach($j['steps'] as $i => $s)
                                @if($i)<i class="bx bx-right-arrow-alt text-secondary"></i>@endif
                                <a href="{{ route('seo.behavior.page', $keep + ['path' => $s]) }}" class="bh-chip bh-path" style="background:#eef1ff">{{ $s }}</a>
                            @endforeach
                        </div>
                        <span class="fw-semibold text-nowrap">{{ number_format($j['n']) }}</span>
                    </div>
                    <div class="bh-bar mt-1"><span style="width:{{ round($j['n'] / $maxJ * 100) }}%"></span></div>
                </div>
            @empty
                <p class="text-secondary mb-0">No visits in these dates yet.</p>
            @endforelse
        </div></div>
    </div>
    <div class="col-xl-5">
        <div class="card h-100 mb-0"><div class="card-body">
            <h5 class="card-title mb-1">From one page to the next</h5>
            <p class="bh-help mb-2">The clicks between pages people make most.</p>
            <div class="table-responsive">
                <table class="table table-sm bh-table mb-0">
                    <thead class="table-light"><tr><th>From</th><th></th><th>To</th><th class="text-end">Times</th></tr></thead>
                    <tbody>
                    @forelse($d['transitions'] as $t)
                        <tr>
                            <td style="max-width:170px" class="text-truncate">{!! $link($t['a']) !!}</td>
                            <td><i class="bx bx-right-arrow-alt text-secondary"></i></td>
                            <td style="max-width:170px" class="text-truncate">{!! $link($t['b']) !!}</td>
                            <td class="text-end">{{ number_format($t['n']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-secondary">Nobody went past the first page yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div></div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <div class="card h-100 mb-0"><div class="card-body">
            <h5 class="card-title mb-1">Where visits start</h5>
            <p class="bh-help mb-2">Bounce: the visit was that page only, under 10 seconds.</p>
            <table class="table table-sm bh-table mb-0">
                <thead class="table-light"><tr><th>Landing page</th><th class="text-end">Visits</th><th class="text-end">Pages a visit</th><th class="text-end">Time a visit</th><th class="text-end">Bounce</th></tr></thead>
                <tbody>
                @forelse($d['landing'] as $l)
                    <tr>
                        <td style="max-width:260px" class="text-truncate">{!! $link($l['path']) !!}</td>
                        <td class="text-end">{{ number_format($l['sessions']) }}</td>
                        <td class="text-end">{{ $l['pages'] }}</td>
                        <td class="text-end">{{ \App\Modules\SeoManager\Services\Behavior\SiteBehavior::dur($l['avg_s']) }}</td>
                        <td class="text-end">{{ $l['bounce'] }}%</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-secondary">No visits yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div></div>
    </div>
    <div class="col-xl-6">
        <div class="card h-100 mb-0"><div class="card-body">
            <h5 class="card-title mb-1">Where visits end</h5>
            <p class="bh-help mb-2">Exit rate: the share of the page's views that were the last of the visit. A high rate on a page meant to lead on ({{ $isTg ? 'a guide, the planner' : 'a guide, a sign-up or contact page' }}) is worth a look.</p>
            <table class="table table-sm bh-table mb-0">
                <thead class="table-light"><tr><th>Last page</th><th class="text-end">Exits</th><th class="text-end">Views</th><th class="text-end">Exit rate</th></tr></thead>
                <tbody>
                @forelse($d['exits'] as $x)
                    <tr>
                        <td style="max-width:260px" class="text-truncate">{!! $link($x['path']) !!}</td>
                        <td class="text-end">{{ number_format($x['exits']) }}</td>
                        <td class="text-end">{{ number_format($x['views']) }}</td>
                        <td class="text-end">{{ $x['rate'] }}%</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-secondary">No visits yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div></div>
    </div>
</div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@endsection
