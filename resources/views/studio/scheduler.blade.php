@extends('layouts.master')

@section('title') Scheduler · Studio @endsection

@section('css')
@include('studio._styles')
@endsection

@php
    $brandData = $brands->map(fn ($b) => [
        'id' => $b->id,
        'name' => $b->name,
        'hashtags' => $b->defaultHashtags,
        'color' => optional($b->theme)->colors['primary'] ?? '#556ee6',
        'icon' => $b->iconUrl(),
        'initials' => $b->initials(),
        'tile' => $b->tileColors(),
        // 2026-12-09: only the company's own platforms (never X)
        'accounts' => $b->accounts->filter(fn ($a) => $b->usesPlatform($a->platform))->map(fn ($a) => [
            'id' => $a->id, 'platform' => $a->platform, 'name' => $a->displayName(), 'avatar' => $a->avatarUrl,
            'status' => $a->status, 'daysLeft' => $a->daysLeft(), 'error' => $a->lastError,
        ])->values(),
    ])->values();
    $mediaData = $media->map->toLibrary()->values();
    $pageData = [
        'brands' => $brandData,
        'media' => $mediaData,
        'unexported' => $unexported,
        'platforms' => $platforms,
        'routes' => $routes,
        'textAi' => $textAi,
        'preMedia' => $preMedia?->id,
        'preBrand' => $preBrand,
        'prePost' => $prePost ?? null,
        'now' => now('Asia/Manila')->addMinutes(30)->format('Y-m-d\TH:i'),
        'statuses' => \App\Models\StudioPost::STATUSES,
    ];
    $statusBadge = fn ($s, $map) => '<span class="badge ' . ($map[$s][1] ?? 'bg-secondary') . '">' . e($map[$s][0] ?? $s) . '</span>';
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Scheduler @endslot
    @endcomponent

    <div id="studio">
        <div class="st-bar">
            <div class="st-chips" id="schBrands">
                <button type="button" class="st-chip is-on" data-brand="">All companies</button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip" data-brand="{{ $b->id }}"><span class="d-inline-block rounded-circle me-1" style="width:.6rem;height:.6rem;background:{{ optional($b->theme)->colors['primary'] ?? '#556ee6' }}"></span>{{ $b->name }}</button>
                @endforeach
            </div>
            <div class="push d-flex gap-2">
                <a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-light"><i class="bx bx-git-repo-forked me-1"></i>Flows</a>
                <a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-light"><i class="bx bx-link me-1"></i>Accounts</a>
                <button type="button" class="btn btn-sm btn-primary" id="schNew"><i class="bx bx-plus me-1"></i>New post</button>
            </div>
        </div>

        @if ($brands->every(fn ($b) => $b->accounts->isEmpty()))
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>No social accounts are connected yet. Connect each company's accounts in <a href="{{ route('studio-settings.index') }}">Studio &gt; Settings</a>, then schedule here.</div>
        @endif

        @foreach ($extensionNotes ?? [] as $note)
            <div class="alert alert-warning text-dark d-flex align-items-center gap-2"><i class="bx bx-extension fs-5"></i><span class="flex-fill">{{ $note }}</span><a href="{{ route('studio-settings.index') }}#share" class="btn btn-sm btn-dark">Settings</a></div>
        @endforeach
        @if ($waitingShares > 0)
            <div class="alert alert-warning text-dark d-flex align-items-center gap-2"><i class="bx bx-check-shield fs-5"></i><span class="flex-fill">{{ $waitingShares }} {{ $waitingShares === 1 ? 'share' : 'shares' }} to your Facebook profile or groups {{ $waitingShares === 1 ? 'waits' : 'wait' }} for you. Where each post went, and what still needs your OK, is in Flows.</span><a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-dark"><i class="bx bx-git-branch me-1"></i>Open Flows</a></div>
        @endif

        <div class="row">
            <div class="col-xl-8">
                <div class="card"><div class="card-body"><div id="schCalendar"></div></div></div>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-list-ul me-1"></i>Posts</h5>
                        <div id="schList">
                            @forelse ($posts as $p)
                                <div class="st-post" data-post="{{ $p->id }}" data-brand="{{ $p->brandId }}" role="button">
                                    <div class="pic">@if ($p->media && $p->media->thumbUrl())<img src="{{ $p->media->thumbUrl() }}" alt="">@else<i class="bx {{ optional($p->media)->kind === 'video' ? 'bx-video' : 'bx-image' }}"></i>@endif</div>
                                    <div class="txt">
                                        <b>{{ $p->excerpt(60) }}</b>
                                        <small class="text-secondary d-block">{{ optional($p->brand)->name }} · {{ $p->scheduledAt ? $p->scheduledAt->format('M j, g:i A') : 'No time yet' }}</small>
                                        {!! $statusBadge($p->status, \App\Models\StudioPost::STATUSES) !!}
                                        <div>
                                            @foreach ($p->targets as $t)
                                                <span class="tg" title="{{ \App\Models\StudioPostTarget::STATUSES[$t->status][0] ?? $t->status }}{{ $t->lastError ? ': ' . $t->lastError : '' }}">
                                                    <i class="bx {{ config('studio.platforms.' . $t->platform . '.icon') }}"></i>
                                                    <i class="bx {{ ['published' => 'bx-check text-success', 'failed' => 'bx-x text-danger', 'processing' => 'bx-loader-alt bx-spin', 'publishing' => 'bx-loader-alt bx-spin'][$t->status] ?? 'bx-time-five text-secondary' }}"></i>
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @empty
                                <div class="st-empty"><i class="bx bx-calendar"></i><p class="text-dark mb-1">No posts yet.</p><small class="text-secondary">Press "New post", or export a video in the editor and press "Schedule this post".</small></div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Composer --}}
    <div class="modal fade st-modal sc-modal" id="schModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="sc-head">
                        <span class="sc-head-ic"><i class="bx bx-calendar-plus"></i></span>
                        <div>
                            <h5 class="modal-title text-dark mb-0" id="schModalTitle">New post</h5>
                            <small class="text-secondary">Pick what to post, where it goes, and when.</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-0">
                    <div class="row g-0">
                        <div class="col-lg-5 sc-left">
                            <div class="sc-step"><span class="n">1</span><b>Company</b></div>
                            <div class="sc-cos" id="schBrandPick"></div>

                            <div class="sc-step mt-4"><span class="n">2</span><b>Video or photo</b></div>
                            <div id="schPrev"></div>
                            <div class="sc-libbar">
                                <div class="sc-seg" id="schKind" role="group" aria-label="Show">
                                    <button type="button" class="is-on" data-kind="">All</button>
                                    <button type="button" data-kind="video"><i class="bx bx-video"></i> Videos</button>
                                    <button type="button" data-kind="image"><i class="bx bx-image"></i> Photos</button>
                                </div>
                                <div class="sc-search"><i class="bx bx-search"></i><input type="search" class="form-control form-control-sm" id="schMediaQ" placeholder="Search"></div>
                            </div>
                            <div class="sc-grid" id="schPick"></div>
                        </div>
                        <div class="col-lg-7 sc-right">
                            <div class="sc-step"><span class="n">3</span><b>Where to post</b><small class="ms-auto text-secondary" id="schTargetsNote"></small></div>
                            <div class="st-targets" id="schTargets"></div>

                            <div class="sc-step mt-4"><span class="n">4</span><b>Caption</b></div>
                            <div class="sc-cap">
                                <textarea class="form-control" id="schCaption" rows="6" placeholder="What do you want to say? Each platform above can have its own caption too."></textarea>
                                <div class="sc-cap-bar">
                                    <button type="button" class="btn btn-sm btn-light" id="schTags" title="Add the company's usual hashtags"><i class="bx bx-hash"></i> Hashtags</button>
                                    <button type="button" class="btn btn-sm btn-light" id="schCredits" hidden title="Music credits this video's tracks ask for"><i class="bx bx-music"></i> Music credit</button>
                                    @if ($textAi)<button type="button" class="btn btn-sm btn-outline-primary" id="schAiCap"><i class="bx bx-bot"></i> Write with AI</button>@endif
                                    <span class="st-count ms-auto" id="schCount"></span>
                                </div>
                            </div>
                            <div class="sc-field mt-2"><i class="bx bx-purchase-tag-alt"></i><input type="text" class="form-control form-control-sm" id="schTitle" maxlength="150" placeholder="Internal name (only you see it, optional)"></div>

                            <div class="sc-step mt-4"><span class="n">5</span><b>When</b></div>
                            <div class="sc-when" role="group">
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenLater" value="later" checked>
                                <label for="schWhenLater"><i class="bx bx-time-five"></i><b>Schedule</b><small>Pick a day and time</small></label>
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenNow" value="now">
                                <label for="schWhenNow"><i class="bx bx-send"></i><b>Post now</b><small>Goes out in a minute</small></label>
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenDraft" value="draft">
                                <label for="schWhenDraft"><i class="bx bx-save"></i><b>Draft</b><small>Keep it for later</small></label>
                            </div>
                            <div class="mt-2" id="schAtRow">
                                <div class="sc-field"><i class="bx bx-calendar"></i><input type="datetime-local" class="form-control" id="schAt"></div>
                                <div class="form-text">Philippine time.</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer sc-foot">
                    <div class="sc-sum me-auto">
                        <div id="schSum" class="text-dark"></div>
                        <div class="text-danger small" id="schErr"></div>
                    </div>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="schSave"><i class="bx bx-check me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    {{-- A post's details --}}
    <div class="modal fade st-modal" id="schShow" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-detail me-2"></i>Post</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="schShowBody"></div>
                <div class="modal-footer" id="schShowActs"></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/fullcalendar/index.global.min.js') }}"></script>
<script>window.STUDIO_SCHED = @json($pageData);</script>
@include('studio._scripts')
<script>
$(function () {
    const C = window.STUDIO_SCHED;
    Studio.routes = C.routes;
    const esc = Studio.esc;
    const P = C.platforms;
    const media = new Map(C.media.map((m) => [m.id, m]));
    let brandFilter = '';
    let st = null; // the composer's state
    let tiktokInfo = {};

    // ---------------- calendar & list ----------------
    const cal = new FullCalendar.Calendar(document.getElementById('schCalendar'), {
        initialView: 'dayGridMonth',
        height: 'auto',
        headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,listWeek' },
        timeZone: 'local',
        events: (info, ok, bad) => {
            $.getJSON(C.routes.data, { start: info.startStr, end: info.endStr, brand: brandFilter }).done(ok).fail(() => bad(new Error('load')));
        },
        eventContent: (arg) => {
            const icons = (arg.event.extendedProps.icons || []).map((i) => '<i class="bx ' + esc(i) + '"></i>').join('');
            return { html: '<div class="st-ev">' + icons + '<span>' + esc(arg.timeText ? arg.timeText + ' ' : '') + esc(arg.event.title) + '</span></div>' };
        },
        eventClick: (arg) => showPost(Number(arg.event.id)),
        dateClick: (arg) => {
            const d = new Date(arg.date);
            if (arg.allDay) d.setHours(10, 0, 0, 0);
            if (d < new Date()) return;
            openComposer(null, { at: toLocal(d) });
        },
    });
    cal.render();

    function toLocal(d) {
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    $('#schBrands').on('click', '.st-chip', function () {
        $('#schBrands .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        brandFilter = String($(this).data('brand') || '');
        $('#schList [data-post]').each(function () { $(this).toggle(!brandFilter || String($(this).data('brand')) === brandFilter); });
        cal.refetchEvents();
    });
    $('#schList').on('click', '[data-post]', function () { showPost(Number($(this).data('post'))); });
    // ---------------- composer ----------------
    function openComposer(post, pre) {
        pre = pre || {};
        st = {
            id: post ? post.id : null,
            brandId: post ? post.brandId : (pre.brand || C.preBrand || (C.brands[0] && C.brands[0].id)),
            mediaId: post ? post.mediaId : (pre.media || C.preMedia || null),
            targets: {},
        };
        if (post) post.targets.forEach((t) => (st.targets[t.accountId] = { on: true, caption: t.caption || '', own: !!t.caption, options: t.options || {} }));
        if (post && post.media && !media.has(post.media.id)) media.set(post.media.id, post.media);
        $('#schModalTitle').text(post ? 'Edit post' : 'New post');
        renderBrands();
        $('#schCaption').val(post ? post.caption || '' : '');
        $('#schTitle').val(post ? post.title || '' : '');
        $('#schAt').val(post && post.scheduledAt ? post.scheduledAt : (pre.at || C.now));
        $('input[name="schWhen"][value="' + (post && post.status === 'draft' ? 'draft' : 'later') + '"]').prop('checked', true).trigger('change');
        $('#schErr').text('');
        renderPick();
        renderPreview();
        renderTargets();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('schModal')).show();
    }

    /** The companies as buttons with their logos (the uploaded logo, else the theme's mark, else initials). */
    function renderBrands() {
        $('#schBrandPick').html(C.brands.map((b) => {
            const n = b.accounts.length;
            const logo = b.icon
                ? '<span class="lg has-img"><img src="' + esc(b.icon) + '" alt=""></span>'
                : '<span class="lg" style="background:' + esc(b.tile.bg) + ';color:' + esc(b.tile.ink) + '">' + esc(b.initials) + '</span>';
            return '<button type="button" class="sc-co' + (Number(b.id) === Number(st.brandId) ? ' is-on' : '') + '" data-brand="' + b.id + '">' + logo
                + '<span class="t"><b>' + esc(b.name) + '</b><small>' + (n ? n + ' account' + (n === 1 ? '' : 's') : 'No accounts yet') + '</small></span></button>';
        }).join(''));
    }
    $('#schNew').on('click', () => openComposer(null));
    // ?media= (Schedule from Exports, the editor, the designer, the library) opens the composer with
    // that file, ?post= opens that post. Both wait until this whole script has run: the composer's
    // picker reads kindFilter, declared further down (called right here it threw, the composer
    // never opened and the rest of the page's buttons were never wired; fixed 2026-12-10).
    setTimeout(() => {
        if (C.preMedia) openComposer(null, { media: C.preMedia, brand: C.preBrand });
        else if (C.prePost) showPost(C.prePost);
    }, 0);

    $('#schBrandPick').on('click', '[data-brand]', function () {
        const id = Number($(this).data('brand'));
        if (id === Number(st.brandId)) return;
        st.brandId = id;
        st.targets = {};
        renderBrands();
        renderTargets();
    });
    $('input[name="schWhen"]').on('change', function () {
        $('#schAtRow').toggle(this.value === 'later' && this.checked);
        if (st) renderSummary();
    });
    $('#schAt').on('change input', () => st && renderSummary());

    let kindFilter = '';
    $('#schKind').on('click', '[data-kind]', function () {
        kindFilter = String($(this).data('kind') || '');
        $('#schKind [data-kind]').removeClass('is-on');
        $(this).addClass('is-on');
        renderPick();
    });

    /** "9:16" for the sizes the Studio makes, else width×height. */
    function ratioOf(w, h) {
        if (!w || !h) return '';
        const r = w / h;
        const known = [[9 / 16, '9:16'], [4 / 5, '4:5'], [1, '1:1'], [16 / 9, '16:9'], [1.91, '1.91:1'], [2 / 3, '2:3'], [3 / 4, '3:4'], [4 / 3, '4:3']];
        const hit = known.find(([v]) => Math.abs(v - r) < 0.02);
        return hit ? hit[1] : w + '×' + h;
    }
    const shortDate = (s) => String(s || '').replace(/, \d{4}.*$/, '');

    /** A tile: the picture whole on a blurred copy of itself, so every size fits the grid. */
    function frame(thumb, kind, inner) {
        return '<div class="fr' + (thumb ? '' : ' none ' + (kind === 'video' ? 'is-video' : 'is-image')) + '">'
            + (thumb ? '<img class="bg" src="' + esc(thumb) + '" alt="" loading="lazy"><img class="fg" src="' + esc(thumb) + '" alt="" loading="lazy">'
                : '<i class="bx ' + (kind === 'video' ? 'bx-movie-play' : 'bx-image') + '"></i>')
            + inner + '</div>';
    }

    function renderPick() {
        const q = ($('#schMediaQ').val() || '').toLowerCase();
        const list = Array.from(media.values()).filter((m) => (!q || m.name.toLowerCase().includes(q)) && (!kindFilter || m.kind === kindFilter));
        // designs and videos saved in the Studio but never exported: only a file can be posted
        const drafts = (C.unexported || []).filter((d) => (!q || d.name.toLowerCase().includes(q)) && (!kindFilter || (d.design ? 'image' : 'video') === kindFilter));
        let html = list.map((m) => {
            const badge = m.kind === 'video'
                ? '<span class="kind"><i class="bx bx-play"></i>' + (m.duration ? ' ' + esc(Studio.time(m.duration)) : '') + '</span>'
                : '<span class="kind"><i class="bx bx-image"></i></span>';
            const ratio = ratioOf(m.width, m.height);
            return '<button type="button" class="sc-tile' + (m.id === st.mediaId ? ' is-on' : '') + '" data-m="' + m.id + '" title="' + esc(m.name) + '">'
                + frame(m.thumb, m.kind, badge + (ratio ? '<span class="ar">' + esc(ratio) + '</span>' : '') + '<span class="tick"><i class="bx bx-check"></i></span>')
                + '<span class="cap"><b>' + esc(m.name) + '</b><small>' + esc(m.sourceLabel || '') + (m.createdAt ? ' · ' + esc(shortDate(m.createdAt)) : '') + '</small></span></button>';
        }).join('');
        if (!list.length) {
            html += '<div class="sc-note">' + (q || kindFilter ? 'Nothing matches.' : drafts.length ? 'Nothing exported yet.' : '<i class="bx bx-info-circle"></i> No videos or photos yet. Make one with <b>Design a post</b> or <b>Create &amp; edit</b>, then Export it.') + '</div>';
        }
        if (drafts.length) {
            html += '<div class="sc-note">Not exported yet: press one to export it and come back with it picked.</div>'
                + drafts.map((d) => '<a class="sc-tile is-draft" href="' + esc(d.url) + '" data-draft="' + d.id + '" title="Open ' + esc(d.name) + ', export it, and come back">'
                + frame(d.thumb, d.design ? 'image' : 'video', '<span class="kind"><i class="bx ' + (d.design ? 'bx-palette' : 'bx-movie') + '"></i></span><span class="go"><i class="bx bx-export"></i> Export &amp; schedule</span>')
                + '<span class="cap"><b>' + esc(d.name) + '</b><small>' + (d.design ? 'Design' : 'Video') + ' · ' + esc(d.size) + '</small></span></a>').join('');
        }
        $('#schPick').html(html);
    }
    $('#schPick').on('click', '[data-draft]', function (e) {
        if (($('#schCaption').val() || '').trim() === '') return;
        e.preventDefault();
        const href = this.href;
        Studio.confirm('The caption typed here is not kept.', { title: 'Leave this post to export it first?', ok: 'Leave and export' })
            .then((yes) => { if (yes) window.location.href = href; });
    });
    $('#schMediaQ').on('input', renderPick);
    $('#schPick').on('click', '[data-m]', function () {
        st.mediaId = Number($(this).data('m'));
        renderPick();
        renderPreview();
        renderTargets();
    });

    function renderPreview() {
        const m = media.get(st.mediaId);
        if (!m) {
            $('#schPrev').html('<div class="sc-empty"><i class="bx bx-image-add"></i><b class="text-dark">Pick a video or photo</b><small class="text-secondary">from your library below</small></div>');
            $('#schCredits').prop('hidden', true);
            if (st) renderSummary();
            return;
        }
        const back = m.thumb || (m.kind === 'image' ? m.url : null);
        const facts = [m.kind === 'video' ? 'Video' : 'Photo'];
        if (m.duration) facts.push(Studio.time(m.duration));
        if (m.width && m.height) facts.push(m.width + '×' + m.height + (ratioOf(m.width, m.height).indexOf(':') !== -1 ? ' · ' + ratioOf(m.width, m.height) : ''));
        if (m.sizeLabel) facts.push(m.sizeLabel);
        $('#schPrev').html('<div class="sc-sel"><div class="stage">' + (back ? '<img class="bg" src="' + esc(back) + '" alt="">' : '')
            + (m.kind === 'video' ? '<video class="fg" src="' + esc(m.url) + '"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' controls playsinline preload="metadata"></video>' : '<img class="fg" src="' + esc(m.url) + '" alt="">')
            + '</div><div class="info"><b class="text-dark" title="' + esc(m.name) + '">' + esc(m.name) + '</b><div class="chips">' + facts.map((f) => '<span>' + esc(f) + '</span>').join('') + '</div></div></div>');
        $('#schCredits').prop('hidden', !(m.credits && m.credits.length));
    }

    function brand() { return C.brands.find((b) => b.id === Number(st.brandId)); }

    function optHtml(acc, t) {
        const o = t.options || {};
        const id = 'o' + acc.id;
        const chk = (k, label, def) => '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-opt="' + k + '" id="' + id + k + '"' + ((o[k] === undefined ? def : o[k]) ? ' checked' : '') + '><label class="form-check-label text-dark" for="' + id + k + '">' + label + '</label></div>';
        let h = '';
        if (acc.platform === 'facebook') {
            h += '<div class="btn-group btn-group-sm mb-2" role="group"><input type="radio" class="btn-check" name="' + id + 'as" id="' + id + 'r" value="reel" data-opt="as"' + ((o.as || 'reel') === 'reel' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'r">Reel (up to 90 s)</label>'
                + '<input type="radio" class="btn-check" name="' + id + 'as" id="' + id + 'v" value="video" data-opt="as"' + (o.as === 'video' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'v">Regular video</label></div>';
        } else if (acc.platform === 'instagram') {
            h += chk('shareToFeed', 'Also show the Reel in the main feed', true);
        } else if (acc.platform === 'youtube') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="100" placeholder="Video title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '">'
                + '<select class="form-select form-select-sm mb-2" data-opt="privacy">' + [['public', 'Public'], ['unlisted', 'Unlisted'], ['private', 'Private']].map(([v, l]) => '<option value="' + v + '"' + ((o.privacy || 'public') === v ? ' selected' : '') + '>' + l + '</option>').join('') + '</select>'
                + chk('madeForKids', 'Made for kids', false) + chk('aiGenerated', 'Contains AI-made or altered realistic content', false)
                + '<div class="form-text">Vertical videos up to 3 minutes show as Shorts.</div>';
        } else if (acc.platform === 'tiktok') {
            const info = tiktokInfo[acc.id];
            const privacy = info && info.privacy && info.privacy.length ? info.privacy : ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'];
            const labels = { PUBLIC_TO_EVERYONE: 'Everyone', MUTUAL_FOLLOW_FRIENDS: 'Friends', FOLLOWER_OF_CREATOR: 'Followers', SELF_ONLY: 'Only me' };
            h += '<div class="small text-dark mb-2">' + (info ? 'Posting as <b>' + esc(info.nickname || info.username || acc.name) + '</b>' : '<i class="bx bx-loader-alt bx-spin"></i> Asking TikTok what this account may post…') + '</div>'
                + '<div class="btn-group btn-group-sm mb-2" role="group"><input type="radio" class="btn-check" name="' + id + 'mode" id="' + id + 'md" value="direct" data-opt="mode"' + ((o.mode || 'direct') === 'direct' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'md">Post it</label>'
                + '<input type="radio" class="btn-check" name="' + id + 'mode" id="' + id + 'mi" value="inbox" data-opt="mode"' + (o.mode === 'inbox' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'mi">Send to my TikTok drafts</label></div>'
                + '<div class="st-tt-direct"' + (o.mode === 'inbox' ? ' hidden' : '') + '>'
                + '<select class="form-select form-select-sm mb-2" data-opt="privacy"><option value="">Who can see it? (choose)</option>' + privacy.map((v) => '<option value="' + v + '"' + (o.privacy === v ? ' selected' : '') + '>' + esc(labels[v] || v) + '</option>').join('') + '</select>'
                + chk('allowComment', 'Allow comments', o.disableComment === false) + chk('allowDuet', 'Allow Duet', o.disableDuet === false) + chk('allowStitch', 'Allow Stitch', o.disableStitch === false)
                + chk('aiGenerated', 'AI-generated content', false)
                + '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" data-opt="consent" id="' + id + 'consent"' + (o.consent ? ' checked' : '') + '><label class="form-check-label text-dark small" for="' + id + 'consent">By posting, I agree to TikTok\'s <a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener">Music Usage Confirmation</a>.</label></div>'
                + (info && info.maxSeconds ? '<div class="form-text">This account can post videos up to ' + Studio.time(info.maxSeconds) + '.</div>' : '')
                + '<div class="form-text">Until TikTok audits the app, it can only post "Only me" videos.</div></div>'
                + '<div class="form-text st-tt-inbox"' + (o.mode === 'inbox' ? '' : ' hidden') + '>TikTok sends it to your inbox; you finish the post in the TikTok app.</div>';
        } else if (acc.platform === 'linkedin' || acc.platform === 'linkedin_page') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="150" placeholder="Video title (optional)" value="' + esc(o.title || '') + '">';
        } else if (acc.platform === 'pinterest') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="100" placeholder="Pin title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '">'
                + '<input class="form-control form-control-sm mb-2" data-opt="link" maxlength="500" placeholder="Link the pin opens (the caption\'s first link, else the website)" value="' + esc(o.link || '') + '">'
                + '<input class="form-control form-control-sm mb-2" data-opt="alt" maxlength="500" placeholder="Picture description for screen readers (optional)" value="' + esc(o.alt || '') + '">'
                + '<div class="form-text">The caption is the pin\'s description (500 characters). Tall 2:3 pictures do best.</div>';
        } else if (acc.platform === 'reddit') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="300" placeholder="Post title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '">'
                + '<div class="form-text">Posted by the DS AXIS Facebook Sharer extension, signed in to Reddit in your Chrome. Hashtags are left out; write it the way people talk in that subreddit.</div>';
        } else if (acc.platform === 'fbprofile') {
            h += '<div class="form-text">Posted on your own Facebook profile by the DS AXIS Facebook Sharer extension in your Chrome, at the time you pick.</div>';
        }
        h += '<div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" data-own id="' + id + 'own"' + (t.own ? ' checked' : '') + '><label class="form-check-label text-dark" for="' + id + 'own">Its own caption</label></div>'
            + '<textarea class="form-control form-control-sm mt-1" data-cap rows="3"' + (t.own ? '' : ' hidden') + ' placeholder="Caption for ' + esc(P[acc.platform].label) + ' only">' + esc(t.caption || '') + '</textarea>';
        return h;
    }

    function renderTargets() {
        const b = brand();
        const m = media.get(st.mediaId);
        if (!b || !b.accounts.length) {
            $('#schTargets').html('<div class="text-secondary small">No accounts connected to ' + esc(b ? b.name : 'this company') + ' yet. <a href="{{ route('studio-settings.index') }}">Connect them in Settings</a>.</div>');
            renderCount();
            return;
        }
        $('#schTargets').html(b.accounts.map((acc) => {
            const t = st.targets[acc.id] || (st.targets[acc.id] = { on: false, caption: '', own: false, options: {} });
            const p = P[acc.platform] || {};
            const can = !m || p[m.kind];
            const warn = acc.status !== 'connected' ? '<span class="badge bg-warning text-dark ms-1">Reconnect</span>' : '';
            return '<div class="st-target' + (t.on && can ? ' is-on' : '') + (can ? '' : ' is-off') + '" data-acc="' + acc.id + '">'
                + '<label class="hd" for="schOn' + acc.id + '">'
                + '<span class="ic" style="background:' + esc(p.color || '#777') + '"><i class="bx ' + esc(p.icon || 'bx-globe') + '"></i></span>'
                + (acc.avatar ? '<img class="ava" src="' + esc(acc.avatar) + '" alt="" referrerpolicy="no-referrer" onerror="this.remove()">' : '')
                + '<span class="who"><b class="text-dark">' + esc(p.label || acc.platform) + warn + '</b><small class="text-secondary">' + esc(acc.name) + '</small>'
                + (can ? '' : '<small class="text-secondary d-block">Does not take ' + (m.kind === 'image' ? 'photos' : 'videos') + ' from the Studio.</small>') + '</span>'
                + '<span class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" id="schOn' + acc.id + '" data-on' + (t.on && can ? ' checked' : '') + (can ? '' : ' disabled') + '></span></label>'
                + '<div class="opts">' + optHtml(acc, t) + '</div></div>';
        }).join(''));
        b.accounts.filter((a) => a.platform === 'tiktok' && st.targets[a.id].on && !tiktokInfo[a.id]).forEach(loadTiktok);
        renderCount();
    }

    function loadTiktok(acc) {
        tiktokInfo[acc.id] = null;
        Studio.get(C.routes.tiktok, { account: acc.id }).then((res) => {
            tiktokInfo[acc.id] = res.data;
            if (st) renderTargets();
        }).catch((e) => {
            tiktokInfo[acc.id] = { privacy: [], nickname: acc.name, error: e.message };
            toastr.warning(e.message, 'TikTok');
            if (st) renderTargets();
        });
    }

    $('#schTargets').on('change', '[data-on]', function () {
        const id = Number($(this).closest('[data-acc]').data('acc'));
        st.targets[id].on = this.checked;
        const acc = brand().accounts.find((a) => a.id === id);
        if (acc.platform === 'tiktok' && this.checked && tiktokInfo[id] === undefined) loadTiktok(acc);
        renderTargets();
    });
    $('#schTargets').on('change input', '[data-opt], [data-own], [data-cap]', function () {
        const box = $(this).closest('[data-acc]');
        const id = Number(box.data('acc'));
        const t = st.targets[id];
        if (this.hasAttribute('data-own')) {
            t.own = this.checked;
            box.find('[data-cap]').prop('hidden', !this.checked);
        } else if (this.hasAttribute('data-cap')) {
            t.caption = this.value;
        } else {
            const k = this.getAttribute('data-opt');
            if (this.type === 'radio') {
                if (this.checked) t.options[k] = this.value;
                if (k === 'mode') {
                    box.find('.st-tt-direct').prop('hidden', this.value === 'inbox');
                    box.find('.st-tt-inbox').prop('hidden', this.value !== 'inbox');
                }
            } else if (this.type === 'checkbox') {
                if (k === 'allowComment') t.options.disableComment = !this.checked;
                else if (k === 'allowDuet') t.options.disableDuet = !this.checked;
                else if (k === 'allowStitch') t.options.disableStitch = !this.checked;
                else t.options[k] = this.checked;
            } else {
                t.options[k] = this.value;
            }
        }
        renderCount();
    });

    function renderCount() {
        const n = Array.from($('#schCaption').val() || '').length;
        const b = brand();
        const on = b ? b.accounts.filter((a) => st.targets[a.id] && st.targets[a.id].on && !st.targets[a.id].own) : [];
        const limits = on.map((a) => ({ name: P[a.platform].label, max: P[a.platform].captionMax }));
        const tight = limits.sort((x, y) => x.max - y.max)[0];
        $('#schCount').text(n + ' characters' + (tight ? ' · ' + tight.name + ' takes up to ' + tight.max : '')).toggleClass('over', !!tight && n > tight.max);
        renderSummary();
    }

    /** The footer: what will happen, and the button says it. */
    function renderSummary() {
        const b = brand();
        const n = b ? b.accounts.filter((a) => st.targets[a.id] && st.targets[a.id].on).length : 0;
        const when = $('input[name="schWhen"]:checked').val();
        const m = media.get(st.mediaId);
        let at = '';
        if (when === 'later' && $('#schAt').val()) {
            const d = new Date($('#schAt').val());
            if (!isNaN(d)) at = d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }) + ' at ' + d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
        }
        const parts = [];
        parts.push(m ? '<i class="bx ' + (m.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i> ' + (m.kind === 'video' ? 'Video' : 'Photo') : '<span class="text-warning"><i class="bx bx-error-circle"></i> No video or photo yet</span>');
        parts.push(n ? '<i class="bx bx-share-alt"></i> ' + n + ' account' + (n === 1 ? '' : 's') : '<span class="text-secondary">No account picked</span>');
        if (when === 'later') parts.push('<i class="bx bx-time-five"></i> ' + (at || 'pick a time'));
        else if (when === 'now') parts.push('<i class="bx bx-send"></i> right away');
        else parts.push('<i class="bx bx-save"></i> kept as a draft');
        $('#schSum').html(parts.join('<span class="dot">·</span>'));
        $('#schTargetsNote').text(n ? n + ' picked' : '');
        if (!$('#schSave').prop('disabled')) $('#schSave').html(saveLabel());
    }
    function saveLabel() {
        const when = $('input[name="schWhen"]:checked').val();
        if (when === 'now') return '<i class="bx bx-send me-1"></i>Post now';
        if (when === 'draft') return '<i class="bx bx-save me-1"></i>Save draft';
        return '<i class="bx bx-calendar-check me-1"></i>' + (st && st.id ? 'Save changes' : 'Schedule post');
    }
    $('#schCaption').on('input', renderCount);

    $('#schTags').on('click', () => {
        const b = brand();
        if (!b || !b.hashtags) return toastr.info('Add the company\'s usual hashtags in Settings first.');
        const cap = $('#schCaption').val().trim();
        $('#schCaption').val(cap + (cap ? '\n\n' : '') + b.hashtags).trigger('input');
    });
    $('#schCredits').on('click', () => {
        const m = media.get(st.mediaId);
        if (!m || !m.credits || !m.credits.length) return;
        const cap = $('#schCaption').val().trim();
        $('#schCaption').val(cap + (cap ? '\n\n' : '') + '🎵 ' + m.credits.join('\n🎵 ')).trigger('input');
    });
    $('#schAiCap').on('click', async function () {
        const b = brand();
        const about = $('#schCaption').val().trim();
        const platforms = b ? b.accounts.filter((a) => st.targets[a.id] && st.targets[a.id].on).map((a) => a.platform) : [];
        const $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        try {
            const res = await Studio.api('POST', C.routes.aiText, { kind: 'caption', about, mediaId: st.mediaId, brandId: st.brandId, platforms });
            $('#schCaption').val(res.data.caption).trigger('input');
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $btn.prop('disabled', false).html('<i class="bx bx-bot"></i> Write with AI');
        }
    });

    $('#schSave').on('click', async function () {
        const b = brand();
        const when = $('input[name="schWhen"]:checked').val();
        const targets = b ? b.accounts.filter((a) => st.targets[a.id] && st.targets[a.id].on).map((a) => {
            const t = st.targets[a.id];
            const options = Object.assign({}, t.options);
            if (a.platform === 'tiktok') {
                ['disableComment', 'disableDuet', 'disableStitch'].forEach((k) => { if (options[k] === undefined) options[k] = true; });
            }
            return { accountId: a.id, caption: t.own ? t.caption : null, options };
        }) : [];
        const $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving…');
        $('#schErr').text('');
        try {
            const res = await Studio.api('POST', C.routes.saveUrl, {
                id: st.id, brandId: st.brandId, mediaId: st.mediaId, title: $('#schTitle').val().trim() || null,
                caption: $('#schCaption').val(), when, scheduledAt: when === 'later' ? $('#schAt').val().replace('T', ' ') : null, targets,
            });
            toastr.success(res.message, 'Saved');
            bootstrap.Modal.getInstance(document.getElementById('schModal')).hide();
            setTimeout(() => location.assign(C.routes.scheduler), 700);
        } catch (e) {
            $('#schErr').text(e.message);
        } finally {
            $btn.prop('disabled', false).html(saveLabel());
        }
    });

    // ---------------- a post ----------------
    const EXT = ['fbprofile', 'reddit'];
    async function showPost(id) {
        try {
            const p = (await Studio.get(C.routes.show, { id })).data;
            const m = p.media;
            const statusMap = C.statuses;
            const b = C.brands.find((x) => x.id === p.brandId);
            let html = '<div class="row g-3"><div class="col-md-5"><div class="st-prev">' + (m ? (m.kind === 'video' ? '<video src="' + esc(m.url) + '" controls playsinline preload="metadata"></video>' : '<img src="' + esc(m.url) + '" alt="">') : '<span class="text-white-50 p-4">File removed</span>') + '</div></div>'
                + '<div class="col-md-7"><div class="mb-2"><span class="badge ' + esc((statusMap[p.status] || [])[1] || 'bg-secondary') + '">' + esc((statusMap[p.status] || [p.status])[0]) + '</span> <span class="text-secondary small">' + esc(b ? b.name : '') + (p.scheduledAt ? ' · ' + esc(p.scheduledAt.replace('T', ' ')) : '') + '</span></div>'
                + '<div class="text-dark small mb-3" style="white-space:pre-wrap">' + esc(p.caption || '(no caption)') + '</div>';
            html += p.targets.map((t) => '<div class="st-acc mb-2" style="display:flex;gap:.6rem;align-items:flex-start;border:1px solid var(--bs-border-color);border-radius:.7rem;padding:.55rem .7rem">'
                + '<span class="ic" style="flex:0 0 2rem;width:2rem;height:2rem;border-radius:.5rem;display:grid;place-items:center;color:#fff;background:' + esc((P[t.platform] || {}).color || '#777') + '"><i class="bx ' + esc((P[t.platform] || {}).icon || 'bx-globe') + '"></i></span>'
                + '<div class="flex-fill" style="min-width:0"><b class="text-dark">' + esc((P[t.platform] || {}).label || t.platform) + '</b> <span class="text-secondary small">' + esc(t.account) + '</span>'
                + '<div class="small"><span class="text-dark">' + esc(t.statusLabel) + '</span>' + (t.publishedAt ? ' · ' + esc(t.publishedAt) : '') + (t.externalUrl ? ' · <a href="' + esc(t.externalUrl) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '') + '</div>'
                + (t.lastError ? '<div class="small text-danger mt-1" style="overflow-wrap:anywhere">' + esc(t.lastError) + '</div>' : '')
                // the buttons under the message, in a row (2026-12-10: beside a long message they were squeezed thin)
                + (() => {
                    const acts = (t.status === 'failed' ? '<button type="button" class="btn btn-sm btn-warning text-nowrap" data-retry="' + t.id + '"><i class="bx bx-revision me-1"></i>Retry</button>' : '')
                        // Facebook profile / Reddit: the Sharer extension posts them; a waiting one can be stopped, one finished by hand marked
                        + (EXT.includes(t.platform) && t.status === 'processing' ? '<button type="button" class="btn btn-sm btn-light text-nowrap" data-stop="' + t.id + '" title="Take it back before the extension posts it"><i class="bx bx-block me-1"></i>Stop</button>' : '')
                        + (EXT.includes(t.platform) && ['processing', 'failed'].includes(t.status) ? '<button type="button" class="btn btn-sm btn-light text-nowrap" data-posted="' + t.id + '" title="You posted it yourself in Chrome (e.g. after a captcha)"><i class="bx bx-check me-1"></i>It went out</button>' : '');
                    return acts ? '<div class="d-flex flex-wrap gap-2 mt-2">' + acts + '</div>' : '';
                })()
                + '</div></div>').join('');
            html += '</div></div>';
            $('#schShowBody').html(html);
            const editable = ['draft', 'scheduled', 'failed', 'canceled'].includes(p.status);
            $('#schShowActs').html(
                '<button type="button" class="btn btn-outline-danger me-auto" data-act="delete"><i class="bx bx-trash me-1"></i>Delete</button>'
                + '<button type="button" class="btn btn-light" data-act="duplicate"><i class="bx bx-duplicate me-1"></i>Copy</button>'
                + (['scheduled', 'draft'].includes(p.status) ? '<button type="button" class="btn btn-light" data-act="cancel"><i class="bx bx-block me-1"></i>Cancel</button><button type="button" class="btn btn-success" data-act="publishNow"><i class="bx bx-send me-1"></i>Post now</button>' : '')
                + (editable ? '<button type="button" class="btn btn-primary" data-act="edit"><i class="bx bx-edit me-1"></i>Edit</button>' : ''));
            $('#schShowActs').off('click').on('click', '[data-act]', async function () {
                const act = $(this).data('act');
                if (act === 'edit') {
                    bootstrap.Modal.getInstance(document.getElementById('schShow')).hide();
                    return openComposer(p);
                }
                if (act === 'delete' && !(await Studio.confirm('Posts already published stay on the platforms.', { title: 'Delete this post?', ok: 'Delete', danger: true }))) return;
                await doAction({ id: p.id, action: act });
            });
            $('#schShowBody').off('click').on('click', '[data-retry]', function () {
                doAction({ id: p.id, action: 'retry', targetId: Number($(this).data('retry')) });
            }).on('click', '[data-stop]', function () {
                doAction({ id: p.id, action: 'stopTarget', targetId: Number($(this).data('stop')) });
            }).on('click', '[data-posted]', async function () {
                const targetId = Number($(this).data('posted'));
                const url = await Studio.ask('The address of the post, to link it (optional).', { title: 'Mark it as posted', placeholder: 'https://', ok: 'Mark as posted', icon: 'bx-check-circle text-success' });
                if (url === null) return;
                doAction({ id: p.id, action: 'markPosted', targetId, url: url.trim() });
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('schShow')).show();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }

    async function doAction(body) {
        try {
            const res = await Studio.api('POST', C.routes.action, body);
            toastr.success(res.message);
            setTimeout(() => location.reload(), 700);
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }
});
</script>
@endsection
