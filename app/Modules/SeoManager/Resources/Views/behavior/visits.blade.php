@extends('layouts.master')

@section('title') Visitor behavior: visits · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $d = $res['data'] ?? null;
    $devIcon = ['mobile' => 'bx-mobile', 'tablet' => 'bx-tab', 'desktop' => 'bx-desktop'];
@endphp

@if($d)
<div class="card">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end mb-3">
            @foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <div class="col-md-2">
                <label class="form-label bh-muted mb-1">Source</label>
                <select name="source" class="form-select form-select-sm">
                    <option value="">Any</option>
                    @foreach($I::SOURCE_LABELS as $k => $l)<option value="{{ $k }}" @selected(request('source') === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label bh-muted mb-1">Device</label>
                <select name="device" class="form-select form-select-sm">
                    <option value="">Any</option>
                    @foreach(['desktop' => 'Desktop', 'tablet' => 'Tablet', 'mobile' => 'Phone'] as $k => $l)<option value="{{ $k }}" @selected(request('device') === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label bh-muted mb-1">Saw this page</label>
                <input name="path" value="{{ request('path') }}" class="form-control form-control-sm" placeholder="/page-address">
            </div>
            <div class="col-md-2">
                <label class="form-label bh-muted mb-1">Did this</label>
                <select name="event" class="form-select form-select-sm">
                    <option value="">Anything</option>
                    @foreach($I::EVENT_LABELS as $k => $l)<option value="{{ $k }}" @selected(request('event') === $k)>{{ $l }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label bh-muted mb-1">Country</label>
                <input name="country" value="{{ request('country') }}" maxlength="2" class="form-control form-control-sm" placeholder="PH">
            </div>
            <div class="col-md-1">
                <label class="form-label bh-muted mb-1">Pages</label>
                <select name="min_views" class="form-select form-select-sm">
                    <option value="">Any</option>
                    @foreach([2, 3, 5, 10] as $v)<option value="{{ $v }}" @selected((int) request('min_views') === $v)>{{ $v }}+</option>@endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2 align-items-center">
                <div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="returning" value="1" id="bhRet" @checked(request('returning'))><label class="form-check-label small" for="bhRet">Returning</label></div>
                <button class="btn btn-sm btn-primary">Show</button>
                <a href="{{ route('seo.behavior.visits', $keep) }}" class="btn btn-sm btn-light">Reset</a>
            </div>
        </form>

        <p class="bh-help"><strong>{{ number_format($d['total']) }}</strong> visits, newest first. Each visitor is a random id kept in their browser: no names, emails or IP addresses.</p>

        <div class="table-responsive">
            <table class="table table-sm table-hover bh-table mb-0">
                <thead class="table-light"><tr><th>Started</th><th>Visitor</th><th>Came from</th><th>Device</th><th>Pages they saw</th><th class="text-end">Time</th><th class="text-end">Actions</th><th></th></tr></thead>
                <tbody>
                @forelse($d['rows'] as $s)
                    @php $started = \Carbon\Carbon::parse($s['started_at'], 'UTC')->setTimezone('Asia/Manila'); @endphp
                    <tr>
                        <td class="text-nowrap">{{ $started->format('M j, g:i A') }}<div class="bh-muted">{{ $started->diffForHumans() }}</div></td>
                        <td class="text-nowrap"><span class="badge {{ $s['is_new'] ? 'bg-info text-white' : 'bg-success' }}">{{ $s['is_new'] ? 'New' : 'Returning' }}</span>@if($s['member'])<span class="badge bg-warning text-dark ms-1">Member</span>@endif<div class="bh-muted">#{{ $s['vid'] }}{{ $s['country'] ? ' · ' . $s['country'] : '' }}</div></td>
                        <td>{{ $s['source_name'] ? ucfirst($s['source_name']) : ($I::SOURCE_LABELS[$s['source']] ?? $s['source']) }}<div class="bh-muted">{{ $s['utm_campaign'] ?: ($I::SOURCE_LABELS[$s['source']] ?? '') }}</div></td>
                        <td class="text-nowrap"><i class="bx {{ $devIcon[$s['device']] ?? 'bx-devices' }}"></i> {{ $s['os'] }}<div class="bh-muted">{{ $s['browser'] }}</div></td>
                        <td style="max-width:380px">
                            @foreach($s['paths'] as $i => $p)@if($i)<i class="bx bx-chevron-right text-secondary"></i>@endif<span class="bh-chip bh-path">{{ $p }}</span>@endforeach
                            @if($s['views'] > count($s['paths']))<span class="bh-muted">+{{ $s['views'] - count($s['paths']) }} more</span>@endif
                        </td>
                        <td class="text-end">{{ $I::dur($s['engaged_s']) }}</td>
                        <td class="text-end">{{ $s['events'] }}</td>
                        <td class="text-end"><a href="{{ route('seo.behavior.visit', $keep + ['id' => $s['id']]) }}" class="btn btn-sm btn-light">Replay</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-secondary">No visits match.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @php $pages = (int) ceil($d['total'] / max(1, $d['per'])); @endphp
        @if($pages > 1)
            <nav class="mt-3"><ul class="pagination pagination-sm mb-0 flex-wrap">
                @for($i = max(1, $d['page'] - 4); $i <= min($pages, $d['page'] + 4); $i++)
                    <li class="page-item {{ $i === $d['page'] ? 'active' : '' }}"><a class="page-link" href="{{ request()->fullUrlWithQuery(['page' => $i]) }}">{{ $i }}</a></li>
                @endfor
            </ul></nav>
        @endif
    </div>
</div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@endsection
