@extends('layouts.master')

@section('title') Visitor behavior: one visit · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head', ['noRange' => true])

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $d = $res['data'] ?? null;
    $local = fn ($t) => $t ? \Carbon\Carbon::parse($t, 'UTC')->setTimezone('Asia/Manila') : null;
@endphp

@if($d && empty($d['missing']))
    @php
        $s = $d['session'];
        $events = collect($d['events'])->groupBy('view_id');
        $clicks = collect($d['clicks'])->groupBy('view_id');
    @endphp
    <div class="mb-2"><a href="{{ route('seo.behavior.visits', $keep) }}" class="bh-muted"><i class="bx bx-arrow-back"></i> All visits</a></div>
    <div class="row g-3">
        <div class="col-xl-4">
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="card-title mb-3">Visit #{{ $s['id'] }}</h5>
                    <dl class="row mb-0 small">
                        <dt class="col-5 text-secondary fw-normal">Started</dt><dd class="col-7">{{ $local($s['started_at'])->format('M j, Y g:i A') }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Last active</dt><dd class="col-7">{{ $local($s['last_at'])->format('g:i A') }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Visitor</dt><dd class="col-7">#{{ $s['vid'] }} · {{ $s['is_new'] ? 'first visit' : 'returning' }}{{ $s['member'] ? ' · signed in' : '' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Came from</dt><dd class="col-7">{{ $s['source_name'] ? ucfirst($s['source_name']) : ($I::SOURCE_LABELS[$s['source']] ?? $s['source']) }}{{ $s['referrer_host'] ? ' (' . $s['referrer_host'] . ')' : '' }}</dd>
                        @if($s['utm_campaign'] || $s['utm_source'])
                            <dt class="col-5 text-secondary fw-normal">Campaign</dt><dd class="col-7">{{ trim(($s['utm_source'] ?? '') . ' / ' . ($s['utm_medium'] ?? '') . ' / ' . ($s['utm_campaign'] ?? ''), ' /') }}</dd>
                        @endif
                        <dt class="col-5 text-secondary fw-normal">Device</dt><dd class="col-7">{{ ucfirst($s['device']) }} · {{ $s['os'] }} · {{ $s['browser'] }}{{ $s['screen_w'] ? ' · ' . $s['screen_w'] . ' px' : '' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Country, language</dt><dd class="col-7">{{ $s['country'] ?: 'unknown' }} · {{ $s['lang'] ?: 'unknown' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Pages, time</dt><dd class="col-7">{{ $s['views'] }} pages · {{ $I::dur($s['engaged_s']) }} engaged</dd>
                    </dl>
                </div>
            </div>
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="card-title mb-2">This visitor's visits</h5>
                    <ul class="list-unstyled mb-0">
                        @foreach($d['history'] as $h)
                            <li class="py-1 border-bottom small d-flex justify-content-between gap-2 {{ $h['id'] === $s['id'] ? 'fw-semibold' : '' }}">
                                <a href="{{ route('seo.behavior.visit', $keep + ['id' => $h['id']]) }}">{{ $local($h['started_at'])->format('M j, g:i A') }}</a>
                                <span class="text-truncate bh-path">{{ $h['landing_path'] }}</span>
                                <span class="text-nowrap">{{ $h['views'] }} p · {{ $I::dur($h['engaged_s']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>
        <div class="col-xl-8">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title mb-3">What they did, step by step</h5>
                    <ul class="list-unstyled mb-0" style="border-left:2px solid #e3e6ef;margin-left:10px">
                        @foreach($d['views'] as $v)
                            <li class="position-relative ps-4 pb-4">
                                <span class="position-absolute rounded-circle bg-primary" style="left:-8px;top:4px;width:14px;height:14px;border:3px solid #fff;box-shadow:0 0 0 1px #556ee6"></span>
                                <div class="d-flex justify-content-between flex-wrap gap-2">
                                    <div class="min-w-0">
                                        <div class="bh-muted">{{ $local($v['created_at'])->format('g:i:s A') }} · page {{ $v['seq'] }}{{ $v['page_type'] ? ' · ' . ($I::typeLabel($v['page_type'], $isTg)) : '' }}</div>
                                        <a href="{{ route('seo.behavior.page', $keep + ['path' => $v['path']]) }}" class="bh-title">{{ $v['title'] ?: $v['path'] }}</a>
                                        <div class="bh-path">{{ $v['path'] }}</div>
                                    </div>
                                    <div class="text-end small">
                                        <div><i class="bx bx-time-five"></i> {{ $I::dur($v['engaged_s']) }} · <i class="bx bx-move-vertical"></i> {{ $v['scroll_pct'] }}% · <i class="bx bx-pointer"></i> {{ $v['clicks'] }}</div>
                                        <div class="bh-bar mt-1 ms-auto" style="width:140px"><span style="width:{{ $v['scroll_pct'] }}%"></span></div>
                                    </div>
                                </div>
                                @php $secs = collect($v['sections'] ?? [])->filter(fn ($x) => ($x[1] ?? 0) > 0)->sortByDesc(fn ($x) => $x[1])->take(5); @endphp
                                @if($secs->count())
                                    <div class="mt-2 small"><span class="text-secondary">Read most:</span> @foreach($secs as $x)<span class="bh-chip">{{ $x[0] }} · {{ $x[1] }}s</span>@endforeach</div>
                                @endif
                                @foreach($events[$v['id']] ?? [] as $e)
                                    <div class="mt-1 small"><span class="badge bg-primary-subtle text-primary badge-soft-primary" style="font-size:.75rem"><i class="bx bx-bolt-circle"></i> {{ $I::eventLabel($e['name']) }}</span> <span class="text-secondary">{{ $e['label'] }}</span></div>
                                @endforeach
                                @php $cl = collect($clicks[$v['id']] ?? [])->filter(fn ($c) => $c['text'] || $c['href']); @endphp
                                @if($cl->count())
                                    <div class="mt-1 small text-secondary">Clicked:
                                        @foreach($cl->take(12) as $c)<span class="bh-chip {{ $c['rage'] ? 'bg-danger text-white' : '' }}" title="{{ $c['href'] }}">{{ \Illuminate\Support\Str::limit($c['text'] ?: $c['href'], 40) }}</span>@endforeach
                                        @if($cl->count() > 12) +{{ $cl->count() - 12 }} @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>
    </div>
@elseif($d)
    <div class="alert alert-info">That visit is not in the records (visits are kept for 400 days).</div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@endsection
