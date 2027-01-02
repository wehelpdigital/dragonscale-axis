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
            {{-- (2026-12-24, the user: "fix how the dashboard looks, it looks bad"): the switch and what to do first, four numbers, what waits for you and what comes next --}}
            <div class="card">
                <div class="card-body">
                    <div class="fbm-hero">
                        <div class="fbm-dot" id="fbmDot" aria-hidden="true"><i class="bx bx-store-alt"></i></div>
                        <div class="grow">
                            <p class="fbm-headline" id="fbmHeadline">Loading…</p>
                            <div class="fbm-facts" id="fbmFacts"></div>
                        </div>
                        <div class="acts">
                            <div class="form-check form-switch form-switch-lg mb-0 me-1 d-flex align-items-center gap-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="fbmSwitch" disabled>
                                <label class="form-check-label fw-semibold text-dark" for="fbmSwitch">Read my inbox and answer</label>
                            </div>
                            <button type="button" class="btn btn-sm btn-warning text-dark d-none" id="fbmResume"><i class="bx bx-play me-1"></i>Start again</button>
                            <a href="{{ route('fb-marketplace.listings', ['new' => 1]) }}" class="btn btn-sm btn-primary"><i class="bx bx-plus me-1"></i>New listing</a>
                            <a href="{{ route('fb-marketplace.settings') }}" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Settings</a>
                        </div>
                    </div>
                    <div id="fbmBanners" class="mt-3"></div>
                </div>
            </div>

            <div class="fbm-kpis mb-3" id="fbmTiles"></div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <div class="fbm-card-h">
                                <h5><i class="bx bx-user-voice text-danger me-1" aria-hidden="true"></i>Waiting for you</h5>
                                <a href="{{ route('fb-marketplace.inbox') }}">Open the Inbox</a>
                            </div>
                            <div id="fbmNeeds"></div>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <div class="fbm-card-h">
                                <h5><i class="bx bx-purchase-tag-alt text-primary me-1" aria-hidden="true"></i>Your listings</h5>
                                <a href="{{ route('fb-marketplace.listings') }}">All listings</a>
                            </div>
                            <ul class="fbm-rows" id="fbmListings"></ul>
                        </div>
                    </div>
                </div>
                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-body">
                            <div class="fbm-card-h">
                                <h5><i class="bx bx-time-five text-primary me-1" aria-hidden="true"></i>Coming up</h5>
                                <a href="{{ route('fb-marketplace.settings') }}#fbmUpkeep">Change</a>
                            </div>
                            <ul class="fbm-jobs" id="fbmJobs"></ul>
                            <small class="text-body-secondary d-block mt-2">Renewing and the page checks run at random times inside your hours, like a person.</small>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <div class="fbm-card-h"><h5><i class="bx bx-list-ul text-primary me-1" aria-hidden="true"></i>What happened</h5></div>
                            <ul class="fbm-log" id="fbmLog" style="max-height: 420px; overflow: auto;"></ul>
                        </div>
                    </div>
                </div>
            </div>

            {{-- What is on Facebook already (FbmImport): read once when the manager is first opened, and again on "Check Facebook again" --}}
            <div class="card" id="fbmImportCard">
                <div class="card-body">
                    <div class="fbm-sync">
                        <div class="fbm-dot is-import" aria-hidden="true"><i class="bx bx-import"></i></div>
                        <div class="grow">
                            <h5 class="text-dark mb-1" style="font-size: 15px;">Your listings and chats on Facebook</h5>
                            <p class="text-secondary small mb-1" id="fbmImportText">Loading…</p>
                            <div class="fbm-facts" id="fbmImportFacts"></div>
                        </div>
                        <button type="button" class="btn btn-sm btn-light" id="fbmImportAgain"><i class="bx bx-refresh me-1"></i>Check Facebook again</button>
                    </div>
                    <details class="mt-2" id="fbmImportDetails">
                        <summary class="small text-dark" style="cursor: pointer;">Details: each part, and what the extension saw</summary>
                        <div class="fbm-steps mt-3" id="fbmImportSteps"></div>
                        <div id="fbmImportMore"></div>
                    </details>
                </div>
            </div>

            <div class="card">
                <div class="card-body">
                    <details id="fbmHow">
                        <summary class="text-dark fw-semibold" style="cursor: pointer;">How it works</summary>
                        <div class="row g-3 small text-dark mt-1">
                            <div class="col-12"><b class="d-block mb-1">0. What is there already</b><span class="text-secondary">The first time you open the manager, the extension reads your Marketplace listings and every chat in your inbox into DS AXIS (only reading: what was written before is never answered by a flow). <b>Check Facebook again</b> reads them again. A listing you set as <b>Not needed</b> is never read again.</span></div>
                            <div class="col-md-6 col-xl-3"><b class="d-block mb-1">1. Listings</b><span class="text-secondary">Add what you sell (photos, price, words, how many you have) and press <b>List it</b>: the Sharer extension fills in Marketplace's form in your Chrome and publishes it. "Sold one" counts the stock down; none left marks it sold.</span></div>
                            <div class="col-md-6 col-xl-3"><b class="d-block mb-1">2. The inbox</b><span class="text-secondary">While it is on, the extension reads your Marketplace inbox every few minutes, opens each chat with something new, and reads the buyer's Marketplace profile (rating, joined, where).</span></div>
                            <div class="col-md-6 col-xl-3"><b class="d-block mb-1">3. Reply flows</b><span class="text-secondary">Each listing has its own flow: AI replies from the listing and your notes, AI decisions, "If..." on its stock, follow-ups when they go quiet, and hand-overs to you. Copy one flow to other listings.</span></div>
                            <div class="col-md-6 col-xl-3"><b class="d-block mb-1">4. You</b><span class="text-secondary">Chats handed to you and replies to approve wait in the Inbox. A listing can keep its chats with the AI until its flow shows them. If you answer on Facebook yourself, the flow leaves that chat to you.</span></div>
                        </div>
                        <div class="fbm-note mt-3">
                            <i class="bx bx-shield-quarter me-1"></i>
                            It works like a person: one step at a time, replies a few minutes after the buyer writes, only in your hours, renewing and checks at random times, and a stop of 12 hours the moment Facebook shows a limit.
                            <strong>Facebook can still restrict an account that is run by a browser extension.</strong> Keep the numbers in Settings low.
                        </div>
                    </details>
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
    const LOG_ICON = { inbox: 'bx-envelope', listing: 'bx-purchase-tag-alt', flow: 'bx-git-repo-forked', handoff: 'bx-user-voice', error: 'bx-error-circle', limit: 'bx-block', settings: 'bx-cog', import: 'bx-import', scan: 'bx-scan' };
    const ORDER = ['listings', 'inbox', 'chats', 'done'];

    /* The import card: the three parts (your listings, your inbox, each chat and listing), how far, and the chats waiting for an answer. */
    function renderImport(im, ext) {
        const n = im.numbers;
        const c = im.counts || {};
        const at = ORDER.indexOf(im.state);
        const part = (i, icon, title, line, bar) => {
            const cls = im.state === 'done' || (at > i) ? ' is-done' : (at === i ? ' is-now' : '');
            return '<div class="fbm-step' + cls + '"><i class="bx ' + (cls === ' is-done' ? 'bx-check-circle' : cls === ' is-now' ? 'bx-loader-circle bx-spin' : icon) + '"></i><div class="flex-grow-1">'
                + '<b>' + esc(title) + '</b><small>' + line + '</small>' + (bar !== null ? '<div class="fbm-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + bar + '"><span style="width:' + bar + '%"></span></div>' : '') + '</div></div>';
        };
        const readChats = Math.max(0, (c.chats || n.chats) - n.chatsToRead);
        const total = Math.max(1, (c.chats || n.chats) + n.listingsToRead);
        const left = n.chatsToRead + n.listingsToRead;
        $('#fbmImportSteps').html([
            part(0, 'bx-purchase-tag-alt', 'Your listings', at > 0 || im.state === 'done' ? num(c.listings || 0) + ' on Facebook, ' + num(c.newListings || 0) + ' new here'
                : im.aiReading ? 'The AI is reading the page, for any listing of yours the extension missed'
                : im.profilePass ? 'Now your Marketplace profile, for what Your listings did not show' : 'Facebook > Marketplace > Your listings', null),
            part(1, 'bx-chat', 'Your inbox', at > 1 || im.state === 'done' ? num(c.chats || 0) + ' chats, ' + num(c.newChats || 0) + ' new here'
                : at === 1 && im.aiReading ? 'The AI is reading the page, for the chats the extension could not pick out'
                : 'Every chat in Marketplace > Inbox (Selling), or in Messenger\'s Marketplace chats', null),
            part(2, 'bx-message-detail', 'Each chat and listing', im.state === 'done' ? 'Read: what was written before is kept, nothing answered'
                : at === 2 ? esc(num(readChats)) + ' chats read · ' + esc(num(left)) + ' to go' : 'Read once, quietly: no flow answers old messages',
                at === 2 ? Math.round(100 * (total - left) / total) : null)
        ].join(''));
        let text;
        if (im.state === 'done') {
            text = 'Brought in on ' + esc(im.doneAt || '') + '. ' + (im.listingsReadAt ? 'Your listings were last read ' + esc(im.listingsReadAt) + ': while the manager is on they are read once a day, so an item sold on Facebook is sold here too.' : '');
        } else if (!ext.connected) {
            text = 'It starts by itself once the Sharer extension is connected (Studio &gt; Settings).';
        } else if (!im.canAgent && ext.version) {
            text = '<span class="text-danger">Download the Sharer extension again:</span> version ' + esc(im.needs) + ' brings in your listings and chats (yours is ' + esc(ext.version) + '). <a href="' + esc(U.download) + '">Download it</a>, unzip it over the old folder, and press Reload on chrome://extensions.';
        } else if (im.state === 'new') {
            text = 'It starts at the extension\'s next step: your listings, then every chat in your Marketplace inbox. It only reads; nothing is answered or changed on Facebook.';
        } else {
            text = esc(im.stateText) + '… It only reads, one page at a time like a person, and goes on outside your hours too. Nothing is answered or changed on Facebook.';
        }
        $('#fbmImportText').html(text);
        const facts = [];
        if (n.listings) { facts.push('<span>From Facebook: <b>' + num(n.listings) + '</b> listing' + (n.listings === 1 ? '' : 's') + '</span>'); }
        if (n.chats) { facts.push('<span><b>' + num(n.chats) + '</b> chat' + (n.chats === 1 ? '' : 's') + ' from before</span>'); }
        if (n.photosToFetch) { facts.push('<span>Photos coming for <b>' + num(n.photosToFetch) + '</b> listing' + (n.photosToFetch === 1 ? '' : 's') + '</span>'); }
        if (im.startedAt && im.state !== 'done') { facts.push('<span>Started <b>' + esc(im.startedAt) + '</b></span>'); }
        $('#fbmImportFacts').html(facts.join(''));
        const more = [];
        if (im.note) { more.push('<div class="alert alert-warning py-2 mt-3 mb-0 text-dark"><i class="bx bx-error me-1"></i>' + esc(im.note) + '</div>'); }
        if (im.sketch) {
            // every card the extension saw on Your listings, yours or not (Sharer 1.13.3)
            const k = im.sketch;
            const rows = k.cards.map((c) => '<tr><td class="text-dark">' + esc(c.title || '(no title)') + '</td><td class="text-dark text-nowrap">' + esc(c.price || '') + '</td><td>'
                + (c.own ? '<span class="badge bg-success">Yours</span> <small class="text-secondary">' + esc(c.why || '') + '</small>' : '<span class="badge bg-light text-dark">Not yours</span>') + '</td></tr>').join('');
            more.push('<details class="mt-3" id="fbmImportSeen"><summary class="text-dark" style="cursor:pointer">What the extension saw on Your listings' + (k.when ? ' (' + esc(k.when) + ')' : '') + ': <b>'
                + num(k.cardCount) + '</b> card' + (k.cardCount === 1 ? '' : 's') + ', <b>' + num(k.ownCount) + '</b> yours</summary>'
                + (rows ? '<div class="table-responsive mt-2"><table class="table table-sm align-middle mb-1"><thead><tr><th class="text-secondary">Card</th><th class="text-secondary">Price</th><th class="text-secondary">Taken as</th></tr></thead><tbody>'
                + rows + '</tbody></table></div>' : '<div class="mt-2"></div>')
                // the AI read the page's words too (Sharer 1.13.4)
                + (im.aiReading ? '<div class="text-dark small mb-1"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is reading the page now, for any listing of yours the extension missed.</div>' : '')
                + (k.ai && !im.aiReading ? '<div class="small mb-1 ' + (k.ai.error ? 'text-danger' : 'text-dark') + '"><i class="bx bx-bot me-1"></i>'
                    + (k.ai.error ? 'The AI could not read the page: ' + esc(k.ai.error) + '. What the extension read is kept.'
                        : 'The AI read the page: <b>' + num(k.ai.found) + '</b> listing' + (k.ai.found === 1 ? '' : 's') + ' of yours' + (k.ai.new ? ', <b>' + num(k.ai.new) + '</b> the extension missed (brought in)' : '') + '.') + '</div>' : '')
                + '<small class="text-body-secondary">A listing of yours shown as "Not yours", or missing here? Tell us what its card says on Facebook.</small></details>');
        }
        if (im.inbox) {
            // what the inbox pages showed (Sharer 1.14.0): the inbox page, then Messenger when it was looked at
            const b = im.inbox;
            const pages = (b.pages || []).map((p) => '<li class="text-dark mb-1">' + (p.kind === 'messenger' ? 'Messenger' : 'The inbox page') + ' <small class="text-secondary">' + esc(p.path) + '</small>: '
                + (p.kind === 'messenger' && p.folder === false ? 'its "Marketplace" chats did not open. ' : '')
                + '<b>' + num(p.found) + '</b> chat' + (p.found === 1 ? '' : 's') + ' read' + (p.bare ? ' (' + num(p.bare) + ' opened from their row)' : '')
                + ' <small class="text-secondary">· ' + num(p.links) + ' chat links, ' + num(p.rows) + ' chat rows' + ((p.tabs || []).length ? ' · tabs: ' + esc(p.tabs.join(', ')) : '') + '</small>'
                + (p.words ? '<br><small class="text-body-secondary">Its words begin: "' + esc(p.words.slice(0, 160)) + '"</small>' : '') + '</li>').join('');
            const all = (b.found || 0) + (b.ai && !b.ai.error ? (b.ai.found || 0) : 0);
            more.push('<details class="mt-3" id="fbmInboxSeen"><summary class="text-dark" style="cursor:pointer">What the extension saw in your inbox' + (b.when ? ' (' + esc(b.when) + ')' : '') + ': <b>'
                + num(all) + '</b> chat' + (all === 1 ? '' : 's') + (b.source === 'messenger' ? ', in Messenger\'s Marketplace chats' : '') + '</summary>'
                + (pages ? '<ul class="small mt-2 mb-1 ps-3">' + pages + '</ul>' : '<div class="mt-2"></div>')
                + (im.aiReading && im.state === 'inbox' ? '<div class="text-dark small mb-1"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is reading the inbox page now.</div>' : '')
                + (b.ai ? '<div class="small mb-1 ' + (b.ai.error ? 'text-danger' : 'text-dark') + '"><i class="bx bx-bot me-1"></i>'
                    + (b.ai.error ? 'The AI could not read the page: ' + esc(b.ai.error) + '.' : 'The AI read the page: <b>' + num(b.ai.found) + '</b> chat' + (b.ai.found === 1 ? '' : 's') + (b.ai.new ? ', <b>' + num(b.ai.new) + '</b> new here' : '') + '.') + '</div>' : '')
                + '<small class="text-body-secondary">A chat missing? Tell us what your Marketplace inbox shows (a screenshot of it helps).</small></details>');
        }
        if (n.unanswered) {
            more.push('<div class="fbm-note mt-3 d-flex flex-wrap gap-2 align-items-center justify-content-between"><span><i class="bx bx-message-error me-1"></i><b>' + num(n.unanswered) + ' chat' + (n.unanswered === 1 ? '' : 's')
                + ' from before</b> end with the buyer\'s message and no answer yet.</span><span class="d-flex gap-2"><a class="btn btn-sm btn-light" href="' + esc(U.inbox) + '?show=unanswered">See them</a>'
                + '<button type="button" class="btn btn-sm btn-primary" id="fbmAnswerAll"><i class="bx bx-git-repo-forked me-1"></i>Let a flow answer them</button></span></div>');
        }
        const seenOpen = $('#fbmImportSeen').prop('open');
        const inboxOpen = $('#fbmInboxSeen').prop('open');
        $('#fbmImportMore').html(more.join(''));
        if (seenOpen) { $('#fbmImportSeen').prop('open', true); }
        if (inboxOpen) { $('#fbmInboxSeen').prop('open', true); }
        $('#fbmImportAgain').prop('disabled', ['listings', 'inbox'].includes(im.state) && ext.can);
        // (2026-12-24) the details open by themselves while it reads, or when something needs a look; closed once done
        if (!importOpened && (im.state !== 'done' || im.note || n.unanswered)) { $('#fbmImportDetails').prop('open', true); importOpened = true; }
    }
    let importOpened = false;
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
            '<span>Extension <b>' + (ext.version ? esc(ext.version) : 'not connected') + '</b>' + (ext.seen ? ' · seen ' + esc(ext.seen) : '') + '</span>',
            '<span>Inbox read <b>' + esc(s.inboxReadAt || 'not yet') + '</b></span>',
            '<span>Hours <b>' + esc(s.hours) + '</b></span>',
            '<span>Flows on <b>' + num(s.flowsOn) + '</b></span>',
            '<span>AI <b>' + (s.ai ? 'ready' : 'no key') + '</b></span>'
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
        if (ext.can && ext.inboxVersion && !ext.inbox) { banners.push(box('warning', 'bx-extension', '<strong>Download the Sharer extension ' + esc(ext.inboxVersion) + '.</strong> Yours (' + esc(ext.version || '') + ') can open your own Messenger chat with a buyer instead of the Marketplace chat (older ones also left out new unread chats): <a href="' + esc(U.download) + '">download it</a>, unzip it over the old folder, and press Reload on chrome://extensions.')); }
        else if (ext.can && !ext.new) { banners.push(box('info', 'bx-extension', '<strong>Download the Sharer extension ' + esc(ext.newVersion) + '</strong> for renewing expired listings, marking them sold on Facebook, buyers\' profiles and the AI\'s check of Facebook\'s pages (yours is ' + esc(ext.version || '') + '): <a href="' + esc(U.download) + '">download it</a>, unzip it over the old folder, and press Reload on chrome://extensions.')); }
        if (s.enabled && !s.flowsOn) { banners.push(box('info', 'bx-git-repo-forked', '<strong>No listing has a reply flow switched on</strong>, so chats are read and shown in the Inbox but nobody is answered. Each listing has its own: <a href="' + esc(U.flows) + '">make them in Reply flows</a>.')); }
        else if (s.enabled && s.numbers.noFlow) { banners.push(box('light', 'bx-git-repo-forked', '<strong>' + num(s.numbers.noFlow) + ' listed item' + (s.numbers.noFlow === 1 ? ' has' : 's have') + ' no reply flow on</strong>: their buyers are not answered by themselves. <a href="' + esc(U.flows) + '">Reply flows</a>')); }
        if (!s.ai) { banners.push(box('info', 'bx-bot', '<strong>No AI key is set.</strong> AI replies and AI decisions need one (<a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a>); written messages work without it.')); }
        $('#fbmBanners').html(banners.join(''));
        renderImport(s.import, ext);

        const n = s.numbers;
        const kpi = (icon, label, value, sub, href, alert) => (href ? '<a href="' + esc(href) + '" class="fbm-kpi' + (alert ? ' is-alert' : '') + '">' : '<div class="fbm-kpi">')
            + '<span class="lbl"><i class="bx ' + icon + '" aria-hidden="true"></i>' + esc(label) + '</span><span class="val">' + value + '</span><span class="sub" title="' + esc(sub) + '">' + esc(sub) + '</span>' + (href ? '</a>' : '</div>');
        const subs = (parts) => parts.filter(Boolean).join(' · ') || ' ';
        $('#fbmTiles').html([
            kpi('bx-purchase-tag-alt', 'Listed now', num(n.listed), subs([n.waiting ? n.waiting + ' to list' : '', n.lowStock ? n.lowStock + ' low on stock' : '', n.sold ? n.sold + ' sold' : '']), U.listings, false),
            kpi('bx-user-voice', 'Waiting for you', num(n.needsYou + n.review), subs([n.needsYou + ' chat' + (n.needsYou === 1 ? '' : 's') + ' handed to you', n.review + ' to approve']), U.inbox, n.needsYou + n.review > 0),
            kpi('bx-chat', 'Buyers who wrote today', num(n.buyersToday), subs([n.inFlows + ' in a flow', n.held ? n.held + ' with the AI' : '']), U.inbox + '?show=in_flow', false),
            kpi('bx-send', 'Replies sent today', num(n.sentToday) + ' <small class="text-secondary fw-normal fs-6">/ ' + num(n.repliesPerDay) + '</small>', 'At most ' + num(n.repliesPerDay) + ' a day (Settings)', null, false)
        ].join(''));

        const rows = [];
        d.review.forEach((m) => rows.push('<li><span class="badge bg-warning text-dark">Approve</span><a class="main text-decoration-none" href="' + esc(U.inbox) + '?id=' + m.threadId + '"><b>' + esc(m.buyer) + '</b><small>' + esc(m.text) + '</small></a>'
            + '<a class="btn btn-sm btn-light side" href="' + esc(U.inbox) + '?id=' + m.threadId + '">Open</a></li>'));
        d.needsYou.forEach((t) => rows.push('<li><span class="fbm-avatar">' + esc(initials(t.buyer)) + '</span><a class="main text-decoration-none" href="' + esc(U.inbox) + '?id=' + t.id + '"><b>' + esc(t.buyer) + (t.about ? ' <span class="text-secondary fw-normal">· ' + esc(t.about) + '</span>' : '') + '</b>'
            + '<small>' + esc(t.why || 'Handed to you') + '</small></a><span class="side">' + esc(t.at || '') + '</span></li>'));
        $('#fbmNeeds').html(rows.length ? '<ul class="fbm-rows">' + rows.join('') + '</ul>' : emptyBox('bx-check-circle', 'Nothing waits for you.', 'Chats a flow hands over, and replies to approve, show here.'));

        // the listings you sell: what is left, their chats and their own reply flow
        const STATUS_BADGE = { listed: 'bg-success', needs_you: 'bg-warning text-dark', failed: 'bg-danger', queued: 'bg-info text-white', posting: 'bg-info text-white', sold: 'bg-dark' };
        $('#fbmListings').html(d.listings.length ? d.listings.map((l) => '<li><span class="thumb">' + fbmImg(l.cover, '') + '</span>'
            + '<a class="main text-decoration-none" href="' + esc(U.listings) + '?edit=' + l.id + '"><b>' + esc(l.title) + '</b><small>' + esc(l.priceText)
            + (l.stock !== null ? ' · ' + (l.left > 0 ? num(l.left) + ' left' : 'none left') : '') + ' · ' + num(l.chats) + ' chat' + (l.chats === 1 ? '' : 's')
            + (l.expired ? ' · expired on Facebook' : '') + '</small></a>'
            + '<span class="side"><span class="badge ' + (STATUS_BADGE[l.status] || 'bg-secondary') + '">' + esc(l.statusText) + '</span><br>'
            + (l.flow ? '<a href="' + esc(l.flow.url) + '"><span class="fbm-onoff' + (l.flow.on ? ' is-on' : '') + '"></span> flow ' + (l.flow.on ? 'on' : 'off') + '</a>'
                : '<a href="' + esc(U.flows) + '?listing=' + l.id + '">Make its flow</a>') + '</span></li>').join('')
            : '<li class="d-block">' + emptyBox('bx-purchase-tag-alt', 'No listings yet.', 'Press "New listing", or let the manager bring in what is on Facebook.') + '</li>');

        // what runs by itself next (2026-12-24)
        $('#fbmJobs').html((s.jobs || []).map((j) => '<li class="' + (j.when ? '' : 'is-off') + '"><i class="bx ' + esc(j.icon) + '" aria-hidden="true"></i><div><b>' + esc(j.label) + '</b><small>' + esc(j.note || '') + '</small></div>'
            + '<span class="when' + (j.when && j.when.due ? ' is-due' : '') + '">' + (j.when ? esc(j.when.due ? 'Now' : j.when.at) : '<span class="text-secondary">-</span>') + '</span></li>').join(''));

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

    $('#fbmImportAgain').on('click', function () {
        fbmConfirm({ title: 'Check Facebook again?', text: 'The extension reads your Marketplace listings and your whole inbox again: new listings and chats come in, a listing sold on Facebook is marked sold here. It only reads; nothing is answered.', okText: 'Check again' })
            .then(function (ok) {
                if (!ok) { return; }
                const $b = $('#fbmImportAgain');
                busy($b, true, 'Asking');
                post(U.import).done((res) => { toastr.success(res.message, '', { timeOut: 8000 }); load(); })
                    .fail((xhr) => fail(xhr, 'Could not ask for it.')).always(() => busy($b, false));
            });
    });

    $('#fbmImportMore').on('click', '#fbmAnswerAll', function () {
        const n = state && state.import ? state.import.numbers.unanswered : 0;
        fbmConfirm({ title: 'Let a flow answer them?', text: 'The ' + n + ' chat' + (n === 1 ? '' : 's') + ' from before that end with the buyer\'s message go into their reply flow, a couple of minutes apart. Their messages may be days old: read some first in the Inbox (Not answered).', okText: 'Answer them' })
            .then(function (ok) {
                if (!ok) { return; }
                const $b = $('#fbmAnswerAll');
                busy($b, true, 'Starting');
                post(U.threadsStart).done((res) => { toastr.success(res.message, '', { timeOut: 9000 }); load(); })
                    .fail((xhr) => fail(xhr, 'Could not start them.')).always(() => { if ($b.closest('body').length) { busy($b, false); } });
            });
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
