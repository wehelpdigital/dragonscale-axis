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

        <div class="alert {{ $ext['paired'] ? ($ext['online'] ? 'alert-success' : 'alert-warning') : 'alert-info' }} text-dark d-flex flex-wrap align-items-center gap-2" id="rsExt">
            <i class="bx bx-extension fs-4"></i>
            <div class="flex-grow-1">
                @if (!$ext['paired'])
                    <strong>Set up the SEO Helper extension.</strong> Ubersuggest has no API for us: the helper reads what Ubersuggest shows you in Chrome and runs the look-ups queued here.
                @elseif ($ext['online'])
                    <strong>The SEO Helper is on</strong> (seen {{ $ext['seenAt'] }}). Queued look-ups open in a background tab, one every minute or so.
                @else
                    <strong>The SEO Helper is off</strong>{{ $ext['seenAt'] ? ' (last seen ' . $ext['seenAt'] . ')' : '' }}. Open Chrome, sign in to Ubersuggest, and the queued look-ups run.
                @endif
            </div>
            <a href="{{ route('seo.settings') }}#ext" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Extension settings</a>
            <a href="{{ $ubBase }}" target="_blank" rel="noopener" class="btn btn-sm btn-light"><i class="bx bx-link-external me-1"></i>Open Ubersuggest</a>
        </div>

        <div class="row">
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">Look something up</h4>
                        <p class="small text-secondary">The helper opens it in Ubersuggest and brings the results here. Each uses one of your Ubersuggest searches.</p>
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
                            <button type="submit" class="btn btn-primary w-100"><i class="bx bx-search me-1"></i>Queue the look-up</button>
                        </form>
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
    const R = { data: @json(route('seo.research.data')), queue: @json(route('seo.research.queue')), cancel: @json(route('seo.research.cancel')), track: @json(route('seo.research.track')) };
    const { esc, num } = Seo;
    const st = { tab: 'keyword', siteId: $('#rsSite').val(), query: '', q: '', page: 1 };
    const COLS = {
        keyword: [['Keyword', (r) => '<span class="text-dark">' + esc(r.keyword) + '</span>'], ['Searches / month', (r) => num(r.volume), 1], ['Difficulty', (r) => num(r.difficulty), 1], ['CPC', (r) => r.cpc !== null ? '$' + num(r.cpc, 2) : '—', 1], ['From', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        competitor: [['Domain', (r) => '<span class="text-dark">' + esc(r.domain) + '</span>'], ['Traffic', (r) => num(r.traffic), 1], ['Authority', (r) => num(r.authority), 1], ['Compared with', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        opportunity: [['Site', (r) => '<span class="text-dark">' + esc(r.domain || '') + '</span>'], ['Page', (r) => link(r.url)], ['Authority', (r) => num(r.authority), 1], ['For', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        backlink: [['From', (r) => '<span class="text-dark">' + esc(r.domain || '') + '</span>'], ['Page', (r) => link(r.url)], ['Authority', (r) => num(r.authority), 1], ['To', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
        top_page: [['Page', (r) => link(r.url)], ['Traffic', (r) => num(r.traffic), 1], ['Site', (r) => '<span class="small text-secondary">' + esc(r.query || '') + '</span>']],
    };
    const link = (u) => u ? '<a class="seo-url" href="' + esc(u) + '" target="_blank" rel="noopener" title="' + esc(u) + '">' + esc(u) + '</a>' : '—';
    const JOB = { queued: ['bg-light text-dark', 'waiting'], sent: ['bg-info text-white', 'opening'], done: ['bg-success', 'done'], failed: ['bg-danger', 'failed'] };

    function load() {
        return Seo.get(R.data, st).then((res) => {
            const d = res.data;
            Object.keys(COLS).forEach((k) => $('[data-count="' + k + '"]').text(d.counts[k] || ''));
            const cols = COLS[st.tab];
            const tick = st.tab === 'keyword';
            $('#rsTrackBar').toggleClass('d-none', !tick);
            $('#rsTable').html(d.rows.length ? '<thead><tr>' + (tick ? '<th style="width:28px"><input type="checkbox" class="form-check-input" id="rsAll" aria-label="Tick all"></th>' : '') +
                cols.map((c) => '<th' + (c[2] ? ' class="text-end"' : '') + '>' + c[0] + '</th>').join('') + '</tr></thead><tbody>' +
                d.rows.map((r) => '<tr data-id="' + r.id + '">' + (tick ? '<td><input type="checkbox" class="form-check-input rs-tick" aria-label="Tick"></td>' : '') + cols.map((c) => '<td' + (c[2] ? ' class="text-end"' : '') + '>' + c[1](r) + '</td>').join('') + '</tr>').join('') + '</tbody>'
                : '<tbody><tr><td><div class="seo-empty"><i class="bx bx-bulb"></i><p>Nothing yet.</p><small class="text-secondary">Queue a look-up, or open Ubersuggest with the SEO Helper on: what you look at comes here.</small></div></td></tr></tbody>');
            const cur = $('#rsFrom').val();
            $('#rsFrom').html('<option value="">Every look-up</option>' + Object.keys(d.queries || {}).map((q) => '<option value="' + esc(q) + '"' + (q === cur ? ' selected' : '') + '>' + esc(q) + ' (' + d.queries[q] + ')</option>').join(''));
            $('#rsCaps').text(d.captures ? num(d.captures) + ' captures' + (d.lastCapture ? ', last ' + d.lastCapture : '') : '');
            $('#rsJobs').html(d.jobs.length ? d.jobs.map((j) => '<div class="d-flex align-items-center gap-2 py-1 border-bottom">' +
                '<span class="badge ' + (JOB[j.status] || JOB.queued)[0] + '">' + (JOB[j.status] || JOB.queued)[1] + '</span>' +
                '<div class="flex-grow-1 min-w-0"><div class="text-dark text-truncate">' + esc(j.kindLabel) + ': ' + esc(j.query) + '</div>' +
                '<div class="text-secondary">' + esc(j.at) + (j.site ? ' · ' + esc(j.site) : '') + (j.status === 'done' ? ' · ' + num(j.captured) + ' rows' : '') + (j.error ? ' · <span class="text-danger">' + esc(j.error) + '</span>' : '') + '</div></div>' +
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
    $('#rsTable').on('change', '.rs-tick', ticks).on('change', '#rsAll', function () { $('.rs-tick').prop('checked', this.checked); ticks(); });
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
        Seo.post(R.queue, $(this).serialize()).then((res) => { toastr.success(res.message); load(); });
    });
    $('#rsJobs').on('click', '.rs-cancel', function () { Seo.post(R.cancel, { id: $(this).data('id') }).then((res) => { toastr.success(res.message); load(); }); });
    $('#rsTrack').on('click', function () {
        const ids = $('.rs-tick:checked').map(function () { return $(this).closest('tr').data('id'); }).get();
        Seo.post(R.track, { siteId: $('#rsSiteSel').val(), ids }).then((res) => { toastr.success(res.message); $('.rs-tick, #rsAll').prop('checked', false); ticks(); });
    });

    kindChanged();
    load();
    setInterval(() => { if (!document.hidden) { load(); } }, 30000);
})();
</script>
@endsection
