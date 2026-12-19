@extends('layouts.master')

@section('title') Ubersuggest · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Ubersuggest research @endslot
    @endcomponent

    <div class="seo-page" id="seoResearch">
        @include('seo::_nav', ['active' => 'seo.research'])

        <div class="alert {{ $ub['connected'] ? 'alert-success' : 'alert-warning' }} text-dark d-flex flex-wrap align-items-center gap-2" id="rsUb">
            <i class="bx {{ $ub['connected'] ? 'bx-check-circle' : 'bx-plug' }} fs-4"></i>
            <div class="flex-grow-1">
                @if ($ub['connected'])
                    <strong>Ubersuggest is connected</strong>{{ $ub['email'] ? ' (' . $ub['email'] . ')' : '' }}. The research runs by itself; Chrome does not have to be open.
                @elseif ($ub['problem'])
                    <strong>Ubersuggest is not connected.</strong> {{ $ub['problem'] }}
                @else
                    <strong>Connect Ubersuggest to start.</strong> You sign in once, on Ubersuggest's own page (a free account is enough). After that the research runs by itself.
                @endif
            </div>
            @if ($ub['connected'])
                <a href="{{ route('seo.settings') }}#ub" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Settings</a>
            @else
                <a href="{{ route('seo.ubersuggest.connect') }}" class="btn btn-sm btn-primary"><i class="bx bx-plug me-1"></i>Connect Ubersuggest</a>
            @endif
            <a href="{{ $ubBase }}" target="_blank" rel="noopener" class="btn btn-sm btn-light"><i class="bx bx-link-external me-1"></i>Open Ubersuggest</a>
        </div>

        {{-- Automatic research: nothing to pick --}}
        <div class="card" id="rsAuto">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start gap-2 mb-2">
                    <div class="flex-grow-1">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-search-alt text-primary me-1"></i>Automatic research</h4>
                        <p class="small text-secondary mb-0" id="rsAutoNote">For each site DS AXIS asks Ubersuggest for the site's overview, the keywords it ranks for, its competitors with their best pages and keywords, its top pages, backlinks, link-building opportunities and keyword ideas for its main searches. When all of it is in, the AI reads it together and writes one plan: to-dos go to Problems (growth ideas) and the keywords worth it are tracked.</p>
                    </div>
                    <button type="button" class="btn btn-primary" id="rsAll"><i class="bx bx-search-alt me-1"></i>Research every site now</button>
                </div>
                <div id="rsAutoState" class="small mb-2"></div>
                <div class="table-responsive"><table class="table table-sm seo-table align-middle mb-0" id="rsAutoTable"></table></div>
            </div>
        </div>

        {{-- One research's report --}}
        <div class="card" id="rsReportCard" hidden>
            <div class="card-body seo-rs-report">
                <div class="d-flex flex-wrap align-items-start gap-2">
                    <div class="flex-grow-1">
                        <h4 class="card-title text-dark mb-1" id="rsReportTitle"></h4>
                        <div class="small text-secondary" id="rsReportMeta"></div>
                    </div>
                    <a class="btn btn-sm btn-light" id="rsReportTodos" href="#"><i class="bx bx-list-check me-1"></i>To-dos in Problems</a>
                    <button type="button" class="btn btn-sm btn-light" id="rsReportClose"><i class="bx bx-x me-1"></i>Close</button>
                </div>
                <div id="rsReport"></div>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <button type="button" class="btn btn-link text-dark p-0 d-flex align-items-center gap-1 text-decoration-none" data-bs-toggle="collapse" data-bs-target="#rsManual" aria-expanded="false" aria-controls="rsManual">
                            <i class="bx bx-chevron-right" id="rsManualIcon"></i><span class="card-title mb-0 h5">Look up something else by hand</span>
                        </button>
                        <div class="collapse" id="rsManual">
                        <p class="small text-secondary mt-2">Not needed for the research above. The answer comes here in a moment. Each new domain or keyword uses one of today's Ubersuggest searches.</p>
                        <form id="rsForm" novalidate>
                            <div class="mb-2">
                                <label for="rsKind" class="form-label">What</label>
                                <select class="form-select" id="rsKind" name="kind">
                                    @foreach ($kinds as $k => $label)
                                        <option value="{{ $k }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-2">
                                <label for="rsSiteSel" class="form-label">For the site</label>
                                <select class="form-select" id="rsSiteSel" name="siteId">
                                    <option value="">No site</option>
                                    @foreach ($sites as $s)
                                        <option value="{{ $s['id'] }}" data-host="{{ $s['host'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="rsQuery" class="form-label" id="rsQueryLabel">Keyword</label>
                                <input type="text" class="form-control" id="rsQuery" name="query" maxlength="120" placeholder="beach resort batangas">
                            </div>
                            <button type="submit" class="btn btn-light w-100"><i class="bx bx-search me-1"></i>Look it up</button>
                        </form>
                        </div>
                        <h6 class="text-dark mt-4 mb-2">Recent look-ups</h6>
                        <div id="rsJobs" class="small"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                            <label class="visually-hidden" for="rsSite">Site</label>
                            <select class="form-select form-select-sm w-auto" id="rsSite">
                                <option value="">All sites</option>
                                @foreach ($sites as $s)
                                    <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }}</option>
                                @endforeach
                            </select>
                            <label class="visually-hidden" for="rsFrom">Look-up</label>
                            <select class="form-select form-select-sm w-auto" id="rsFrom"><option value="">Every look-up</option></select>
                            <label class="visually-hidden" for="rsQ">Search</label>
                            <input type="search" class="form-control form-control-sm w-auto" id="rsQ" placeholder="Search">
                            <span class="small text-secondary ms-auto" id="rsCaps"></span>
                        </div>
                        <ul class="nav nav-tabs seo-tabs" id="rsTabs" role="tablist">
                            @foreach ($tabs as $k => $label)
                                <li class="nav-item" role="presentation">
                                    <button type="button" class="nav-link{{ $loop->first ? ' active' : '' }}" data-tab="{{ $k }}" role="tab" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $label }} <span class="badge bg-light text-dark ms-1" data-count="{{ $k }}"></span></button>
                                </li>
                            @endforeach
                        </ul>
                        <div class="d-flex align-items-center gap-2 py-2" id="rsTrackBar">
                            <button type="button" class="btn btn-sm btn-primary" id="rsTrack" disabled><i class="bx bx-plus me-1"></i>Track the ticked keywords</button>
                            <span class="small text-secondary">for the site picked on the left</span>
                        </div>
                        <div class="table-responsive"><table class="table table-sm seo-table mb-0" id="rsTable"></table></div>
                        <nav class="d-flex justify-content-center mt-2" id="rsPager" aria-label="Pages"></nav>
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
    'use strict';
    const R = {
        data: @json(route('seo.research.data')), queue: @json(route('seo.research.queue')), cancel: @json(route('seo.research.cancel')), track: @json(route('seo.research.track')),
        auto: @json(route('seo.research.auto')), report: @json(route('seo.research.report')), start: @json(route('seo.research.start')), finish: @json(route('seo.research.finish')),
        settings: @json(route('seo.settings')), issues: @json(route('seo.issues')), site: @json(route('seo.site')),
    };
    let openReport = @json($reportId);
    let researching = false, waiting = false;   // something is on its way: look again sooner
    const { esc, num } = Seo;
    const st = { tab: 'keyword', siteId: $('#rsSite').val(), query: '', q: '', page: 1 };
    const COLS = {
        keyword: [['Keyword', (r) => '<span class="text-dark">' + esc(r.keyword) + '</span>'], ['Searches / month', (r) => num(r.volume), 1], ['Difficulty', (r) => num(r.difficulty), 1], ['CPC', (r) => r.cpc !== null ? '$' + num(r.cpc, 2) : '—', 1], ['From', (r) => '<span class="small text-secondary">' + (isDomain(r.query) ? 'ranked by ' + esc(r.query) + (r.extra.position ? ', position ' + num(r.extra.position) : '') : esc(r.query || '')) + '</span>']],
        competitor: [['Domain', (r) => '<span class="text-dark">' + esc(r.domain) + '</span>'], ['Traffic', (r) => num(r.traffic), 1], ['Authority', (r) => num(r.authority), 1], ['Shared keywords', (r) => num(r.extra.commonKeywordCount), 1], ['Compared with', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        opportunity: [['Site', (r) => '<span class="text-dark">' + esc(r.domain || '') + '</span>'], ['Page', (r) => link(r.url)], ['Authority', (r) => num(r.authority), 1], ['Links to', (r) => '<span class="small text-secondary">' + esc(String(r.extra.competitors_to || '').replace(/,\s*/g, ', ')) + '</span>'], ['For', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        backlink: [['From', (r) => '<span class="text-dark">' + esc(r.domain || '') + '</span>'], ['Page', (r) => link(r.url)], ['Authority', (r) => num(r.authority), 1], ['To', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        top_page: [['Page', (r) => link(r.url)], ['Traffic', (r) => num(r.traffic), 1], ['Site', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
    };
    const link = (u) => u ? '<a class="seo-url" href="' + esc(u) + '" target="_blank" rel="noopener" title="' + esc(u) + '">' + esc(u) + '</a>' : '—';
    const isDomain = (q) => /^[a-z0-9-]+(\.[a-z0-9-]+)+$/i.test(q || '');
    const JOB = { queued: ['bg-light text-dark', 'waiting'], sent: ['bg-info text-white', 'asking'], done: ['bg-success', 'done'], failed: ['bg-danger', 'failed'] };

    function load() {
        return Seo.get(R.data, st).then((res) => {
            const d = res.data;
            Object.keys(COLS).forEach((k) => $('[data-count="' + k + '"]').text(d.counts[k] || ''));
            const cols = COLS[st.tab];
            const ticked = new Set($('.rs-tick:checked').map(function () { return String($(this).closest('tr').data('id')); }).get());
            const tick = st.tab === 'keyword';
            $('#rsTrackBar').toggleClass('d-none', !tick);
            $('#rsTable').html(d.rows.length ? '<thead><tr>' + (tick ? '<th style="width:28px"><input type="checkbox" class="form-check-input" id="rsTickAll" aria-label="Tick all"></th>' : '') +
                cols.map((c) => '<th' + (c[2] ? ' class="text-end"' : '') + '>' + c[0] + '</th>').join('') + '</tr></thead><tbody>' +
                d.rows.map((r) => '<tr data-id="' + r.id + '">' + (tick ? '<td><input type="checkbox" class="form-check-input rs-tick" aria-label="Tick ' + esc(r.keyword) + '"' + (ticked.has(String(r.id)) ? ' checked' : '') + '></td>' : '') + cols.map((c) => '<td' + (c[2] ? ' class="text-end"' : '') + '>' + c[1](r) + '</td>').join('') + '</tr>').join('') + '</tbody>'
                : '<tbody><tr><td><div class="seo-empty"><i class="bx bx-bulb"></i><p>Nothing yet.</p><small class="text-secondary">Research a site above: what Ubersuggest answers comes here.</small></div></td></tr></tbody>');
            const cur = $('#rsFrom').val();
            $('#rsFrom').html('<option value="">Every look-up</option>' + Object.keys(d.queries || {}).map((q) => '<option value="' + esc(q) + '"' + (q === cur ? ' selected' : '') + '>' + esc(q) + ' (' + d.queries[q] + ')</option>').join(''));
            $('#rsCaps').text(d.captures ? num(d.captures) + ' answers' + (d.lastCapture ? ', last ' + d.lastCapture : '') : '');
            waiting = d.jobs.some((j) => j.status === 'queued' || j.status === 'sent');
            $('#rsJobs').html(d.jobs.length ? d.jobs.map((j) => '<div class="d-flex align-items-center gap-2 py-1 border-bottom">' +
                '<span class="badge ' + (JOB[j.status] || JOB.queued)[0] + '">' + (JOB[j.status] || JOB.queued)[1] + '</span>' +
                '<div class="flex-grow-1 min-w-0"><div class="text-dark text-truncate">' + esc(j.kindLabel) + ': ' + esc(j.query) + '</div>' +
                '<div class="text-secondary">' + esc(j.at) + (j.site ? ' · ' + esc(j.site) : '') + (j.status === 'done' && !(j.error && !j.captured) ? ' · ' + (j.captured || !/overview/.test(j.kind) ? num(j.captured) + ' rows' : 'its numbers') : '') + (j.error ? ' · <span class="' + (j.status === 'failed' ? 'text-danger' : 'text-secondary') + '">' + esc(j.error) + '</span>' : '') + '</div></div>' +
                (j.status === 'queued' || j.status === 'sent' ? '<button type="button" class="btn btn-sm btn-link text-danger p-0 rs-cancel" data-id="' + j.id + '">Cancel</button>' : '') + '</div>').join('')
                : '<p class="text-secondary mb-0">None yet.</p>');
            pager(d.page, d.pages);
            ticks();
        });
    }
    function pager(page, pages) {
        if (pages <= 1) { $('#rsPager').html(''); return; }
        let h = '<ul class="pagination pagination-sm mb-0">';
        for (let p = Math.max(1, page - 5); p <= Math.min(pages, page + 5); p++) { h += '<li class="page-item' + (p === page ? ' active' : '') + '"><button type="button" class="page-link" data-page="' + p + '">' + p + '</button></li>'; }
        $('#rsPager').html(h + '</ul>');
    }
    const ticks = () => $('#rsTrack').prop('disabled', !$('.rs-tick:checked').length || !$('#rsSiteSel').val());
    $('#rsTable').on('change', '.rs-tick', ticks).on('change', '#rsTickAll', function () { $('.rs-tick').prop('checked', this.checked); ticks(); });
    $('#rsSiteSel').on('change', ticks);
    $('#rsPager').on('click', '[data-page]', function () { st.page = Number($(this).data('page')); load(); });
    $('#rsTabs').on('click', '[data-tab]', function () {
        $('#rsTabs .nav-link').removeClass('active').attr('aria-selected', 'false'); $(this).addClass('active').attr('aria-selected', 'true');
        st.tab = $(this).data('tab'); st.page = 1; st.query = ''; load();
    });
    $('#rsSite').on('change', function () { st.siteId = this.value; st.page = 1; st.query = ''; load(); });
    $('#rsFrom').on('change', function () { st.query = this.value; st.page = 1; load(); });
    let t = null;
    $('#rsQ').on('input', function () { clearTimeout(t); t = setTimeout(() => { st.q = this.value.trim(); st.page = 1; load(); }, 300); });

    function kindChanged() {
        const kw = $('#rsKind').val() === 'keyword_ideas';
        $('#rsQueryLabel').text(kw ? 'Keyword' : 'Domain');
        $('#rsQuery').attr('placeholder', kw ? 'beach resort batangas' : 'touristguide.ph');
        if (!kw && !$('#rsQuery').val()) { const h = $('#rsSiteSel option:selected').data('host'); if (h) { $('#rsQuery').val(h); } }
    }
    $('#rsKind').on('change', kindChanged);
    $('#rsForm').on('submit', function (e) {
        e.preventDefault();
        Seo.askUb(R.queue, $(this).serialize()).then((res) => { toastr.success(res.message); refresh(); }, () => {});
    });
    $('#rsJobs').on('click', '.rs-cancel', function () { Seo.post(R.cancel, { id: $(this).data('id') }).then((res) => { toastr.success(res.message); load(); }); });
    $('#rsTrack').on('click', function () {
        const ids = $('.rs-tick:checked').map(function () { return $(this).closest('tr').data('id'); }).get();
        Seo.post(R.track, { siteId: $('#rsSiteSel').val(), ids }).then((res) => { toastr.success(res.message); $('.rs-tick, #rsTickAll').prop('checked', false); ticks(); });
    });

    // ---------- automatic research ----------
    const RS = {
        collecting: ['bg-info text-white', 'bx-loader-alt bx-spin', 'Looking up'], analyzing: ['bg-primary', 'bx-bot', 'AI reading'],
        done: ['bg-success', 'bx-check', 'Done'], failed: ['bg-danger', 'bx-error', 'Failed'],
    };
    const JOBST = { queued: 'waiting', sent: 'asking now', done: 'in', failed: 'failed' };
    function auto() {
        return Seo.get(R.auto, {}, { quiet: true }).then((res) => {
            const d = res.data;
            const ub = d.ub || {};
            researching = (d.sites || []).some((x) => x.research && (x.research.status === 'collecting' || x.research.status === 'analyzing'));
            $('#rsAutoState').html(
                (d.auto ? '<span class="badge bg-success me-1"><i class="bx bx-time-five me-1"></i>Automatic: every ' + d.every + ' days</span>' : '<span class="badge bg-light text-dark me-1">Automatic research is off</span>') +
                (!ub.connected ? ' <span class="text-danger">Waiting for Ubersuggest to be connected.</span>' : '') +
                (!d.ai ? ' <span class="text-dark">No Claude key: the report is written by the rules (shorter).</span>' : '') +
                ' <a href="' + esc(R.settings) + '#rsOptions">Change in Settings</a>');
            const rows = d.sites || [];
            $('#rsAll').prop('disabled', !rows.length);
            $('#rsAutoTable').html(rows.length ? '<thead><tr><th>Site</th><th>Research</th><th>What it found</th><th>Next automatic</th><th class="text-end"></th></tr></thead><tbody>' + rows.map((x) => {
                const r = x.research;
                const st = r ? (RS[r.status] || RS.failed) : null;
                let state = '<span class="text-secondary">Never</span>', found = '<span class="text-secondary">—</span>';
                if (r) {
                    const p = r.progress;
                    state = '<span class="badge ' + st[0] + '"><i class="bx ' + st[1] + ' me-1"></i>' + st[2] + '</span> <span class="small text-secondary">' + esc(r.startedAt || '') + (r.trigger === 'auto' ? ' · automatic' : '') + '</span>';
                    if (r.status === 'collecting') {
                        state += '<div class="seo-rs-progress" title="' + (p.done + p.failed) + ' of ' + p.total + '"><span style="width:' + (p.total ? Math.round((p.done + p.failed) / p.total * 100) : 0) + '%"></span></div>' +
                            '<div class="small text-dark mt-1">' + (p.done + p.failed) + ' of ' + p.total + ' look-ups in' + (p.failed ? ' (' + p.failed + ' failed)' : '') + '</div>' +
                            '<div class="seo-rs-jobs">' + r.jobs.map((j) => '<span class="seo-rs-job is-' + esc(j.status) + '" title="' + esc(j.error || '') + '">' + esc(j.label) + (j.kind === 'keyword_ideas' || j.query !== x.site.host ? ': ' + esc(j.query) : '') + ' · ' + (JOBST[j.status] || j.status) + '</span>').join('') + '</div>';
                    }
                    if (r.status === 'done') {
                        const s = r.stats || {};
                        found = '<div class="small text-dark seo-clamp-2">' + esc(r.summary || '') + '</div><div class="small text-secondary">' + num(s.todos || 0) + ' new to-do(s) · ' + num(s.tracked || 0) + ' keyword(s) tracked</div>';
                    } else if (r.status === 'failed') {
                        found = '<span class="small text-danger">' + esc(r.error || '') + '</span>' + (x.lastDone ? '<div class="small"><a href="#" class="rs-open" data-id="' + x.lastDone.id + '">Last report (' + esc(x.lastDone.analyzedAt || '') + ')</a></div>' : '');
                    } else if (x.lastDone) {
                        found = '<a href="#" class="small rs-open" data-id="' + x.lastDone.id + '">Last report (' + esc(x.lastDone.analyzedAt || '') + ')</a>';
                    }
                }
                const busy = r && (r.status === 'collecting' || r.status === 'analyzing');
                return '<tr><td><a class="text-dark fw-semibold" href="' + esc(R.site) + '?id=' + x.site.id + '">' + esc(x.site.name) + '</a><div class="small text-secondary">' + esc(x.site.host) + '</div></td>' +
                    '<td style="min-width:220px">' + state + '</td><td style="max-width:420px">' + found + '</td>' +
                    '<td class="small text-dark">' + esc(x.next || (busy ? 'after this one' : (d.auto ? '—' : 'off'))) + '</td>' +
                    '<td class="text-end text-nowrap">' + (r && r.status === 'done' ? '<button type="button" class="btn btn-sm btn-light rs-open" data-id="' + r.id + '"><i class="bx bx-file me-1"></i>Report</button> ' : '') +
                    (r && r.status === 'collecting' && (r.progress.done > 0) ? '<button type="button" class="btn btn-sm btn-light rs-finish" data-id="' + r.id + '" title="Stop waiting and analyze what came in">Analyze now</button> ' : '') +
                    '<button type="button" class="btn btn-sm btn-primary rs-start" data-site="' + x.site.id + '"' + (busy ? ' disabled' : '') + '><i class="bx bx-search-alt me-1"></i>Research now</button></td></tr>';
            }).join('') + '</tbody>'
                : '<tbody><tr><td><div class="seo-empty"><i class="bx bx-globe"></i><p>No websites yet.</p><small class="text-secondary">Add a website on the Websites page first.</small></div></td></tr></tbody>');
            if (openReport) { const id = openReport; openReport = null; showReport(id); }
        }, () => {});
    }
    $('#rsAll').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.askUb(R.start, { all: 1 }).then((res) => { toastr.success(res.message); refresh(); }, () => {}).finally(() => $b.prop('disabled', false));
    });
    $('#rsAutoTable').on('click', '.rs-start', function () {
        const $b = $(this).prop('disabled', true);
        Seo.askUb(R.start, { siteId: $b.data('site') }).then((res) => { toastr.success(res.message); refresh(); }, () => $b.prop('disabled', false));
    }).on('click', '.rs-finish', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.finish, { id: $b.data('id') }).then((res) => { toastr.success(res.message); refresh(); }, () => $b.prop('disabled', false));
    });
    $(document).on('click', '.rs-open', function (e) { e.preventDefault(); showReport($(this).data('id')); });
    $('#rsReportClose').on('click', () => $('#rsReportCard').prop('hidden', true));

    const PRIO = { high: 'bg-danger', medium: 'bg-warning text-dark', low: 'bg-light text-dark' };
    const prio = (p) => '<span class="badge ' + (PRIO[p] || PRIO.medium) + '">' + esc(p || 'medium') + '</span>';
    let REPORT = null;
    function showReport(id) {
        return Seo.get(R.report, { id }).then((res) => {
            REPORT = res.data;
            renderReport();
            $('#rsReportCard').prop('hidden', false);
            document.getElementById('rsReportCard').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, () => {});
    }
    function renderReport() {
        const site = REPORT.site, r = REPORT.research, rep = r.report || {}, s = r.stats || {};
        $('#rsReportTitle').text('Research of ' + site.name);
        $('#rsReportMeta').html(esc(r.analyzedAt || r.startedAt || '') + ' · ' + (r.aiSource ? 'AI: ' + esc(r.aiSource) : 'Written by the rules (no Claude key' + (s.aiError ? '; Claude failed: ' + esc(s.aiError) : '') + ')') +
            ' · Ubersuggest answered ' + num(s.answered || 0) + ' of ' + num(s.lookups || 0) + ' look-ups (' + num(s.rows || 0) + ' rows)' +
            ' · ' + num(s.todos || 0) + ' new to-do(s), ' + num(r.openTodos || 0) + ' open · ' + num(s.tracked || 0) + ' keyword(s) tracked');
        $('#rsReportTodos').attr('href', R.issues + '?siteId=' + site.id + '&category=growth');
        const list = (items) => items && items.length ? '<ul class="seo-rs-list">' + items.map((x) => '<li>' + esc(x) + '</li>').join('') + '</ul>' : '<p class="small text-secondary mb-0">—</p>';
        let h = '<p class="seo-rs-summary mt-3">' + esc(rep.summary || r.summary || '').replace(/\n/g, '<br>') + '</p>';
        if ((rep.strengths || []).length || (rep.weaknesses || []).length) {
            h += '<div class="row"><div class="col-md-6"><h6 class="text-dark"><i class="bx bx-like text-success me-1"></i>Going well</h6>' + list(rep.strengths) + '</div>' +
                '<div class="col-md-6"><h6 class="text-dark"><i class="bx bx-error text-danger me-1"></i>Holding it back</h6>' + list(rep.weaknesses) + '</div></div>';
        }
        const gaps = rep.keywordGaps || [];
        h += '<h6 class="text-dark"><i class="bx bx-key me-1"></i>Keywords to go after <span class="badge bg-light text-dark">' + gaps.length + '</span></h6>';
        h += gaps.length ? '<div class="d-flex align-items-center gap-2 mb-1"><button type="button" class="btn btn-sm btn-light" id="rsTrackAllGaps"' + (gaps.every((g) => g.tracked) ? ' disabled' : '') + '><i class="bx bx-plus me-1"></i>Track all of them</button></div>' +
            '<div class="table-responsive"><table class="table table-sm seo-table mb-0"><thead><tr><th>Keyword</th><th class="text-end">Searches / month</th><th class="text-end">Difficulty</th><th>Why</th><th>Page</th><th></th></tr></thead><tbody>' +
            gaps.map((g, i) => '<tr><td class="text-dark fw-semibold">' + esc(g.keyword) + '</td><td class="text-end">' + (g.volume !== null && g.volume !== undefined ? num(g.volume) : '—') + '</td>' +
                '<td class="text-end">' + (g.difficulty !== null && g.difficulty !== undefined ? num(g.difficulty) : '—') + '</td><td class="small text-dark">' + esc(g.why) + '</td>' +
                '<td class="small">' + (/^https?:\/\//i.test(g.page || '') ? '<a class="seo-url" href="' + esc(g.page) + '" target="_blank" rel="noopener">' + esc(Seo.path(g.page)) + '</a>' : '<span class="text-dark">' + esc(g.page || '') + '</span>') + '</td>' +
                '<td class="text-end">' + (g.tracked ? '<span class="badge bg-success"><i class="bx bx-check me-1"></i>Tracked</span>' : '<button type="button" class="btn btn-sm btn-light rs-track-gap" data-i="' + i + '">Track</button>') + '</td></tr>').join('') + '</tbody></table></div>'
            : '<p class="small text-secondary">None this time.</p>';
        const plan = rep.contentPlan || [];
        h += '<h6 class="text-dark"><i class="bx bx-edit me-1"></i>What to write <span class="badge bg-light text-dark">' + plan.length + '</span></h6>';
        h += plan.length ? plan.map((c) => '<div class="seo-rs-idea"><div class="d-flex flex-wrap align-items-center gap-2">' + prio(c.priority) + '<span class="badge bg-light text-dark">' + (c.action === 'update' ? 'Improve a page' : 'New page') + '</span>' +
            '<strong class="text-dark">' + esc(c.title) + '</strong></div>' + (c.keyword ? '<div class="small text-secondary mt-1">For "' + esc(c.keyword) + '"' + (c.url ? ' · <a href="' + esc(c.url) + '" target="_blank" rel="noopener">' + esc(Seo.path(c.url)) + '</a>' : '') + '</div>' : '') +
            '<div class="seo-rs-outline">' + esc(c.outline) + '</div></div>').join('') : '<p class="small text-secondary">None this time.</p>';
        const links = rep.linkBuilding || [];
        h += '<h6 class="text-dark"><i class="bx bx-link me-1"></i>Sites to ask for a link <span class="badge bg-light text-dark">' + links.length + '</span></h6>';
        h += links.length ? '<div class="table-responsive"><table class="table table-sm seo-table mb-0"><thead><tr><th></th><th>Site</th><th class="text-end">Authority</th><th>What to ask</th></tr></thead><tbody>' +
            links.map((l) => '<tr><td>' + prio(l.priority) + '</td><td><span class="text-dark fw-semibold">' + esc(l.domain) + '</span>' + (l.url ? '<div class="small"><a class="seo-url" href="' + esc(l.url) + '" target="_blank" rel="noopener" title="' + esc(l.url) + '">' + esc(l.url) + '</a></div>' : '') + '</td>' +
                '<td class="text-end">' + (l.authority !== null && l.authority !== undefined ? num(l.authority) : '—') + '</td><td class="small text-dark">' + esc(l.pitch) + '</td></tr>').join('') + '</tbody></table></div>'
            : '<p class="small text-secondary">None this time.</p>';
        const wins = rep.quickWins || [];
        h += '<h6 class="text-dark"><i class="bx bx-bolt-circle me-1"></i>Quick wins <span class="badge bg-light text-dark">' + wins.length + '</span></h6>';
        h += wins.length ? wins.map((q) => '<div class="seo-rs-idea"><div class="d-flex align-items-center gap-2">' + prio(q.priority) + '<strong class="text-dark">' + esc(q.title) + '</strong></div><div class="seo-rs-outline">' + esc(q.how) + '</div></div>').join('') : '<p class="small text-secondary">None this time.</p>';
        const comps = rep.competitors || [];
        if (comps.length) {
            h += '<h6 class="text-dark"><i class="bx bx-group me-1"></i>Competitors</h6><ul class="seo-rs-list">' + comps.map((c) => '<li><strong>' + esc(c.domain) + '</strong>: ' + esc(c.takeaway) + '</li>').join('') + '</ul>';
        }
        $('#rsReport').html(h);
    }
    function trackGaps(words, $b) {
        $b.prop('disabled', true);
        return Seo.post(R.track, { siteId: REPORT.site.id, keywords: words }).then((res) => {
            toastr.success(res.message);
            (REPORT.research.report.keywordGaps || []).forEach((g) => { if (words.includes(g.keyword)) { g.tracked = true; } });
            renderReport();
        }, () => $b.prop('disabled', false));
    }
    $('#rsReport').on('click', '.rs-track-gap', function () {
        const g = REPORT.research.report.keywordGaps[Number($(this).data('i'))];
        if (g) { trackGaps([g.keyword], $(this)); }
    }).on('click', '#rsTrackAllGaps', function () {
        trackGaps((REPORT.research.report.keywordGaps || []).filter((g) => !g.tracked).map((g) => g.keyword), $(this));
    });
    $('#rsManual').on('show.bs.collapse hide.bs.collapse', (e) => $('#rsManualIcon').toggleClass('bx-chevron-right', e.type === 'hide').toggleClass('bx-chevron-down', e.type === 'show'));

    // Read it all again, then plan the next look from what came back: sooner while something is on its way.
    let timer = null;
    function refresh() {
        clearTimeout(timer);
        return Promise.allSettled([load(), auto()]).then(soon);
    }
    function soon() {
        clearTimeout(timer);
        timer = setTimeout(() => { if (document.hidden) { soon(); } else { refresh(); } }, researching || waiting ? 6000 : 30000);
    }
    kindChanged();
    refresh();
})();
</script>
@endsection
