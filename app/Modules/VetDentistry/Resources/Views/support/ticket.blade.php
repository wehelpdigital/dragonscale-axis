@extends('layouts.master')

@section('title') {{ $ticket->number }} · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Ticket {{ $ticket->number }} @endslot
    @endcomponent

    <div class="vd vds" id="vdsTicket">
        @include('vd::support._top')

        <div class="mb-2">
            <a href="{{ $urls['list'] }}" class="text-primary small"><i class="bx bx-arrow-back me-1"></i>All tickets</a>
        </div>

        <div class="row g-3">
            <div class="col-xl-8">
                <div class="card mb-3">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-start gap-2">
                            <div class="me-auto">
                                <h4 class="card-title mb-1 text-dark" id="vdsSubject">{{ $ticket->subject ?: '(no subject)' }}</h4>
                                <div class="text-secondary small">
                                    <span class="vds-num badge bg-light text-dark">{{ $ticket->number }}</span>
                                    <span id="vdsCustomer">{{ $ticket->customerName ? $ticket->customerName . ' · ' : '' }}{{ $ticket->customerEmail }}</span>
                                    <span id="vdsCreated"></span>
                                </div>
                                <div id="vdsFollow" class="small mt-1"></div>
                            </div>
                            <div id="vdsHeadBadges"></div>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3">Conversation</h5>
                        <div id="vdsMessages"><div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div></div>
                    </div>
                </div>

                <div class="card mb-3" id="vdsReplyCard">
                    <div class="card-header bg-transparent border-bottom-0 pb-0">
                        <ul class="nav nav-tabs card-header-tabs">
                            <li class="nav-item"><button type="button" class="nav-link active" data-pane="reply"><i class="bx bx-reply me-1"></i>Reply</button></li>
                            <li class="nav-item"><button type="button" class="nav-link" data-pane="note"><i class="bx bx-note me-1"></i>Internal note</button></li>
                        </ul>
                    </div>
                    <div class="card-body">
                        <div id="vdsReplyPane">
                            <div id="vdsDraftState"></div>

                            <div class="vds-draft-box">
                                <div class="row g-2 mb-2">
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1">To</label>
                                        <input type="text" class="form-control form-control-sm" id="vdsTo" readonly value="{{ $ticket->customerEmail }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1" for="vdsCc">Cc <small class="text-secondary">(optional)</small></label>
                                        <input type="text" class="form-control form-control-sm" id="vdsCc" placeholder="another@example.com">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label text-dark small mb-1" for="vdsSubjectIn">Subject</label>
                                        <input type="text" class="form-control form-control-sm" id="vdsSubjectIn" maxlength="255">
                                        <div class="form-text">The ticket number in the subject keeps their answer in this ticket.</div>
                                    </div>
                                </div>

                                <div class="d-flex flex-wrap gap-2 mb-2">
                                    <select class="form-select form-select-sm w-auto" id="vdsTemplate" aria-label="Use a template">
                                        <option value="">Use a template…</option>
                                    </select>
                                    <div class="dropdown">
                                        <button type="button" class="btn btn-light btn-sm dropdown-toggle" data-bs-toggle="dropdown"><i class="bx bx-code-curly me-1"></i>Merge field</button>
                                        <div class="dropdown-menu vds-scroll">
                                            @foreach ($fields as $key => $label)
                                                <button type="button" class="dropdown-item small" data-field="{{ $key }}"><code>{{ '{' . $key . '}' }}</code> <span class="text-secondary">{{ $label }}</span></button>
                                            @endforeach
                                        </div>
                                    </div>
                                    @if ($aiReady)
                                        <button type="button" class="btn btn-soft-info btn-sm" id="vdsAi"><i class="bx bx-bot me-1"></i>Write with AI</button>
                                        <button type="button" class="btn btn-light btn-sm" id="vdsAiNote"><i class="bx bx-message-edit me-1"></i>Write again with a note</button>
                                    @else
                                        <span class="small text-secondary align-self-center"><i class="bx bx-bot me-1"></i>The AI writer needs a key in Studio &gt; Settings &gt; AI.</span>
                                    @endif
                                    <button type="button" class="btn btn-light btn-sm ms-auto" id="vdsPreview"><i class="bx bx-show me-1"></i>Preview</button>
                                </div>

                                <textarea class="form-control" id="vdsBody" rows="10" maxlength="20000" placeholder="Hi {customer.first_name}, …"></textarea>
                                <div id="vdsUnknown" class="vds-warn mt-2 d-none"></div>
                                <div class="form-text" id="vdsSignatureNote"></div>
                            </div>

                            <div id="vdsProposed" class="mt-3"></div>

                            <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                                <label class="small text-dark mb-0" for="vdsStatusAfter">After sending:</label>
                                <select class="form-select form-select-sm w-auto" id="vdsStatusAfter">
                                    <option value="waiting">Waiting on customer</option>
                                    <option value="solved">Solved</option>
                                    <option value="open">Keep it open</option>
                                    <option value="closed">Closed</option>
                                </select>
                                <div class="ms-auto d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-light btn-sm" id="vdsDiscard"><i class="bx bx-trash me-1"></i>Throw away</button>
                                    <button type="button" class="btn btn-light btn-sm" id="vdsSave"><i class="bx bx-save me-1"></i>Save draft</button>
                                    <button type="button" class="btn btn-success btn-sm" id="vdsSend"><i class="bx bx-send me-1"></i><span>Approve and send</span></button>
                                </div>
                            </div>

                            <div id="vdsResearch" class="mt-3"></div>
                        </div>

                        <div id="vdsNotePane" class="d-none">
                            <p class="text-secondary small mb-2">Only the team sees internal notes. They are never sent to the customer.</p>
                            <textarea class="form-control" id="vdsNote" rows="4" maxlength="20000"></textarea>
                            <div class="text-end mt-2">
                                <button type="button" class="btn btn-primary btn-sm" id="vdsNoteAdd"><i class="bx bx-plus me-1"></i>Add note</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-4 vds-side">
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-slider-alt"></i>Ticket</h5>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small text-secondary mb-1" for="vdsStatus">Status</label>
                                <select class="form-select form-select-sm" id="vdsStatus">
                                    @foreach (\App\Modules\VetDentistry\Models\VdSupportTicket::STATUSES as $k => $label)
                                        <option value="{{ $k }}" @selected($ticket->status === $k)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small text-secondary mb-1" for="vdsPriority">Priority</label>
                                <select class="form-select form-select-sm" id="vdsPriority">
                                    @foreach (\App\Modules\VetDentistry\Models\VdSupportTicket::PRIORITIES as $k => $label)
                                        <option value="{{ $k }}" @selected($ticket->priority === $k)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label small text-secondary mb-1" for="vdsAssignee">Given to</label>
                                <select class="form-select form-select-sm" id="vdsAssignee">
                                    <option value="0">No one</option>
                                    @foreach ($users as $u)
                                        <option value="{{ $u['id'] }}" @selected((int) $ticket->assigneeId === (int) $u['id'])>{{ $u['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label small text-secondary mb-1" for="vdsTags">Tags <small>(commas between them)</small></label>
                                <div class="input-group input-group-sm">
                                    <input type="text" class="form-control" id="vdsTags" maxlength="400" value="{{ implode(', ', (array) $ticket->tags) }}">
                                    <button type="button" class="btn btn-light" id="vdsTagsSave">Save</button>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex gap-2 mt-3">
                            <button type="button" class="btn btn-light btn-sm" id="vdsUnreadBtn"><i class="bx bx-envelope me-1"></i>Mark as unread</button>
                            <button type="button" class="btn btn-light btn-sm text-danger ms-auto" id="vdsDelete"><i class="bx bx-trash me-1"></i>Delete</button>
                        </div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-id-card"></i>Keap
                            <button type="button" class="btn btn-link btn-sm p-0 ms-auto vds-fresh" title="Read Keap and the course site again"><i class="bx bx-refresh"></i></button>
                        </h5>
                        <div id="vdsKeap"><div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading Keap…</div></div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-book-open"></i>Course access
                            <button type="button" class="btn btn-link btn-sm p-0 ms-auto vds-fresh" title="Read Keap and the course site again"><i class="bx bx-refresh"></i></button>
                        </h5>
                        <div id="vdsCourse"><div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the course site…</div></div>
                    </div>
                </div>

                <div class="card mb-3 d-none" id="vdsActionsCard">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-list-check"></i>Changes on this ticket</h5>
                        <div id="vdsActions"></div>
                    </div>
                </div>

                <div class="card mb-3 d-none" id="vdsOthersCard">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-history"></i>Their other tickets</h5>
                        <div id="vdsOthers"></div>
                    </div>
                </div>

                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="text-dark"><i class="bx bx-time-five"></i>Timeline</h5>
                        <div id="vdsEvents"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Preview --}}
        <div class="modal fade" id="vdsPreviewModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark"><i class="bx bx-show me-1"></i>What the customer will read</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="vdsPreviewBody"></div>
                    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
                </div>
            </div>
        </div>

        {{-- A password link made now --}}
        <div class="modal fade" id="vdsLinkModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark"><i class="bx bx-key me-1"></i>Password link</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-2" id="vdsLinkFor"></p>
                        <div class="vd-code vds-link-box mb-2" id="vdsLinkUrl"></div>
                        <small class="text-secondary">Anyone with this link can set the password. Send it only to that address. In a reply, <code>{password_link}</code> is safer: the link is made when the email is sent and is not kept in the ticket.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-primary" id="vdsLinkCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::support._js')
<script>
    (function () {
        var urls = @json($urls);
        var FIELDS = @json(array_keys($fields));
        var TICKET_ID = {{ (int) $ticket->id }};
        var esc = vds.esc;
        var data = null, panels = null, dirty = false, draftId = null, polling = null;
        var TOOL = {
            keap_find_contact: 'Keap: the contact with this email', keap_contact: 'Keap: the contact\'s details and tags', keap_orders: 'Keap: orders',
            keap_subscriptions: 'Keap: subscriptions', keap_search_tags: 'Keap: tags', keap_campaigns: 'Keap: campaigns',
            wp_user_lookup: 'Course site: their account and courses', wp_courses: 'Course site: every course', check: 'Left out',
        };

        function act(payload, $btn, opts) {
            return vds.post(urls.act, $.extend({ id: TICKET_ID }, payload), $btn, opts).then(function (r) {
                if (r.data && r.data.ticket) { render(r.data, true); }
                return r;
            });
        }

        // ------------------------------------------------------------ rendering

        function render(d, fromAction) {
            data = d;
            var t = d.ticket;
            $('#vdsSubject').text(t.subject || '(no subject)');
            $('#vdsCustomer').text((t.name ? t.name + ' · ' : '') + t.email);
            $('#vdsCreated').text(t.created ? '· started ' + t.created : '');
            $('#vdsHeadBadges').html(vds.status(t.status) + ' ' + (t.priority !== 'normal' ? vds.priority(t.priority) : ''));
            $('#vdsFollow').html(t.followUpOf ? '<i class="bx bx-link me-1 text-secondary"></i><span class="text-secondary">A new question after the closed ticket</span> <a href="' + esc(t.followUpOf.url) + '">' + esc(t.followUpOf.number) + '</a>' : '');
            $('#vdsStatus').val(t.status);
            $('#vdsPriority').val(t.priority);
            $('#vdsAssignee').val(String(t.assigneeId || 0));
            if (!$('#vdsTags').is(':focus')) $('#vdsTags').val((t.tags || []).join(', '));
            $('#vdsUnreadBtn').html(t.unread ? '<i class="bx bx-envelope-open me-1"></i>Mark as read' : '<i class="bx bx-envelope me-1"></i>Mark as unread').data('unread', t.unread ? 0 : 1);
            $('#vdsTemplate').html('<option value="">Use a template…</option>' + (d.templates || []).map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.name) + '</option>'; }).join(''));
            $('#vdsSignatureNote').html(d.mail.canSend
                ? 'Sent from ' + esc(d.mail.from || 'the support mailbox') + (d.mail.signature ? ', with your signature under it' : '') + ', with their email quoted below.'
                : '<span class="text-danger"><i class="bx bx-error-circle me-1"></i>Sending is not set up: add the SMTP settings in <a href="' + esc(urls.settings) + '">Settings</a>.</span>');
            renderMessages(d.messages || []);
            renderDraft(d, fromAction);
            renderActions(d);
            renderOthers(d.others || []);
            renderEvents(d.events || []);
            var working = t.aiState === 'working' || (d.draft && d.draft.status === 'sending');
            schedule(working ? 5000 : 30000);
        }

        function renderMessages(list) {
            if (!list.length) { $('#vdsMessages').html('<p class="text-secondary mb-0">No email yet.</p>'); return; }
            $('#vdsMessages').html(list.map(function (m) {
                var head, cls = 'vds-msg';
                if (m.kind === 'in') {
                    head = '<strong class="text-dark">' + esc(m.fromName || m.fromEmail) + '</strong> <span class="text-secondary">' + (m.fromName ? '&lt;' + esc(m.fromEmail) + '&gt;' : '') + '</span>'
                        + (m.cc && m.cc.length ? '<span class="text-secondary">Cc ' + esc(m.cc.join(', ')) + '</span>' : '');
                } else if (m.kind === 'out') {
                    cls += ' vds-out';
                    head = '<strong class="text-dark"><i class="bx bx-send me-1"></i>' + esc(m.by || 'We') + '</strong> <span class="text-secondary">to ' + esc(m.toEmail || '') + '</span>'
                        + (m.approvedBy ? '<span class="text-secondary">approved by ' + esc(m.approvedBy) + '</span>' : '')
                        + (m.cc && m.cc.length ? '<span class="text-secondary">Cc ' + esc(m.cc.join(', ')) + '</span>' : '');
                } else {
                    cls += ' vds-note';
                    head = '<strong class="text-dark"><i class="bx bx-note me-1"></i>Internal note</strong> <span class="text-secondary">by ' + esc(m.by || m.fromName || 'the team') + '</span>';
                }
                var body = m.html ? '<div class="vds-msg-body">' + m.html + '</div>' : '<div class="vds-msg-body vds-pre">' + vds.text(m.text || '') + '</div>';
                return '<div class="' + cls + '"><div class="vds-msg-head">' + head + '<span class="ms-auto text-secondary">' + esc(m.at) + '</span></div>'
                    + (m.subject && m.kind !== 'note' ? '<div class="small text-secondary mb-1">' + esc(m.subject) + '</div>' : '') + body + '</div>';
            }).join(''));
        }

        function renderDraft(d, fromAction) {
            var dr = d.draft, t = d.ticket, html = '';
            // the box shows the current draft, unless you typed in it since (then a newer draft is only offered)
            if (!dirty) {
                draftId = dr ? dr.id : null;
                $('#vdsSubjectIn').val(dr ? (dr.subject || t.subjectOut) : t.subjectOut);
                $('#vdsBody').val(dr ? dr.body : '');
                $('#vdsCc').val(dr ? (dr.cc || '') : '');
                dirty = false;
            } else if (dr && dr.id !== draftId) {
                html += '<div class="vds-warn mb-2"><i class="bx bx-info-circle me-1"></i>There is a newer draft than the words in the box. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" id="vdsLoadDraft">Show it</button> (what you typed is replaced).</div>';
            }

            if (t.aiState === 'working') {
                html += '<div class="alert alert-info text-dark py-2"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is looking things up and writing a reply…</div>';
            } else if (t.aiState === 'failed' && t.aiError && !(dr && dr.source === 'ai')) {
                html += '<div class="vds-warn mb-2"><i class="bx bx-error-circle me-1"></i>The AI could not write a reply: ' + esc(t.aiError) + '</div>';
            }
            if (dr) {
                if (dr.source === 'ai') {
                    html += '<div class="mb-2"><span class="badge bg-info text-white"><i class="bx bx-bot me-1"></i>Written by the AI</span> <small class="text-secondary">' + esc(dr.at) + '</small>'
                        + (dr.summary ? '<div class="small text-dark mt-1"><strong>What they need:</strong> ' + esc(dr.summary) + '</div>' : '')
                        + (dr.note ? '<div class="small text-secondary">Your note for the AI: "' + esc(dr.note) + '"</div>' : '') + '</div>';
                    if (dr.forOlder) html += '<div class="vds-warn mb-2"><i class="bx bx-error me-1"></i>They wrote again after the AI wrote this. Write again, or change it before sending.</div>';
                } else if (dr.status === 'draft') {
                    html += '<div class="mb-2"><span class="badge bg-light text-dark"><i class="bx bx-save me-1"></i>Saved draft</span> <small class="text-secondary">' + esc(dr.at) + '</small></div>';
                }
                if (dr.status === 'failed') {
                    html += '<div class="alert alert-danger py-2 text-dark"><i class="bx bx-error-circle me-1"></i><strong>Not sent.</strong> ' + esc(dr.error || '') + ' Change it if needed and press Approve and send to try again.</div>';
                } else if (dr.status === 'unknown') {
                    html += '<div class="alert alert-danger py-2 text-dark"><i class="bx bx-help-circle me-1"></i><strong>Not sure it was sent.</strong> ' + esc(dr.error || '')
                        + '<div class="mt-1">Look in the support mailbox\'s Sent folder first, so they do not get it twice.</div>'
                        + '<div class="mt-2 d-flex gap-2"><button type="button" class="btn btn-sm btn-success" id="vdsItWent"><i class="bx bx-check me-1"></i>It went</button>'
                        + '<button type="button" class="btn btn-sm btn-outline-danger" id="vdsSendAgain"><i class="bx bx-send me-1"></i>It did not go: send it again</button></div></div>';
                } else if (dr.status === 'sending') {
                    html += '<div class="alert alert-info py-2 text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>Sending…</div>';
                }
            }
            $('#vdsDraftState').html(html);
            var locked = dr && (dr.status === 'unknown' || dr.status === 'sending');
            $('#vdsBody, #vdsSubjectIn, #vdsCc, #vdsSave, #vdsSend, #vdsDiscard').prop('disabled', !!locked);
            renderResearch(dr);
            checkFields();
        }

        function actionRow(a, tick) {
            var can = a.status === 'proposed' || a.status === 'failed';
            var btns = '';
            if (a.status === 'proposed') {
                btns = '<button type="button" class="btn btn-sm btn-soft-success vds-a" data-do="action_approve" data-id="' + a.id + '">Do it now</button>'
                    + '<button type="button" class="btn btn-sm btn-light vds-a" data-do="action_reject" data-id="' + a.id + '">Reject</button>';
            } else if (a.status === 'failed') {
                btns = '<button type="button" class="btn btn-sm btn-soft-warning vds-a" data-do="action_retry" data-id="' + a.id + '">Try again</button>'
                    + '<button type="button" class="btn btn-sm btn-light vds-a" data-do="action_reject" data-id="' + a.id + '">Reject</button>';
            } else if (a.status === 'unknown') {
                btns = '<button type="button" class="btn btn-sm btn-soft-warning vds-a" data-do="action_retry" data-id="' + a.id + '">Try again</button>'
                    + '<button type="button" class="btn btn-sm btn-light vds-a" data-do="action_done" data-id="' + a.id + '">It was done</button>';
            }
            return '<div class="vds-action vds-' + esc(a.status) + '"><div class="d-flex align-items-start gap-2">'
                + (tick && can ? '<input type="checkbox" class="form-check-input mt-1 vds-tick" value="' + a.id + '"' + (a.status === 'proposed' ? ' checked' : '') + ' aria-label="Do this with the reply">' : '')
                + '<div class="flex-grow-1"><div class="text-dark">' + esc(a.label) + '</div>'
                + (a.why ? '<div class="small text-secondary">' + (a.by === 'ai' ? 'The AI: ' : '') + esc(a.why) + '</div>' : '')
                + (a.error ? '<div class="small text-danger">' + esc(a.error) + '</div>' : '')
                + (a.said ? '<div class="small text-secondary">' + esc(a.said) + '</div>' : '')
                + '<div class="small mt-1">' + vds.action(a.status) + (a.approvedBy ? ' <span class="text-secondary">by ' + esc(a.approvedBy) + ' · ' + esc(a.at) + '</span>' : '') + '</div></div>'
                + (btns ? '<div class="d-flex flex-column gap-1">' + btns + '</div>' : '') + '</div></div>';
        }

        function renderActions(d) {
            var dr = d.draft, mine = [], others = [];
            (d.actions || []).forEach(function (a) {
                if (dr && a.draftId === dr.id) mine.push(a); else others.push(a);
            });
            mine.sort(function (a, b) { return a.id - b.id; });
            $('#vdsProposed').html(mine.length ? '<div class="small text-dark fw-semibold mb-1"><i class="bx bx-list-check me-1"></i>Changes proposed with this reply</div>'
                + '<div class="small text-secondary mb-2">Nothing is changed until you approve. The ticked ones are done first when you press the green button; if one does not work, the email is not sent.</div>'
                + mine.map(function (a) { return actionRow(a, true); }).join('') : '');
            $('#vdsActionsCard').toggleClass('d-none', !others.length);
            $('#vdsActions').html(others.slice(0, 20).map(function (a) { return actionRow(a, false); }).join(''));
            sendLabel();
        }

        function sendLabel() {
            var n = $('#vdsProposed .vds-tick:checked').length;
            $('#vdsSend span').text(n ? 'Approve reply and the ' + n + ' ticked change' + (n === 1 ? '' : 's') : 'Approve and send');
        }

        function renderResearch(dr) {
            if (!dr || !dr.research || !dr.research.length) { $('#vdsResearch').html(''); return; }
            var items = dr.research.map(function (r) {
                var icon = r.tool === 'check' ? '<i class="bx bx-block text-warning"></i>' : (r.ok ? '<i class="bx bx-check-circle text-success"></i>' : '<i class="bx bx-x-circle text-danger"></i>');
                var args = r.args && Object.keys(r.args).length ? ' <small class="text-secondary">' + esc(Object.keys(r.args).map(function (k) { return k + ': ' + r.args[k]; }).join(', ')) + '</small>' : '';
                return '<li>' + icon + ' <strong class="text-dark">' + esc(TOOL[r.tool] || r.tool) + '</strong>' + args
                    + (r.summary ? '<div class="text-dark">' + esc(r.summary) + '</div>' : '') + (r.error ? '<div class="text-danger">' + esc(r.error) + '</div>' : '') + '</li>';
            }).join('');
            $('#vdsResearch').html('<a class="small text-primary" data-bs-toggle="collapse" href="#vdsResearchList" role="button"><i class="bx bx-search-alt me-1"></i>What the AI looked at ('
                + dr.research.filter(function (r) { return r.tool !== 'check'; }).length + ')</a>'
                + '<div class="collapse" id="vdsResearchList"><ul class="list-unstyled vds-research mt-2 mb-0">' + items + '</ul></div>');
        }

        function renderOthers(list) {
            $('#vdsOthersCard').toggleClass('d-none', !list.length);
            $('#vdsOthers').html(list.map(function (o) {
                return '<div class="small mb-1"><a href="' + esc(o.url) + '" class="vds-num">' + esc(o.number) + '</a> <span class="text-dark">' + esc(o.subject) + '</span> '
                    + '<span class="text-secondary">· ' + esc(o.status) + ' · ' + esc(o.at) + '</span></div>';
            }).join(''));
        }

        function renderEvents(list) {
            if (!list.length) { $('#vdsEvents').html('<p class="text-secondary small mb-0">Nothing yet.</p>'); return; }
            var rows = list.map(function (e, i) {
                return '<div class="vds-event' + (i >= 12 ? ' d-none vds-more' : '') + '"><div class="text-dark">' + esc(e.message) + '</div><div class="text-secondary">' + esc(e.at) + '</div></div>';
            }).join('');
            $('#vdsEvents').html(rows + (list.length > 12 ? '<button type="button" class="btn btn-link btn-sm p-0 mt-1" id="vdsEventsAll">Show all ' + list.length + '</button>' : ''));
        }

        // ------------------------------------------------------------ Keap and course access

        function renderPanels(p) {
            panels = p;
            var k = p.keap, c = p.course, t = data ? data.ticket : { email: '' }, html = '';
            if (!k.ready) {
                html = '<p class="text-secondary small mb-0">Keap is not connected. Add its key in <a href="' + esc(urls.settings) + '">Settings</a>.</p>';
            } else if (k.error) {
                html = '<p class="text-danger small mb-0"><i class="bx bx-error-circle me-1"></i>' + esc(k.error) + '</p>';
            } else if (!k.contact) {
                html = '<p class="text-dark small mb-1">No Keap contact has ' + esc(t.email) + '.</p><a class="small" href="' + esc(urls.keap) + '?q=' + encodeURIComponent(t.name || t.email) + '">Search Keap by name</a>';
            } else {
                var ct = k.contact;
                html += '<div class="d-flex align-items-baseline gap-2 mb-1"><strong class="text-dark">' + esc(ct.name || ct.email) + '</strong><small class="text-secondary">#' + esc(ct.id) + '</small>'
                    + (ct.url ? '<a class="small ms-auto" href="' + esc(ct.url) + '" target="_blank" rel="noopener">Open in Keap <i class="bx bx-link-external"></i></a>' : '') + '</div>';
                if (k.contacts && k.contacts.length > 1) html += '<div class="vds-warn small mb-2">' + k.contacts.length + ' Keap contacts have this email. This is the first one.</div>';
                html += '<dl class="vds-kv mb-2">';
                html += '<dt>Emails</dt><dd>' + esc((ct.emails || []).map(function (e) { return e.email; }).join(', ')) + '</dd>';
                if (ct.phones && ct.phones.length) html += '<dt>Phone</dt><dd>' + esc(ct.phones.map(function (x) { return x.number; }).join(', ')) + '</dd>';
                if (ct.company) html += '<dt>Company</dt><dd>' + esc(ct.company) + '</dd>';
                if (ct.created) html += '<dt>Contact since</dt><dd>' + vds.date(ct.created, false) + '</dd>';
                (ct.custom_fields || []).slice(0, 8).forEach(function (f) { html += '<dt>' + esc(f.label) + '</dt><dd>' + esc(f.value) + '</dd>'; });
                html += '</dl>';
                html += '<div class="small text-secondary mb-1">Tags (' + (ct.tags || []).length + ')</div><div class="mb-2 vds-scroll" style="max-height:10rem">'
                    + ((ct.tags || []).map(function (g) {
                        return '<span class="vds-tag" title="' + esc(g.applied ? 'Applied ' + g.applied : '') + '">' + esc(g.name || ('Tag ' + g.id))
                            + (g.applied ? ' <small>' + vds.date(g.applied, false) + '</small>' : '')
                            + '<button type="button" class="vds-tag-x" data-id="' + esc(g.id) + '" data-name="' + esc(g.name) + '" title="Remove this tag"><i class="bx bx-x"></i></button></span>';
                    }).join('') || '<span class="text-secondary small">No tag.</span>') + '</div>';
                if (k.ordersError) html += '<div class="small text-danger mb-1">Orders: ' + esc(k.ordersError) + '</div>';
                if (k.orders && k.orders.length) {
                    html += '<div class="small text-secondary mb-1">Last orders</div>' + k.orders.map(function (o) {
                        return '<div class="small"><span class="text-dark">' + esc(o.title || ('Order ' + o.id)) + '</span> <span class="text-secondary">· ' + esc(o.total) + ' · ' + esc(o.status) + ' · ' + vds.date(o.date, false) + '</span></div>';
                    }).join('');
                }
                html += '<div class="d-flex flex-wrap gap-1 mt-2">'
                    + '<button type="button" class="btn btn-light btn-sm" id="vdsApplyTag"><i class="bx bx-purchase-tag me-1"></i>Apply a tag</button>'
                    + '<button type="button" class="btn btn-light btn-sm" id="vdsAddSeq"><i class="bx bx-git-branch me-1"></i>Campaign</button>'
                    + '<button type="button" class="btn btn-light btn-sm" id="vdsAddKeapNote"><i class="bx bx-note me-1"></i>Keap note</button>'
                    + '<a class="btn btn-light btn-sm" href="' + esc(urls.keap) + '?id=' + encodeURIComponent(ct.id) + '"><i class="bx bx-id-card me-1"></i>Explorer</a></div>';
            }
            $('#vdsKeap').html(html);

            html = '';
            if (!c.ready) {
                html = '<p class="text-secondary small mb-1">' + esc(c.missing.message) + '</p>' + (c.missing.url ? '<a class="small" href="' + esc(c.missing.url) + '">WordPress sites</a>' : '');
            } else if (c.error) {
                html = '<p class="text-danger small mb-0"><i class="bx bx-error-circle me-1"></i>' + esc(c.error) + '</p>';
            } else if (!c.data || !c.data.found) {
                html = '<p class="text-dark small mb-0">The course site has no account with ' + esc(t.email) + '.</p>';
            } else {
                var u = c.data.user || {};
                html += '<dl class="vds-kv mb-2"><dt>Account</dt><dd>' + esc(u.name || u.login) + ' <small class="text-secondary">(' + esc(u.login) + ')</small></dd>'
                    + (u.last_login ? '<dt>Last sign-in</dt><dd>' + vds.date(u.last_login) + '</dd>' : '<dt>Last sign-in</dt><dd class="text-secondary">Not known</dd>')
                    + (u.registered ? '<dt>Since</dt><dd>' + vds.date(u.registered, false) + '</dd>' : '') + '</dl>';
                var courses = c.data.courses || [];
                html += courses.map(function (co) {
                    var b = co.access ? '<span class="badge bg-success text-white">Has access</span>' : '<span class="badge bg-warning text-dark">No access</span>';
                    var btn = co.access
                        ? '<button type="button" class="btn btn-link btn-sm p-0 text-danger vds-course" data-do="unenroll" data-id="' + co.id + '" data-title="' + esc(co.title) + '">Remove access</button>'
                        : (co.tags_needed.length && k.ready
                            ? '<button type="button" class="btn btn-soft-success btn-sm vds-course" data-do="give_tags" data-id="' + co.id + '" data-title="' + esc(co.title) + '">Give access (Keap tag)</button> '
                            : '') + '<button type="button" class="btn btn-light btn-sm vds-course" data-do="enroll" data-id="' + co.id + '" data-title="' + esc(co.title) + '">Enrol directly</button>';
                    return '<div class="vds-course"><div class="d-flex gap-2 align-items-start"><div class="text-dark small me-auto">' + esc(co.title) + '</div>' + b + '</div>'
                        + (co.access ? '<div class="progress my-1"><div class="progress-bar bg-success" style="width:' + Math.max(0, Math.min(100, co.percent)) + '%"></div></div>'
                            + '<div class="small text-secondary">' + co.steps_done + ' of ' + co.steps_total + ' steps' + (co.last_activity ? ' · last ' + vds.date(co.last_activity, false) : '') + '</div>' : '')
                        + (co.tags_needed.length ? '<div class="small text-secondary">Keap tag' + (co.tags_needed.length === 1 ? '' : 's') + ' for it: ' + esc(co.tags_needed.join(', ')) + '</div>' : '')
                        + '<div class="mt-1">' + btn + '</div></div>';
                }).join('') || '<p class="text-secondary small">No course on the course site.</p>';
                html += '<div class="d-flex flex-wrap gap-1 mt-2">'
                    + '<button type="button" class="btn btn-light btn-sm vds-course" data-do="sync"><i class="bx bx-sync me-1"></i>Read their Keap tags again</button>'
                    + '<button type="button" class="btn btn-light btn-sm" id="vdsInsertLink"><i class="bx bx-key me-1"></i>Password link in the reply</button>'
                    + '<button type="button" class="btn btn-light btn-sm" id="vdsMakeLink" title="Make a link now, to copy"><i class="bx bx-link me-1"></i>Make a link now</button></div>';
            }
            $('#vdsCourse').html(html);
        }

        function loadPanels(fresh) {
            if (fresh) { $('#vdsKeap, #vdsCourse').html('<div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading again…</div>'); }
            vds.get(urls.panels, { fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsKeap, #vdsCourse').html('<p class="text-danger small mb-0">' + esc(r.message) + '</p>'); return; }
                renderPanels(r.data);
            });
        }

        // ------------------------------------------------------------ loading and polling

        function load(seen) {
            return vds.get(urls.data, { seen: seen ? 1 : 0 }, null, { quiet: true, quietError: !seen }).then(function (r) {
                if (r.success) render(r.data, false);
                return r;
            });
        }

        function schedule(ms) {
            clearTimeout(polling);
            polling = setTimeout(function () {
                if (document.hidden) { schedule(ms); return; }
                load(false);
            }, ms);
        }

        // ------------------------------------------------------------ the reply box

        function checkFields() {
            var text = $('#vdsBody').val() + ' ' + $('#vdsSubjectIn').val(), re = /\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}/gi, m, bad = [];
            while ((m = re.exec(text))) {
                if (FIELDS.indexOf(m[1].toLowerCase()) === -1 && bad.indexOf(m[0]) === -1) bad.push(m[0]);
            }
            $('#vdsUnknown').toggleClass('d-none', !bad.length).html(bad.length
                ? '<i class="bx bx-error me-1"></i>DS AXIS does not know ' + esc(bad.join(', ')) + ': ' + (bad.length === 1 ? 'it' : 'they') + ' would be sent as written. Fix the spelling or pick one from Merge field.' : '');
            return bad;
        }

        function insertAtCursor(value) {
            var el = document.getElementById('vdsBody'), s = el.selectionStart || 0, e = el.selectionEnd || 0;
            el.value = el.value.slice(0, s) + value + el.value.slice(e);
            el.selectionStart = el.selectionEnd = s + value.length;
            el.focus();
            dirty = true;
            checkFields();
        }

        function reply() {
            return { draftId: draftId || '', subject: $('#vdsSubjectIn').val(), body: $('#vdsBody').val(), cc: $('#vdsCc').val() };
        }

        function ticked() {
            return $('#vdsProposed .vds-tick:checked').map(function () { return this.value; }).get();
        }

        function send(extra) {
            var ids = ticked();
            var labels = (data.actions || []).filter(function (a) { return ids.indexOf(String(a.id)) !== -1; }).map(function (a) { return a.label; });
            var body = '<p class="mb-2">Send this reply to <strong>' + esc(data.ticket.email) + '</strong>' + ($('#vdsCc').val() ? ' (Cc ' + esc($('#vdsCc').val()) + ')' : '') + '?</p>'
                + (labels.length ? '<p class="mb-1">These changes are done first:</p><ul class="mb-2">' + labels.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul>' : '')
                + (/\{\s*password_link\s*\}/i.test($('#vdsBody').val()) ? '<p class="small text-secondary mb-1"><i class="bx bx-key me-1"></i>A new password link is made for them when it is sent.</p>' : '')
                + '<p class="small text-secondary mb-0">After sending: ' + esc($('#vdsStatusAfter option:selected').text()) + '.</p>';
            return vds.confirm({ title: extra && extra.again ? 'Send it again?' : 'Approve and send', body: body, ok: extra && extra.again ? 'Send it again' : 'Approve and send' }).then(function (yes) {
                if (!yes) return;
                var payload = $.extend({ action: 'send', statusAfter: $('#vdsStatusAfter').val(), actionIds: ids }, reply(), extra || {});
                dirty = false;
                return act(payload, $('#vdsSend'), { quietError: true, busy: 'Sending…' }).then(function (r) {
                    if (r.success) return;
                    if (r.data && r.data.needsConfirm) {
                        return vds.confirm({ title: 'Unknown merge fields', body: '<p>' + esc(r.message) + '</p><p class="mb-0">Send it like that?</p>', ok: 'Send it like that', danger: true }).then(function (y) {
                            if (y) act($.extend(payload, { confirmed: 1 }), $('#vdsSend'), { busy: 'Sending…' });
                        });
                    }
                    toastr.error(r.message);
                });
            });
        }

        // ------------------------------------------------------------ events

        $('#vdsReplyCard .nav-link').on('click', function () {
            $('#vdsReplyCard .nav-link').removeClass('active');
            $(this).addClass('active');
            var note = $(this).data('pane') === 'note';
            $('#vdsReplyPane').toggleClass('d-none', note);
            $('#vdsNotePane').toggleClass('d-none', !note);
        });

        $('#vdsBody, #vdsSubjectIn, #vdsCc').on('input', function () { dirty = true; checkFields(); });
        $(document).on('click', '[data-field]', function () { insertAtCursor('{' + $(this).data('field') + '}'); });
        $(document).on('change', '.vds-tick', sendLabel);

        $('#vdsTemplate').on('change', function () {
            var id = $(this).val(), $sel = $(this);
            if (!id) return;
            var go = function () {
                act({ action: 'template', templateId: id }, null, { quiet: true }).then(function (r) {
                    $sel.val('');
                    if (!r.success) return;
                    $('#vdsBody').val(r.data.body);
                    if (r.data.subject) $('#vdsSubjectIn').val(r.data.subject);
                    dirty = true;
                    checkFields();
                    var notes = (r.data.notes || []).concat((r.data.empty || []).length ? ['Nothing to fill in for ' + r.data.empty.join(', ') + '.'] : []);
                    if (notes.length) toastr.warning(notes.join(' '));
                });
            };
            if ($.trim($('#vdsBody').val()) !== '') {
                vds.confirm({ title: 'Use this template?', body: '<p class="mb-0">It replaces the words in the reply box.</p>', ok: 'Use it' }).then(function (y) { if (y) go(); else $sel.val(''); });
            } else {
                go();
            }
        });

        function writeAi(note) {
            var go = function () {
                dirty = false;
                act({ action: 'ai', note: note || '' }, $('#vdsAi'), { busy: 'The AI is writing…', timeout: 300000 });
            };
            if (dirty && $.trim($('#vdsBody').val()) !== '') {
                vds.confirm({ title: 'Write with AI?', body: '<p class="mb-0">The AI\'s reply replaces the words in the box.</p>', ok: 'Write with AI' }).then(function (y) { if (y) go(); });
            } else {
                go();
            }
        }
        $('#vdsAi').on('click', function () { writeAi(''); });
        $('#vdsAiNote').on('click', function () {
            vds.ask({ title: 'Write again with a note', help: 'Tell the AI what to change or what it should know, e.g. "She paid by bank transfer, give her access" or "shorter".', ok: 'Write again', placeholder: 'A note for the AI' })
                .then(function (note) { if (note) writeAi(note); });
        });

        $('#vdsPreview').on('click', function () {
            act({ action: 'preview', body: $('#vdsBody').val() }, $(this), { quiet: true }).then(function (r) {
                if (!r.success) return;
                var x = r.data, html = '<div class="vds-msg vds-out mb-2 ms-0"><div class="vds-msg-body vds-pre">' + vds.text(x.text) + '</div></div>';
                if (x.unknown && x.unknown.length) html += '<div class="vds-warn mb-2">Not known, sent as written: ' + esc(x.unknown.join(', ')) + '</div>';
                if (x.empty && x.empty.length) html += '<div class="vds-warn mb-2">Nothing to fill in for: ' + esc(x.empty.join(', ')) + '</div>';
                (x.notes || []).forEach(function (n) { html += '<div class="small text-secondary">' + esc(n) + '</div>'; });
                html += '<div class="small text-secondary mt-2">The signature and their email quoted below are added when it is sent.</div>';
                $('#vdsPreviewBody').html(html);
                $('#vdsPreviewModal').modal('show');
            });
        });

        $('#vdsSave').on('click', function () {
            dirty = false;
            act($.extend({ action: 'save' }, reply()), $(this));
        });
        $('#vdsDiscard').on('click', function () {
            if (!draftId) { $('#vdsBody').val(''); dirty = false; checkFields(); return; }
            vds.confirm({ title: 'Throw away this draft?', body: '<p class="mb-0">Nothing is sent. The changes proposed with it are rejected.</p>', ok: 'Throw it away', danger: true }).then(function (y) {
                if (!y) return;
                dirty = false;
                act({ action: 'discard', draftId: draftId }, $('#vdsDiscard'));
            });
        });
        $('#vdsSend').on('click', function () {
            if ($.trim($('#vdsBody').val()) === '') { toastr.error('Write the reply first.'); return; }
            send(null);
        });
        $(document).on('click', '#vdsItWent', function () {
            vds.confirm({ title: 'It went?', body: '<p class="mb-0">You found it in the Sent folder: it is kept in the ticket as sent, and nothing is sent now.</p>', ok: 'Yes, it went' }).then(function (y) {
                if (y) act({ action: 'sent', draftId: draftId }, $('#vdsItWent'));
            });
        });
        $(document).on('click', '#vdsSendAgain', function () { send({ again: 1 }); });
        $(document).on('click', '#vdsLoadDraft', function () { dirty = false; render(data, false); });

        $(document).on('click', '.vds-a', function () {
            var $b = $(this), what = $b.data('do'), id = $b.data('id');
            var a = (data.actions || []).filter(function (x) { return x.id === id; })[0] || { label: '' };
            var texts = {
                action_approve: ['Do this now?', 'It is done now, before the reply is sent.', 'Do it now', false],
                action_retry: ['Try again?', 'Make sure it was not done already.', 'Try again', false],
                action_reject: ['Reject this change?', 'Nothing is changed.', 'Reject', true],
                action_done: ['It was done?', 'You checked that it was done. It is marked done and not tried again.', 'Mark as done', false],
            }[what];
            vds.confirm({ title: texts[0], body: '<p class="mb-1"><strong>' + esc(a.label) + '</strong></p><p class="mb-0 text-secondary">' + esc(texts[1]) + '</p>', ok: texts[2], danger: texts[3] }).then(function (y) {
                if (y) act({ action: what, actionId: id }, $b).then(function (r) { if (r.success && what !== 'action_reject') loadPanels(false); });
            });
        });

        $('#vdsNoteAdd').on('click', function () {
            var text = $.trim($('#vdsNote').val());
            if (!text) { toastr.error('Write the note first.'); return; }
            act({ action: 'note', text: text }, $(this)).then(function (r) { if (r.success) $('#vdsNote').val(''); });
        });

        $('#vdsStatus').on('change', function () { act({ action: 'status', status: $(this).val() }); });
        $('#vdsPriority').on('change', function () { act({ action: 'priority', priority: $(this).val() }); });
        $('#vdsAssignee').on('change', function () { act({ action: 'assign', assigneeId: $(this).val() }); });
        $('#vdsTagsSave').on('click', function () { act({ action: 'tags', tags: $('#vdsTags').val() }, $(this)); });
        $('#vdsUnreadBtn').on('click', function () { act({ action: 'read', unread: $(this).data('unread') }, $(this)); });
        $('#vdsDelete').on('click', function () {
            vds.confirm({ title: 'Delete this ticket?', body: '<p class="mb-0">It leaves the lists. Its emails are kept in the database.</p>', ok: 'Delete', danger: true }).then(function (y) {
                if (y) act({ action: 'delete' }, $('#vdsDelete')).then(function (r) { if (r.success && r.data.url) window.location.href = r.data.url; });
            });
        });
        $(document).on('click', '#vdsEventsAll', function () { $('#vdsEvents .vds-more').removeClass('d-none'); $(this).remove(); });

        // Keap from the ticket (each change confirmed, then logged on the ticket)
        function keapAct(payload, $btn) {
            return vds.post(urls.keapAct, $.extend({ ticketId: TICKET_ID }, payload), $btn).then(function (r) {
                if (r.success) { loadPanels(false); load(false); }
                return r;
            });
        }
        function contact() { return panels && panels.keap && panels.keap.contact; }

        $(document).on('click', '.vds-fresh', function () { loadPanels(true); });
        $(document).on('click', '#vdsApplyTag', function () {
            var ct = contact();
            if (!ct) return;
            vds.pickTag(urls.lists, 'Apply a tag to ' + (ct.name || ct.email), (ct.tags || []).map(function (g) { return String(g.id); })).then(function (tag) {
                if (!tag) return;
                vds.confirm({ title: 'Apply this tag?', body: '<p class="mb-0">Apply <strong>' + esc(tag.name) + '</strong> to ' + esc(ct.name || ct.email) + ' in Keap. Campaigns that start with this tag start for them.</p>', ok: 'Apply the tag' })
                    .then(function (y) { if (y) keapAct({ action: 'apply_tag', contactId: ct.id, tagId: tag.id }); });
            });
        });
        $(document).on('click', '.vds-tag-x', function () {
            var ct = contact(), id = String($(this).data('id')), name = String($(this).data('name'));
            if (!ct) return;
            vds.confirm({ title: 'Remove this tag?', body: '<p class="mb-0">Remove <strong>' + esc(name) + '</strong> from ' + esc(ct.name || ct.email) + ' in Keap. If a course needs it, they lose access once the course site reads their tags.</p>', ok: 'Remove the tag', danger: true })
                .then(function (y) { if (y) keapAct({ action: 'remove_tag', contactId: ct.id, tagId: id }); });
        });
        $(document).on('click', '#vdsAddSeq', function () {
            var ct = contact();
            if (!ct) return;
            vds.pickSequence(urls.lists).then(function (s) {
                if (!s) return;
                vds.confirm({ title: 'Put them in this sequence?', body: '<p class="mb-0">Put ' + esc(ct.name || ct.email) + ' in <strong>' + esc(s.campaignName) + ' › ' + esc(s.sequenceName) + '</strong>. Keap may send them its emails.</p>', ok: 'Put them in it' })
                    .then(function (y) { if (y) keapAct({ action: 'add_sequence', contactId: ct.id, campaignId: s.campaignId, sequenceId: s.sequenceId }); });
            });
        });
        $(document).on('click', '#vdsAddKeapNote', function () {
            var ct = contact();
            if (!ct) return;
            vds.ask({ title: 'A note on the Keap contact', help: 'Kept on ' + (ct.name || ct.email) + '\'s contact in Keap (with the ticket number).', ok: 'Add the note', value: data.ticket.number + ': ' })
                .then(function (text) { if (text) keapAct({ action: 'add_note', contactId: ct.id, title: 'Support ' + data.ticket.number, text: text }); });
        });

        // course access from the ticket
        $(document).on('click', '.vds-course', function () {
            var $b = $(this), what = $b.data('do'), id = $b.data('id'), title = String($b.data('title') || ''), email = data.ticket.email;
            var texts = {
                give_tags: ['Give access by Keap tag?', 'DS AXIS applies the Keap tag' + ' the course needs to ' + email + ', then the course site reads their tags again.', 'Give access'],
                enroll: ['Enrol directly?', 'The course site gives ' + email + ' access to "' + title + '" now, without a Keap tag.', 'Enrol'],
                unenroll: ['Remove access?', email + ' can no longer open "' + title + '". If their Keap tags give it, the course site may give it back.', 'Remove access'],
                sync: ['Read their Keap tags again?', 'The course site reads ' + email + '\'s Keap tags again, so access follows them.', 'Read them again'],
            }[what];
            vds.confirm({ title: texts[0], body: '<p class="mb-0">' + esc(texts[1]) + '</p>', ok: texts[2], danger: what === 'unenroll' }).then(function (y) {
                if (!y) return;
                vds.post(urls.accessAct, { action: what, email: email, courseId: id || '', ticketId: TICKET_ID }, $b, { busy: 'Working…' }).then(function () { loadPanels(false); load(false); });
            });
        });
        $(document).on('click', '#vdsInsertLink', function () {
            $('#vdsReplyCard .nav-link[data-pane=reply]').trigger('click');
            insertAtCursor('{password_link}');
            toastr.info('The link is made when the reply is sent, and it is not kept in the ticket.');
        });
        $(document).on('click', '#vdsMakeLink', function () {
            var email = data.ticket.email;
            vds.confirm({ title: 'Make a password link now?', body: '<p class="mb-0">A link for ' + esc(email) + ' to set a new password. Anyone with it can use it, so send it only to them.</p>', ok: 'Make the link' }).then(function (y) {
                if (!y) return;
                vds.post(urls.keapAct, { action: 'password_link', email: email, ticketId: TICKET_ID }, $('#vdsMakeLink'), { quiet: true }).then(function (r) {
                    if (!r.success) return;
                    $('#vdsLinkFor').text('For ' + r.data.email + ' (it works ' + r.data.hours + ' hours):');
                    $('#vdsLinkUrl').text(r.data.url);
                    $('#vdsLinkCopy').off('click').on('click', function () { vds.copy(r.data.url); });
                    $('#vdsLinkModal').modal('show');
                    load(false);
                });
            });
        });

        window.addEventListener('beforeunload', function (e) {
            if (dirty && $.trim($('#vdsBody').val()) !== '') { e.preventDefault(); e.returnValue = ''; }
        });

        load(true).then(function () { loadPanels(false); });
    })();
</script>
@endsection
