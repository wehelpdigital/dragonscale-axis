{{-- The Heatmaps tab's script (as SEO Manager > Visitor behavior's, for TouristGuide.ph's rg-bh-heat.js: ?_hm=1, messages keyed rgbh). --}}
<script>
(function () {
    var SITE = @json($site), PATH = @json($path), DEVICE = @json($device), MODE = @json($mode);
    var DATA_URL = @json(route('resort-guru-store-traffic.heatmap')), STORE = @json($d['store']['id']), RANGE = @json(['from' => $rg['from'], 'to' => $rg['to']]);
    var HELP = @json(['clicks' => 'Where people clicked or tapped. Red is where most clicks landed; white rings are rage clicks.', 'scroll' => 'How many visitors saw each part of the page. Red: nearly everyone; blue: few got this far.', 'attention' => 'Seconds spent on each section (by its heading) while it was in the middle of the screen. Red: the most read.']);
    var DEV = { desktop: [1440, 900], tablet: [820, 1180], mobile: [390, 844] }[DEVICE];
    var origin = new URL(SITE).origin, framed = null, data = null, ready = false;
    var stage = document.querySelector('[data-bh-stage]'), wrap = document.querySelector('[data-bh-wrap]'), frame = document.querySelector('[data-bh-frame]'), msg = document.querySelector('[data-bh-msg]');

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
    u.searchParams.set('_hm', '1');
    frame.src = u.toString();
    var timeout = setTimeout(function () {
        if (ready) return;
        framed = false;
        msg.hidden = false;
        msg.innerHTML = '<div><strong>The page did not open in the heatmap view.</strong><br>The site must allow this admin (' + esc(location.origin) + ') to show it in a frame: set RG_ADMIN_ORIGINS=' + esc(location.origin) + ' on the site, or point its RG_MOTHER_INQUIRY_URL at this admin.<br>The lists on the right still show what was clicked and how far people scrolled.</div>';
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
        frame.contentWindow.postMessage({ rgbh: 'data', mode: MODE, device: DEVICE, points: data.points, scroll: data.scroll, fold: data.fold, sections: data.sections }, origin);
    }
    window.addEventListener('message', function (e) {
        if (e.source !== frame.contentWindow || e.origin !== origin || !e.data || e.data.rgbh !== 'ready') return;
        ready = true; framed = true; clearTimeout(timeout); send();
    });

    var q = new URLSearchParams({ id: STORE, path: PATH, device: DEVICE, from: RANGE.from, to: RANGE.to });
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
        st('views', (data.views || 0).toLocaleString()); st('clicks', ((data.elements && data.elements.total) || 0).toLocaleString());
        st('time', dur(data.avg_s)); st('scroll', Math.round(data.avg_scroll || 0) + '%');
        Object.keys(data.by_device || {}).forEach(function (k) { var b = document.querySelector('[data-bh-devn="' + k + '"]'); if (b) b.textContent = data.by_device[k]; });
        document.querySelector('[data-bh-fold]').textContent = data.fold ? 'Average screen: ' + data.fold + ' px tall. Page: ' + (data.doc_h || '?') + ' px.' : '';
        document.querySelector('[data-bh-elements]').innerHTML = ((data.elements && data.elements.rows) || []).slice(0, 15).map(function (r) {
            return '<li class="d-flex justify-content-between gap-2"><span class="text-truncate" title="' + esc(r.href || '') + '">' + (r.rage ? '<span class="badge bg-danger me-1">rage ' + (+r.rage || 0) + '</span>' : '') + esc(r.text || r.href || '(no text)') + '</span><span class="text-nowrap">' + (+r.n || 0) + ' <span class="st-muted">' + (+r.share || 0) + '%</span></span></li>';
        }).join('') || '<li class="text-secondary">No clicks on this device yet.</li>';
        var rows = (data.sections && data.sections.rows) || [], max = Math.max.apply(null, rows.map(function (r) { return r.avg_s; }).concat([1]));
        document.querySelector('[data-bh-sections]').innerHTML = rows.map(function (r) {
            return '<li><div class="d-flex justify-content-between gap-2"><span class="text-truncate">' + esc(r.label) + '</span><span class="text-nowrap">' + (+r.avg_s || 0) + 's</span></div><div class="st-bar mt-1"><span style="width:' + (Math.round((+r.avg_s || 0) / max * 100) || 0) + '%"></span></div><div class="st-muted">' + (+r.reach || 0) + '% reached it</div></li>';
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
            if (ready) frame.contentWindow.postMessage({ rgbh: 'mode', mode: MODE }, origin);
            panels();
        });
    });
})();
</script>
