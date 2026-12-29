@extends('layouts.master')

@section('title') One visit · {{ ($d['store']['name'] ?? null) ? $d['store']['name'] . ' · ' : '' }}Store traffic @endsection

@section('css')
@include('resortGuruAdmin.store-traffic._css')
@endsection

@section('content')
@include('resortGuruAdmin.store-traffic._head', ['noRange' => true])

@php
    $I = \App\Support\RgInsights::class;
    $C = \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::class;
    $local = fn ($t) => $t ? \Carbon\Carbon::parse($t, 'UTC')->setTimezone('Asia/Manila') : null;
@endphp

<div class="mb-2"><a href="{{ route('resort-guru-store-traffic.show', $keep + ['tab' => 'visits']) }}" class="st-muted"><i class="bx bx-arrow-back"></i> Every visit to this store</a></div>

@if($visit)
    @php
        $s = $visit['session'];
        $events = collect($visit['events'])->groupBy('view_id');
        $clicks = collect($visit['clicks'])->groupBy('view_id');
        $storePath = $d['store']['path'];
    @endphp
    <div class="row g-3">
        <div class="col-xl-4">
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="card-title mb-3">Visit #{{ $s['id'] }}</h5>
                    <dl class="row mb-0 small">
                        <dt class="col-5 text-secondary fw-normal">Started</dt><dd class="col-7 text-dark">{{ $local($s['started_at'])->format('M j, Y g:i A') }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Last active</dt><dd class="col-7 text-dark">{{ $local($s['last_at'])->format('g:i A') }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Visitor</dt><dd class="col-7 text-dark">#{{ $s['vid'] }} · {{ $s['is_new'] ? 'first visit' : 'back again' }}{{ $s['member'] ? ' · signed in' : '' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Came from</dt><dd class="col-7 text-dark">{{ $s['source_name'] ? ucfirst($s['source_name']) : ($I::SOURCE_LABELS[$s['source']] ?? $s['source']) }}{{ $s['referrer_host'] ? ' (' . $s['referrer_host'] . ')' : '' }}</dd>
                        @if(($s['utm_campaign'] ?? null) || ($s['utm_source'] ?? null))
                            <dt class="col-5 text-secondary fw-normal">Campaign</dt><dd class="col-7 text-dark">{{ trim(($s['utm_source'] ?? '') . ' / ' . ($s['utm_medium'] ?? '') . ' / ' . ($s['utm_campaign'] ?? ''), ' /') }}</dd>
                        @endif
                        <dt class="col-5 text-secondary fw-normal">Device</dt><dd class="col-7 text-dark">{{ $C::DEVICES[$s['device']][0] ?? ucfirst((string) $s['device']) }} · {{ $s['os'] }} · {{ $s['browser'] }}{{ ($s['screen_w'] ?? null) ? ' · ' . $s['screen_w'] . ' px' : '' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Country, language</dt><dd class="col-7 text-dark">{{ $C::countryName($s['country'] ?? null) }} · {{ ($s['lang'] ?? null) ?: 'unknown' }}</dd>
                        <dt class="col-5 text-secondary fw-normal">Pages, time</dt><dd class="col-7 text-dark">{{ $s['views'] }} {{ $s['views'] === 1 ? 'page' : 'pages' }} · {{ $I::dur($s['engaged_s']) }} engaged</dd>
                    </dl>
                    <p class="st-help mt-3 mb-0">No name, email or IP address is kept: #{{ $s['vid'] }} is a random id the site keeps in this visitor's browser, so their visits on the same browser are linked.</p>
                </div>
            </div>
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="card-title mb-2">This visitor's visits</h5>
                    <ul class="st-list">
                        @foreach($visit['history'] as $h)
                            <li class="d-flex justify-content-between gap-2 {{ $h['id'] === $s['id'] ? 'fw-semibold' : '' }}">
                                <a href="{{ route('resort-guru-store-traffic.visit', $keep + ['visit' => $h['id']]) }}" class="text-nowrap">{{ $local($h['started_at'])->format('M j, g:i A') }}</a>
                                <span class="text-truncate st-path">{{ $h['landing_path'] }}</span>
                                <span class="text-nowrap">{{ $h['views'] }} p · {{ $I::dur($h['engaged_s']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="st-help mt-2 mb-0">A visit that did not open this store's page says so when opened.</p>
                </div>
            </div>
        </div>
        <div class="col-xl-8">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title mb-3">What they did, step by step</h5>
                    <ul class="list-unstyled mb-0" style="border-left:2px solid #e3e6ef;margin-left:10px">
                        @foreach($visit['views'] as $v)
                            @php $here = $v['path'] === $storePath; @endphp
                            <li class="position-relative ps-4 pb-4">
                                <span class="position-absolute rounded-circle {{ $here ? 'bg-success' : 'bg-primary' }}" style="left:-8px;top:4px;width:14px;height:14px;border:3px solid #fff;box-shadow:0 0 0 1px {{ $here ? '#34c38f' : '#556ee6' }}"></span>
                                <div class="d-flex justify-content-between flex-wrap gap-2 {{ $here ? 'p-2 rounded' : '' }}" @if($here) style="background:#eefaf4" @endif>
                                    <div style="min-width:0">
                                        <div class="st-muted">{{ $local($v['created_at'])->format('g:i:s A') }} · page {{ $v['seq'] }}{{ $here ? ' · this store' : '' }}</div>
                                        <a href="{{ $site . $v['path'] }}" target="_blank" rel="noopener" class="fw-semibold text-dark">{{ $v['title'] ?: $v['path'] }}</a>
                                        <div class="st-path">{{ $v['path'] }}</div>
                                    </div>
                                    <div class="text-end small text-dark">
                                        <div><i class="bx bx-time-five"></i> {{ $I::dur($v['engaged_s']) }} · <i class="bx bx-move-vertical"></i> {{ $v['scroll_pct'] }}% · <i class="bx bx-pointer"></i> {{ $v['clicks'] }}</div>
                                        <div class="st-bar mt-1 ms-auto" style="width:140px"><span style="width:{{ (int) $v['scroll_pct'] }}%"></span></div>
                                    </div>
                                </div>
                                @php $secs = collect($v['sections'] ?? [])->filter(fn ($x) => ($x[1] ?? 0) > 0)->sortByDesc(fn ($x) => $x[1])->take(5); @endphp
                                @if($secs->count())
                                    <div class="mt-2 small"><span class="text-secondary">Read most:</span> @foreach($secs as $x)<span class="st-chip">{{ $x[0] }} · {{ $x[1] }}s</span>@endforeach</div>
                                @endif
                                @foreach($events[$v['id']] ?? [] as $e)
                                    <div class="mt-1 small"><span class="badge bg-primary-subtle text-primary" style="font-size:.75rem"><i class="bx bx-bolt-circle"></i> {{ $I::EVENT_LABELS[$e['name']] ?? ucfirst(str_replace('_', ' ', $e['name'])) }}</span> <span class="text-secondary">{{ $e['label'] }}</span></div>
                                @endforeach
                                @php $cl = collect($clicks[$v['id']] ?? [])->filter(fn ($c) => $c['text'] || $c['href']); @endphp
                                @if($cl->count())
                                    <div class="mt-1 small text-secondary">Clicked:
                                        @foreach($cl->take(12) as $c)<span class="st-chip {{ $c['rage'] ? 'bg-danger text-white' : '' }}" title="{{ $c['href'] }}">{{ \Illuminate\Support\Str::limit($c['text'] ?: $c['href'], 40) }}</span>@endforeach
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
@endif
@endsection
