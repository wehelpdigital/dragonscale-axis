{{--
    TouristGuide.ph > Business inquiries > Email (2026-12-29): the email window. Include it in the
    page's @section('script') (it needs jQuery and toastr). Anything with class "inq-email" and
    data-id / data-name / data-email / data-business opens it for that inquiry; its href (a mailto:)
    is only used when this script could not run.

    It writes from TouristGuide.ph's mailbox (RgInquiryEmailController, through the Mailbox) and
    lists every email with the person so far. After a send it fires "inq-email:sent" on document
    with (inquiryId, data: status, statusLabel, statusColor, items, conversationUrl), and fills any
    element with data-inq-history="{id}" with the new list.
--}}
<style>
    #inqEmailModal .ie-line { display: flex; gap: .75rem; align-items: baseline; padding: .35rem 0; border-bottom: 1px solid #eff2f7; }
    #inqEmailModal .ie-k { width: 3.5rem; flex: 0 0 3.5rem; color: #74788d; font-size: .8125rem; }
    #inqEmailModal .ie-v { min-width: 0; word-break: break-word; }
    .ie-history { max-height: 22rem; overflow-y: auto; }
    .ie-history.ie-page { max-height: none; }
    .ie-item { border: 1px solid #eff2f7; border-radius: .375rem; margin-bottom: .5rem; background: #fff; }
    .ie-item > summary { list-style: none; cursor: pointer; display: flex; gap: .6rem; padding: .55rem .7rem; }
    .ie-item > summary::-webkit-details-marker { display: none; }
    .ie-item > summary:hover { background: #f8f9fa; }
    .ie-item[open] > summary { border-bottom: 1px solid #eff2f7; }
    .ie-ic { font-size: 1.15rem; line-height: 1.3rem; }
    .ie-main { min-width: 0; flex: 1; }
    .ie-top { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .4rem; font-size: .8125rem; }
    .ie-who { font-weight: 600; }
    .ie-at { margin-left: auto; font-size: .75rem; white-space: nowrap; }
    .ie-subj { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ie-snip { font-size: .8125rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ie-body { padding: .7rem; }
    .ie-text { white-space: pre-wrap; word-break: break-word; font-size: .875rem; max-height: 24rem; overflow-y: auto; }
    .ie-foot { margin-top: .5rem; font-size: .75rem; display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: center; }
    .ie-frame { width: 100%; height: 26rem; border: 1px solid #eff2f7; border-radius: .25rem; margin-top: .5rem; background: #fff; }
    .ie-empty { text-align: center; padding: 1.25rem .5rem; }
</style>

<div class="modal fade" id="inqEmailModal" tabindex="-1" aria-labelledby="inqEmailTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="inqEmailTitle"><i class="bx bx-envelope text-primary me-2"></i>Email <span id="ieName"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="ieProblem" class="alert alert-warning text-dark d-none" role="alert"></div>
                <form id="ieForm" novalidate autocomplete="off">
                    <div class="ie-line"><span class="ie-k">From</span><span class="ie-v" id="ieFrom"></span></div>
                    <div class="ie-line"><span class="ie-k">To</span><span class="ie-v text-dark" id="ieTo"></span></div>
                    <div class="ie-line mb-3">
                        <label class="ie-k mb-0" for="ieCc">Cc</label>
                        <span class="ie-v flex-grow-1"><input type="text" id="ieCc" class="form-control form-control-sm" maxlength="1000" placeholder="Optional: more addresses, with a comma between them"></span>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-dark" for="ieSubject">Subject</label>
                        <input type="text" id="ieSubject" class="form-control" maxlength="500">
                    </div>
                    <div class="mb-1">
                        <label class="form-label text-dark" for="ieBody">Message</label>
                        <textarea id="ieBody" class="form-control" rows="9" maxlength="50000"></textarea>
                    </div>
                    <small class="text-body-secondary d-block">Plain text: line breaks and links are kept. It is kept in Mailbox &gt; Inbox, and their answer comes in there and below. Ctrl + Enter sends it.</small>
                    <div id="ieError" class="alert alert-danger mt-2 mb-0 d-none" role="alert"></div>
                </form>

                <hr class="my-3">
                <h6 class="text-dark mb-2"><i class="bx bx-history me-1"></i>Emails with <span id="ieName2"></span> <span class="badge bg-light text-dark ms-1" id="ieCount"></span></h6>
                <div id="ieHistory" class="ie-history"></div>
            </div>
            <div class="modal-footer">
                <a id="ieOpenInbox" href="#" class="btn btn-link px-0 me-auto text-nowrap flex-shrink-0 d-none" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i><span class="d-none d-sm-inline">Open in </span>Mailbox</a>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="ieSend"><i class="bx bx-send me-1"></i>Send</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var URLS = {
        emails: @json(route('resort-guru-inquiries.emails')),
        send: @json(route('resort-guru-inquiries.email')),
        flowSend: @json(route('resort-guru-email-send')),
        settings: @json(route('mailbox.settings', ['tab' => 'companies']))
    };
    var TOKEN = @json(csrf_token());
    var KIND = {
        out: ['bx-send', 'text-primary'],
        'in': ['bx-envelope-open', 'text-success'],
        flow: ['bx-git-branch', 'text-info'],
        leadflow: ['bx-search-alt', 'text-info'],
        forward: ['bx-share', 'text-secondary'],
        bounce: ['bx-error-circle', 'text-danger']
    };
    var STATUS = {
        opened: ['Opened', 'bg-success'],
        clicked: ['Clicked a link', 'bg-success'],
        failed: ['Not sent', 'bg-danger'],
        bounced: ['Bounced', 'bg-danger']
    };

    var cur = null;        // the inquiry the window is for: {id, name, email, business}
    var mailbox = null;    // where it goes from (InquiryMail::mailbox)
    var drafts = {};       // what was typed, per inquiry, until it is sent
    var sending = false;
    var loadSeq = 0;
    var modal = null;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function firstName(name) {
        var n = String(name || '').trim().split(/\s+/)[0];
        return n || 'there';
    }

    function itemHtml(it) {
        var k = KIND[it.kind] || ['bx-envelope', 'text-secondary'];
        var st = it.status && STATUS[it.status] ? '<span class="badge ' + STATUS[it.status][1] + '">' + STATUS[it.status][0] + '</span>' : '';
        var foot = '<span class="text-secondary">' + esc(it.at) + (it.mailbox ? ' &middot; ' + esc(it.mailbox) : '') + '</span>';
        if (it.url) foot += '<a href="' + esc(it.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open in Mailbox</a>';
        if (it.sendId) foot += '<button type="button" class="btn btn-link btn-sm p-0 ie-look" data-send="' + esc(it.sendId) + '"><i class="bx bx-show me-1"></i>Show it as it was sent</button>';

        return '<details class="ie-item">'
            + '<summary><i class="bx ' + k[0] + ' ' + k[1] + ' ie-ic" aria-hidden="true"></i><div class="ie-main">'
            + '<div class="ie-top"><span class="ie-who text-dark">' + esc(it.who) + '</span>' + st
            + '<span class="ie-at text-secondary" title="' + esc(it.at) + '">' + esc(it.ago) + '</span></div>'
            + '<div class="ie-subj text-dark">' + esc(it.subject) + '</div>'
            + (it.snippet ? '<div class="ie-snip text-secondary">' + esc(it.snippet) + '</div>' : '')
            + '</div></summary>'
            + '<div class="ie-body">'
            + (it.error ? '<div class="alert alert-danger py-1 px-2 small mb-2">' + esc(it.error) + '</div>' : '')
            + '<div class="ie-text text-dark">' + esc(it.text || '(no text)') + '</div>'
            + '<div class="ie-foot">' + foot + '</div>'
            + '</div></details>';
    }

    function render($box, items) {
        items = items || [];
        if (!items.length) {
            $box.html('<div class="ie-empty"><i class="bx bx-envelope text-secondary" style="font-size:2rem"></i>'
                + '<p class="text-dark mt-1 mb-0">No emails with them yet.</p>'
                + '<small class="text-secondary">What you send from here, their answers and the Email flows\' emails show here.</small></div>');
            return;
        }
        $box.html(items.map(itemHtml).join(''));
    }

    function firstUrl(items) {
        for (var i = 0; i < (items || []).length; i++) {
            if (items[i].url) return items[i].url;
        }
        return null;
    }

    function setInboxLink(url) {
        $('#ieOpenInbox').toggleClass('d-none', !url).attr('href', url || '#');
    }

    function showMailbox(mb) {
        mailbox = mb || null;
        var $p = $('#ieProblem');
        if (!mb) {
            $('#ieFrom').html('<span class="text-secondary">Not known</span>');
            return;
        }
        if (mb.from) {
            var who = mb.fromName ? mb.fromName + ' <' + mb.from + '>' : mb.from;
            var notes = [];
            if (mb.company) notes.push(mb.usesMain ? mb.company + ' uses the main mailbox' : mb.company + '\'s mailbox');
            if (!mb.canRead) notes.push('it cannot read answers yet (no IMAP details), so their answer will not show here');
            $('#ieFrom').html('<span class="text-dark">' + esc(who) + '</span>'
                + (notes.length ? ' <small class="text-secondary">(' + esc(notes.join('; ')) + ')</small>' : ''));
        } else {
            $('#ieFrom').html('<span class="text-secondary">No mailbox yet</span>');
        }
        if (mb.ok) {
            $p.addClass('d-none').empty();
        } else {
            $p.removeClass('d-none').html('<i class="bx bx-info-circle me-1"></i>' + esc(mb.problem || 'TouristGuide.ph\'s mailbox cannot send yet.')
                + ' <a href="' + esc(URLS.settings) + '" target="_blank" rel="noopener" class="fw-semibold">Open Mailbox &gt; Settings</a>');
        }
        $('#ieSend').prop('disabled', !mb.ok || sending);
    }

    function keepDraft() {
        if (!cur) return;
        drafts[cur.id] = { cc: $('#ieCc').val(), subject: $('#ieSubject').val(), body: $('#ieBody').val() };
    }

    function load(id) {
        var seq = ++loadSeq;
        $('#ieHistory').html('<div class="ie-empty"><i class="bx bx-loader-alt bx-spin text-secondary" style="font-size:1.5rem"></i></div>');
        $('#ieCount').text('');
        $('#ieFrom').html('<i class="bx bx-loader-alt bx-spin text-secondary"></i>');
        $('#ieSend').prop('disabled', true);
        $.get(URLS.emails, { id: id }).done(function (r) {
            if (seq !== loadSeq) return;
            var d = (r && r.data) || {};
            showMailbox(d.mailbox);
            render($('#ieHistory'), d.items);
            $('#ieCount').text((d.items || []).length || '');
            setInboxLink(firstUrl(d.items));
        }).fail(function (xhr) {
            if (seq !== loadSeq) return;
            showMailbox(null);
            $('#ieHistory').html('<div class="alert alert-danger mb-0">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'The emails could not be loaded.') + '</div>');
        });
    }

    function open(o) {
        if (!modal) modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('inqEmailModal'));
        if (cur && cur.id !== o.id) keepDraft();
        cur = o;
        var d = drafts[o.id];
        $('#ieName, #ieName2').text(o.name || o.email);
        $('#ieTo').text(o.name ? o.name + ' <' + o.email + '>' : o.email);
        $('#ieCc').val(d ? d.cc : '');
        $('#ieSubject').val(d ? d.subject : 'Your listing on Tourist Guide PH: ' + (o.business || ''));
        $('#ieBody').val(d ? d.body : 'Hi ' + firstName(o.name) + ',\n\n');
        $('#ieError').addClass('d-none').empty();
        setInboxLink(null);
        load(o.id);
        modal.show();
    }

    function send() {
        if (!cur || sending) return;
        var subject = $.trim($('#ieSubject').val());
        var body = $.trim($('#ieBody').val());
        var $err = $('#ieError');
        if (!subject) { $err.removeClass('d-none').text('Add a subject.'); $('#ieSubject').trigger('focus'); return; }
        if (!body || body === 'Hi ' + firstName(cur.name) + ',') { $err.removeClass('d-none').text('Write the email first.'); $('#ieBody').trigger('focus'); return; }
        $err.addClass('d-none').empty();

        var id = cur.id;
        var $btn = $('#ieSend');
        sending = true;
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Sending...');
        $.ajax({
            url: URLS.send,
            type: 'POST',
            data: { _token: TOKEN, id: id, subject: subject, body: body, cc: $('#ieCc').val() }
        }).done(function (r) {
            var d = (r && r.data) || {};
            delete drafts[id];
            toastr.success(r.message || 'Sent.', 'Email sent');
            render($('#ieHistory'), d.items);
            $('[data-inq-history="' + id + '"]').each(function () { render($(this), d.items); });
            $(document).trigger('inq-email:sent', [id, d]);
            if (cur && cur.id === id) {
                cur = null; // a fresh email next time
                modal.hide();
            }
        }).fail(function (xhr) {
            var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'The email could not be sent.';
            if (xhr.status === 429) msg = 'Too many emails in a minute. Wait a moment, then send again.';
            $err.removeClass('d-none').text(msg);
            toastr.error(msg, 'Not sent');
        }).always(function () {
            sending = false;
            $btn.html('<i class="bx bx-send me-1"></i>Send').prop('disabled', !(mailbox && mailbox.ok));
        });
    }

    $(document).on('click', '.inq-email', function (e) {
        var $a = $(this);
        if (!$a.data('id') || !$a.data('email')) return; // no inquiry on it: the link works as it is
        e.preventDefault();
        open({ id: parseInt($a.data('id'), 10), name: String($a.data('name') || ''), email: String($a.data('email')), business: String($a.data('business') || '') });
    });

    $('#ieSend').on('click', send);
    $('#ieBody, #ieSubject').on('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); }
    });
    $('#inqEmailModal').on('shown.bs.modal', function () {
        var el = document.getElementById('ieBody');
        el.focus();
        el.setSelectionRange(el.value.length, el.value.length);
    }).on('hide.bs.modal', function () {
        keepDraft();
    });

    // an Email flow's email as it was sent, in a frame that runs nothing
    $(document).on('click', '.ie-look', function () {
        var $b = $(this);
        var $body = $b.closest('.ie-body');
        if ($body.find('.ie-frame').length) { $body.find('.ie-frame').remove(); return; }
        $b.prop('disabled', true);
        $.get(URLS.flowSend, { id: $b.data('send') }).done(function (r) {
            var frame = document.createElement('iframe');
            frame.className = 'ie-frame';
            frame.setAttribute('sandbox', '');
            frame.setAttribute('title', 'The email as it was sent');
            frame.srcdoc = (r && r.data && r.data.html) || '<p>No copy of this email was kept.</p>';
            $body.append(frame);
        }).fail(function () {
            toastr.error('That email could not be shown.');
        }).always(function () { $b.prop('disabled', false); });
    });

    window.InqEmail = { open: open, render: render };
})();
</script>
