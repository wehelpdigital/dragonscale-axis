@extends('layouts.master')

@section('title') Visitor behavior: heatmaps · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $pathRows = $paths['data']['rows'] ?? [];
    $devices = ['desktop' => ['Desktop', 'bx-desktop'], 'tablet' => ['Tablet', 'bx-tab'], 'mobile' => ['Phone', 'bx-mobile']];
    $modes = ['clicks' => ['Clicks', 'bx-pointer', 'Where people clicked or tapped. Red is where most clicks landed; white rings are rage clicks.'],
              'scroll' => ['Scroll', 'bx-move-vertical', 'How many visitors saw each part of the page. Red: nearly everyone; blue: few got this far.'],
              'attention' => ['Attention', 'bx-time-five', 'Seconds spent on each section (by its heading) while it was in the middle of the screen. Red: the most read.']];
@endphp

<style>
    .bh-stage { background: repeating-linear-gradient(45deg, #f3f4f8, #f3f4f8 12px, #eceef5 12px, #eceef5 24px); border-radius: 10px; padding: 12px; overflow: hidden; position: relative; }
    .bh-frame-wrap { margin: 0 auto; box-shadow: 0 10px 30px rgba(15, 23, 42, .18); border-radius: 8px; overflow: hidden; background: #fff; position: relative; }
    .bh-frame-wrap iframe { border: 0; transform-origin: 0 0; display: block; background: #fff; }
    .bh-frame-msg { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; text-align: center; padding: 2rem; color: #495057; background: rgba(255, 255, 255, .92); font-size: .9rem; }
    .bh-legend { height: 10px; border-radius: 5px; background: linear-gradient(90deg, rgb(40,60,255), rgb(0,170,255), rgb(0,225,140), rgb(200,240,0), rgb(255,180,0), rgb(235,30,20)); }
    .bh-side-list li { padding: .35rem 0; border-bottom: 1px solid #eff2f7; font-size: .82rem; }
</style>

<div class="row g-3">
    <div class="col-xl-9">
        <div class="card mb-0">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                    <form method="GET" class="d-flex gap-2 flex-grow-1" style="min-width:280px">
                        @foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                        <input type="hidden" name="device" value="{{ $device }}"><input type="hidden" name="mode" value="{{ $mode }}">
                        <input name="path" list="bhPaths" value="{{ $path }}" class="form-control form-control-sm" placeholder="/page-address" aria-label="Page">
                        <datalist id="bhPaths">
                            @foreach($pathRows as $p)<option value="{{ $p['path'] }}">{{ $p['title'] }} · {{ $p['views'] }} views</option>@endforeach
                        </datalist>
                        <button class="btn btn-sm btn-primary">Show</button>
                    </form>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Device">
                        @foreach($devices as $k => [$label, $icon])
                            <a href="{{ route('seo.behavior.heatmap', $keep + ['path' => $path, 'device' => $k, 'mode' => $mode]) }}" class="btn {{ $device === $k ? 'btn-dark' : 'btn-outline-dark' }}" data-bh-dev="{{ $k }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }} <span class="badge bg-light text-dark ms-1" data-bh-devn="{{ $k }}">…</span></a>
                        @endforeach
                    </div>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Heatmap">
                        @foreach($modes as $k => [$label, $icon])
                            <button type="button" class="btn {{ $mode === $k ? 'btn-primary' : 'btn-outline-primary' }}" data-bh-mode="{{ $k }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }}</button>
                        @endforeach
                    </div>
                    <a href="{{ $siteUrl . $path }}" target="_blank" rel="noopener" class="btn btn-sm btn-light" title="Open the page"><i class="bx bx-link-external"></i></a>
                </div>
                <div class="bh-stage" data-bh-stage>
                    <div class="bh-frame-wrap" data-bh-wrap>
                        <iframe data-bh-frame title="Heatmap of {{ $path }}" loading="eager" referrerpolicy="no-referrer"></iframe>
                        <div class="bh-frame-msg" data-bh-msg>Loading the page and its data…</div>
                    </div>
                </div>
                <p class="bh-help mt-2 mb-0" data-bh-modehelp>{{ $modes[$mode][2] }} Scroll inside the page to see all of it. Links do not open here.</p>
            </div>
        </div>
    </div>
    <div class="col-xl-3">
        <div class="card mb-3">
            <div class="card-body">
                <h5 class="card-title mb-2">This page, {{ $devices[$device][0] }}</h5>
                <div class="bh-legend mb-1"></div>
                <div class="d-flex justify-content-between bh-muted mb-3"><span>Few</span><span>Most</span></div>
                <div class="row g-2 text-center" data-bh-stats>
                    <div class="col-6"><div class="bh-kpi__label">Views</div><div class="fw-bold fs-5" data-bh-stat="views">…</div></div>
                    <div class="col-6"><div class="bh-kpi__label">Clicks</div><div class="fw-bold fs-5" data-bh-stat="clicks">…</div></div>
                    <div class="col-6"><div class="bh-kpi__label">Time</div><div class="fw-bold fs-5" data-bh-stat="time">…</div></div>
                    <div class="col-6"><div class="bh-kpi__label">Scroll</div><div class="fw-bold fs-5" data-bh-stat="scroll">…</div></div>
                </div>
                <p class="bh-help mt-2 mb-0" data-bh-fold></p>
            </div>
        </div>
        <div class="card mb-3" data-bh-panel="clicks">
            <div class="card-body">
                <h5 class="card-title mb-2">Most clicked</h5>
                <ul class="list-unstyled bh-side-list mb-0" data-bh-elements><li class="text-secondary">…</li></ul>
            </div>
        </div>
        <div class="card mb-3" data-bh-panel="attention">
            <div class="card-body">
                <h5 class="card-title mb-2">Sections read</h5>
                <ul class="list-unstyled bh-side-list mb-0" data-bh-sections><li class="text-secondary">…</li></ul>
            </div>
        </div>
        <div class="card mb-0" data-bh-panel="scroll">
            <div class="card-body">
                <h5 class="card-title mb-2">Scroll reach</h5>
                <ul class="list-unstyled bh-side-list mb-0" data-bh-reach><li class="text-secondary">…</li></ul>
            </div>
        </div>
    </div>
</div>
</div>
@endsection

@section('script')
@include('seo::_js')
<script>
(function () {
    var SITE = @json($siteUrl), PATH = @json($path), DEVICE = @json($device), MODE = @json($mode);
    var DATA_URL = @json(route('seo.behavior.heatmap-data')), RANGE = @json(['from' => $rg['from'], 'to' => $rg['to']]), SITE_ID = @json($site->id);
    // TouristGuide.ph draws with its own rg-bh-heat.js (?_hm=1, messages keyed rgbh); every other site with DS AXIS's dsbh-heat.js (?_dsbh_hm=1, keyed dsbh)
    var TG = @json((bool) $isTg), KEY = TG ? 'rgbh' : 'dsbh', PARAM = TG ? '_hm' : '_dsbh_hm', SETUP_URL = @json(route('seo.behavior.setup', $keep));
    var framed = null;
    var HELP = @json(array_map(fn ($m) => $m[2], $modes));
    var DEV = { desktop: [1440, 900], tablet: [820, 1180], mobile: [390, 844] }[DEVICE];
    var origin = new URL(SITE).origin;
    var stage = document.querySelector('[data-bh-stage]'), wrap = document.querySelector('[data-bh-wrap]'), frame = document.querySelector('[data-bh-frame]'), msg = document.querySelector('[data-bh-msg]');
    var data = null, ready = false;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function dur(s) { s = Math.round(s || 0); return s < 60 ? s + 's' : Math.floor(s / 60) + 'm ' + String(s % 60).padStart(2, '0') + 's'; }

    function layout() {
        var w = stage.clientWidth - 24;
        var availH = Math.max(420, window.innerHeight - stage.getBoundingClientRect().top - 90);
        var s = Math.min(1, w / DEV[0]);
        var h = Math.min(Math.round(availH / s), DEV[1] * 2);
        frame.style.width = DEV[0] + 'px'; frame.style.height = h + 'px';
        frame.style.transform = 'scale(' + s + ')';
        wrap.style.width = Math.round(DEV[0] * s) + 'px'; wrap.style.height = Math.round(h * s) + 'px';
    }
    layout();
    window.addEventListener('resize', layout);

    var u = new URL(SITE + PATH);
    u.searchParams.set(PARAM, '1');
    frame.src = u.toString();
    var timeout = setTimeout(function () {
        if (ready) return;
        framed = false;
        msg.hidden = false;
        msg.innerHTML = TG
            ? '<div><strong>The page did not open in the heatmap view.</strong><br>The site needs the latest TouristGuidePh code, and it must allow this admin (' + esc(location.origin) + ') to show it in a frame: set RG_ADMIN_ORIGINS=' + esc(location.origin) + ' on the site, or point its RG_MOTHER_INQUIRY_URL at this admin.<br>The lists on the right still show what was clicked and how far people scrolled.</div>'
            : '<div><strong>The page did not open in the heatmap view.</strong><br>Either the website does not let other sites show it in a frame (its X-Frame-Options or Content-Security-Policy header: allow ' + esc(location.origin) + '), or the DS AXIS snippet is not on this page yet (<a href="' + esc(SETUP_URL) + '">Tracking setup</a>).<br>The lists on the right still show what was clicked and how far people scrolled.</div>';
        panels();
    }, 15000);

    function send() {
        if (!ready || !data) return;
        if (!data.views) {
            msg.hidden = false;
            msg.textContent = 'No views of this page on this device in these dates yet, so there is nothing to draw.';
            return;
        }
        msg.hidden = true;
        var m = { mode: MODE, device: DEVICE, points: data.points, scroll: data.scroll, fold: data.fold, sections: data.sections };
        m[KEY] = 'data';
        frame.contentWindow.postMessage(m, origin);
    }
    window.addEventListener('message', function (e) {
        if (e.source !== frame.contentWindow || e.origin !== origin || !e.data || e.data[KEY] !== 'ready') return;
        ready = true; framed = true; clearTimeout(timeout); send();
    });

    var q = new URLSearchParams({ siteId: SITE_ID, path: PATH, device: DEVICE, from: RANGE.from, to: RANGE.to });
    fetch(DATA_URL + '?' + q.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res.ok) throw new Error(res.error || 'No data');
            data = res.data;
            fill();
            send();
        })
        .catch(function (err) { msg.hidden = false; msg.textContent = 'Could not load the heatmap data: ' + err.message; });

    function fill() {
        var st = function (k, v) { document.querySelector('[data-bh-stat="' + k + '"]').textContent = v; };
        st('views', (data.views || 0).toLocaleString()); st('clicks', (data.elements.total || 0).toLocaleString());
        st('time', dur(data.avg_s)); st('scroll', Math.round(data.avg_scroll || 0) + '%');
        Object.keys(data.by_device || {}).forEach(function (k) { var b = document.querySelector('[data-bh-devn="' + k + '"]'); if (b) b.textContent = data.by_device[k]; });
        document.querySelector('[data-bh-fold]').textContent = data.fold ? 'Average screen: ' + data.fold + ' px tall. Page: ' + (data.doc_h || '?') + ' px.' : '';
        var el = document.querySelector('[data-bh-elements]');
        el.innerHTML = (data.elements.rows || []).slice(0, 15).map(function (r) {
            return '<li class="d-flex justify-content-between gap-2"><span class="text-truncate" title="' + esc(r.href || '') + '">' + (r.rage ? '<span class="badge bg-danger me-1">rage ' + (+r.rage || 0) + '</span>' : '') + esc(r.text || r.href || '(no text)') + '</span><span class="text-nowrap">' + (+r.n || 0) + ' <span class="bh-muted">' + (+r.share || 0) + '%</span></span></li>';
        }).join('') || '<li class="text-secondary">No clicks on this device yet.</li>';
        var rows = (data.sections && data.sections.rows) || [], max = Math.max.apply(null, rows.map(function (r) { return r.avg_s; }).concat([1]));
        document.querySelector('[data-bh-sections]').innerHTML = rows.map(function (r) {
            return '<li><div class="d-flex justify-content-between gap-2"><span class="text-truncate">' + esc(r.label) + '</span><span class="text-nowrap">' + (+r.avg_s || 0) + 's</span></div><div class="bh-bar bh-bar--warm mt-1"><span style="width:' + (Math.round((+r.avg_s || 0) / max * 100) || 0) + '%"></span></div><div class="bh-muted">' + (+r.reach || 0) + '% reached it</div></li>';
        }).join('') || '<li class="text-secondary">No reading data yet.</li>';
        var reach = data.scroll || [];
        document.querySelector('[data-bh-reach]').innerHTML = [10, 25, 50, 75, 90, 100].map(function (p) {
            return '<li class="d-flex justify-content-between"><span>' + p + '% down the page</span><span class="fw-semibold">' + (+reach[p] || 0) + '% of views</span></li>';
        }).join('');
        panels();
    }

    function panels() {
        // without the page in the frame every list shows (the most clicked, the sections read, the scroll reach)
        document.querySelectorAll('[data-bh-panel]').forEach(function (p) { p.style.display = framed === false || p.getAttribute('data-bh-panel') === MODE ? '' : 'none'; });
        document.querySelector('[data-bh-modehelp]').textContent = HELP[MODE] + ' Scroll inside the page to see all of it. Links do not open here.';
    }
    panels();

    document.querySelectorAll('[data-bh-mode]').forEach(function (b) {
        b.addEventListener('click', function () {
            MODE = b.getAttribute('data-bh-mode');
            document.querySelectorAll('[data-bh-mode]').forEach(function (x) { var on = x === b; x.classList.toggle('btn-primary', on); x.classList.toggle('btn-outline-primary', !on); });
            document.querySelectorAll('[data-bh-dev]').forEach(function (a) { var h = new URL(a.href); h.searchParams.set('mode', MODE); a.href = h.toString(); });
            var cur = new URL(location.href); cur.searchParams.set('mode', MODE); history.replaceState(null, '', cur.toString());
            if (ready) { var m = { mode: MODE }; m[KEY] = 'mode'; frame.contentWindow.postMessage(m, origin); }
            panels();
        });
    });
})();
</script>
@endsection
