@extends('layouts.master')

@section('title') Templates · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Reply templates @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed)
            <div class="row g-3">
                <div class="col-lg-8">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center mb-3">
                                <h4 class="card-title mb-0 me-auto">Templates</h4>
                                <button type="button" class="btn btn-primary btn-sm" id="vdsTNew"><i class="bx bx-plus me-1"></i>New template</button>
                            </div>
                            <p class="text-secondary small">Pick one in a ticket's reply box: its merge fields are filled with the customer's details, and you can change the words before sending.</p>
                            <div id="vdsTList"><div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div></div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card vds-fields">
                        <div class="card-body">
                            <h5 class="card-title text-dark">Merge fields</h5>
                            <p class="text-secondary small">Write them with the curly brackets. In the editor, click one to put it where the cursor is.</p>
                            <dl class="vds-kv">
                                @foreach ($fields as $key => $label)
                                    <dt><code data-field="{{ $key }}">{{ '{' . $key . '}' }}</code></dt><dd>{{ $label }}</dd>
                                @endforeach
                            </dl>
                            <p class="text-secondary small mt-3 mb-0"><code>{password_link}</code> is made by the course site only when the email is sent, after you approve it, and the link is not kept in the ticket.</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="vdsTModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title text-dark" id="vdsTTitle">Template</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <input type="hidden" id="vdsTId">
                            <div class="row g-2">
                                <div class="col-md-8">
                                    <label class="form-label text-dark" for="vdsTName">Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="vdsTName" maxlength="120" placeholder="e.g. Log in help">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label text-dark" for="vdsTOrder">Place in the list</label>
                                    <input type="number" class="form-control" id="vdsTOrder" min="0" max="9999" value="0">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="vdsTSubject">Subject <small class="text-secondary">(optional: empty keeps the ticket's subject)</small></label>
                                    <input type="text" class="form-control" id="vdsTSubject" maxlength="255">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="vdsTBody">Words <span class="text-danger">*</span></label>
                                    <textarea class="form-control" id="vdsTBody" rows="10" maxlength="20000" placeholder="Hi {customer.first_name}, …"></textarea>
                                    <div id="vdsTUnknown" class="vds-warn mt-2 d-none"></div>
                                    <div class="mt-2 small vds-fields">
                                        @foreach ($fields as $key => $label)
                                            <code class="me-2" data-field="{{ $key }}" title="{{ $label }}">{{ '{' . $key . '}' }}</code>
                                        @endforeach
                                    </div>
                                </div>
                                <div class="col-12">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="vdsTOn" checked>
                                        <label class="form-check-label text-dark" for="vdsTOn">Shown in the reply box</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="vdsTSave"><i class="bx bx-save me-1"></i>Save</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@include('vd::support._js')
@if ($installed)
<script>
    (function () {
        var urls = @json($urls);
        var FIELDS = @json(array_keys($fields));
        var esc = vds.esc, items = [];

        function unknown(text) {
            var re = /\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}/gi, m, bad = [];
            while ((m = re.exec(text))) { if (FIELDS.indexOf(m[1].toLowerCase()) === -1 && bad.indexOf(m[0]) === -1) bad.push(m[0]); }
            return bad;
        }

        function load() {
            vds.get(urls.data, {}, null, { quiet: true }).then(function (r) {
                if (!r.success) { $('#vdsTList').html('<p class="text-danger">' + esc(r.message) + '</p>'); return; }
                items = r.data.items || [];
                $('#vdsTList').html(items.map(function (t) {
                    return '<div class="vds-prompt' + (t.isOn ? '' : ' vds-off') + '"><div class="d-flex gap-2 align-items-start"><div class="me-auto">'
                        + '<div class="vds-prompt-title">' + esc(t.name) + (t.isOn ? '' : ' <span class="badge bg-secondary text-white">Hidden</span>') + '</div>'
                        + (t.subject ? '<div class="small text-secondary">Subject: ' + esc(t.subject) + '</div>' : '') + '</div>'
                        + '<button type="button" class="btn btn-light btn-sm vds-t-edit" data-id="' + t.id + '"><i class="bx bx-edit"></i></button>'
                        + '<button type="button" class="btn btn-light btn-sm text-danger vds-t-del" data-id="' + t.id + '"><i class="bx bx-trash"></i></button></div>'
                        + '<div class="small text-dark vds-pre mt-2" style="max-height:8rem;overflow:hidden">' + esc(t.body) + '</div>'
                        + (t.unknown && t.unknown.length ? '<div class="vds-warn mt-2">Not known, sent as written: ' + esc(t.unknown.join(', ')) + '</div>' : '') + '</div>';
                }).join('') || '<div class="vd-empty"><i class="bx bx-file text-secondary"></i><p class="text-dark mt-2 mb-1">No template yet.</p><small class="text-secondary">Make one for the answers you write often.</small></div>');
            });
        }

        function edit(t) {
            t = t || { id: '', name: '', subject: '', body: '', isOn: true, order: 0 };
            $('#vdsTTitle').text(t.id ? 'Change the template' : 'New template');
            $('#vdsTId').val(t.id);
            $('#vdsTName').val(t.name);
            $('#vdsTSubject').val(t.subject);
            $('#vdsTBody').val(t.body);
            $('#vdsTOrder').val(t.order || 0);
            $('#vdsTOn').prop('checked', !!t.isOn);
            check();
            $('#vdsTModal').modal('show');
        }

        function check() {
            var bad = unknown($('#vdsTBody').val() + ' ' + $('#vdsTSubject').val());
            $('#vdsTUnknown').toggleClass('d-none', !bad.length).text(bad.length ? 'DS AXIS does not know ' + bad.join(', ') + ': it would be sent as written.' : '');
        }

        $('#vdsTBody, #vdsTSubject').on('input', check);
        $('#vdsTModal').on('click', '[data-field]', function () {
            var el = document.getElementById('vdsTBody'), v = '{' + $(this).data('field') + '}', s = el.selectionStart || 0, e = el.selectionEnd || 0;
            el.value = el.value.slice(0, s) + v + el.value.slice(e);
            el.selectionStart = el.selectionEnd = s + v.length;
            el.focus();
            check();
        });
        $('.card.vds-fields').on('click', '[data-field]', function () { vds.copy('{' + $(this).data('field') + '}'); });
        $('#vdsTNew').on('click', function () { edit(null); });
        $('#vdsTList').on('click', '.vds-t-edit', function () {
            var id = $(this).data('id');
            edit(items.filter(function (x) { return x.id === id; })[0]);
        });
        $('#vdsTList').on('click', '.vds-t-del', function () {
            var id = $(this).data('id'), t = items.filter(function (x) { return x.id === id; })[0] || {};
            vds.confirm({ title: 'Delete this template?', body: '<p class="mb-0">Delete <strong>' + esc(t.name) + '</strong>? Replies already sent are not changed.</p>', ok: 'Delete', danger: true }).then(function (y) {
                if (y) vds.post(urls.delete, { id: id }).then(function (r) { if (r.success) load(); });
            });
        });
        $('#vdsTSave').on('click', function () {
            vds.post(urls.save, {
                id: $('#vdsTId').val(), name: $('#vdsTName').val(), subject: $('#vdsTSubject').val(), body: $('#vdsTBody').val(),
                order: $('#vdsTOrder').val(), isOn: $('#vdsTOn').is(':checked') ? 1 : 0,
            }, $(this)).then(function (r) {
                if (r.success) { $('#vdsTModal').modal('hide'); load(); }
            });
        });

        load();
    })();
</script>
@endif
@endsection
