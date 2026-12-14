@extends('layouts.master')

@section('title') LinkedIn Flows - Review @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    #li .rv-choice { display: flex; gap: .6rem; padding: .5rem 0; border-bottom: 1px solid var(--bs-border-color-translucent); }
    #li .rv-choice:last-child { border-bottom: 0; }
    #li .rv-choice i { font-size: 1.15rem; color: var(--bs-primary); margin-top: .1rem; }
    #li .rv-label { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--bs-secondary-color); margin: .6rem 0 .25rem; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Flows: Review @endslot
    @endcomponent

    <div id="li">
        <div id="rvMessagesOff"></div>

        <div class="bar">
            <p class="text-dark mb-0">What the flows wrote and are waiting for your OK (comments on people's posts too), people who need you, and the AI's path choices with its reasons.</p>
            <div class="push d-flex gap-2">
                <button type="button" class="btn btn-light" id="rvRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
                <a href="{{ route('linkedin-flows.index') }}" class="btn btn-light"><i class="bx bx-list-ul me-1"></i>All flows</a>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-3">Waiting for your OK <span class="badge bg-danger ms-1 d-none" id="nApprovals">0</span></h4>
                        <div id="rvApprovals"><div class="skel"></div><div class="skel"></div></div>
                    </div>
                </div>

                @if ($hasPosts)
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-1">Comments on people's posts</h4>
                        <p class="text-secondary small mb-3">From the comment flow: comments waiting for your OK, and the answers to replies under your comments.</p>
                        @include('linkedin._engage-list', ['checkNow' => false])
                    </div>
                </div>
                @endif

                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-3">People who need you <span class="badge bg-danger ms-1 d-none" id="nNeeds">0</span></h4>
                        <div id="rvNeeds"><div class="skel"></div></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <h4 class="card-title mb-0">For you <span class="badge bg-danger ms-1 d-none" id="nNotices">0</span></h4>
                            <button type="button" class="btn btn-sm btn-light d-none" id="rvSeenAll"><i class="bx bx-check-double me-1"></i>Mark all seen</button>
                        </div>
                        <div id="rvNotices"><div class="skel"></div></div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-2">The AI's choices <small>the newest 30</small></h4>
                        <div id="rvChoices"><div class="skel"></div></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Stop the flow for one person --}}
    <div class="modal fade li-modal" id="stopModal" tabindex="-1" aria-labelledby="stopTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="stopTitle"><i class="bx bx-stop-circle text-danger me-2"></i>Stop the flow for them?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-0">Nothing more is sent to them by this flow, and they do not go into another flow.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmStop">Stop</button>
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
        data: @json(route('linkedin-flows.review-data')),
        action: @json(route('linkedin-flows.action')),
        runAction: @json(route('linkedin-flows.run-action')),
        seen: @json(route('linkedin-flows.seen')),
        settings: @json(route('linkedin-settings.index'))
    };

    let stopNext = null;
    const count = (id, n) => $(id).text(n).toggleClass('d-none', !n);
    const person = (name, url) => url
        ? '<a href="' + esc(url) + '" target="_blank" rel="noopener" class="text-dark">' + esc(name) + '</a>'
        : esc(name);

    function renderApprovals(list) {
        count('#nApprovals', list.length);
        if (!list.length) {
            $('#rvApprovals').html(emptyBox('bx-check-circle', 'Nothing is waiting for your OK.', 'AI messages, replies and comments set to "Let me approve it first" show here.'));
            return;
        }
        $('#rvApprovals').html(list.map(function (a) {
            const context = [];
            if (a.choice) { context.push('<div class="rv-label">The AI\'s choice</div><div class="text-dark small">' + esc(a.choice) + '</div>'); }
            if (a.theirReply) { context.push('<div class="rv-label">Their reply</div><div class="quote">' + esc(a.theirReply) + '</div>'); }
            if (a.theirPost) { context.push('<div class="rv-label">Their post</div><div class="quote">' + esc(a.theirPost) + '</div>'); }
            if (a.theirComment) { context.push('<div class="rv-label">Their comment on your post</div><div class="quote">' + esc(a.theirComment) + '</div>'); }
            return '<div class="item" data-id="' + a.id + '">'
                + '<div class="d-flex flex-wrap justify-content-between gap-2">'
                + '<div><h6>' + person(a.name, a.url) + ' ' + badge('bg-primary', a.kindLabel) + '</h6>'
                + '<div class="meta">' + esc(a.headline || '') + '</div>'
                + '<div class="meta"><a href="' + esc(a.flowUrl) + '">' + esc(a.flow) + '</a> · ' + esc(a.step) + ' · ' + esc(a.at || '') + '</div></div>'
                + '</div>'
                + context.join('')
                + '<div class="rv-label">What goes out</div>'
                + '<textarea class="form-control rv-text" rows="5" maxlength="' + a.max + '" aria-label="What goes out">' + esc(a.text) + '</textarea>'
                + '<div class="d-flex justify-content-between align-items-center mt-2 flex-wrap gap-2">'
                + '<small class="text-secondary rv-count"></small>'
                + '<div class="actions">'
                + '<button type="button" class="btn btn-sm btn-light rv-do" data-do="save"><i class="bx bx-save me-1"></i>Save for later</button>'
                + '<button type="button" class="btn btn-sm btn-outline-secondary rv-do" data-do="skip"><i class="bx bx-skip-next me-1"></i>Skip (send nothing)</button>'
                + '<button type="button" class="btn btn-sm btn-success rv-do" data-do="approve"><i class="bx bx-send me-1"></i>OK, send it</button>'
                + '</div></div></div>';
        }).join(''));
        $('#rvApprovals .item').each(function () {
            const $t = $(this).find('.rv-text');
            const max = parseInt($t.attr('maxlength'), 10);
            const $c = $(this).find('.rv-count');
            const update = () => $c.text(num(($t.val() || '').length) + ' / ' + num(max) + ' characters');
            $t.on('input', update); update();
        });
    }

    function renderNeeds(list) {
        count('#nNeeds', list.length);
        if (!list.length) {
            $('#rvNeeds').html(emptyBox('bx-happy', 'Nobody needs you right now.'));
            return;
        }
        $('#rvNeeds').html(list.map(function (r) {
            return '<div class="item" data-run="' + r.runId + '">'
                + '<h6>' + person(r.name, r.url) + '</h6>'
                + '<div class="meta"><a href="' + esc(r.flowUrl) + '">' + esc(r.flow) + '</a> · ' + esc(r.step) + '</div>'
                + '<div class="reply mt-2">' + esc(r.note || 'Waiting for you.') + '</div>'
                + '<div class="actions mt-2">'
                + '<button type="button" class="btn btn-sm btn-primary run-do" data-do="retry"><i class="bx bx-revision me-1"></i>Retry</button>'
                + '<button type="button" class="btn btn-sm btn-light run-do" data-do="skip"><i class="bx bx-skip-next me-1"></i>Skip this step</button>'
                + '<button type="button" class="btn btn-sm btn-outline-danger run-do" data-do="stop"><i class="bx bx-stop-circle me-1"></i>Stop the flow for them</button>'
                + '</div></div>';
        }).join(''));
    }

    function renderNotices(list) {
        count('#nNotices', list.length);
        $('#rvSeenAll').toggleClass('d-none', !list.length);
        if (!list.length) {
            $('#rvNotices').html('<p class="text-secondary small mb-0">Nothing new.</p>');
            return;
        }
        $('#rvNotices').html(list.map(function (n) {
            return '<div class="rv-choice"><i class="bx bx-bell"></i><div class="flex-grow-1">'
                + '<div class="text-dark small">' + esc(n.summary) + '</div>'
                + '<div class="li-sub">' + esc(n.name ? n.name + ' · ' : '') + esc(n.flow) + ' · ' + esc(n.at || '') + '</div></div>'
                + '<button type="button" class="btn btn-sm btn-light rv-seen" data-id="' + n.id + '" title="Mark as seen" aria-label="Mark as seen"><i class="bx bx-check"></i></button></div>';
        }).join(''));
    }

    function renderChoices(list) {
        if (!list.length) {
            $('#rvChoices').html('<p class="text-secondary small mb-0">No AI decisions yet.</p>');
            return;
        }
        $('#rvChoices').html(list.map(function (c) {
            return '<div class="rv-choice"><i class="bx bx-git-branch"></i><div>'
                + '<div class="text-dark small"><b>' + esc(c.name) + '</b> ' + esc(c.summary) + '</div>'
                + '<div class="li-sub">' + esc(c.flow) + ' · ' + esc(c.at || '') + '</div></div></div>';
        }).join(''));
    }

    function load() {
        $.get(U.data).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const d = res.data;
            $('#rvMessagesOff').html(d.messagesOff
                ? '<div class="alert alert-warning d-flex align-items-start gap-2" role="alert"><i class="bx bx-message-square-x fs-4"></i><div class="text-dark">'
                  + '<strong>Messages are switched off</strong> (<a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a> &gt; What runs). Messages and AI replies you OK here wait until you switch Messages on.</div></div>'
                : '');
            renderApprovals(d.approvals);
            renderNeeds(d.needsYou);
            renderNotices(d.notices);
            renderChoices(d.choices);
        }).fail(function (xhr) {
            fail(xhr, 'Could not load the review list.');
        });
    }

    $('#rvApprovals').on('click', '.rv-do', function () {
        const $btn = $(this);
        const $item = $btn.closest('.item');
        const what = $btn.data('do');
        busy($btn, true);
        post(U.action, { id: $item.data('id'), do: what, text: $item.find('.rv-text').val() }).done(function (res) {
            if (res.success) {
                toastr.success(res.message);
                if (what !== 'save') {
                    $item.fadeOut(250, function () { $(this).remove(); load(); });
                }
            } else {
                toastr.error(res.message);
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not do that.');
        }).always(function () {
            busy($btn, false);
        });
    });

    $('#rvNeeds').on('click', '.run-do', function () {
        const $btn = $(this);
        const what = $btn.data('do');
        const runId = $btn.closest('.item').data('run');
        const go = function () {
            busy($btn, true);
            post(U.runAction, { run: runId, do: what }).done(function (res) {
                if (res.success) { toastr.success(res.message); load(); } else { toastr.error(res.message); }
            }).fail(function (xhr) {
                fail(xhr, 'Could not do that.');
            }).always(function () {
                busy($btn, false);
            });
        };
        if (what === 'stop') {
            stopNext = go;
            $('#stopModal').modal('show');
        } else {
            go();
        }
    });

    $('#rvNotices').on('click', '.rv-seen', function () {
        const $row = $(this).closest('.rv-choice');
        post(U.seen, { id: $(this).data('id') }).done(function () {
            $row.fadeOut(200, function () { $(this).remove(); load(); });
        }).fail(function (xhr) { fail(xhr, 'Could not mark it.'); });
    });

    $('#rvSeenAll').on('click', function () {
        post(U.seen, {}).done(function (res) { toastr.success(res.message); load(); }).fail(function (xhr) { fail(xhr, 'Could not mark them.'); });
    });

    $('#confirmStop').on('click', function () {
        $('#stopModal').modal('hide');
        if (stopNext) { stopNext(); }
        stopNext = null;
    });

    $('#rvRefresh').on('click', load);

@if ($hasPosts)
@include('linkedin._engage-list-script', ['hasAi' => $hasAi, 'tabs' => [['review', 'Comments waiting for your OK'], ['replies', 'Replies to you']]])
@endif

    load();
});
</script>
@endsection
