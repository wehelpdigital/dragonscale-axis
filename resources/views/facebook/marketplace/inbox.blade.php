@extends('layouts.master')

@section('title') Inbox · Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Inbox @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            <div class="fbm-inbox">
                <div class="card mb-0">
                    <div class="card-body p-2">
                        {{-- (2026-12-25, the user: "in the marketplace inbox can you have a button to recheck inbox manually") --}}
                        <div class="fbm-check mb-2" id="fbmCheck">
                            <small class="text-secondary" id="fbmCheckWhen" aria-live="polite"></small>
                            <button type="button" class="btn btn-sm btn-light" id="fbmCheckBtn" title="The extension reads your Marketplace inbox at its next step (about a minute), then the chats with something new"><i class="bx bx-refresh me-1" aria-hidden="true"></i>Check the inbox now</button>
                        </div>
                        <div class="fbm-chips p-1 mb-2" id="fbmShow" role="group" aria-label="Show">
                            {{-- (2026-12-24, the user: "there's no point in filtering needs you, to approve, done, and ignored so remove those"): what needs you shows on the chat itself --}}
                            <button type="button" class="fbm-chip is-on" data-show="open">Open<span class="n" data-count="open"></span></button>
                            <button type="button" class="fbm-chip" data-show="in_flow">In a flow<span class="n" data-count="in_flow"></span></button>
                            <button type="button" class="fbm-chip" data-show="all">All</button>
                            {{-- (2026-12-25, the user: "add option to not follow any inbox meaning to archive it since its not relevant anymore") --}}
                            <button type="button" class="fbm-chip" data-show="archived" title="Chats you archived: not followed any more (never read again or answered)"><i class="bx bx-archive me-1" aria-hidden="true"></i>Archived<span class="n" data-count="archived"></span></button>
                        </div>
                        <div id="fbmHeld"></div>
                        <input type="search" class="form-control form-control-sm mb-2" id="fbmSearch" placeholder="Search buyers, items, words" aria-label="Search the chats">
                        <div class="fbm-filters mb-2">
                            <div class="d-flex flex-wrap gap-1">
                                {{-- (2026-12-25) the chats behind the number in the top bar and the sidebar (FbmWaiting) --}}
                                <button type="button" class="fbm-toggle" id="fbmWaitingOnly" aria-pressed="false" title="Chats waiting for your answer: the buyer wrote last and no reply is on its way, handed to you, or a reply for your OK (the number in the top bar and the sidebar)"><i class="bx bx-bell" aria-hidden="true"></i>Waiting for you<span class="n" data-count="waiting"></span></button>
                                <button type="button" class="fbm-toggle" id="fbmUnread" aria-pressed="false" title="Chats with a message from the buyer you have not opened here yet"><i class="bx bx-envelope" aria-hidden="true"></i>Unread<span class="n" data-count="unread"></span></button>
                                <button type="button" class="fbm-toggle" id="fbmWrote" aria-pressed="false" title="Chats whose last message is the buyer's: they wait for an answer"><i class="bx bx-message-rounded-dots" aria-hidden="true"></i>Buyer wrote last<span class="n" data-count="wrote"></span></button>
                            </div>
                            <div class="d-flex gap-1 mt-1">
                                <label for="fbmItem" class="visually-hidden">Item</label>
                                <select class="form-select form-select-sm" id="fbmItem"><option value="">Every item</option></select>
                                <label for="fbmSort" class="visually-hidden">Order</label>
                                <select class="form-select form-select-sm fbm-sort" id="fbmSort"><option value="new">Newest first</option><option value="old">Oldest first</option></select>
                                <button type="button" class="fbm-toggle text-nowrap" id="fbmPickMode" aria-pressed="false" title="Pick chats to archive (or bring back) many at once"><i class="bx bx-check-square" aria-hidden="true"></i>Select</button>
                            </div>
                        </div>
                        <div id="fbmReading"></div>
                        <div id="fbmBulk"></div>
                        <div id="fbmPick"></div>
                        <div class="fbm-list" id="fbmList"></div>
                        <div class="d-flex justify-content-between align-items-center pt-2 small text-secondary" id="fbmPager"></div>
                    </div>
                </div>

                <div class="card mb-0">
                    <div class="card-body" id="fbmChat">
                        <div class="fbm-empty"><i class="bx bx-chat"></i><p class="text-dark mt-2 mb-1">Pick a chat.</p><small class="text-secondary">The extension reads your Marketplace inbox while the manager is on (Overview). Each chat shows here with what the flow did.</small></div>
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
    const LISTINGS = @json($listings->map(fn ($l) => ['id' => $l->id, 'title' => $l->title])->values());
    const params = new URLSearchParams(location.search);
    let show = params.get('show') || 'open';
    // (2026-12-24) the filters on top of the chips: unread here, the buyer wrote last, one item, the order
    const filt = { waiting: params.get('waiting') === '1', unread: params.get('unread') === '1', wrote: params.get('wrote') === '1' || show === 'unanswered', item: params.get('item') || '', sort: params.get('sort') === 'old' ? 'old' : 'new',
        // (2026-12-24) the chats a listing keeps with the AI until its flow shows them ("Show them")
        held: params.get('held') === '1' };
    if (show === 'unanswered') { show = 'open'; }
    if (!['open', 'in_flow', 'all', 'archived'].includes(show)) { show = 'open'; }
    // (2026-12-25) Select: the chats picked on the page, to archive (or bring back) at once
    let picking = false;
    let picked = new Set();
    let page = 1;
    let openId = parseInt(params.get('id') || '0', 10) || null;
    let chat = null;
    const RUN = { active: 'In the flow', waiting: 'Waiting for the buyer', done: 'The flow ended', stopped: 'Out of the flow' };
    const STATUS_BADGE = { open: 'bg-primary', needs_you: 'bg-danger', closed: 'bg-secondary', ignored: 'bg-light text-dark' };
    // (2026-12-24, the user: "when replying add option to reply images as well"): the photos picked for the reply to the open chat,
    // kept while the chat is drawn again: your own files (with their previews) and the listing's photos, by place
    let pick = { chat: null, files: [], urls: [], lp: [] };
    let lpOpen = false;
    const photoWord = (n) => n + ' photo' + (n === 1 ? '' : 's');
    function resetPick(id) {
        pick.urls.forEach((u) => URL.revokeObjectURL(u));
        pick = { chat: id, files: [], urls: [], lp: [] };
        lpOpen = false;
    }

    function row(t) {
        const badges = [];
        if (t.status === 'needs_you') { badges.push('<span class="badge bg-danger">Needs you</span>'); }
        if (t.review) { badges.push('<span class="badge bg-warning text-dark">' + t.review + ' to approve</span>'); }
        if (t.queued) { badges.push('<span class="badge bg-info text-white">' + t.queued + ' going</span>'); }
        if (t.label) { badges.push('<span class="badge bg-light text-dark">' + esc(t.label) + '</span>'); }
        if (t.status === 'ignored') { badges.push('<span class="badge bg-light text-dark">Ignored</span>'); }
        if (t.unanswered) { badges.push('<span class="badge bg-warning text-dark">Not answered</span>'); } else if (t.lastFrom === 'them' && ['open', 'needs_you'].includes(t.status) && !t.step) { badges.push('<span class="badge bg-light text-dark">Buyer wrote last</span>'); }
        if (t.reading) { badges.push('<span class="badge bg-info text-white">Being read</span>'); } else if (t.imported) { badges.push('<span class="badge bg-light text-dark">From before</span>'); }
        if (t.status === 'closed') { badges.push('<span class="badge bg-secondary">Done</span>'); }
        if (t.archived) { badges.push('<span class="badge bg-light text-dark"><i class="bx bx-archive me-1" aria-hidden="true"></i>Archived ' + esc(t.archived) + '</span>'); }
        if (t.archivedNew) { badges.push('<span class="badge bg-warning text-dark">Wrote again since</span>'); }
        if (t.rating) { badges.push('<span class="badge bg-light text-dark" title="The buyer\'s rating on Marketplace"><span class="fbm-rate">★ ' + esc(t.rating) + '</span>' + (t.ratings !== null && t.ratings !== undefined ? ' (' + num(t.ratings) + ')' : '') + '</span>'); }
        const flow = t.step ? (t.run === 'waiting' ? 'Waiting: ' : 'At: ') + t.step : t.outcome ? t.outcome : '';
        const line = t.why ? esc(t.why) : t.last ? esc(t.last) : t.snippet ? (t.fbLine ? '<i class="text-secondary">' + esc(t.snippet) + '</i>' : esc(t.snippet)) : '';
        const on = picked.has(t.id);
        return '<button type="button" class="fbm-chat-row' + (t.unseen ? ' is-unread' : '') + (t.id === openId && !picking ? ' is-open' : '') + (on ? ' is-picked' : '') + '" data-id="' + t.id + '"'
            + (picking ? ' aria-pressed="' + (on ? 'true' : 'false') + '"' : '') + '>'
            + '<div class="d-flex gap-2">' + (picking ? '<span class="fbm-pick-box" aria-hidden="true"><i class="bx bx-check"></i></span>' : '') + '<span class="fbm-avatar">' + esc(initials(t.buyer)) + '</span><div class="flex-grow-1 min-w-0" style="min-width:0">'
            + '<div class="d-flex justify-content-between gap-2"><span class="who">' + esc(t.buyer) + '</span><small class="text-secondary text-nowrap"' + (t.atFull ? ' title="' + esc(t.atFull) + '"' : '') + '>' + esc(t.at || '') + '</small></div>'
            + (t.about ? '<div class="line text-dark">' + esc(t.about) + '</div>' : '')
            + '<div class="line">' + line + '</div>'
            + (flow ? '<div class="line"><i class="bx bx-git-repo-forked"></i> ' + esc(flow) + '</div>' : '')
            + (badges.length ? '<div class="d-flex flex-wrap gap-1 mt-1">' + badges.join('') + '</div>' : '') + '</div></div></button>';
    }

    /** The filters as they are now, in the page's address too (a reload keeps them). */
    function filters() {
        const p = new URLSearchParams(location.search);
        p.set('show', show);
        ['waiting', 'unread', 'wrote', 'held'].forEach((k) => { if (filt[k]) { p.set(k, '1'); } else { p.delete(k); } });
        if (filt.item) { p.set('item', filt.item); } else { p.delete('item'); }
        if (filt.sort === 'old') { p.set('sort', 'old'); } else { p.delete('sort'); }
        history.replaceState(null, '', location.pathname + '?' + p.toString());
        $('#fbmWaitingOnly').toggleClass('is-on', filt.waiting).attr('aria-pressed', filt.waiting ? 'true' : 'false');
        $('#fbmUnread').toggleClass('is-on', filt.unread).attr('aria-pressed', filt.unread ? 'true' : 'false');
        $('#fbmWrote').toggleClass('is-on', filt.wrote).attr('aria-pressed', filt.wrote ? 'true' : 'false');
        $('#fbmSort').val(filt.sort);
        $('#fbmShow').toggleClass('fbm-loading', filt.held);
        return { show: filt.held ? 'all' : show, q: $('#fbmSearch').val(), page: page, waiting: filt.waiting ? 1 : 0, unread: filt.unread ? 1 : 0, wrote: filt.wrote ? 1 : 0, item: filt.item, sort: filt.sort, held: filt.held ? 1 : 0 };
    }

    function itemOptions(d) {
        const opts = ['<option value="">Every item</option>'].concat(d.items.map((i) => '<option value="' + i.id + '">' + esc(i.title) + ' (' + num(i.n) + ')</option>'));
        if (d.noItem) { opts.push('<option value="none">No item known (' + num(d.noItem) + ')</option>'); }
        if (filt.item && filt.item !== 'none' && !d.items.some((i) => String(i.id) === filt.item)) { opts.push('<option value="' + esc(filt.item) + '">That item (no chats)</option>'); }
        $('#fbmItem').html(opts.join('')).val(filt.item);
    }

    function loadList() {
        $('#fbmList').addClass('fbm-loading');
        $.get(U.inboxData, filters()).done(function (res) {
            const d = res.data;
            Object.keys(d.counts).forEach((k) => $('[data-count="' + k + '"]').text(d.counts[k] ? d.counts[k] : ''));
            // (2026-12-25) the number in the top bar and the sidebar, in step with what you just did here
            if (window.FbmWaiting && d.waiting) { window.FbmWaiting.render(d.waiting, true); }
            itemOptions(d);
            // (2026-12-24) the chats with the AI for now (their listing: "In my Inbox only when its flow shows them")
            $('#fbmHeld').html(filt.held
                ? '<div class="fbm-note small mb-2 fbm-held"><i class="bx bx-low-vision"></i><span class="flex-grow-1">With the AI: chats of listings that show here only once their flow says so (a "Show in my inbox" or "Hand over to me" step).</span><button type="button" class="btn btn-sm btn-light" id="fbmHeldOff">Back to the Inbox</button></div>'
                : d.counts.held ? '<div class="fbm-held px-1 mb-2"><i class="bx bx-low-vision"></i><span>' + num(d.counts.held) + ' chat' + (d.counts.held === 1 ? ' is' : 's are') + ' with the AI for now.</span><button type="button" class="btn btn-link btn-sm p-0" id="fbmHeldOn">Show them</button></div>' : '');
            drawCheck(d.check);
            const r = d.reading || {};
            $('#fbmReading').html(r.left ? '<div class="fbm-note small mb-2"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading your chats from Facebook: ' + num(Math.max(0, r.all - r.left)) + ' of ' + num(r.all)
                + ' read, ' + num(r.left) + ' to go (about a minute each). Until a chat is read it shows the line your Facebook inbox showed.</div>' : '');
            const fromBefore = filt.wrote && d.counts.unanswered;
            $('#fbmBulk').html(fromBefore ? '<div class="fbm-note small mb-2"><i class="bx bx-info-circle me-1"></i>' + num(d.counts.unanswered) + ' of your chats were there before the manager and end with the buyer\'s message. Answer one here, or '
                + '<button type="button" class="btn btn-sm btn-primary ms-1" id="fbmAnswerAll"><i class="bx bx-git-repo-forked me-1"></i>Let a flow answer them</button></div>' : '');
            pageIds = d.threads.map((t) => t.id);
            drawPick();
            const narrowed = filt.waiting || filt.unread || filt.wrote || filt.item || $('#fbmSearch').val();
            $('#fbmList').html(d.threads.length ? d.threads.map(row).join('') : emptyBox(filt.waiting ? 'bx-check-circle' : 'bx-chat', filt.waiting ? 'No chat is waiting for your answer.' : 'No chats here.', narrowed ? 'No chat matches these filters. Take one off to see more.'
                : filt.held ? 'No chat is with the AI right now.' : show === 'archived' ? 'Chats you archive show here. They are not followed any more: never read again or answered.' : show === 'open' ? 'Chats show once the extension has read your Marketplace inbox.' : ''));
            $('#fbmPager').html(d.pages > 1 ? '<button type="button" class="btn btn-sm btn-light" data-page="' + (d.page - 1) + '"' + (d.page <= 1 ? ' disabled' : '') + '>Previous</button>'
                + '<span>Page ' + d.page + ' of ' + d.pages + ' · ' + num(d.total) + ' chats</span>'
                + '<button type="button" class="btn btn-sm btn-light" data-page="' + (d.page + 1) + '"' + (d.page >= d.pages ? ' disabled' : '') + '>Next</button>'
                : (d.total ? '<span>' + num(d.total) + ' chat' + (d.total === 1 ? '' : 's') + '</span>' : ''));
        }).fail((xhr) => fail(xhr, 'Could not load the chats.')).always(() => $('#fbmList').removeClass('fbm-loading'));
    }

    /* (2026-12-25) "Check the inbox now": when the inbox was read; while a check is asked for or going, the list is fetched every 10 seconds */
    let check = null;
    let checkTimer = null;
    function drawCheck(c) {
        if (!c) { return; }
        const was = check;
        check = c;
        const $btn = $('#fbmCheckBtn');
        const waiting = c.asked || c.going;
        $('#fbmCheckWhen').text(c.going ? 'Reading your inbox on Facebook now…' : c.asked ? 'Waiting for the extension\'s next step…'
            : c.readAt ? 'Inbox read from Facebook ' + c.readAt : 'Not read from Facebook yet').attr('title', c.readAtFull || '');
        $btn.prop('disabled', waiting).html(waiting ? '<i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Checking'
            : '<i class="bx bx-refresh me-1" aria-hidden="true"></i>Check the inbox now');
        if (waiting && !checkTimer) {
            checkTimer = setInterval(function () { if (!document.hidden && !$('.modal.show').length) { loadList(); } }, 10000);
        } else if (!waiting && checkTimer) {
            clearInterval(checkTimer);
            checkTimer = null;
            if (was && (was.asked || was.going)) {
                toastr.success('Your inbox was read' + (c.readAt ? ' ' + c.readAt : '') + '.');
                if (openId && !$('#fbmReply').is(':focus')) { openChat(openId, true); }
            }
        }
    }
    $('#fbmCheckBtn').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Asking');
        post(U.inboxCheck, {}).done(function (res) {
            toastr.success(res.message, '', { timeOut: 8000 });
            busy($btn, false);
            drawCheck(res.data.check);
        }).fail(function (xhr) { busy($btn, false); fail(xhr, 'Could not ask for it.'); });
    });

    /* (2026-12-25) Select: pick chats on the page, then Archive them (or Bring them back, under Archived) */
    let pageIds = [];
    function drawPick() {
        $('#fbmPickMode').toggleClass('is-on', picking).attr('aria-pressed', picking ? 'true' : 'false');
        if (!picking) { $('#fbmPick').html(''); return; }
        const n = picked.size;
        const back = show === 'archived';
        $('#fbmPick').html('<div class="fbm-pickbar mb-2"><span class="text-dark small fw-semibold">' + (n ? num(n) + ' picked' : 'Tap the chats to pick them') + '</span>'
            + '<button type="button" class="btn btn-link btn-sm p-0" id="fbmPickAll">' + (pageIds.length && pageIds.every((id) => picked.has(id)) ? 'None on this page' : 'All on this page') + '</button>'
            + '<span class="flex-grow-1"></span>'
            + (back ? '<button type="button" class="btn btn-sm btn-primary" id="fbmPickGo" data-archive="0"' + (n ? '' : ' disabled') + '><i class="bx bx-undo me-1"></i>Bring back</button>'
                : '<button type="button" class="btn btn-sm btn-dark" id="fbmPickGo" data-archive="1"' + (n ? '' : ' disabled') + '><i class="bx bx-archive-in me-1"></i>Archive</button>')
            + '<button type="button" class="btn btn-sm btn-light" id="fbmPickOff">Cancel</button></div>');
    }
    function setPicking(on) {
        picking = on;
        picked = new Set();
        loadList();
    }
    $('#fbmPickMode').on('click', function () { setPicking(!picking); });
    $('#fbmPick').on('click', '#fbmPickOff', function () { setPicking(false); })
        .on('click', '#fbmPickAll', function () {
            const all = pageIds.length && pageIds.every((id) => picked.has(id));
            pageIds.forEach((id) => { if (all) { picked.delete(id); } else { picked.add(id); } });
            $('.fbm-chat-row').each(function () {
                const id = parseInt($(this).data('id'), 10);
                $(this).toggleClass('is-picked', picked.has(id)).attr('aria-pressed', picked.has(id) ? 'true' : 'false');
            });
            drawPick();
        })
        .on('click', '#fbmPickGo', function () {
            const $b = $(this);
            const archive = String($b.data('archive')) === '1';
            const ids = Array.from(picked);
            const go = function () {
                busy($b, true, archive ? 'Archiving' : 'Bringing back');
                post(U.threadsArchive, { ids: ids, archive: archive ? 1 : 0 }).done(function (res) {
                    toastr.success(res.message, '', { timeOut: 8000 });
                    if (chat && ids.includes(chat.id)) { openChat(chat.id, true); }
                    setPicking(false);
                }).fail(function (xhr) { busy($b, false); fail(xhr, 'Could not do that.'); });
            };
            if (!archive) { go(); return; }
            fbmConfirm({ title: 'Archive ' + num(ids.length) + ' chat' + (ids.length === 1 ? '' : 's') + '?',
                text: 'They leave your Inbox and are not followed any more: no flow answers them, they are never read from Facebook again and they do not count as waiting, even when the buyer writes. Inbox > Archived brings them back.',
                okText: 'Archive them' }).then(function (ok) { if (ok) { go(); } });
        });

    function bubble(m) {
        const cls = m.dir === 'in' ? 'in' : 'out' + ({ queued: ' is-waiting', sending: ' is-waiting', review: ' is-review', failed: ' is-bad', unsure: ' is-bad', cancelled: ' is-cancelled' }[m.status] || '');
        const who = m.dir === 'in' ? '' : ({ flow: 'The flow', admin: 'You (here)', facebook: 'You (on Facebook)' }[m.author] || '');
        const state = { queued: 'Goes' + (m.due ? ' at ' + m.due : ' soon'), sending: 'Sending now', review: 'Waits for your approval', failed: 'Not sent', unsure: 'May have gone (the chat is read again)', cancelled: 'Not sent', sent: 'Sent' }[m.status] || '';
        // (2026-12-24) the time Facebook gives each message; "before DS AXIS" only when it gave none
        const when = m.dir === 'in' || m.status === 'sent' ? (m.at ? esc(m.at) : m.imported ? 'before DS AXIS' : '') : esc(state);
        let meta = [m.dir === 'in' ? esc(chat.buyer) : esc(who), when].filter(Boolean).join(' · ');
        if (m.error) { meta += ' · <span class="text-danger">' + esc(m.error) + '</span>'; }
        const acts = [];
        if (m.status === 'review') {
            acts.push('<button type="button" class="btn btn-sm btn-warning text-dark" data-msg="approve" data-mid="' + m.id + '"><i class="bx bx-check me-1"></i>Approve</button>');
            acts.push('<button type="button" class="btn btn-sm btn-light" data-msg="edit" data-mid="' + m.id + '"><i class="bx bx-edit me-1"></i>Edit and send</button>');
        }
        if (['queued', 'review'].includes(m.status)) { acts.push('<button type="button" class="btn btn-sm btn-light" data-msg="cancel" data-mid="' + m.id + '">Do not send</button>'); }
        if (m.status === 'failed') { acts.push('<button type="button" class="btn btn-sm btn-light" data-msg="retry" data-mid="' + m.id + '"><i class="bx bx-revision me-1"></i>Try again</button>'); }
        // (2026-12-24) its photos, and a reply with photos waiting for the extension that sends them
        const photos = m.photos || [];
        if (m.status === 'queued' && photos.length && !chat.photosOk) {
            meta += ' · <span class="text-danger">waits for the Sharer extension ' + esc(chat.photoAgent) + ', which sends photos (download it again in Studio &gt; Settings)</span>';
        }
        const pics = photos.length ? '<div class="fbm-msg-pics' + (m.text ? '' : ' only') + '">' + photos.map((u, i) => '<a href="' + esc(u) + '" target="_blank" rel="noopener" title="Photo ' + (i + 1) + '">'
            + fbmImg(u, 'Photo ' + (i + 1)) + '</a>').join('') + '</div>' : '';
        return '<div class="fbm-msg ' + cls + (pics ? ' has-pics' : '') + '">' + pics + (pics ? (m.text ? '<span class="words">' + esc(m.text) + '</span>' : '') : esc(m.text)) + '</div><div class="fbm-msg-meta ' + (m.dir === 'in' ? 'in' : 'out') + '">' + meta
            + (acts.length ? '<div class="d-flex flex-wrap gap-1 justify-content-end mt-1">' + acts.join('') + '</div>' : '') + '</div>';
    }

    /** (2026-12-24) The reply's photos: what is picked (each with a ×), the listing's photos to tick, and a note when the extension is too old. */
    function drawAttach() {
        if (!chat || pick.chat !== chat.id) { return; }
        const lp = (chat.listing && chat.listing.photos) || [];
        const n = pick.files.length + pick.lp.length;
        $('#fbmAttach').html(pick.lp.map((i) => '<span class="fbm-tile" title="The listing\'s photo ' + (i + 1) + '">' + fbmImg(lp[i], 'The listing\'s photo ' + (i + 1))
                + '<button type="button" class="del" data-unlp="' + i + '" aria-label="Take this photo off"><i class="bx bx-x"></i></button></span>').join('')
            + pick.files.map((f, i) => '<span class="fbm-tile" title="' + esc(f.name) + '">' + fbmImg(pick.urls[i], f.name)
                + '<button type="button" class="del" data-unfile="' + i + '" aria-label="Take this photo off"><i class="bx bx-x"></i></button></span>').join('')
            + (n ? '<small class="text-secondary">' + photoWord(n) + ' go with the reply' + (chat.photosOk ? '' : '. <span class="text-danger">Photos are sent by the Sharer extension ' + esc(chat.photoAgent) + ': download it again (Studio &gt; Settings).</span>') + '</small>' : ''));
        $('#fbmLpick').html(lpOpen && lp.length ? '<div class="fbm-lpick"><div class="d-flex justify-content-between align-items-center mb-1"><small class="text-dark fw-semibold">The listing\'s photos: tap the ones to send</small>'
            + '<button type="button" class="btn-close" id="fbmLpClose" aria-label="Close"></button></div><div class="fbm-tiles">'
            + lp.map((u, i) => '<button type="button" class="fbm-tile' + (pick.lp.includes(i) ? ' is-on' : '') + '" data-lp="' + i + '" aria-pressed="' + (pick.lp.includes(i) ? 'true' : 'false') + '" title="Photo ' + (i + 1) + '">'
                + fbmImg(u, 'Photo ' + (i + 1)) + '<span class="chk"><i class="bx bx-check"></i></span></button>').join('') + '</div></div>' : '');
        $('#fbmLpBtn').toggleClass('active', lpOpen).attr('aria-pressed', lpOpen ? 'true' : 'false');
    }

    /** Your own photos for the reply (picked, dropped or pasted): JPG, PNG or WEBP, up to 10 MB, the reply's most in all. */
    function addFiles(list) {
        const max = (chat && chat.maxPhotos) || 10;
        let skipped = 0;
        Array.from(list || []).forEach(function (f) {
            if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 10 * 1024 * 1024) { skipped++; return; }
            if (pick.files.length + pick.lp.length >= max) { skipped++; return; }
            pick.files.push(f);
            pick.urls.push(URL.createObjectURL(f));
        });
        if (skipped) { toastr.warning(photoWord(skipped) + ' left out: photos must be JPG, PNG or WEBP of up to 10 MB, ' + max + ' in a reply at most.'); }
        drawAttach();
    }

    /** The item the chat is about: one of your listings (its photo, price and status), else what Facebook named, else not known yet. */
    function itemCard(d) {
        if (d.listing) {
            const l = d.listing;
            return '<div class="fbm-chat-item"><span class="ph" style="overflow:hidden">' + fbmImg(l.photo, '') + '</span>'
                + '<div class="flex-grow-1" style="min-width:0"><div class="small text-secondary">This chat is about</div><div class="t text-dark fw-semibold">' + esc(l.title) + '</div>'
                + '<div class="small text-secondary">' + esc(l.price) + ' · ' + esc(l.status) + (l.stock !== null && l.stock !== undefined ? ' · ' + (l.left > 0 ? num(l.left) + ' left' : '<span class="text-danger">none left</span>') : '') + '</div></div>'
                + '<div class="d-flex flex-wrap gap-1">' + (l.url ? '<a class="btn btn-sm btn-light" href="' + esc(l.url) + '" target="_blank" rel="noopener"><i class="bx bxl-facebook-circle me-1"></i>On Facebook</a>' : '')
                + '<a class="btn btn-sm btn-light" href="' + esc(l.edit) + '"><i class="bx bx-purchase-tag me-1"></i>In Listings</a></div></div>';
        }
        const rs = d.readState || {};
        return '<div class="fbm-chat-item"><span class="ph"><i class="bx bx-package" aria-hidden="true"></i></span><div class="flex-grow-1" style="min-width:0">'
            + (d.about ? '<div class="small text-secondary">This chat is about</div><div class="t text-dark fw-semibold">' + esc(d.about) + '</div><div class="small text-secondary">Not one of your listings in DS AXIS: pick yours under "This chat is about" below.</div>'
                : '<div class="t text-dark fw-semibold">Which item: not known yet</div><div class="small text-secondary">' + (rs.waiting || rs.aiReading ? 'It is read from the chat itself at its read.' : 'Facebook did not say. Pick it under "This chat is about" below.') + '</div>')
            + '</div></div>';
    }

    /** No message read yet: the chat's last line as the inbox shows it, and where its read is. */
    function noMessages(d) {
        const rs = d.readState || {};
        let html = '';
        if (d.snippet && d.fbLine) {
            html += '<div class="fbm-msg-meta in"><i class="bx bx-info-circle me-1"></i>Facebook\'s last line in your inbox: ' + esc(d.snippet) + (d.at ? ' · ' + esc(d.at) : '') + '</div>';
        } else if (d.snippet) {
            const ours = /^(you|ikaw)\s*:\s*/i.test(d.snippet);
            html += '<div class="fbm-msg ' + (ours ? 'out' : 'in') + '">' + esc(d.snippet.replace(/^(you|ikaw)\s*:\s*/i, '')) + '</div>'
                + '<div class="fbm-msg-meta ' + (ours ? 'out' : 'in') + '">' + (ours ? 'You' : esc(d.buyer)) + ' · the last message, as your Facebook inbox shows it' + (d.at ? ' · ' + esc(d.at) : '') + '</div>';
        }
        const again = ' <button type="button" class="btn btn-sm btn-light ms-1" data-act="read"><i class="bx bx-refresh me-1"></i>Read it again</button>';
        let note;
        if (rs.aiReading) {
            note = '<div class="fbm-note small"><i class="bx bx-loader-alt bx-spin me-1"></i>The chat was read, but its messages could not be picked out of the page: the AI is reading its words now (a minute or two).</div>';
        } else if (rs.waiting) {
            note = '<div class="fbm-note small"><i class="bx bx-loader-alt bx-spin me-1"></i>The whole chat is read at one of the extension\'s next steps'
                + (rs.ahead ? ' (' + num(rs.ahead) + ' chat' + (rs.ahead === 1 ? '' : 's') + ' before it, about a minute each)' : ' (it is next)') + '.'
                + (rs.error ? ' The last try did not work: ' + esc(rs.error) : '') + '</div>';
        } else if (rs.error) {
            note = '<div class="alert alert-warning py-2 text-dark small mb-0"><i class="bx bx-error me-1"></i>The chat could not be read: ' + esc(rs.error) + again + '</div>';
        } else if (rs.aiError) {
            note = '<div class="alert alert-warning py-2 text-dark small mb-0"><i class="bx bx-error me-1"></i>No message could be picked out of the chat, and the AI could not read its words (' + esc(rs.aiError) + ').' + again + '</div>';
        } else if (rs.seen) {
            note = '<div class="alert alert-warning py-2 text-dark small mb-0"><i class="bx bx-error me-1"></i>The chat was read, but no message was found in it'
                + ' (the extension saw ' + num(rs.seen.rows || 0) + ' rows and ' + num(rs.seen.blocks || 0) + ' blocks of words' + (rs.seen.where ? ', ' + esc(rs.seen.where) : '') + ').' + again + '</div>';
        } else {
            note = '<div class="fbm-note small"><i class="bx bx-message-dots me-1"></i>No messages read yet. They come at the next read of this chat.</div>';
        }
        return html + note;
    }

    /** (2026-12-24, the user: "have a link to the profile of that user as well as if other info is shown like rating and stuff in marketplace") */
    function buyerLine(d) {
        const b = d.buyer2 || {};
        const i = b.info || {};
        const chips = [];
        if (i.rating) { chips.push('<span class="badge bg-light text-dark" title="Their rating on Marketplace"><span class="fbm-rate">★ ' + esc(i.rating) + '</span>' + (i.ratings !== null && i.ratings !== undefined ? ' · ' + num(i.ratings) + ' rating' + (i.ratings === 1 ? '' : 's') : '') + '</span>'); }
        else if (i.ratings === 0) { chips.push('<span class="badge bg-light text-dark">No ratings yet</span>'); }
        if (i.joined) { chips.push('<span class="badge bg-light text-dark"><i class="bx bxl-facebook-circle me-1" aria-hidden="true"></i>Joined ' + esc(i.joined) + '</span>'); }
        if (i.lives) { chips.push('<span class="badge bg-light text-dark"><i class="bx bx-map me-1" aria-hidden="true"></i>' + esc(i.lives) + '</span>'); }
        if (i.respond) { chips.push('<span class="badge bg-light text-dark"><i class="bx bx-time-five me-1" aria-hidden="true"></i>' + esc(i.respond) + '</span>'); }
        (i.badges || []).forEach((x) => chips.push('<span class="badge bg-info text-white">' + esc(x) + '</span>'));
        const parts = [];
        if (b.profile) { parts.push('<a class="small" href="' + esc(b.profile) + '" target="_blank" rel="noopener"><i class="bx bx-user-circle me-1" aria-hidden="true"></i>Their profile</a>'); }
        if (b.waiting) { parts.push('<small class="text-secondary"><i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Their profile is read at one of the next steps</small>'); }
        else if (b.readAt) { parts.push('<small class="text-secondary" title="What their Marketplace profile showed">read ' + esc(b.readAt) + '</small>'); }
        if (b.profile) { parts.push('<button type="button" class="btn btn-link btn-sm p-0" data-act="buyer">' + (b.readAt ? 'Read it again' : 'Read it now') + '</button>'); }
        if (!parts.length && !chips.length) { return ''; }
        return '<div class="fbm-buyer">' + parts.join(' <span class="text-secondary">·</span> ') + chips.join('') + '</div>';
    }

    function renderChat(d) {
        chat = d;
        const flowLine = d.run && RUN[d.run] ? '<i class="bx bx-git-repo-forked"></i> ' + esc(RUN[d.run]) + (d.flow ? ': "' + esc(d.flow.name) + '"' : '') + (d.step ? ' · ' + esc(d.step) : '') + (d.next ? ' · next ' + esc(d.next) : '')
            + (['done', 'stopped'].includes(d.run) && d.outcome ? ' · ' + esc(d.outcome) : '')
            : '<i class="bx bx-git-repo-forked"></i> In no flow' + (d.wouldFlow ? ' (their next message goes to "' + esc(d.wouldFlow) + '")'
                : d.ownFlow ? ' (its listing\'s flow <a href="' + esc(d.ownFlow.url) + '">' + esc(d.ownFlow.name) + '</a> is off)'
                : d.makeFlow ? ' (its listing has no reply flow: <a href="' + esc(d.makeFlow) + '">make one</a>)' : ' (it is about none of your listings)');
        const listingOpts = '<option value="">No listing of mine</option>' + LISTINGS.map((l) => '<option value="' + l.id + '"' + (l.id === d.listingId ? ' selected' : '') + '>' + esc(l.title) + '</option>').join('');
        // (2026-12-24) a chat goes only to its listing's own flow
        const flowOpts = d.flowsOn.map((f) => '<li><button type="button" class="dropdown-item" data-act="start" data-flow="' + f.id + '">Put in "' + esc(f.name) + '"</button></li>').join('')
            || (d.makeFlow ? '<li><a class="dropdown-item" href="' + esc(d.makeFlow) + '"><i class="bx bx-plus me-1"></i>Make its listing\'s reply flow</a></li>'
                : d.ownFlow ? '<li><a class="dropdown-item" href="' + esc(d.ownFlow.url) + '"><i class="bx bx-power-off me-1"></i>Its flow is off: open it</a></li>' : '');
        const menu = [
            d.status === 'needs_you' || d.yours || ['done', 'stopped'].includes(d.run) ? '<li><button type="button" class="dropdown-item" data-act="handback"><i class="bx bx-undo me-1"></i>Back to the flow (from their next message)</button></li>' : '',
            flowOpts && !['active', 'waiting'].includes(d.run) ? '<li><h6 class="dropdown-header">Answer now with a flow</h6></li>' + flowOpts : '',
            ['active', 'waiting'].includes(d.run) ? '<li><button type="button" class="dropdown-item" data-act="stop"><i class="bx bx-stop-circle me-1"></i>Take out of the flow</button></li>' : '',
            '<li><hr class="dropdown-divider"></li>',
            '<li><button type="button" class="dropdown-item" data-act="read"><i class="bx bx-refresh me-1"></i>Read the chat again</button></li>',
            '<li><button type="button" class="dropdown-item" data-act="label"><i class="bx bx-purchase-tag me-1"></i>Label…</button></li>',
            d.status !== 'closed' ? '<li><button type="button" class="dropdown-item" data-act="close"><i class="bx bx-check me-1"></i>Done</button></li>' : '<li><button type="button" class="dropdown-item" data-act="reopen">Open again</button></li>',
            d.status !== 'ignored' ? '<li><button type="button" class="dropdown-item text-danger" data-act="ignore"><i class="bx bx-block me-1"></i>Ignore (no flow answers it)</button></li>' : '<li><button type="button" class="dropdown-item" data-act="reopen">Stop ignoring</button></li>',
            // (2026-12-25) not relevant any more: out of the Inbox, not followed
            d.archived ? '<li><button type="button" class="dropdown-item" data-act="unarchive"><i class="bx bx-undo me-1"></i>Bring back to the Inbox</button></li>'
                : '<li><button type="button" class="dropdown-item" data-act="archive"><i class="bx bx-archive-in me-1"></i>Archive (not followed any more)</button></li>'
        ].join('');
        $('#fbmChat').html(
            '<div class="d-flex flex-wrap gap-2 align-items-start justify-content-between border-bottom pb-2 mb-2">'
            + '<div class="d-flex gap-2 align-items-center"><span class="fbm-avatar">' + esc(initials(d.buyer)) + '</span><div>'
            + '<div class="text-dark fw-semibold">' + (d.buyer2 && d.buyer2.profile ? '<a class="text-dark" href="' + esc(d.buyer2.profile) + '" target="_blank" rel="noopener" title="Their Facebook profile">' + esc(d.buyer) + '</a>' : esc(d.buyer)) + ' <span class="badge ' + (STATUS_BADGE[d.status] || 'bg-secondary') + ' align-middle">' + esc(d.statusText) + '</span>' + (d.label ? ' <span class="badge bg-light text-dark align-middle">' + esc(d.label) + '</span>' : '') + '</div>'
            + '<div class="small text-secondary">' + (d.atAgo ? '<span title="' + esc(d.at || '') + '">Last message ' + esc(d.atAgo) + '</span>' : (d.about ? esc(d.about) : '')) + '</div>'
            + buyerLine(d) + '</div></div>'
            + '<div class="d-flex gap-2">' + (d.url ? '<a class="btn btn-sm btn-light" href="' + esc(d.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Facebook</a>' : '')
            + '<div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">Chat</button><ul class="dropdown-menu dropdown-menu-end">' + menu + '</ul></div></div></div>'
            + itemCard(d)
            + (d.archived ? '<div class="fbm-note small mb-2 fbm-held"><i class="bx bx-archive"></i><span class="flex-grow-1"><strong>Archived ' + esc(d.archived) + '.</strong> Not followed any more: it is never read from Facebook again, answered or counted as waiting.'
                + (d.archivedNew ? ' <span class="text-danger">The buyer wrote again ' + esc(d.archivedNew) + ' (not read).</span>' : '') + '</span><button type="button" class="btn btn-sm btn-light" data-act="unarchive"><i class="bx bx-undo me-1"></i>Bring back</button></div>' : '')
            + (d.held ? '<div class="fbm-note small mb-2 fbm-held"><i class="bx bx-low-vision"></i><span class="flex-grow-1">With the AI: this chat shows in your Inbox once its flow says so.</span><button type="button" class="btn btn-sm btn-light" data-act="show">Show it in my Inbox now</button></div>' : '')
            + (d.status === 'needs_you' ? '<div class="alert alert-danger py-2 text-dark mb-2"><i class="bx bx-user-voice me-1"></i><strong>Needs you:</strong> ' + esc(d.why || 'handed to you') + '</div>' : '')
            // (2026-12-26) you answered it: yours until you give it back
            + (d.yours && d.status === 'open' ? '<div class="fbm-note small mb-2"><i class="bx bx-user-check me-1" aria-hidden="true"></i><strong>Yours:</strong> you answered this chat, so no flow answers it. If they write again it shows as Needs you. Chat &gt; Back to the flow gives it back.</div>' : '')
            + (d.unanswered ? '<div class="alert alert-warning py-2 text-dark mb-2"><i class="bx bx-message-error me-1"></i><strong>Not answered yet.</strong> This chat was there before the manager (brought in ' + esc(d.importedAt || '') + ') and ends with the buyer\'s message. Answer below, or put it in a flow (Chat menu).</div>' : '')
            + '<div class="small text-secondary mb-2">' + flowLine + (d.readAt ? ' · read ' + esc(d.readAt) : '') + (d.needsRead ? ' · <span class="text-primary">read again at the next step</span>' : '') + '</div>'
            + '<div class="fbm-msgs" id="fbmMsgs">' + (d.messages.length ? d.messages.map(bubble).join('')
                + (d.readState && d.readState.byAi ? '<div class="fbm-msg-meta in"><i class="bx bx-bot me-1"></i>Read by the AI from the chat\'s words.</div>' : '') : noMessages(d)) + '</div>'
            + '<form class="mt-2" id="fbmReplyForm"><div id="fbmLpick"></div><div class="fbm-attach" id="fbmAttach"></div><label for="fbmReply" class="visually-hidden">Your reply</label><div class="d-flex gap-2 align-items-end">'
            // (2026-12-24) photos: from your computer (or pasted), and the listing's
            + '<div class="fbm-reply-tools"><input type="file" id="fbmFiles" class="d-none" accept="image/jpeg,image/png,image/webp" multiple>'
            + '<button type="button" class="btn btn-light btn-sm" id="fbmAddPhotos" title="Add photos"><i class="bx bx-image-add"></i><span class="visually-hidden">Add photos</span></button>'
            + (d.listing && (d.listing.photos || []).length ? '<button type="button" class="btn btn-light btn-sm" id="fbmLpBtn" aria-pressed="false" title="The listing\'s photos"><i class="bx bx-images"></i><span class="visually-hidden">The listing\'s photos</span></button>' : '')
            + '</div>'
            + '<textarea class="form-control" id="fbmReply" rows="2" maxlength="1000" placeholder="Write a reply, add photos, or both: the extension sends it in this chat (the flow then leaves the chat to you)"></textarea>'
            + '<button type="submit" class="btn btn-primary" id="fbmSend"><i class="bx bx-send"></i><span class="visually-hidden">Send</span></button></div></form>'
            + '<div class="row g-2 mt-2 align-items-end"><div class="col-md-7"><label for="fbmListing" class="form-label small text-dark mb-1">This chat is about</label><select class="form-select form-select-sm" id="fbmListing">' + listingOpts + '</select></div></div>'
            + '<details class="mt-3"><summary class="text-dark small fw-semibold">What the flow did (' + d.trail.length + ')</summary><div class="fbm-trail mt-2">'
            + (d.trail.length ? d.trail.map((e) => '<div>' + esc(e.text) + '<span>' + esc(e.at) + (e.step ? ' · ' + esc(e.step) : '') + '</span></div>').join('') : '<p class="small text-secondary mb-0">Nothing yet.</p>') + '</div></details>'
        );
        const box = document.getElementById('fbmMsgs');
        if (box) { box.scrollTop = box.scrollHeight; }
        if (pick.chat !== d.id) { resetPick(d.id); }
        drawAttach();
    }

    function openChat(id, quiet) {
        openId = id;
        const $row = $('.fbm-chat-row[data-id="' + id + '"]');
        if ($row.hasClass('is-unread')) {   // opened here: one fewer unread
            const $n = $('[data-count="unread"]');
            const n = parseInt($n.text(), 10) || 0;
            $n.text(n > 1 ? n - 1 : '');
        }
        $('.fbm-chat-row').removeClass('is-open').filter('[data-id="' + id + '"]').addClass('is-open').removeClass('is-unread');
        if (!quiet) { $('#fbmChat').addClass('fbm-loading'); }
        $.get(U.thread, { id: id }).done((res) => {
            const typed = $('#fbmReply').val();
            renderChat(res.data);
            if (quiet && typed) { $('#fbmReply').val(typed); }
        }).fail((xhr) => fail(xhr, 'Could not open the chat.')).always(() => $('#fbmChat').removeClass('fbm-loading'));
        const p = new URLSearchParams(location.search);
        p.set('id', id);
        history.replaceState(null, '', location.pathname + '?' + p.toString());
    }

    function act(action, extra, $btn) {
        if ($btn) { busy($btn, true, ''); }
        return post(U.threadAction, Object.assign({ id: chat.id, action: action }, extra || {})).done(function (res) {
            toastr.success(res.message, '', { timeOut: 7000 });
            renderChat(res.data);
            loadList();
        }).fail((xhr) => fail(xhr, 'Could not do that.')).always(() => { if ($btn && $btn.closest('body').length) { busy($btn, false); } });
    }

    $('#fbmList').on('click', '.fbm-chat-row', function () {
        const id = parseInt($(this).data('id'), 10);
        if (picking) {
            if (picked.has(id)) { picked.delete(id); } else { picked.add(id); }
            $(this).toggleClass('is-picked', picked.has(id)).attr('aria-pressed', picked.has(id) ? 'true' : 'false');
            drawPick();
            return;
        }
        openChat(id);
    });
    $('#fbmBulk').on('click', '#fbmAnswerAll', function () {
        fbmConfirm({ title: 'Let a flow answer them?', text: 'These chats from before go into their reply flow, a couple of minutes apart. Their messages may be days old: read some first.', okText: 'Answer them' })
            .then(function (ok) {
                if (!ok) { return; }
                const $b = $('#fbmAnswerAll');
                busy($b, true, 'Starting');
                post(U.threadsStart).done((res) => { toastr.success(res.message, '', { timeOut: 9000 }); loadList(); })
                    .fail((xhr) => fail(xhr, 'Could not start them.')).always(() => { if ($b.closest('body').length) { busy($b, false); } });
            });
    });
    $('#fbmPager').on('click', '[data-page]', function () { page = parseInt($(this).data('page'), 10) || 1; loadList(); });
    $('#fbmShow').on('click', '[data-show]', function () {
        show = String($(this).data('show'));
        filt.held = false;
        picked = new Set();
        page = 1;
        $('#fbmShow .fbm-chip').removeClass('is-on');
        $(this).addClass('is-on');
        loadList();
    });
    $('#fbmShow .fbm-chip').removeClass('is-on').filter('[data-show="' + show + '"]').addClass('is-on');
    $('#fbmWaitingOnly').on('click', function () { filt.waiting = !filt.waiting; page = 1; loadList(); });
    $('#fbmUnread').on('click', function () { filt.unread = !filt.unread; page = 1; loadList(); });
    $('#fbmHeld').on('click', '#fbmHeldOn', function () { filt.held = true; page = 1; loadList(); }).on('click', '#fbmHeldOff', function () { filt.held = false; page = 1; loadList(); });
    $('#fbmWrote').on('click', function () { filt.wrote = !filt.wrote; page = 1; loadList(); });
    $('#fbmItem').on('change', function () { filt.item = String($(this).val() || ''); page = 1; loadList(); });
    $('#fbmSort').on('change', function () { filt.sort = $(this).val() === 'old' ? 'old' : 'new'; page = 1; loadList(); });
    let searchTimer = null;
    $('#fbmSearch').on('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(() => { page = 1; loadList(); }, 350); });

    $('#fbmChat').on('submit', '#fbmReplyForm', function (e) {
        e.preventDefault();
        const text = $('#fbmReply').val().trim();
        const n = pick.files.length + pick.lp.length;
        if (!text && !n) { toastr.warning('Type the message or add a photo first.'); return; }
        if (!n) { act('reply', { text: text }, $('#fbmSend')); return; }
        // (2026-12-24) with photos: sent as a form with the files
        const fd = new FormData();
        fd.append('id', chat.id);
        fd.append('action', 'reply');
        fd.append('text', text);
        pick.files.forEach((f) => fd.append('photos[]', f, f.name));
        pick.lp.forEach((i) => fd.append('listingPhotos[]', i));
        const $btn = $('#fbmSend');
        busy($btn, true, '');
        $.ajax({ url: U.threadAction, type: 'POST', data: fd, processData: false, contentType: false }).done(function (res) {
            toastr.success(res.message, '', { timeOut: 8000 });
            resetPick(chat.id);
            renderChat(res.data);
            loadList();
        }).fail((xhr) => fail(xhr, 'Could not send it.')).always(() => { if ($btn.closest('body').length) { busy($btn, false); } });
    }).on('click', '#fbmAddPhotos', function () { $('#fbmFiles').trigger('click'); })
    .on('change', '#fbmFiles', function () { addFiles(this.files); this.value = ''; })
    .on('paste', '#fbmReply', function (e) {
        const files = Array.from(((e.originalEvent || e).clipboardData || {}).files || []).filter((f) => /^image\//.test(f.type));
        if (files.length) { e.preventDefault(); addFiles(files); }
    }).on('dragover', '#fbmReplyForm', function (e) { e.preventDefault(); })
    .on('drop', '#fbmReplyForm', function (e) {
        const files = Array.from(((e.originalEvent || e).dataTransfer || {}).files || []);
        if (files.length) { e.preventDefault(); addFiles(files); }
    }).on('click', '#fbmLpBtn', function () { lpOpen = !lpOpen; drawAttach(); })
    .on('click', '#fbmLpClose', function () { lpOpen = false; drawAttach(); })
    .on('click', '[data-lp]', function () {
        const i = parseInt($(this).data('lp'), 10);
        const at = pick.lp.indexOf(i);
        if (at >= 0) { pick.lp.splice(at, 1); } else if (pick.files.length + pick.lp.length < ((chat && chat.maxPhotos) || 10)) { pick.lp.push(i); } else { toastr.warning('A reply carries at most ' + ((chat && chat.maxPhotos) || 10) + ' photos.'); }
        drawAttach();
    }).on('click', '[data-unlp]', function () {
        pick.lp = pick.lp.filter((x) => x !== parseInt($(this).data('unlp'), 10));
        drawAttach();
    }).on('click', '[data-unfile]', function () {
        const i = parseInt($(this).data('unfile'), 10);
        URL.revokeObjectURL(pick.urls[i]);
        pick.files.splice(i, 1);
        pick.urls.splice(i, 1);
        drawAttach();
    }).on('click', '[data-msg]', function () {
        const what = $(this).data('msg');
        const mid = $(this).data('mid');
        const m = chat.messages.find((x) => x.id === mid);
        if (what === 'edit') {
            fbmConfirm({ title: 'Edit the reply, then send it', text: 'It goes in the chat with ' + chat.buyer + ' at the extension\'s next step.', okText: 'Send',
                input: { label: 'The reply', value: m ? m.text : '' } }).then((text) => { if (text !== null && text.trim()) { act('approve', { messageId: mid, text: text.trim() }); } });
            return;
        }
        act(what, { messageId: mid }, $(this));
    }).on('click', '[data-act]', function () {
        const a = $(this).data('act');
        if (a === 'label') {
            fbmConfirm({ title: 'Label this chat', text: 'A word or two you can find it by (empty to take it off).', okText: 'Save', input: { label: 'Label', value: chat.label || '', placeholder: 'e.g. Paid' } })
                .then((v) => { if (v !== null) { act('label', { label: v }); } });
            return;
        }
        if (a === 'ignore') {
            fbmConfirm({ title: 'Ignore this chat?', text: 'No flow answers ' + chat.buyer + ', even when they write again. You can stop ignoring it later.', okText: 'Ignore', danger: true })
                .then((ok) => { if (ok) { act('ignore'); } });
            return;
        }
        act(a, a === 'start' ? { flowId: $(this).data('flow') } : {});
    }).on('change', '#fbmListing', function () { act('listing', { listingId: $(this).val() }); });

    loadList();
    if (openId) { openChat(openId); }
    setInterval(function () {
        if (document.hidden || $('.modal.show').length) { return; }
        loadList();
        if (openId && !$('#fbmReply').is(':focus')) { openChat(openId, true); }
    }, 45000);
});
</script>
@endif
@endsection
