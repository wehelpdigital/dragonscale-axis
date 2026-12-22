@extends('layouts.master')

@section('title') Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            <div class="card">
                <div class="card-body">
                    <div class="fbm-status">
                        <div class="fbm-dot" id="fbmDot" aria-hidden="true"><i class="bx bx-store-alt"></i></div>
                        <div>
                            <p class="fbm-headline" id="fbmHeadline">Loading…</p>
                            <div class="fbm-facts" id="fbmFacts"></div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
                            <div class="form-check form-switch form-switch-lg mb-0 me-2 d-flex align-items-center gap-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="fbmSwitch" disabled>
                                <label class="form-check-label fw-semibold text-dark" for="fbmSwitch">Read my inbox and answer</label>
                            </div>
                            <button type="button" class="btn btn-sm btn-warning text-dark d-none" id="fbmResume"><i class="bx bx-play me-1"></i>Start again</button>
                            <a href="{{ route('fb-marketplace.settings') }}" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Settings</a>
                        </div>
                    </div>
                    <div id="fbmBanners" class="mt-3"></div>
                </div>
            </div>

            <div class="row g-3 mb-3" id="fbmTiles"></div>

            <div class="row g-3">
                <div class="col-xl-7">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="d-flex align-items-center justify-content-between mb-2">
                                <h5 class="card-title text-dark mb-0"><i class="bx bx-user-voice text-danger me-1"></i>Needs you</h5>
                                <a href="{{ route('fb-marketplace.inbox') }}?show=needs_you" class="btn btn-sm btn-light">Open the inbox</a>
                            </div>
                            <p class="text-secondary small mb-2">Chats a flow handed to you (a buyer ready to pay, a question the AI could not answer) and replies waiting for your approval.</p>
                            <div id="fbmNeeds"></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-5">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-list-ul text-primary me-1"></i>What happened</h5>
                            <ul class="fbm-log" id="fbmLog"></ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-3">How it works</h5>
                    <div class="row g-3 small text-dark">
                        <div class="col-md-6 col-xl-3"><b class="d-block mb-1">1. Listings</b><span class="text-secondary">Add what you sell here (photos, price, words) and press <b>List it</b>: the Sharer extension fills in Marketplace's form in your Chrome and publishes it (or leaves it for you to press Publish, Settings).</span></div>
                        <div class="col-md-6 col-xl-3"><b class="d-block mb-1">2. The inbox</b><span class="text-secondary">While it is on, the extension reads your Marketplace inbox every few minutes and opens each chat with something new.</span></div>
                        <div class="col-md-6 col-xl-3"><b class="d-block mb-1">3. Reply flows</b><span class="text-secondary">A flow answers: AI replies from the listing and your notes, AI decisions (ready to buy, haggling, a question...), follow-ups when they go quiet, and hand-overs to you.</span></div>
                        <div class="col-md-6 col-xl-3"><b class="d-block mb-1">4. You</b><span class="text-secondary">Chats handed to you and replies to approve wait in the Inbox. If you answer on Facebook yourself, the flow leaves that chat to you.</span></div>
                    </div>
                    <div class="fbm-note mt-3">
                        <i class="bx bx-shield-quarter me-1"></i>
                        It works like a person: one step at a time, replies a few minutes after the buyer writes, only in your hours, and a stop of 12 hours the moment Facebook shows a limit.
                        <strong>Facebook can still restrict an account that is run by a browser extension.</strong> Keep the numbers in Settings low.
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if ($installed)
<script>
$(document).ready(function () {
@include('facebook.marketplace._helpers')
    const LOG_ICON = { inbox: 'bx-envelope', listing: 'bx-purchase-tag-alt', flow: 'bx-git-repo-forked', handoff: 'bx-user-voice', error: 'bx-error-circle', limit: 'bx-block', settings: 'bx-cog' };
    let state = null;

    function render(d) {
        const s = d.status;
        state = s;
        const ext = s.extension;
        const on = s.enabled && !s.paused;
        $('#fbmDot').toggleClass('is-on', on).toggleClass('is-paused', !!s.paused);
        $('#fbmSwitch').prop('checked', s.enabled).prop('disabled', false);
        $('#fbmResume').toggleClass('d-none', !s.paused);
        $('#fbmHeadline').text(s.paused ? 'Paused until ' + s.paused.until
            : s.enabled ? (s.inHours ? 'On: your Marketplace inbox is read and the reply flows answer' : 'On, outside your hours (' + s.hours + '): it starts again then')
            : 'Off: the inbox is not read');
        const facts = [
            '<span>Extension: <b>' + (ext.version ? esc(ext.version) : 'not connected') + '</b>' + (ext.seen ? ' · seen ' + esc(ext.seen) : '') + '</span>',
            '<span>Inbox read: <b>' + esc(s.inboxReadAt || 'not yet') + '</b></span>',
            '<span>Hours: <b>' + esc(s.hours) + '</b></span>',
            '<span>Reply flows on: <b>' + num(s.flowsOn) + '</b></span>',
            '<span>AI: <b>' + (s.ai ? 'ready' : 'no key') + '</b></span>'
        ];
        $('#fbmFacts').html(facts.join(''));

        const banners = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2 mb-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (s.paused) { banners.push(box('warning', 'bx-pause-circle', '<strong>Paused.</strong> ' + esc(s.paused.why || ''))); }
        if (!ext.connected) {
            banners.push(box('warning', 'bx-extension', '<strong>The Sharer extension is not connected.</strong> Set it up in <a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a> (download it, load it in Chrome, paste the key), in the Chrome you are signed in to Facebook with.'));
        } else if (!ext.can) {
            banners.push(box('warning', 'bx-extension', '<strong>Download the Sharer extension again.</strong> The Marketplace manager needs version ' + esc(ext.needs) + (ext.version ? ' (yours is ' + esc(ext.version) + ')' : '') + ': <a href="' + esc(U.download) + '">download it</a>, unzip it over the old folder, and press Reload on chrome://extensions.'));
        } else if (ext.state === 'logged_out' || ext.state === 'challenge') {
            banners.push(box('danger', 'bx-log-in', '<strong>Facebook needs you in Chrome.</strong> ' + esc(ext.message || '')));
        } else if (!ext.seenRecently && s.enabled) {
            banners.push(box('warning', 'bx-time-five', '<strong>The extension has not asked for work for a while</strong>' + (ext.seen ? ' (last ' + esc(ext.seen) + ')' : '') + '. Is Chrome open with the extension on?'));
        }
        if (s.enabled && !s.flowsOn) { banners.push(box('info', 'bx-git-repo-forked', '<strong>No reply flow is on</strong>, so chats are read and shown in the Inbox but nobody is answered. <a href="' + esc(U.flows) + '">Make one in Reply flows</a>.')); }
        if (!s.ai) { banners.push(box('info', 'bx-bot', '<strong>No AI key is set.</strong> AI replies and AI decisions need one (<a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a>); written messages work without it.')); }
        $('#fbmBanners').html(banners.join(''));

        const n = s.numbers;
        const tile = (icon, value, label, alert, href) => '<div class="col-6 col-md-4 col-xl-2">' + (href ? '<a href="' + esc(href) + '" class="d-block h-100">' : '')
            + '<div class="fbm-stat' + (alert ? ' is-alert' : '') + '"><i class="bx ' + icon + '"></i><div><b>' + value + '</b><span>' + esc(label) + '</span></div></div>' + (href ? '</a>' : '') + '</div>';
        $('#fbmTiles').html([
            tile('bx-purchase-tag-alt', num(n.listed), 'Listed now' + (n.waiting ? ' · ' + n.waiting + ' to list' : ''), false, U.listings),
            tile('bx-user-voice', num(n.needsYou), 'Chats that need you', n.needsYou > 0, U.inbox + '?show=needs_you'),
            tile('bx-check-shield', num(n.review), 'Replies to approve', n.review > 0, U.inbox + '?show=review'),
            tile('bx-git-repo-forked', num(n.inFlows), 'Chats in a flow', false, U.inbox + '?show=in_flow'),
            tile('bx-send', num(n.sentToday) + ' <small class="text-secondary fw-normal">/ ' + num(n.repliesPerDay) + '</small>', 'Sent today', false, null),
            tile('bx-chat', num(n.buyersToday), 'Buyers who wrote today', false, U.inbox)
        ].join(''));

        const rows = [];
        d.review.forEach((m) => rows.push('<a class="d-flex gap-2 align-items-start py-2 border-bottom text-decoration-none" href="' + esc(U.inbox) + '?id=' + m.threadId + '">'
            + '<span class="badge bg-warning text-dark mt-1">Approve</span><span><b class="text-dark">' + esc(m.buyer) + '</b><br><small class="text-secondary">' + esc(m.text) + '</small></span></a>'));
        d.needsYou.forEach((t) => rows.push('<a class="d-flex gap-2 align-items-start py-2 border-bottom text-decoration-none" href="' + esc(U.inbox) + '?id=' + t.id + '">'
            + '<span class="fbm-avatar">' + esc(initials(t.buyer)) + '</span><span><b class="text-dark">' + esc(t.buyer) + '</b>' + (t.about ? ' <span class="text-secondary">· ' + esc(t.about) + '</span>' : '')
            + '<br><small class="text-secondary">' + esc(t.why || 'Handed to you') + (t.at ? ' · ' + esc(t.at) : '') + '</small></span></a>'));
        $('#fbmNeeds').html(rows.length ? rows.join('') : emptyBox('bx-check-circle', 'Nothing waits for you.', 'Chats a flow hands over show here.'));

        $('#fbmLog').html(d.log.length ? d.log.map((l) => '<li class="is-' + esc(l.kind) + '"><i class="bx ' + (LOG_ICON[l.kind] || 'bx-info-circle') + '"></i><span>'
            + (l.threadId ? '<a href="' + esc(U.inbox) + '?id=' + l.threadId + '" class="text-dark">' + esc(l.message) + '</a>' : esc(l.message)) + '</span><small>' + esc(l.at) + '</small></li>').join('')
            : '<li class="d-block">' + emptyBox('bx-history', 'Nothing yet.', 'Listings, chats read and flow steps show here.') + '</li>');
    }

    function load() {
        $.get(U.data).done((res) => render(res.data)).fail((xhr) => fail(xhr, 'Could not load the Marketplace manager.'));
    }

    $('#fbmSwitch').on('change', function () {
        const on = this.checked;
        const $sw = $(this).prop('disabled', true);
        post(U.switch, { on: on ? 1 : 0 }).done(function (res) {
            toastr.success(res.message, '', { timeOut: 8000 });
            load();
        }).fail(function (xhr) { $sw.prop('checked', !on); fail(xhr, 'Could not switch it.'); }).always(() => $sw.prop('disabled', false));
    });

    $('#fbmResume').on('click', function () {
        const $b = $(this);
        busy($b, true, 'Starting');
        post(U.switch, { resume: 1, on: state && state.enabled ? 1 : 0 }).done((res) => { toastr.success(res.message); load(); })
            .fail((xhr) => fail(xhr, 'Could not start it again.')).always(() => busy($b, false));
    });

    load();
    setInterval(function () { if (!document.hidden) { load(); } }, 60000);
});
</script>
@endif
@endsection
