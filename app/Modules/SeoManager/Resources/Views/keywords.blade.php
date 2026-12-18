@extends('layouts.master')

@section('title') Keywords · SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Keywords @endslot
    @endcomponent

    <div class="seo-page axc" id="seoKeywords">
        @include('seo::_nav', ['active' => 'seo.keywords'])

        @if (empty($sites))
            <div class="card"><div class="card-body"><div class="seo-empty"><i class="bx bx-key"></i><p>Add a website first.</p>
                <a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm mt-2"><i class="bx bx-plus me-1"></i>Add a website</a></div></div></div>
        @else
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
                    <div>
                        <h4 class="card-title text-dark mb-1">Tracked keywords</h4>
                        <p class="text-secondary small mb-0">Each check reads their position, clicks and times seen from Search Console (the last 28 days) and keeps one point a day.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <label class="visually-hidden" for="kwSite">Site</label>
                        <select class="form-select w-auto" id="kwSite">
                            @foreach ($sites as $s)
                                <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }}</option>
                            @endforeach
                        </select>
                        <button type="button" class="btn btn-light" id="kwExport" title="Download the keywords you see (every page of them) as a CSV file: positions, clicks, searches, the pages, what to do, open problems, 30 days of positions and a brief to give an AI"><i class="bx bx-download me-1"></i>Export CSV</button>
                        <button type="button" class="btn btn-primary" id="kwImport"><i class="bx bx-import me-1"></i>Import</button>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3" id="kwShow" role="group" aria-label="Which keywords">
                    <button type="button" class="btn btn-sm btn-light active" data-show="">All <span class="badge bg-light text-dark" data-sum="all"></span></button>
                    <button type="button" class="btn btn-sm btn-light" data-show="ranked">On Google <span class="badge bg-light text-dark" data-sum="ranked"></span></button>
                    <button type="button" class="btn btn-sm btn-light" data-show="top10">Top 10 <span class="badge bg-light text-dark" data-sum="top10"></span></button>
                    <button type="button" class="btn btn-sm btn-light" data-show="striking">Close to the top (4-20) <span class="badge bg-light text-dark" data-sum="striking"></span></button>
                    <button type="button" class="btn btn-sm btn-light" data-show="missing">Not on Google yet</button>
                    <label class="visually-hidden" for="kwQ">Search</label>
                    <input type="search" class="form-control form-control-sm w-auto ms-auto" id="kwQ" placeholder="Search keywords">
                    <button type="button" class="btn btn-sm btn-light" id="kwDelete" disabled><i class="bx bx-trash text-danger me-1"></i>Remove ticked</button>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm seo-table mb-0" id="kwTable">
                        <thead><tr>
                            <th style="width: 28px;"><input type="checkbox" class="form-check-input" id="kwAll" aria-label="Tick all"></th>
                            <th class="seo-sort" data-sort="keyword">Keyword</th>
                            <th class="seo-sort text-end" data-sort="position">Position</th>
                            <th class="text-end">Change</th>
                            <th class="seo-sort text-end" data-sort="clicks">Clicks</th>
                            <th class="seo-sort text-end" data-sort="impressions">Seen</th>
                            <th class="seo-sort text-end is-on" data-sort="volume">Searches / month</th>
                            <th class="seo-sort text-end" data-sort="difficulty">Difficulty</th>
                            <th>Page</th>
                            <th></th>
                        </tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
                <nav class="d-flex justify-content-center mt-2" id="kwPager" aria-label="Pages"></nav>
            </div>
        </div>
        @endif
    </div>

    {{-- import --}}
    <div class="modal fade" id="kwModal" tabindex="-1" aria-labelledby="kwModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="kwModalTitle">Import keywords</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="kwSources"></div>
                    <h6 class="text-dark mt-2">A CSV file</h6>
                    <p class="small text-secondary mb-2">Ubersuggest's export, Google Keyword Planner's, or your own with a "keyword" column (volume, difficulty, cpc and url are read when there).</p>
                    <input type="file" class="form-control mb-3" id="kwFile" accept=".csv,.tsv,.txt,text/csv,text/plain">
                    <h6 class="text-dark">Or paste</h6>
                    <label for="kwText" class="small text-secondary mb-1">One per line; "keyword, volume" works too.</label>
                    <textarea class="form-control" id="kwText" rows="6" placeholder="beach resorts in batangas, 2400&#10;siargao itinerary"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="kwDoImport"><i class="bx bx-import me-1"></i>Import</button>
                </div>
            </div>
        </div>
    </div>

    {{-- one keyword's history --}}
    <div class="modal fade" id="kwHist" tabindex="-1" aria-labelledby="kwHistTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content axc">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="kwHistTitle">Position over time</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><div id="kwHistChart"></div><div class="small text-secondary">Position 1 is the top of Google; lower on the chart is better.</div></div>
            </div>
        </div>
    </div>

    {{-- a keyword's page --}}
    <div class="modal fade" id="kwEdit" tabindex="-1" aria-labelledby="kwEditTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="kwEditForm">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="kwEditTitle">The page for this keyword</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="kwEditId">
                    <label for="kwEditUrl" class="form-label">Page address</label>
                    <input type="url" class="form-control" id="kwEditUrl" placeholder="https://…">
                    <div class="form-text text-body-secondary">When Google shows a different page for it, the check says so.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true])
@if (!empty($sites))
<script>
(function () {
    'use strict';
    const R = {
        data: @json(route('seo.keywords.data')), import: @json(route('seo.keywords.import')), source: @json(route('seo.keywords.import-source')),
        export: @json(route('seo.keywords.export')), save: @json(route('seo.keywords.save')), del: @json(route('seo.keywords.delete')), history: @json(route('seo.keywords.history')),
    };
    const SOURCES = @json($sources);
    const { esc, num, path } = Seo;
    const st = { siteId: String($('#kwSite').val()), show: '', q: '', sort: 'volume', dir: 'desc', page: 1 };
    let rows = [];
    const importModal = new bootstrap.Modal(document.getElementById('kwModal'));
    const histModal = new bootstrap.Modal(document.getElementById('kwHist'));
    const editModal = new bootstrap.Modal(document.getElementById('kwEdit'));

    function load() {
        return Seo.get(R.data, st).then((res) => {
            const d = res.data;
            rows = d.rows;
            $('#kwExport').prop('disabled', !d.total);
            Object.keys(d.summary).forEach((k) => $('[data-sum="' + k + '"]').text(d.summary[k]));
            $('#kwTable tbody').html(rows.length ? rows.map((k) => {
                let ch = '';
                if (k.position !== null && k.previousPosition !== null) {
                    const d = Math.round((k.previousPosition - k.position) * 10) / 10;
                    ch = d > 0 ? '<span class="seo-up" title="Up ' + d + ' places">▲ ' + d + '</span>' : (d < 0 ? '<span class="seo-down" title="Down ' + (-d) + ' places">▼ ' + (-d) + '</span>' : '<span class="text-secondary">=</span>');
                } else if (k.position !== null) { ch = '<span class="small text-secondary">new</span>'; }
                const page = k.rankingUrl || k.targetUrl;
                const wrong = k.targetUrl && k.rankingUrl && path(k.targetUrl).replace(/\/$/, '') !== path(k.rankingUrl).replace(/\/$/, '');
                return '<tr data-id="' + k.id + '"><td><input type="checkbox" class="form-check-input kw-tick" aria-label="Tick ' + esc(k.keyword) + '"></td>' +
                    '<td class="text-dark">' + esc(k.keyword) + (k.source ? ' <span class="badge bg-light text-dark">' + esc(k.source) + '</span>' : '') + '</td>' +
                    '<td class="text-end text-dark fw-semibold">' + (k.position !== null ? num(k.position, 1) : '<span class="text-secondary fw-normal">—</span>') + '</td>' +
                    '<td class="text-end">' + ch + '</td><td class="text-end">' + num(k.clicks) + '</td><td class="text-end">' + num(k.impressions) + '</td>' +
                    '<td class="text-end">' + num(k.volume) + '</td><td class="text-end">' + num(k.difficulty) + '</td>' +
                    '<td class="small">' + (page ? '<a class="seo-url" style="max-width:220px" href="' + esc(page) + '" target="_blank" rel="noopener" title="' + esc(page) + '">' + esc(path(page)) + '</a>' : '<span class="text-secondary">—</span>') +
                    (wrong ? ' <i class="bx bx-error text-warning" title="Google shows a different page than the one you chose (' + esc(path(k.targetUrl)) + ')"></i>' : '') + '</td>' +
                    '<td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-light kw-hist" title="Position over time"><i class="bx bx-line-chart"></i><span class="visually-hidden">History</span></button> ' +
                    '<button type="button" class="btn btn-sm btn-light kw-edit" title="Set its page"><i class="bx bx-link"></i><span class="visually-hidden">Set its page</span></button></td></tr>';
            }).join('') : '<tr><td colspan="10"><div class="seo-empty"><i class="bx bx-key"></i><p>No keywords here.</p><small class="text-secondary">Press Import.</small></div></td></tr>');
            $('#kwAll').prop('checked', false); ticks();
            pager(d.page, d.pages);
        });
    }
    function pager(page, pages) {
        if (pages <= 1) { $('#kwPager').html(''); return; }
        let h = '<ul class="pagination pagination-sm mb-0">';
        for (let p = Math.max(1, page - 5); p <= Math.min(pages, page + 5); p++) { h += '<li class="page-item' + (p === page ? ' active' : '') + '"><button type="button" class="page-link" data-page="' + p + '">' + p + '</button></li>'; }
        $('#kwPager').html(h + '</ul>');
    }
    const ticks = () => $('#kwDelete').prop('disabled', !$('.kw-tick:checked').length);
    $('#kwTable').on('change', '.kw-tick', ticks);
    $('#kwAll').on('change', function () { $('.kw-tick').prop('checked', this.checked); ticks(); });
    $('#kwPager').on('click', '[data-page]', function () { st.page = Number($(this).data('page')); load(); });
    $('#kwSite').on('change', function () { st.siteId = this.value; st.page = 1; load(); });
    $('#kwShow').on('click', '[data-show]', function () { $('#kwShow [data-show]').removeClass('active'); $(this).addClass('active'); st.show = $(this).data('show'); st.page = 1; load(); });
    let t = null;
    $('#kwQ').on('input', function () { clearTimeout(t); t = setTimeout(() => { st.q = this.value.trim(); st.page = 1; load(); }, 300); });
    $('#kwTable').on('click', '.seo-sort', function () {
        const k = $(this).data('sort');
        st.dir = st.sort === k && st.dir === 'desc' ? 'asc' : (k === 'position' || k === 'keyword' ? 'asc' : 'desc');
        if (st.sort !== k && (k === 'position' || k === 'keyword')) { st.dir = 'asc'; }
        st.sort = k; st.page = 1;
        $('.seo-sort').removeClass('is-on'); $(this).addClass('is-on');
        load();
    });
    $('#kwDelete').on('click', function () {
        const ids = $('.kw-tick:checked').map(function () { return $(this).closest('tr').data('id'); }).get();
        Seo.confirm({ title: 'Remove ' + ids.length + ' keyword(s)?', text: 'They stop being tracked. Their history is kept.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.del, { ids }).then((res) => { toastr.success(res.message); load(); }); }
        });
    });

    // export: the site, the "which keywords" button, the search and the sort you see
    $('#kwExport').on('click', function () {
        Seo.download(R.export, { siteId: st.siteId, show: st.show, q: st.q, sort: st.sort, dir: st.dir });
    });

    // import
    $('#kwImport').on('click', function () {
        const src = SOURCES[st.siteId] || {};
        $('#kwSources').html(Object.keys(src).length ? '<h6 class="text-dark">From DS AXIS</h6>' + Object.keys(src).map((k) => '<button type="button" class="btn btn-outline-primary btn-sm me-2 mb-2 kw-src" data-src="' + esc(k) + '"><i class="bx bx-data me-1"></i>' + esc(src[k][0]) + (src[k][1] !== null ? ' (' + num(src[k][1]) + ')' : '') + '</button>').join('') + '<hr>' : '');
        $('#kwFile').val(''); $('#kwText').val('');
        importModal.show();
    });
    $('#kwSources').on('click', '.kw-src', function () {
        const $b = $(this).prop('disabled', true).append(' <i class="bx bx-loader-alt bx-spin"></i>');
        Seo.post(R.source, { siteId: st.siteId, source: $b.data('src') }).then((res) => { toastr.success(res.message); importModal.hide(); load(); }).finally(() => $b.prop('disabled', false).find('.bx-spin').remove());
    });
    $('#kwDoImport').on('click', function () {
        const fd = new FormData();
        fd.append('siteId', st.siteId);
        const f = document.getElementById('kwFile').files[0];
        if (f) { fd.append('file', f); } else { fd.append('text', $('#kwText').val()); }
        const $b = $(this).prop('disabled', true);
        Seo.post(R.import, fd).then((res) => { toastr.success(res.message); importModal.hide(); load(); }).finally(() => $b.prop('disabled', false));
    });

    // history
    $('#kwTable').on('click', '.kw-hist', function () {
        const id = $(this).closest('tr').data('id');
        Seo.get(R.history, { id }).then((res) => {
            $('#kwHistTitle').text('"' + res.data.keyword + '" on Google');
            histModal.show();
            const pts = res.data.points.filter((p) => p.position !== null);
            setTimeout(() => {
                if (!pts.length) { AxisCharts.clear('#kwHistChart'); $('#kwHistChart').html('<div class="axc-empty"><i class="bx bx-line-chart"></i><p>No positions yet</p><small>Each check adds one.</small></div>'); return; }
                $('#kwHistChart').empty();
                AxisCharts.render('#kwHistChart', AxisCharts.base('line', {
                    series: [{ name: 'Position', data: pts.map((p) => [new Date(p.day + 'T00:00:00').getTime(), p.position]) }],
                    colors: [AxisCharts.palette.series[0]],
                    markers: { size: pts.length < 30 ? 4 : 0 },
                    xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d' } },
                    yaxis: { reversed: true, min: 1, decimalsInFloat: 0, labels: { formatter: (v) => Math.round(v) } },
                    tooltip: { x: { format: 'MMM d, yyyy' }, y: { formatter: (v) => 'position ' + v } },
                    legend: { show: false },
                }));
            }, 250);
        });
    });

    // its page
    $('#kwTable').on('click', '.kw-edit', function () {
        const k = rows.find((r) => r.id === $(this).closest('tr').data('id'));
        $('#kwEditId').val(k.id); $('#kwEditUrl').val(k.targetUrl || ''); $('#kwEditTitle').text('The page for "' + k.keyword + '"');
        editModal.show();
    });
    $('#kwEditForm').on('submit', function (e) {
        e.preventDefault();
        Seo.post(R.save, { id: $('#kwEditId').val(), targetUrl: $('#kwEditUrl').val() }).then((res) => { toastr.success(res.message); editModal.hide(); load(); });
    });

    load();
})();
</script>
@endif
@endsection
