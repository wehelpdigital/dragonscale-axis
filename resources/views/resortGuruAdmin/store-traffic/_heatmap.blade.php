{{--
    One store, Heatmaps: the store's page (or a guide its card is on) in a frame with ?_hm=1; the site's own
    rg-bh-heat.js draws the clicks, the scroll reach or the reading time sent into it. Expects $d, $keep, $paths,
    $path, $device, $mode. The script is _heatmap-js.
--}}
@php
    $devices = \App\Http\Controllers\resortGuruAdmin\RgStoreTrafficController::DEVICES;
    $modes = ['clicks' => ['Clicks', 'bx-pointer', 'Where people clicked or tapped. Red is where most clicks landed; white rings are rage clicks.'],
              'scroll' => ['Scroll', 'bx-move-vertical', 'How many visitors saw each part of the page. Red: nearly everyone; blue: few got this far.'],
              'attention' => ['Attention', 'bx-time-five', 'Seconds spent on each section (by its heading) while it was in the middle of the screen. Red: the most read.']];
    $guideTitles = collect($d['shown_on']['guides'] ?? [])->filter(fn ($g) => $g['path'])->pluck('title', 'path');
    $hmKeep = $keep + ['tab' => 'heatmap'];
@endphp
<style>
    .bh-stage { background: repeating-linear-gradient(45deg, #f3f4f8, #f3f4f8 12px, #eceef5 12px, #eceef5 24px); border-radius: 10px; padding: 12px; overflow: hidden; position: relative; }
    .bh-frame-wrap { margin: 0 auto; box-shadow: 0 10px 30px rgba(15, 23, 42, .18); border-radius: 8px; overflow: hidden; background: #fff; position: relative; }
    .bh-frame-wrap iframe { border: 0; transform-origin: 0 0; display: block; background: #fff; }
    .bh-frame-msg { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; text-align: center; padding: 2rem; color: #495057; background: rgba(255, 255, 255, .92); font-size: .9rem; }
    .bh-legend { height: 10px; border-radius: 5px; background: linear-gradient(90deg, rgb(40,60,255), rgb(0,170,255), rgb(0,225,140), rgb(200,240,0), rgb(255,180,0), rgb(235,30,20)); }
</style>

<div class="row g-3">
    <div class="col-xl-9">
        <div class="card mb-0">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                    <form method="GET" action="{{ route('resort-guru-store-traffic.show') }}" class="d-flex gap-2 flex-grow-1" style="min-width:260px">
                        @foreach($hmKeep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                        <input type="hidden" name="device" value="{{ $device }}"><input type="hidden" name="mode" value="{{ $mode }}">
                        <select name="path" class="form-select form-select-sm" aria-label="Page" onchange="this.form.submit()">
                            @foreach($paths as $p)
                                <option value="{{ $p }}" @selected($p === $path)>{{ $p === $d['store']['path'] ? 'The store\'s page' : 'Guide: ' . ($guideTitles[$p] ?? $p) }} · {{ $p }}</option>
                            @endforeach
                        </select>
                        <noscript><button class="btn btn-sm btn-primary">Show</button></noscript>
                    </form>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Device">
                        @foreach($devices as $k => [$label, $icon])
                            <a href="{{ route('resort-guru-store-traffic.show', $hmKeep + ['path' => $path, 'device' => $k, 'mode' => $mode]) }}" class="btn {{ $device === $k ? 'btn-dark' : 'btn-outline-dark' }}" data-bh-dev="{{ $k }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }} <span class="badge bg-light text-dark ms-1" data-bh-devn="{{ $k }}">…</span></a>
                        @endforeach
                    </div>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Heatmap">
                        @foreach($modes as $k => [$label, $icon])
                            <button type="button" class="btn {{ $mode === $k ? 'btn-primary' : 'btn-outline-primary' }}" data-bh-mode="{{ $k }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }}</button>
                        @endforeach
                    </div>
                    <a href="{{ $site . $path }}" target="_blank" rel="noopener" class="btn btn-sm btn-light" title="Open the page"><i class="bx bx-link-external"></i></a>
                </div>
                <div class="bh-stage" data-bh-stage>
                    <div class="bh-frame-wrap" data-bh-wrap>
                        <iframe data-bh-frame title="Heatmap of {{ $path }}" loading="eager" referrerpolicy="no-referrer"></iframe>
                        <div class="bh-frame-msg" data-bh-msg>Loading the page and its data…</div>
                    </div>
                </div>
                <p class="st-help mt-2 mb-0" data-bh-modehelp>{{ $modes[$mode][2] }} Scroll inside the page to see all of it. Links do not open here.</p>
            </div>
        </div>
    </div>
    <div class="col-xl-3">
        <div class="card mb-3">
            <div class="card-body">
                <h5 class="card-title mb-2">This page, {{ $devices[$device][0] }}</h5>
                <div class="bh-legend mb-1"></div>
                <div class="d-flex justify-content-between st-muted mb-3"><span>Few</span><span>Most</span></div>
                <div class="row g-2 text-center">
                    <div class="col-6"><div class="st-kpi__label">Views</div><div class="fw-bold fs-5 text-dark" data-bh-stat="views">…</div></div>
                    <div class="col-6"><div class="st-kpi__label">Clicks</div><div class="fw-bold fs-5 text-dark" data-bh-stat="clicks">…</div></div>
                    <div class="col-6"><div class="st-kpi__label">Time</div><div class="fw-bold fs-5 text-dark" data-bh-stat="time">…</div></div>
                    <div class="col-6"><div class="st-kpi__label">Scroll</div><div class="fw-bold fs-5 text-dark" data-bh-stat="scroll">…</div></div>
                </div>
                <p class="st-help mt-2 mb-0" data-bh-fold></p>
                @if($path !== $d['store']['path'])
                    <p class="st-help mt-2 mb-0">A guide shows many places: look for {{ $d['store']['name'] }}'s card on it.</p>
                @endif
            </div>
        </div>
        <div class="card mb-3" data-bh-panel="clicks">
            <div class="card-body">
                <h5 class="card-title mb-2">Most clicked</h5>
                <ul class="st-list" data-bh-elements><li class="text-secondary">…</li></ul>
            </div>
        </div>
        <div class="card mb-3" data-bh-panel="attention">
            <div class="card-body">
                <h5 class="card-title mb-2">Sections read</h5>
                <ul class="st-list" data-bh-sections><li class="text-secondary">…</li></ul>
            </div>
        </div>
        <div class="card mb-0" data-bh-panel="scroll">
            <div class="card-body">
                <h5 class="card-title mb-2">Scroll reach</h5>
                <ul class="st-list" data-bh-reach><li class="text-secondary">…</li></ul>
            </div>
        </div>
    </div>
</div>
