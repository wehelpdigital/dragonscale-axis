@extends('layouts.master')

@section('title') Problems · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Problems @endslot
    @endcomponent

    <div class="seo-page" id="seoIssues">
        @include('seo::_nav', ['active' => 'seo.issues'])

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                    <div>
                        <h4 class="card-title text-dark mb-1">Problems to fix</h4>
                        <p class="text-secondary small mb-0">
                            <span class="badge bg-success-subtle text-success"><i class="bx bx-check-shield me-1"></i>DS AXIS can change it</span>
                            Approve changes the live page (anee.io and TouristGuide.ph titles and descriptions); every change can be undone.
                            The rest become a to-do with the exact change to make by hand.
                        </p>
                    </div>
                </div>

                <ul class="nav nav-tabs seo-tabs mt-3" role="tablist" id="isViews">
                    @foreach (['open' => 'Open', 'todo' => 'To do by hand', 'fixed' => 'Fixed', 'dismissed' => 'Dismissed', 'changes' => 'Changes made'] as $k => $label)
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link{{ $view === $k ? ' active' : '' }}" data-view="{{ $k }}" role="tab" aria-selected="{{ $view === $k ? 'true' : 'false' }}">
                                {{ $label }} <span class="badge bg-light text-dark ms-1" data-count="{{ $k }}"></span>
                            </button>
                        </li>
                    @endforeach
                </ul>

                <div class="d-flex flex-wrap gap-2 align-items-center py-3" id="isFilters">
                    <label class="visually-hidden" for="isSite">Site</label>
                    <select class="form-select form-select-sm w-auto" id="isSite">
                        <option value="">All sites</option>
                        @foreach ($sites as $s)
                            <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }}</option>
                        @endforeach
                    </select>
                    <label class="visually-hidden" for="isSev">How serious</label>
                    <select class="form-select form-select-sm w-auto seo-filter" id="isSev" data-key="severity">
                        <option value="">Every level</option>
                        <option value="critical">Critical</option><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option>
                    </select>
                    <label class="visually-hidden" for="isCat">Kind</label>
                    <select class="form-select form-select-sm w-auto seo-filter" id="isCat" data-key="category">
                        <option value="">Every kind</option>
                        <option value="technical">Technical</option><option value="content">Content</option><option value="schema">Structured data</option>
                        <option value="social">Social sharing</option><option value="search">Google search</option>
                        <option value="visitors">Visitors</option><option value="keywords">Keywords</option><option value="links">Links</option>
                        <option value="growth">Growth ideas</option>
                    </select>
                    <label class="visually-hidden" for="isFix">Who fixes it</label>
                    <select class="form-select form-select-sm w-auto seo-filter" id="isFix" data-key="fixType">
                        <option value="">Anyone</option>
                        <option value="auto">DS AXIS can change it</option>
                        <option value="manual">By hand</option>
                    </select>
                    <label class="visually-hidden" for="isQ">Search</label>
                    <input type="search" class="form-control form-control-sm w-auto" id="isQ" placeholder="Search problems or pages">
                    <div class="dropdown ms-auto" id="isExportBox">
                        <button type="button" class="btn btn-sm btn-light dropdown-toggle" id="isExport" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bx bx-download me-1"></i>Export CSV
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end seo-export-menu" aria-labelledby="isExport">
                            <li><span class="dropdown-item-text small text-secondary">Each row has the problem, its evidence, the change to make, how to fix it, the page as last read and a brief to give an AI.</span></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><button type="button" class="dropdown-item" data-export="list"><span class="text-dark">This list</span> <span class="badge bg-light text-dark" id="isExportCount"></span>
                                <small class="d-block text-secondary">The tab and the filters you see, every page of it</small></button></li>
                            <li><button type="button" class="dropdown-item" data-export="tofix"><span class="text-dark">Everything still to fix</span>
                                <small class="d-block text-secondary">Open and To do by hand together, with your filters</small></button></li>
                        </ul>
                    </div>
                </div>

                <div id="isList" aria-live="polite"></div>
                <nav class="d-flex justify-content-center mt-2" id="isPager" aria-label="Pages"></nav>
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
        data: @json(route('seo.issues.data')), fixes: @json(route('seo.fixes.data')),
        export: @json(route('seo.issues.export')), approve: @json(route('seo.issues.approve')), done: @json(route('seo.issues.done')), dismiss: @json(route('seo.issues.dismiss')),
        reopen: @json(route('seo.issues.reopen')), suggest: @json(route('seo.issues.suggest')), undo: @json(route('seo.fixes.undo')),
    };
    const { esc, path } = Seo;
    const st = { view: @json($view), siteId: @json($siteId ? (string) $siteId : ''), page: 1, q: '', filters: {} };

    function params() {
        return Object.assign({ view: st.view, siteId: st.siteId, page: st.page, q: st.q }, st.filters);
    }
    function load() {
        $('#isExportBox').toggleClass('d-none', st.view === 'changes');
        if (st.view === 'changes') { return loadChanges(); }
        $('#isFilters .seo-filter, #isQ').prop('disabled', false);
        return Seo.get(R.data, params()).then((res) => {
            const d = res.data;
            $('#isExportCount').text(d.total ? d.total + (d.total === 1 ? ' problem' : ' problems') : 'empty');
            $('[data-export="list"]').prop('disabled', !d.total);
            Object.keys(d.counts).forEach((k) => $('[data-count="' + k + '"]').text(d.counts[k] || ''));
            $('#isList').html(d.rows.length ? d.rows.map((i) => Seo.issueCard(i, { site: !st.siteId })).join('')
                : '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing here.</p><small class="text-secondary">' + (st.view === 'open' ? 'Run a check on a site to find problems.' : '') + '</small></div>');
            pager(d.page, d.pages);
        });
    }
    function loadChanges() {
        $('#isFilters .seo-filter, #isQ').prop('disabled', true);
        $('#isPager').html('');
        return Seo.get(R.fixes, { siteId: st.siteId }).then((res) => {
            const rows = res.data;
            $('[data-count="changes"]').text(rows.length || '');
            $('#isList').html(rows.length ? '<div class="table-responsive"><table class="table table-sm seo-table"><thead><tr><th>When</th><th>Site / page</th><th>Changed</th><th>Before</th><th>After</th><th>By</th><th></th></tr></thead><tbody>' +
                rows.map((l) => '<tr><td class="small text-secondary text-nowrap">' + esc(l.at) + '</td>' +
                    '<td><div class="text-dark">' + esc(l.site || '') + '</div>' + (l.url ? '<a class="small seo-url" href="' + esc(l.url) + '" target="_blank" rel="noopener">' + esc(path(l.url)) + '</a>' : '') + '<div class="small text-secondary">' + esc(l.where) + '</div></td>' +
                    '<td class="small text-dark">' + (l.field === 'title' ? 'Page title' : 'Meta description') + '</td>' +
                    '<td class="small text-secondary">' + esc(l.before || '(empty)') + '</td><td class="small text-dark">' + esc(l.after || '(empty)') + '</td>' +
                    '<td class="small text-secondary">' + esc(l.by || '') + '</td>' +
                    '<td class="text-end">' + (l.undoneAt ? '<span class="badge bg-secondary">Undone ' + esc(l.undoneAt) + '</span>' : '<button type="button" class="btn btn-sm btn-light seo-undo-row" data-id="' + l.id + '"><i class="bx bx-undo me-1"></i>Undo</button>') + '</td></tr>').join('') +
                '</tbody></table></div>' : '<div class="seo-empty"><i class="bx bx-history"></i><p>No changes yet.</p><small class="text-secondary">When you approve a fix DS AXIS can make, it shows here with the old text.</small></div>');
        });
    }
    $('#isList').on('click', '.seo-undo-row', function () {
        const id = $(this).data('id');
        Seo.confirm({ title: 'Undo this change?', text: 'The page gets its old text back.', okText: 'Undo', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.undo, { id }).then((res) => { toastr.success(res.message); load(); }); }
        });
    });
    function pager(page, pages) {
        if (pages <= 1) { $('#isPager').html(''); return; }
        let h = '<ul class="pagination pagination-sm mb-0">';
        for (let p = 1; p <= pages; p++) { h += '<li class="page-item' + (p === page ? ' active' : '') + '"><button type="button" class="page-link" data-page="' + p + '">' + p + '</button></li>'; }
        $('#isPager').html(h + '</ul>');
    }
    $('#isPager').on('click', '[data-page]', function () { st.page = Number($(this).data('page')); load(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
    $('#isViews').on('click', '[data-view]', function () {
        $('#isViews .nav-link').removeClass('active').attr('aria-selected', 'false');
        $(this).addClass('active').attr('aria-selected', 'true');
        st.view = $(this).data('view'); st.page = 1; load();
    });
    $('#isSite').on('change', function () { st.siteId = this.value; st.page = 1; load(); });
    $('.seo-filter').on('change', function () { st.filters[$(this).data('key')] = this.value; st.page = 1; load(); });
    let t = null;
    $('#isQ').on('input', function () { clearTimeout(t); t = setTimeout(() => { st.q = this.value.trim(); st.page = 1; load(); }, 300); });

    $('#isExportBox').on('click', '[data-export]', function () {
        const p = Object.assign({ siteId: st.siteId, q: st.q }, st.filters);
        p.view = $(this).data('export') === 'tofix' ? 'tofix' : st.view;
        Seo.download(R.export, p);
    });

    Seo.bindIssues($('#isList'), R, () => load());
    // ?category=growth (the research report's "To-dos in Problems")
    const qCat = new URLSearchParams(location.search).get('category');
    if (qCat && Array.from(document.querySelectorAll('#isCat option')).some((o) => o.value === qCat)) { $('#isCat').val(qCat); st.filters.category = qCat; }
    load();
})();
</script>
@endsection
