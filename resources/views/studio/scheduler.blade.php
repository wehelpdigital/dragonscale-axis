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
        'accounts' => $b->accounts->map(fn ($a) => [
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
                <a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-light"><i class="bx bx-link me-1"></i>Accounts</a>
                <button type="button" class="btn btn-sm btn-primary" id="schNew"><i class="bx bx-plus me-1"></i>New post</button>
            </div>
        </div>

        @if ($brands->every(fn ($b) => $b->accounts->isEmpty()))
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>No social accounts are connected yet. Connect each company's Facebook, Instagram, YouTube, TikTok, LinkedIn or X in <a href="{{ route('studio-settings.index') }}">Studio &gt; Settings</a>, then schedule here.</div>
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
    <div class="modal fade st-modal" id="schModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-calendar-plus me-2"></i><span id="schModalTitle">New post</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-4">
                        <div class="col-lg-5">
                            <label class="form-label text-dark fw-semibold">1. Company</label>
                            <select class="form-select mb-3" id="schBrand"></select>

                            <label class="form-label text-dark fw-semibold">2. Video or photo</label>
                            <div class="st-prev mb-2" id="schPrev"><span class="text-white-50 small p-4">Pick one below.</span></div>
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <small class="text-secondary">Exported videos and photos. A design not exported yet is further down.</small>
                                <input type="search" class="form-control form-control-sm" id="schMediaQ" placeholder="Search" style="max-width: 10rem">
                            </div>
                            <div class="st-pick" id="schPick"></div>
                        </div>
                        <div class="col-lg-7">
                            <label class="form-label text-dark fw-semibold">3. Where to post</label>
                            <div class="st-targets mb-3" id="schTargets"></div>

                            <div class="d-flex justify-content-between align-items-end">
                                <label class="form-label text-dark fw-semibold mb-1" for="schCaption">4. Caption</label>
                                <div class="d-flex gap-1 mb-1">
                                    <button type="button" class="btn btn-sm btn-light" id="schTags" title="Add the company's usual hashtags"><i class="bx bx-hash"></i> Hashtags</button>
                                    <button type="button" class="btn btn-sm btn-light" id="schCredits" hidden title="Music credits this video's tracks ask for"><i class="bx bx-copyright"></i> Music credit</button>
                                    @if ($textAi)<button type="button" class="btn btn-sm btn-light" id="schAiCap"><i class="bx bx-bot"></i> Write with AI</button>@endif
                                </div>
                            </div>
                            <textarea class="form-control" id="schCaption" rows="6" placeholder="What do you want to say? Each platform below can have its own caption too."></textarea>
                            <div class="st-count mt-1" id="schCount"></div>
                            <input type="text" class="form-control form-control-sm mt-2" id="schTitle" maxlength="150" placeholder="Internal name (only you see it, optional)">

                            <label class="form-label text-dark fw-semibold mt-3">5. When</label>
                            <div class="btn-group w-100" role="group">
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenLater" value="later" checked>
                                <label class="btn btn-outline-primary" for="schWhenLater"><i class="bx bx-time-five me-1"></i>Schedule</label>
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenNow" value="now">
                                <label class="btn btn-outline-primary" for="schWhenNow"><i class="bx bx-send me-1"></i>Post now</label>
                                <input type="radio" class="btn-check" name="schWhen" id="schWhenDraft" value="draft">
                                <label class="btn btn-outline-primary" for="schWhenDraft"><i class="bx bx-save me-1"></i>Draft</label>
                            </div>
                            <div class="mt-2" id="schAtRow">
                                <input type="datetime-local" class="form-control" id="schAt">
                                <div class="form-text">Philippine time.</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <span class="text-danger small me-auto" id="schErr"></span>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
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
        $('#schBrand').html(C.brands.map((b) => '<option value="' + b.id + '">' + esc(b.name) + ' (' + b.accounts.length + ' account' + (b.accounts.length === 1 ? '' : 's') + ')</option>').join('')).val(st.brandId);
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
    $('#schNew').on('click', () => openComposer(null));
    if (C.preMedia) openComposer(null, { media: C.preMedia, brand: C.preBrand });

    $('#schBrand').on('change', function () {
        st.brandId = Number(this.value);
        st.targets = {};
        renderTargets();
    });
    $('input[name="schWhen"]').on('change', function () { $('#schAtRow').toggle(this.value === 'later' && this.checked); });

    function renderPick() {
        const q = ($('#schMediaQ').val() || '').toLowerCase();
        const list = Array.from(media.values()).filter((m) => !q || m.name.toLowerCase().includes(q));
        // designs and videos saved in the Studio but never exported: only a file can be posted
        const drafts = (C.unexported || []).filter((d) => !q || d.name.toLowerCase().includes(q));
        let html = list.map((m) => '<button type="button" class="' + (m.id === st.mediaId ? 'is-on' : '') + '" data-m="' + m.id + '">'
            + '<div class="pic">' + (m.thumb ? '<img src="' + esc(m.thumb) + '" alt="">' : '<i class="bx ' + (m.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>') + '</div>'
            + '<span>' + (m.source === 'export' ? '<i class="bx bx-export"></i> ' : '') + esc(m.name) + '</span></button>').join('');
        if (!list.length) {
            html += '<div class="st-pick-sub text-dark">' + (drafts.length ? 'Nothing exported yet.' : 'No videos or photos yet. Make one with Design a post or Create &amp; edit, then Export it.') + '</div>';
        }
        if (drafts.length) {
            html += '<div class="st-pick-sub">Not exported yet: press one to export it and come back here with it picked</div>'
                + drafts.map((d) => '<a class="st-draft" href="' + esc(d.url) + '" data-draft="' + d.id + '" title="Open ' + esc(d.name) + ', export it, and come back">'
                + '<div class="pic">' + (d.thumb ? '<img src="' + esc(d.thumb) + '" alt="">' : '<i class="bx ' + (d.design ? 'bx-palette' : 'bx-movie') + '"></i>')
                + '<b class="go"><i class="bx bx-export"></i> Export &amp; schedule</b></div>'
                + '<span>' + (d.design ? '<i class="bx bx-palette"></i> ' : '<i class="bx bx-movie"></i> ') + esc(d.name) + '</span></a>').join('');
        }
        $('#schPick').html(html);
    }
    $('#schPick').on('click', '[data-draft]', function (e) {
        if (($('#schCaption').val() || '').trim() !== '' && !window.confirm('Leave this post to export it first? The caption typed here is not kept.')) {
            e.preventDefault();
        }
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
            $('#schPrev').html('<span class="text-white-50 small p-4">Pick one below.</span>');
            $('#schCredits').prop('hidden', true);
            return;
        }
        $('#schPrev').html(m.kind === 'video' ? '<video src="' + esc(m.url) + '" controls playsinline preload="metadata"></video>' : '<img src="' + esc(m.url) + '" alt="">');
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
        } else if (acc.platform === 'linkedin') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="150" placeholder="Video title (optional)" value="' + esc(o.title || '') + '">';
        } else if (acc.platform === 'x') {
            h += '<div class="form-text">X counts 280 characters. Posting costs a few cents a post on X\'s pay-per-use plan.</div>';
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
            return '<div class="st-target' + (t.on && can ? ' is-on' : '') + '" data-acc="' + acc.id + '">'
                + '<div class="hd"><input class="form-check-input mt-0" type="checkbox" data-on' + (t.on && can ? ' checked' : '') + (can ? '' : ' disabled') + '>'
                + '<span class="ic" style="background:' + esc(p.color || '#777') + '"><i class="bx ' + esc(p.icon || 'bx-globe') + '"></i></span>'
                + '<div class="flex-fill"><b class="text-dark">' + esc(p.label || acc.platform) + '</b> <span class="text-secondary small">' + esc(acc.name) + '</span>' + warn
                + (can ? '' : '<div class="small text-secondary">Does not take ' + (m.kind === 'image' ? 'photos' : 'videos') + ' from the Studio.</div>') + '</div></div>'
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
            $btn.prop('disabled', false).html('<i class="bx bx-check me-1"></i>Save');
        }
    });

    // ---------------- a post ----------------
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
                + '<span class="ic" style="width:2rem;height:2rem;border-radius:.5rem;display:grid;place-items:center;color:#fff;background:' + esc((P[t.platform] || {}).color || '#777') + '"><i class="bx ' + esc((P[t.platform] || {}).icon || 'bx-globe') + '"></i></span>'
                + '<div class="flex-fill" style="min-width:0"><b class="text-dark">' + esc((P[t.platform] || {}).label || t.platform) + '</b> <span class="text-secondary small">' + esc(t.account) + '</span>'
                + '<div class="small"><span class="text-dark">' + esc(t.statusLabel) + '</span>' + (t.publishedAt ? ' · ' + esc(t.publishedAt) : '') + (t.externalUrl ? ' · <a href="' + esc(t.externalUrl) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '') + '</div>'
                + (t.lastError ? '<div class="small text-danger">' + esc(t.lastError) + '</div>' : '') + '</div>'
                + (t.status === 'failed' ? '<button type="button" class="btn btn-sm btn-warning" data-retry="' + t.id + '"><i class="bx bx-revision"></i> Retry</button>' : '') + '</div>').join('');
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
                if (act === 'delete' && !window.confirm('Delete this post? Posts already published stay on the platforms.')) return;
                await doAction({ id: p.id, action: act });
            });
            $('#schShowBody').off('click').on('click', '[data-retry]', function () {
                doAction({ id: p.id, action: 'retry', targetId: Number($(this).data('retry')) });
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
