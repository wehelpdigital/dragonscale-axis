@extends('layouts.master')

@section('title') Sites · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Sites @endslot
    @endcomponent

    <div class="seo-page" id="seoSites">
        @include('seo::_nav', ['active' => 'seo.sites'])

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                    <div>
                        <h4 class="card-title text-dark mb-1">Websites</h4>
                        <p class="text-secondary small mb-0">Each website belongs to one of our businesses; a business can have several.
                            @if ($googleEmail)
                                Search Console and GA4 are read as <code>{{ $googleEmail }}</code>.
                            @else
                                <a href="{{ route('seo.settings') }}">Add the Google key in Settings</a> to connect Search Console and GA4.
                            @endif
                        </p>
                    </div>
                    <button type="button" class="btn btn-primary" id="seoAdd"><i class="bx bx-plus me-1"></i>Add a website</button>
                </div>
                <div id="seoList" aria-live="polite"></div>
            </div>
        </div>
    </div>

    {{-- add / edit --}}
    <div class="modal fade" id="seoSiteModal" tabindex="-1" aria-labelledby="seoSiteModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <form class="modal-content" id="seoSiteForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="seoSiteModalTitle">Add a website</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id" id="sfId">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="sfBusiness" class="form-label">Business <span class="text-danger">*</span></label>
                            <select class="form-select" id="sfBusiness" name="businessKey" required>
                                <option value="">Pick one</option>
                                @foreach ($businesses as $b)
                                    <option value="{{ $b['key'] }}" data-website="{{ $b['website'] }}">{{ $b['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="sfName" class="form-label">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="sfName" name="name" maxlength="120" placeholder="TouristGuide.ph" required>
                        </div>
                        <div class="col-md-6">
                            <label for="sfUrl" class="form-label">Address <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="sfUrl" name="url" maxlength="255" placeholder="https://touristguide.ph" required>
                        </div>
                        <div class="col-md-6">
                            <label for="sfSitemap" class="form-label">Sitemap <small class="text-secondary">(optional)</small></label>
                            <input type="text" class="form-control" id="sfSitemap" name="sitemapUrl" maxlength="500" placeholder="https://touristguide.ph/sitemap.xml">
                            <div class="form-text text-body-secondary">Empty = the address + /sitemap.xml</div>
                        </div>
                        <div class="col-md-6">
                            <label for="sfGsc" class="form-label">Search Console property <small class="text-secondary">(optional)</small></label>
                            <input type="text" class="form-control" id="sfGsc" name="gscProperty" maxlength="255" placeholder="sc-domain:touristguide.ph">
                            <div class="form-text text-body-secondary">Empty = found by itself when you press Test.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="sfGa" class="form-label">GA4 property id <small class="text-secondary">(optional)</small></label>
                            <input type="text" class="form-control" id="sfGa" name="ga4PropertyId" maxlength="40" placeholder="412345678" inputmode="numeric">
                            <div class="form-text text-body-secondary">GA4 &gt; Admin &gt; Property details &gt; Property ID (a number, not G-XXXX).</div>
                        </div>
                        <div class="col-12">
                            <label for="sfNotes" class="form-label">Notes <small class="text-secondary">(optional; the AI reads them)</small></label>
                            <textarea class="form-control" id="sfNotes" name="notes" rows="2" maxlength="2000" placeholder="Who the site is for, what counts as a sale…"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="sfSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- test result --}}
    <div class="modal fade" id="seoTestModal" tabindex="-1" aria-labelledby="seoTestTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="seoTestTitle">Connection test</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="seoTestBody"></div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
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
        data: @json(route('seo.sites.data')), save: @json(route('seo.sites.save')), del: @json(route('seo.sites.delete')),
        test: @json(route('seo.sites.test')), analyze: @json(route('seo.sites.analyze')), site: @json(route('seo.site')),
        keywords: @json(route('seo.keywords')), settings: @json(route('seo.settings')),
    };
    const BIZ = @json($businesses);
    const { esc } = Seo;
    let sites = @json($sites);
    const modal = new bootstrap.Modal(document.getElementById('seoSiteModal'));
    const testModal = new bootstrap.Modal(document.getElementById('seoTestModal'));

    function render() {
        if (!sites.length) {
            $('#seoList').html('<div class="seo-empty"><i class="bx bx-globe"></i><p>No websites yet.</p><small class="text-secondary">Press Add a website.</small></div>');
            return;
        }
        let html = '';
        BIZ.forEach((b) => {
            const mine = sites.filter((s) => s.businessKey === b.key);
            if (!mine.length) { return; }
            html += '<div class="seo-biz-head" style="--biz:' + esc(b.color) + '">' + (b.icon ? '<img src="' + esc(b.icon) + '" alt="">' : '<span class="seo-biz-dot"></span>') +
                '<h5 class="mb-0 text-dark">' + esc(b.name) + '</h5><span class="small text-secondary">' + mine.length + ' site(s)</span></div>';
            html += '<div class="table-responsive mb-3"><table class="table table-sm align-middle seo-table mb-0"><thead><tr>' +
                '<th class="text-secondary">Site</th><th class="text-secondary">Score</th><th class="text-secondary">Connections</th><th class="text-secondary">Open problems</th><th class="text-secondary">Last check</th><th></th></tr></thead><tbody>' +
                mine.map((s) => '<tr data-id="' + s.id + '">' +
                    '<td><a class="text-dark fw-semibold" href="' + R.site + '?id=' + s.id + '">' + esc(s.name) + '</a><div class="small text-secondary">' + esc(s.host) +
                    (s.canFix ? ' · <span class="text-success"><i class="bx bx-check-shield"></i> DS AXIS can change its titles</span>' : '') + '</div></td>' +
                    '<td>' + Seo.scoreRing(s.score) + '</td>' +
                    '<td>' + Seo.connBadge(s.gscStatus, 'Search Console', s.gscError) + ' ' + Seo.connBadge(s.gaStatus, 'GA4', s.gaError) +
                    (s.gscError || s.gaError ? '<div class="small text-danger mt-1">' + esc(s.gscError || s.gaError) + '</div>' : '') + '</td>' +
                    '<td class="text-dark">' + (s.open || 0) + '</td>' +
                    '<td class="small text-secondary">' + (s.running ? '<i class="bx bx-loader-alt bx-spin me-1"></i>' + (s.running === 'queued' ? 'waiting' : 'running') : esc(s.lastAnalyzedAt || 'never')) + '</td>' +
                    '<td class="text-end text-nowrap">' +
                    '<button type="button" class="btn btn-sm btn-primary seo-run"' + (s.running ? ' disabled' : '') + '><i class="bx bx-play me-1"></i>Analyze</button> ' +
                    '<button type="button" class="btn btn-sm btn-light seo-test" title="Test Search Console and GA4"><i class="bx bx-plug me-1"></i>Test</button> ' +
                    '<button type="button" class="btn btn-sm btn-light seo-edit" title="Edit"><i class="bx bx-edit"></i><span class="visually-hidden">Edit</span></button> ' +
                    '<button type="button" class="btn btn-sm btn-light seo-del" title="Remove"><i class="bx bx-trash text-danger"></i><span class="visually-hidden">Remove</span></button>' +
                    '</td></tr>').join('') + '</tbody></table></div>';
        });
        $('#seoList').html(html);
    }
    function reload() { return Seo.get(R.data).then((res) => { sites = res.data; render(); }); }
    const byId = (id) => sites.find((s) => String(s.id) === String(id));

    function open(site) {
        const f = document.getElementById('seoSiteForm');
        f.reset();
        $('#sfId').val(site ? site.id : '');
        $('#seoSiteModalTitle').text(site ? 'Edit ' + site.name : 'Add a website');
        if (site) {
            $('#sfBusiness').val(site.businessKey); $('#sfName').val(site.name); $('#sfUrl').val(site.url);
            $('#sfSitemap').val(site.sitemapUrl || ''); $('#sfGsc').val(site.gscProperty || ''); $('#sfGa').val(site.ga4PropertyId || ''); $('#sfNotes').val(site.notes || '');
        }
        $('#seoSiteForm .is-invalid').removeClass('is-invalid');
        modal.show();
    }
    $('#sfBusiness').on('change', function () {
        // a new site: fill the name and address from the business when they are empty
        const opt = this.selectedOptions[0];
        if (!$('#sfId').val() && opt && opt.value) {
            if (!$('#sfName').val()) { $('#sfName').val(opt.textContent.trim()); }
            if (!$('#sfUrl').val() && opt.dataset.website) { $('#sfUrl').val(opt.dataset.website); }
        }
    });
    $('#seoAdd').on('click', () => open(null));
    $('#seoSiteForm').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#sfSave').prop('disabled', true);
        Seo.post(R.save, $(this).serialize()).then((res) => {
            toastr.success(res.message); modal.hide(); reload();
        }, (err) => {
            const errs = err && err.data && err.data.errors;
            if (errs) { Object.keys(errs).forEach((k) => $('#seoSiteForm [name="' + k + '"]').addClass('is-invalid')); }
        }).finally(() => $b.prop('disabled', false));
    });

    $('#seoList').on('click', '.seo-edit', function () { open(byId($(this).closest('tr').data('id'))); });
    $('#seoList').on('click', '.seo-del', function () {
        const s = byId($(this).closest('tr').data('id'));
        Seo.confirm({ title: 'Remove ' + s.name + '?', text: 'Its problems, its things to do and its tracked keywords are hidden with it. The website itself is not touched.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.del, { id: s.id }).then((res) => { toastr.success(res.message); reload(); }); }
        });
    });
    $('#seoList').on('click', '.seo-run', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.analyze, { id: $(this).closest('tr').data('id') }).then((res) => { toastr.success(res.message); reload(); }, () => $b.prop('disabled', false));
    });
    $('#seoList').on('click', '.seo-test', function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Testing…');
        const show = (d, msg) => {
            const row = (r, label) => r ? '<div class="d-flex gap-2 mb-2"><i class="bx ' + (r.ok ? 'bx-check-circle text-success' : 'bx-error-circle text-danger') + ' fs-4"></i><div><strong class="text-dark">' + label + '</strong><div class="small text-dark">' + esc(r.message) + '</div></div></div>' : '';
            let h = msg ? '<p class="text-dark">' + esc(msg) + '</p>' : '';
            if (d) {
                h += row(d.gsc, 'Search Console') + row(d.ga, 'Google Analytics 4');
                if (d.properties && d.properties.length) { h += '<div class="small text-secondary mt-2">Search Console properties ' + esc(d.email) + ' can read: ' + d.properties.map((p) => '<code>' + esc(p) + '</code>').join(', ') + '</div>'; }
                if (d.gsc && !d.gsc.ok || d.ga && !d.ga.ok) {
                    h += '<div class="alert alert-light text-dark small mt-3 mb-0"><strong>To connect:</strong> add <code>' + esc(d.email) + '</code> in Search Console &gt; Settings &gt; Users and permissions (Restricted is enough), and in GA4 &gt; Admin &gt; Property access management as Editor (Viewer only reads; Editor lets DS AXIS change GA4 settings from the Action plan). Then Test again.</div>';
                }
                if (d.site) { const i = sites.findIndex((s) => s.id === d.site.id); if (i >= 0) { sites[i] = Object.assign(sites[i], d.site); render(); } }
            }
            $('#seoTestBody').html(h);
            testModal.show();
        };
        Seo.post(R.test, { id: $(this).closest('tr').data('id') }, { quiet: true }).then((res) => show(res.data, null), (err) => show(err && err.data, err && err.message))
            .finally(() => $b.prop('disabled', false).html('<i class="bx bx-plug me-1"></i>Test'));
    });

    render();
    reload();
    if (new URLSearchParams(location.search).get('add')) { open(null); }
})();
</script>
@endsection
