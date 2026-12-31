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
    .ap-list-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 12px; scroll-margin-top: 90px; }
    .ap-list-head:focus { outline: none; }
    .ap-list-head h5 { color: #191919; font-size: 16px; margin: 0; }
    /* Batches | Archived (2026-12-24: finished batches move to Archived by themselves) */
    .ap-views { display: flex; gap: 4px; border-bottom: 1px solid #d9deea; margin-bottom: 14px; }
    .ap-view { border: 0; border-bottom: 2px solid transparent; background: none; padding: 8px 14px; margin-bottom: -1px; color: #555b6d; font-size: 14px; font-weight: 500; display: inline-flex; align-items: center; gap: 6px; }
    .ap-view:hover { color: #3b4cb8; }
    .ap-view.is-on { color: #3b4cb8; border-bottom-color: #556ee6; font-weight: 600; }
    .ap-view .badge { font-weight: 500; font-size: 11.5px; }
    .ap-panel { border: 1px solid #d9deea; border-radius: 12px; background: #fff; margin-bottom: 12px; }
    .ap-panel.is-on { border-color: #556ee6; box-shadow: 0 0 0 1px #556ee6; }
    .ap-panel-head { display: flex; align-items: center; gap: 8px; padding-right: 12px; border-radius: 11px; scroll-margin-top: 90px; }
    .ap-panel-title { flex: 1 1 auto; min-width: 0; margin: 0; }
    .ap-panel-toggle { display: flex; align-items: center; gap: 12px; width: 100%; border: 0; border-radius: 11px; background: none; padding: 14px; text-align: left; color: #191919; }
    .ap-panel-toggle:hover { background: #f7f9fc; }
    .ap-panel-toggle[aria-expanded="true"] .ap-group-arrow { transform: rotate(180deg); }
    .ap-panel-text { flex: 1 1 auto; min-width: 0; }
    .ap-panel-name { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 15.5px; font-weight: 600; }
    .ap-panel-name .badge { font-weight: 500; font-size: 11.5px; }
    .ap-panel-acts { flex: none; display: flex; gap: 6px; }
    .ap-panel-body { border-top: 1px solid #e3e7f0; padding: 14px 14px 2px; }
    .ap-pager { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-top: 4px; }
    .ap-pager small { color: #555b6d; }
    .ap-pager .pagination { flex-wrap: wrap; }
    .ap-bar { height: 6px; border-radius: 3px; background: #e6e9f2; overflow: hidden; margin: 8px 0 6px; }
    .ap-bar > span { display: block; height: 100%; background: #0a8a3a; border-radius: 3px; }
    .ap-group { border: 1px solid #e3e7f0; border-radius: 10px; margin-bottom: 12px; background: #fff; }
    .ap-group-head { display: flex; align-items: center; gap: 12px; width: 100%; border: 0; border-radius: 10px; background: #f7f9fc; padding: 12px 14px; text-align: left; color: #191919; }
    .ap-group-head:hover { background: #eef2fa; }
    .ap-group-head[aria-expanded="true"] { border-radius: 10px 10px 0 0; }
    .ap-group-head .ap-group-icon { font-size: 22px; flex: none; width: 38px; height: 38px; border-radius: 9px; background: #e6ebfb; color: #3b4cb8; display: flex; align-items: center; justify-content: center; }
    .ap-group.is-finished .ap-group-head .ap-group-icon { background: #e0f3e7; color: #06752e; }
    .ap-group-text { flex: 1 1 auto; min-width: 0; }
    .ap-group-name { display: block; font-size: 15px; font-weight: 600; }
    .ap-group-hint { display: block; font-size: 12.5px; font-weight: 400; color: #555b6d; }
    .ap-group-side { flex: none; width: 190px; font-weight: 400; }
    .ap-group-side .ap-bar { margin: 5px 0 0; background: #dfe4ef; }
    .ap-group-count { display: block; font-size: 12.5px; color: #374151; }
    .ap-group-flags { flex: none; display: flex; flex-wrap: wrap; gap: 4px; justify-content: flex-end; }
    .ap-group-flags .badge { font-weight: 500; font-size: 11.5px; }
    .ap-group-arrow { flex: none; font-size: 20px; color: #555b6d; transition: transform .15s; }
    .ap-group-head[aria-expanded="true"] .ap-group-arrow { transform: rotate(180deg); }
    .ap-group-body { padding: 14px 14px 2px; }
    @media (prefers-reduced-motion: reduce) { .ap-group-arrow { transition: none; } }
    .ap-item { border: 1px solid rgba(11, 11, 11, .08); border-left: 4px solid #ced4da; border-radius: 8px; background: #fff; padding: 14px 16px; margin-bottom: 12px; }
    .ap-item.ap-flash { box-shadow: 0 0 0 3px rgba(85, 110, 230, .35); transition: box-shadow .3s; }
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
    .ap-note { display: flex; flex-wrap: wrap; gap: 8px 10px; align-items: flex-start; border-radius: 8px; padding: 10px 12px; margin-top: 10px; background: #fff8e6; border: 1px solid #f3dfa8; }
    #apNoteModal { --bs-modal-width: 600px; }
    #apOwnModal { --bs-modal-width: 680px; }
    #apOwnModal .modal-footer .btn { white-space: nowrap; }
    @media (max-width: 575.98px) { #apOwnModal .modal-footer .btn { flex: 1 1 100%; margin-left: 0; margin-right: 0; } #apOwnModal .modal-footer { flex-direction: column-reverse; align-items: stretch; } }
    .ap-list-head .ap-list-acts { display: flex; flex-wrap: wrap; gap: 8px; }
    #apNoteModal .modal-footer .btn { white-space: nowrap; }
    .ap-note > i { font-size: 20px; line-height: 1.2; flex: none; color: #8a5a00; }
    .ap-note-text { flex: 1 1 200px; min-width: 0; }
    .ap-note strong { color: #191919; font-size: 13.5px; }
    .ap-note p { color: #191919; font-size: 13px; margin: 2px 0 0; white-space: pre-line; overflow-wrap: anywhere; }
    .ap-note small { color: #555b6d; display: block; margin-top: 4px; }
    .ap-ready.form-switch { display: inline-flex; align-items: center; gap: 8px; margin: 0; padding: 0 8px 0 0; min-height: 31px; white-space: nowrap; }
    .ap-ready.form-switch .form-check-input { float: none; margin: 0; width: 2.2em; height: 1.2em; cursor: pointer; }
    .ap-ready .form-check-label { font-size: 13px; color: #191919; cursor: pointer; }
    .ap-agent { display: flex; flex-wrap: wrap; gap: 8px 10px; align-items: flex-start; border-radius: 8px; padding: 10px 12px; margin-top: 10px; background: #eef3ff; border: 1px solid #cfdcff; }
    .ap-agent > i { font-size: 20px; line-height: 1.2; flex: none; color: #3456b8; }
    .ap-agent.is-bad { background: #fdf1f0; border-color: #f2cbc7; }
    .ap-agent.is-bad > i { color: #b42318; }
    .ap-agent-text { flex: 1 1 200px; min-width: 0; }
    .ap-agent strong { color: #191919; font-size: 13.5px; }
    .ap-agent p { color: #191919; font-size: 13px; margin: 2px 0 0; white-space: pre-line; overflow-wrap: anywhere; }
    .ap-wrote { margin-top: 10px; border: 1px solid #e3e7f0; border-radius: 8px; padding: 8px 12px; }
    .ap-wrote li { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; padding: 5px 0; border-top: 1px solid #eef1f6; }
    .ap-wrote li:first-child { border-top: 0; }
    .ap-wrote li > a { flex: 1 1 220px; min-width: 0; overflow-wrap: anywhere; font-size: 13px; }
    .ap-diff { border-top: 1px solid #eef1f6; padding: 10px 0; }
    .ap-diff:first-child { border-top: 0; }
    .ap-diff p { margin: 4px 0 0; padding: 6px 10px; border-radius: 6px; font-size: 13px; color: #191919; overflow-wrap: anywhere; white-space: pre-line; }
    .ap-diff .is-new { background: #eaf7ee; }
    .ap-diff .is-old { background: #fdf1f0; }
    .ap-agent small { color: #555b6d; display: block; margin-top: 4px; }
    .ap-agent-text .ap-acct-steps { color: #191919; font-size: 13px; margin: 6px 0 0; padding-left: 20px; }
    .ap-agent-text .ap-acct-steps li { margin: 2px 0; overflow-wrap: anywhere; }
    .ap-acct-list { list-style: none; margin: 6px 0 0; padding: 0; }
    .ap-acct-list li { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; padding: 5px 0; border-top: 1px solid #dfe6f7; font-size: 13px; color: #191919; }
    .ap-acct-list li:first-child { border-top: 0; }
    .ap-acct-list li > span { flex: 1 1 220px; min-width: 0; overflow-wrap: anywhere; }
    .ap-acct-open { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .ap-acct-found { margin-top: 8px; padding: 8px 10px; border-radius: 8px; background: #fff; border: 1px solid #dfe6f7; color: #191919; font-size: 13px; }
    .ap-acct-found ul { margin: 4px 0 0; padding-left: 18px; }
    .ap-acct-found li { margin: 2px 0; overflow-wrap: anywhere; }
    .ap-more { background: none; border: 0; padding: 0; color: #4458b8; font-size: 12.5px; }
    .ap-more:hover { text-decoration: underline; }
    .ap-sub { border-top: 1px solid #eef0f4; margin-top: 12px; padding-top: 12px; }
    .ap-found { border: 1px solid #eef0f4; border-radius: 8px; padding: 10px 12px; height: 100%; }
    .ap-found h6 { color: #191919; font-size: 13.5px; margin: 0 0 4px; }
    .ap-found p { color: #374151; font-size: 13px; margin: 0; }
    .ap-src { display: flex; flex-wrap: wrap; gap: 6px; }
    .ap-src span { font-size: 12px; border-radius: 12px; padding: 3px 10px; background: #e8f6ee; color: #06752e; }
    .ap-src span.is-no { background: #eef0f4; color: #4b5563; }
    .ap-filters { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .ap-show-label { font-size: 13px; color: #374151; font-weight: 600; margin-right: 2px; }
    .ap-find { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
    .ap-find > input { flex: 1 1 220px; max-width: 380px; }
    .ap-find > select { flex: 0 1 auto; width: auto; max-width: 100%; }
    .ap-item.is-here { border-color: #556ee6; box-shadow: 0 0 0 2px rgba(85, 110, 230, .35); scroll-margin-top: 90px; }
    .ap-hint { display: flex; gap: 8px; align-items: flex-start; background: #f4f6fb; border-radius: 8px; padding: 10px 12px; margin-bottom: 14px; color: #191919; font-size: 13px; }
    .ap-hint > i { font-size: 18px; line-height: 1.2; color: #4458b8; flex: none; }
    .ap-change-text { max-width: 320px; overflow-wrap: anywhere; }
    .ap-loading { color: #555b6d; padding: 28px 0; text-align: center; }
    @media (max-width: 575.98px) {
        .ap-item { padding: 12px; }
        .ap-acts .btn { flex: 1 1 auto; }
        .ap-panel-head { flex-wrap: wrap; padding: 0 10px 10px; gap: 0; }
        .ap-panel-title { flex: 1 1 100%; }
        .ap-panel-toggle { flex-wrap: wrap; gap: 8px 10px; padding: 12px 0; }
        .ap-panel-text { flex: 1 1 calc(100% - 40px); max-width: calc(100% - 40px); }
        .ap-panel-acts { flex: 1 1 100%; }
        .ap-panel-acts { flex-wrap: wrap; }
        .ap-panel-acts > .btn { flex: 1 1 auto; }
        .ap-panel-acts > .ap-ready { flex: 1 1 100%; }
        .ap-panel-body { padding: 10px 8px 0; }
        .ap-head-acts { width: 100%; }
        .ap-find > input, .ap-find > select { flex: 1 1 100%; max-width: none; }
        .ap-group-head { flex-wrap: wrap; gap: 8px 10px; padding: 12px; }
        .ap-group-text { flex: 1 1 calc(100% - 80px); max-width: calc(100% - 80px); order: 1; }
        .ap-group-arrow { order: 2; }
        .ap-group-side { order: 3; width: auto; flex: 1 1 130px; }
        .ap-group-flags { order: 4; }
        .ap-group-body { padding: 10px 8px 0; }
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
                <small class="text-secondary">Then DS AXIS reads everything about it and writes what there is to do.</small>
                <div class="seo-empty-acts mt-3"><a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm"><i class="bx bx-plus"></i>Add a website</a></div></div></div></div>
        @else
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
                    <div style="flex: 1 1 320px;">
                        <h4 class="card-title mb-1 text-dark">Action plan</h4>
                        <p class="text-secondary small mb-0">The one list of what there is to do for a company, found in all its data read together: page checks, Search Console, Analytics, goals, visitor behaviour, keywords, Ubersuggest and speed.
                            One analysis is one batch, sorted into task groups, and what a check finds later is added to the newest open batch by itself.
                            Titles and descriptions DS AXIS can change (anee.io, TouristGuide.ph) wait for your Approve, and every change can be undone.
                            What you mark done is looked at on the website again and again; what changed after a batch is in <a href="{{ route('seo.reports') }}?tab=batches">Reports &gt; Batches</a>.</p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 ap-head-acts">
                        <button type="button" class="btn btn-primary" id="apStart"><i class="bx bx-search-alt me-1" aria-hidden="true"></i><span>Analyze everything</span></button>
                        @if (!empty($app) && \App\Modules\SeoManager\Support\SeoDesktop::available())
                            <a href="{{ route('seo.app.download') }}" class="btn btn-light" id="apApp" title="For Windows: it fixes the batches switched Ready to be fixed. The set-up steps are in Settings > Desktop app"><i class="bx bx-download me-1" aria-hidden="true"></i>Download the desktop app</a>
                        @endif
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
            </div>
        </div>

        {{-- what DS AXIS changed on the pages, each with Undo --}}
        <div class="card" id="apChangesCard" hidden>
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div><h5 class="text-dark mb-0" style="font-size:16px">Changes DS AXIS made on the pages <span class="badge bg-light text-dark" id="apChangesCount"></span></h5>
                        <small class="text-secondary">What you approved, with the old text. Each can be undone.</small></div>
                    <button type="button" class="btn btn-sm btn-light" id="apChangesToggle" aria-expanded="false" aria-controls="apChanges">Show</button>
                </div>
                <div id="apChanges" class="mt-3" hidden></div>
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

    {{-- Download the action plan as a CSV: which company, only what is not done yet or everything, open batches or Archived too --}}
    <div class="modal fade" id="apCsvModal" tabindex="-1" aria-labelledby="apCsvTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="apCsvForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="apCsvTitle"><i class="bx bx-download text-primary me-2" aria-hidden="true"></i>Download the action plan as CSV</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label text-dark fw-semibold" for="apCsvCompany">Company</label>
                    <select class="form-select" id="apCsvCompany"></select>
                    <fieldset class="mt-3">
                        <legend class="form-label text-dark fw-semibold fs-6 mb-1">What</legend>
                        <div class="form-check"><input class="form-check-input" type="radio" name="apCsvOnly" id="apCsvTodo" value="todo" checked><label class="form-check-label text-dark" for="apCsvTodo">Only what is not done yet</label></div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="apCsvOnly" id="apCsvEvery" value="all"><label class="form-check-label text-dark" for="apCsvEvery">Everything: done, skipped and not done</label></div>
                    </fieldset>
                    <fieldset class="mt-3">
                        <legend class="form-label text-dark fw-semibold fs-6 mb-1">Batches</legend>
                        <div class="form-check"><input class="form-check-input" type="radio" name="apCsvBatches" id="apCsvOpen" value="open" checked><label class="form-check-label text-dark" for="apCsvOpen">The open ones (Batches)</label></div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="apCsvBatches" id="apCsvArch" value="all"><label class="form-check-label text-dark" for="apCsvArch">Archived ones too</label></div>
                    </fieldset>
                    <div class="form-text text-secondary mt-2">One row for each thing, with its company, batch, status, how to do it and a brief for an AI.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-download me-1" aria-hidden="true"></i>Download</button>
                </div>
            </form>
        </div>
    </div>

    {{-- The admin's own thing to do, in an open batch or in a new one (PlanOwn) --}}
    @if (!empty($own))
    <div class="modal fade" id="apOwnModal" tabindex="-1" aria-labelledby="apOwnTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" id="apOwnForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="apOwnTitle">Add a thing to do</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3" id="apOwnBatchRow">
                        <label class="form-label text-dark" for="apOwnBatch">Put it in</label>
                        <select class="form-select" id="apOwnBatch"></select>
                    </div>
                    <div class="border rounded p-3 mb-3" id="apOwnNew" hidden>
                        <label class="form-label text-dark" for="apOwnLabel">Name of the batch <span class="text-secondary">(optional)</span></label>
                        <input type="text" class="form-control" id="apOwnLabel" maxlength="120" placeholder="For example: Christmas pages" autocomplete="off">
                        @if (!empty($app))
                            <div class="form-check form-switch mt-3 mb-0">
                                <input class="form-check-input" type="checkbox" role="switch" id="apOwnReady">
                                <label class="form-check-label text-dark" for="apOwnReady">Ready to be fixed: the desktop app may do it on its next run</label>
                            </div>
                        @endif
                        <div class="form-text text-secondary">Write its first thing to do below. You can add more after it.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-dark" for="apOwnWhat">What has to be done? <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="apOwnWhat" maxlength="255" placeholder="For example: Add our new opening hours to the Contact page" autocomplete="off">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-dark" for="apOwnDetails">Details <span class="text-secondary">(optional)</span></label>
                        <textarea class="form-control" id="apOwnDetails" rows="4" maxlength="{{ \App\Modules\SeoManager\Services\Plans\PlanOwn::MAX_WHAT }}" aria-describedby="apOwnDetailsHelp" placeholder="The exact words, facts and numbers to use, and what to leave as it is."></textarea>
                        <div class="form-text text-secondary" id="apOwnDetailsHelp">The desktop app's AI follows this as your instruction. The more exact, the better.</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-12" id="apOwnSiteRow">
                            <label class="form-label text-dark" for="apOwnSite">Website</label>
                            <select class="form-select" id="apOwnSite"></select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-dark" for="apOwnUrl">Page <span class="text-secondary">(optional)</span></label>
                            <input type="text" inputmode="url" class="form-control" id="apOwnUrl" maxlength="500" placeholder="/contact" autocomplete="off">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-dark" for="apOwnKeyword">For the search <span class="text-secondary">(optional)</span></label>
                            <input type="text" class="form-control" id="apOwnKeyword" maxlength="255" placeholder="What people type in Google" autocomplete="off">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-dark" for="apOwnGroup">Kind of work</label>
                            <select class="form-select" id="apOwnGroup"></select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-dark" for="apOwnImpact">How important</label>
                            <select class="form-select" id="apOwnImpact">
                                <option value="high">High</option>
                                <option value="medium">Medium</option>
                                <option value="low">Low</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-light" id="apOwnAgain"><i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add and write another</button>
                    <button type="submit" class="btn btn-primary" id="apOwnOk"><i class="bx bx-plus me-1" aria-hidden="true"></i>Add</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- What the desktop app changed on a page whose text DS AXIS keeps (Services\Desktop\Content) --}}
    <div class="modal fade" id="apPageModal" tabindex="-1" aria-labelledby="apPageTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="apPageTitle">What changed on the page</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <a id="apPageUrl" href="#" target="_blank" rel="noopener" style="overflow-wrap: anywhere;"></a>
                    <p class="small text-secondary mb-2" id="apPageWhen"></p>
                    <div id="apPageDiff"></div>
                    <div class="mt-3" id="apPageSources" hidden><h6 class="text-dark mb-1">Where the facts were looked up</h6><ul class="small mb-0 ps-3" style="overflow-wrap: anywhere;"></ul></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>

    {{-- The admin's own instruction for the AI on one thing (PlanNotes) --}}
    <div class="modal fade" id="apNoteModal" tabindex="-1" aria-labelledby="apNoteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="apNoteForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="apNoteTitle">Your note for the AI</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-2" id="apNoteWhat"></p>
                    <label class="form-label text-dark" for="apNote">What should the AI do or keep in mind for this one?</label>
                    <textarea class="form-control" id="apNote" rows="5" maxlength="{{ \App\Modules\SeoManager\Services\Plans\PlanNotes::MAX }}" aria-describedby="apNoteHelp" placeholder="For example: write it in Taglish, start with the brand name, do not mention prices."></textarea>
                    <div class="form-text text-secondary" id="apNoteHelp">The AI follows it each time it works on this: Write with AI, Copy for an AI, the CSV and ZIP files, the daily check and the next analysis.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light text-danger me-auto" id="apNoteRemove"><i class="bx bx-trash me-1" aria-hidden="true"></i>Remove note</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="apNoteSave"><i class="bx bx-save me-1" aria-hidden="true"></i>Save</button>
                    <button type="button" class="btn btn-success" id="apNoteWrite"><i class="bx bx-bot me-1" aria-hidden="true"></i><span></span></button>
                </div>
            </form>
        </div>
    </div>

    {{-- An article the content growth wrote: read it, publish it, take it down, write it again (2026-12-23: here, not on Content growth) --}}
    @include('seo::_article')
@endsection

@section('script')
@include('seo::_js')
@if (!empty($companies))
@include('seo::_article_js')
<script>
(function () {
    'use strict';
    const R = {
        data: @json(route('seo.plans.data')), start: @json(route('seo.plans.start')), finish: @json(route('seo.plans.finish')), item: @json(route('seo.plans.item')),
        check: @json(route('seo.plans.check')), batch: @json(route('seo.plans.batch')), csv: @json(route('seo.plans.export')), zip: @json(route('seo.plans.zip')), reports: @json(route('seo.reports')),
        problems: @json(route('seo.issues.export')), changes: @json(route('seo.fixes.data')), page: @json(route('seo.plans.page')), own: @json(route('seo.plans.own')),
        account: @json(route('seo.plans.account')), growth: @json(route('seo.growth')),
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
    const GROUPS = @json($groups);
    const AI_READY = @json($aiReady);
    // the desktop app (Settings > Desktop app): null = not on this server yet; paired, on (fixes by itself), next run
    const APP = @json($app ?? null);
    // the admin's own things (PlanOwn): the kinds of work to pick from; null = the database is not updated yet
    const OWN = @json($own ?? null);
    // batchId: the open batch; null = the newest with work in it, 0 = all closed (then page counts)
    // q and siteId narrow the open batch; itemId: the thing a link points at; stale: an answer that came while somebody was writing
    // ai: the things whose texts the AI is writing again now, itemId => 'Writing 2 of 5…'
    // view: 'active' (Batches) or 'archived' (Archived); '' until the server says where ?batch= is
    const st = { business: @json($business), batchId: @json($batchId ?? ($page > 1 ? 0 : null)), page: @json($page), view: @json($view ?? ''), filter: 'all', show: ['todo', 'done'].includes(new URLSearchParams(window.location.search).get('show')) ? new URLSearchParams(window.location.search).get('show') : 'all', q: '', siteId: @json($siteId), itemId: @json($itemId), article: @json($articleId ?? null),
        open: {}, more: {}, groups: {}, shut: {}, groupsFor: null, D: null, seen: '', stale: false, changes: false, ai: {}, timer: null, polls: 0, req: 0 };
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
            '</div><p class="small text-secondary mt-2 mb-0">This takes a few minutes. You can leave this page, it goes on by itself. ' + esc(whatHappens()) + '</p></div>');
    }
    /* What a new analysis does with the batches there are. */
    function whatHappens() {
        const names = (L) => L.map((b) => b.name).join(' and ');
        const open = st.D.openBatches, fresh = open.filter((b) => !b.started), begun = open.filter((b) => b.started);
        return [fresh.length ? 'The new batch takes the place of ' + names(fresh) + ', which you have not started.' : '',
            begun.length ? names(begun) + (begun.length === 1 ? ' stays as it is' : ' stay as they are') + ', and the new batch has only what is not in ' + (begun.length === 1 ? 'it' : 'them') + '.' : ''].filter(Boolean).join(' ');
    }
    const company = () => companies.find((c) => c.key === st.business) || companies[0];

    // ------------------------------------------------------------------ what the analysis found
    function drawFound() {
        const L = st.D.last;
        if (!L || !L.sites.length) { $('#apFound').html(''); return; }
        const open = st.more.found !== undefined ? st.more.found : !st.D.batches.some((b) => b.startedAt);
        $('#apFound').html('<div class="card"><div class="card-body">' +
            '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><div><h5 class="text-dark mb-0" style="font-size:16px">What the analysis found</h5><small class="text-secondary">' + esc(day(L.at)) + ' · ' +
            (L.ai ? 'read by ' + esc(L.ai) : 'written by rules') + ' · ' + (L.items ? s(L.items, 'thing') + ' to do' + (L.groups ? ' in ' + s(L.groups, 'task group') : '') + (L.batch ? ', Batch ' + L.batch : '') : 'nothing new to do') + '</small></div>' +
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
    /* Batches (the open ones) | Archived (the ones marked done: by the button, or by themselves when everything in them was done) */
    function views() {
        const V = st.D.views, a = st.view === 'archived';
        if (!V.archived && !a) { return ''; }
        const tab = (k, label, n) => '<button type="button" class="ap-view' + (st.view === k ? ' is-on' : '') + '" role="tab" aria-selected="' + (st.view === k) + '" data-view="' + k + '">' + label +
            ' <span class="badge ' + (st.view === k ? 'bg-primary' : 'bg-light text-dark') + '">' + num(n) + '</span></button>';
        return '<div class="ap-views" role="tablist" aria-label="Batches">' + tab('active', '<i class="bx bx-task" aria-hidden="true"></i>Batches', V.active) + tab('archived', '<i class="bx bx-archive" aria-hidden="true"></i>Archived', V.archived) + '</div>';
    }
    function drawBatches() {
        const B = st.D.batches, archived = st.view === 'archived';
        if (!B.length) {
            const busy = st.D.plan && st.D.plan.busy;
            $('#apBatches').html(views() + (archived
                ? '<div class="seo-empty"><i class="bx bx-archive"></i><p>No batch is archived yet.</p><small class="text-secondary">A batch moves here by itself when everything in it is done (or skipped) and DS AXIS has seen the changes on the website, or when you mark it done.</small></div>'
                : '<div class="seo-empty"><i class="bx bx-task"></i><p>' + (busy ? 'The things to do come here when the analysis is finished.' : (st.D.views.archived ? 'Nothing to do now: every batch is done. They are in Archived.' : (st.D.last ? 'Nothing to do: the analysis found nothing new.' : 'No plan for ' + esc(company().name) + ' yet.'))) + '</p>' +
                (busy || st.D.last || st.D.views.archived ? '' : '<small class="text-secondary">Press Analyze everything. DS AXIS reads all the data of its ' + s(company().sites.length, 'website') + ' and writes what there is to do, sorted into task groups. What a check finds comes here by itself.</small>') +
                (OWN ? '<div class="seo-empty-acts mt-3"><button type="button" class="btn btn-light btn-sm" data-own="batch"><i class="bx bx-plus" aria-hidden="true"></i>Make a batch yourself</button></div>' : '') + '</div>'));
            return;
        }
        const p = st.D.pager;
        $('#apBatches').html(views() + (archived ? '<div class="ap-hint"><i class="bx bx-archive" aria-hidden="true"></i><div>The batches that are done. A batch moves here by itself as soon as everything in it is done (or skipped), or when you mark it done; DS AXIS goes on looking at its changes on the website, and a thing that goes back on the list brings it back. ' +
            'What changed after each one is in <a class="text-primary" href="' + esc(R.reports) + '?tab=batches">Reports &gt; Batches</a>; Open the batch again (its ⋯ menu) brings one back.</div></div>' : '') +
            '<div class="ap-list-head" tabindex="-1"><h5>' + (archived ? s(p.total, 'archived batch', 'archived batches') : s(p.total, 'batch', 'batches')) + '</h5>' +
            '<div class="ap-list-acts">' + (OWN && !archived ? '<button type="button" class="btn btn-sm btn-primary" data-own="batch"><i class="bx bx-plus me-1" aria-hidden="true"></i>New batch</button>' : '') +
            '<div class="dropdown"><button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-download me-1" aria-hidden="true"></i>Download as CSV</button><div class="dropdown-menu dropdown-menu-end seo-export-menu">' +
            (st.D.openBatches.length ? '<button type="button" class="dropdown-item" id="apCsvAll"><span class="text-dark">Everything still to do</span><small class="d-block text-secondary">One row for each thing not done yet, of every open batch of this company</small></button>' : '') +
            '<button type="button" class="dropdown-item" id="apCsvPick"><span class="text-dark">Choose the company and what&hellip;</span><small class="d-block text-secondary">Only what is not done yet or everything, one company or every company, Archived batches too</small></button>' +
            '<button type="button" class="dropdown-item" id="apCsvProblems"><span class="text-dark">Every open problem</span><small class="d-block text-secondary">One row for each problem on a page, with its evidence, how to fix it and a brief for an AI</small></button></div></div></div></div>' +
            B.map(panel).join('') + pager(p));
        drawHead();
    }
    const batch = () => st.D.batches.find((b) => b.id === st.batchId) || null;

    /* One batch: its line to open and close it, its downloads, and (when open) its things. */
    function panel(b) {
        const on = b.id === st.batchId, done = b.status === 'done';
        return '<section class="ap-panel' + (on ? ' is-on' : '') + '" data-id="' + b.id + '"><div class="ap-panel-head"><h5 class="ap-panel-title"><button type="button" class="ap-panel-toggle" aria-expanded="' + on + '" aria-controls="apb-' + b.id + '">' +
            '<i class="bx bx-chevron-down ap-group-arrow" aria-hidden="true"></i><span class="ap-panel-text"><span class="ap-panel-name">' + esc(b.name) +
            (done ? '<span class="badge bg-success"><i class="bx bx-check" aria-hidden="true"></i> Done</span>' : (b.startedAt ? '<span class="badge bg-info text-white">Started</span>' : '<span class="badge bg-light text-dark">Not started</span>')) +
            (b.notSeen ? '<span class="badge bg-danger">' + b.notSeen + ' not on the website</span>' : '') + '</span>' +
            '<span class="ap-group-hint">' + (b.growth ? 'content growth, ' : b.own ? 'made by you, ' : b.analysis ? 'analyzed ' : 'found by the checks, ') + esc(day(b.madeAt)) + (done ? (b.byItself ? ', archived by itself ' : ', marked done ') + esc(day(b.doneAt)) : '') + (b.done ? ' · ' + b.confirmed + ' seen on the website' : '') + '</span></span>' +
            '<span class="ap-group-side"><span class="ap-group-count">' + b.done + ' of ' + b.total + ' done' + (b.skipped ? ', ' + b.skipped + ' skipped' : '') + '</span>' +
            '<span class="ap-bar d-block"><span style="width:' + Math.round((b.done + b.skipped) / (b.total || 1) * 100) + '%"></span></span></span></button></h5>' +
            '<div class="ap-panel-acts">' + (APP && !done ? readySwitch(b) : '') + (b.total ? '<button type="button" class="btn btn-sm btn-light" data-zip title="A .zip file with one CSV per task group"><i class="bx bx-download me-1" aria-hidden="true"></i>Download ZIP<span class="visually-hidden"> of ' + esc(b.name) + ', one CSV per task group</span></button>' : '') +
            '<div class="dropdown"><button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for ' + esc(b.name) + '"><i class="bx bx-dots-horizontal-rounded" aria-hidden="true"></i></button><div class="dropdown-menu dropdown-menu-end">' +
            (b.todo ? '<button type="button" class="dropdown-item" data-csv="todo"><i class="bx bx-file me-2" aria-hidden="true"></i>CSV of what is not done yet</button>' : '') +
            (b.total ? '<button type="button" class="dropdown-item" data-csv="all"><i class="bx bx-file me-2" aria-hidden="true"></i>One CSV with everything</button>' : '') +
            (done ? '<a class="dropdown-item" href="' + esc(R.reports) + '?tab=batches&batch=' + b.id + '"><i class="bx bx-line-chart me-2" aria-hidden="true"></i>What changed after it</a>' +
                '<button type="button" class="dropdown-item" data-batch="reopen"><i class="bx bx-revision me-2" aria-hidden="true"></i>Open the batch again</button>' : '') +
            '<div class="dropdown-divider"></div><button type="button" class="dropdown-item text-danger" data-batch="delete"><i class="bx bx-trash me-2" aria-hidden="true"></i>Delete the batch</button></div></div></div></div>' +
            (on ? '<div class="ap-panel-body" id="apb-' + b.id + '"><div id="apHead"></div><div id="apItems"></div></div>' : '') + '</section>';
    }

    /* The desktop app fixes an open batch only when this is on. */
    const readySwitch = (b) => '<div class="form-check form-switch ap-ready" title="The desktop app on your computer fixes what is in it, in the websites\' code, and pushes it">' +
        '<input class="form-check-input" type="checkbox" role="switch" id="apr-' + b.id + '" data-ready' + (b.ready ? ' checked' : '') + '>' +
        '<label class="form-check-label" for="apr-' + b.id + '">Ready to be fixed<span class="visually-hidden">: ' + esc(b.name) + '</span></label></div>';
    function readyText(b) {
        if (st.D.fixing && b.ready) {
            return '<strong>The desktop app is working now</strong> <span class="text-secondary">(since ' + esc(st.D.fixing.since) + (st.D.fixing.machine ? ' on ' + esc(st.D.fixing.machine) : '') + ')</span>. Each thing is marked done here as soon as it is finished; this page follows by itself.';
        }
        const by = b.readyBy ? ' <span class="text-secondary">(switched on by ' + esc(b.readyBy) + ', ' + esc(day(b.readyAt)) + ')</span>' : '';
        const where = '<a href="' + esc(APP.settings) + '">Settings &gt; Desktop app</a>';
        if (!APP.paired) { return '<strong>Ready to be fixed</strong>' + by + '. The desktop app is not set up yet: ' + where + ' has the download and the steps.'; }
        if (!APP.on) { return '<strong>Ready to be fixed</strong>' + by + '. Automatic fixing is off: press Fix now in ' + where + ', or switch it on there.'; }
        if (APP.whenReady) {   // Settings > Desktop app > "Also as soon as a batch is ready" (2026-12-31)
            return '<strong>Ready to be fixed</strong>' + by + '. The desktop app takes it up within about 10 minutes of it being ready' + (APP.online ? '' : ', as soon as your computer is on') + '; what is left waits for its next run, ' + esc(APP.next) + '. It follows your notes for the AI.';
        }
        return '<strong>Ready to be fixed</strong>' + by + '. The desktop app fixes it on its next run, ' + esc(APP.next) + (APP.online ? '' : ', or as soon as your computer is on after that') + '. It follows your notes for the AI.';
    }

    /* 1 … 4 5 6 … 30 */
    function pager(p) {
        if (p.pages < 2) { return ''; }
        const nums = [];
        for (let n = 1; n <= p.pages; n++) {
            if (n === 1 || n === p.pages || Math.abs(n - p.page) <= 1 || p.pages <= 7) { nums.push(n); } else if (nums[nums.length - 1] !== 0) { nums.push(0); }
        }
        const to = (n, label, name, off) => '<li class="page-item' + (off ? ' disabled' : '') + (n === p.page && !off ? ' active' : '') + '"><button type="button" class="page-link" data-page="' + n + '" aria-label="' + name + '"' + (off ? ' disabled' : '') + (n === p.page && !off ? ' aria-current="page"' : '') + '>' + label + '</button></li>';
        const first = (p.page - 1) * p.perPage + 1;
        return '<nav class="ap-pager" aria-label="Pages of batches"><small>' + (st.view === 'archived' ? 'Archived batches ' : 'Batches ') + first + ' to ' + Math.min(p.total, first + p.perPage - 1) + ' of ' + p.total + ', the newest first</small><ul class="pagination pagination-sm mb-0">' +
            to(p.page - 1, '<i class="bx bx-chevron-left" aria-hidden="true"></i>', 'The page before', p.page === 1) +
            nums.map((n) => n ? to(n, n, 'Page ' + n) : '<li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>').join('') +
            to(p.page + 1, '<i class="bx bx-chevron-right" aria-hidden="true"></i>', 'The next page', p.page === p.pages) + '</ul></nav>';
    }

    /* Inside the open batch: what to show, and what can be done with it. */
    function drawHead() {
        const b = batch();
        if (!b) { return; }
        const done = b.status === 'done';
        const high = st.D.items.filter((i) => i.status === 'todo' && i.impact === 'high').length, auto = st.D.items.filter(canChange).length;
        const here = company().sites.filter((x) => x.id === st.siteId || st.D.items.some((i) => i.siteId === x.id));
        // Show: everything, only what is not marked done yet, or only what is marked done (2026-12-23; the user: "a filter in each batch to show only the ones that are not yet marked as done or only marked as done")
        const S = [['all', 'All', b.total], ['todo', 'Not done yet', b.todo], ['done', 'Marked done', b.done]];
        const F = [['auto', 'DS AXIS can change', auto], ['high', 'High impact' + (done ? ', not done' : ' to do'), b.todo > high ? high : 0], ['bad', 'Not on the website', b.notSeen], ['skipped', 'Skipped', b.skipped]].filter((f) => f[2] || st.filter === f[0]);
        $('#apHead').html('<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3"><div class="ap-filters">' +
            '<span class="ap-show-label" id="apShowLabel">Show</span><div class="btn-group btn-group-sm" role="group" aria-labelledby="apShowLabel">' +
            S.map((f) => '<button type="button" class="btn ' + (st.show === f[0] ? 'btn-primary' : 'btn-light') + '" data-show="' + f[0] + '" aria-pressed="' + (st.show === f[0]) + '">' + f[1] + ' (' + f[2] + ')</button>').join('') + '</div>' +
            (F.length ? '<div class="ap-filters ms-1" role="group" aria-label="Only">' + F.map((f) => '<button type="button" class="btn btn-sm ' + (st.filter === f[0] ? 'btn-primary' : 'btn-light') + '" data-filter="' + f[0] + '" aria-pressed="' + (st.filter === f[0]) + '">' + f[1] + ' (' + f[2] + ')</button>').join('') + '</div>' : '') + '</div>' +
            '<div class="d-flex flex-wrap gap-2 ap-head-acts">' +
            (OWN && !done ? '<button type="button" class="btn btn-sm btn-primary" data-own="item"><i class="bx bx-plus me-1" aria-hidden="true"></i>Add a thing to do</button>' : '') +
            (b.done ? '<button type="button" class="btn btn-sm btn-light" id="apCheckAll"><i class="bx bx-search me-1" aria-hidden="true"></i>Check the website now</button>' : '') +
            (done ? '<a class="btn btn-sm btn-primary" href="' + esc(R.reports) + '?tab=batches&batch=' + b.id + '"><i class="bx bx-line-chart me-1" aria-hidden="true"></i>What changed after it</a>'
                : '<button type="button" class="btn btn-sm btn-success" id="apBatchDone"' + (b.done ? '' : ' disabled title="Mark at least one thing done first"') + '><i class="bx bx-check-double me-1" aria-hidden="true"></i>Mark the batch done</button>') + '</div></div>' +
            (b.archive ? '<div class="ap-hint"><i class="bx bx-archive-in" aria-hidden="true"></i><div>' + archiveText(b) + '</div></div>' : '') +
            (APP && !done && b.ready ? '<div class="ap-hint"><i class="bx bx-bot" aria-hidden="true"></i><div>' + readyText(b) + '</div></div>' : '') +
            (b.own && !done ? '<div class="ap-hint"><i class="bx bx-user" aria-hidden="true"></i><div>This batch is yours: an analysis does not change it, and the checks put nothing in it.</div></div>' : '') +
            (b.growth && !done ? '<div class="ap-hint"><i class="bx bx-trending-up" aria-hidden="true"></i><div>DS AXIS writes these new articles by itself: every idea from the keyword research on <a class="text-primary" href="' + esc(R.growth) + '">Content growth</a> comes here without a click. Read each one here, and Write again with what should be different. anee.io and TouristGuide.ph articles go on the website once written and this batch is Ready to be fixed (or when you press Publish), with Take it down to undo; for other websites the desktop app puts each one in the site\'s code once it is written.</div></div>' : '') +
            (b.analysis || b.own || b.growth || done || (st.D.plan && st.D.plan.busy) ? '' : '<div class="ap-hint"><i class="bx bx-info-circle" aria-hidden="true"></i><div>This batch has what the checks of the pages found. Press ' + (st.D.last ? 'Analyze again' : 'Analyze everything') + ' to read it together with all the other data, for the full plan.</div></div>') +
            (b.total > 5 || st.q || st.siteId || here.length > 1 ? '<div class="ap-find"><input type="search" class="form-control form-control-sm" id="apQ" placeholder="Search this batch: words, a page, a keyword" aria-label="Search this batch" maxlength="100" value="' + esc(st.q) + '">' +
                (here.length > 1 || st.siteId ? '<select class="form-select form-select-sm" id="apSite" aria-label="Website"><option value="">All its websites</option>' +
                    here.map((x) => '<option value="' + x.id + '"' + (x.id === st.siteId ? ' selected' : '') + '>' + esc(x.name) + '</option>').join('') + '</select>' : '') + '</div>' : ''));
    }
    /* An open batch with nothing left to do: when it moves to Archived by itself, or why not yet. */
    function archiveText(b) {
        const w = b.archive.why, now = ' Mark the batch done to move it now.';
        if (w === 'soon') { return '<strong>Everything in it is done.</strong> It moves to Archived by itself within a minute.'; }
        if (w === 'busy') { return '<strong>Everything in it is done.</strong> It moves to Archived by itself when the analysis or the content growth working on it is finished.' + now; }
        if (w === 'own') { return '<strong>Everything in it is done so far.</strong> DS AXIS closes this batch by itself when every anee.io post is read.'; }
        if (w === 'nothing') { return 'Everything in it is skipped: nothing was done, so it does not move to Archived. Delete it from its ⋯ menu if it is no longer needed.'; }
        return '';
    }
    /* The problems of a thing that DS AXIS can fix on the page when you approve. */
    const changes = (i) => i.issueIds.map((id) => st.D.issues[id]).filter((x) => x && x.fixType === 'auto' && ['open', 'manual'].includes(x.status));
    const canChange = (i) => i.status === 'todo' && changes(i).length > 0;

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
    /* The admin's own instruction for the AI, on this one thing. */
    function noteBox(i) {
        if (!i.aiNote) { return ''; }
        return '<div class="ap-note"><i class="bx bx-bot" aria-hidden="true"></i><div class="ap-note-text"><strong>Your note for the AI</strong><p>' + esc(i.aiNote) + '</p>' +
            '<small role="status" class="ap-writing">' + writingNow(i.id) + '</small></div>' +
            '<button type="button" class="btn btn-sm btn-light" data-act="note"><i class="bx bx-pencil me-1" aria-hidden="true"></i>Edit<span class="visually-hidden"> your note for the AI</span></button></div>';
    }
    /* The page texts the desktop app wrote for it, with what changed and Undo. An address without
       https:// (anee.io's setting had none until 2026-12-22) would open inside DS AXIS: it gets one. */
    function wroteBox(i) {
        const L = (i.pages || []).map((p) => Object.assign({}, p, { url: /^https?:\/\//i.test(p.url || '') || /^\//.test(p.url || '') ? p.url : 'https://' + p.url }));
        if (!L.length) { return ''; }
        return '<div class="ap-wrote"><strong class="text-dark" style="font-size:13px">' + (L.length === 1 ? 'The page' : 'The ' + L.length + ' pages') + ' the desktop app wrote</strong><ul class="list-unstyled mb-0 mt-1">' + L.map((p) =>
            '<li><a href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(Seo.path(p.url)) + '<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a>' +
            (p.isNew ? '<span class="badge bg-info text-white">New page</span>' : '') + (p.undone ? '<span class="badge bg-light text-dark">Undone</span>' : '') +
            '<button type="button" class="btn btn-sm btn-light" data-page-see="' + p.id + '">What changed</button>' +
            (p.undone ? '' : '<button type="button" class="btn btn-sm btn-light" data-page-undo="' + p.id + '" data-new="' + (p.isNew ? 1 : 0) + '"><i class="bx bx-undo me-1" aria-hidden="true"></i>Undo</button>') + '</li>').join('') + '</ul></div>';
    }

    /* What the desktop app did with it: why it is still to do, or the commit that fixed it. */
    const AGENT = { not_possible: ['is-bad', 'bx-block', 'The desktop app could not do this one'], failed: ['is-bad', 'bx-error', 'The desktop app tried, and it did not work'],
        held: ['', 'bx-time-five', 'The desktop app left this one for its next run'], person: ['', 'bx-user', 'This one needs you'] };
    function agentBox(i) {
        const a = i.agent;
        if (!a) { return ''; }
        if (a.state === 'fixed') { return i.status === 'done' && a.commit ? '<div class="ap-from">Fixed by the desktop app in commit <code>' + esc(a.commit.slice(0, 10)) + '</code>, ' + esc(day(a.at)) + '</div>' : ''; }
        const x = AGENT[a.state];
        if (!x || i.status !== 'todo') { return ''; }
        const stopped = a.state === 'failed' && a.tries >= (APP ? APP.maxTries : 3);
        const title = a.state === 'failed' ? (stopped ? 'The desktop app tried ' + s(a.tries, 'time') + ' and stopped' : 'The desktop app tried ' + s(a.tries, 'time') + ': it tries again on its next run') : x[2];
        return '<div class="ap-agent ' + x[0] + '"><i class="bx ' + x[1] + '" aria-hidden="true"></i><div class="ap-agent-text"><strong>' + esc(title) + '</strong>' + (a.note ? '<p>' + esc(a.note) + '</p>' : '') +
            '<small>' + esc(day(a.at)) + '</small></div>' +
            (a.state === 'not_possible' || stopped ? '<button type="button" class="btn btn-sm btn-light" data-act="agent-retry"><i class="bx bx-revision me-1" aria-hidden="true"></i>Try again<span class="visually-hidden"> with the desktop app</span></button>' : '') + '</div>';
    }
    /* What DS AXIS did in the admin's accounts: Google Analytics, the tracked keywords (Services\Accounts\AccountWork). */
    const WHERE = { ga: 'Google Analytics', keywords: 'the tracked keywords' };
    const acctWhere = (i) => ((i.acctAbout || []).length ? i.acctAbout : ['ga', 'keywords']).map((k) => WHERE[k]).join(' and ');
    const acctLabel = (i) => i.acctAbout.length === 1 ? (i.acctAbout[0] === 'ga' ? 'Do it in Google Analytics' : 'Change the tracked keywords') : 'Let DS AXIS do it';
    function acctBox(i) {
        const a = i.acct, ch = i.acctChanges || [];
        if (!a && !ch.length) { return ''; }
        const list = ch.length ? '<ul class="ap-acct-list">' + ch.map((c) => '<li><span>' + esc(c.label) + (c.undone ? ' <span class="badge bg-light text-dark">Undone</span>' : '') + '</span>' +
            (c.undone ? '' : '<button type="button" class="btn btn-sm btn-light" data-acct-undo="' + c.id + '"><i class="bx bx-undo me-1" aria-hidden="true"></i>Undo<span class="visually-hidden">: ' + esc(c.label) + '</span></button>') + '</li>').join('') + '</ul>' : '';
        const state = a ? a.state : 'not_mine';
        let cls = '', icon = 'bx-cog', title = 'What DS AXIS changed in your accounts', again = '';
        if (state === 'asked' || state === 'working') { icon = 'bx-loader-alt bx-spin'; title = 'DS AXIS is doing this in ' + acctWhere(i) + '…'; }
        else if (state === 'done') { icon = 'bx-check-circle'; title = 'Done by DS AXIS in your accounts'; }
        else if (state === 'person') { icon = 'bx-user'; title = ch.some((c) => !c.undone) || (a.found || []).length ? 'DS AXIS did its part. The rest needs you' : 'This needs you'; again = 'Try again'; }
        else if (state === 'failed') { cls = 'is-bad'; icon = 'bx-error'; title = 'DS AXIS could not do this in ' + acctWhere(i); again = 'Try again'; }
        else if (state === 'undone') { icon = 'bx-undo'; title = 'You undid what DS AXIS changed'; again = 'Do it again'; }
        else if (!list) { return ''; }
        const note = a && state !== 'not_mine' && a.note ? a.note.split('\n').filter((l) => l && !ch.some((c) => c.label === l)).join('\n') : '';
        const found = a && (a.found || []).length && state !== 'not_mine' ? '<div class="ap-acct-found"><strong>What DS AXIS found</strong><ul>' + a.found.map((x) => '<li>' + esc(x) + '</li>').join('') + '</ul></div>' : '';
        const steps = a && a.steps.length ? '<ol class="ap-acct-steps">' + a.steps.map((x) => '<li>' + esc(x) + '</li>').join('') + '</ol>' : '';
        // 2026-12-24: the work on the website it found went to the desktop app, as things of their own in this batch
        const site = a && (a.website || []).length && state !== 'not_mine' ? '<div class="ap-acct-found"><strong>For the desktop app (work on the website)</strong><ul>' + a.website.map((w) => '<li><a href="#" class="text-primary" data-goto-item="' + (+w.id) + '">' + esc(w.title) + '</a></li>').join('') + '</ul></div>' : '';
        const open = a && a.open.length ? '<div class="ap-acct-open">' + a.open.map((o) => '<a class="btn btn-sm btn-light" href="' + esc(o.url) + '" target="_blank" rel="noopener noreferrer"><i class="bx bx-link-external me-1" aria-hidden="true"></i>' + esc(o.label) + '<span class="visually-hidden"> (opens in a new tab)</span></a>').join('') + '</div>' : '';
        const can = again && i.status === 'todo';
        return '<div class="ap-agent ' + cls + '"><i class="bx ' + icon + '" aria-hidden="true"></i><div class="ap-agent-text"><strong>' + esc(title) + '</strong>' + list + (note ? '<p>' + esc(note) + '</p>' : '') + found + site + steps + open +
            (a && a.at && state !== 'not_mine' ? '<small>' + esc(day(a.at)) + '</small>' : '') + '</div>' +
            (can ? '<button type="button" class="btn btn-sm btn-light" data-act="acct-do"><i class="bx bx-revision me-1" aria-hidden="true"></i>' + again + '<span class="visually-hidden"> in ' + esc(acctWhere(i)) + '</span></button>' : '') + '</div>';
    }
    /* An article the content growth writes: what it is at, and its buttons (read, publish, take down, write again). */
    const READABLE = ['written', 'published', 'placed', 'undone'];
    function articleNote(i) {
        const g = i.growth;
        if (!g || i.status === 'skipped') { return ''; }
        if (g.status === 'writing') { return '<div class="ap-from"><i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>DS AXIS is writing it' + (g.format === 'anee' ? ' with anee.io\'s writer' : ' with Claude (research first, then the text)') + ', a step a minute.</div>'; }
        if (g.status === 'failed' || g.error) { return '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>' + esc(g.error || 'It could not be written.') + '</div>'; }
        return '';
    }
    function articleActs(i) {
        const g = i.growth;
        if (!g || i.status === 'skipped') { return ''; }
        const word = g.kind === 'answer' ? 'answer' : 'article';
        return (READABLE.includes(g.status) ? '<button type="button" class="btn btn-sm btn-primary" data-act="art-read"><i class="bx bx-book-reader me-1" aria-hidden="true"></i>Read the ' + word + '</button>' : '') +
            (g.status === 'written' && g.format !== 'article' && i.status === 'todo' ? '<button type="button" class="btn btn-sm btn-success" data-act="art-publish"><i class="bx bx-upload me-1" aria-hidden="true"></i>Publish</button>' : '') +
            (g.status === 'published' ? '<button type="button" class="btn btn-sm btn-light" data-act="art-undo"><i class="bx bx-undo me-1" aria-hidden="true"></i>Take it down</button>' : '') +
            (['written', 'failed', 'undone'].includes(g.status) ? '<button type="button" class="btn btn-sm btn-light" data-act="art-again"><i class="bx bx-revision me-1" aria-hidden="true"></i>Write again</button>' : '');
    }
    const writingNow = (id) => st.ai[id] ? '<i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>' + esc(st.ai[id]) : '';
    function itemCard(i, n) {
        const imp = IMPACT[i.impact] || IMPACT.medium;
        const b = batch();
        const many = company().sites.length > 1;
        const issues = i.issueIds.map((id) => st.D.issues[id]).filter(Boolean);
        const todo = i.status === 'todo' && b && b.status === 'open';
        const left = i.status === 'todo' && !todo;   // its batch is marked done without it
        const href = i.url ? esc(i.url) : '';
        const auto = i.status === 'todo' ? changes(i).length : 0;
        const others = !auto || (issues.length > auto && !st.open[i.id]);   // beside the green button only when it shows more
        return '<article class="ap-item is-' + i.status + '" data-id="' + i.id + '" data-impact="' + esc(i.impact) + '">' +
            '<div class="ap-meta"><span class="text-secondary">' + n + '</span><span class="badge ' + imp[0] + '"><i class="bx ' + imp[1] + ' me-1" aria-hidden="true"></i>' + imp[2] + '</span><span class="badge bg-light text-dark">' + esc(EFFORT[i.effort] || EFFORT.medium) + '</span><span class="badge bg-light text-dark">' + esc(AREA[i.area] || i.area) + '</span>' +
            (auto ? '<span class="badge bg-success-subtle text-success"><i class="bx bx-check-shield me-1" aria-hidden="true"></i>DS AXIS can change it</span>' : '') +
            (i.own ? '<span class="badge bg-info text-white"><i class="bx bx-user me-1" aria-hidden="true"></i>Yours</span>' : '') +
            (i.fromAxis ? '<span class="badge bg-light text-dark" title="DS AXIS found this work on the website while doing a setting in your accounts, for the desktop app"><i class="bx bx-code-alt me-1" aria-hidden="true"></i>Found by DS AXIS</span>' : '') +
            (i.growth ? '<span class="badge bg-light text-dark"><i class="bx bx-trending-up me-1" aria-hidden="true"></i>New article' + (i.growth.score !== null && i.growth.score !== undefined ? ', ' + esc(i.growth.score) + '/100' : '') + (i.growth.status === 'published' || i.growth.status === 'placed' ? ', on the website' : i.growth.status === 'undone' ? ', taken down' : i.growth.status === 'writing' ? ', DS AXIS is writing it' : i.growth.status === 'written' ? ', written' : i.growth.status === 'failed' ? ', could not be written' : '') + '</span>' : '') +
            (i.addedAt && !i.own && b && b.analysis ? '<span class="badge bg-light text-dark" title="Found after the analysis"><i class="bx bx-plus me-1" aria-hidden="true"></i>Added ' + esc(day(i.addedAt)) + '</span>' : '') +
            (many && i.site ? '<span class="badge bg-light text-dark"><i class="bx bx-globe me-1" aria-hidden="true"></i>' + esc(i.site) + '</span>' : '') +
            (i.status === 'done' ? '<span class="badge bg-success"><i class="bx bx-check me-1" aria-hidden="true"></i>Marked done</span>' : (i.status === 'skipped' ? '<span class="badge bg-secondary">Skipped</span>' : (left ? '<span class="badge bg-secondary">Not done</span>' : ''))) + '</div>' +
            '<h6 class="ap-title">' + esc(i.title) + '</h6>' +
            (i.url ? '<a class="small text-primary text-break" href="' + href + '" target="_blank" rel="noopener">' + esc(path(i.url)) + ' <i class="bx bx-link-external" aria-hidden="true"></i></a>' : '') +
            (i.keyword ? '<span class="small text-secondary' + (i.url ? ' ms-2' : '') + '">for the search "' + esc(i.keyword) + '"</span>' : '') +
            (i.status === 'done' && !st.more['w' + i.id] ? '' : (i.what === i.title ? '' : '<p class="ap-what">' + esc(i.what) + '</p>') + (i.why ? '<p class="ap-why"><strong>Why:</strong> ' + esc(i.why) + '</p>' : '') +
                (i.sourceNames.length ? '<div class="ap-from">From: ' + esc(i.sourceNames.join(', ')) + '</div>' : '')) +
            (i.status === 'skipped' && i.note ? '<div class="ap-from">' + esc(i.note) + '</div>' : '') + articleNote(i) + checkBox(i) + noteBox(i) + (i.acct && i.acct.state !== 'not_mine' ? '' : agentBox(i)) + acctBox(i) + wroteBox(i) +
            '<div class="ap-acts">' +
            (auto ? '<button type="button" class="btn btn-sm btn-success" data-more="issues" aria-expanded="' + !!st.open[i.id] + '"><i class="bx bx-check-shield me-1" aria-hidden="true"></i>' + (st.open[i.id] ? 'Hide ' : 'See ') + (auto === 1 ? 'the change' : 'the ' + auto + ' changes') + (st.open[i.id] ? '' : ' and approve') + '</button>' : '') +
            (todo && i.acctAbout.length && (!i.acct || (i.acct.state === 'not_mine' && i.agent && i.agent.state === 'not_possible')) ? '<button type="button" class="btn btn-sm btn-primary" data-act="acct-do"><i class="bx bx-cog me-1" aria-hidden="true"></i>' + acctLabel(i) + '</button>' : '') +
            (todo ? '<button type="button" class="btn btn-sm ' + (auto ? 'btn-light' : 'btn-success') + '" data-act="done"><i class="bx bx-check me-1" aria-hidden="true"></i>Mark done</button>' : '') +
            (i.status === 'done' ? '<button type="button" class="btn btn-sm btn-light" data-act="check"' + (i.check.next === 'soon' ? ' disabled' : '') + '><i class="bx bx-search me-1" aria-hidden="true"></i>Check now</button>' +
                (i.asks === 'link' && !i.resultUrl ? '<button type="button" class="btn btn-sm btn-light" data-act="done"><i class="bx bx-link me-1" aria-hidden="true"></i>Give the address of the link</button>' : '') +
                '<button type="button" class="btn btn-sm btn-light" data-more="what" aria-expanded="' + !!st.more['w' + i.id] + '"><i class="bx bx-detail me-1" aria-hidden="true"></i>' + (st.more['w' + i.id] ? 'Hide what to do' : 'What to do') + '</button>' : '') +
            (issues.length && others ? '<button type="button" class="btn btn-sm btn-light" data-more="issues" aria-expanded="' + !!st.open[i.id] + '"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>' + (st.open[i.id] ? 'Hide the ' : '') + s(issues.length, 'problem') + (st.open[i.id] ? '' : ' it covers') + '</button>' : '') +
            (i.aiNote || i.status === 'skipped' ? '' : '<button type="button" class="btn btn-sm btn-light" data-act="note"><i class="bx bx-message-square-edit me-1" aria-hidden="true"></i>Add a note for the AI</button>') +
            articleActs(i) +
            '<button type="button" class="btn btn-sm btn-light" data-act="brief"><i class="bx bx-copy me-1" aria-hidden="true"></i>Copy for an AI</button>' +
            (todo && i.own && OWN ? '<button type="button" class="btn btn-sm btn-light" data-act="edit"><i class="bx bx-pencil me-1" aria-hidden="true"></i>Edit</button><button type="button" class="btn btn-sm btn-light" data-act="remove"><i class="bx bx-trash text-danger me-1" aria-hidden="true"></i>Remove</button>' : '') +
            (todo && !i.own ? '<button type="button" class="btn btn-sm btn-light" data-act="skip"><i class="bx bx-hide me-1" aria-hidden="true"></i>Skip</button>' : '') +
            (!todo && !left && b && b.status === 'open' ? '<button type="button" class="btn btn-sm btn-light" data-act="reopen"><i class="bx bx-revision me-1" aria-hidden="true"></i>To do again</button>' : '') +
            '</div>' + (st.open[i.id] && issues.length ? '<div class="ap-sub">' + issues.map((x) => Seo.issueCard(x, { only: issues.length === 1 })).join('') + '</div>' : '') + '</article>';
    }
    const notSeen = (i) => i.status === 'done' && ['missing', 'back'].includes(i.check.state);
    const FILTER = { all: () => true, bad: notSeen, auto: canChange, high: (i) => i.status === 'todo' && i.impact === 'high' };
    const SHOW = { all: () => true, todo: (i) => i.status === 'todo', done: (i) => i.status === 'done' };
    const narrowed = () => st.filter !== 'all' || st.show !== 'all' || !!st.q.trim() || !!st.siteId;
    const words = (i) => [i.title, i.what, i.why, i.url, i.keyword, i.site, i.aiNote].concat(i.issueIds.map((id) => st.D.issues[id]).filter(Boolean).flatMap((x) => [x.title, x.url])).filter(Boolean).join(' ').toLowerCase();
    const matches = (i) => (!st.siteId || i.siteId === st.siteId) && st.q.trim().toLowerCase().split(/\s+/).every((w) => !w || words(i).includes(w));
    /* With a filter or a search on, every group that has something is open; else the first with work left, and what was clicked. */
    const isOpen = (key) => narrowed() ? !st.shut[key] : !!st.groups[key];
    function drawItems() {
        const all = st.D.items;
        if (st.groupsFor !== st.batchId) {
            const first = GROUPS.find((g) => all.some((i) => i.group === g.key && i.status === 'todo')) || GROUPS.find((g) => all.some((i) => i.group === g.key));
            st.groupsFor = st.batchId;
            st.groups = first ? { [first.key]: true } : {};
        }
        const is = FILTER[st.filter] || ((i) => i.status === st.filter), shown = SHOW[st.show] || SHOW.all, pass = (i) => shown(i) && is(i) && matches(i);
        const html = GROUPS.map((g) => {
            const mine = all.filter((i) => i.group === g.key), rows = mine.filter(pass);
            return rows.length ? groupBox(g, mine, rows) : '';
        }).join('');
        $('#apItems').html(html || (st.D.batches.length ? '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>' + (st.show === 'done' && st.filter === 'all' && !st.q.trim() ? 'Nothing in this batch is marked done yet.' : st.show === 'todo' && st.filter === 'all' && !st.q.trim() ? 'Everything in this batch is marked done or skipped.' : 'Nothing here.') + '</p>' + (all.length && narrowed() ? '<button type="button" class="btn btn-sm btn-light" id="apShowAll">Show the whole batch</button>' : '') + '</div>' : ''));
    }
    /* A link to one thing: its group is open, and it is marked. */
    function goTo(id) {
        const i = st.D.items.find((x) => x.id === id);
        if (!i) { return; }
        Object.assign(st, { filter: 'all', show: 'all', q: '', siteId: null, groupsFor: st.batchId, groups: { [i.group]: true } });
        drawHead(); drawItems();
        const el = document.querySelector('.ap-item[data-id="' + id + '"]');
        if (el) { el.classList.add('is-here'); el.scrollIntoView({ block: 'center' }); }
    }
    function groupBox(g, mine, rows) {
        const n = (f) => mine.filter(f).length;
        const done = n((i) => i.status === 'done'), skipped = n((i) => i.status === 'skipped'), todo = mine.length - done - skipped;
        const high = n(FILTER.high), bad = n(notSeen), open = isOpen(g.key);
        return '<section class="ap-group' + (todo ? '' : ' is-finished') + '" data-group="' + g.key + '"><h6 class="m-0"><button type="button" class="ap-group-head" aria-expanded="' + open + '" aria-controls="apg-' + g.key + '">' +
            '<i class="bx ' + (todo ? g.icon : 'bx-check') + ' ap-group-icon" aria-hidden="true"></i><span class="ap-group-text"><span class="ap-group-name">' + esc(g.name) + '</span><span class="ap-group-hint">' + esc(g.hint) + '</span></span>' +
            '<span class="ap-group-flags">' + (high ? '<span class="badge bg-primary">' + high + ' high impact</span>' : '') + (bad ? '<span class="badge bg-danger">' + bad + ' not on the website</span>' : '') + '</span>' +
            '<span class="ap-group-side"><span class="ap-group-count">' + done + ' of ' + mine.length + ' done' + (skipped ? ', ' + skipped + ' skipped' : '') + (rows.length < mine.length ? ' · showing ' + rows.length : '') + '</span>' +
            '<span class="ap-bar d-block"><span style="width:' + Math.round((done + skipped) / mine.length * 100) + '%"></span></span></span>' +
            '<i class="bx bx-chevron-down ap-group-arrow" aria-hidden="true"></i></button></h6>' +
            '<div class="ap-group-body" id="apg-' + g.key + '"' + (open ? '' : ' hidden') + '>' + (open ? rows.map((i) => itemCard(i, st.D.items.indexOf(i) + 1)).join('') : '') + '</div></section>';
    }
    const find = (el) => { const id = Number($(el).closest('.ap-item').data('id')); return st.D.items.find((i) => i.id === id); };

    // ------------------------------------------------------------------ loading
    function load(poll) {
        const mine = ++st.req;
        if (!poll) { st.polls = 0; }
        const asked = st.batchId;
        return Seo.get(R.data, { business: st.business, batchId: st.batchId === null ? '' : st.batchId, page: st.page, view: st.view, poll: poll ? 1 : '' }, { quiet: !!poll }).then((res) => {
            if (mine !== st.req) { return; }
            const was = st.D;
            st.D = res.data;
            companies = st.D.companies;
            // the open batch was marked done by itself (everything in it was done) while the page was open
            const gone = asked && !st.D.batchId && st.view === 'active' && was && was.batches.find((b) => b.id === asked && b.status === 'open');
            if (gone && st.D.views.archived > was.views.archived) { toastr.success(gone.name + ' is finished: everything in it was done, so it moved to Archived.'); }
            st.view = st.D.view;
            st.batchId = st.D.batchId || 0;
            st.page = st.D.pager.page;
            // a finished analysis: its batch, not the one on screen before
            if (poll && was && was.plan && was.plan.busy && st.D.plan && !st.D.plan.busy && st.D.plan.status === 'done') {
                const L = st.D.last, made = L && L.batch ? L.batchId : null;
                toastr.success(L && L.items ? 'The plan of ' + company().name + ' is ready.' : 'The analysis of ' + company().name + ' is finished: nothing new to do.');
                st.more.found = true;
                if (made && made !== st.batchId) { other(made); return load(); }
            }
            const now = JSON.stringify([st.D.items, st.D.batches, st.D.issues, st.D.last, st.D.pager, st.D.views, st.view, st.filter, st.show]);
            drawCompanies(); drawProgress(); drawChanges(poll);
            // a poll that brought nothing new, or somebody writing in a card or in a menu: leave the list alone (until they are done)
            st.stale = !!poll && now !== st.seen && writing();
            if (!poll || (now !== st.seen && !st.stale)) {
                st.seen = now;
                redraw();
            }
            if (st.itemId) { goTo(st.itemId); st.itemId = null; }
            if (st.article) { SeoArticle.read(st.article); st.article = null; }   // a link to one article
            address();
        }).finally(() => { if (mine === st.req) { again(); } });
    }
    const redraw = () => {
        const q = document.activeElement && document.activeElement.id === 'apQ' ? document.activeElement.selectionStart : null;   // searching goes on over it
        st.stale = false;
        drawFound(); drawBatches(); drawItems();
        const field = q === null ? null : document.getElementById('apQ');
        if (field) { field.focus({ preventScroll: true }); field.setSelectionRange(q, q); }
    };
    const writing = () => $('#apBatches .dropdown-menu.show').length > 0 || (!!document.activeElement && $(document.activeElement).closest('#apItems, #apHead').length > 0 && /TEXTAREA|SELECT/.test(document.activeElement.tagName));
    $('#apBatches').on('focusout hidden.bs.dropdown', () => { if (st.stale) { setTimeout(() => { if (st.stale && !writing()) { redraw(); } }, 250); } });
    /* ?batch= the open one, else ?page= */
    function address() {
        const u = new URL(window.location.href);
        u.searchParams.set('business', st.business);
        if (st.batchId) { u.searchParams.set('batch', st.batchId); } else { u.searchParams.delete('batch'); }
        if (!st.batchId && st.page > 1) { u.searchParams.set('page', st.page); } else { u.searchParams.delete('page'); }
        if (st.siteId) { u.searchParams.set('siteId', st.siteId); } else { u.searchParams.delete('siteId'); }
        if (st.show !== 'all') { u.searchParams.set('show', st.show); } else { u.searchParams.delete('show'); }
        if (st.view === 'archived') { u.searchParams.set('view', 'archived'); } else { u.searchParams.delete('view'); }
        u.searchParams.delete('item'); u.searchParams.delete('article');
        window.history.replaceState(null, '', u.toString());
    }
    /* While something is being analyzed or looked at, the page follows it. */
    function again() {
        clearTimeout(st.timer);
        const D = st.D;
        const busy = D && ((D.plan && D.plan.busy) || D.items.some((i) => (i.status === 'done' && i.check.next === 'soon') || (i.acct && ['asked', 'working'].includes(i.acct.state))));
        // the desktop app is at work, was a moment ago, or can begin any moment (a batch is switched on): what it finishes is marked done here by itself
        const may = D && APP && APP.paired && D.batches.some((b) => b.ready && b.status !== 'done');
        if (!D || !(busy || D.fixing || st.watch || may)) { return; }
        st.watch = D.fixing ? 3 : Math.max(0, (st.watch || 0) - 1);
        st.timer = setTimeout(() => { if (document.hidden) { again(); } else { load(true); } }, busy && ++st.polls <= 40 ? 5000 : (D.fixing || st.watch ? 10000 : 20000));
    }
    const act = (url, data, $b) => {
        if ($b) { $b.prop('disabled', true); }
        return Seo.post(url, data).then((res) => { toastr.success(res.message); return load(); }, (e) => { if ($b) { $b.prop('disabled', false); } throw e; });
    };

    // ------------------------------------------------------------------ the buttons
    $('#apCompanies').on('click', '.ap-company', function () {
        const k = String($(this).data('key'));
        if (k === st.business) { return; }
        Object.assign(st, { business: k, batchId: null, page: 1, view: 'active', filter: 'all', q: '', siteId: null, open: {}, more: {}, shut: {}, groupsFor: null, changes: false });
        drawCompanies();
        $('#apFound, #apProgress').html('');
        $('#apChangesCard').prop('hidden', true);
        $('#apBatches').html('<div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the plan…</div>');
        load();
    });
    $('#apStart').on('click', function () {
        const $b = $(this);
        const go = () => { $b.prop('disabled', true); Seo.post(R.start, { business: st.business }).then((res) => { toastr.success(res.message); st.batchId = null; load(); }, () => $b.prop('disabled', false)); };
        const what = st.D ? whatHappens() : '';
        if (!what) { go(); return; }
        Seo.confirm({ title: 'Analyze ' + company().name + ' again?', okText: 'Analyze', text: what + ' What you skipped is not brought back.' }).then((y) => { if (y) { go(); } });
    });
    $('#apProgress').on('click', '#apFinish', function () { act(R.finish, { id: st.D.plan.id }, $(this)); });
    $('#apFound').on('click', '#apFoundToggle', function () { st.more.found = $(this).attr('aria-expanded') !== 'true'; drawFound(); });
    const panelOf = (el) => { const id = Number($(el).closest('.ap-panel').data('id')); return st.D.batches.find((b) => b.id === id); };
    // a given batch opens where it is (Batches or Archived); 0 / null keep the view
    const other = (id) => Object.assign(st, { batchId: id, filter: 'all', q: '', open: {}, shut: {} }, id ? { view: '' } : {});
    $('#apBatches').on('click', '.ap-panel-toggle', function () {
        const id = panelOf(this).id, opening = id !== st.batchId;
        other(opening ? id : 0);
        st.page = st.D.pager.page;
        st.D.items = []; st.D.issues = {};
        st.req++;   // an answer on its way is about the batch that was open before
        const show = () => {
            const head = document.querySelector('.ap-panel[data-id="' + id + '"] .ap-panel-head');
            if (!head) { return; }
            head.querySelector('.ap-panel-toggle').focus({ preventScroll: true });
            head.scrollIntoView({ block: 'nearest' });
        };
        drawBatches();
        if (!opening) { address(); again(); show(); return; }
        $('#apItems').html('<div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the batch…</div>');
        show();
        load().then(show, () => $('#apItems').html('<div class="seo-empty"><i class="bx bx-error-circle"></i><p>The batch could not be read. Close it and open it again.</p></div>'));
    })
        .on('click', '[data-page]', function () {
            other(0);
            st.page = Number($(this).data('page'));
            load().then(() => { const h = document.querySelector('.ap-list-head'); if (h) { h.focus({ preventScroll: true }); h.scrollIntoView({ block: 'nearest' }); } }, () => {});
        })
        .on('click', '[data-view]', function () {
            const v = String($(this).data('view'));
            if (v === st.view) { return; }
            Object.assign(st, { view: v, batchId: v === 'archived' ? 0 : null, page: 1, filter: 'all', q: '', open: {}, shut: {} });
            $('#apBatches').html(views() + '<div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the batches…</div>');
            $('#apBatches .ap-view[data-view="' + v + '"]').trigger('focus');
            load();
        })
        .on('click', '[data-zip]', function () { Seo.download(R.zip, { batchId: panelOf(this).id }, 'ZIP file'); })
        .on('change', '[data-ready]', function () {
            const b = panelOf(this), el = this, on = el.checked;
            const go = () => {
                el.disabled = true;
                Seo.post(R.batch, { id: b.id, act: 'ready', on: on ? 1 : 0 }).then((res) => { toastr.success(res.message); return load(); }, () => { el.checked = !on; }).finally(() => { el.disabled = false; });
            };
            if (!on) { go(); return; }
            el.checked = false;   // until the answer
            Seo.confirm({ title: 'Let the desktop app fix ' + b.name + '?', okText: 'Ready to be fixed',
                html: (APP && APP.whenReady ? 'Within about 10 minutes' : 'On its next run') + ' the desktop app on your computer changes the websites for the ' + s(b.todo, 'thing') + ' still to do in it: new titles and descriptions where DS AXIS keeps the page, the rest in each website\'s code, which it pushes to its git host. ' +
                    'Each one it fixes is marked done, and DS AXIS checks it on the live website.<span class="d-block mt-2">It follows your notes for the AI. What only you can do (a setup, a link from another website) stays to do.</span>' })
                .then((y) => { if (y) { el.checked = true; go(); } });
        })
        .on('click', '[data-csv]', function () { Seo.download(R.csv, { batchId: panelOf(this).id, only: this.getAttribute('data-csv') }); })
        .on('click', '#apCsvPick', function () {
            const list = Object.values(companies || {});
            $('#apCsvCompany').html(list.map((c) => '<option value="' + esc(c.key) + '"' + (c.key === st.business ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') +
                (list.length > 1 ? '<option value="all">Every company</option>' : ''));
            bootstrap.Modal.getOrCreateInstance(document.getElementById('apCsvModal')).show();
        })
        .on('click', '#apCsvAll', function () { Seo.download(R.csv, { business: st.business }); })
        .on('click', '#apCsvProblems', function () { Seo.download(R.problems, { business: st.business }); })
        .on('input', '#apQ', function () { st.q = this.value; st.shut = {}; drawItems(); })
        .on('change', '#apSite', function () { st.siteId = Number(this.value) || null; st.shut = {}; drawItems(); address(); })
        .on('click', '#apShowAll', function () { Object.assign(st, { filter: 'all', show: 'all', q: '', siteId: null }); drawHead(); drawItems(); address(); })
        .on('click', '[data-batch="reopen"]', function () {
            const b = panelOf(this);
            Seo.confirm({ title: 'Open ' + b.name + ' again?', text: 'What was recorded after it is removed, and starts over when you mark it done again.', okText: 'Open again' })
                .then((y) => { if (y) { if (b.id !== st.batchId) { other(b.id); } act(R.batch, { id: b.id, act: 'reopen' }); } });
        })
        .on('click', '[data-batch="delete"]', function () {
            const b = panelOf(this);
            Seo.confirm({ title: 'Delete ' + b.name + '?', okText: 'Delete', danger: true, text: 'Its ' + s(b.total, 'thing') + (b.status === 'done' ? ' and its results in Reports' : '') + ' go away. The next analysis brings back what still has to be done.' })
                .then((y) => { if (y) { if (b.id === st.batchId) { other(0); } act(R.batch, { id: b.id, act: 'delete' }); } });
        })
        .on('click', '[data-filter]', function () {
            const f = String($(this).data('filter'));
            st.filter = st.filter === f ? 'all' : f;
            if ((st.filter === 'high' && st.show === 'done') || (st.filter === 'bad' && st.show === 'todo') || st.filter === 'skipped') { st.show = 'all'; }
            st.shut = {}; drawHead(); drawItems(); address();
        })
        .on('click', '[data-show]', function () {
            st.show = String($(this).data('show'));
            if ((st.filter === 'high' && st.show === 'done') || (st.filter === 'bad' && st.show === 'todo') || (st.filter === 'skipped' && st.show !== 'all')) { st.filter = 'all'; }
            st.shut = {}; drawHead(); drawItems(); address();
        })
        .on('click', '#apCheckAll', function () { act(R.check, { batchId: st.batchId }, $(this)); })
        .on('click', '#apBatchDone', function () {
            const b = batch(), $b = $(this);
            const bad = b.notSeen + b.waiting;
            Seo.confirm({ title: 'Mark ' + b.name + ' done?', okText: 'Mark it done',
                html: s(b.done, 'thing') + ' done' + (b.todo ? ', <strong>' + b.todo + ' not done</strong>. ' + (b.todo === 1 ? 'It stays' : 'They stay') + ' in this batch as not done, and the next analysis plans ' + (b.todo === 1 ? 'it' : 'them') + ' again' : '') + '.' +
                    (bad ? '<span class="d-block mt-2">' + s(bad, 'done thing') + ' ' + (bad === 1 ? 'is' : 'are') + ' not seen on the website yet. DS AXIS keeps looking.</span>' : '') +
                    '<span class="d-block mt-2">It moves to Archived. From now on Reports &gt; Batches records how clicks, visits, positions and goals changed after it: after 1, 2, 4, 8 and 12 weeks.</span>' })
                .then((y) => {
                    if (!y) { return; }
                    $b.prop('disabled', true);
                    Seo.post(R.batch, { id: b.id, act: 'done' }).then((res) => { toastr.success(res.message); Object.assign(st, { batchId: null, view: 'active' }); return load(); }, () => $b.prop('disabled', false));
                });
        });

    // #apHead and #apItems are in the open batch and drawn again with it, so #apBatches listens
    $('#apBatches').on('click', '.ap-group-head', function () {
        const k = String($(this).closest('.ap-group').data('group')), open = $(this).attr('aria-expanded') === 'true';
        if (narrowed()) { st.shut[k] = open; } else { st.groups[k] = !open; }
        drawItems();
        $('.ap-group[data-group="' + k + '"] .ap-group-head').trigger('focus');
    });

    SeoArticle.onChange(() => load());   // published, taken down, written again: the list follows
    const doneModal = new bootstrap.Modal(document.getElementById('apDoneModal'));
    let doing = null;
    $('#apBatches').on('click', '#apItems [data-act]', function () {
        const i = find(this), a = String($(this).data('act')), $b = $(this);
        if (!i) { return; }
        if (a === 'brief') { Seo.copy(i.brief); return; }
        if (a.indexOf('art-') === 0) {
            if (!i.growth) { return; }
            if (a === 'art-read') { SeoArticle.read(i.growth.id); return; }
            if (a === 'art-again') { SeoArticle.again(i.growth.id); return; }
            SeoArticle.act(a.slice(4), i.growth.id, this, i.growth.format);
            return;
        }
        if (a === 'note') { askNote(i); return; }
        if (a === 'check') { act(R.check, { id: i.id }, $b); return; }
        if (a === 'reopen') { act(R.item, { id: i.id, act: 'reopen' }, $b); return; }
        if (a === 'edit') { askOwn(i.batchId, i); return; }
        if (a === 'remove') {
            Seo.confirm({ title: 'Remove this?', text: '"' + i.title + '" goes away for good. An analysis does not bring it back.', okText: 'Remove', danger: true }).then((y) => {
                if (y) { act(R.item, { id: i.id, act: 'remove' }, $b).catch(() => {}); }
            });
            return;
        }
        if (a === 'agent-retry') { act(R.item, { id: i.id, act: 'agent-retry' }, $b); return; }
        if (a === 'acct-do') { act(R.item, { id: i.id, act: 'acct-do' }, $b).catch(() => {}); return; }
        if (a === 'skip') {
            Seo.confirm({ title: 'Skip this one?', html: '<strong>' + esc(i.title) + '</strong><span class="d-block mt-2">' + (i.growth ? 'It is not written or published, and its keyword is not suggested again.' : 'Later plans leave it out.') + ' You can put it back with "To do again".</span>', okText: 'Skip' }).then((y) => { if (y) { act(R.item, { id: i.id, act: 'skip' }, $b); } });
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
    $('#apCsvForm').on('submit', function (e) {
        e.preventDefault();
        Seo.download(R.csv, { business: $('#apCsvCompany').val(), only: $('input[name="apCsvOnly"]:checked').val(), batches: $('input[name="apCsvBatches"]:checked').val() });
        bootstrap.Modal.getOrCreateInstance(document.getElementById('apCsvModal')).hide();
    });
    $('#apDoneForm').on('submit', function (e) {
        e.preventDefault();
        const url = $('#apDoneUrl').val().trim();
        if (doing.asks === 'page' && !url) { $('#apDoneUrl').addClass('is-invalid').trigger('focus'); toastr.warning('Give the address of the new page.'); return; }
        const $b = $('#apDoneOk').prop('disabled', true);
        act(R.item, { id: doing.id, act: 'done', url: url, note: $('#apDoneNote').val() }).then(() => doneModal.hide(), () => {}).finally(() => $b.prop('disabled', false));
    });
    // ------------------------------------------------------------------ the admin's own things
    const ownModal = OWN ? new bootstrap.Modal(document.getElementById('apOwnModal')) : null;
    let owning = null;   // the thing being edited, or null for a new one
    let ownMore = false;   // "Add and write another": the list is drawn when the window closes
    const ownBatch = () => Number($('#apOwnBatch').val());
    function ownBatches(id) {
        $('#apOwnBatch').html('<option value="0">A new batch</option>' + st.D.openBatches.map((b) => '<option value="' + b.id + '">' + esc(b.name) + '</option>').join('')).val(String(id || 0));
        if ($('#apOwnBatch').val() === null) { $('#apOwnBatch').val('0'); }
        ownNew();
    }
    function ownNew() {
        const fresh = !owning && !ownBatch();
        $('#apOwnNew').prop('hidden', !fresh);
        $('#apOwnTitle').text(owning ? 'Edit your thing to do' : (fresh ? 'New batch' : 'Add a thing to do'));
        $('#apOwnOk').html('<i class="bx ' + (owning ? 'bx-save' : 'bx-plus') + ' me-1" aria-hidden="true"></i>' + (owning ? 'Save' : (fresh ? 'Make the batch' : 'Add')));
    }
    function askOwn(batchId, i) {
        owning = i || null; ownMore = false;
        const sites = company().sites;
        $('#apOwnForm .is-invalid').removeClass('is-invalid');
        $('#apOwnSite').html(sites.map((x) => '<option value="' + x.id + '">' + esc(x.name) + ' (' + esc(x.host) + ')</option>').join('')).val(String(i ? i.siteId : (st.siteId || sites[0].id)));
        $('#apOwnSiteRow').prop('hidden', sites.length < 2);
        $('#apOwnBatchRow').prop('hidden', !!i);
        $('#apOwnGroup').html(OWN.groups.map((k) => { const g = GROUPS.find((x) => x.key === k); return '<option value="' + k + '">' + esc(g.name) + '</option>'; }).join('')).val(i ? i.group : 'pages');
        $('#apOwnWhat').val(i ? i.title : ''); $('#apOwnDetails').val(i && i.what !== i.title ? i.what : ''); $('#apOwnUrl').val(i && i.url ? i.url : ''); $('#apOwnKeyword').val(i && i.keyword ? i.keyword : '');
        $('#apOwnImpact').val(i ? i.impact : 'medium'); $('#apOwnLabel').val(''); $('#apOwnReady').prop('checked', OWN.ready);
        $('#apOwnAgain').prop('hidden', !!i);
        ownBatches(batchId);
        ownModal.show();
    }
    $('#apBatches').on('click', '[data-own]', function () { askOwn($(this).data('own') === 'batch' ? 0 : st.batchId); });
    $('#apOwnBatch').on('change', ownNew);
    $('#apOwnModal').on('shown.bs.modal', () => $(owning || ownBatch() ? '#apOwnWhat' : '#apOwnLabel').trigger('focus'));
    $('#apOwnModal').on('hidden.bs.modal', () => { if (ownMore) { ownMore = false; load(); } });
    const OWN_FIELD = { title: '#apOwnWhat', what: '#apOwnDetails', url: '#apOwnUrl', keyword: '#apOwnKeyword', label: '#apOwnLabel', siteId: '#apOwnSite' };
    function saveOwn(another) {
        $('#apOwnForm .is-invalid').removeClass('is-invalid');
        const title = $('#apOwnWhat').val().trim();
        if (!title) { $('#apOwnWhat').addClass('is-invalid').trigger('focus'); toastr.warning('Write what has to be done.'); return; }
        const $b = $('#apOwnForm .modal-footer button').prop('disabled', true);
        const data = { title: title, what: $('#apOwnDetails').val().trim(), siteId: $('#apOwnSite').val(), url: $('#apOwnUrl').val().trim(), keyword: $('#apOwnKeyword').val().trim(), group: $('#apOwnGroup').val(), impact: $('#apOwnImpact').val() };
        if (owning) { data.id = owning.id; } else { data.batchId = ownBatch(); if (!data.batchId) { data.label = $('#apOwnLabel').val().trim(); data.ready = $('#apOwnReady').is(':checked') ? 1 : 0; } }
        Seo.post(R.own, data).then((res) => {
            toastr.success(res.message);
            if (st.batchId !== res.data.batchId) { other(res.data.batchId); }
            if (!another) { ownMore = false; st.itemId = res.data.itemId; ownModal.hide(); return load(); }
            // the next one goes into the same batch
            ownMore = true;
            if (!st.D.openBatches.some((x) => x.id === res.data.batchId)) { st.D.openBatches.unshift({ id: res.data.batchId, name: res.data.batch, started: false }); }
            ownBatches(res.data.batchId);
            $('#apOwnWhat, #apOwnDetails, #apOwnUrl, #apOwnKeyword').val('');
            $('#apOwnImpact').val('medium');
            $('#apOwnWhat').trigger('focus');
        }, (e) => { const f = OWN_FIELD[(e && e.data && e.data.field) || '']; if (f) { $(f).addClass('is-invalid').trigger('focus'); } }).finally(() => $b.prop('disabled', false));
    }
    $('#apOwnForm').on('submit', (e) => { e.preventDefault(); saveOwn(false); });
    $('#apOwnAgain').on('click', () => saveOwn(true));
    // ------------------------------------------------------------------ a note for the AI
    const noteModal = new bootstrap.Modal(document.getElementById('apNoteModal'));
    let noting = null;
    /* The problems of a thing the AI can write something for: a new title or description, or else how to fix it. */
    const writable = (i) => {
        const open = i.status === 'todo' ? i.issueIds.map((id) => st.D.issues[id]).filter((x) => x && ['open', 'manual'].includes(x.status)) : [];
        const texts = open.filter((x) => x.fixField);
        return texts.length ? texts : open;
    };
    function askNote(i) {
        const n = AI_READY && !st.ai[i.id] ? writable(i).length : 0;
        noting = i;
        $('#apNoteWhat').text(i.title);
        $('#apNote').val(i.aiNote || '');
        $('#apNoteRemove').prop('hidden', !i.aiNote);
        $('#apNoteWrite').prop('hidden', !n).find('span').text('Save and write with AI' + (n > 1 ? ' (' + n + ')' : ''));
        noteModal.show();
    }
    document.getElementById('apNoteModal').addEventListener('shown.bs.modal', () => { const t = document.getElementById('apNote'); t.focus(); t.setSelectionRange(t.value.length, t.value.length); });
    function saveNote(text, then) {
        const i = noting, $b = $('#apNoteForm .modal-footer button').prop('disabled', true);
        act(R.item, { id: i.id, act: 'note', aiNote: text }).then(() => { noteModal.hide(); if (then) { then(i); } }, () => {}).finally(() => $b.prop('disabled', false));
    }
    const noteText = () => {
        const v = $('#apNote').val().trim();
        if (!v) { toastr.warning('Write the note first.'); $('#apNote').trigger('focus'); }
        return v;
    };
    $('#apNoteForm').on('submit', (e) => { e.preventDefault(); const v = noteText(); if (v) { saveNote(v); } });
    $('#apNoteWrite').on('click', () => { const v = noteText(); if (v) { saveNote(v, writeAgain); } });
    $('#apNoteRemove').on('click', () => saveNote(''));
    /* The AI writes the texts of a thing again, one after the other, with the note. Nothing goes on the page until Approve. */
    async function writeAgain(i) {
        const ids = writable(i).map((x) => x.id), card = () => $('.ap-item[data-id="' + i.id + '"]');
        const now = st.D.items.find((x) => x.id === i.id);
        if (!ids.length || st.ai[i.id]) { return; }
        st.open[i.id] = true;
        let done = 0, row = 0, error = '';   // row: failures one after the other
        for (const [n, id] of ids.entries()) {
            st.ai[i.id] = 'Writing ' + (ids.length > 1 ? (n + 1) + ' of ' + ids.length : 'it') + ' with your note…';
            if (!n && now) { card().replaceWith(itemCard(now, st.D.items.indexOf(now) + 1)); } else { card().find('.ap-writing').html(writingNow(i.id)); }
            try {
                const x = (await Seo.post(ISSUE.suggest, { id: id }, { quiet: true })).data;
                done++; row = 0;
                if (st.D.issues[id]) {   // still the batch on screen
                    st.D.issues[id] = Object.assign({}, st.D.issues[id], x);
                    card().find('.seo-issue[data-id="' + id + '"]').replaceWith(issueOf(st.D.issues[id]));
                }
            } catch (e) {
                error = e.message || 'The AI did not answer.';
                if (++row > 1) { break; }   // no key, no credit or no answer: the rest would say the same
            }
        }
        delete st.ai[i.id];
        card().find('.ap-writing').html('');
        if (error) { toastr.error((done ? done + ' of ' + ids.length + ' written. The rest: ' : '') + error); return; }
        toastr.success('Written with your note. Look at ' + (ids.length > 1 ? 'them' : 'it') + ' before you use ' + (ids.length > 1 ? 'them.' : 'it.'));
    }

    $('#apBatches').on('click', '#apItems [data-more]', function () {
        const i = find(this), k = String($(this).data('more'));
        if (!i) { return; }
        if (k === 'issues') { st.open[i.id] = !st.open[i.id]; } else { const key = (k === 'check' ? 'c' : 'w') + i.id; st.more[key] = !st.more[key]; }
        $('.ap-item[data-id="' + i.id + '"]').replaceWith(itemCard(i, st.D.items.indexOf(i) + 1));
        if (k === 'issues') { $('.ap-item[data-id="' + i.id + '"] [data-more="issues"]').first().trigger('focus'); }
    });
    // the problems' own buttons (Approve, Write with AI, Mark done...): the plan follows them
    const issueOf = (x) => Seo.issueCard(x, { only: st.D.items.some((i) => i.issueIds.length === 1 && i.issueIds[0] === x.id) });
    Seo.bindIssues($('#apBatches'), ISSUE, () => load(), (x) => {
        st.D.issues[x.id] = Object.assign({}, st.D.issues[x.id], x);
        return issueOf(st.D.issues[x.id]);
    });

    // ------------------------------------------------------------------ what DS AXIS changed on the pages
    function drawChanges(poll) {
        $('#apChangesCard').prop('hidden', !st.D.changes);
        $('#apChangesCount').text(st.D.changes || '');
        $('#apChangesToggle').text(st.changes ? 'Hide' : 'Show').attr('aria-expanded', String(st.changes));
        $('#apChanges').prop('hidden', !st.changes);
        if (st.changes && st.D.changes && !poll) { loadChanges(); }
    }
    function loadChanges() {
        return Seo.get(R.changes, { business: st.business }, { quiet: true }).then((res) => {
            $('#apChanges').html('<div class="table-responsive"><table class="table table-sm seo-table mb-0"><thead><tr><th>When</th><th>Page</th><th>Changed</th><th>Before</th><th>After</th><th></th></tr></thead><tbody>' +
                res.data.map((l) => '<tr><td class="small text-secondary text-nowrap">' + esc(l.at) + '<div>' + esc(l.by || '') + '</div></td>' +
                    '<td><div class="text-dark">' + esc(l.site || '') + '</div>' + (l.url ? '<a class="small seo-url" href="' + esc(l.url) + '" target="_blank" rel="noopener">' + esc(path(l.url)) + '</a>' : '<div class="small text-secondary">' + esc(l.where) + '</div>') + '</td>' +
                    '<td class="small text-dark text-nowrap">' + (l.field === 'title' ? 'Page title' : 'Meta description') + '</td>' +
                    '<td class="small text-secondary"><div class="ap-change-text">' + esc(l.before || '(empty)') + '</div></td><td class="small text-dark"><div class="ap-change-text">' + esc(l.after || '(empty)') + '</div></td>' +
                    '<td class="text-end">' + (l.undoneAt ? '<span class="badge bg-secondary">Undone ' + esc(l.undoneAt) + '</span>' : '<button type="button" class="btn btn-sm btn-light text-nowrap" data-undo="' + l.id + '"><i class="bx bx-undo me-1" aria-hidden="true"></i>Undo</button>') + '</td></tr>').join('') +
                '</tbody></table></div>' + (st.D.changes > res.data.length ? '<p class="small text-secondary mb-0 mt-2">The newest ' + res.data.length + ' of ' + num(st.D.changes) + '.</p>' : ''));
        }, () => { $('#apChanges').html('<p class="text-dark mb-0">The changes could not be read. Press Hide and Show to try again.</p>'); });
    }
    const pageModal = new bootstrap.Modal(document.getElementById('apPageModal'));
    $('#apBatches').on('click', '[data-page-see]', function () {
        const $b = $(this).prop('disabled', true);
        Seo.get(R.page, { id: $(this).data('page-see') }).then((res) => {
            const d = res.data;
            $('#apPageUrl').attr('href', d.url).text(d.url);
            $('#apPageWhen').text((d.isNew ? 'Made ' : 'Changed ') + d.at + (d.by ? ' by ' + d.by : '') + (d.undone ? ', undone since' : ''));
            $('#apPageDiff').html(d.changes.map((c) => '<div class="ap-diff"><strong class="text-dark">' + esc(c.what) + '</strong>' + (c.before ? '<p class="is-old"><span class="visually-hidden">Before: </span>' + esc(c.before) + '</p>' : '') + (c.after ? '<p class="is-new"><span class="visually-hidden">Now: </span>' + esc(c.after) + '</p>' : '') + '</div>').join('') ||
                '<p class="text-dark mb-0">Nothing a visitor reads is different.</p>');
            $('#apPageSources').prop('hidden', !d.sources.length).find('ul').html(d.sources.map((u) => '<li><a href="' + esc(u) + '" target="_blank" rel="noopener noreferrer">' + esc(u) + '</a></li>').join(''));
            pageModal.show();
        }, () => {}).finally(() => $b.prop('disabled', false));
    }).on('click', '[data-page-undo]', function () {
        const $b = $(this), id = $b.data('page-undo'), made = Number($b.data('new')) === 1;
        Seo.confirm({ title: made ? 'Take the new page down?' : 'Undo this change?', okText: made ? 'Take it down' : 'Undo', danger: true,
            text: made ? 'It becomes a draft in anee.io > Website pages. The thing to do is open again; the app does not do it again by itself.' : 'The page gets its old text back. The thing to do is open again; the app does not do it again by itself.' }).then((y) => {
            if (!y) { return; }
            $b.prop('disabled', true);
            Seo.post(R.page, { id }).then((res) => { toastr.success(res.message); return load(); }, () => {}).finally(() => $b.prop('disabled', false));
        });
    });
    // 2026-12-24: the website work DS AXIS gave the desktop app, a thing of its own in the batch
    $('#apBatches').on('click', '[data-goto-item]', function (e) {
        e.preventDefault();
        const el = document.querySelector('.ap-item[data-id="' + (+$(this).data('goto-item')) + '"]');
        if (!el) { toastr.info('It is in this batch\'s list (the "Show" choice may hide it).'); return; }
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        el.classList.add('ap-flash');
        setTimeout(() => el.classList.remove('ap-flash'), 1800);
    });
    $('#apBatches').on('click', '[data-acct-undo]', function () {
        const $b = $(this), id = $b.data('acct-undo'), what = $b.closest('li').children('span').first().text();
        Seo.confirm({ title: 'Undo this change?', html: '<strong>' + esc(what) + '</strong><span class="d-block mt-2">DS AXIS puts it back as it was. The thing to do is open again; DS AXIS does not do it again by itself.</span>', okText: 'Undo', danger: true }).then((y) => {
            if (!y) { return; }
            $b.prop('disabled', true);
            Seo.post(R.account, { id }).then((res) => { toastr.success(res.message); return load(); }, () => {}).finally(() => $b.prop('disabled', false));
        });
    });
    $('#apChangesToggle').on('click', function () {
        st.changes = !st.changes;
        if (st.changes && !$('#apChanges table').length) { $('#apChanges').html('<div class="ap-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the changes…</div>'); }
        drawChanges();
    });
    $('#apChanges').on('click', '[data-undo]', function () {
        const $b = $(this);
        Seo.confirm({ title: 'Undo this change?', text: 'The page gets its old text back, and it is to do again in the plan.', okText: 'Undo', danger: true }).then((y) => { if (y) { act(ISSUE.undo, { id: $b.data('undo') }, $b); } });
    });

    drawCompanies();
    load();
})();
</script>
@endif
@endsection
