{{--
    The script of _engage-list: the comment flow's comments and answers (tabs, approve, comment now, write with AI,
    skip, check replies now, "Check posts now"). Included inside a page's $(document).ready after _script-helpers.
    $tabs (optional): [[key, label], ...]; the first is shown first. $hasAi (bool).
    Triggers li:engage-counts on document with the tabs' numbers after each load.
--}}
@php
    $engageTabs = $tabs ?? [['review', 'Needs your OK'], ['queued', 'Queued'], ['commented', 'Commented'], ['replies', 'Replies to you'], ['other', 'Skipped / failed']];
@endphp
    (function () {
        if (!$('#liList').length) { return; }
        const U = {
            data: @json(route('linkedin-flows.comments-data')),
            action: @json(route('linkedin-flows.comments-action')),
            replyAction: @json(route('linkedin-flows.comments-reply-action')),
            checkReplies: @json(route('linkedin-flows.comments-check-replies')),
            checkNow: @json(route('linkedin-flows.comments-check-now')),
            checkStop: @json(route('linkedin-flows.comments-check-stop'))
        };
        const HAS_AI = @json((bool) ($hasAi ?? false));
        const MAX = 1250;
        const TABS = @json($engageTabs);
        let tab = TABS[0][0];
        let rows = [];

        // ------------------------------------------------------------------
        // The comments
        // ------------------------------------------------------------------

        function tabChips(counts) {
            counts = counts || {};
            $('#liTabs').html(TABS.map(([key, label]) => {
                const n = counts[key] || 0;
                const hot = (key === 'review' && n > 0) || (key === 'replies' && (counts.repliesHeld || 0) > 0);
                return '<button type="button" class="chip' + (tab === key ? ' is-on' : '') + (hot ? ' is-hot' : '') + '" data-tab="' + esc(key) + '">' + esc(label) + ' <span class="n">' + esc(num(n)) + '</span></button>';
            }).join(''));
        }

        function card(e) {
            const head = '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
                + '<div class="min-w-0">'
                +   '<h6>' + esc(e.authorName) + '</h6>'
                +   (e.authorHeadline ? '<div class="meta text-truncate" style="max-width: 36rem;">' + esc(e.authorHeadline) + '</div>' : '')
                +   '<div class="meta">' + (e.contact ? 'Your connection · ' : (e.campaign ? 'Flow: ' + esc(e.campaign) + ' · ' : '')) + (e.posted ? 'Posted ' + esc(e.posted) : 'Post date unknown')
                +     (e.postUrl ? ' · <a href="' + esc(e.postUrl) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '') + '</div>'
                + '</div>'
                + '<div class="text-end">' + badge(e.statusBadge, e.statusLabel) + '</div>'
                + '</div>';
            const long = String(e.postText || '').length > 420 || String(e.postText || '').split('\n').length > 6;
            const quote = '<div class="quote' + (long ? ' clamp' : '') + '" data-quote="' + esc(e.id) + '">' + esc(e.postText || '') + '</div>'
                + (long ? '<a href="#" class="small" data-more="' + esc(e.id) + '">Show more</a>' : '');
            const notes = (e.statusNote ? '<div class="meta mt-2"><i class="bx bx-info-circle me-1"></i>' + esc(e.statusNote) + '</div>' : '')
                + (e.lastError ? '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1"></i>' + esc(e.lastError) + '</div>' : '');

            let body = '';
            if (e.status === 'commented') {
                const replies = e.replyCount > 0 ? num(e.replyCount) + (e.replyCount === 1 ? ' reply' : ' replies') + ' under it' : 'No replies yet';
                const looked = e.repliesChecked ? ' · looked ' + esc(e.repliesChecked) : '';
                const next = e.repliesNext ? ' · next look around ' + esc(e.repliesNext) : (e.repliesChecked ? ' · no longer watched' : '');
                body = '<div class="meta mt-2 mb-1">Commented' + (e.commented ? ' ' + esc(e.commented) : '') + (e.liked ? ' ' + badge('bg-info text-white', 'Liked') : '') + '</div>'
                    + '<div class="reply">' + esc(e.commentText || '') + '</div>'
                    + '<div class="d-flex flex-wrap align-items-center gap-2 mt-2">'
                    +   '<span class="meta"><i class="bx bx-message-rounded-dots me-1"></i>' + esc(replies) + looked + next + '</span>'
                    +   '<button type="button" class="btn btn-sm btn-outline-primary" data-check-replies="' + esc(e.id) + '" title="Look under your comment for replies at the extension\'s next step"><i class="bx bx-search-alt me-1"></i>Check replies now</button>'
                    + '</div>';
            } else if (e.editable) {
                body = '<div class="d-flex justify-content-between align-items-end mt-3">'
                    +   '<label class="form-label text-dark small mb-1" for="c' + esc(e.id) + '">Your comment</label>'
                    +   '<span class="counter" data-counter="' + esc(e.id) + '"></span>'
                    + '</div>'
                    + '<textarea class="form-control mb-2" id="c' + esc(e.id) + '" rows="3" maxlength="' + MAX + '" data-text="' + esc(e.id) + '" placeholder="'
                    +   (e.commentText ? '' : (awaitsAi(e) ? 'The AI is writing this comment…' : 'Write a comment about what they posted…')) + '">' + esc(e.commentText || '') + '</textarea>'
                    + '<div class="meta mb-2 d-none" data-writing="' + esc(e.id) + '"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is writing this comment from their post…</div>'
                    + '<div class="small text-danger mb-2 d-none" data-autoerr="' + esc(e.id) + '"></div>'
                    + '<div class="d-flex flex-wrap align-items-center gap-2">'
                    +   '<button type="button" class="btn btn-sm btn-success" data-approve="' + esc(e.id) + '"><i class="bx bx-check me-1"></i>' + (e.status === 'queued' ? 'Save' : 'Approve') + '</button>'
                    +   '<button type="button" class="btn btn-sm btn-primary" data-now="' + esc(e.id) + '" title="Post this comment at the extension\'s next step, whatever the hours and today\'s plan"><i class="bx bx-send me-1"></i>Comment now</button>'
                    +   '<button type="button" class="btn btn-sm btn-outline-primary" data-draft="' + esc(e.id) + '"' + (HAS_AI ? '' : ' disabled title="Set up the AI in Settings first"') + '><i class="bx bx-bot me-1"></i>Write with AI</button>'
                    +   (e.status !== 'skipped' ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-skip="' + esc(e.id) + '">Skip</button>' : '')
                    +   '<div class="form-check ms-sm-2 mb-0"><input class="form-check-input" type="checkbox" id="l' + esc(e.id) + '" data-like="' + esc(e.id) + '"' + (e.likeIt ? ' checked' : '') + '>'
                    +     '<label class="form-check-label small text-dark" for="l' + esc(e.id) + '">Like the post too</label></div>'
                    + '</div>'
                    + (e.status === 'queued' ? '<div class="meta mt-2"><i class="bx bx-time-five me-1"></i>Goes out at one of today\'s planned times.</div>' : '');
            }
            return '<div class="item" data-engagement="' + esc(e.id) + '">' + head + quote + notes + body + '</div>';
        }

        // A reply someone wrote under one of your comments, and your answer to it.
        function replyCard(r) {
            const key = 'r' + r.id;
            const head = '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
                + '<div class="min-w-0">'
                +   '<h6>' + esc(r.authorName) + ' <span class="meta fw-normal">replied to your comment on ' + esc(r.postAuthor) + '\'s post</span></h6>'
                +   (r.authorHeadline ? '<div class="meta text-truncate" style="max-width: 36rem;">' + esc(r.authorHeadline) + '</div>' : '')
                +   '<div class="meta">' + (r.written ? 'Written ' + esc(r.written) : (r.found ? 'Found ' + esc(r.found) : ''))
                +     (r.link ? ' · <a href="' + esc(r.link) + '" target="_blank" rel="noopener">Open on LinkedIn <i class="bx bx-link-external"></i></a>' : '') + '</div>'
                + '</div>'
                + '<div class="text-end">' + badge(r.statusBadge, r.statusLabel) + '</div>'
                + '</div>';
            const mine = r.myComment
                ? '<div class="meta mb-1">Your comment</div><div class="quote clamp mb-2" style="max-height: 4.6rem;">' + esc(r.myComment) + '</div>' : '';
            const theirs = '<div class="meta mb-1">Their reply</div><div class="reply">' + esc(r.body || '') + '</div>';
            const notes = (r.statusNote ? '<div class="meta mt-2"><i class="bx bx-info-circle me-1"></i>' + esc(r.statusNote) + '</div>' : '')
                + (r.lastError ? '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1"></i>' + esc(r.lastError) + '</div>' : '');

            let body = '';
            if (r.status === 'replied') {
                body = '<div class="meta mt-3 mb-1">' + (r.likeOnly ? 'Liked' : 'Answered') + (r.answered ? ' ' + esc(r.answered) : '')
                    + (r.liked && !r.likeOnly ? ' ' + badge('bg-info text-white', 'Liked') : '') + '</div>'
                    + (r.replyText && !r.likeOnly ? '<div class="reply">' + esc(r.replyText) + '</div>' : '');
            } else if (r.editable) {
                const waiting = HAS_AI && !r.likeOnly && !String(r.replyText || '').trim() && (r.status === 'held' || r.status === 'queued');
                body = '<div class="d-flex justify-content-between align-items-end mt-3">'
                    +   '<label class="form-label text-dark small mb-1" for="t' + esc(key) + '">Your answer</label>'
                    +   '<span class="counter" data-counter="' + esc(key) + '"></span>'
                    + '</div>'
                    + '<textarea class="form-control mb-2" id="t' + esc(key) + '" rows="3" maxlength="' + MAX + '" data-text="' + esc(key) + '" placeholder="'
                    +   (r.likeOnly ? 'Only a like goes out. Write here to answer too…' : (waiting ? 'The AI is reading their reply and writing your answer (within a minute)…' : 'Answer what they wrote…')) + '">'
                    +   esc(r.replyText || '') + '</textarea>'
                    + '<div class="d-flex flex-wrap align-items-center gap-2">'
                    +   '<button type="button" class="btn btn-sm btn-success" data-rapprove="' + esc(r.id) + '"><i class="bx bx-check me-1"></i>' + (r.status === 'queued' ? 'Save' : 'Approve') + '</button>'
                    +   '<button type="button" class="btn btn-sm btn-primary" data-rnow="' + esc(r.id) + '" title="Like their reply and answer it at the extension\'s next step, whatever the hours"><i class="bx bx-send me-1"></i>Reply now</button>'
                    +   '<button type="button" class="btn btn-sm btn-outline-primary" data-rdraft="' + esc(r.id) + '"' + (HAS_AI ? '' : ' disabled title="Set up the AI in Settings first"') + '><i class="bx bx-bot me-1"></i>Write with AI</button>'
                    +   (r.status !== 'skipped' ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-rskip="' + esc(r.id) + '">Skip</button>' : '')
                    +   '<div class="form-check ms-sm-2 mb-0"><input class="form-check-input" type="checkbox" id="k' + esc(key) + '" data-rlike="' + esc(r.id) + '"' + (r.likeIt ? ' checked' : '') + '>'
                    +     '<label class="form-check-label small text-dark" for="k' + esc(key) + '">Like their reply too</label></div>'
                    + '</div>'
                    + (r.status === 'queued' ? '<div class="meta mt-2"><i class="bx bx-time-five me-1"></i>' + (r.due ? 'Goes out after ' + esc(r.due) + ' (a short pause, as a person would take).' : 'Goes out at the extension\'s next steps.') + '</div>' : '');
            }
            return '<div class="item" data-reply="' + esc(r.id) + '">' + head + mine + theirs + notes + body + '</div>';
        }

        /* A comment still blank that the AI should write: it is written as the list opens. */
        const awaitsAi = (e) => HAS_AI && e.editable && !String(e.commentText || '').trim() && (e.status === 'held' || e.status === 'queued');

        const EMPTY = {
            review: ['bx-check-circle', 'Nothing waiting for your OK.', 'Comments held for approval show up here.'],
            queued: ['bx-time-five', 'No comments waiting to go out.', 'Approved comments wait here for one of today\'s planned times.'],
            commented: ['bx-conversation', 'No comments made yet.', 'Comments on people\'s posts show up here once they are posted.'],
            other: ['bx-comment-x', 'Nothing here.', 'Posts you or the AI skipped, and comments that failed, show up here.'],
            replies: ['bx-message-rounded-dots', 'No replies to your comments yet.', 'When someone replies under one of your comments, it shows here with the answer the AI wrote after reading it.'],
        };

        function refreshCounters() {
            $('[data-text]').each(function () {
                const id = $(this).data('text');
                const n = (this.value || '').length;
                $('[data-counter="' + id + '"]').text(num(n) + ' / ' + num(MAX)).toggleClass('over', n > MAX);
            });
        }

        let refresher = null;

        // Refreshes the list every 20 seconds for up to 8 minutes, while "Check posts now" runs.
        function watch() {
            let rounds = 0;
            clearInterval(refresher);
            refresher = setInterval(() => {
                rounds++;
                if (rounds >= 24) { clearInterval(refresher); refresher = null; }
                // Never while a comment is being changed: the list would lose the edit.
                if (!$('#liList textarea:focus, #liList textarea[data-edited]').length) { load(); }
            }, 20000);
        }

        // How the last "Check posts now" is going (or how it ended).
        function showRound(round) {
            const $box = $('#liRound');
            if (!round) { $box.addClass('d-none'); return; }
            const cls = round.stuck ? 'alert-warning' : (round.done ? 'alert-success' : 'alert-info');
            const icon = round.stuck ? 'bx-error-circle' : (round.done ? 'bx-check-circle' : 'bx-loader-alt bx-spin');
            $box.removeClass('d-none alert-warning alert-success alert-info').addClass(cls)
                .html('<div class="d-flex flex-wrap align-items-start gap-2"><div class="flex-grow-1"><i class="bx ' + icon + ' me-1"></i><span class="text-dark"><b>Check posts now'
                    + (round.done ? ' (' + esc(round.at) + ')' : '') + ':</b> ' + esc(round.text) + '</span></div>'
                    + (round.done ? '' : '<button type="button" class="btn btn-sm btn-outline-danger" id="liCheckStop"><i class="bx bx-stop-circle me-1"></i>Stop</button>') + '</div>');
            if (round.done && refresher) { clearInterval(refresher); refresher = null; }
            if (!round.done && !round.stuck && !refresher) { watch(); }
        }

        function load() {
            return $.get(U.data, { tab: tab }).done((r) => {
                const d = r.data || {};
                tabChips(d.counts);
                $(document).trigger('li:engage-counts', [d.counts || {}]);
                showRound(d.round);
                if (tab === 'replies') {
                    const replies = d.replies || [];
                    rows = [];
                    $('#liList').html(replies.length ? replies.map(replyCard).join('') : emptyBox(...EMPTY.replies));
                    refreshCounters();
                    // answers the AI is still writing (linkedin:run, every minute): the list refreshes until they are in
                    if (HAS_AI && replies.some((x) => !x.likeOnly && !String(x.replyText || '').trim() && (x.status === 'held' || x.status === 'queued')) && !refresher) { watch(); }
                    return;
                }
                rows = d.engagements || [];
                $('#liList').html(rows.length ? rows.map(card).join('') : emptyBox(...EMPTY[tab]));
                refreshCounters();
                autoWrite();
            }).fail((x) => { $('#liList').html(emptyBox('bx-error', 'The comments could not be loaded.', 'Press Refresh to try again.')); fail(x, 'The comments could not be loaded.'); });
        }

        // ------------------------------------------------------------------
        // The AI writes the blank comments, one at a time, as the list opens
        // (linkedin:run also writes them every minute); each is kept, ready to approve.
        // ------------------------------------------------------------------

        const tried = new Set();
        let writing = false;

        function autoWrite() {
            if (writing) { return; }
            const todo = rows.filter((e) => awaitsAi(e) && !tried.has(e.id)).slice(0, 10);
            if (!todo.length) { return; }
            writing = true;
            let failures = 0, skipped = 0;
            const box = (id) => $('[data-text="' + id + '"]');
            const finish = () => { writing = false; if (skipped) { load(); } else { autoWrite(); } };
            const next = () => {
                const e = todo.shift();
                if (!e) { finish(); return; }
                tried.add(e.id);
                if (!box(e.id).length || (box(e.id).val() || '').trim() !== '') { next(); return; } // gone, or being typed in
                $('[data-writing="' + e.id + '"]').removeClass('d-none');
                post(U.action, { id: e.id, action: 'draft', auto: 1 })
                    .done((r) => {
                        const d = r.data || {};
                        failures = 0;
                        if (d.skipped) {
                            skipped++;
                            $('[data-engagement="' + e.id + '"]').fadeOut(300, function () { $(this).remove(); });
                            return;
                        }
                        e.commentText = d.text || '';
                        if ((box(e.id).val() || '').trim() === '') { box(e.id).val(e.commentText); refreshCounters(); }
                    })
                    .fail((x) => {
                        failures++;
                        const msg = (x && x.responseJSON && x.responseJSON.message) || 'The AI could not write this comment (HTTP ' + (x ? x.status : '?') + ').';
                        $('[data-autoerr="' + e.id + '"]').text(msg).removeClass('d-none');
                        box(e.id).attr('placeholder', 'Write a comment about what they posted…');
                    })
                    .always(() => {
                        $('[data-writing="' + e.id + '"]').addClass('d-none');
                        if (failures >= 2) {
                            // the same error each time (a key or model problem): stop and say so once
                            writing = false;
                            toastr.error($('[data-autoerr="' + e.id + '"]').text() + ' Check the AI in Settings.', 'The AI is not writing');
                            return;
                        }
                        next();
                    });
            };
            next();
        }

        $('#liTabs').on('click', '[data-tab]', function () {
            tab = String($(this).data('tab'));
            $('#liList').html('<div class="skel"></div><div class="skel"></div>');
            load();
        });
        // ---- check posts now (at the extension's next steps), then refresh the list for a few minutes
        $('#liCheckNow').on('click', function () {
            const $btn = $(this);
            busy($btn, true, 'Asking');
            post(U.checkNow, {})
                .done((r) => {
                    if ((r.data || {}).count === 0) {
                        toastr.info(r.message, 'Nobody new to look at yet', { timeOut: 20000, extendedTimeOut: 10000 });
                        return;
                    }
                    toastr.success(r.message || 'Asked.', 'Check posts now', { timeOut: 9000 });
                    watch();
                    load();
                })
                .fail((x) => fail(x, 'The check could not be asked for.'))
                .always(() => busy($btn, false));
        });

        // ---- stop the running check
        $('#liRound').on('click', '#liCheckStop', function () {
            const $btn = $(this);
            busy($btn, true, 'Stopping');
            post(U.checkStop, {})
                .done((r) => { toastr.info(r.message || 'Stopped.'); showRound((r.data || {}).round); })
                .fail((x) => { busy($btn, false); fail(x, 'Could not stop it.'); });
        });

        $('#liList').on('input', 'textarea', function () { $(this).attr('data-edited', '1'); });

        $('#liRefresh').on('click', function () { const $b = $(this); busy($b, true, 'Loading'); load().always(() => busy($b, false)); });

        $('#liList').on('input', '[data-text]', refreshCounters);
        $('#liList').on('click', '[data-more]', function (ev) {
            ev.preventDefault();
            const $q = $('[data-quote="' + $(this).data('more') + '"]');
            $q.toggleClass('clamp');
            $(this).text($q.hasClass('clamp') ? 'Show more' : 'Show less');
        });

        $('#liList').on('click', '[data-approve]', function () {
            const id = $(this).data('approve');
            const $btn = $(this);
            const text = ($('[data-text="' + id + '"]').val() || '').trim();
            if (!text) { toastr.warning('Write the comment first.', 'Almost'); return; }
            if (text.length > MAX) { toastr.warning('A comment can be up to 1,250 characters.', 'Too long'); return; }
            busy($btn, true, 'Saving');
            post(U.action, { id: id, action: 'approve', commentText: text, like: $('[data-like="' + id + '"]').is(':checked') ? 1 : 0 })
                .done((r) => { toastr.success(r.message || 'Comment queued.', 'Approved'); load(); })
                .fail((x) => { fail(x, 'The comment could not be queued.'); busy($btn, false); });
        });
        $('#liList').on('click', '[data-now]', function () {
            const id = $(this).data('now');
            const $btn = $(this);
            const text = ($('[data-text="' + id + '"]').val() || '').trim();
            if (!text) { toastr.warning('Write the comment first.', 'Almost'); return; }
            if (text.length > MAX) { toastr.warning('A comment can be up to 1,250 characters.', 'Too long'); return; }
            busy($btn, true, 'Asking');
            post(U.action, { id: id, action: 'now', commentText: text, like: $('[data-like="' + id + '"]').is(':checked') ? 1 : 0 })
                .done((r) => { toastr.success(r.message || 'Commenting now.', 'Comment now', { timeOut: 9000 }); $('[data-text="' + id + '"]').removeAttr('data-edited'); watch(); load(); })
                .fail((x) => { fail(x, 'The comment could not be sent now.'); busy($btn, false); });
        });
        $('#liList').on('click', '[data-draft]', function () {
            const id = $(this).data('draft');
            const $btn = $(this);
            busy($btn, true, 'Writing');
            post(U.action, { id: id, action: 'draft' })
                .done((r) => { $('[data-text="' + id + '"]').val((r.data && r.data.text) || '').trigger('focus'); $('[data-autoerr="' + id + '"]').addClass('d-none'); refreshCounters(); toastr.info(r.message || 'Draft written.', 'AI'); })
                .fail((x) => fail(x, 'The AI could not write a comment.'))
                .always(() => busy($btn, false));
        });
        // ---- replies under your comments
        $('#liList').on('click', '[data-check-replies]', function () {
            const $btn = $(this);
            busy($btn, true, 'Asking');
            post(U.checkReplies, { id: $btn.data('check-replies') })
                .done((r) => { toastr.success(r.message || 'Asked.', 'Check replies now', { timeOut: 9000 }); busy($btn, false); })
                .fail((x) => { fail(x, 'The check could not be asked for.'); busy($btn, false); });
        });
        function replyText(id) { return ($('[data-text="r' + id + '"]').val() || '').trim(); }
        function sendReply($btn, id, action, label) {
            const text = replyText(id);
            const row = $btn.closest('[data-reply]');
            if (text.length > MAX) { toastr.warning('An answer can be up to 1,250 characters.', 'Too long'); return; }
            busy($btn, true, label);
            post(U.replyAction, { id: id, action: action, replyText: text, like: $('[data-rlike="' + id + '"]').is(':checked') ? 1 : 0 })
                .done((r) => {
                    toastr.success(r.message || 'Done.', action === 'now' ? 'Reply now' : 'Approved', { timeOut: 9000 });
                    row.find('textarea').removeAttr('data-edited');
                    if (action === 'now') { watch(); }
                    load();
                })
                .fail((x) => { fail(x, 'The answer could not be queued.'); busy($btn, false); });
        }
        $('#liList').on('click', '[data-rapprove]', function () { sendReply($(this), $(this).data('rapprove'), 'approve', 'Saving'); });
        $('#liList').on('click', '[data-rnow]', function () { sendReply($(this), $(this).data('rnow'), 'now', 'Asking'); });
        $('#liList').on('click', '[data-rdraft]', function () {
            const id = $(this).data('rdraft');
            const $btn = $(this);
            busy($btn, true, 'Writing');
            post(U.replyAction, { id: id, action: 'draft' })
                .done((r) => { $('[data-text="r' + id + '"]').val((r.data && r.data.text) || '').trigger('focus'); refreshCounters(); toastr.info(r.message || 'Answer written.', 'AI'); })
                .fail((x) => fail(x, 'The AI could not write an answer.'))
                .always(() => busy($btn, false));
        });
        $('#liList').on('click', '[data-rskip]', function () {
            const $btn = $(this);
            busy($btn, true, '');
            post(U.replyAction, { id: $btn.data('rskip'), action: 'skip' })
                .done((r) => { toastr.success(r.message || 'Skipped.', 'Done'); load(); })
                .fail((x) => { fail(x, 'That could not be skipped.'); busy($btn, false); });
        });

        $('#liList').on('click', '[data-skip]', function () {
            const $btn = $(this);
            busy($btn, true, '');
            post(U.action, { id: $btn.data('skip'), action: 'skip' })
                .done((r) => { toastr.success(r.message || 'Skipped.', 'Done'); load(); })
                .fail((x) => { fail(x, 'That could not be skipped.'); busy($btn, false); });
        });

        load();
    })();
