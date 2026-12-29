@extends('layouts.master')

@section('title') Comments manager @endsection

@section('css')
@include('facebook.comments._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Comments manager @endslot
    @endcomponent

    <div class="fbc">
        @include('facebook.comments._top')

        @if ($installed)
            {{-- 2026-12-29 (the user: "AI automatically creates a taglish reply (based on me) and i can just approve it or edit the writeup and approve to comment it"):
                 the switch, the extension, the day's plan; then the comments by tab, each with the AI's reply to approve, edit, write again or skip --}}
            <div class="card">
                <div class="card-body">
                    <div class="fbc-hero">
                        <div class="fbc-dot" id="fbcDot" aria-hidden="true"><i class="bx bx-message-square-dots"></i></div>
                        <div>
                            <p class="fbc-headline" id="fbcHeadline">Loading…</p>
                            <div class="fbc-facts" id="fbcFacts"></div>
                        </div>
                        <div class="acts">
                            <div class="form-check form-switch form-switch-lg mb-0 me-1 d-flex align-items-center gap-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="fbcSwitch" disabled>
                                <label class="form-check-label fw-semibold text-dark" for="fbcSwitch">Read my comments and write replies</label>
                            </div>
                            <button type="button" class="btn btn-sm btn-light" id="fbcReadNow"><i class="bx bx-refresh me-1"></i>Read the comments now</button>
                        </div>
                    </div>
                    <div id="fbcBanners"></div>
                    <div id="fbcPlan"></div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                <div class="fbc-tabs" id="fbcTabs" role="tablist" aria-label="Comments by what happens next">
                                    @foreach (['review' => 'To approve', 'queued' => 'Replying', 'done' => 'Done', 'skipped' => 'Skipped'] as $k => $label)
                                        <button type="button" class="fbc-chip{{ $k === 'review' ? ' is-on' : '' }}" data-tab="{{ $k }}" role="tab" aria-selected="{{ $k === 'review' ? 'true' : 'false' }}">{{ $label }}<span class="n" data-n="{{ $k }}"></span></button>
                                    @endforeach
                                </div>
                                <div class="fbc-search"><i class="bx bx-search"></i><input type="search" class="form-control form-control-sm" id="fbcQ" placeholder="Search names and words" aria-label="Search the comments"></div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2 d-none" id="fbcBulk">
                                <small class="text-secondary me-auto" id="fbcBulkNote"></small>
                                <button type="button" class="btn btn-sm btn-success" id="fbcApproveAll"><i class="bx bx-check-double me-1"></i>Approve every reply shown</button>
                            </div>
                            <div id="fbcFocusBar" class="fbc-note d-none"><i class="bx bx-filter-alt me-1"></i>Showing one comment. <a href="#" id="fbcShowAll">Show them all</a></div>
                            <div id="fbcList" aria-live="polite"><div class="fbc-skel"></div><div class="fbc-skel"></div></div>
                            <div class="text-center d-none" id="fbcMoreWrap"><button type="button" class="btn btn-sm btn-light" id="fbcMore">Show more</button></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-brain text-primary me-1"></i>How the AI answers like you</h5>
                            <ul class="text-secondary small ps-3 mb-2">
                                <li>It reads the post first, then the comments around it, then the comment, and writes a short reply in easy Taglish.</li>
                                <li>It follows your own way of writing (Studio &gt; My writing). Every reply you change, or write yourself, is kept there with the comment it answered, so it sounds more like you each time.</li>
                                <li>Nothing goes to Facebook until you approve it. Approved replies go out one at a time at the day's pace, which the AI plans each morning from what your account did the days before.</li>
                            </ul>
                            <p class="small text-dark mb-0" id="fbcLearned"></p>
                            <p class="small text-secondary mt-2 mb-0">A slow pace lowers the risk of Facebook restricting the account; it does not remove it. A limit message from Facebook stops everything for two to four days.</p>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-history text-primary me-1"></i>What happened</h5>
                            <ul class="fbc-log" id="fbcLog"><li><i class="bx bx-loader-alt bx-spin"></i><span class="text-secondary">Loading…</span></li></ul>
                        </div>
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
@include('facebook.comments._helpers')
    const LOG_ICON = { read: 'bx-book-reader', replied: 'bx-check-circle', approved: 'bx-like', answered: 'bx-check', error: 'bx-error-circle', limit: 'bx-block', plan: 'bx-calendar-check', invite: 'bx-user-plus', on: 'bx-power-off' };
    const FOCUS = @json($focus);
    let tab = FOCUS ? FOCUS.tab : 'review';
    let focusId = FOCUS ? FOCUS.id : null;
    let page = 1;
    let items = [];
    let status = null;
    let qTimer = null;
    const tabOf = (st) => ({ new: 'review', context: 'review', drafting: 'review', review: 'review', queued: 'queued', replying: 'queued', unsure: 'queued', failed: 'queued', done: 'done', answered: 'done', skipped: 'skipped' }[st]);

    function renderStatus(s) {
        status = s;
        const on = s.enabled && !s.paused;
        $('#fbcDot').toggleClass('is-on', on).toggleClass('is-paused', !!s.paused);
        $('#fbcSwitch').prop('disabled', false).prop('checked', s.enabled);
        $('#fbcHeadline').text(s.paused ? 'Paused until ' + s.paused.until : !s.enabled ? 'The Comments manager is off' : s.counts.review ? s.counts.review + ' repl' + (s.counts.review === 1 ? 'y waits' : 'ies wait') + ' for your OK' : 'Nothing waits for your OK');
        const facts = [];
        facts.push('Works <b>' + esc(s.hours) + '</b> (Manila)' + (s.inHours ? '' : ', closed now'));
        if (s.read.at) facts.push('Read ' + esc(s.read.at) + (s.read.note ? ': ' + esc(s.read.note) : ''));
        else facts.push('Not read yet');
        if (s.read.asked) facts.push('<b>A read is asked for</b>');
        else if (s.enabled && s.read.next) facts.push('Next read around ' + esc(s.read.next));
        if (s.nextReply) facts.push('Next reply: <b>' + esc(s.nextReply) + '</b>');
        $('#fbcFacts').html(facts.map((f) => '<span>' + f + '</span>').join(''));
        $('#fbcBanners').html(fbcBanners(s, 'comments'));
        $('#fbcPlan').html(fbcPlan(s, 'comments'));
        Object.keys(s.counts).forEach((k) => $('[data-n="' + k + '"]').text(s.counts[k] ? num(s.counts[k]) : ''));
        $('#fbcLearned').html(s.learned ? '<i class="bx bx-pen text-primary me-1"></i><b>' + num(s.learned) + '</b> of your replies are in <a href="' + esc(U.writing) + '">My writing</a>.' : '<i class="bx bx-pen text-secondary me-1"></i>None of your own replies yet: change a reply before approving it and it is kept in <a href="' + esc(U.writing) + '">My writing</a>.');
    }

    function renderLog(log) {
        $('#fbcLog').html(log.length ? log.map((l) => '<li class="is-' + esc(l.kind) + '"><i class="bx ' + (LOG_ICON[l.kind] || 'bx-info-circle') + '"></i><span>' + esc(l.message) + '<small>' + esc(l.at) + '</small></span></li>').join('')
            : '<li><i class="bx bx-info-circle"></i><span class="text-secondary">Nothing yet.</span></li>');
    }

    function postHtml(it) {
        if (!it.post && !it.postUrl) return '';
        return '<div class="fbc-post" data-open title="Show the whole post">' + (it.post ? '<b>On your post' + (it.postAuthor ? ' (' + esc(it.postAuthor) + ')' : '') + ':</b> ' + esc(it.post) : '<b>On your post</b> (its words were not read)') + '</div>';
    }

    function commentHtml(it) {
        const name = it.author || 'Someone';
        return '<div class="fbc-who"><div class="fbc-av" aria-hidden="true">' + esc(initials(name)) + '</div><div class="flex-grow-1 min-w-0">'
            + '<div class="fbc-bubble"><div class="name">' + (it.authorUrl ? '<a class="text-dark" href="' + esc(it.authorUrl) + '" target="_blank" rel="noopener">' + esc(name) + '</a>' : esc(name)) + '</div>'
            + '<div class="text">' + (it.text ? esc(it.text) : '<i class="text-secondary">(a photo, sticker or GIF)</i>') + (it.text && it.media ? ' <i class="bx bx-image text-secondary" title="With a photo, sticker or GIF"></i>' : '') + '</div></div>'
            + '<div class="fbc-meta">' + (it.when ? '<span>' + esc(it.when) + '</span>' : '') + (it.found ? '<span>found ' + esc(it.found) + '</span>' : '')
            + (it.commentUrl ? '<a href="' + esc(it.commentUrl) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open on Facebook</a>' : '') + '</div></div></div>';
    }

    function replyHtml(it) {
        const s = it.status;
        if (['new', 'context', 'drafting'].includes(s)) {
            return '<div class="fbc-reply"><div class="text-secondary small"><i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(it.statusLabel) + '…</div>'
                + (it.error ? '<div class="fbc-err">' + esc(it.error) + '</div>' : '')
                + '<textarea class="form-control mt-2" rows="2" maxlength="2000" data-edit placeholder="Or write your own reply now"></textarea>'
                + '<div class="fbc-acts"><button type="button" class="btn btn-success" data-act="approve"><i class="bx bx-check me-1"></i>Approve my words</button>'
                + '<button type="button" class="btn btn-light text-danger" data-act="skip"><i class="bx bx-x me-1"></i>Skip</button></div></div>';
        }
        if (s === 'review') {
            return '<div class="fbc-reply">'
                + (it.aiSkip ? '<div class="fbc-advice"><i class="bx bx-error me-1"></i>The AI suggests skipping this one' + (it.aiWhy ? ': ' + esc(it.aiWhy) : '.') + '</div>' : '')
                + (it.error ? '<div class="fbc-err">' + esc(it.error) + '</div>' : '')
                + '<textarea class="form-control mt-2" rows="' + Math.min(6, Math.max(2, Math.ceil(String(it.draft || '').length / 70))) + '" maxlength="2000" data-edit placeholder="Write the reply">' + esc(it.draft || '') + '</textarea>'
                + '<div class="fbc-acts"><button type="button" class="btn btn-success" data-act="approve"><i class="bx bx-check me-1"></i>Approve</button>'
                + '<button type="button" class="btn btn-light" data-act="rewrite"><i class="bx bx-revision me-1"></i>Write again</button>'
                + '<button type="button" class="btn btn-light text-danger" data-act="skip"><i class="bx bx-x me-1"></i>Skip</button>'
                + '<span class="count" data-count></span></div>'
                + (!it.aiSkip && it.aiWhy ? '<small class="text-secondary d-block mt-1"><i class="bx bx-bot me-1"></i>' + esc(it.aiWhy) + '</small>' : '') + '</div>';
        }
        const sent = '<div class="sent">' + esc(it.reply || it.draft || '') + '</div>' + (it.edited ? ' <span class="badge bg-light text-dark ms-1" title="Kept in My writing">Your words</span>' : '');
        if (s === 'queued' || s === 'replying') {
            return '<div class="fbc-reply">' + sent + '<div class="fbc-acts"><span class="text-secondary small"><i class="bx ' + (s === 'replying' ? 'bx-loader-alt bx-spin' : 'bx-time') + ' me-1"></i>'
                + esc(s === 'replying' ? 'Being written on Facebook now' : 'Approved ' + (it.approved || '') + ', waits for its time' + (status && status.nextReply ? ' (next reply: ' + status.nextReply + ')' : '')) + '</span>'
                + (s === 'queued' ? '<button type="button" class="btn btn-light ms-auto" data-act="back"><i class="bx bx-undo me-1"></i>Back to To approve</button>' : '') + '</div>'
                + (it.error ? '<div class="fbc-err">' + esc(it.error) + '</div>' : '') + '</div>';
        }
        if (s === 'unsure' || s === 'failed') {
            return '<div class="fbc-reply">' + sent + '<div class="fbc-err">' + esc(it.error || (s === 'unsure' ? 'It may have gone: look under the comment on Facebook.' : 'It could not be written.')) + '</div>'
                + '<div class="fbc-acts">' + (s === 'unsure' ? '<button type="button" class="btn btn-success" data-act="there"><i class="bx bx-check me-1"></i>It is there</button>' : '')
                + '<button type="button" class="btn btn-light" data-act="retry"><i class="bx bx-redo me-1"></i>Try again</button>'
                + '<button type="button" class="btn btn-light" data-act="back"><i class="bx bx-edit me-1"></i>Change it</button>'
                + '<button type="button" class="btn btn-light text-danger" data-act="skip"><i class="bx bx-x me-1"></i>Skip</button></div></div>';
        }
        if (s === 'done' || s === 'answered') {
            return '<div class="fbc-reply">' + (s === 'answered' ? '<span class="text-secondary small"><i class="bx bx-check me-1"></i>You had answered it on Facebook.</span>' : sent
                + '<div class="fbc-meta mt-1"><span><i class="bx bx-check-circle text-success me-1"></i>Replied ' + esc(it.replied || '') + '</span>' + (it.replyUrl ? '<a href="' + esc(it.replyUrl) + '" target="_blank" rel="noopener">See it on Facebook</a>' : '') + '</div>') + '</div>';
        }
        // skipped
        return '<div class="fbc-reply">' + (it.error ? '<small class="text-secondary d-block">' + esc(it.error) + '</small>' : '') + (it.draft ? '<div class="sent opacity-75">' + esc(it.draft) + '</div>' : '')
            + '<div class="fbc-acts"><button type="button" class="btn btn-light" data-act="back"><i class="bx bx-undo me-1"></i>Bring it back</button></div></div>';
    }

    function cardHtml(it) {
        return '<article class="fbc-card' + (focusId === it.id ? ' is-focus' : '') + '" data-id="' + it.id + '">' + postHtml(it) + commentHtml(it) + replyHtml(it) + '</article>';
    }

    function render() {
        if (!items.length) {
            const q = String($('#fbcQ').val() || '').trim();
            const why = q ? ['bx-search', 'Nothing matches "' + q + '".', ''] : {
                review: ['bx-message-square-check', 'Nothing to approve.', status && status.enabled ? 'New comments on your posts show here with the AI\'s reply.' : 'Switch the Comments manager on: the comments on your posts are read and the AI writes a reply for each.'],
                queued: ['bx-time', 'No reply waits to go.', 'Approved replies wait here for their time.'],
                done: ['bx-check-circle', 'No reply written yet.', 'Replies written on Facebook show here.'],
                skipped: ['bx-x-circle', 'Nothing skipped.', ''],
            }[tab];
            $('#fbcList').html(emptyBox(why[0], why[1], why[2]));
        } else {
            $('#fbcList').html(items.map(cardHtml).join(''));
            $('#fbcList [data-edit]').each(function () { count($(this)); });
        }
        const withWords = items.filter((it) => it.status === 'review' && it.draft);
        $('#fbcBulk').toggleClass('d-none', tab !== 'review' || withWords.length < 2);
        $('#fbcBulkNote').text(withWords.length + ' replies shown with the AI\'s words. Read them first: each goes out as it is.');
    }

    function count($t) {
        const n = String($t.val() || '').length;
        $t.closest('.fbc-reply').find('[data-count]').text(n ? n + ' letters' : '');
    }

    function load(more) {
        if (!more) page = 1;
        const q = String($('#fbcQ').val() || '').trim();
        return $.get(U.data, Object.assign({ tab: tab, page: page }, q ? { q: q } : {}, focusId ? { id: focusId } : {})).done(function (r) {
            items = more ? items.concat(r.data.items) : r.data.items;
            renderStatus(r.data.status);
            renderLog(r.data.log);
            render();
            $('#fbcMoreWrap').toggleClass('d-none', !r.data.more || !!focusId);
            $('#fbcFocusBar').toggleClass('d-none', !focusId);
            if (focusId) {
                const el = document.querySelector('.fbc-card.is-focus');
                if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
        }).fail((x) => fail(x, 'Could not load the comments'));
    }

    function setTab(t) {
        tab = t;
        $('#fbcTabs [data-tab]').each(function () {
            const on = this.dataset.tab === tab;
            $(this).toggleClass('is-on', on).attr('aria-selected', on ? 'true' : 'false');
        });
    }

    $('#fbcTabs').on('click', '[data-tab]', function () {
        focusId = null;
        setTab(this.dataset.tab);
        load();
    });
    $('#fbcShowAll').on('click', function (e) {
        e.preventDefault();
        focusId = null;
        load();
    });
    $('#fbcQ').on('input', function () {
        clearTimeout(qTimer);
        qTimer = setTimeout(() => { focusId = null; load(); }, 350);
    });
    $('#fbcMore').on('click', function () {
        page++;
        load(true);
    });
    $('#fbcList').on('click', '[data-open]', function () {
        $(this).toggleClass('is-open');
    }).on('input', '[data-edit]', function () {
        count($(this));
    }).on('click', '[data-act]', async function () {
        const $btn = $(this);
        const $card = $btn.closest('.fbc-card');
        const id = Number($card.data('id'));
        const act = this.dataset.act;
        const data = { action: act, id: id };
        if (act === 'approve') {
            data.reply = String($card.find('[data-edit]').val() || '').trim();
            if (!data.reply) {
                $card.find('[data-edit]').trigger('focus');
                return toastr.warning('Write the reply first.');
            }
        }
        if (act === 'rewrite') {
            const note = await fbcConfirm({ title: 'Write it again?', text: 'The AI writes a new reply for this comment. You can tell it what to change.', okText: 'Write again',
                input: { label: 'A note for the AI (optional)', placeholder: 'e.g. shorter, answer the question about the price, more Tagalog' } });
            if (note === null) return;
            data.note = note;
        }
        if (act === 'there' && !(await fbcConfirm({ title: 'Is your reply there?', text: 'Mark it as replied only when you see your reply under the comment on Facebook.', okText: 'It is there' }))) return;
        busy($btn, true, act === 'approve' ? 'Approving' : '');
        post(U.action, data).done(function (r) {
            toastr.success(r.message);
            if (r.data && r.data.status) renderStatus(r.data.status);
            items = items.filter((it) => it.id !== id);
            if (r.data && r.data.item && tabOf(r.data.item.status) === tab) items.unshift(r.data.item);
            render();
            if (focusId) load();
        }).fail((x) => fail(x, 'It could not be done')).always(() => { if ($btn[0].isConnected) busy($btn, false); });
    });

    $('#fbcApproveAll').on('click', async function () {
        const ids = items.filter((it) => it.status === 'review' && it.draft).map((it) => it.id);
        if (!ids.length) return;
        if (!(await fbcConfirm({ title: 'Approve ' + ids.length + ' replies?', text: 'Each one goes out as the AI wrote it, one at a time at the day\'s pace. Changes you typed in the boxes are not kept: approve those one by one.', okText: 'Approve them' }))) return;
        const $btn = $(this);
        busy($btn, true, 'Approving');
        post(U.action, { action: 'approveAll', ids: ids }).done(function (r) {
            toastr.success(r.message);
            load();
        }).fail((x) => fail(x, 'They could not be approved')).always(() => busy($btn, false));
    });

    $('#fbcSwitch').on('change', function () {
        const $s = $(this).prop('disabled', true);
        post(U.action, { action: 'switch', what: 'enabled', on: $s.prop('checked') ? 1 : 0 }).done(function (r) {
            toastr.success(r.message);
            renderStatus(r.data.status);
        }).fail(function (x) {
            $s.prop('checked', !$s.prop('checked'));
            fail(x, 'It could not be switched');
        }).always(() => $s.prop('disabled', false));
    });
    $('#fbcReadNow').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Asking');
        post(U.action, { action: 'readNow' }).done(function (r) {
            toastr.success(r.message);
            load();
        }).fail((x) => fail(x, 'It could not be asked for')).always(() => busy($btn, false));
    });

    setTab(tab);
    load();
    // the page keeps itself up to date (new comments, the AI's replies, replies written)
    setInterval(function () {
        if (document.hidden || $('#fbcList textarea:focus').length || $('.modal.show').length) return;
        const typed = $('#fbcList [data-edit]').toArray().some((t) => {
            const it = items.find((x) => x.id === Number($(t).closest('.fbc-card').data('id')));
            return it && String(t.value || '') !== String(it.draft || '');
        });
        if (!typed && page === 1) load();
    }, 60000);
});
</script>
@endif
@endsection
