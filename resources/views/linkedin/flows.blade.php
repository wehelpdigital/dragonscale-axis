@extends('layouts.master')

@section('title') LinkedIn Flows @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    #li .flow-nums { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .55rem; }
    #li .flow-nums span { background: var(--bs-tertiary-bg); border-radius: .5rem; padding: .2rem .6rem; font-size: .8rem; color: var(--bs-body-color); }
    #li .flow-nums span b { color: var(--bs-emphasis-color); }
    #li .flow-nums span.hot { background: var(--bs-danger-bg-subtle); color: var(--bs-danger-text-emphasis); }
    .li-modal .starter { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: .9rem 1rem; height: 100%; cursor: pointer; background: var(--bs-body-bg);
        transition: border-color .2s ease, box-shadow .2s ease; display: flex; gap: .8rem; text-align: left; width: 100%; }
    .li-modal .starter:hover, .li-modal .starter:focus-visible { border-color: var(--bs-primary); box-shadow: 0 0 0 .2rem rgb(var(--bs-primary-rgb) / .15); outline: 0; }
    .li-modal .starter i { font-size: 1.7rem; color: var(--bs-primary); flex: none; }
    .li-modal .starter h6 { margin: 0 0 .25rem; color: var(--bs-emphasis-color); }
    .li-modal .starter p { margin: 0; font-size: .84rem; color: var(--bs-secondary-color); }
    @media (prefers-reduced-motion: reduce) { .li-modal .starter { transition: none; } }
    /* Reports tab (public/axis-charts carries the tiles, meters, filters and table view) */
    #liReports.rep-loading #repKpis, #liReports.rep-loading #repSections { opacity: .5; pointer-events: none; transition: opacity .15s ease; }
    #liReports .rep-rate { font-size: 15px; font-weight: 500; color: var(--axc-ink2); margin-left: .4rem; }
    #liReports .rep-h { font-size: 15px; font-weight: 600; }
    #liReports .rep-chart { min-height: 120px; }
    #liReports .axc-kpis .skel { min-height: 96px; margin: 0; }
    @media (min-width: 1200px) { #liReports .axc-kpis.rep-k8 { grid-template-columns: repeat(4, minmax(0, 1fr)); } }   /* eight tiles: two even rows of four */
    @media (prefers-reduced-motion: reduce) { #liReports.rep-loading #repKpis, #liReports.rep-loading #repSections { transition: none; } }
</style>
<link href="{{ URL::asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Flows @endslot
    @endcomponent

    <div id="li">
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @include('linkedin._status', ['status' => $status])

        <div id="liSetup"></div>

        <ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist" id="liFlowTabs">
            <li class="nav-item" role="presentation">
                <button type="button" class="nav-link {{ $tab === 'reports' ? '' : 'active' }}" id="tabFlowsBtn" data-bs-toggle="tab" data-bs-target="#tabFlows"
                        role="tab" aria-controls="tabFlows" aria-selected="{{ $tab === 'reports' ? 'false' : 'true' }}"><i class="bx bx-git-branch me-1"></i>Flows</button>
            </li>
            <li class="nav-item" role="presentation">
                <button type="button" class="nav-link {{ $tab === 'reports' ? 'active' : '' }}" id="tabReportsBtn" data-bs-toggle="tab" data-bs-target="#tabReports"
                        role="tab" aria-controls="tabReports" aria-selected="{{ $tab === 'reports' ? 'true' : 'false' }}"><i class="bx bx-bar-chart-alt-2 me-1"></i>Reports</button>
            </li>
        </ul>

        <div class="tab-content">
        <div class="tab-pane {{ $tab === 'reports' ? '' : 'active' }}" id="tabFlows" role="tabpanel" aria-labelledby="tabFlowsBtn">
        <div class="card">
            <div class="card-body">
                <div class="bar">
                    <div>
                        <h4 class="card-title mb-1">Flows</h4>
                        <p class="text-secondary mb-0 small">
                            A flow is a path each person follows, one step at a time: find them with a LinkedIn search, view, follow, like, connect, wait,
                            message, and let the AI read their reply and pick what happens next. Each person is only ever in one flow. The comment flow
                            comments on people's posts at random times through the day and answers the replies under its comments.
                            Everything goes through your Chrome extension, within your daily limits.
                        </p>
                    </div>
                    <div class="push d-flex gap-2 flex-wrap">
                        @include('linkedin._check-accepted')
                        <a href="{{ route('linkedin-flows.review') }}" class="btn btn-light">
                            <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                        </a>
                        <button type="button" class="btn btn-primary" id="newFlow"><i class="bx bx-plus me-1"></i>New flow</button>
                    </div>
                </div>

                <div class="small text-secondary mb-2" id="liAcceptedNote"></div>

                <div id="flowList">
                    <div class="skel"></div><div class="skel"></div>
                </div>
            </div>
        </div>
        </div>

        <div class="tab-pane {{ $tab === 'reports' ? 'active' : '' }}" id="tabReports" role="tabpanel" aria-labelledby="tabReportsBtn">
            @include('linkedin._flow-reports')
        </div>
        </div>
    </div>

    {{-- Pick a ready-made flow --}}
    <div class="modal fade li-modal" id="starterModal" tabindex="-1" aria-labelledby="starterTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="starterTitle"><i class="bx bx-git-branch text-primary me-2"></i>New flow</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-3">Start from a ready-made flow and change any step, or start blank. A new flow is off until you switch it on.
                        @if ($hasPosts)<span class="text-secondary">You already have the comment flow; open it from the list to change it.</span>@endif</p>
                    <div class="row g-3">
                        @foreach ($starters as $key => $s)
                            <div class="col-md-6">
                                <button type="button" class="starter" data-starter="{{ $key }}" @if ($key === \App\Services\Linkedin\Flows\LinkedinFlowStarters::COMMENTS && $hasPosts) disabled aria-disabled="true" style="opacity:.55" @endif>
                                    <i class="bx {{ $s['icon'] }}"></i>
                                    <span>
                                        <h6>{{ $s['name'] }}</h6>
                                        <p>{{ $s['about'] }}</p>
                                    </span>
                                </button>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Delete a flow --}}
    <div class="modal fade li-modal" id="deleteModal" tabindex="-1" aria-labelledby="deleteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="deleteTitle"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-2">Delete <strong id="deleteName"></strong>?</p>
                    <p class="text-secondary small mb-0" id="deleteNote">The flow stops for everyone in it. Nothing already sent is taken back, and they do not go into another flow.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const U = {
        data: @json(route('linkedin-flows.data')),
        create: @json(route('linkedin-flows.create')),
        searchNow: @json(route('linkedin-flows.search-now')),
        toggle: @json(route('linkedin-flows.switch')),
        remove: @json(route('linkedin-flows.delete')),
        settings: @json(route('linkedin-settings.index'))
    };
    let flows = [];
    let toDelete = null;

    /* What the flows need, in plain words (the extension, its version, AI, the Messages switch). */
    function renderSetup(s, anyOn) {
        const notes = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (!s.extension) {
            notes.push(box('warning', 'bx-plug', '<strong>The Chrome extension is not connected.</strong> Flows act through it. Connect it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        } else if (!s.newSteps) {
            notes.push(box('info', 'bx-download', '<strong>View, Follow and Like steps need the extension ' + esc(s.needVersion) + '</strong> (yours: ' + esc(s.version || 'unknown') + '). '
                + 'Download it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>, copy it over the old folder and press reload on it in chrome://extensions. '
                + 'The other steps work with the one you have.'));
        }
        if (!s.messages) {
            notes.push(box('warning', 'bx-message-square-x', '<strong>Messages are switched off</strong> (Settings &gt; What runs). Flow messages and AI replies wait at their step until you switch Messages on. '
                + 'Connect requests, views, follows, likes and comments still go out.'));
        }
        if (!s.ai) {
            notes.push(box('info', 'bx-bot', '<strong>No AI is set up.</strong> Flows with AI steps (AI messages, AI decision, AI reply, AI comments) cannot be switched on until you add an AI provider in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        }
        if (anyOn && !s.comments) {
            notes.push(box('info', 'bx-comment-dots', '<strong>Comments is switched off.</strong> Steps that look at comments on your posts only see new comments while Comments is on (Settings &gt; What runs).'));
        }
        $('#liSetup').html(notes.join(''));
    }

    function renderReview(r) {
        const n = (r.approvals || 0) + (r.needsYou || 0) + (r.notices || 0) + (r.comments || 0);
        $('#reviewBadge').text(n).toggleClass('d-none', n === 0);
    }

    function render() {
        if (!flows.length) {
            $('#flowList').html(emptyBox('bx-git-branch', 'No flows yet.', 'Press "New flow" and start from a ready-made one.'));
            return;
        }
        $('#flowList').html(flows.map(function (f) {
            const posts = f.kind === 'posts';
            const nums = (posts ? [
                '<span><b>' + num(f.sent) + '</b> comments posted</span>',
                f.needsYou ? '<span class="hot"><b>' + num(f.needsYou) + '</b> waiting for you</span>' : '',
                f.inFlow ? '<span><b>' + num(f.inFlow) + '</b> ready to post</span>' : '',
                '<span>Comments on people\'s posts · uses AI</span>'
            ] : [
                '<span><b>' + num(f.inFlow) + '</b> in the flow</span>',
                f.needsYou ? '<span class="hot"><b>' + num(f.needsYou) + '</b> waiting for you</span>' : '',
                '<span><b>' + num(f.finished) + '</b> finished</span>',
                '<span><b>' + num(f.sent) + '</b> messages sent</span>',
                f.search ? '<span><i class="bx bx-search-alt"></i> ' + esc(f.search) + '</span>' : '',
                '<span>' + num(f.steps) + ' steps' + (f.usesAi ? ' · uses AI' : '') + '</span>'
            ]).join('');
            return '<div class="item" data-id="' + f.id + '">'
                + '<div class="d-flex flex-wrap align-items-start gap-3">'
                + '<div class="flex-grow-1" style="min-width: 14rem">'
                + '<h6><a href="' + esc(f.editUrl) + '" class="text-dark">' + esc(f.name) + '</a> '
                + (f.on ? badge('bg-success', 'On') : badge('bg-light text-dark', 'Off'))
                + (posts ? ' ' + badge('bg-info text-white', 'Comment flow') : (f.search ? ' ' + badge('bg-primary', 'LinkedIn search') : '')) + '</h6>'
                + '<div class="meta">Changed ' + esc(f.updated) + '</div>'
                + '<div class="flow-nums">' + nums + '</div>'
                + '</div>'
                + '<div class="actions align-items-center">'
                + '<div class="form-check form-switch mb-0 me-2"><input class="form-check-input flow-switch" type="checkbox" role="switch" id="sw' + f.id + '" data-id="' + f.id + '"' + (f.on ? ' checked' : '') + '>'
                + '<label class="form-check-label text-dark small" for="sw' + f.id + '">' + (f.on ? 'On' : 'Off') + '</label></div>'
                + (f.search && f.on ? '<button type="button" class="btn btn-sm btn-light flow-search" data-id="' + f.id + '" title="Read one page of this flow\'s LinkedIn search now"><i class="bx bx-search-alt me-1"></i>Search now</button>' : '')
                + '<a href="' + esc(f.editUrl) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit-alt me-1"></i>Open</a>'
                + '<button type="button" class="btn btn-sm btn-light flow-delete" data-id="' + f.id + '" title="Delete"><i class="bx bx-trash text-danger"></i></button>'
                + '</div></div></div>';
        }).join(''));
    }

    function load() {
        $.get(U.data).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            flows = res.data.flows;
            renderSetup(res.data.setup, res.data.anyOn);
            renderReview(res.data.review);
            render();
        }).fail(function (xhr) {
            $('#flowList').html('<p class="text-danger text-center py-4 mb-0">Could not load the flows.</p>');
            fail(xhr, 'Could not load the flows.');
        });
    }

    $('#newFlow').on('click', function () { $('#starterModal').modal('show'); });

    $('#starterModal').on('click', '.starter', function () {
        const $b = $(this);
        $('#starterModal .starter').prop('disabled', true);
        post(U.create, { starter: $b.data('starter') }).done(function (res) {
            if (res.success) {
                window.location.href = res.data.editUrl;
            } else {
                toastr.error(res.message);
                $('#starterModal .starter').prop('disabled', false);
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not make the flow.');
            $('#starterModal .starter').prop('disabled', false);
        });
    });

    $('#flowList').on('change', '.flow-switch', function () {
        const $sw = $(this).prop('disabled', true);
        const on = this.checked;
        post(U.toggle, { id: $sw.data('id'), on: on ? 1 : 0 }).done(function (res) {
            if (res.success) {
                toastr.success(res.message, '', { timeOut: 9000 });
            } else {
                toastr.error(res.message, '', { timeOut: 9000 });
            }
            load();
        }).fail(function (xhr) {
            fail(xhr, 'Could not switch the flow.');
            load();
        });
    });

    $('#flowList').on('click', '.flow-search', function () {
        const $b = $(this);
        busy($b, true, 'Asking');
        post(U.searchNow, { id: $b.data('id') }).done(function (res) {
            res.success ? toastr.success(res.message, '', { timeOut: 9000 }) : toastr.error(res.message, '', { timeOut: 9000 });
        }).fail(function (xhr) {
            fail(xhr, 'Could not ask for the search.');
        }).always(function () { busy($b, false); });
    });

    $(document).on('li:accepted', load);

    $('#flowList').on('click', '.flow-delete', function () {
        const id = $(this).data('id');
        toDelete = flows.find((f) => f.id === id) || null;
        if (!toDelete) { return; }
        $('#deleteName').text(toDelete.name);
        $('#deleteNote').text(toDelete.kind === 'posts'
            ? 'No more comments on people\'s posts and no more answers to the replies under them. Comments already posted stay on LinkedIn. You can make the comment flow again from "New flow".'
            : 'The flow stops for everyone in it. Nothing already sent is taken back, and they do not go into another flow.'
                + (toDelete.search ? ' People its search found who were not contacted yet are removed from Prospects.' : ''));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function () {
        if (!toDelete) { return; }
        const $btn = $(this);
        busy($btn, true, 'Deleting');
        post(U.remove, { id: toDelete.id }).done(function (res) {
            if (res.success) {
                $('#deleteModal').modal('hide');
                toastr.success(res.message);
                load();
            } else {
                toastr.error(res.message);
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not delete the flow.');
        }).always(function () {
            busy($btn, false);
            toDelete = null;
        });
    });

@include('linkedin._check-accepted-script')

@include('linkedin._flow-reports-script')

    load();
});
</script>
@endsection
