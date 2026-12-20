@extends('layouts.master')

@section('title') Action plan · SEO Manager @endsection

@section('css')
@include('seo::_css')
<style>
    /* SEO Manager > Action plan */
    .ap-companies { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: thin; }
    .ap-company { flex: none; display: flex; align-items: center; gap: 8px; border: 1px solid rgba(11, 11, 11, .12); border-radius: 22px; background: #fff; padding: 7px 14px; color: #191919; font-size: 13.5px; }
    .ap-company:hover { background: #f6f8fb; }
    .ap-company.is-on { border-color: #556ee6; background: #eef2ff; font-weight: 600; }
    .ap-dot { width: 10px; height: 10px; border-radius: 50%; background: var(--biz, #556ee6); flex: none; }
    .ap-batches { display: flex; gap: 10px; overflow-x: auto; padding: 2px 2px 8px; scrollbar-width: thin; }
    .ap-batch { flex: 0 0 190px; text-align: left; border: 1px solid rgba(11, 11, 11, .1); border-radius: 10px; background: #fff; padding: 10px 12px; color: #191919; }
    .ap-batch:hover { border-color: #a6b0e8; }
    .ap-batch.is-on { border-color: #556ee6; box-shadow: 0 0 0 1px #556ee6; }
    .ap-batch-name { font-weight: 600; font-size: 14px; display: flex; align-items: center; justify-content: space-between; gap: 6px; }
    .ap-bar { height: 6px; border-radius: 3px; background: #e6e9f2; overflow: hidden; margin: 8px 0 6px; }
    .ap-bar > span { display: block; height: 100%; background: #0a8a3a; border-radius: 3px; }
    .ap-batch small { display: block; color: #555b6d; font-size: 12px; }
    .ap-batch small.is-bad { color: #b42318; font-weight: 600; }
    .ap-item { border: 1px solid rgba(11, 11, 11, .08); border-left: 4px solid #ced4da; border-radius: 8px; background: #fff; padding: 14px 16px; margin-bottom: 12px; }
    .ap-item[data-impact="high"] { border-left-color: #257de0; }
    .ap-item[data-impact="medium"] { border-left-color: #84b9f3; }
    .ap-item.is-done { background: #fbfdfb; }
    .ap-item.is-skipped { background: #fafafa; }
    .ap-item.is-skipped .ap-title { color: #555b6d; }
    .ap-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 6px; font-size: 12px; }
    .ap-meta .badge { font-weight: 500; font-size: 12px; }
    .ap-title { color: #191919; font-size: 15px; font-weight: 600; margin: 0 0 4px; overflow-wrap: anywhere; }
    .ap-what { color: #191919; margin: 8px 0 6px; white-space: pre-line; overflow-wrap: anywhere; }
    .ap-why { color: #555b6d; font-size: 13px; margin: 0; white-space: pre-line; overflow-wrap: anywhere; }
    .ap-from { color: #555b6d; font-size: 12px; margin-top: 6px; }
    .ap-acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; }
    .ap-check { display: flex; gap: 10px; align-items: flex-start; border-radius: 8px; padding: 10px 12px; margin-top: 10px; background: #f4f6fb; }
    .ap-check > i { font-size: 20px; line-height: 1.2; flex: none; color: #4b5563; }
    .ap-check.is-ok { background: #e8f6ee; }
    .ap-check.is-ok > i { color: #06752e; }
    .ap-check.is-changed { background: #eef2ff; }
    .ap-check.is-changed > i { color: #3730a3; }
    .ap-check.is-bad { background: #fdf1f0; }
    .ap-check.is-bad > i { color: #b42318; }
    .ap-check strong { color: #191919; font-size: 13.5px; }
    .ap-check p { color: #191919; font-size: 13px; margin: 2px 0 0; overflow-wrap: anywhere; }
    .ap-check small { color: #555b6d; display: block; margin-top: 4px; }
    .ap-check ul { margin: 6px 0 0; padding-left: 0; list-style: none; font-size: 12.5px; color: #191919; }
    .ap-check li { padding: 3px 0; overflow-wrap: anywhere; }
    .ap-more { background: none; border: 0; padding: 0; color: #4458b8; font-size: 12.5px; }
    .ap-more:hover { text-decoration: underline; }
    .ap-sub { border-top: 1px solid #eef0f4; margin-top: 12px; padding-top: 12px; }
    .ap-found { border: 1px solid #eef0f4; border-radius: 8px; padding: 10px 12px; height: 100%; }
    .ap-found h6 { color: #191919; font-size: 13.5px; margin: 0 0 4px; }
    .ap-found p { color: #374151; font-size: 13px; margin: 0; }
    .ap-src { display: flex; flex-wrap: wrap; gap: 6px; }
    .ap-src span { font-size: 12px; border-radius: 12px; padding: 3px 10px; background: #e8f6ee; color: #06752e; }
    .ap-src span.is-no { background: #eef0f4; color: #4b5563; }
    .ap-filters { display: flex; flex-wrap: wrap; gap: 6px; }
    .ap-loading { color: #555b6d; padding: 28px 0; text-align: center; }
    @media (max-width: 575.98px) {
        .ap-item { padding: 12px; }
        .ap-acts .btn { flex: 1 1 auto; }
        .ap-batch { flex-basis: 165px; }
        .ap-head-acts { width: 100%; }
        .ap-head-acts .btn { flex: 1 1 auto; }
    }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Action plan @endslot
    @endcomponent

    <div class="seo-page" id="seoPlans">
        @include('seo::_nav', ['active' => 'seo.plans'])

        @if (empty($companies))
            <div class="card"><div class="card-body"><div class="seo-empty"><i class="bx bx-task"></i><p>Add a website first.</p>
                <small class="text-secondary">Then DS AXIS reads everything about it and writes what there is to do, in batches.</small>
                <div class="seo-empty-acts mt-3"><a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm"><i class="bx bx-plus"></i>Add a website</a></div></div></div></div>
        @else
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
                    <div style="flex: 1 1 320px;">
                        <h4 class="card-title mb-1 text-dark">Action plan</h4>
                        <p class="text-secondary small mb-0">Everything there is to do for a company, found in all its data read together: page checks, Search Console, Analytics, goals, visitor behaviour, keywords, Ubersuggest and speed.
                            Work through it batch by batch. What you mark done is looked at on the website again and again; what changed after a batch is in <a href="{{ route('seo.reports') }}?tab=batches">Reports &gt; Batches</a>.</p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 ap-head-acts">
                        <label class="small text-secondary mb-0" for="apSize">Things per batch</label>
                        <select class="form-select form-select-sm" id="apSize" style="width: auto; min-width: 5rem;">
                            @foreach ($sizes as $n)
                                <option value="{{ $n }}" @selected($n === 10)>{{ $n }}</option>
                            @endforeach
                        </select>
                        <button type="button" class="btn btn-primary" id="apStart"><i class="bx bx-search-alt me-1" aria-hidden="true"></i><span>Analyze everything</span></button>
                    </div>
                </div>
                <div class="ap-companies mt-3" id="apCompanies" role="tablist" aria-label="Company"></div>
                @if (!$aiReady)
                    <p class="small text-secondary mb-0 mt-2"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>Without a Claude API key the plan is written by rules: complete, but not read together. <a href="{{ route('seo.settings') }}">Add the key in Settings</a>.</p>
                @endif
                <div id="apProgress"></div>
            </div>
        </div>

        <div id="apFound"></div>

        <div class="card">
            <div class="card-body">
                <div id="apBatches"><div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the plan…</div></div>
                <div id="apHead"></div>
                <div id="apItems"></div>
            </div>
        </div>
        @endif
    </div>

    {{-- Mark done, when an address helps to check it (a new page, a link from another website) --}}
    <div class="modal fade" id="apDoneModal" tabindex="-1" aria-labelledby="apDoneTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="apDoneForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="apDoneTitle">Mark done</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark" id="apDoneWhat"></p>
                    <label class="form-label text-dark" for="apDoneUrl" id="apDoneUrlLabel">Address</label>
                    <input type="text" inputmode="url" class="form-control" id="apDoneUrl" maxlength="500" placeholder="https://" autocomplete="off">
                    <div class="form-text text-secondary" id="apDoneUrlHelp"></div>
                    <label class="form-label text-dark mt-3" for="apDoneNote">Note <span class="text-secondary">(optional)</span></label>
                    <textarea class="form-control" id="apDoneNote" rows="2" maxlength="1000"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" id="apDoneOk"><i class="bx bx-check me-1" aria-hidden="true"></i>Mark done</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('script')
@include('seo::_js')
@if (!empty($companies))
<script>
(function () {
    'use strict';
    const R = {
        data: @json(route('seo.plans.data')), start: @json(route('seo.plans.start')), finish: @json(route('seo.plans.finish')), item: @json(route('seo.plans.item')),
        check: @json(route('seo.plans.check')), batch: @json(route('seo.plans.batch')), csv: @json(route('seo.plans.export')), reports: @json(route('seo.reports')),
    };
    const ISSUE = {
        approve: @json(route('seo.issues.approve')), done: @json(route('seo.issues.done')), dismiss: @json(route('seo.issues.dismiss')),
        reopen: @json(route('seo.issues.reopen')), suggest: @json(route('seo.issues.suggest')), undo: @json(route('seo.fixes.undo')),
    };
    const { esc, num, path } = Seo;
    const AREA = Object.assign({}, Seo.CAT, { goals: 'Goals' });
    const IMPACT = { high: ['bg-primary', 'bx-chevrons-up', 'High impact'], medium: ['bg-info text-white', 'bx-chevron-up', 'Medium impact'], low: ['bg-light text-dark', 'bx-minus', 'Low impact'] };
    const EFFORT = { small: 'Little work', medium: 'Some work', large: 'A lot of work' };
    const CHECK = {
        waiting: ['', 'bx-time-five', 'Not seen yet'], ok: ['is-ok', 'bx-check-circle', 'Seen on the website'], changed: ['is-changed', 'bx-edit', 'The page changed'],
        missing: ['is-bad', 'bx-x-circle', 'Not on the website'], back: ['is-bad', 'bx-revision', 'It was fixed, then it came back'], unseen: ['', 'bx-hide', 'Counts as you say'],
    };
    const st = { business: @json($business), batchId: @json($batchId), filter: 'all', open: {}, more: {}, D: null, seen: '', timer: null, polls: 0, req: 0 };
    let companies = @json(array_values($companies));
    const day = (d) => d ? new Date(d.replace(' ', 'T') + (d.length > 10 ? '' : 'T00:00:00')).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
    const s = (n, one, many) => num(n) + ' ' + (n === 1 ? one : (many || one + 's'));

    // ------------------------------------------------------------------ the company
    function drawCompanies() {
        $('#apCompanies').html(companies.map((c) => '<button type="button" class="ap-company' + (c.key === st.business ? ' is-on' : '') + '" data-key="' + esc(c.key) + '" role="tab" aria-selected="' + (c.key === st.business) + '" style="--biz:' + esc(c.color) + '">' +
            '<span class="ap-dot" aria-hidden="true"></span>' + esc(c.name) +
            (c.busy ? '<i class="bx bx-loader-alt bx-spin" title="Being analyzed"></i>' : '') +
            (c.notSeen ? '<span class="badge bg-danger" title="Marked done, but not on the website">' + c.notSeen + ' not seen</span>' : '') +
            (c.todo ? '<span class="badge bg-light text-dark">' + num(c.todo) + ' to do</span>' : '') + '</button>').join(''));
    }

    function drawProgress() {
        const p = st.D.plan;
        $('#apStart').prop('disabled', !!(p && p.busy)).find('span').text(p && p.busy ? 'Analyzing…' : (st.D.last ? 'Analyze again' : 'Analyze everything'));
        if (!p || (!p.busy && p.status !== 'failed')) { $('#apProgress').html(''); return; }
        if (p.status === 'failed') {
            $('#apProgress').html('<div class="alert alert-danger d-flex gap-2 align-items-start mt-3 mb-0"><i class="bx bx-error-circle fs-5" aria-hidden="true"></i><div>' + esc(p.error || 'The plan could not be made.') + ' Press Analyze to try again.</div></div>');
            return;
        }
        const step = (state, label, note) => '<span class="seo-step is-' + state + '"><i class="bx ' + (state === 'running' ? 'bx-loader-alt bx-spin' : (state === 'done' ? 'bx-check-circle' : 'bx-circle')) + '" aria-hidden="true"></i>' + esc(label) +
            (note ? ' <span class="seo-step-note">' + esc(note) + '</span>' : '') + '</span>';
        const writing = p.status === 'analyzing';
        $('#apProgress').html('<div class="border-top mt-3 pt-3" role="status"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2"><strong class="text-dark">Analyzing ' + esc(company().name) + '</strong>' +
            (writing ? '' : '<button type="button" class="btn btn-sm btn-light" id="apFinish"><i class="bx bx-fast-forward me-1" aria-hidden="true"></i>Do not wait, use the data there is</button>') + '</div><div class="seo-steps">' +
            (p.waiting.length ? p.waiting.map((w) => step(w.busy ? 'running' : 'done', w.label, w.note)).join('') : step(writing ? 'done' : 'running', 'Getting the newest data')) +
            step(writing ? 'running' : 'wait', 'Read it all together and write the plan', writing ? 'website ' + Math.min(p.sitesDone + 1, p.sitesTotal) + ' of ' + p.sitesTotal : '') +
            '</div><p class="small text-secondary mt-2 mb-0">This takes a few minutes. You can leave this page, it goes on by itself.' + (st.D.batches.some((b) => b.status === 'open' && !b.startedAt) ? ' Batches you have not started are replaced by the new ones.' : '') + '</p></div>');
    }
    const company = () => companies.find((c) => c.key === st.business) || companies[0];

    // ------------------------------------------------------------------ what the analysis found
    function drawFound() {
        const L = st.D.last;
        if (!L || !L.sites.length) { $('#apFound').html(''); return; }
        const open = st.more.found !== undefined ? st.more.found : !st.D.batches.some((b) => b.startedAt);
        $('#apFound').html('<div class="card"><div class="card-body">' +
            '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><div><h5 class="text-dark mb-0" style="font-size:16px">What the analysis found</h5><small class="text-secondary">' + esc(day(L.at)) + ' · ' +
            (L.ai ? 'read by ' + esc(L.ai) : 'written by rules') + ' · ' + s(L.items, 'thing') + ' to do in ' + s(L.batches, 'batch', 'batches') + '</small></div>' +
            '<button type="button" class="btn btn-sm btn-light" id="apFoundToggle" aria-expanded="' + open + '">' + (open ? 'Hide' : 'Show') + '</button></div>' +
            '<div' + (open ? '' : ' hidden') + '>' + L.sites.map((x) => '<div class="mt-3">' + (L.sites.length > 1 ? '<h6 class="text-dark">' + esc(x.name) + '</h6>' : '') +
                '<p class="seo-summary mb-2">' + esc(x.summary).replace(/\n/g, '<br>') + '</p>' +
                (x.findings.length ? '<div class="row g-2 mb-2">' + x.findings.map((f) => '<div class="col-md-6"><div class="ap-found"><h6>' + esc(f.title) + '</h6><p>' + esc(f.text) + '</p></div></div>').join('') + '</div>' : '') +
                '<div class="small text-secondary mb-1">The data it read:</div><div class="ap-src">' + x.sources.map((c) => '<span class="' + (c.ok ? '' : 'is-no') + '" title="' + esc(c.note) + '"><i class="bx ' + (c.ok ? 'bx-check' : 'bx-minus') + ' me-1" aria-hidden="true"></i>' + esc(c.label) + (c.ok ? '' : ': ' + esc(c.note)) + '</span>').join('') + '</div>' +
                (x.aiError ? '<p class="small text-danger mt-2 mb-0"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>Claude did not answer (' + esc(x.aiError) + '), so this one is written by rules.</p>' : '') +
                (x.left.length ? '<details class="small mt-2"><summary class="text-secondary">' + s(x.left.length, 'thing') + ' left out on purpose</summary><ul class="mt-1 mb-0 ps-3">' + x.left.map((l) => '<li class="text-dark">' + esc(l.title) + (l.why ? ' <span class="text-secondary">— ' + esc(l.why) + '</span>' : '') + '</li>').join('') + '</ul></details>' : '') +
                '</div>').join('') + '</div></div></div>');
    }

    // ------------------------------------------------------------------ the batches
    function drawBatches() {
        const B = st.D.batches;
        if (!B.length) {
            const busy = st.D.plan && st.D.plan.busy;
            $('#apBatches').html('<div class="seo-empty"><i class="bx bx-task"></i><p>' + (busy ? 'The batches come here when the analysis is finished.' : (st.D.last ? 'Nothing to do: the analysis found nothing new.' : 'No plan for ' + esc(company().name) + ' yet.')) + '</p>' +
                (busy || st.D.last ? '' : '<small class="text-secondary">Press Analyze everything. DS AXIS reads all the data of its ' + s(company().sites.length, 'website') + ' and writes what there is to do, best first.</small>') + '</div>');
            $('#apHead, #apItems').html('');
            return;
        }
        $('#apBatches').html('<div class="ap-batches" role="tablist" aria-label="Batch">' + B.map((b) => {
            const all = b.total || 1, handled = b.done + b.skipped;
            return '<button type="button" class="ap-batch' + (b.id === st.batchId ? ' is-on' : '') + '" data-id="' + b.id + '" role="tab" aria-selected="' + (b.id === st.batchId) + '">' +
                '<span class="ap-batch-name">' + esc(b.name) + (b.status === 'done' ? '<span class="badge bg-success"><i class="bx bx-check" aria-hidden="true"></i> Done</span>' : (b.startedAt ? '<span class="badge bg-info text-white">Started</span>' : '')) + '</span>' +
                '<span class="ap-bar d-block"><span style="width:' + Math.round(handled / all * 100) + '%"></span></span>' +
                '<small>' + (b.status === 'done' ? s(b.done, 'thing') + ' done, ' + esc(day(b.doneAt)) : b.done + ' of ' + b.total + ' done' + (b.skipped ? ', ' + b.skipped + ' skipped' : '')) + '</small>' +
                (b.notSeen ? '<small class="is-bad"><i class="bx bx-x-circle" aria-hidden="true"></i> ' + b.notSeen + ' not on the website</small>' : (b.done ? '<small>' + b.confirmed + ' seen on the website</small>' : '')) + '</button>';
        }).join('') + '</div>');
        drawHead();
    }
    const batch = () => st.D.batches.find((b) => b.id === st.batchId) || null;

    function drawHead() {
        const b = batch();
        if (!b) { $('#apHead').html(''); return; }
        const done = b.status === 'done';
        const F = [['all', 'All', b.total], ['todo', 'To do', b.todo], ['done', 'Done', b.done], ['bad', 'Not on the website', b.notSeen], ['skipped', 'Skipped', b.skipped]].filter((f) => f[0] === 'all' || f[2] || st.filter === f[0]);
        $('#apHead').html('<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-top pt-3 mb-3"><div><h5 class="text-dark mb-1" style="font-size:16px">' + esc(b.name) + '</h5><div class="ap-filters" role="group" aria-label="Show">' +
            F.map((f) => '<button type="button" class="btn btn-sm ' + (st.filter === f[0] ? 'btn-primary' : 'btn-light') + '" data-filter="' + f[0] + '" aria-pressed="' + (st.filter === f[0]) + '">' + f[1] + ' (' + f[2] + ')</button>').join('') + '</div></div>' +
            '<div class="d-flex flex-wrap gap-2 ap-head-acts">' +
            (b.done ? '<button type="button" class="btn btn-sm btn-light" id="apCheckAll"><i class="bx bx-search me-1" aria-hidden="true"></i>Check the website now</button>' : '') +
            (done ? '<a class="btn btn-sm btn-primary" href="' + esc(R.reports) + '?tab=batches&batch=' + b.id + '"><i class="bx bx-line-chart me-1" aria-hidden="true"></i>What changed after it</a>'
                : '<button type="button" class="btn btn-sm btn-success" id="apBatchDone"' + (b.done ? '' : ' disabled title="Mark at least one thing done first"') + '><i class="bx bx-check-double me-1" aria-hidden="true"></i>Mark the batch done</button>') +
            '<div class="dropdown"><button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More"><i class="bx bx-dots-horizontal-rounded" aria-hidden="true"></i></button><div class="dropdown-menu dropdown-menu-end">' +
            '<button type="button" class="dropdown-item" data-csv="batch"><i class="bx bx-download me-2" aria-hidden="true"></i>This batch as CSV, for an AI</button>' +
            '<button type="button" class="dropdown-item" data-csv="all"><i class="bx bx-download me-2" aria-hidden="true"></i>Everything still to do as CSV</button>' +
            (done ? '<button type="button" class="dropdown-item" id="apBatchReopen"><i class="bx bx-revision me-2" aria-hidden="true"></i>Open the batch again</button>' : '') +
            '<div class="dropdown-divider"></div><button type="button" class="dropdown-item text-danger" id="apBatchDelete"><i class="bx bx-trash me-2" aria-hidden="true"></i>Delete the batch</button></div></div></div></div>');
    }

    // ------------------------------------------------------------------ the things to do
    function checkBox(i) {
        const c = i.check;
        if (i.status !== 'done') { return ''; }
        const looking = c.next === 'soon';
        const x = CHECK[c.state] || CHECK.waiting;
        const first = looking && !c.times;
        const stateName = { ok: ['bx-check text-success', 'fixed'], changed: ['bx-edit', 'the page changed'], missing: ['bx-x text-danger', 'not fixed'], waiting: ['bx-time-five', 'later'], unseen: ['bx-hide', 'cannot be seen'], error: ['bx-error-circle', 'no answer'] };
        const details = c.details.length > 1 ? c.details : [];
        const hist = c.history.length > 1 ? c.history.slice().reverse() : [];
        return '<div class="ap-check ' + (first ? '' : x[0]) + '"><i class="bx ' + (first ? 'bx-loader-alt bx-spin' : x[1]) + '" aria-hidden="true"></i><div class="flex-grow-1 min-w-0">' +
            '<strong>' + (first ? 'Looking at the website…' : esc(x[2])) + '</strong>' + (c.note ? '<p>' + esc(c.note) + '</p>' : '') +
            '<small>Marked done ' + esc(day(i.doneAt)) + (i.doneBy ? ' by ' + esc(i.doneBy) : '') + (c.times ? ' · looked at ' + s(c.times, 'time') + ', last ' + esc(c.at) : '') +
            (looking && c.times ? ' · looking again now' : (c.next && c.next !== 'soon' ? ' · next look ' + esc(day(c.next)) : '')) + '</small>' +
            (i.resultUrl ? '<small>Address: <a href="' + esc(i.resultUrl) + '" target="_blank" rel="noopener">' + esc(i.resultUrl) + '</a></small>' : '') +
            (i.note ? '<small>Note: ' + esc(i.note) + '</small>' : '') +
            (details.length || hist.length ? '<button type="button" class="ap-more mt-1" data-more="check" aria-expanded="' + !!st.more['c' + i.id] + '">' + (st.more['c' + i.id] ? 'Hide the details' : 'Show the details') + '</button>' : '') +
            (st.more['c' + i.id] ? (details.length ? '<ul>' + details.map((d) => { const n = stateName[d.state] || stateName.waiting; return '<li><i class="bx ' + n[0] + ' me-1" aria-hidden="true"></i>' + (d.url ? '<a href="' + esc(d.url) + '" target="_blank" rel="noopener">' + esc(path(d.url)) + '</a>: ' : '') + esc(n[1]) + '. <span class="text-secondary">' + esc(d.note) + '</span></li>'; }).join('') + '</ul>' : '') +
                (hist.length ? '<ul class="border-top mt-2 pt-1">' + hist.map((h) => '<li><span class="text-secondary">' + esc(h.at) + '</span> ' + esc((CHECK[h.state] || CHECK.waiting)[2]) + '. <span class="text-secondary">' + esc(h.note) + '</span></li>').join('') + '</ul>' : '') : '') +
            '</div></div>';
    }
    function itemCard(i, n) {
        const imp = IMPACT[i.impact] || IMPACT.medium;
        const b = batch();
        const many = company().sites.length > 1;
        const issues = i.issueIds.map((id) => st.D.issues[id]).filter(Boolean);
        const todo = i.status === 'todo';
        const href = i.url ? esc(i.url) : '';
        return '<article class="ap-item is-' + i.status + '" data-id="' + i.id + '" data-impact="' + esc(i.impact) + '">' +
            '<div class="ap-meta"><span class="text-secondary">' + n + '</span><span class="badge ' + imp[0] + '"><i class="bx ' + imp[1] + ' me-1" aria-hidden="true"></i>' + imp[2] + '</span><span class="badge bg-light text-dark">' + esc(EFFORT[i.effort] || EFFORT.medium) + '</span><span class="badge bg-light text-dark">' + esc(AREA[i.area] || i.area) + '</span>' +
            (many && i.site ? '<span class="badge bg-light text-dark"><i class="bx bx-globe me-1" aria-hidden="true"></i>' + esc(i.site) + '</span>' : '') +
            (i.status === 'done' ? '<span class="badge bg-success"><i class="bx bx-check me-1" aria-hidden="true"></i>Marked done</span>' : (i.status === 'skipped' ? '<span class="badge bg-secondary">Skipped</span>' : '')) + '</div>' +
            '<h6 class="ap-title">' + esc(i.title) + '</h6>' +
            (i.url ? '<a class="small text-primary text-break" href="' + href + '" target="_blank" rel="noopener">' + esc(path(i.url)) + ' <i class="bx bx-link-external" aria-hidden="true"></i></a>' : '') +
            (i.keyword ? '<span class="small text-secondary' + (i.url ? ' ms-2' : '') + '">for the search "' + esc(i.keyword) + '"</span>' : '') +
            (i.status === 'done' && !st.more['w' + i.id] ? '' : '<p class="ap-what">' + esc(i.what) + '</p>' + (i.why ? '<p class="ap-why"><strong>Why:</strong> ' + esc(i.why) + '</p>' : '') +
                (i.sourceNames.length ? '<div class="ap-from">From: ' + esc(i.sourceNames.join(', ')) + '</div>' : '')) +
            (i.status === 'skipped' && i.note ? '<div class="ap-from">' + esc(i.note) + '</div>' : '') + checkBox(i) +
            '<div class="ap-acts">' +
            (todo ? '<button type="button" class="btn btn-sm btn-success" data-act="done"><i class="bx bx-check me-1" aria-hidden="true"></i>Mark done</button>' : '') +
            (i.status === 'done' ? '<button type="button" class="btn btn-sm btn-light" data-act="check"' + (i.check.next === 'soon' ? ' disabled' : '') + '><i class="bx bx-search me-1" aria-hidden="true"></i>Check now</button>' +
                (i.asks === 'link' && !i.resultUrl ? '<button type="button" class="btn btn-sm btn-light" data-act="done"><i class="bx bx-link me-1" aria-hidden="true"></i>Give the address of the link</button>' : '') +
                '<button type="button" class="btn btn-sm btn-light" data-more="what" aria-expanded="' + !!st.more['w' + i.id] + '"><i class="bx bx-detail me-1" aria-hidden="true"></i>' + (st.more['w' + i.id] ? 'Hide what to do' : 'What to do') + '</button>' : '') +
            (issues.length ? '<button type="button" class="btn btn-sm btn-light" data-more="issues" aria-expanded="' + !!st.open[i.id] + '"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>' + (st.open[i.id] ? 'Hide the ' : '') + s(issues.length, 'problem') + (st.open[i.id] ? '' : ' it covers') + '</button>' : '') +
            '<button type="button" class="btn btn-sm btn-light" data-act="brief"><i class="bx bx-copy me-1" aria-hidden="true"></i>Copy for an AI</button>' +
            (todo ? '<button type="button" class="btn btn-sm btn-light" data-act="skip"><i class="bx bx-hide me-1" aria-hidden="true"></i>Skip</button>' : '') +
            (!todo && b && b.status === 'open' ? '<button type="button" class="btn btn-sm btn-light" data-act="reopen"><i class="bx bx-revision me-1" aria-hidden="true"></i>To do again</button>' : '') +
            '</div>' + (st.open[i.id] && issues.length ? '<div class="ap-sub">' + issues.map((x) => Seo.issueCard(x, { site: false })).join('') + '</div>' : '') + '</article>';
    }
    function drawItems() {
        const all = st.D.items;
        const rows = all.filter((i) => st.filter === 'all' || (st.filter === 'bad' ? i.status === 'done' && ['missing', 'back'].includes(i.check.state) : i.status === st.filter));
        $('#apItems').html(rows.length ? rows.map((i) => itemCard(i, all.indexOf(i) + 1)).join('') : (st.D.batches.length ? '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing here.</p></div>' : ''));
    }
    const find = (el) => { const id = Number($(el).closest('.ap-item').data('id')); return st.D.items.find((i) => i.id === id); };

    // ------------------------------------------------------------------ loading
    function load(poll) {
        const mine = ++st.req;
        if (!poll) { st.polls = 0; }
        return Seo.get(R.data, { business: st.business, batchId: st.batchId || '', poll: poll ? 1 : '' }, { quiet: !!poll }).then((res) => {
            if (mine !== st.req) { return; }
            const was = st.D;
            st.D = res.data;
            companies = st.D.companies;
            st.batchId = st.D.batchId;
            // a finished analysis: its first batch, not the one on screen before
            if (poll && was && was.plan && was.plan.busy && st.D.plan && !st.D.plan.busy && st.D.plan.status === 'done') {
                toastr.success('The plan of ' + company().name + ' is ready.');
                st.more.found = true;
            }
            const now = JSON.stringify([st.D.items, st.D.batches, st.D.issues, st.D.last, st.filter]);
            drawCompanies(); drawProgress();
            // a poll that brought nothing new, or somebody writing in a card: leave the list alone
            const writing = document.activeElement && $(document.activeElement).closest('#apItems').length && /TEXTAREA|INPUT/.test(document.activeElement.tagName);
            if (!poll || (now !== st.seen && !writing)) {
                st.seen = now;
                drawFound(); drawBatches(); drawItems();
            }
            const u = new URL(window.location.href);
            u.searchParams.set('business', st.business);
            if (st.batchId) { u.searchParams.set('batch', st.batchId); } else { u.searchParams.delete('batch'); }
            window.history.replaceState(null, '', u.toString());
        }).finally(() => { if (mine === st.req) { again(); } });
    }
    /* While something is being analyzed or looked at, the page follows it. */
    function again() {
        clearTimeout(st.timer);
        const D = st.D;
        if (!D || !((D.plan && D.plan.busy) || D.items.some((i) => i.status === 'done' && i.check.next === 'soon'))) { return; }
        st.timer = setTimeout(() => { if (document.hidden) { again(); } else { load(true); } }, ++st.polls > 40 ? 20000 : 5000);
    }
    const act = (url, data, $b) => {
        if ($b) { $b.prop('disabled', true); }
        return Seo.post(url, data).then((res) => { toastr.success(res.message); return load(); }, (e) => { if ($b) { $b.prop('disabled', false); } throw e; });
    };

    // ------------------------------------------------------------------ the buttons
    $('#apCompanies').on('click', '.ap-company', function () {
        const k = String($(this).data('key'));
        if (k === st.business) { return; }
        Object.assign(st, { business: k, batchId: null, filter: 'all', open: {}, more: {} });
        drawCompanies();
        $('#apFound, #apHead, #apItems, #apProgress').html('');
        $('#apBatches').html('<div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the plan…</div>');
        load();
    });
    $('#apStart').on('click', function () {
        const $b = $(this);
        const fresh = st.D ? st.D.batches.filter((b) => b.status === 'open' && !b.startedAt) : [];
        const go = () => { $b.prop('disabled', true); Seo.post(R.start, { business: st.business, size: $('#apSize').val() }).then((res) => { toastr.success(res.message); st.batchId = null; load(); }, () => $b.prop('disabled', false)); };
        if (!fresh.length) { go(); return; }
        Seo.confirm({ title: 'Analyze ' + company().name + ' again?', okText: 'Analyze',
            html: 'The new plan replaces ' + (fresh.length === 1 ? 'the batch' : 'the ' + fresh.length + ' batches') + ' you have not started (' + fresh.map((b) => esc(b.name)).join(', ') + '). Batches you started, and what you marked done or skipped, stay as they are.' }).then((y) => { if (y) { go(); } });
    });
    $('#apProgress').on('click', '#apFinish', function () { act(R.finish, { id: st.D.plan.id }, $(this)); });
    $('#apFound').on('click', '#apFoundToggle', function () { st.more.found = $(this).attr('aria-expanded') !== 'true'; drawFound(); });
    $('#apBatches').on('click', '.ap-batch', function () {
        st.batchId = Number($(this).data('id')); st.filter = 'all'; st.open = {};
        $('.ap-batch').removeClass('is-on'); $(this).addClass('is-on');
        $('#apItems').css('opacity', .5);
        const left = $('.ap-batches').scrollLeft();
        load().finally(() => { $('#apItems').css('opacity', 1); $('.ap-batches').scrollLeft(left); });
    });
    $('#apHead').on('click', '[data-filter]', function () { st.filter = String($(this).data('filter')); drawHead(); drawItems(); })
        .on('click', '#apCheckAll', function () { act(R.check, { batchId: st.batchId }, $(this)); })
        .on('click', '[data-csv]', function () { Seo.download(R.csv, $(this).data('csv') === 'batch' ? { batchId: st.batchId } : { business: st.business }); })
        .on('click', '#apBatchDone', function () {
            const b = batch(), $b = $(this);
            const bad = b.notSeen + b.waiting;
            Seo.confirm({ title: 'Mark ' + b.name + ' done?', okText: 'Mark it done',
                html: s(b.done, 'thing') + ' done' + (b.todo ? ', <strong>' + b.todo + ' still to do: they move to the next batch</strong>' : '') + '.' +
                    (bad ? '<span class="d-block mt-2">' + s(bad, 'done thing') + ' ' + (bad === 1 ? 'is' : 'are') + ' not seen on the website yet. DS AXIS keeps looking.</span>' : '') +
                    '<span class="d-block mt-2">From now on Reports &gt; Batches records how clicks, visits, positions and goals changed after it: after 1, 2, 4, 8 and 12 weeks.</span>' })
                .then((y) => { if (y) { act(R.batch, { id: b.id, act: 'done' }, $b); } });
        })
        .on('click', '#apBatchReopen', function () {
            const b = batch();
            Seo.confirm({ title: 'Open ' + b.name + ' again?', text: 'What was recorded after it is removed, and starts over when you mark it done again.', okText: 'Open again' }).then((y) => { if (y) { act(R.batch, { id: b.id, act: 'reopen' }); } });
        })
        .on('click', '#apBatchDelete', function () {
            const b = batch();
            Seo.confirm({ title: 'Delete ' + b.name + '?', okText: 'Delete', danger: true, text: 'Its ' + s(b.total, 'thing') + (b.status === 'done' ? ' and its results in Reports' : '') + ' go away. The problems behind them stay in Problems, and a later analysis can bring them again.' })
                .then((y) => { if (y) { st.batchId = null; act(R.batch, { id: b.id, act: 'delete' }); } });
        });

    const doneModal = new bootstrap.Modal(document.getElementById('apDoneModal'));
    let doing = null;
    $('#apItems').on('click', '[data-act]', function () {
        const i = find(this), a = String($(this).data('act')), $b = $(this);
        if (!i) { return; }
        if (a === 'brief') { Seo.copy(i.brief); return; }
        if (a === 'check') { act(R.check, { id: i.id }, $b); return; }
        if (a === 'reopen') { act(R.item, { id: i.id, act: 'reopen' }, $b); return; }
        if (a === 'skip') {
            Seo.confirm({ title: 'Skip this one?', html: '<strong>' + esc(i.title) + '</strong><span class="d-block mt-2">Later plans leave it out. You can put it back with "To do again".</span>', okText: 'Skip' }).then((y) => { if (y) { act(R.item, { id: i.id, act: 'skip' }, $b); } });
            return;
        }
        if (!i.asks) { act(R.item, { id: i.id, act: 'done' }, $b); return; }
        doing = i;
        $('#apDoneWhat').text(i.title);
        $('#apDoneUrlLabel').html(i.asks === 'page' ? 'Address of the new page <span class="text-danger">*</span>' : 'Address of the page with the link to us <span class="text-secondary">(optional)</span>');
        $('#apDoneUrlHelp').text(i.asks === 'page' ? 'DS AXIS looks at it: does it open, may Google show it, does it say the search it is for.' : 'DS AXIS looks if the link is there. Without it, it waits until Ubersuggest lists the link.');
        $('#apDoneUrl').val(i.resultUrl || '').removeClass('is-invalid');
        $('#apDoneNote').val(i.note || '');
        doneModal.show();
    });
    document.getElementById('apDoneModal').addEventListener('shown.bs.modal', () => $('#apDoneUrl').trigger('focus'));
    $('#apDoneForm').on('submit', function (e) {
        e.preventDefault();
        const url = $('#apDoneUrl').val().trim();
        if (doing.asks === 'page' && !url) { $('#apDoneUrl').addClass('is-invalid').trigger('focus'); toastr.warning('Give the address of the new page.'); return; }
        const $b = $('#apDoneOk').prop('disabled', true);
        act(R.item, { id: doing.id, act: 'done', url: url, note: $('#apDoneNote').val() }).then(() => doneModal.hide(), () => {}).finally(() => $b.prop('disabled', false));
    });
    $('#apItems').on('click', '[data-more]', function () {
        const i = find(this), k = String($(this).data('more'));
        if (!i) { return; }
        if (k === 'issues') { st.open[i.id] = !st.open[i.id]; } else { const key = (k === 'check' ? 'c' : 'w') + i.id; st.more[key] = !st.more[key]; }
        $('.ap-item[data-id="' + i.id + '"]').replaceWith(itemCard(i, st.D.items.indexOf(i) + 1));
    });
    // the problems' own buttons (Approve, Write with AI, Mark done...): the plan follows them
    Seo.bindIssues($('#apItems'), ISSUE, () => load());

    drawCompanies();
    load();
})();
</script>
@endif
@endsection
