@extends('layouts.master')

@section('title') {{ $c->label() }} - CRM @endsection

@section('css')
@include('crm::partials._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') CRM @endslot
        @slot('title') Contact @endslot
    @endcomponent

    <div id="crm">
        @include('crm::partials._nav', ['tab' => 'contacts'])

        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <a href="{{ route('crm.contacts') }}" class="small"><i class="bx bx-arrow-back me-1"></i>All contacts</a>
                <h4 class="mb-0 mt-1 text-dark" id="title">{{ $c->label() }}</h4>
                <div class="mt-1" id="headBadges"></div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" id="btnEmail"><i class="bx bx-envelope me-1"></i>Email</button>
                <button type="button" class="btn btn-light" id="btnFlow"><i class="bx bx-git-branch me-1"></i>Put in a flow</button>
                <div class="dropdown">
                    <button type="button" class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">More</button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <button type="button" class="dropdown-item" id="btnDne"></button>
                        <button type="button" class="dropdown-item" id="btnRefresh"><i class="bx bx-refresh me-1"></i>Bring up to date from Lead Finder</button>
                        <div class="dropdown-divider"></div>
                        <button type="button" class="dropdown-item text-danger" id="btnDelete"><i class="bx bx-trash me-1"></i>Delete the contact</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-5 crm-side">
                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-id-card"></i>Details <button type="button" class="btn btn-sm btn-light ms-auto" id="btnEdit"><i class="bx bx-edit me-1"></i>Change</button></h5>
                    <dl class="crm-kv" id="detailsView"></dl>
                    <form id="detailsForm" class="d-none" novalidate>
                        <div class="row g-2" id="detailsInputs"></div>
                        <div id="fieldInputs"></div>
                        <div class="d-flex gap-2 mt-3"><button type="button" class="btn btn-primary" id="btnSave"><i class="bx bx-save me-1"></i>Save</button><button type="button" class="btn btn-light" id="btnCancel">Cancel</button></div>
                    </form>
                </div></div>

                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-buildings"></i>Our companies</h5>
                    <div id="companies"></div>
                    <div class="input-group input-group-sm mt-2" style="max-width: 20rem;">
                        <select class="form-select" id="addCompany" aria-label="Add to one of our companies"></select>
                        <button type="button" class="btn btn-light" id="btnAddCompany">Add</button>
                    </div>
                </div></div>

                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-purchase-tag-alt"></i>Tags</h5>
                    <div id="tags"></div>
                    <div class="input-group input-group-sm mt-2" style="max-width: 20rem;">
                        <select class="form-select" id="addTag" aria-label="Add a tag"></select>
                        <button type="button" class="btn btn-light" id="btnAddTag">Add</button>
                    </div>
                </div></div>

                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-envelope-open"></i>Their email</h5>
                    <dl class="crm-kv" id="mailStats"></dl>
                    <p class="small text-secondary mt-2 mb-0">Opens are a rough sign: some mail apps open every email by themselves. A reply is the sure one.</p>
                </div></div>

                @if ($leads)
                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-target-lock"></i>In Lead Finder</h5>
                    @foreach ($leads as $l)
                        <div class="d-flex justify-content-between small py-1">
                            @if ($l['url'])<a href="{{ $l['url'] }}">{{ $l['name'] }}</a>@else<span class="text-dark">{{ $l['name'] }}</span>@endif
                            <span class="text-secondary">{{ str_replace('_', ' ', $l['status']) }} · {{ $l['added'] }}</span>
                        </div>
                    @endforeach
                </div></div>
                @endif
            </div>

            <div class="col-lg-7">
                <div class="card"><div class="card-body">
                    <ul class="nav nav-tabs mb-3" role="tablist">
                        <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabTimeline" type="button" role="tab" aria-controls="tabTimeline" aria-selected="true"><i class="bx bx-history me-1"></i>Timeline</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabEmails" type="button" role="tab" aria-controls="tabEmails" aria-selected="false" id="tabEmailsBtn"><i class="bx bx-envelope me-1"></i>Emails</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabFlows" type="button" role="tab" aria-controls="tabFlows" aria-selected="false"><i class="bx bx-git-branch me-1"></i>Flows <span class="badge bg-light text-dark">{{ count($runs) }}</span></button></li>
                    </ul>
                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="tabTimeline" role="tabpanel">
                            <label class="form-label text-dark" for="note">Add a note</label>
                            <textarea class="form-control mb-2" id="note" rows="2" maxlength="5000" placeholder="What was said on a call, what they want, when to follow up..."></textarea>
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <button type="button" class="btn btn-sm btn-primary" id="btnNote"><i class="bx bx-note me-1"></i>Add the note</button>
                                <select class="form-select form-select-sm w-auto" id="tlType" aria-label="Show">
                                    <option value="">Everything</option><option value="note">Notes</option><option value="emailed">Emails written here</option><option value="status">Email status</option>
                                    <option value="flow">Flows</option><option value="tag">Tags</option><option value="company">Companies</option><option value="field">Changes</option>
                                </select>
                            </div>
                            <div id="timeline"></div>
                            <div class="text-center"><button type="button" class="btn btn-sm btn-light d-none" id="tlMore">Older</button></div>
                        </div>
                        <div class="tab-pane fade" id="tabEmails" role="tabpanel"><div id="emails"><div class="text-center text-secondary py-3"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div></div></div>
                        <div class="tab-pane fade" id="tabFlows" role="tabpanel">
                            @forelse ($runs as $r)
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 border-bottom">
                                    <div>
                                        @if ($r['url'])<a href="{{ $r['url'] }}" class="fw-semibold">{{ $r['flow'] }}</a>@else<span class="fw-semibold text-dark">{{ $r['flow'] }}</span>@endif
                                        <div class="small text-secondary">{{ $r['company'] }} · since {{ $r['started'] }}@if ($r['ended']) · {{ $r['ended'] }}@endif</div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        @php $badge = ['active' => 'bg-primary', 'done' => 'bg-success', 'stopped' => 'bg-secondary', 'failed' => 'bg-danger'][$r['status']] ?? 'bg-light text-dark'; @endphp
                                        <span class="badge {{ $badge }}">{{ ['active' => 'In it now', 'done' => 'Finished', 'stopped' => 'Stopped', 'failed' => 'Failed'][$r['status']] ?? $r['status'] }}</span>
                                        @if ($r['status'] === 'active' && $r['stopUrl'])<button type="button" class="btn btn-sm btn-light run-stop" data-url="{{ $r['stopUrl'] }}" data-id="{{ $r['id'] }}">Take out</button>@endif
                                    </div>
                                </div>
                            @empty
                                <div class="crm-empty"><i class="bx bx-git-branch"></i><p class="text-dark mt-2 mb-1">Not in a CRM flow yet.</p><small class="text-secondary">Put them in one with the button above.</small></div>
                            @endforelse
                        </div>
                    </div>
                </div></div>
            </div>
        </div>
    </div>

    {{-- email --}}
    <div class="modal fade crm-modal" id="emailModal" tabindex="-1" aria-labelledby="emailTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="emailTitle"><i class="bx bx-envelope text-primary me-2"></i>Email {{ $c->label() }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div class="mb-3"><label class="form-label" for="emFrom">From (one of our companies)</label><select class="form-select" id="emFrom"></select><div class="small mt-1" id="emFromNote"></div></div>
                    <div class="mb-2"><label class="form-label" for="emTo">To</label><input type="text" class="form-control" id="emTo" readonly value="{{ $c->email }}"></div>
                    <div class="mb-2"><label class="form-label" for="emCc">Cc (optional)</label><input type="text" class="form-control" id="emCc" maxlength="500" placeholder="Addresses separated by commas"></div>
                    <div class="mb-2"><label class="form-label" for="emSubject">Subject</label><input type="text" class="form-control" id="emSubject" maxlength="250"></div>
                    <div class="mb-1"><label class="form-label" for="emBody">Email</label><textarea class="form-control" id="emBody" rows="10" maxlength="20000"></textarea></div>
                    <div class="crm-tokens mb-1" data-for="emBody"></div>
                    <p class="small text-secondary mb-0">It goes through the Mailbox: it is kept in Mailbox &gt; Inbox with their answer, and on this page.</p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="emSend"><i class="bx bx-send me-1"></i>Send</button></div>
            </div>
        </div>
    </div>

    {{-- put in a flow --}}
    <div class="modal fade crm-modal" id="flowModal" tabindex="-1" aria-labelledby="flowTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="flowTitle"><i class="bx bx-git-branch text-primary me-2"></i>Put {{ $c->label() }} in an email flow</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><div id="flowList"></div></div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="flowPut" disabled><i class="bx bx-log-in-circle me-1"></i>Put in</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('crm::partials._js')
<script>
$(function () {
    const { esc, num, post, get, confirm, statusBadge, insertAt } = window.crm;
    const ID = {{ (int) $c->id }};
    const URLS = {
        save: @json(route('crm.contact.save')), del: @json(route('crm.contact.delete')), bulk: @json(route('crm.contacts.bulk')), refresh: @json(route('crm.contact.refresh')),
        timeline: @json(route('crm.contact.timeline')), note: @json(route('crm.contact.note')), noteDel: @json(route('crm.contact.note-delete')),
        info: @json(route('crm.contact.email-info')), email: @json(route('crm.contact.email')), flowOptions: @json(route('crm.flow-options')), flowPut: @json(route('crm.flow-put')),
        list: @json(route('crm.contacts')),
    };
    let C = @json($contact);
    const COMPANIES = @json($companies);
    const TAGS = @json($tags);
    const FIELDS = @json($fields);
    const STANDARD = @json($standard);
    const TOKENS = @json($tokens);
    const SOURCES = @json($sources);
    const company = (k) => COMPANIES.find((x) => x.key === k);
    const tag = (id) => TAGS.find((t) => +t.id === +id);
    const bulk = (action, extra) => post(URLS.bulk, Object.assign({ action: action, ids: [ID] }, extra || {}));

    function fieldValue(f, v) {
        if (v === undefined || v === null || v === '') return '';
        if (f.type === 'checkbox') return v === '1' || v === 1 || v === true ? 'Yes' : 'No';
        if (f.type === 'url') return '<a href="' + esc(v) + '" target="_blank" rel="noopener nofollow">' + esc(v) + '</a>';
        return esc(v);
    }
    function paint() {
        $('#title').text(C.label);
        $('#headBadges').html(statusBadge(C.status) + (C.cannot ? ' <span class="badge bg-warning text-dark"><i class="bx bx-block me-1"></i>Cannot be emailed: ' + esc(C.cannot) + '</span>' : ' <span class="badge bg-success">Can be emailed</span>')
            + ' <span class="badge bg-light text-dark">' + esc(SOURCES[C.source] || C.source) + '</span>' + (C.active ? ' <span class="small text-secondary ms-1">Last activity ' + esc(C.active) + '</span>' : ''));
        $('#btnDne').html(C.doNotEmail ? '<i class="bx bx-check-circle me-1"></i>Can be emailed again' : '<i class="bx bx-block me-1"></i>Mark "Do not email"');
        const rows = STANDARD.map((s) => { const v = C.details[s.key]; return v ? '<dt>' + esc(s.label) + '</dt><dd>' + (s.key === 'website' ? '<a href="' + esc(v) + '" target="_blank" rel="noopener nofollow">' + esc(v) + '</a>' : s.key === 'email' ? '<a href="#" class="em-open">' + esc(v) + '</a>' : esc(v)) + '</dd>' : ''; }).join('')
            + FIELDS.map((f) => { const v = fieldValue(f, C.fields[f.key]); return v ? '<dt>' + esc(f.label) + '</dt><dd>' + v + '</dd>' : ''; }).join('');
        $('#detailsView').html(rows || '<dd class="text-secondary">No details yet.</dd>');
        $('#companies').html((C.companies || []).map((x) => { const k = company(x.key); return '<span class="crm-chip"><span class="crm-dot" style="background:' + esc(k ? k.color : '#adb5bd') + '"></span>' + esc(k ? k.name : x.key)
            + ' <span class="text-secondary" title="How it was added">' + esc(x.source === 'auto' ? 'from Lead Finder' : x.source) + '</span><button type="button" class="c-off" data-key="' + esc(x.key) + '" aria-label="Take out of ' + esc(k ? k.name : x.key) + '"><i class="bx bx-x"></i></button></span>'; }).join('') || '<span class="small text-secondary">In none of our companies yet.</span>');
        const have = (C.companies || []).map((x) => x.key);
        $('#addCompany').html(COMPANIES.filter((k) => !have.includes(k.key)).map((k) => '<option value="' + esc(k.key) + '">' + esc(k.name) + '</option>').join(''));
        $('#tags').html((C.tags || []).map((id) => { const t = tag(id); return t ? '<span class="crm-chip"><span class="crm-dot" style="background:' + esc(t.color) + '"></span>' + esc(t.name) + '<button type="button" class="t-off" data-id="' + t.id + '" aria-label="Take the tag ' + esc(t.name) + ' off"><i class="bx bx-x"></i></button></span>' : ''; }).join('') || '<span class="small text-secondary">No tags.</span>');
        $('#addTag').html(TAGS.filter((t) => !(C.tags || []).map(Number).includes(+t.id)).map((t) => '<option value="' + t.id + '">' + esc(t.name) + '</option>').join('') + '<option value="new">+ A new tag...</option>');
        const kv = [['Emails sent', num(C.sent)], ['Opens', num(C.opens)], ['Replies', num(C.replies)], ['First opened', C.firstOpenedAt], ['Last opened', C.lastOpenedAt], ['Last replied', C.lastRepliedAt],
            ['Last emailed', C.lastEmailedAt], ['Bounced', C.bouncedAt], ['Do not email', C.doNotEmail ? (C.doNotEmailWhy || 'Yes') : null], ['Added', C.added]];
        $('#mailStats').html(kv.filter((x) => x[1]).map((x) => '<dt>' + esc(x[0]) + '</dt><dd>' + esc(x[1]) + '</dd>').join(''));
    }

    // ---------- details ----------
    function fieldInput(f) {
        const id = 'f-' + f.key, v = C.fields[f.key] ?? '';
        let input;
        if (f.type === 'textarea') input = '<textarea class="form-control" rows="2" id="' + id + '" data-field="' + esc(f.key) + '">' + esc(v) + '</textarea>';
        else if (f.type === 'select') input = '<select class="form-select" id="' + id + '" data-field="' + esc(f.key) + '"><option value="">-</option>' + (f.options || []).map((o) => '<option' + (o === v ? ' selected' : '') + '>' + esc(o) + '</option>').join('') + '</select>';
        else if (f.type === 'checkbox') return '<div class="col-md-6"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" id="' + id + '" data-field="' + esc(f.key) + '"' + (v === '1' ? ' checked' : '') + '><label class="form-check-label text-dark" for="' + id + '">' + esc(f.label) + '</label></div></div>';
        else input = '<input type="' + (f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : f.type === 'url' ? 'url' : 'text') + '" class="form-control" id="' + id + '" data-field="' + esc(f.key) + '" value="' + esc(v) + '">';
        return '<div class="col-md-' + (f.type === 'textarea' ? 12 : 6) + '"><label class="form-label" for="' + id + '">' + esc(f.label) + '</label>' + input + (f.help ? '<small class="text-secondary">' + esc(f.help) + '</small>' : '') + '<div class="invalid-feedback"></div></div>';
    }
    $('#btnEdit').on('click', function () {
        $('#detailsInputs').html(STANDARD.map((s) => '<div class="col-md-6"><label class="form-label" for="d-' + s.key + '">' + esc(s.label) + '</label><input type="' + (s.key === 'email' ? 'email' : 'text') + '" class="form-control" id="d-' + s.key + '" data-key="' + s.key + '" maxlength="' + s.max + '" value="' + esc(C.details[s.key] || '') + '"><div class="invalid-feedback"></div></div>').join(''));
        $('#fieldInputs').html(FIELDS.length ? '<div class="form-label mt-3 text-dark fw-semibold">Custom fields</div><div class="row g-2">' + FIELDS.map(fieldInput).join('') + '</div>' : '');
        $('#detailsView').addClass('d-none'); $('#detailsForm').removeClass('d-none'); $(this).addClass('d-none');
    });
    $('#btnCancel').on('click', function () { $('#detailsForm').addClass('d-none'); $('#detailsView').removeClass('d-none'); $('#btnEdit').removeClass('d-none'); });
    $('#btnSave').on('click', function () {
        const data = { id: ID };
        $('#detailsInputs [data-key]').each(function () { data[$(this).data('key')] = this.value; });
        const fields = {};
        $('#fieldInputs [data-field]').each(function () { fields[$(this).data('field')] = this.type === 'checkbox' ? (this.checked ? '1' : '') : this.value; });
        if (FIELDS.length) data.fields = JSON.stringify(fields);
        $('#detailsForm .is-invalid').removeClass('is-invalid');
        post(URLS.save, data, $(this), { busy: 'Saving' }).done(function (r) {
            if (r.success) { C = r.data.contact; paint(); $('#btnCancel').trigger('click'); load(true); return; }
            Object.entries((r.data && r.data.errors) || {}).forEach(([k, msg]) => {
                const $i = k.startsWith('fields.') ? $('#f-' + k.slice(7)) : $('#d-' + k);
                $i.addClass('is-invalid').closest('div').find('.invalid-feedback').text(msg);
            });
        });
    });
    function refetch() { return post(URLS.refresh, { id: ID }, null, { quiet: true }).done((r) => { if (r.success) { C = r.data.contact; paint(); } }); }

    // ---------- companies and tags ----------
    $('#btnAddCompany').on('click', function () { const k = $('#addCompany').val(); if (k) bulk('company_add', { business: k }).done(() => { refetch(); load(true); }); });
    $('#companies').on('click', '.c-off', function () { bulk('company_remove', { business: $(this).data('key') }).done(() => { refetch(); load(true); }); });
    $('#btnAddTag').on('click', function () {
        const v = $('#addTag').val();
        const go = (extra) => bulk('tag_add', extra).done((r) => { if (r.success && r.data.tag && !tag(r.data.tag.id)) TAGS.push(r.data.tag); refetch(); load(true); });
        if (v === 'new') {
            confirm({ title: 'A new tag', body: 'It is made and put on ' + C.label + '.', ask: 'The tag\'s name', ok: 'Add', danger: false, required: true }).done((name) => { if (name) go({ newTag: name }); });
        } else if (v) { go({ tagId: v }); }
    });
    $('#tags').on('click', '.t-off', function () { bulk('tag_remove', { tagId: $(this).data('id') }).done(() => { refetch(); load(true); }); });

    // ---------- more ----------
    $('#btnDne').on('click', function () {
        if (C.doNotEmail) { bulk('allow').done(() => { refetch(); load(true); }); return; }
        confirm({ title: 'Mark "Do not email"?', body: 'No CRM email or flow goes to ' + C.label + ', and the flows they are in stop for them.', ask: 'Why (optional)', ok: 'Mark' }).done((why) => {
            if (why !== false) bulk('donotemail', { why: why || '' }).done(() => { refetch(); load(true); });
        });
    });
    $('#btnRefresh').on('click', function () { post(URLS.refresh, { id: ID }).done((r) => { if (r.success) { C = r.data.contact; paint(); load(true); } }); });
    $('#btnDelete').on('click', function () {
        confirm({ title: 'Delete ' + C.label + '?', body: 'They leave the CRM and its flows stop for them. If Lead Finder brings the address in again, the contact comes back.', ok: 'Delete' }).done((yes) => {
            if (yes) post(URLS.del, { id: ID }).done((r) => { if (r.success) setTimeout(() => { window.location = URLS.list; }, 600); });
        });
    });

    // ---------- timeline ----------
    const ICONS = { note: 'bx-note', emailed: 'bx-envelope', status: 'bx-envelope-open', flow: 'bx-git-branch', tag: 'bx-purchase-tag', company: 'bx-buildings', field: 'bx-edit', created: 'bx-user-plus', imported: 'bx-upload', donotemail: 'bx-block', deleted: 'bx-trash' };
    let tlPage = 1;
    function load(fresh) {
        if (fresh) tlPage = 1;
        get(URLS.timeline, { id: ID, page: tlPage, type: $('#tlType').val() }, null, { quiet: true }).done(function (r) {
            if (!r.success) return;
            const html = r.data.items.map((a) => '<div class="crm-event"><div class="ico"><i class="bx ' + (ICONS[a.type] || 'bx-radio-circle') + '"></i></div><div class="flex-grow-1">'
                + '<div class="d-flex justify-content-between gap-2"><strong class="text-dark small">' + esc(a.title) + '</strong><span class="small text-secondary text-nowrap" title="' + esc(a.at) + '">' + esc(a.ago) + '</span></div>'
                + (a.by ? '<div class="small text-secondary">by ' + esc(a.by) + '</div>' : '')
                + (a.body ? '<div class="body">' + esc(a.body) + '</div>' : '')
                + (a.canDelete ? '<button type="button" class="btn btn-sm btn-link text-secondary p-0 n-del" data-id="' + a.id + '">Delete the note</button>' : '') + '</div></div>').join('');
            if (tlPage === 1) $('#timeline').html(html || '<div class="crm-empty"><i class="bx bx-history"></i><p class="text-dark mt-2 mb-0">Nothing here yet.</p></div>'); else $('#timeline').append(html);
            $('#tlMore').toggleClass('d-none', r.data.page >= r.data.pages);
        });
    }
    $('#tlType').on('change', () => load(true));
    $('#tlMore').on('click', () => { tlPage++; load(false); });
    $('#btnNote').on('click', function () {
        post(URLS.note, { id: ID, body: $('#note').val() }, $(this), { busy: 'Adding' }).done((r) => { if (r.success) { $('#note').val(''); load(true); } });
    });
    $('#timeline').on('click', '.n-del', function () {
        const id = $(this).data('id');
        confirm({ title: 'Delete the note?', body: 'It is taken off the timeline.', ok: 'Delete' }).done((yes) => { if (yes) post(URLS.noteDel, { noteId: id }).done((r) => r.success && load(true)); });
    });

    // ---------- emails ----------
    let INFO = null;
    function loadInfo() {
        return get(URLS.info, { id: ID }, null, { quiet: true }).done(function (r) {
            if (!r.success) return;
            INFO = r.data;
            const h = INFO.history;
            $('#emails').html(h.length ? h.map((m) => '<div class="crm-mail ' + (m.kind === 'in' ? 'in' : m.kind === 'bounce' ? 'bounce' : '') + '">'
                + '<div class="d-flex flex-wrap justify-content-between gap-2"><strong class="text-dark small">' + esc(m.who) + '</strong><span class="small text-secondary" title="' + esc(m.at) + '">' + esc(m.ago) + '</span></div>'
                + '<div class="text-dark">' + esc(m.subject) + (m.status ? ' <span class="badge bg-light text-dark">' + esc(m.status) + '</span>' : '') + '</div>'
                + '<div class="small text-secondary">' + esc(m.snippet) + '</div>'
                + (m.error ? '<div class="small text-danger">' + esc(m.error) + '</div>' : '')
                + '<div class="small mt-1">' + (m.mailbox ? '<span class="text-secondary me-2">' + esc(m.mailbox) + '</span>' : '') + '<a href="#" class="m-toggle">Read it</a>' + (m.url ? ' · <a href="' + esc(m.url) + '">In the Inbox</a>' : '') + '</div>'
                + '<div class="txt">' + esc(m.text) + '</div></div>').join('')
                : '<div class="crm-empty"><i class="bx bx-envelope"></i><p class="text-dark mt-2 mb-1">No emails with them yet.</p><small class="text-secondary">What Lead Finder, the Email flows and the Inbox sent them, and what they wrote back, shows here.</small></div>');
        });
    }
    $('#tabEmailsBtn').on('shown.bs.tab', () => { if (!INFO) loadInfo(); });
    $('#emails').on('click', '.m-toggle', function (e) { e.preventDefault(); const $m = $(this).closest('.crm-mail').toggleClass('open'); $(this).text($m.hasClass('open') ? 'Hide' : 'Read it'); });

    function openEmail() {
        $('.crm-tokens[data-for=emBody]').html(TOKENS.map((t) => '<button type="button" class="btn btn-light" data-token="' + esc(t.token) + '" title="' + esc(t.label) + '">' + esc(t.token) + '</button>').join('') + '<button type="button" class="btn btn-light" data-token="{site_link}" title="The company\'s website">{site_link}</button>');
        $('#emailModal').modal('show');
        (INFO ? $.Deferred().resolve().promise() : loadInfo()).done(function () {
            if (!INFO) return;
            $('#emFrom').html(INFO.mailboxes.map((b) => '<option value="' + esc(b.business) + '"' + (b.business === INFO.default ? ' selected' : '') + '>' + esc(b.name) + (b.from ? ' (' + esc(b.from) + ')' : '') + (b.theirs ? ' · theirs' : '') + '</option>').join('')).trigger('change');
        });
    }
    $('#btnEmail').on('click', openEmail);
    $('#detailsView').on('click', '.em-open', function (e) { e.preventDefault(); openEmail(); });
    $('#emailModal').on('click', '.crm-tokens [data-token]', function () { insertAt(document.getElementById('emBody'), $(this).data('token')); });
    $('#emFrom').on('change', function () {
        if (!INFO) return;
        const b = INFO.mailboxes.find((x) => x.business === this.value);
        const why = INFO.cannot[this.value];
        $('#emFromNote').html(!b ? '' : why ? '<span class="text-danger"><i class="bx bx-block me-1"></i>' + esc(why) + '</span>'
            : b.problem ? '<span class="text-danger"><i class="bx bx-error me-1"></i>' + esc(b.problem) + '</span>'
            : '<span class="text-secondary">From ' + esc(b.from) + (b.usesMain ? ' (the main mailbox)' : '') + '.' + (b.canRead ? '' : ' This mailbox cannot read answers yet (no IMAP details), so their reply will not show here.') + '</span>');
        $('#emSend').prop('disabled', !!(why || (b && b.problem)));
    });
    $('#emSend').on('click', function () {
        post(URLS.email, { id: ID, business: $('#emFrom').val(), cc: $('#emCc').val(), subject: $('#emSubject').val(), body: $('#emBody').val() }, $(this), { busy: 'Sending' }).done(function (r) {
            if (!r.success) return;
            $('#emailModal').modal('hide'); $('#emSubject, #emBody, #emCc').val('');
            if (r.data.contact) { C = r.data.contact; paint(); }
            INFO = null; if ($('#tabEmails').hasClass('active')) loadInfo();
            load(true);
        });
    });

    // ---------- flows ----------
    let flowPick = null;
    $('#btnFlow').on('click', function () {
        flowPick = null; $('#flowPut').prop('disabled', true);
        $('#flowList').html('<div class="text-center text-secondary py-3"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div>');
        $('#flowModal').modal('show');
        get(URLS.flowOptions, {}, null, { quiet: true }).done(function (r) {
            if (!r.success) return;
            $('#flowList').html(r.data.companies.map((c) => '<div class="mb-3"><div class="d-flex align-items-center gap-2 mb-1"><span class="crm-dot" style="background:' + esc(c.color) + '"></span><strong class="text-dark">' + esc(c.name) + '</strong>'
                + '<span class="small ' + (c.problem ? 'text-danger' : 'text-secondary') + '">' + esc(c.problem ? 'Cannot send yet: ' + c.problem : 'From ' + c.sender) + '</span><a class="small ms-auto" href="' + esc(c.flowsUrl) + '" target="_blank" rel="noopener">Its flows <i class="bx bx-link-external"></i></a></div>'
                + (c.flows.length ? c.flows.map((f) => '<div class="form-check"><input class="form-check-input flow-radio" type="radio" name="flowPick" value="' + f.id + '" id="fp-' + f.id + '"><label class="form-check-label text-dark" for="fp-' + f.id + '">' + esc(f.name)
                    + ' <span class="badge ' + (f.on ? 'bg-success' : 'bg-light text-dark') + '">' + (f.on ? 'On' : 'Off') + '</span></label></div>').join('') : '<small class="text-secondary">No flows yet.</small>') + '</div>').join(''));
        });
    });
    $('#flowList').on('change', '.flow-radio', function () { flowPick = +this.value; $('#flowPut').prop('disabled', false); });
    $('#flowPut').on('click', function () {
        post(URLS.flowPut, { flowId: flowPick, ids: [ID] }, $(this), { busy: 'Putting in' }).done((r) => { if (r.success) { $('#flowModal').modal('hide'); setTimeout(() => location.reload(), 900); } });
    });
    $('.run-stop').on('click', function () {
        const $b = $(this);
        confirm({ title: 'Take them out of this flow?', body: 'No more emails of this flow go to them.', ok: 'Take out' }).done((yes) => {
            if (yes) post($b.data('url'), { id: $b.data('id') }, $b).done((r) => { if (r.success) setTimeout(() => location.reload(), 700); });
        });
    });

    paint(); load(true);
});
</script>
@endsection
