@extends('layouts.master')

@section('title') Friend finder · Facebook @endsection

@section('css')
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.3.1" rel="stylesheet" type="text/css" />
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder @endslot
    @endcomponent

    <div class="fbf">
        @include('facebook-friends._top')

        @if ($installed)
            {{-- On / off, today's numbers, the extension and the AI --}}
            <div class="card">
                <div class="card-body">
                    <div class="fbf-status">
                        <div class="fbf-dot" id="fbfDot" aria-hidden="true"><i class="bx bx-user-plus"></i></div>
                        <div>
                            <p class="fbf-headline" id="fbfHeadline">Loading…</p>
                            <div class="fbf-facts" id="fbfFacts"></div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
                            <div class="form-check form-switch form-switch-lg m-0 d-flex align-items-center gap-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="fbfSwitch" disabled>
                                <label class="form-check-label text-dark" for="fbfSwitch" id="fbfSwitchLabel">Off</label>
                            </div>
                            <button type="button" class="btn btn-sm btn-light d-none" id="fbfPause"><i class="bx bx-pause me-1"></i>Pause</button>
                            <button type="button" class="btn btn-sm btn-warning text-dark d-none" id="fbfResume"><i class="bx bx-play me-1"></i>Start again</button>
                            <a href="{{ route('fb-friends.settings') }}" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Settings</a>
                        </div>
                    </div>
                    <div class="alert alert-warning text-dark py-2 mt-3 mb-0 d-none" id="fbfBanner"></div>
                    <div class="fbf-safety mt-3">
                        <i class="bx bx-shield-quarter me-1"></i>
                        It works slowly on purpose: a small, different number of friend requests each day, minutes apart, only in your waking hours,
                        with days off, a two-week warm-up, and a stop of several days the moment Facebook shows a limit.
                        <strong>Facebook can still restrict the account.</strong> These limits lower that risk; nothing makes automation undetectable.
                    </div>
                </div>
            </div>

            {{-- The industries, one at a time --}}
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="text-secondary small me-1">Show</span>
                <div class="fbf-chips" id="fbfIndustryChips" role="tablist" aria-label="Industries"></div>
                <button type="button" class="btn btn-sm btn-outline-primary ms-auto d-none" id="fbfWorkOn"><i class="bx bx-target-lock me-1"></i>Work on this one now</button>
                <small class="text-secondary" id="fbfUpdated"></small>
            </div>

            <div class="card">
                <div class="card-body">
                    <div class="fbf-flow" id="fbfFlow" aria-label="The friend finder's steps, with how many people are at each">
                        <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow…</div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <div class="card h-100 mb-0">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">Industries</h5>
                            <p class="text-secondary small mb-3">One at a time, in the order set in Settings. An industry is a company with the Facebook groups it has joined (Studio &gt; Groups).</p>
                            <div class="row g-2" id="fbfIndustries"></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-4">
                    <div class="card h-100 mb-0">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-3">Lately</h5>
                            <ul class="fbf-log" id="fbfLog"></ul>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Pause for some days --}}
            <div class="modal fade" id="fbfPauseModal" tabindex="-1" aria-labelledby="fbfPauseTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="fbfPauseTitle"><i class="bx bx-pause-circle text-warning me-2"></i>Pause the friend finder</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <label for="fbfPauseDays" class="form-label text-dark">For how long?</label>
                            <select class="form-select" id="fbfPauseDays">
                                <option value="1">1 day</option>
                                <option value="3" selected>3 days</option>
                                <option value="7">A week</option>
                                <option value="14">Two weeks</option>
                                <option value="30">A month</option>
                            </select>
                            <small class="text-secondary d-block mt-2">Nothing is read or sent until then. Requests already sent stay as they are.</small>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-warning text-dark" id="fbfPauseGo"><i class="bx bx-pause me-1"></i>Pause</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.3.1"></script>
<script>
(function () {
    'use strict';
@include('facebook-friends._script-helpers')
    const PAGE = @json($pageData);
    const U = PAGE.routes;
    const st = { industry: 0, data: null, builder: null, timer: null, req: null };

    // ==================== the steps (read-only; the numbers come from the server) ====================
    const grey = '#74788d';
    const KINDS = {
        find: { label: 'Find people in groups', icon: 'bx bx-group', color: '#1877F2', addable: false,
            title: function () { return 'Find active people in the groups'; },
            summary: function (d) { return 'Recent posts and the people commenting on them, in the joined groups of the industry\nUp to ' + d.scans + ' group(s) a day, each read again after 5 days'; } },
        look: { label: 'Read their profile', icon: 'bx bx-id-card', color: '#556ee6', addable: false,
            title: function () { return 'Read their profile'; },
            summary: function (d) { return 'Followers, friends, creator mode, bio, work and recent posts\nLeaves out friends, open requests and under ' + num(d.minFollowers) + ' followers'; } },
        score: { label: 'AI score', icon: 'bx bx-brain', color: '#6a4ce2', addable: false,
            title: function () { return 'AI score: influence and fit'; },
            summary: function () { return 'Claude rates each person 0–100 for reach and for fit with the industry, with a one-line reason'; },
            branches: function (d) { return [{ key: 'high', label: 'Score ' + d.min + '+' }, { key: 'low', label: 'Below ' + d.min }]; } },
        request: { label: 'Send a friend request', icon: 'bx bx-user-plus', color: '#34c38f', addable: false,
            title: function () { return 'Send a friend request'; },
            summary: function (d) { return 'Highest score first, ' + d.dailyMin + '–' + d.dailyMax + ' a day, ' + d.gapMin + '–' + d.gapMax + ' minutes apart\n' + d.hours + ', with rest days and a warm-up; no note'; } },
        wait: { label: 'Wait for an answer', icon: 'bx bx-time-five', color: '#f1b44c', addable: false,
            title: function () { return 'Wait for an answer'; },
            summary: function (d) { return 'Their profile is checked every few days\nNo answer in ' + d.days + ' days: the request is cancelled'; },
            branches: function (d) { return [{ key: 'accepted', label: 'Accepted' }, { key: 'cancelled', label: 'No answer in ' + d.days + ' days' }, { key: 'declined', label: 'Declined or removed' }]; } },
        friend: { label: 'New friend', icon: 'bx bx-happy-alt', color: '#34c38f', addable: false, terminal: true,
            title: function () { return 'New friend'; }, summary: function () { return 'Their posts reach your feed and yours reach theirs'; } },
        cancel: { label: 'Request cancelled', icon: 'bx bx-x-circle', color: grey, addable: false, terminal: true,
            title: function () { return 'Request cancelled'; }, summary: function () { return 'Cancelled so open requests stay few'; } },
        gone: { label: 'Ended', icon: 'bx bx-minus-circle', color: grey, addable: false, terminal: true,
            title: function () { return 'Ended'; }, summary: function () { return 'They declined, or the request is gone'; } },
        out: { label: 'Left out', icon: 'bx bx-block', color: grey, addable: false, terminal: true,
            title: function () { return 'Left out'; }, summary: function () { return 'No friend request goes to them'; } }
    };

    function graph(s) {
        const c = s.status;
        const pace = { dailyMin: c.paceMin, dailyMax: c.paceMax, gapMin: c.gapMin, gapMax: c.gapMax, hours: c.hours };
        return { version: 1, steps: [
            { id: 'find', kind: 'find', data: { scans: c.scansPerDay } },
            { id: 'look', kind: 'look', data: { minFollowers: c.minFollowers } },
            { id: 'score', kind: 'score', data: { min: c.scoreMin }, branches: [
                { key: 'high', label: 'Score ' + c.scoreMin + '+', steps: [
                    { id: 'request', kind: 'request', data: pace },
                    { id: 'wait', kind: 'wait', data: { days: c.cancelAfterDays }, branches: [
                        { key: 'accepted', label: 'Accepted', steps: [{ id: 'friend', kind: 'friend', data: {} }] },
                        { key: 'cancelled', label: 'No answer', steps: [{ id: 'cancel', kind: 'cancel', data: {} }] },
                        { key: 'declined', label: 'Declined or removed', steps: [{ id: 'gone', kind: 'gone', data: {} }] }
                    ] }
                ] },
                { key: 'low', label: 'Below ' + c.scoreMin, steps: [{ id: 'out', kind: 'out', data: {} }] }
            ] }
        ] };
    }

    function stats(f) {
        const parts = (list) => list.filter(Boolean).join(' · ');
        return { nodes: {
            find: { text: parts([num(f.groupsRead) + ' groups read', num(f.found) + ' found']) },
            look: { text: parts([num(f.read) + ' read', f.toRead ? num(f.toRead) + ' here' : null, f.skippedBeforeAi ? num(f.skippedBeforeAi) + ' left out' : null]) },
            score: { text: parts([num(f.scored) + ' scored', f.toScore ? num(f.toScore) + ' here' : null]), branches: { high: f.queued + f.sent, low: f.aiLow } },
            request: { text: parts([num(f.sent) + ' sent', f.queued ? num(f.queued) + ' here' : null]) },
            wait: { text: num(f.waiting) + ' here', branches: { accepted: f.accepted, cancelled: f.cancelled, declined: f.declined } },
            friend: { text: num(f.accepted) + ' new friends' },
            cancel: { text: num(f.cancelled) + ' cancelled' },
            gone: { text: num(f.declined) + ' ended' },
            out: { text: num(f.aiLow) + ' below the score' }
        } };
    }

    // ==================== the status line ====================
    function renderStatus(s) {
        const c = s.status;
        const live = c.enabled && !c.paused;
        $('#fbfDot').toggleClass('is-on', live).toggleClass('is-paused', c.enabled && c.paused)
            .html('<i class="bx ' + (c.paused ? 'bx-pause' : 'bx-user-plus') + '"></i>');
        $('#fbfSwitch').prop('disabled', false).prop('checked', c.enabled);
        $('#fbfSwitchLabel').text(c.enabled ? 'On' : 'Off');
        $('#fbfPause').toggleClass('d-none', !c.enabled || c.paused);
        $('#fbfResume').toggleClass('d-none', !c.paused);

        let head;
        if (!c.enabled) {
            head = 'Off: nothing is read or sent.';
        } else if (c.paused) {
            head = 'Paused until ' + c.pausedUntil + '.';
        } else if (!c.industry) {
            head = 'On, but there is no industry to work on.';
        } else if (c.restDay) {
            head = 'A day off today. Back tomorrow with ' + c.industry.name + '.';
        } else if (!c.inHours) {
            head = 'On: ' + c.industry.name + '. Outside your hours (' + c.hours + ').';
        } else {
            head = 'On: working on ' + c.industry.name + '.';
        }
        $('#fbfHeadline').text(head);

        const facts = [];
        const share = c.todayCap ? Math.min(100, Math.round(100 * c.sentToday / c.todayCap)) : 0;
        facts.push('<span>Today <b>' + num(c.sentToday) + ' of ' + num(c.todayCap) + '</b> requests<span class="fbf-meter" aria-hidden="true"><span style="width:' + share + '%"></span></span></span>');
        if (c.warmup < 1) { facts.push('<span>Warm-up: <b>' + Math.round(c.warmup * 100) + '%</b> of the usual number</span>'); }
        facts.push('<span>Waiting for an answer <b>' + num(c.pending) + '</b> (at most ' + num(c.pendingMax) + ')</span>');
        if (c.nextRequest && live) { facts.push('<span>Next request around <b>' + esc(c.nextRequest) + '</b></span>'); }
        const x = c.extension;
        if (!x.connected) {
            facts.push('<span class="text-danger"><i class="bx bx-error-circle me-1"></i>The Sharer extension is not connected (<a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a>)</span>');
        } else {
            facts.push('<span>Extension <b class="' + (x.online ? 'text-success' : 'text-secondary') + '">' + (x.online ? 'online' : 'last seen ' + esc(x.seen || 'never')) + '</b>' + (x.version ? ' · ' + esc(x.version) : '') + '</span>');
        }
        if (x.said && c.enabled) { facts.push('<span>The extension was told: <b>' + esc(x.said) + '</b></span>'); }
        if (!c.ai) { facts.push('<span class="text-danger"><i class="bx bx-brain me-1"></i>No AI key: add one in <a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a> so people can be scored</span>'); }
        $('#fbfFacts').html(facts.join(''));

        const banner = [];
        if (c.paused && c.pauseReason) { banner.push('<i class="bx bx-error me-1"></i>' + esc(c.pauseReason)); }
        if (x.connected && x.version && !x.ok) {
            banner.push('<i class="bx bx-download me-1"></i>Your Sharer extension is version ' + esc(x.version) + ': the friend finder needs ' + esc(x.min)
                + ' or later. <a href="' + esc(U.download) + '">Download the extension again</a>, unzip it over the old folder and press Reload on chrome://extensions.');
        }
        $('#fbfBanner').html(banner.join('<br>')).toggleClass('d-none', !banner.length);
    }

    function renderIndustries(list) {
        const chips = ['<button type="button" class="fbf-chip' + (st.industry === 0 ? ' is-on' : '') + '" data-industry="0" role="tab" aria-selected="' + (st.industry === 0) + '">All industries</button>'];
        list.forEach(function (i) {
            chips.push('<button type="button" class="fbf-chip' + (st.industry === i.id ? ' is-on' : '') + '" data-industry="' + i.id + '" role="tab" aria-selected="' + (st.industry === i.id) + '">'
                + esc(i.name) + (i.current ? '<span class="fbf-now">now</span>' : '') + '</button>');
        });
        $('#fbfIndustryChips').html(chips.join(''));
        const picked = list.find((i) => i.id === st.industry);
        $('#fbfWorkOn').toggleClass('d-none', !picked || picked.current);

        if (!list.length) {
            $('#fbfIndustries').html('<div class="col-12"><div class="fbf-empty"><i class="bx bx-group"></i><p class="text-dark mt-2 mb-1">No industries yet.</p>'
                + '<small class="text-secondary">Join Facebook groups for a company in <a href="' + esc(U.groups) + '">Studio &gt; Groups</a>; each company with joined groups becomes an industry here.</small></div></div>');
            return;
        }
        $('#fbfIndustries').html(list.map(function (i) {
            return '<div class="col-md-6"><div class="fbf-ind' + (i.current ? ' is-current' : '') + '">'
                + '<div class="d-flex align-items-start justify-content-between gap-2"><p class="fbf-ind-name">' + esc(i.name) + '</p>'
                + (i.current ? '<span class="badge bg-primary">Now</span>' : i.status === 'paused' ? '<span class="badge bg-light text-dark">Paused</span>' : i.poolDone ? '<span class="badge bg-light text-dark">Read through ' + esc(i.poolDone) + '</span>' : '') + '</div>'
                + '<small class="text-secondary">' + num(i.groupsUsed) + ' group(s)' + (i.groupIds ? ' picked' : '') + '</small>'
                + '<div class="fbf-ind-nums"><span><b>' + num(i.found) + '</b>found</span><span><b>' + num(i.queued) + '</b>to send</span><span><b>' + num(i.waiting) + '</b>waiting</span><span><b>' + num(i.accepted) + '</b>friends</span></div>'
                + '</div></div>';
        }).join(''));
    }

    const LOG_ICON = { limit: 'bx-error', rotate: 'bx-transfer-alt', switch: 'bx-power-off', pause: 'bx-pause', resume: 'bx-play', settings: 'bx-cog', scan: 'bx-search', ai: 'bx-brain' };
    function renderLog(log) {
        if (!log.length) {
            $('#fbfLog').html('<li><i class="bx bx-info-circle"></i><span class="text-secondary">Nothing yet. Switch it on and the steps show here.</span></li>');
            return;
        }
        $('#fbfLog').html(log.map((l) => '<li class="is-' + esc(l.kind) + '"><i class="bx ' + (LOG_ICON[l.kind] || 'bx-radio-circle') + '" aria-hidden="true"></i><div><span class="text-dark">' + esc(l.message) + '</span><br><small class="text-secondary">' + esc(l.at) + '</small></div></li>').join(''));
    }

    /* The whole picture in view: fit its width (the builder's own "Fit to screen"), then make the canvas as tall as the steps. */
    function sizeFlow() {
        const root = document.getElementById('fbfFlow');
        const fit = root.querySelector('button[title="Fit to screen"]');
        if (fit) { fit.click(); }
        requestAnimationFrame(function () {
            const canvas = root.querySelector('.afb-canvas');
            const tree = root.querySelector('.afb-stage');
            if (!canvas || !tree) { return; }
            const h = Math.ceil(tree.getBoundingClientRect().height);
            if (h > 0) { canvas.style.height = Math.max(420, Math.min(2400, h + 48)) + 'px'; }
        });
    }
    let resizing = null;
    window.addEventListener('resize', function () { clearTimeout(resizing); resizing = setTimeout(function () { if (st.builder) { sizeFlow(); } }, 250); });

    // ==================== load ====================
    function load() {
        if (st.req) { st.req.abort(); }
        st.req = $.get(U.data, { industry: st.industry || '' }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const d = res.data;
            st.data = d;
            renderStatus(d);
            renderIndustries(d.industries);
            renderLog(d.log);
            const live = d.status.enabled && !d.status.paused;
            if (!st.builder) {
                $('#fbfFlow').empty();
                st.builder = AiFlowBuilder.create(document.getElementById('fbfFlow'), {
                    kinds: KINDS, flow: graph(d), stats: stats(d.flow), statsLive: /^\s*[\d,]+\s+here\b/i,
                    live: live, readOnly: true, height: '620px',
                    texts: { readOnly: 'Live picture' }
                });
                sizeFlow();
            } else {
                const g = graph(d);
                if (JSON.stringify(g) !== JSON.stringify(st.builder.getFlow())) { st.builder.setFlow(g); }
                st.builder.setStats(stats(d.flow));
                st.builder.setLive(live);
            }
            $('#fbfUpdated').text('Updated ' + d.at);
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort') { fail(xhr, 'Could not load the friend finder.'); }
        }).always(function () { st.req = null; });
    }

    $('#fbfIndustryChips').on('click', '[data-industry]', function () {
        st.industry = parseInt($(this).data('industry'), 10) || 0;
        load();
    });

    function act(data, $btn) {
        if ($btn) { busy($btn, true); }
        return post(U.switch, data).done(function (res) {
            if (res.success) { toastr.success(res.message); } else { toastr.error(res.message); }
            load();
        }).fail(function (xhr) { fail(xhr, 'Could not change it.'); load(); })
            .always(function () { if ($btn) { busy($btn, false); } });
    }

    $('#fbfSwitch').on('change', function () { act({ action: this.checked ? 'on' : 'off' }); });
    $('#fbfPause').on('click', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfPauseModal')).show(); });
    $('#fbfPauseGo').on('click', function () {
        const $b = $(this);
        act({ action: 'pause', days: $('#fbfPauseDays').val() }, $b).always(function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfPauseModal')).hide();
        });
    });
    $('#fbfResume').on('click', function () { act({ action: 'resume' }, $(this)); });
    $('#fbfWorkOn').on('click', function () { act({ action: 'industry', industryId: st.industry }, $(this)); });

    load();
    st.timer = setInterval(function () { if (!document.hidden) { load(); } }, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { load(); } });
})();
</script>
@endif
@endsection
