@extends('layouts.master')

@section('title') LinkedIn Flows - Review @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    #li .rv-choice { display: flex; gap: .6rem; padding: .5rem 0; border-bottom: 1px solid var(--bs-border-color-translucent); }
    #li .rv-choice:last-child { border-bottom: 0; }
    #li .rv-choice i { font-size: 1.15rem; color: var(--bs-primary); margin-top: .1rem; }
    #li .rv-label { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rv-muted); margin: .6rem 0 .25rem; }
    /* Status strip, accent stripes by kind, entrances for what is new (never replayed on a refresh) */
    #li { --rv-muted: #5b626b; --rv-tile: #fff; --rv-ease: cubic-bezier(.2, .7, .3, 1);
        --rv-ok: #1a7a4c; --rv-ok-bg: #e3f4ec; --rv-msg: #556ee6; --rv-msg-bg: #eef1fc; --rv-need: #a15c00; --rv-need-bg: #fdf3e1; --rv-note: #1f6f9a; --rv-note-bg: #e5f3fa;
        --rv-shadow: 0 1px 2px rgb(30 40 80 / .05), 0 2px 8px rgb(30 40 80 / .05); --rv-shadow-hover: 0 6px 14px rgb(30 40 80 / .08), 0 12px 24px rgb(30 40 80 / .08); }
    [data-bs-theme="dark"] #li { --rv-muted: #b4bbd0; --rv-tile: #2a3042;
        --rv-ok: #6ee0ad; --rv-ok-bg: rgb(52 195 143 / .16); --rv-msg: #a9b6f6; --rv-msg-bg: rgb(125 143 240 / .16); --rv-need: #f3c77a; --rv-need-bg: rgb(241 180 76 / .14); --rv-note: #8fd3f5; --rv-note-bg: rgb(80 165 241 / .14);
        --rv-shadow: 0 1px 2px rgb(0 0 0 / .3), 0 2px 8px rgb(0 0 0 / .2); --rv-shadow-hover: 0 8px 18px rgb(0 0 0 / .35), 0 12px 24px rgb(0 0 0 / .25); }
    #li .rv-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
    #li .rv-sum { display: flex; align-items: center; gap: .8rem; padding: .85rem 1rem; border-radius: .85rem; background: var(--rv-tile); border: 1px solid var(--bs-border-color);
        box-shadow: var(--rv-shadow); color: var(--bs-body-color); text-decoration: none; min-width: 0; transition: translate .2s var(--rv-ease), box-shadow .2s ease, border-color .2s ease; }
    #li .rv-sum:hover { translate: 0 -2px; box-shadow: var(--rv-shadow-hover); }
    #li .rv-sum:focus-visible { outline: 0; border-color: var(--bs-primary); box-shadow: 0 0 0 .2rem rgba(var(--bs-primary-rgb), .25); }
    #li .rv-sum-icon { flex: none; width: 2.6rem; height: 2.6rem; border-radius: .75rem; display: grid; place-items: center; font-size: 1.35rem;
        background: var(--rv-tone-bg); color: var(--rv-tone); transition: background .3s ease, color .3s ease; }
    #li .rv-sum b { display: block; font-size: 1.35rem; line-height: 1.2; font-weight: 600; color: var(--bs-emphasis-color); font-variant-numeric: tabular-nums; }
    #li .rv-sum small { display: block; font-size: .8rem; color: var(--rv-muted); }
    #li .rv-sum[data-sum="approvals"] { --rv-tone: var(--rv-msg); --rv-tone-bg: var(--rv-msg-bg); }
    #li .rv-sum[data-sum="needs"] { --rv-tone: var(--rv-need); --rv-tone-bg: var(--rv-need-bg); }
    #li .rv-sum[data-sum="notices"] { --rv-tone: var(--rv-note); --rv-tone-bg: var(--rv-note-bg); }
    #li .rv-sum.is-clear { --rv-tone: var(--rv-ok); --rv-tone-bg: var(--rv-ok-bg); }
    #li .item.rv-item { position: relative; overflow: hidden; background: var(--rv-tile); box-shadow: var(--rv-shadow); padding-left: 1.35rem; transition: box-shadow .2s ease, border-color .2s ease; }
    #li .item.rv-item::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--rv-accent, var(--rv-msg)); }
    #li .item.rv-item:hover { box-shadow: var(--rv-shadow-hover); }
    #li .item.rv-item:focus-within { border-color: rgba(var(--bs-primary-rgb), .55); }
    #li .rv-item.is-comment { --rv-accent: var(--rv-note); }
    #li .rv-item.is-need { --rv-accent: var(--rv-need); }
    #li .item.rv-item .meta { color: var(--rv-muted); }
    #li .rv-head { display: flex; gap: .75rem; align-items: flex-start; }
    #li .rv-avatar { flex: none; width: 2.4rem; height: 2.4rem; border-radius: 50%; display: grid; place-items: center; font-weight: 600; font-size: .95rem;
        background: var(--rv-msg-bg); color: var(--rv-msg); }
    #li .rv-item.is-comment .rv-avatar { background: var(--rv-note-bg); color: var(--rv-note); }
    #li .rv-item.is-need .rv-avatar { background: var(--rv-need-bg); color: var(--rv-need); }
    #li .rv-head h6 { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
    #li .rv-ai { display: flex; gap: .55rem; align-items: flex-start; margin-top: .7rem; padding: .5rem .7rem; border-radius: .6rem; background: var(--rv-msg-bg); }
    #li .rv-ai i { color: var(--rv-msg); font-size: 1.05rem; margin-top: .05rem; }
    #li .rv-ai .rv-label { margin: 0 0 .1rem; }
    #li .rv-note-box { display: flex; gap: .55rem; align-items: flex-start; }
    #li .rv-note-box i { color: var(--rv-need); font-size: 1.1rem; margin-top: .05rem; }
    #li .rv-choice.rv-row { border-radius: .5rem; }
    #li .rv-row .li-sub { color: var(--rv-muted); }
    #li .rv-row .rv-seen { align-self: flex-start; }
    #li .rv-enter { animation: rvIn .34s var(--rv-ease) backwards; animation-delay: var(--rv-delay, 0ms); }
    #li .rv-out { animation: rvOut .22s ease-in forwards; pointer-events: none; }
    #li .rv-bump { animation: rvBump .4s var(--rv-ease); }
    @keyframes rvIn { from { opacity: 0; translate: 0 8px; } to { opacity: 1; translate: 0 0; } }
    @keyframes rvOut { to { opacity: 0; translate: 14px 0; } }
    @keyframes rvBump { 0% { transform: scale(1); } 40% { transform: scale(1.25); } 100% { transform: scale(1); } }
    @media (max-width: 767.98px) {
        #li .rv-summary { gap: .5rem; }
        #li .rv-sum { flex-direction: column; align-items: flex-start; gap: .35rem; padding: .6rem .7rem; }
        #li .rv-sum-icon { width: 2rem; height: 2rem; font-size: 1.05rem; border-radius: .55rem; }
        #li .rv-sum b { font-size: 1.15rem; }
        #li .rv-sum small { font-size: .72rem; line-height: 1.25; }
    }
    @media (prefers-reduced-motion: reduce) {
        #li .rv-sum, #li .rv-sum-icon, #li .item.rv-item { transition: none; }
        #li .rv-sum:hover { translate: none; }
        #li .rv-enter, #li .rv-out, #li .rv-bump { animation: none; }
    }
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

        <div class="rv-summary" id="rvSummary" aria-live="polite">
            <a href="#rvApprovalsCard" class="rv-sum" data-sum="approvals"><span class="rv-sum-icon"><i class="bx bx-message-square-check"></i></span>
                <span><b id="sumApprovals">0</b><small>waiting for your OK</small></span></a>
            <a href="#rvNeedsCard" class="rv-sum" data-sum="needs"><span class="rv-sum-icon"><i class="bx bx-user-voice"></i></span>
                <span><b id="sumNeeds">0</b><small>people who need you</small></span></a>
            <a href="#rvNoticesCard" class="rv-sum" data-sum="notices"><span class="rv-sum-icon"><i class="bx bx-bell"></i></span>
                <span><b id="sumNotices">0</b><small>new for you</small></span></a>
        </div>

        <div class="row">
            <div class="col-xl-8">
                <div class="card" id="rvApprovalsCard">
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

                <div class="card" id="rvNeedsCard">
                    <div class="card-body">
                        <h4 class="card-title mb-3">People who need you <span class="badge bg-danger ms-1 d-none" id="nNeeds">0</span></h4>
                        <div id="rvNeeds"><div class="skel"></div></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-4">
                <div class="card" id="rvNoticesCard">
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
    const calm = () => !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    const bump = ($el) => { if (calm() || !$el.length) { return; } $el.removeClass('rv-bump'); void $el[0].offsetWidth; $el.addClass('rv-bump'); };
    const count = (id, n) => {
        const $b = $(id);
        const was = $b.data('n');
        $b.text(n).toggleClass('d-none', !n).data('n', n);
        if (was !== undefined && was !== n && n) { bump($b); }
    };

    /* Entrances: the first load staggers in; later only what is new comes in. A refresh replays nothing. */
    const seen = {};
    const entering = (list, key, i) => {
        if (calm() || (seen[list] && seen[list][key])) { return { cls: '', style: '' }; }
        return { cls: ' rv-enter', style: ' style="--rv-delay: ' + (seen[list] ? 0 : Math.min(i, 6) * 50) + 'ms"' };
    };
    const remember = (list, keys) => { seen[list] = {}; keys.forEach((k) => { seen[list][k] = true; }); };
    const initial = (name) => esc(String(name || '?').trim().charAt(0).toUpperCase() || '?');

    /* Numbers in the status strip count from what was shown before. */
    const sumShown = {};
    function countTo(id, to) {
        const el = document.getElementById(id);
        const from = sumShown[id] === undefined ? 0 : sumShown[id];
        sumShown[id] = to;
        $(el).closest('.rv-sum').toggleClass('is-clear', !to);
        if (calm() || from === to || !window.requestAnimationFrame) { el.textContent = num(to); return; }
        const t0 = performance.now();
        const frame = (now) => {
            const t = Math.min(1, (now - t0) / 650);
            el.textContent = num(Math.round(from + (to - from) * (1 - Math.pow(1 - t, 3))));
            if (t < 1) { requestAnimationFrame(frame); }
        };
        requestAnimationFrame(frame);
    }

    /* A handled item slides out; the ones below glide up into its place. */
    function leave($el, done) {
        const el = $el[0];
        if (!el || calm()) { $el.remove(); if (done) { done(); } return; }
        el.classList.add('rv-out');
        setTimeout(function () {
            const parent = el.parentNode;
            const sibs = parent ? Array.prototype.filter.call(parent.children, (x) => x !== el) : [];
            const tops = sibs.map((x) => x.getBoundingClientRect().top);
            el.remove();
            sibs.forEach((x, i) => {
                const dy = tops[i] - x.getBoundingClientRect().top;
                if (Math.abs(dy) > .5) { x.style.transition = 'none'; x.style.transform = 'translateY(' + dy + 'px)'; }
            });
            if (parent) { void parent.offsetWidth; }
            sibs.forEach((x) => {
                if (x.style.transform) {
                    x.style.transition = 'transform .28s cubic-bezier(.2, .7, .3, 1)';
                    x.style.transform = '';
                    setTimeout(() => { x.style.transition = ''; }, 320);
                }
            });
            if (done) { done(); }
        }, 220);
    }
    const person = (name, url) => url
        ? '<a href="' + esc(url) + '" target="_blank" rel="noopener" class="text-dark">' + esc(name) + '</a>'
        : esc(name);

    function renderApprovals(list) {
        count('#nApprovals', list.length);
        countTo('sumApprovals', list.length);
        if (!list.length) {
            $('#rvApprovals').html(emptyBox('bx-check-circle', 'Nothing is waiting for your OK.', 'AI messages, replies and comments set to "Let me approve it first" show here.'));
            remember('approvals', []);
            return;
        }
        $('#rvApprovals').html(list.map(function (a, i) {
            const e = entering('approvals', a.id, i);
            const isComment = /comment/i.test(a.kindLabel || '');
            const context = [];
            if (a.choice) { context.push('<div class="rv-ai"><i class="bx bx-git-branch" aria-hidden="true"></i><div><div class="rv-label">The AI\'s choice</div><div class="text-dark small">' + esc(a.choice) + '</div></div></div>'); }
            if (a.theirReply) { context.push('<div class="rv-label">Their reply</div><div class="quote">' + esc(a.theirReply) + '</div>'); }
            if (a.theirPost) { context.push('<div class="rv-label">Their post</div><div class="quote">' + esc(a.theirPost) + '</div>'); }
            if (a.theirComment) { context.push('<div class="rv-label">Their comment on your post</div><div class="quote">' + esc(a.theirComment) + '</div>'); }
            return '<div class="item rv-item' + (isComment ? ' is-comment' : '') + e.cls + '"' + e.style + ' data-id="' + a.id + '">'
                + '<div class="rv-head"><span class="rv-avatar" aria-hidden="true">' + initial(a.name) + '</span>'
                + '<div class="flex-grow-1" style="min-width: 0"><h6>' + person(a.name, a.url) + ' ' + badge(isComment ? 'bg-info text-white' : 'bg-primary', a.kindLabel) + '</h6>'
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
        remember('approvals', list.map((a) => a.id));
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
        countTo('sumNeeds', list.length);
        if (!list.length) {
            $('#rvNeeds').html(emptyBox('bx-happy', 'Nobody needs you right now.'));
            remember('needs', []);
            return;
        }
        $('#rvNeeds').html(list.map(function (r, i) {
            const e = entering('needs', r.runId, i);
            return '<div class="item rv-item is-need' + e.cls + '"' + e.style + ' data-run="' + r.runId + '">'
                + '<div class="rv-head"><span class="rv-avatar" aria-hidden="true">' + initial(r.name) + '</span><div class="flex-grow-1" style="min-width: 0">'
                + '<h6>' + person(r.name, r.url) + '</h6>'
                + '<div class="meta"><a href="' + esc(r.flowUrl) + '">' + esc(r.flow) + '</a> · ' + esc(r.step) + '</div></div></div>'
                + '<div class="reply mt-2 rv-note-box"><i class="bx bx-error-circle" aria-hidden="true"></i><span>' + esc(r.note || 'Waiting for you.') + '</span></div>'
                + '<div class="actions mt-2">'
                + '<button type="button" class="btn btn-sm btn-primary run-do" data-do="retry"><i class="bx bx-revision me-1"></i>Retry</button>'
                + '<button type="button" class="btn btn-sm btn-light run-do" data-do="skip"><i class="bx bx-skip-next me-1"></i>Skip this step</button>'
                + '<button type="button" class="btn btn-sm btn-outline-danger run-do" data-do="stop"><i class="bx bx-stop-circle me-1"></i>Stop the flow for them</button>'
                + '</div></div>';
        }).join(''));
        remember('needs', list.map((r) => r.runId));
    }

    function renderNotices(list) {
        count('#nNotices', list.length);
        countTo('sumNotices', list.length);
        $('#rvSeenAll').toggleClass('d-none', !list.length);
        if (!list.length) {
            $('#rvNotices').html('<p class="text-secondary small mb-0"><i class="bx bx-check-circle me-1"></i>Nothing new.</p>');
            remember('notices', []);
            return;
        }
        $('#rvNotices').html(list.map(function (n, i) {
            const e = entering('notices', n.id, i);
            return '<div class="rv-choice rv-row' + e.cls + '"' + e.style + '><i class="bx bx-bell"></i><div class="flex-grow-1">'
                + '<div class="text-dark small">' + esc(n.summary) + '</div>'
                + '<div class="li-sub">' + esc(n.name ? n.name + ' · ' : '') + esc(n.flow) + ' · ' + esc(n.at || '') + '</div></div>'
                + '<button type="button" class="btn btn-sm btn-light rv-seen" data-id="' + n.id + '" title="Mark as seen" aria-label="Mark as seen"><i class="bx bx-check"></i></button></div>';
        }).join(''));
        remember('notices', list.map((n) => n.id));
    }

    function renderChoices(list) {
        if (!list.length) {
            $('#rvChoices').html('<p class="text-secondary small mb-0">No AI decisions yet.</p>');
            remember('choices', []);
            return;
        }
        const key = (c) => [c.name, c.summary, c.flow, c.at].join('|');
        $('#rvChoices').html(list.map(function (c, i) {
            const e = entering('choices', key(c), i);
            return '<div class="rv-choice rv-row' + e.cls + '"' + e.style + '><i class="bx bx-git-branch"></i><div>'
                + '<div class="text-dark small"><b>' + esc(c.name) + '</b> ' + esc(c.summary) + '</div>'
                + '<div class="li-sub">' + esc(c.flow) + ' · ' + esc(c.at || '') + '</div></div></div>';
        }).join(''));
        remember('choices', list.map(key));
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
                    leave($item, load);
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
            leave($row, load);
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
