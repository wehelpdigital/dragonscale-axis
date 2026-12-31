@extends('layouts.master')

@section('title') Studio @endsection

@section('css')
@include('studio._styles')
@endsection

@php
    $aiOn = count($ai['image']) || count($ai['video']);
    $pages = [
        'presets' => $presets,
        'routes' => $routes + ['projectAction' => route('studio-project.action'), 'mediaAction' => route('studio-media.action'), 'editor' => route('studio-editor.index'), 'record' => route('studio-record.index')],
        'ai' => $ai,
        'aiSeconds' => config('studio.ai.video_seconds'),
        'aiResolutions' => config('studio.ai.video_resolutions'),
    ] + $vendor;
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Studio @endslot
        @slot('title') Create @endslot
    @endcomponent

    <div id="studio">
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="st-actions mb-4">
            <a class="st-action rec" href="{{ route('studio-record.index') }}">
                <i class="bx bx-video-recording big"></i><b>Record</b>
                <span>Camera, screen, or both. Sized for TikTok, Reels, Shorts and more.</span>
            </a>
            <button type="button" class="st-action up" data-bs-toggle="modal" data-bs-target="#stUploadModal">
                <i class="bx bx-cloud-upload big"></i><b>Upload</b>
                <span>Videos, photos or music from your computer or phone.</span>
            </button>
            <button type="button" class="st-action ai" data-bs-toggle="modal" data-bs-target="#stAiModal">
                <i class="bx bx-magic-wand big"></i><b>Create with AI</b>
                <span>{{ $aiOn ? 'Describe a picture or a short video and let AI make it.' : 'Add an OpenAI or Gemini key in Settings to start.' }}</span>
            </button>
            <a class="st-action design" href="{{ route('studio-design.index') }}">
                <i class="bx bx-palette big"></i><b>Design a post</b>
                <span>Branded image posts from templates: for each company and your personal account.</span>
            </a>
        </div>

        <div class="row">
            <div class="col-xl-9">
                <div class="card">
                    <div class="card-body">
                        <div class="st-bar">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-film me-1"></i>Projects</h5>
                            <div class="push d-flex gap-2">
                                <a class="btn btn-sm btn-light" href="{{ route('studio-exports.index') }}"><i class="bx bx-export me-1"></i>Exports</a>
                                <a class="btn btn-sm btn-light" href="{{ route('studio-design.index') }}"><i class="bx bx-palette me-1"></i>New design</a>
                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#stNewModal"><i class="bx bx-plus me-1"></i>New video</button>
                            </div>
                        </div>
                        {{-- bigger cards; the picture is shown whole (on a blurred copy of itself) and the size label sits under the title, not on the picture --}}
                        <div class="st-grid st-projects">
                            @forelse ($projects as $p)
                                @php $pr = $p->preset(); @endphp
                                <div class="st-card" data-project="{{ $p->id }}">
                                    <a class="pic" href="{{ $p->openUrl() }}">
                                        @if ($p->thumbUrl())<img class="bg" src="{{ $p->thumbUrl() }}" alt="" loading="lazy"><img class="fg" src="{{ $p->thumbUrl() }}" alt="" loading="lazy">@else<i class="bx {{ $p->isDesign() ? 'bx-palette' : 'bx-movie' }}"></i>@endif
                                        @unless ($p->isDesign())<span class="dur">{{ $p->durationLabel() }}</span>@endunless
                                    </a>
                                    <div class="body">
                                        <b title="{{ $p->name }}">{{ $p->name }}</b>
                                        <span class="kind{{ $p->isDesign() ? ' is-design' : '' }}"><i class="bx {{ $p->isDesign() ? 'bx-palette' : ($pr['icon'] ?? 'bx-crop') }}"></i> {{ $p->isDesign() ? 'Design · ' : '' }}{{ $pr['label'] ?? 'Custom' }}</span>
                                        <small>{{ $p->width }}×{{ $p->height }} · edited {{ $p->updated_at->diffForHumans() }}</small>
                                        <div class="acts">
                                            <a class="btn btn-sm btn-primary" href="{{ $p->openUrl() }}"><i class="bx bx-edit"></i> Edit</a>
                                            <div class="dropdown">
                                                <button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown"><i class="bx bx-dots-horizontal-rounded"></i></button>
                                                <ul class="dropdown-menu">
                                                    @if ($p->lastExportId)
                                                        @php $exported = $p->lastExportIds(); @endphp
                                                        <li><a class="dropdown-item" href="{{ route('studio-scheduler.index', ['media' => implode(',', $exported), 'brand' => $p->brandId]) }}"><i class="bx bx-calendar-plus me-2"></i>Schedule last export{{ count($exported) > 1 ? ' (' . count($exported) . ' pages)' : '' }}</a></li>
                                                        <li><a class="dropdown-item" href="{{ route('studio-exports.index', ['project' => $p->id]) }}"><i class="bx bx-folder-open me-2"></i>All its exports</a></li>
                                                    @else
                                                        <li><a class="dropdown-item" href="{{ $p->openUrl() }}&export={{ $p->isDesign() ? 'jpg' : 'video' }}&schedule=1"><i class="bx bx-calendar-plus me-2"></i>Export &amp; schedule</a></li>
                                                    @endif
                                                    <li><a class="dropdown-item st-pact" href="#" data-act="rename" data-name="{{ $p->name }}"><i class="bx bx-rename me-2"></i>Rename</a></li>
                                                    <li><a class="dropdown-item st-pact" href="#" data-act="duplicate"><i class="bx bx-duplicate me-2"></i>Duplicate</a></li>
                                                    <li><a class="dropdown-item text-danger st-pact" href="#" data-act="delete" data-name="{{ $p->name }}"><i class="bx bx-trash me-2"></i>Delete</a></li>
                                                </ul>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            @empty
                                <div class="st-empty"><i class="bx bx-movie-play"></i><p class="text-dark mb-1">No projects yet.</p><small class="text-secondary">Record, upload or make something with AI to start one.</small></div>
                            @endforelse
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="st-bar">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-images me-1"></i>Library</h5>
                            <div class="st-chips" id="stLibFilter">
                                <button type="button" class="st-chip is-on" data-kind="">All</button>
                                <button type="button" class="st-chip" data-kind="video">Videos <span class="text-secondary">{{ $counts['video'] ?? 0 }}</span></button>
                                <button type="button" class="st-chip" data-kind="image">Photos <span class="text-secondary">{{ $counts['image'] ?? 0 }}</span></button>
                                <button type="button" class="st-chip" data-kind="audio">Audio <span class="text-secondary">{{ $counts['audio'] ?? 0 }}</span></button>
                                <button type="button" class="st-chip" data-source="export">Exports</button>
                                <a class="st-chip text-decoration-none" href="{{ route('studio-exports.index') }}" title="Every export, to download or schedule">All exports <i class="bx bx-right-arrow-alt"></i></a>
                                <button type="button" class="st-chip" data-source="ai">AI</button>
                            </div>
                            <div class="push d-flex gap-2 align-items-center"><input type="search" class="form-control form-control-sm" id="stLibQ" placeholder="Search names" style="width:12rem"><a class="btn btn-sm btn-light text-nowrap" href="{{ route('studio-media-library.index') }}" title="Where each file is used, and clear out the ones nothing needs"><i class="bx bx-images me-1"></i>Manage files</a></div>
                        </div>
                        <div class="st-grid" id="stLib"><div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i>Loading…</div></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-3">
                <div class="card">
                    <div class="card-body">
                        <div class="st-bar mb-2">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-calendar-event me-1"></i>Coming up</h5>
                            <a href="{{ route('studio-scheduler.index') }}" class="push btn btn-sm btn-light">Scheduler</a>
                        </div>
                        @forelse ($upcoming as $post)
                            <div class="st-post">
                                <div class="pic">@if ($post->media && $post->media->thumbUrl())<img src="{{ $post->media->thumbUrl() }}" alt="">@else<i class="bx bx-image"></i>@endif</div>
                                <div class="txt">
                                    <b>{{ $post->excerpt(60) }}</b>
                                    <small class="text-secondary">{{ optional($post->brand)->name }} · {{ optional($post->scheduledAt)->format('M j, g:i A') }}</small>
                                    <div>@foreach ($post->targets as $t)<span class="tg" title="{{ config('studio.platforms.' . $t->platform . '.label') }}"><i class="bx {{ config('studio.platforms.' . $t->platform . '.icon') }}"></i></span>@endforeach</div>
                                </div>
                            </div>
                        @empty
                            <p class="text-secondary mb-0 small">Nothing scheduled. Export a video in the editor, then schedule it to a company or your personal account.</p>
                        @endforelse
                    </div>
                </div>
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-2"><i class="bx bx-buildings me-1"></i>Companies</h5>
                        @foreach ($brands as $b)
                            <div class="st-brand mb-2">
                                @include('studio._brand-logo', ['b' => $b])
                                <div><b class="text-dark d-block">{{ $b->name }}</b><small class="text-secondary">{{ $b->accounts()->usableBy(auth()->id())->count() }} account(s) connected</small></div>
                            </div>
                        @endforeach
                        <a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-light w-100 mt-1"><i class="bx bx-link me-1"></i>Connect social accounts</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Upload --}}
    <div class="modal fade st-modal" id="stUploadModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-cloud-upload me-2"></i>Upload</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="d-block border border-2 border-dashed rounded-3 text-center p-4 mb-3" id="stDrop" style="border-style: dashed !important; cursor: pointer;">
                        <i class="bx bx-cloud-upload text-primary" style="font-size: 2.5rem;"></i>
                        <span class="d-block text-dark">Drop videos, photos or music here, or click to choose</span>
                        <small class="text-secondary">Videos up to 2 GB (uploaded in pieces, so a slow connection is fine).</small>
                        <input type="file" id="stFiles" multiple hidden accept="video/*,image/*,audio/*">
                    </label>
                    <div class="row g-2 align-items-end mb-2">
                        <div class="col-sm-6">
                            <label class="form-label text-dark small mb-1" for="stUpPreset">Size of the project it opens in</label>
                            <select class="form-select form-select-sm" id="stUpPreset">
                                @foreach ($presets as $k => $p)<option value="{{ $k }}">{{ $p['label'] }} ({{ $p['ratio'] }})</option>@endforeach
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-dark small mb-1" for="stUpBrand">Company</label>
                            <select class="form-select form-select-sm" id="stUpBrand"><option value="">None yet</option>@foreach ($brands as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
                        </div>
                    </div>
                    <div id="stUpList"></div>
                </div>
            </div>
        </div>
    </div>

    {{-- AI --}}
    <div class="modal fade st-modal" id="stAiModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-magic-wand me-2"></i>Create with AI</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    @if (! $aiOn)
                        <div class="text-center py-3">
                            <i class="bx bx-key text-secondary" style="font-size: 2.5rem;"></i>
                            <p class="text-dark mt-2 mb-1">No AI key yet.</p>
                            <small class="text-secondary">Add an OpenAI key (pictures) or a Google Gemini key (pictures and videos) in <a href="{{ route('studio-settings.index') }}#ai">Studio &gt; Settings</a>.</small>
                        </div>
                    @else
                        <div class="row g-3">
                            <div class="col-md-7">
                                <div class="btn-group w-100 mb-3" role="group">
                                    <input type="radio" class="btn-check" name="stAiKind" id="stAiImg" value="image" checked>
                                    <label class="btn btn-outline-primary" for="stAiImg"><i class="bx bx-image me-1"></i>Picture</label>
                                    <input type="radio" class="btn-check" name="stAiKind" id="stAiVid" value="video" @disabled(! count($ai['video']))>
                                    <label class="btn btn-outline-primary" for="stAiVid"><i class="bx bx-video me-1"></i>Video</label>
                                </div>
                                <label class="form-label text-dark" for="stAiPrompt">Describe it</label>
                                <textarea class="form-control" id="stAiPrompt" rows="5" maxlength="3000" placeholder="e.g. Close-up of rice seedlings in morning dew, soft golden light, realistic photo"></textarea>
                                <div class="row g-2 mt-1">
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark small mb-1" for="stAiModel">Model</label>
                                        <select class="form-select form-select-sm" id="stAiModel"></select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark small mb-1" for="stAiPreset">Shape (where it goes)</label>
                                        <select class="form-select form-select-sm" id="stAiPreset">@foreach ($presets as $k => $p)<option value="{{ $k }}">{{ $p['label'] }} ({{ $p['ratio'] }})</option>@endforeach</select>
                                    </div>
                                    <div class="col-sm-6 st-ai-video" hidden>
                                        <label class="form-label text-dark small mb-1" for="stAiSecs">Length (seconds)</label>
                                        <input type="number" class="form-control form-control-sm" id="stAiSecs" value="8" min="{{ config('studio.ai.video_seconds')[0] }}" max="{{ config('studio.ai.video_seconds')[1] }}">
                                    </div>
                                    <div class="col-sm-6 st-ai-video" hidden>
                                        <label class="form-label text-dark small mb-1" for="stAiRes">Quality</label>
                                        <select class="form-select form-select-sm" id="stAiRes">@foreach (config('studio.ai.video_resolutions') as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                                    </div>
                                </div>
                                <p class="form-text mt-2 mb-0">Pictures take 10–60 seconds; videos one to five minutes. You can close this window: it lands in your library either way.</p>
                                <button type="button" class="btn btn-primary w-100 mt-3" id="stAiGo"><i class="bx bx-magic-wand me-1"></i>Generate</button>
                            </div>
                            <div class="col-md-5">
                                <div class="st-prev" id="stAiOut" style="min-height: 16rem;"><span class="text-white-50 small p-3 text-center">Your result shows here.</span></div>
                                <div class="d-flex gap-2 mt-2" id="stAiActs" hidden>
                                    <button type="button" class="btn btn-success flex-fill" id="stAiEdit"><i class="bx bx-edit me-1"></i>Open in editor</button>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- New project --}}
    <div class="modal fade st-modal" id="stNewModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-plus-circle me-2"></i>New project</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-dark" for="stNewName">Name</label>
                        <input type="text" class="form-control" id="stNewName" maxlength="150" placeholder="e.g. Rice trivia #1">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-dark" for="stNewPreset">Size</label>
                        <select class="form-select" id="stNewPreset">@foreach ($presets as $k => $p)<option value="{{ $k }}">{{ $p['label'] }} · {{ $p['width'] }}×{{ $p['height'] }} · up to {{ gmdate($p['maxSeconds'] >= 3600 ? 'G:i:s' : 'i:s', $p['maxSeconds']) }}</option>@endforeach</select>
                    </div>
                    <div>
                        <label class="form-label text-dark" for="stNewBrand">Company</label>
                        <select class="form-select" id="stNewBrand"><option value="">None yet</option>@foreach ($brands as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
                        <div class="form-text">Sets the theme of the trivia and titles you add.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="stNewGo"><i class="bx bx-right-arrow-alt me-1"></i>Open the editor</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Preview --}}
    <div class="modal fade st-modal" id="stPrevModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-truncate" id="stPrevTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body"><div class="st-prev" id="stPrevBody"></div><div class="st-sub mt-2" id="stPrevMeta"></div></div>
            </div>
        </div>
    </div>

    {{-- Delete --}}
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-trash text-danger me-2"></i>Confirm Delete</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0">Are you sure you want to delete <strong id="deleteItemName"></strong>?</p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_HOME = @json($pages);</script>
@include('studio._scripts')
<script>
$(function () {
    const C = window.STUDIO_HOME;
    Studio.routes = C.routes;
    const esc = Studio.esc;
    let lib = [];
    let filter = { kind: '', source: '', q: '' };
    let toDelete = null;

    // ---------------- library ----------------
    async function loadLib() {
        try {
            const res = await Studio.get(C.routes.library, Object.assign({ per: 120 }, filter));
            lib = res.data;
            renderLib();
        } catch (e) {
            $('#stLib').html('<div class="st-empty text-danger">' + esc(e.message) + '</div>');
        }
    }
    function card(m) {
        const pic = m.thumb ? '<img src="' + esc(m.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (m.kind === 'audio' ? 'bx-music' : m.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>';
        const busy = m.status === 'generating';
        return '<div class="st-card" data-media="' + m.id + '">'
            + '<a class="pic" href="#" data-prev="' + m.id + '">' + (busy ? '<i class="bx bx-loader-alt bx-spin"></i>' : pic) + '<span class="tag">' + esc(m.sourceLabel) + '</span>' + (m.duration ? '<span class="dur">' + Studio.time(m.duration) + '</span>' : '') + '</a>'
            + '<div class="body"><b title="' + esc(m.name) + '">' + esc(m.name) + '</b><small>' + (busy ? 'Being made by AI…' : esc(m.sizeLabel + ' · ' + m.createdAt)) + '</small>'
            + (busy ? '' : '<div class="acts">'
                + (m.kind !== 'audio' ? '<button type="button" class="btn btn-sm btn-primary" data-edit="' + m.id + '"><i class="bx bx-edit"></i> Edit</button>' : '')
                + (m.kind !== 'audio' ? '<a class="btn btn-sm btn-success" href="' + esc(C.routes.scheduler) + '?media=' + m.id + '" title="Schedule"><i class="bx bx-calendar-plus"></i></a>' : '')
                + '<a class="btn btn-sm btn-light" href="' + esc(m.url) + '&download=1" title="Download"><i class="bx bx-download"></i></a>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-del="' + m.id + '" title="Delete"><i class="bx bx-trash"></i></button></div>')
            + '</div></div>';
    }
    function renderLib() {
        $('#stLib').html(lib.length ? lib.map(card).join('') : '<div class="st-empty"><i class="bx bx-folder-open"></i><p class="text-dark mb-1">Nothing here yet.</p><small class="text-secondary">Record, upload or make something with AI.</small></div>');
    }
    $('#stLibFilter').on('click', '.st-chip', function () {
        $('#stLibFilter .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        filter.kind = $(this).data('kind') || '';
        filter.source = $(this).data('source') || '';
        loadLib();
    });
    let qTimer = null;
    $('#stLibQ').on('input', function () {
        clearTimeout(qTimer);
        qTimer = setTimeout(() => { filter.q = this.value.trim(); loadLib(); }, 300);
    });
    $('#stLib').on('click', '[data-prev]', function (e) {
        e.preventDefault();
        const m = lib.find((x) => x.id === Number($(this).data('prev')));
        if (!m || !m.url) return;
        $('#stPrevTitle').text(m.name);
        const body = m.kind === 'video' ? '<video src="' + esc(m.url) + '" controls autoplay playsinline></video>' : m.kind === 'image' ? '<img src="' + esc(m.url) + '" alt="">' : '<audio src="' + esc(m.url) + '" controls autoplay class="w-100 m-3"></audio>';
        $('#stPrevBody').html(body);
        $('#stPrevMeta').html([m.width && m.height ? m.width + '×' + m.height : '', m.duration ? Studio.time(m.duration, true) : '', m.sizeLabel, m.license ? esc(m.license) : '', m.attribution ? 'Credit: ' + esc(m.attribution) : '', m.prompt ? 'Prompt: ' + esc(m.prompt) : ''].filter(Boolean).join(' · '));
        bootstrap.Modal.getOrCreateInstance(document.getElementById('stPrevModal')).show();
    });
    $('#stPrevModal').on('hidden.bs.modal', () => $('#stPrevBody').empty());
    $('#stLib').on('click', '[data-edit]', function () {
        openEditor({ mediaId: Number($(this).data('edit')) }, $(this));
    });
    $('#stLib').on('click', '[data-del]', function () {
        const m = lib.find((x) => x.id === Number($(this).data('del')));
        toDelete = { kind: 'media', id: m.id };
        $('#deleteItemName').text(m.name);
        $('#deleteModal').modal('show');
    });

    // ---------------- projects ----------------
    $('.st-pact').on('click', async function (e) {
        e.preventDefault();
        const id = Number($(this).closest('[data-project]').data('project'));
        const act = $(this).data('act');
        if (act === 'delete') {
            toDelete = { kind: 'project', id };
            $('#deleteItemName').text($(this).data('name'));
            $('#deleteModal').modal('show');
            return;
        }
        try {
            if (act === 'rename') {
                const name = await Studio.ask('', { title: 'New name', value: $(this).data('name'), ok: 'Rename', maxlength: 150 });
                if (!name || !name.trim()) return;
                await Studio.api('POST', C.routes.projectAction, { id, action: 'rename', name });
                location.reload();
            } else if (act === 'duplicate') {
                const res = await Studio.api('POST', C.routes.projectAction, { id, action: 'duplicate' });
                window.location.href = res.data.url;
            }
        } catch (err) {
            toastr.error(err.message, 'Error!');
        }
    });
    $('#confirmDelete').on('click', async function () {
        if (!toDelete) return;
        const $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');
        try {
            if (toDelete.kind === 'project') {
                await Studio.api('POST', C.routes.projectAction, { id: toDelete.id, action: 'delete' });
                $('[data-project="' + toDelete.id + '"]').fadeOut(300, function () { $(this).remove(); });
            } else {
                await Studio.api('POST', C.routes.mediaAction, { id: toDelete.id, action: 'delete' });
                lib = lib.filter((m) => m.id !== toDelete.id);
                renderLib();
            }
            $('#deleteModal').modal('hide');
            toastr.success('Deleted successfully!');
        } catch (err) {
            toastr.error(err.message, 'Error!');
        } finally {
            $btn.prop('disabled', false).html('Delete');
            toDelete = null;
        }
    });

    async function openEditor(body, $btn) {
        if ($btn) $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        try {
            const res = await Studio.api('POST', C.routes.projectCreate, body);
            window.location.href = res.data.url;
        } catch (err) {
            toastr.error(err.message, 'Error!');
            if ($btn) $btn.prop('disabled', false).html('<i class="bx bx-edit"></i> Edit');
        }
    }
    $('#stNewGo').on('click', function () {
        openEditor({ name: $('#stNewName').val().trim() || null, presetKey: $('#stNewPreset').val(), brandId: $('#stNewBrand').val() || null }, $(this));
    });

    // ---------------- upload ----------------
    const drop = document.getElementById('stDrop');
    ['dragover', 'dragenter'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('border-primary'); }));
    drop.addEventListener('dragleave', () => drop.classList.remove('border-primary'));
    drop.addEventListener('drop', (e) => { e.preventDefault(); drop.classList.remove('border-primary'); upload(Array.from(e.dataTransfer.files)); });
    $('#stFiles').on('change', function () { upload(Array.from(this.files)); this.value = ''; });

    async function upload(files) {
        for (const file of files) {
            const id = 'u' + Math.random().toString(36).slice(2);
            $('#stUpList').append('<div class="st-acc" id="' + id + '"><div class="ic bg-primary"><i class="bx bx-file"></i></div><div class="who"><b>' + esc(file.name) + '</b><small>' + Studio.bytes(file.size) + ' · <span class="st-p">0%</span></small><div class="progress mt-1" style="height:5px"><div class="progress-bar" style="width:0%"></div></div></div><div class="st-a"></div></div>');
            const $row = $('#' + id);
            try {
                const m = await Studio.upload(file, { name: file.name, source: 'upload' }, (f) => {
                    $row.find('.progress-bar').css('width', Math.round(f * 100) + '%');
                    $row.find('.st-p').text(Math.round(f * 100) + '%');
                });
                $row.find('.st-p').text('Uploaded');
                $row.find('.progress').remove();
                if (m.kind !== 'audio') {
                    $row.find('.st-a').html('<button type="button" class="btn btn-sm btn-primary">Open in editor</button>').find('button').on('click', function () {
                        openEditor({ mediaId: m.id, presetKey: $('#stUpPreset').val(), brandId: $('#stUpBrand').val() || null }, $(this));
                    });
                }
                lib.unshift(m);
                renderLib();
            } catch (err) {
                $row.find('.who small').html('<span class="text-danger">' + esc(err.message) + '</span>');
                $row.find('.progress').remove();
            }
        }
    }

    // ---------------- AI ----------------
    let aiKind = 'image', aiDone = null;
    function aiModels() {
        const list = C.ai[aiKind] || [];
        $('#stAiModel').html(list.map((m) => '<option value="' + esc(m.provider + '|' + m.model) + '">' + esc(m.label) + '</option>').join(''));
        $('.st-ai-video').prop('hidden', aiKind !== 'video');
    }
    $('input[name="stAiKind"]').on('change', function () { aiKind = this.value; aiModels(); });
    aiModels();
    $('#stAiGo').on('click', async function () {
        const prompt = $('#stAiPrompt').val().trim();
        if (prompt.length < 5) return $('#stAiPrompt').focus();
        const [provider, model] = String($('#stAiModel').val() || '').split('|');
        const preset = C.presets[$('#stAiPreset').val()];
        const $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Making it…');
        $('#stAiActs').prop('hidden', true);
        $('#stAiOut').html('<div class="text-center text-white-50 p-4"><i class="bx bx-loader-alt bx-spin fs-2"></i><div class="small mt-2">' + (aiKind === 'video' ? 'Videos take one to five minutes…' : 'Usually 10–60 seconds…') + '</div></div>');
        try {
            const res = await Studio.api('POST', C.routes.aiStart, { kind: aiKind, provider, model, prompt, width: preset.width, height: preset.height,
                seconds: aiKind === 'video' ? Number($('#stAiSecs').val()) : null, resolution: aiKind === 'video' ? $('#stAiRes').val() : null });
            const job = res.data;
            Studio.api('POST', C.routes.aiRun, { id: job.id }).catch(() => null);
            for (let i = 0; i < 300; i++) {
                await Studio.sleep(i < 10 ? 3000 : 6000);
                const s = (await Studio.get(C.routes.aiStatus, { id: job.id })).data;
                if (s.status === 'done' && s.media) {
                    aiDone = s.media;
                    $('#stAiOut').html(s.media.kind === 'video' ? '<video src="' + esc(s.media.url) + '" controls autoplay loop playsinline></video>' : '<img src="' + esc(s.media.url) + '" alt="">');
                    $('#stAiActs').prop('hidden', false);
                    lib.unshift(s.media);
                    renderLib();
                    break;
                }
                if (s.status === 'failed') {
                    $('#stAiOut').html('<div class="text-danger p-3 small">' + esc(s.error || 'The AI could not make it.') + '</div>');
                    break;
                }
            }
        } catch (err) {
            $('#stAiOut').html('<div class="text-danger p-3 small">' + esc(err.message) + '</div>');
        } finally {
            $btn.prop('disabled', false).html('<i class="bx bx-magic-wand me-1"></i>Generate');
        }
    });
    $('#stAiEdit').on('click', function () {
        if (aiDone) openEditor({ mediaId: aiDone.id, presetKey: $('#stAiPreset').val() }, $(this));
    });

    loadLib();
});
</script>
@endsection
