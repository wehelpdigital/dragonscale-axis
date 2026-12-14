@extends('layouts.master')

@section('title') LinkedIn Messages @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Messages @endslot
    @endcomponent

    <div id="li">
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Saved messages</h4>
                        <p class="text-secondary mb-0 small">Write your connect notes, messages and comment replies once and use them in flow steps and reply rules.
                            "Comment on their post" messages are only used by the comment flow when no AI is set up, and each one waits for your approval.</p>
                    </div>
                    <button type="button" class="btn btn-primary" id="liNew"><i class="bx bx-plus me-1"></i>New message</button>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-lg-7">
                        <div class="p-3 rounded-3 h-100" style="background: var(--bs-tertiary-bg);">
                            <h6 class="text-dark mb-2"><i class="bx bx-code-curly me-1"></i>Merge fields</h6>
                            <ul class="small text-dark mb-0 ps-3">
                                <li><code>{first_name}</code> is replaced with the person's first name.</li>
                                <li><code>{first_name|there}</code> uses "there" when the name isn't known ("Hi there").</li>
                                <li><code>{Hi|Hello|Hey}</code> picks one at random for each person, so your messages aren't all identical.</li>
                            </ul>
                            <div class="small text-secondary mt-2">All fields:
                                @foreach ($fields as $key => $label)
                                    <code>{{ '{' . $key . '}' }}</code>@if (! $loop->last), @endif
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-5">
                        <div class="p-3 rounded-3 h-100" style="background: var(--bs-tertiary-bg);">
                            <h6 class="text-dark mb-2"><i class="bx bx-bulb me-1"></i>Tips for connect notes</h6>
                            <ul class="small text-dark mb-0 ps-3">
                                <li>Up to {{ $limits['invite_note'] }} characters (LinkedIn allows only 200 on free accounts, and only a few notes a month).</li>
                                <li>Keep it short and personal: why you want to connect.</li>
                                <li>No links or sales pitch in a note; save that for the message after they accept.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <div class="chips mb-3" id="liKinds"></div>
                <div id="liList"></div>
            </div>
        </div>
    </div>

    {{-- Editor --}}
    <div class="modal fade li-modal" id="liEditor" tabindex="-1" aria-labelledby="liEditorTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
            <div class="modal-content">
                <form id="liEditorForm" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="liEditorTitle"><i class="bx bx-message-square-detail me-1"></i>New message</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="mId">
                        <div class="row g-3">
                            <div class="col-md-7">
                                <label for="mName" class="form-label text-dark">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="mName" maxlength="120" placeholder="e.g. Note for restaurant owners" required>
                            </div>
                            <div class="col-md-5">
                                <label for="mKind" class="form-label text-dark">Used as</label>
                                <select class="form-select" id="mKind">
                                    @foreach ($kinds as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="alert alert-info small py-2 mt-3 mb-0 d-none" id="mKindHint">
                            <i class="bx bx-info-circle me-1"></i>Used for comments on people's posts only when no AI is set up. One is picked at random and always held for your approval in the comment flow, since a ready-made comment rarely fits a post as it is.
                        </div>

                        <div class="mt-3">
                            <div class="d-flex justify-content-between align-items-end">
                                <label for="mBody" class="form-label text-dark mb-1">Text <span class="text-danger">*</span></label>
                                <span class="counter" id="mCounter"></span>
                            </div>
                            <textarea class="form-control" id="mBody" rows="7" maxlength="8000" required></textarea>
                            <div class="chips mt-2">
                                <span class="small text-secondary me-1">Insert:</span>
                                @foreach ($fields as $key => $label)
                                    <button type="button" class="chip field" data-field="{{ $key }}" title="{{ $label }}">{{ '{' . $key . '}' }}</button>
                                @endforeach
                            </div>
                        </div>

                        <div class="sec">
                            <h6>Preview with sample values</h6>
                            <div id="mPreview"><p class="small text-secondary mb-0">Start typing to see how it reads.</p></div>
                            <div class="counter mt-1" id="mLongest"></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="mSave"><i class="bx bx-save me-1"></i>Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Delete --}}
    <div class="modal fade li-modal" id="liDelete" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete message</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-0">Delete <strong id="liDeleteName"></strong>?</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="liDeleteGo">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@php
    $templateRows = $templates->map(fn ($t) => $t->only(['id', 'name', 'kind', 'body']))->values();
@endphp
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const U = {
        save: @json(route('linkedin-messages.save')),
        del: @json(route('linkedin-messages.delete')),
        preview: @json(route('linkedin-messages.preview')),
    };
    const KINDS = @json($kinds);
    const LIMITS = @json($limits);
    const KIND_BADGES = { invite_note: 'bg-info text-white', message: 'bg-primary', comment_reply: 'bg-success', post_comment: 'bg-warning text-dark' };
    let templates = @json($templateRows);
    let shown = '';

    const STARTERS = [
        { label: 'Connect note', icon: 'bx-user-plus', kind: 'invite_note', name: 'Connect note: business owners',
          body: 'Hi {first_name|there}, I came across your profile and would love to connect with fellow business owners in {location|the Philippines}.' },
        { label: 'Welcome message', icon: 'bx-message-square-dots', kind: 'message', name: 'Welcome after connecting',
          body: "{Hi|Hello} {first_name|there}, thanks for connecting!\n\nI run a small web company that helps businesses like {company|yours} get more customers online. What's keeping you busy these days?\n\n{my_first_name}" },
        { label: 'Follow-up', icon: 'bx-message-square-add', kind: 'message', name: 'Friendly follow-up',
          body: "Hi {first_name|there}, just following up on my last message. No pressure at all; if growing {company|your business} online is on your list this year, I'd be glad to share a few ideas.\n\n{my_first_name}" },
    ];

    function kindChips() {
        const counts = {};
        templates.forEach((t) => { counts[t.kind] = (counts[t.kind] || 0) + 1; });
        const chip = (key, label, n) => '<button type="button" class="chip' + (shown === key ? ' is-on' : '') + '" data-kind="' + esc(key) + '">' + esc(label) + ' <span class="n">' + esc(num(n)) + '</span></button>';
        $('#liKinds').html(chip('', 'All', templates.length) + Object.keys(KINDS).map((k) => chip(k, KINDS[k], counts[k] || 0)).join(''));
    }

    function card(t) {
        const len = (t.body || '').length;
        const max = LIMITS[t.kind] || 8000;
        return '<div class="item">'
            + '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
            +   '<div class="min-w-0"><h6>' + esc(t.name) + ' ' + badge(KIND_BADGES[t.kind], KINDS[t.kind] || t.kind) + '</h6>'
            +     '<div class="meta mt-1"><span class="' + (len > max ? 'text-danger fw-semibold' : '') + '">' + esc(num(len)) + ' characters</span> (up to ' + esc(num(max)) + ' after the fields are filled in)</div></div>'
            +   '<div class="actions">'
            +     '<button type="button" class="btn btn-sm btn-outline-primary" data-edit="' + esc(t.id) + '"><i class="bx bx-edit-alt me-1"></i>Edit</button>'
            +     '<button type="button" class="btn btn-sm btn-outline-danger" data-delete="' + esc(t.id) + '"><i class="bx bx-trash"></i></button>'
            +   '</div>'
            + '</div>'
            + '<div class="text">' + esc(t.body) + '</div>'
            + '</div>';
    }

    function render() {
        kindChips();
        const list = templates.filter((t) => !shown || t.kind === shown);
        if (!templates.length) {
            $('#liList').html(emptyBox('bx-message-square-detail', 'No saved messages yet.', 'Start from one of these and make it your own:')
                + '<div class="d-flex flex-wrap justify-content-center gap-2 mt-3">'
                + STARTERS.map((s, i) => '<button type="button" class="btn btn-outline-primary" data-starter="' + i + '"><i class="bx ' + esc(s.icon) + ' me-1"></i>' + esc(s.label) + '</button>').join('')
                + '</div>');
            return;
        }
        $('#liList').html(list.length ? list.map(card).join('') : emptyBox('bx-filter', 'None of this kind yet.', 'Press "New message" to write one.'));
    }

    $('#liKinds').on('click', '[data-kind]', function () { shown = String($(this).data('kind')); render(); });

    // ---- editor
    const modal = new bootstrap.Modal(document.getElementById('liEditor'));
    const $body = $('#mBody');
    const limit = () => LIMITS[$('#mKind').val()] || 8000;
    const counter = () => {
        const n = ($body.val() || '').length;
        $('#mCounter').text(num(n) + ' / ' + num(limit())).toggleClass('over', n > limit());
        $('#mKindHint').toggleClass('d-none', $('#mKind').val() !== 'post_comment');
    };
    $body.on('input', counter);

    let previewTimer = null, previewXhr = null;
    function preview() {
        const text = $body.val() || '';
        if (!text.trim()) {
            $('#mPreview').html('<p class="small text-secondary mb-0">Start typing to see how it reads.</p>');
            $('#mLongest').text('');
            return;
        }
        if (previewXhr) { previewXhr.abort(); }
        previewXhr = post(U.preview, { body: text }).done((r) => {
            const d = r.data || {};
            $('#mPreview').html((d.samples || []).map((s) => '<div class="sample">' + esc(s) + '</div>').join(''));
            const over = (d.longest || 0) > limit();
            $('#mLongest').text('Longest: ' + num(d.longest) + ' characters' + (over ? ' (over the ' + num(limit()) + ' LinkedIn takes)' : '')).toggleClass('over', over);
        }).fail((x) => { if (x.statusText !== 'abort') { $('#mPreview').html('<p class="small text-danger mb-0">The preview could not be made.</p>'); } });
    }
    $body.on('input', () => { clearTimeout(previewTimer); previewTimer = setTimeout(preview, 400); });
    $('#mKind').on('change', () => { counter(); preview(); });

    $('#liEditor').on('click', '[data-field]', function () { insertAtCursor($body[0], '{' + $(this).data('field') + '}'); });

    function openEditor(t) {
        $('#mId').val(t && t.id ? t.id : '');
        $('#mName').val(t ? t.name : '');
        $('#mKind').val(t ? t.kind : (shown || 'invite_note'));
        $body.val(t ? t.body : '');
        $('#liEditorTitle').html('<i class="bx bx-message-square-detail me-1"></i>' + (t && t.id ? 'Edit message' : 'New message'));
        counter();
        preview();
        modal.show();
    }

    $('#liNew').on('click', () => openEditor(null));
    $('#liList').on('click', '[data-edit]', function () { openEditor(templates.find((t) => String(t.id) === String($(this).data('edit')))); });
    $('#liList').on('click', '[data-starter]', function () { const s = STARTERS[$(this).data('starter')]; openEditor({ id: null, name: s.name, kind: s.kind, body: s.body }); });

    $('#liEditorForm').on('submit', function (e) {
        e.preventDefault();
        const data = { name: $('#mName').val(), kind: $('#mKind').val(), body: $body.val() };
        if ($('#mId').val()) { data.id = $('#mId').val(); }
        const $btn = $('#mSave');
        busy($btn, true, 'Saving');
        post(U.save, data).done((r) => {
            const saved = r.data;
            const i = templates.findIndex((t) => String(t.id) === String(saved.id));
            if (i >= 0) { templates[i] = saved; } else { templates.push(saved); }
            templates.sort((a, b) => (a.kind + a.name).localeCompare(b.kind + b.name));
            render();
            modal.hide();
            toastr.success(r.message || 'Message saved.', 'Saved');
        }).fail((x) => fail(x, 'The message could not be saved.')).always(() => busy($btn, false));
    });

    // ---- delete
    const delModal = new bootstrap.Modal(document.getElementById('liDelete'));
    let toDelete = null;
    $('#liList').on('click', '[data-delete]', function () {
        toDelete = templates.find((t) => String(t.id) === String($(this).data('delete')));
        if (!toDelete) { return; }
        $('#liDeleteName').text(toDelete.name);
        delModal.show();
    });
    $('#liDeleteGo').on('click', function () {
        if (!toDelete) { return; }
        const $btn = $(this);
        const id = toDelete.id;
        busy($btn, true, 'Deleting');
        post(U.del, { id: id }).done((r) => {
            templates = templates.filter((t) => String(t.id) !== String(id));
            render();
            delModal.hide();
            toastr.success(r.message || 'Message deleted.', 'Deleted');
        }).fail((x) => { delModal.hide(); fail(x, 'The message could not be deleted.'); }).always(() => { busy($btn, false); toDelete = null; });
    });

    render();
});
</script>
@endsection
