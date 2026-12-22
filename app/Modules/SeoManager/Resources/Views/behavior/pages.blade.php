@extends('layouts.master')

@section('title') Visitor behavior: pages · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $d = $res['data'] ?? null;
    $score = fn ($s) => $s >= 70 ? '#34c38f' : ($s >= 45 ? '#f1b44c' : '#f46a6a');
    $sortLink = function (string $col, string $label) use ($d) {
        $cur = $d['sort'] ?? 'views'; $dir = $d['dir'] ?? 'desc';
        $next = ($cur === $col && $dir === 'desc') ? 'asc' : 'desc';
        $arrow = $cur === $col ? ($dir === 'desc' ? ' ↓' : ' ↑') : '';
        return '<a href="' . e(request()->fullUrlWithQuery(['sort' => $col, 'dir' => $next, 'page' => null])) . '">' . e($label) . $arrow . '</a>';
    };
@endphp

@if($d)
<div class="card">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end mb-3">
            @foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <input type="hidden" name="sort" value="{{ $d['sort'] }}"><input type="hidden" name="dir" value="{{ $d['dir'] }}">
            <div class="col-md-4">
                <label class="form-label bh-muted mb-1">Find a page</label>
                <input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="Part of the address or title">
            </div>
            <div class="col-md-3">
                <label class="form-label bh-muted mb-1">Kind of page</label>
                <select name="type" class="form-select form-select-sm">
                    <option value="">All pages</option>
                    @foreach($d['types'] as $t)
                        <option value="{{ $t }}" @selected(request('type') === $t)>{{ $I::typeLabel($t, $isTg) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label bh-muted mb-1">At least</label>
                <select name="min" class="form-select form-select-sm">
                    @foreach([1 => '1 view', 5 => '5 views', 20 => '20 views', 100 => '100 views'] as $v => $l)
                        <option value="{{ $v }}" @selected((int) request('min', in_array($d['sort'], ['views', 'visitors'], true) ? 1 : 5) === $v)>{{ $l }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-sm btn-primary">Show</button>
                <a href="{{ route('seo.behavior.pages', $keep) }}" class="btn btn-sm btn-light">Reset</a>
            </div>
        </form>

        <p class="bh-help">
            <strong>{{ number_format($d['total']) }}</strong> pages. Time is engaged time on the page; scroll is how far down people got;
            read means 30+ seconds and half the page; exit is the share of views that ended the visit. Interest (0 to 100) weighs time, scroll and reads.
            Sorting by anything but views leaves out pages with fewer than 5 views unless you change "At least".
        </p>

        <div class="table-responsive">
            <table class="table table-sm table-hover bh-table mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Page</th>
                        <th class="text-end">{!! $sortLink('views', 'Views') !!}</th>
                        <th class="text-end">{!! $sortLink('visitors', 'Visitors') !!}</th>
                        <th class="text-end">{!! $sortLink('avg_s', 'Time') !!}</th>
                        <th style="width:120px">{!! $sortLink('avg_scroll', 'Scroll') !!}</th>
                        <th class="text-end">{!! $sortLink('read_rate', 'Read') !!}</th>
                        <th class="text-end">{!! $sortLink('entries', 'Entries') !!}</th>
                        <th class="text-end">{!! $sortLink('exit_rate', 'Exit') !!}</th>
                        <th class="text-end">{!! $sortLink('clicks_per_view', 'Clicks') !!}</th>
                        <th class="text-center">{!! $sortLink('interest', 'Interest') !!}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @forelse($d['rows'] as $r)
                    <tr>
                        <td style="max-width:360px">
                            <a href="{{ route('seo.behavior.page', $keep + ['path' => $r['path']]) }}" class="bh-title d-block text-truncate">{{ $r['title'] ?: $r['path'] }}</a>
                            <div class="d-flex gap-2 align-items-center"><span class="bh-path text-truncate">{{ $r['path'] }}</span>@if($r['type'])<span class="bh-chip">{{ $I::typeLabel($r['type'], $isTg) }}</span>@endif</div>
                        </td>
                        <td class="text-end">{{ number_format($r['views']) }}</td>
                        <td class="text-end">{{ number_format($r['visitors']) }}</td>
                        <td class="text-end">{{ $I::dur($r['avg_s']) }}</td>
                        <td><div class="d-flex align-items-center gap-2"><div class="bh-bar flex-grow-1"><span style="width:{{ $r['avg_scroll'] }}%"></span></div><span class="bh-muted">{{ round($r['avg_scroll']) }}%</span></div></td>
                        <td class="text-end">{{ $r['read_rate'] }}%</td>
                        <td class="text-end">{{ number_format($r['entries']) }}</td>
                        <td class="text-end">{{ $r['exit_rate'] }}%</td>
                        <td class="text-end">{{ $r['clicks_per_view'] }}</td>
                        <td class="text-center"><span class="bh-score" style="background:{{ $score($r['interest']) }}">{{ $r['interest'] }}</span></td>
                        <td class="text-end text-nowrap">
                            <a href="{{ route('seo.behavior.heatmap', $keep + ['path' => $r['path']]) }}" class="btn btn-sm btn-light" title="Heatmap"><i class="bx bx-target-lock"></i></a>
                            <a href="{{ $siteUrl . $r['path'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-light" title="Open the page"><i class="bx bx-link-external"></i></a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="text-secondary">No pages match.</td></tr>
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
