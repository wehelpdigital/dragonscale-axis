@extends('layouts.master')

@section('title') Teach the AI · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Teach the AI @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed)
            @if (! $aiReady)
                <div class="alert alert-warning text-dark" role="alert">
                    <i class="bx bx-bot me-2"></i>The AI writer has no key yet.
                    @if (\Illuminate\Support\Facades\Route::has('studio-settings.index'))
                        Add one in <a href="{{ route('studio-settings.index') }}" class="alert-link">Studio &gt; Settings &gt; AI</a> (Claude, OpenAI or Gemini).
                    @else
                        Add one in Studio &gt; Settings &gt; AI (Claude, OpenAI or Gemini).
                    @endif
                </div>
            @endif

            <div class="row g-3">
                <div class="col-lg-8">
                    <div class="card">
                        <div class="card-body">
                            <h4 class="card-title">What the AI should know</h4>
                            <p class="text-secondary small">Before every draft the AI reads each switched-on entry here: when it applies, what to look up and where (Keap or the course site), what to do, and what never to do. It proposes changes only from the fixed list on the right, and a person approves each one.</p>
                            <div id="vdsPAbout"></div>
                            <div class="d-flex align-items-center mt-4 mb-2">
                                <h5 class="text-dark mb-0 me-auto">Situations</h5>
                                <button type="button" class="btn btn-primary btn-sm" id="vdsPNew"><i class="bx bx-plus me-1"></i>New situation</button>
                            </div>
                            <div id="vdsPList"><div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div></div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            <a class="text-primary" data-bs-toggle="collapse" href="#vdsPPreview" role="button"><i class="bx bx-show me-1"></i>See exactly what the AI reads</a>
                            <div class="collapse" id="vdsPPreview"><pre class="vd-code mt-2 mb-0 vds-pre" id="vdsPPreviewText"></pre></div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4 vds-side">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="text-dark"><i class="bx bx-search-alt"></i>What it can look up</h5>
                            <p class="small text-secondary">The AI asks for these before it writes. They only read.</p>
                            @foreach ($tools as $name => $def)
                                <div class="small mb-2"><code>{{ $name }}</code><div class="text-dark">{{ $def['about'] }}</div></div>
                            @endforeach
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="text-dark"><i class="bx bx-list-check"></i>What it can propose</h5>
                            <p class="small text-secondary">Nothing happens until a person approves it on the ticket.</p>
                            <ul class="small text-dark ps-3 mb-0">
                                <li>Apply or remove a Keap tag</li>
                                <li>Put the contact in a Keap campaign sequence</li>
                                <li>Add a note on the Keap contact</li>
                                <li>Enrol in a course, or remove access, on the course site</li>
                                <li>Have the course site read the Keap tags again</li>
                                <li>Put a password link in the reply</li>
                                <li>The ticket's status after the reply</li>
                            </ul>
                            <p class="small text-secondary mt-2 mb-0">Every tag, sequence and course it names must have come back from a lookup; anything else is left out.</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="vdsPModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title text-dark" id="vdsPTitle">Situation</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <input type="hidden" id="vdsPId">
                            <div class="mb-3">
                                <label class="form-label text-dark" for="vdsPTitleIn">Title <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="vdsPTitleIn" maxlength="160" placeholder="e.g. They bought a course but cannot see it">
                            </div>
                            <div class="mb-3" data-rule>
                                <label class="form-label text-dark" for="vdsPWhen">When it applies</label>
                                <textarea class="form-control" id="vdsPWhen" rows="2" maxlength="4000" placeholder="e.g. The customer says they paid but the course is not in their account."></textarea>
                            </div>
                            <div class="mb-3" data-rule>
                                <label class="form-label text-dark" for="vdsPLook">What to look up, and where</label>
                                <textarea class="form-control" id="vdsPLook" rows="3" maxlength="4000" placeholder="e.g. Their Keap orders (keap_orders), their tags, and their courses on the course site (wp_user_lookup). The Canine course needs the tag &quot;Canine Course Buyer&quot;."></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="vdsPDo" id="vdsPDoLabel">What to do</label>
                                <textarea class="form-control" id="vdsPDo" rows="4" maxlength="8000" placeholder="e.g. If the order is paid, propose the course's tag, then reading the tags again, and tell them it is open now."></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="vdsPAvoid">Never do</label>
                                <textarea class="form-control" id="vdsPAvoid" rows="2" maxlength="4000" placeholder="e.g. Never give a course when no paid order shows. Never promise a refund."></textarea>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="vdsPOn" checked>
                                <label class="form-check-label text-dark" for="vdsPOn">Switched on (the AI reads it)</label>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="vdsPSave"><i class="bx bx-save me-1"></i>Save</button>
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
        var esc = vds.esc, items = [];

        function block(p) {
            var parts = [['When', p.whenText], ['Look up', p.lookText], [p.kind === 'about' ? 'What the AI should know' : 'Do', p.doText], ['Never', p.avoidText]]
                .filter(function (x) { return x[1]; }).map(function (x) { return '<dt>' + esc(x[0]) + '</dt><dd>' + esc(x[1]) + '</dd>'; }).join('');
            return parts ? '<dl>' + parts + '</dl>' : '';
        }

        function load() {
            vds.get(urls.data, {}, null, { quiet: true }).then(function (r) {
                if (!r.success) { $('#vdsPList').html('<p class="text-danger">' + esc(r.message) + '</p>'); return; }
                items = r.data.items || [];
                var about = items.filter(function (p) { return p.kind === 'about'; })[0];
                var rules = items.filter(function (p) { return p.kind !== 'about'; });
                $('#vdsPAbout').html(about ? '<div class="vds-prompt' + (about.isOn ? '' : ' vds-off') + '" style="border-left:4px solid #0f766e"><div class="d-flex gap-2 align-items-start">'
                    + '<div class="vds-prompt-title me-auto"><i class="bx bx-buildings me-1"></i>' + esc(about.title) + '</div>'
                    + '<button type="button" class="btn btn-light btn-sm vds-p-edit" data-id="' + about.id + '"><i class="bx bx-edit me-1"></i>Change</button></div>' + block(about) + '</div>' : '');
                $('#vdsPList').html(rules.map(function (p, i) {
                    return '<div class="vds-prompt' + (p.isOn ? '' : ' vds-off') + '"><div class="d-flex gap-2 align-items-start">'
                        + '<div class="form-check form-switch mb-0" title="' + (p.isOn ? 'Switched on' : 'Switched off') + '"><input class="form-check-input vds-p-on" type="checkbox" data-id="' + p.id + '"' + (p.isOn ? ' checked' : '') + ' aria-label="Switched on"></div>'
                        + '<div class="vds-prompt-title me-auto">' + esc(p.title) + '</div>'
                        + '<button type="button" class="btn btn-light btn-sm vds-p-move" data-id="' + p.id + '" data-dir="-1"' + (i === 0 ? ' disabled' : '') + ' title="Up"><i class="bx bx-up-arrow-alt"></i></button>'
                        + '<button type="button" class="btn btn-light btn-sm vds-p-move" data-id="' + p.id + '" data-dir="1"' + (i === rules.length - 1 ? ' disabled' : '') + ' title="Down"><i class="bx bx-down-arrow-alt"></i></button>'
                        + '<button type="button" class="btn btn-light btn-sm vds-p-edit" data-id="' + p.id + '"><i class="bx bx-edit"></i></button>'
                        + '<button type="button" class="btn btn-light btn-sm text-danger vds-p-del" data-id="' + p.id + '"><i class="bx bx-trash"></i></button></div>' + block(p) + '</div>';
                }).join('') || '<div class="vd-empty"><i class="bx bx-bulb text-secondary"></i><p class="text-dark mt-2 mb-1">No situation yet.</p><small class="text-secondary">Add the questions customers ask most, and how you answer them.</small></div>');
                $('#vdsPPreviewText').text(r.data.preview || '(nothing switched on)');
            });
        }

        function find(id) { return items.filter(function (x) { return x.id === id; })[0]; }

        function edit(p) {
            p = p || { id: '', kind: 'rule', title: '', whenText: '', lookText: '', doText: '', avoidText: '', isOn: true };
            var about = p.kind === 'about';
            $('#vdsPTitle').text(about ? 'About us and our tone' : (p.id ? 'Change the situation' : 'New situation'));
            $('#vdsPId').val(p.id);
            $('#vdsPTitleIn').val(p.title);
            $('#vdsPWhen').val(p.whenText);
            $('#vdsPLook').val(p.lookText);
            $('#vdsPDo').val(p.doText).attr('rows', about ? 10 : 4)
                .attr('placeholder', about ? 'Who we are, what we sell, how we write (e.g. warm, short, plain English; sign as the support team), our courses and their Keap tags, where to send people…' : 'e.g. If the order is paid, propose the course\'s tag, then reading the tags again, and tell them it is open now.');
            $('#vdsPDoLabel').text(about ? 'What the AI should know about us' : 'What to do');
            $('#vdsPModal [data-rule]').toggleClass('d-none', about);
            $('#vdsPOn').prop('checked', !!p.isOn);
            $('#vdsPModal').modal('show');
        }

        function save(values, $btn) {
            return vds.post(urls.save, values, $btn).then(function (r) { if (r.success) load(); return r; });
        }

        $('#vdsPNew').on('click', function () { edit(null); });
        $(document).on('click', '.vds-p-edit', function () { edit(find($(this).data('id'))); });
        $(document).on('change', '.vds-p-on', function () {
            var p = find($(this).data('id'));
            if (!p) return;
            save({ id: p.id, title: p.title, whenText: p.whenText, lookText: p.lookText, doText: p.doText, avoidText: p.avoidText, isOn: $(this).is(':checked') ? 1 : 0 });
        });
        $(document).on('click', '.vds-p-del', function () {
            var p = find($(this).data('id'));
            vds.confirm({ title: 'Delete this situation?', body: '<p class="mb-0">Delete <strong>' + esc(p.title) + '</strong>? The AI no longer reads it. Switching it off keeps it for later.</p>', ok: 'Delete', danger: true }).then(function (y) {
                if (y) vds.post(urls.delete, { id: p.id }).then(function (r) { if (r.success) load(); });
            });
        });
        $(document).on('click', '.vds-p-move', function () {
            var id = $(this).data('id'), dir = $(this).data('dir');
            var rules = items.filter(function (p) { return p.kind !== 'about'; }).map(function (p) { return p.id; });
            var i = rules.indexOf(id), j = i + dir;
            if (i < 0 || j < 0 || j >= rules.length) return;
            rules[i] = rules[j];
            rules[j] = id;
            vds.post(urls.order, { ids: rules }, null, { quiet: true }).then(function (r) { if (r.success) load(); });
        });
        $('#vdsPSave').on('click', function () {
            save({ id: $('#vdsPId').val(), title: $('#vdsPTitleIn').val(), whenText: $('#vdsPWhen').val(), lookText: $('#vdsPLook').val(),
                doText: $('#vdsPDo').val(), avoidText: $('#vdsPAvoid').val(), isOn: $('#vdsPOn').is(':checked') ? 1 : 0 }, $(this))
                .then(function (r) { if (r.success) $('#vdsPModal').modal('hide'); });
        });

        load();
    })();
</script>
@endif
@endsection
