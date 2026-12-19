@extends('layouts.master')

@section('title') Settings · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div class="seo-page" id="seoSettings">
        @include('seo::_nav', ['active' => 'seo.settings'])

        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="row">
            {{-- Google --}}
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bxl-google me-1"></i>Google: Search Console and Analytics</h4>
                        <p class="small text-secondary">One Google service account reads every site's Search Console and GA4. Its key is kept encrypted and never shown again.</p>
                        <div id="gState"></div>
                        <ol class="seo-steps-list small mt-3">
                            <li>In <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud</a>: make a project, turn on the <strong>Google Search Console API</strong> and the <strong>Google Analytics Data API</strong>.</li>
                            <li>IAM &amp; Admin &gt; Service accounts &gt; Create. Then Keys &gt; Add key &gt; JSON. A .json file downloads.</li>
                            <li>Paste that file below (or pick it) and Save.</li>
                            <li>Add the account's email (shown above once saved) <strong>to each site's Search Console</strong> (Settings &gt; Users and permissions, Restricted is enough) <strong>and to its GA4 property as Viewer</strong> (Admin &gt; Property access management).</li>
                            <li>On Sites, type each site's GA4 property id and press Test.</li>
                        </ol>
                        <form id="gForm" class="mt-2" novalidate>
                            <label for="gJson" class="form-label">Service account key (JSON)</label>
                            <textarea class="form-control font-monospace small" id="gJson" name="json" rows="4" placeholder='{"type": "service_account", "client_email": "…", "private_key": "…"}' autocomplete="off" spellcheck="false"></textarea>
                            <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                                <input type="file" class="form-control form-control-sm w-auto" id="gFile" accept=".json,application/json" aria-label="Or pick the .json file">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save the key</button>
                                <button type="button" class="btn btn-light btn-sm" id="gTest"><i class="bx bx-plug me-1"></i>Test</button>
                                <button type="button" class="btn btn-light btn-sm text-danger" id="gRemove"><i class="bx bx-trash me-1"></i>Remove</button>
                            </div>
                        </form>
                    </div>
                </div>

                {{-- checks --}}
                <div class="card" id="rsOptions">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-3"><i class="bx bx-slider-alt me-1"></i>Checks</h4>
                        <form id="oForm" novalidate>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="oDaily" name="dailyAnalyze" value="1">
                                <label class="form-check-label text-dark" for="oDaily">Check every site once a day (early morning), and keep the day's numbers</label>
                            </div>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" role="switch" id="oResearch" name="autoResearch" value="1">
                                <label class="form-check-label text-dark" for="oResearch">Research every site on Ubersuggest by itself, then let the AI study it all</label>
                            </div>
                            <div class="d-flex align-items-center gap-2 mb-3 ms-4 ps-1">
                                <label for="oResearchDays" class="small text-secondary mb-0">every</label>
                                <input type="number" class="form-control form-control-sm w-auto" id="oResearchDays" name="researchDays" min="3" max="60" step="1">
                                <span class="small text-secondary">days (each research uses about 10 of the day's Ubersuggest searches)</span>
                            </div>
                            <label for="oCrawl" class="form-label">Pages to read in each check</label>
                            <div class="d-flex gap-2 align-items-center">
                                <input type="number" class="form-control w-auto" id="oCrawl" name="crawlLimit" min="5" max="200" step="1">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                            </div>
                            <div class="form-text text-body-secondary">The pages Google shows most come first, then the sitemap. More pages = a longer check.</div>
                        </form>
                        <hr>
                        <form id="pForm" novalidate>
                            <h6 class="text-dark mb-1"><i class="bx bx-mobile-alt me-1"></i>Speed on phones (Core Web Vitals)</h6>
                            <p class="small text-secondary mb-2">With a free Google API key, each check tests the home page and the busiest pages in PageSpeed Insights on a phone: real visitors' loading, tapping and layout-shift numbers, and what to fix first. Make it in Google Cloud &gt; APIs &amp; Services &gt; Credentials &gt; Create credentials &gt; API key, with the PageSpeed Insights API turned on.</p>
                            <div id="pState" class="mb-2"></div>
                            <label for="pKey" class="visually-hidden">PageSpeed Insights API key</label>
                            <div class="d-flex flex-wrap gap-2">
                                <input type="password" class="form-control w-auto flex-grow-1" id="pKey" autocomplete="off" placeholder="AIza…">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-light btn-sm" id="pClear"><i class="bx bx-trash text-danger me-1"></i>Remove</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-xl-6">
                {{-- Ubersuggest --}}
                <div class="card" id="ub">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-bulb me-1"></i>Ubersuggest</h4>
                        <p class="small text-secondary">The automatic research asks Ubersuggest for each website's keywords, competitors, backlinks and link-building chances. Connect your account once: you sign in
                            on Ubersuggest's own page, and DS AXIS never sees your password. A free account is enough. After that it runs on the server by itself, with Chrome closed too.</p>
                        <div id="uState"></div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <a href="{{ route('seo.ubersuggest.connect') }}" class="btn btn-primary btn-sm" id="uConnect"><i class="bx bx-plug me-1"></i><span>Connect Ubersuggest</span></a>
                            <button type="button" class="btn btn-light btn-sm" id="uTest"><i class="bx bx-check-shield me-1"></i>Test</button>
                            <a href="{{ route('seo.research') }}" class="btn btn-light btn-sm" id="uOpen"><i class="bx bx-search-alt me-1"></i>Ubersuggest research</a>
                            <button type="button" class="btn btn-light btn-sm text-danger" id="uOff"><i class="bx bx-unlink me-1"></i>Disconnect</button>
                        </div>
                        <div class="form-text text-body-secondary mt-2">It uses the same daily searches as Ubersuggest's site (asking again about the same website or keyword that day is free).</div>
                    </div>
                </div>

                {{-- Claude --}}
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-bot me-1"></i>AI: Claude</h4>
                        <p class="small text-secondary">Writes the findings, the "what to do" list and the new titles and descriptions. Your own key from
                            <a href="https://console.anthropic.com/" target="_blank" rel="noopener">console.anthropic.com</a> (API keys). Kept encrypted.</p>
                        <div id="aState"></div>
                        <form id="aForm" class="mt-2" novalidate>
                            <label for="aKey" class="form-label">Claude API key</label>
                            <input type="password" class="form-control" id="aKey" name="key" placeholder="sk-ant-…" autocomplete="new-password">
                            <div class="form-text text-body-secondary">Empty keeps the saved key.</div>
                            <div class="row g-2 mt-1">
                                <div class="col-sm-7">
                                    <label for="aModel" class="form-label">Model</label>
                                    <select class="form-select" id="aModel" name="model"></select>
                                </div>
                                <div class="col-sm-5">
                                    <label for="aEffort" class="form-label">How hard it thinks</label>
                                    <select class="form-select" id="aEffort" name="effort">
                                        <option value="low">Low (fast, cheaper)</option>
                                        <option value="medium">Medium</option>
                                        <option value="high">High (slower, deeper)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-light btn-sm" id="aTest"><i class="bx bx-plug me-1"></i>Test</button>
                                <button type="button" class="btn btn-light btn-sm text-danger" id="aClear"><i class="bx bx-trash me-1"></i>Remove my key</button>
                            </div>
                        </form>
                    </div>
                </div>

                {{-- the extension --}}
                <div class="card" id="ext">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-extension me-1"></i>SEO Helper (Chrome extension) <span class="badge bg-light text-dark align-middle">Optional</span></h4>
                        <p class="small text-secondary">The research does not need it. It is for when you look around on Ubersuggest yourself: the keyword ideas, backlinks and
                            top pages you open there are kept here too.</p>
                        <div id="eState"></div>
                        <ol class="seo-steps-list small mt-3">
                            <li><a href="{{ route('seo.settings.ext-download') }}" class="fw-semibold"><i class="bx bx-download"></i> Download the extension</a> and unzip it.</li>
                            <li>In Chrome open <code>chrome://extensions</code>, turn on <strong>Developer mode</strong>, press <strong>Load unpacked</strong> and pick the unzipped folder.</li>
                            <li>Press <strong>Make a key</strong> below, then click the extension's icon and paste the key.</li>
                            <li>Sign in to <a href="{{ rtrim(config('seo.ubersuggest.base'), '/') }}" target="_blank" rel="noopener">Ubersuggest</a> in the same Chrome. What you look at there now comes into SEO Manager.</li>
                        </ol>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary btn-sm" id="eKey"><i class="bx bx-key me-1"></i>Make a key</button>
                            <a href="{{ route('seo.settings.ext-download') }}" class="btn btn-light btn-sm"><i class="bx bx-download me-1"></i>Download</a>
                        </div>
                        <div class="mt-3" id="eNewKey" hidden>
                            <div class="small text-dark mb-1">Your new key (shown only now):</div>
                            <div class="seo-keybox" id="eKeyText"></div>
                            <button type="button" class="btn btn-sm btn-light mt-2" id="eCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                        </div>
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
        google: @json(route('seo.settings.google')), gRemove: @json(route('seo.settings.google-remove')), gTest: @json(route('seo.settings.google-test')),
        ai: @json(route('seo.settings.ai')), aTest: @json(route('seo.settings.ai-test')), options: @json(route('seo.settings.options')), psi: @json(route('seo.settings.psi')),
        ubTest: @json(route('seo.ubersuggest.test')), ubOff: @json(route('seo.ubersuggest.disconnect')),
        key: @json(route('seo.settings.ext-key')), status: @json(route('seo.settings.ext-status')),
    };
    const { esc } = Seo;
    let S = @json($state);
    const MODEL_NAMES = { 'claude-opus-5-5': 'Claude Opus 5.5 (best, the default)', 'claude-sonnet-5-5': 'Claude Sonnet 5.5 (faster)', 'claude-fable-5-2': 'Claude Fable 5.2 (most capable, costs more)', 'claude-haiku-5-5': 'Claude Haiku 5.5 (fastest, cheapest)' };

    function render() {
        const g = S.google;
        $('#gState').html(g.email
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i>' + (g.own ? 'Saved.' : 'Using the key TouristGuidePh already has (RG_GSC_CREDENTIALS) until you save one here.') +
              ' Add this email to each site\'s Search Console and GA4:<div class="seo-keybox mt-2 d-flex align-items-center justify-content-between gap-2"><span id="gEmail">' + esc(g.email) + '</span><button type="button" class="btn btn-sm btn-light" id="gCopy"><i class="bx bx-copy"></i><span class="visually-hidden">Copy</span></button></div></div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>No key yet: Search Console and GA4 are not read.</div>');
        $('#gRemove').toggle(!!g.own);

        const a = S.ai;
        $('#aState').html(a.ready
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i>' + (a.own ? 'Your SEO Manager key is saved.' : 'Using the Claude key from <strong>' + esc(a.source) + '</strong> until you save one here.') + '</div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>No Claude key yet: checks still find problems by the rules, without the AI\'s findings or written fixes.</div>');
        $('#aModel').html(a.models.map((m) => '<option value="' + m + '"' + (m === a.model ? ' selected' : '') + '>' + esc(MODEL_NAMES[m] || m) + '</option>').join(''));
        $('#aEffort').val(a.effort);
        $('#aClear').toggle(!!a.own);

        const o = S.options;
        $('#oDaily').prop('checked', o.dailyAnalyze); $('#oCrawl').val(o.crawlLimit);
        $('#oResearch').prop('checked', o.autoResearch); $('#oResearchDays').val(o.researchDays);
        $('#pState').html(S.speed.own
            ? '<span class="badge bg-success"><i class="bx bx-check me-1"></i>Key saved</span> <span class="small text-secondary">each check tests speed on phones</span>'
            : '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>No key</span> <span class="small text-secondary">speed on phones is not tested</span>');
        $('#pClear').toggle(!!S.speed.own);

        const u = S.ub;
        $('#uState').html(u.connected
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i><strong>Connected</strong>' + (u.email ? ' as ' + esc(u.email) : '') + (u.since ? ' <span class="text-secondary">since ' + esc(u.since) + '</span>' : '') + '</div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>' + esc(u.problem || 'Not connected yet: websites are not researched.') + '</div>');
        $('#uConnect').toggleClass('btn-primary', !u.connected).toggleClass('btn-light', u.connected).find('span').text(u.connected ? 'Connect another account' : 'Connect Ubersuggest');
        $('#uTest, #uOpen, #uOff').toggleClass('d-none', !u.connected);

        ext(S.ext);
    }
    function ext(e) {
        let h;
        if (!e.paired) { h = '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>No key made yet</span>'; }
        else { h = '<span class="badge bg-light text-dark"><i class="bx bx-key me-1"></i>Key ' + esc(e.hint || 'made') + '</span> <span class="small text-secondary">' + (e.seenAt ? 'last used ' + esc(e.seenAt) + (e.version ? ', version ' + esc(e.version) : '') : 'not used yet') + '</span>'; }
        if (e.version && e.latest && e.version !== e.latest) { h += ' <span class="badge bg-info text-white">Version ' + esc(e.latest) + ' is out: download it again</span>'; }
        $('#eState').html(h);
    }

    $('#gFile').on('change', function () {
        const f = this.files[0]; if (!f) { return; }
        const r = new FileReader(); r.onload = () => $('#gJson').val(r.result); r.readAsText(f);
    });
    $('#gForm').on('submit', function (e) {
        e.preventDefault();
        const json = $('#gJson').val().trim();
        if (!json) { toastr.warning('Paste the key or pick the .json file.'); return; }
        Seo.post(R.google, { json }).then((res) => { toastr.success(res.message); $('#gJson').val(''); $('#gFile').val(''); S = res.data; render(); });
    });
    $('#gTest').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.gTest).then((res) => toastr.success(res.message, '', { timeOut: 9000 })).finally(() => $b.prop('disabled', false));
    });
    $('#gRemove').on('click', function () {
        Seo.confirm({ title: 'Remove the Google key?', text: 'Checks stop reading Search Console and GA4 (unless TouristGuidePh\'s key is there).', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.gRemove).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });
    $(document).on('click', '#gCopy', () => Seo.copy($('#gEmail').text()));

    $('#aForm').on('submit', function (e) {
        e.preventDefault();
        Seo.post(R.ai, { key: $('#aKey').val().trim(), model: $('#aModel').val(), effort: $('#aEffort').val() }).then((res) => { toastr.success(res.message); $('#aKey').val(''); S = res.data; render(); });
    });
    $('#aTest').on('click', function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Testing…');
        Seo.post(R.aTest).then((res) => toastr.success(res.message)).finally(() => $b.prop('disabled', false).html('<i class="bx bx-plug me-1"></i>Test'));
    });
    $('#aClear').on('click', function () {
        Seo.confirm({ title: 'Remove your Claude key?', text: 'SEO Manager then uses another module\'s Claude key if there is one.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.ai, { clear: 1, model: $('#aModel').val(), effort: $('#aEffort').val() }).then((res) => { toastr.success('Removed.'); S = res.data; render(); }); }
        });
    });

    $('#uTest').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.ubTest).then((res) => { toastr.success(res.message, '', { timeOut: 8000 }); S = res.data; render(); }, (e) => { if (e && e.data) { S = e.data; render(); } }).finally(() => $b.prop('disabled', false));
    });
    $('#uOff').on('click', function () {
        Seo.confirm({ title: 'Disconnect Ubersuggest?', text: 'The automatic research stops until you connect it again. What came in stays.', okText: 'Disconnect', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.ubOff).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });

    $('#oForm').on('submit', function (e) {
        e.preventDefault();
        Seo.post(R.options, { dailyAnalyze: $('#oDaily').is(':checked') ? 1 : 0, crawlLimit: $('#oCrawl').val(),
            autoResearch: $('#oResearch').is(':checked') ? 1 : 0, researchDays: $('#oResearchDays').val() })
            .then((res) => { toastr.success(res.message); S = res.data; render(); });
    });
    $('#pForm').on('submit', function (e) {
        e.preventDefault();
        const key = $('#pKey').val().trim();
        if (!key) { toastr.warning('Paste the API key first.'); return; }
        Seo.post(R.psi, { key }).then((res) => { toastr.success(res.message); $('#pKey').val(''); S = res.data; render(); });
    });
    $('#pClear').on('click', function () {
        Seo.confirm({ title: 'Remove the PageSpeed key?', text: 'Checks stop testing speed on phones.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.psi, { clear: 1 }).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });

    $('#eKey').on('click', function () {
        const go = () => Seo.post(R.key).then((res) => {
            toastr.success(res.message);
            $('#eKeyText').text(res.data.token); $('#eNewKey').prop('hidden', false);
            S = res.data.state; render();
        });
        if (S.ext.paired) {
            Seo.confirm({ title: 'Make a new key?', text: 'The extension\'s current key stops working; paste the new one in it.', okText: 'Make a new key' }).then((yes) => { if (yes) { go(); } });
        } else { go(); }
    });
    $('#eCopy').on('click', () => Seo.copy($('#eKeyText').text()));

    render();
    setInterval(() => { if (!document.hidden) { Seo.get(R.status, {}, { quiet: true }).then((res) => { S.ext = Object.assign(S.ext, res.data); ext(S.ext); }, () => {}); } }, 15000);
})();
</script>
@endsection
