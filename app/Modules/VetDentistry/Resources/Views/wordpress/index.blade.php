@extends('layouts.master')

@section('title') WordPress sites @endsection

@section('css')
@include('vd::partials._css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') WordPress sites @endslot
    @endcomponent

    <div class="vd">
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="row g-3">
            @foreach ($plugins as $key => $p)
                @if ($p['canManage'])
                <div class="col-md-6">
                    <div class="vd-tile">
                        <h5><i class="bx bxl-wordpress"></i>{{ $p['name'] }} <small class="text-secondary fw-normal">{{ $p['version'] ? 'v' . $p['version'] : '' }}</small></h5>
                        <p>
                            @if ($key === 'seo')
                                For the main website. SEO Manager reads its pages and changes the SEO titles and descriptions you approve (Yoast, Rank Math or its own fields), and it puts DS AXIS's visitor tracking on the pages.
                            @else
                                For the course site (LearnDash). Email support reads which courses a customer has, with their progress, when they last signed in, and the Keap tags behind them.
                            @endif
                        </p>
                        <a href="{{ route('vd-wordpress.plugin', ['plugin' => $key]) }}" class="btn btn-light btn-sm vd-go align-self-start"><i class="bx bx-download me-1"></i>Download the plugin (.zip)</a>
                    </div>
                </div>
                @endif
            @endforeach
        </div>

        <div class="card mt-3">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <h4 class="card-title mb-0">Sites</h4>
                    @if ($canMain || $canCourse)
                        <button type="button" class="btn btn-primary btn-sm ms-auto" id="vdAdd"><i class="bx bx-plus me-1"></i>Add a site</button>
                    @endif
                </div>
                @if ($sites->isEmpty())
                    <div class="vd-empty">
                        <i class="bx bxl-wordpress text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">No site yet.</p>
                        <small class="text-secondary">Add the site here, install its plugin (WordPress &gt; Plugins &gt; Add New &gt; Upload Plugin), then paste the connection code in the plugin's page (Settings &gt; DS AXIS).</small>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table mb-0">
                            <thead><tr><th class="text-dark">Site</th><th class="text-dark">Which</th><th class="text-dark">Plugin</th><th class="text-dark">Last seen</th><th></th></tr></thead>
                            <tbody>
                            @foreach ($sites as $s)
                                @php $mine = $s->role === 'course' ? $canCourse : $canMain; @endphp
                                <tr data-id="{{ $s->id }}" data-name="{{ $s->name }}" data-url="{{ $s->url }}" data-role="{{ $s->role }}">
                                    <td>
                                        <strong class="text-dark">{{ $s->name }}</strong><br>
                                        <a href="{{ $s->url }}" target="_blank" rel="noopener" class="small">{{ $s->url }}</a>
                                        @if ($s->lastError && $s->status !== 'connected')<div class="small text-danger mt-1">{{ $s->lastError }}</div>@endif
                                    </td>
                                    <td class="text-dark">{{ $roles[$s->role] ?? $s->role }}</td>
                                    <td>
                                        @if ($s->status === 'connected')<span class="badge bg-success">Connected</span>@elseif ($s->status === 'error')<span class="badge bg-danger">Not answering</span>@else<span class="badge bg-warning text-dark">Not connected</span>@endif
                                        @if (! empty($s->info['version']))<div class="small text-secondary mt-1">v{{ $s->info['version'] }}@if (! empty($s->info['wp'])) · WordPress {{ $s->info['wp'] }}@endif</div>@endif
                                    </td>
                                    <td class="text-secondary text-nowrap">{{ \App\Modules\VetDentistry\Services\WordPress\WpSites::ago($s->lastSeenAt) }}</td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-light btn-sm vd-check"><i class="bx bx-refresh me-1"></i>Check connection</button>
                                        @if ($mine)
                                            <button type="button" class="btn btn-light btn-sm vd-code"><i class="bx bx-key me-1"></i>Connection code</button>
                                            <button type="button" class="btn btn-light btn-sm vd-edit" title="Change the name or address"><i class="bx bx-edit"></i></button>
                                            <button type="button" class="btn btn-light btn-sm vd-del" title="Remove"><i class="bx bx-trash text-danger"></i></button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- add / change a site --}}
    <div class="modal fade" id="vdSiteModal" tabindex="-1" aria-labelledby="vdSiteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="vdSiteTitle">Add a site</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="vdSiteId">
                    <div class="mb-3" id="vdRoleBox">
                        <label class="form-label text-dark">Which site</label>
                        @foreach ($roles as $r => $label)
                            @php $ok = $r === 'course' ? $canCourse : $canMain; @endphp
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="vdRole" id="vdRole{{ $r }}" value="{{ $r }}" @disabled(! $ok)>
                                <label class="form-check-label text-dark" for="vdRole{{ $r }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                    <div class="mb-3">
                        <label for="vdSiteName" class="form-label text-dark">Name</label>
                        <input type="text" class="form-control" id="vdSiteName" maxlength="120" placeholder="Main website">
                    </div>
                    <div class="mb-1">
                        <label for="vdSiteUrl" class="form-label text-dark">Address</label>
                        <input type="url" class="form-control" id="vdSiteUrl" maxlength="255" placeholder="https://example.com">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="vdSiteSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    {{-- the connection code --}}
    <div class="modal fade" id="vdCodeModal" tabindex="-1" aria-labelledby="vdCodeTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="vdCodeTitle">Connection code</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark">In WordPress, open <strong>Settings &gt; DS AXIS</strong> (the <span id="vdCodePlugin">plugin</span>'s page), paste this code and press Connect. It holds the site's secret: keep it to yourself.</p>
                    <div class="vd-code" id="vdCodeText"></div>
                    <p class="small text-secondary mt-2 mb-0">A new code makes the old one stop working: use it when the code may have been seen by someone else.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="vdCodeFresh"><i class="bx bx-refresh me-1"></i>Make a new code</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" id="vdCodeCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                </div>
            </div>
        </div>
    </div>

    {{-- confirm (remove, or a new code) --}}
    <div class="modal fade" id="vdConfirm" tabindex="-1" aria-labelledby="vdConfirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="vdConfirmTitle">Are you sure?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0" id="vdConfirmText"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="vdConfirmGo">Yes</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::partials._js')
<script>
    $(function () {
        const routes = {
            save: '{{ route('vd-wordpress.save') }}', code: '{{ route('vd-wordpress.code') }}',
            check: '{{ route('vd-wordpress.check') }}', del: '{{ route('vd-wordpress.delete') }}',
        };
        const siteModal = new bootstrap.Modal('#vdSiteModal');
        const codeModal = new bootstrap.Modal('#vdCodeModal');
        const confirmModal = new bootstrap.Modal('#vdConfirm');
        let codeId = null, confirmGo = null;

        function ask(text, go) {
            $('#vdConfirmText').text(text);
            confirmGo = go;
            confirmModal.show();
        }
        $('#vdConfirmGo').on('click', function () {
            confirmModal.hide();
            if (confirmGo) confirmGo();
            confirmGo = null;
        });

        function showCode(id, code, plugin) {
            codeId = id;
            $('#vdCodeText').text(code);
            $('#vdCodePlugin').text(plugin || 'plugin');
            codeModal.show();
        }

        $('#vdAdd').on('click', function () {
            $('#vdSiteTitle').text('Add a site');
            $('#vdSiteId').val('');
            $('#vdRoleBox').show();
            $('input[name="vdRole"]').prop('checked', false);
            $('input[name="vdRole"]:not(:disabled)').first().prop('checked', true);
            $('#vdSiteName, #vdSiteUrl').val('');
            siteModal.show();
        });
        $('.vd-edit').on('click', function () {
            const $tr = $(this).closest('tr');
            $('#vdSiteTitle').text('Change the site');
            $('#vdSiteId').val($tr.data('id'));
            $('#vdRoleBox').hide();
            $('#vdSiteName').val($tr.data('name'));
            $('#vdSiteUrl').val($tr.data('url'));
            siteModal.show();
        });
        $('#vdSiteSave').on('click', function () {
            const id = $('#vdSiteId').val();
            const data = { name: $('#vdSiteName').val(), url: $('#vdSiteUrl').val() };
            if (id) data.id = id; else data.role = $('input[name="vdRole"]:checked').val() || '';
            vd.post(routes.save, data, $(this), 'Saving…').done(function (r) {
                siteModal.hide();
                toastr.success(r.message);
                if (r.data && r.data.code) {
                    showCode(r.data.id, r.data.code, '');
                    $('#vdCodeModal').one('hidden.bs.modal', function () { location.reload(); });
                } else {
                    setTimeout(function () { location.reload(); }, 900);
                }
            });
        });

        $('.vd-code').on('click', function () {
            const id = $(this).closest('tr').data('id');
            vd.post(routes.code, { id: id }, $(this), 'Loading…').done(function (r) { showCode(id, r.data.code, r.data.plugin); });
        });
        $('#vdCodeFresh').on('click', function () {
            const $b = $(this);
            ask('Make a new code? The plugin stops working with DS AXIS until the new code is pasted into it.', function () {
                vd.post(routes.code, { id: codeId, fresh: 1 }, $b, 'Making…').done(function (r) {
                    $('#vdCodeText').text(r.data.code);
                    toastr.success(r.message);
                });
            });
        });
        $('#vdCodeCopy').on('click', function () {
            const text = $('#vdCodeText').text();
            const done = function () { toastr.success('Copied.'); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, function () { toastr.info('Select the code and copy it.'); });
            } else {
                const range = document.createRange();
                range.selectNodeContents(document.getElementById('vdCodeText'));
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
                toastr.info('The code is selected: press Ctrl+C.');
            }
        });

        $('.vd-check').on('click', function () {
            const $b = $(this);
            vd.post(routes.check, { id: $b.closest('tr').data('id') }, $b, 'Checking…').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.reload(); }, 1200);
            }).fail(function () { setTimeout(function () { location.reload(); }, 2500); });
        });
        $('.vd-del').on('click', function () {
            const $tr = $(this).closest('tr'), $b = $(this);
            ask('Remove ' + $tr.data('name') + '? Its plugin stops answering DS AXIS.', function () {
                vd.post(routes.del, { id: $tr.data('id') }, $b, '').done(function (r) {
                    toastr.success(r.message);
                    $tr.fadeOut(300, function () { $(this).remove(); });
                });
            });
        });
    });
</script>
@endsection
