@extends('layouts.master')

@section('title') Fields & tags - CRM @endsection

@section('css')
@include('crm::partials._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') CRM @endslot
        @slot('title') Fields &amp; tags @endslot
    @endcomponent

    <div id="crm">
        @include('crm::partials._nav', ['tab' => 'fields'])

        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card"><div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h4 class="card-title mb-1">Custom fields</h4>
                            <p class="text-secondary small mb-0">Details every contact can have besides the usual ones. In emails and flows each one is its {key}, e.g. {company_size}.</p>
                        </div>
                        <button type="button" class="btn btn-primary" id="btnField"><i class="bx bx-plus me-1"></i>Add a field</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light"><tr><th>Field</th><th>In emails</th><th>Kind</th><th class="text-end">&nbsp;</th></tr></thead>
                            <tbody id="fieldRows"></tbody>
                        </table>
                    </div>
                </div></div>
            </div>
            <div class="col-lg-5">
                <div class="card"><div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h4 class="card-title mb-1">Tags</h4>
                            <p class="text-secondary small mb-0">Labels for groups of contacts ("Interested", "Called", "VIP"). A flow can start when a tag is put on.</p>
                        </div>
                        <button type="button" class="btn btn-primary" id="btnTag"><i class="bx bx-plus me-1"></i>Add a tag</button>
                    </div>
                    <div id="tagRows"></div>
                </div></div>
            </div>
        </div>
    </div>

    <div class="modal fade crm-modal" id="fieldModal" tabindex="-1" aria-labelledby="fieldTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="fieldTitle">A custom field</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="fId">
                    <div class="mb-2"><label class="form-label" for="fLabel">Name <span class="text-danger">*</span></label><input type="text" class="form-control" id="fLabel" maxlength="80" placeholder="e.g. Company size"></div>
                    <div class="mb-2"><label class="form-label" for="fType">Kind</label><select class="form-select" id="fType">@foreach ($types as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select></div>
                    <div class="mb-2 d-none" id="fOptionsBox"><label class="form-label" for="fOptions">The choices, one a line</label><textarea class="form-control" id="fOptions" rows="4"></textarea></div>
                    <div class="mb-2"><label class="form-label" for="fHelp">A hint under it (optional)</label><input type="text" class="form-control" id="fHelp" maxlength="255"></div>
                    <p class="small text-secondary mb-0" id="fKeyNote"></p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="fSave"><i class="bx bx-save me-1"></i>Save</button></div>
            </div>
        </div>
    </div>

    <div class="modal fade crm-modal" id="tagModal" tabindex="-1" aria-labelledby="tagTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="tagTitle">A tag</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="tId">
                    <div class="mb-2"><label class="form-label" for="tName">Name <span class="text-danger">*</span></label><input type="text" class="form-control" id="tName" maxlength="60"></div>
                    <div class="form-label">Colour</div>
                    <div class="d-flex flex-wrap gap-2" id="tColors" role="radiogroup" aria-label="Colour">
                        @foreach ($colors as $col)
                            <button type="button" class="btn p-0 border rounded-circle t-color" role="radio" aria-checked="false" data-color="{{ $col }}" style="width: 1.8rem; height: 1.8rem; background: {{ $col }};" aria-label="Colour {{ $col }}"></button>
                        @endforeach
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="tSave"><i class="bx bx-save me-1"></i>Save</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('crm::partials._js')
<script>
$(function () {
    const { esc, num, post, confirm } = window.crm;
    const URLS = { fSave: @json(route('crm.field.save')), fDel: @json(route('crm.field.delete')), fMove: @json(route('crm.field.move')), tSave: @json(route('crm.tag.save')), tDel: @json(route('crm.tag.delete')) };
    let FIELDS = @json($fields);
    let TAGS = @json($tags);
    const TYPES = @json($types);
    let color = null;

    function drawFields() {
        $('#fieldRows').html(FIELDS.length ? FIELDS.map((f, i) => '<tr data-id="' + f.id + '"><td><strong class="text-dark">' + esc(f.label) + '</strong>' + (f.help ? '<div class="small text-secondary">' + esc(f.help) + '</div>' : '')
            + (f.type === 'select' ? '<div class="small text-secondary">' + esc((f.options || []).join(' · ')) + '</div>' : '') + '</td>'
            + '<td><code>{' + esc(f.key) + '}</code></td><td class="text-dark small">' + esc(TYPES[f.type] || f.type) + '</td>'
            + '<td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-light f-up" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="bx bx-up-arrow-alt"></i></button> '
            + '<button type="button" class="btn btn-sm btn-light f-down" aria-label="Move down"' + (i === FIELDS.length - 1 ? ' disabled' : '') + '><i class="bx bx-down-arrow-alt"></i></button> '
            + '<button type="button" class="btn btn-sm btn-light f-edit">Change</button> <button type="button" class="btn btn-sm btn-light text-danger f-del" aria-label="Delete ' + esc(f.label) + '"><i class="bx bx-trash"></i></button></td></tr>').join('')
            : '<tr><td colspan="4"><div class="crm-empty"><i class="bx bx-list-plus"></i><p class="text-dark mt-2 mb-1">No custom fields yet.</p><small class="text-secondary">For example: Company size, Interested in, Budget, Next call.</small></div></td></tr>');
    }
    function drawTags() {
        $('#tagRows').html(TAGS.length ? TAGS.map((t) => '<div class="d-flex align-items-center gap-2 py-2 border-bottom" data-id="' + t.id + '"><span class="crm-dot" style="background:' + esc(t.color) + '"></span>'
            + '<strong class="text-dark">' + esc(t.name) + '</strong>' + (t.key === 'lead' ? ' <span class="badge bg-light text-dark" title="Lead Finder gives this tag to everyone it brings in">Lead Finder\'s</span>' : '')
            + '<a class="small ms-auto" href="' + esc(t.url) + '">' + num(t.count) + ' ' + (t.count === 1 ? 'contact' : 'contacts') + '</a>'
            + '<button type="button" class="btn btn-sm btn-light t-edit">Change</button>' + (t.key === 'lead' ? '' : '<button type="button" class="btn btn-sm btn-light text-danger t-del" aria-label="Delete ' + esc(t.name) + '"><i class="bx bx-trash"></i></button>') + '</div>').join('')
            : '<div class="crm-empty"><i class="bx bx-purchase-tag"></i><p class="text-dark mt-2 mb-0">No tags yet.</p></div>');
    }

    // fields
    function openField(f) {
        $('#fId').val(f ? f.id : ''); $('#fLabel').val(f ? f.label : ''); $('#fType').val(f ? f.type : 'text').trigger('change');
        $('#fOptions').val(f ? (f.options || []).join('\n') : ''); $('#fHelp').val(f ? f.help || '' : '');
        $('#fKeyNote').text(f ? 'In emails: {' + f.key + '} (the key stays when you rename it).' : 'Its key for emails is made from the name.');
        $('#fieldModal').modal('show');
    }
    $('#fType').on('change', function () { $('#fOptionsBox').toggleClass('d-none', this.value !== 'select'); });
    $('#btnField').on('click', () => openField(null));
    $('#fieldRows').on('click', '.f-edit', function () { openField(FIELDS.find((f) => +f.id === +$(this).closest('tr').data('id'))); });
    $('#fSave').on('click', function () {
        post(URLS.fSave, { id: $('#fId').val(), label: $('#fLabel').val(), type: $('#fType').val(), options: $('#fOptions').val(), help: $('#fHelp').val() }, $(this), { busy: 'Saving' })
            .done((r) => { if (r.success) setTimeout(() => location.reload(), 500); });
    });
    $('#fieldRows').on('click', '.f-del', function () {
        const f = FIELDS.find((x) => +x.id === +$(this).closest('tr').data('id'));
        confirm({ title: 'Delete the field "' + f.label + '"?', body: 'It is taken off the contacts\' pages, filters and emails ({' + f.key + '} becomes empty). A field made again with the same name shows the old values again.', ok: 'Delete' })
            .done((yes) => { if (yes) post(URLS.fDel, { id: f.id }).done((r) => { if (r.success) { FIELDS = FIELDS.filter((x) => +x.id !== +f.id); drawFields(); } }); });
    });
    $('#fieldRows').on('click', '.f-up, .f-down', function () {
        const i = FIELDS.findIndex((x) => +x.id === +$(this).closest('tr').data('id'));
        const j = $(this).hasClass('f-up') ? i - 1 : i + 1;
        if (j < 0 || j >= FIELDS.length) return;
        [FIELDS[i], FIELDS[j]] = [FIELDS[j], FIELDS[i]];
        drawFields();
        post(URLS.fMove, { order: FIELDS.map((f) => f.id) }, null, { quiet: true });
    });

    // tags
    function pickColor(c) {
        color = c;
        $('.t-color').removeClass('border-3 border-dark').attr('aria-checked', 'false').filter((i, el) => $(el).data('color') === c).addClass('border-3 border-dark').attr('aria-checked', 'true');
    }
    function openTag(t) {
        $('#tId').val(t ? t.id : ''); $('#tName').val(t ? t.name : '');
        pickColor(t ? t.color : null);
        $('#tagModal').modal('show');
    }
    $('.t-color').on('click', function () { pickColor($(this).data('color')); });
    $('#btnTag').on('click', () => openTag(null));
    $('#tagRows').on('click', '.t-edit', function () { openTag(TAGS.find((t) => +t.id === +$(this).closest('[data-id]').data('id'))); });
    $('#tSave').on('click', function () {
        post(URLS.tSave, { id: $('#tId').val(), name: $('#tName').val(), color: color || '' }, $(this), { busy: 'Saving' }).done((r) => { if (r.success) setTimeout(() => location.reload(), 500); });
    });
    $('#tagRows').on('click', '.t-del', function () {
        const t = TAGS.find((x) => +x.id === +$(this).closest('[data-id]').data('id'));
        confirm({ title: 'Delete the tag "' + t.name + '"?', body: 'It is taken off ' + num(t.count) + ' ' + (t.count === 1 ? 'contact' : 'contacts') + ' (the contacts stay). A flow that starts on this tag no longer starts.', ok: 'Delete' })
            .done((yes) => { if (yes) post(URLS.tDel, { id: t.id }).done((r) => { if (r.success) { TAGS = TAGS.filter((x) => +x.id !== +t.id); drawTags(); } }); });
    });

    drawFields(); drawTags();
});
</script>
@endsection
