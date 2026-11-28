@extends('layouts.master')

@section('title') LinkedIn Posts @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
@endsection

@php
    $now = \App\Models\LinkedinSetting::now();
    $myName = $settings->myName() ?: 'You';
    $initials = collect(preg_split('/\s+/u', trim($myName)) ?: [])->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Posts @endslot
    @endcomponent

    <div id="li">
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
        @if (! $settings->officialConnected())
            <div class="alert alert-warning">
                <i class="bx bx-info-circle me-1"></i>Posting to LinkedIn isn't connected{{ $settings->liMemberId ? ' (the 60-day sign-in ran out)' : '' }}, so you can only save drafts for now.
                <a href="{{ route('linkedin-settings.index') }}" class="alert-link">Connect it in Settings</a>.
            </div>
        @endif

        <div class="row">
            {{-- Composer --}}
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body composer">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title text-dark mb-0" id="cTitle">New post</h5>
                            <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="cReset"><i class="bx bx-plus me-1"></i>New post</button>
                        </div>

                        <textarea class="form-control" id="cBody" maxlength="{{ $maxLength }}" placeholder="What do you want to share? Short paragraphs read best on LinkedIn."></textarea>
                        <div class="d-flex justify-content-between mt-1">
                            <span class="sub">Hashtags like #smallbusiness work. Links in the text are fine.</span>
                            <span class="sub" id="cCount"></span>
                        </div>

                        {{-- Pictures --}}
                        <div class="mt-3">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                <label class="btn btn-sm btn-outline-primary mb-0" for="cFiles"><i class="bx bx-image-add me-1"></i>Add pictures</label>
                                <input type="file" id="cFiles" class="d-none" accept="image/jpeg,image/png,image/gif" multiple>
                                <span class="sub">Up to {{ $maxImages }} pictures, JPG, PNG or GIF, 8 MB each.</span>
                            </div>
                            <div class="thumbs" id="cThumbs"></div>
                        </div>

                        {{-- AI --}}
                        <div class="mt-3">
                            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#cAi" aria-expanded="false" aria-controls="cAi">
                                <i class="bx bx-bot me-1"></i>Write with AI <i class="bx bx-chevron-down"></i>
                            </button>
                            <div class="collapse" id="cAi">
                                <div class="border rounded-3 p-3 mt-2">
                                    @if (! $settings->hasAi())
                                        <p class="text-secondary mb-2"><i class="bx bx-info-circle"></i> Set up the AI in <a href="{{ route('linkedin-settings.index') }}">Settings</a> to use this.</p>
                                    @endif
                                    <label class="form-label text-dark" for="aiTopic">What is the post about?</label>
                                    <textarea class="form-control" id="aiTopic" rows="3" maxlength="2000" placeholder="e.g. We just launched an online store for a Pampanga bakery. Share 3 things small shops should know before selling online."></textarea>
                                    <div class="row g-2 mt-1">
                                        <div class="col-6">
                                            <label class="form-label text-dark" for="aiTone">Tone</label>
                                            <select class="form-select" id="aiTone">
                                                <option value="friendly">Friendly</option>
                                                <option value="professional">Professional</option>
                                                <option value="inspiring">Inspiring</option>
                                                <option value="storytelling">Storytelling</option>
                                                <option value="educational">Educational</option>
                                                <option value="bold">Bold</option>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label class="form-label text-dark" for="aiLength">Length</label>
                                            <select class="form-select" id="aiLength">
                                                <option value="short">Short</option>
                                                <option value="medium" selected>Medium</option>
                                                <option value="long">Long</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2 mt-3">
                                        <button type="button" class="btn btn-sm btn-primary" id="aiWrite"><i class="bx bx-bot me-1"></i>Write</button>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="aiImprove"><i class="bx bx-revision me-1"></i>Improve my draft</button>
                                    </div>
                                    <p class="sub mt-2 mb-0">The AI can get facts wrong. Read it over before you post.</p>
                                </div>
                            </div>
                        </div>

                        {{-- When --}}
                        <div class="mt-3">
                            <span class="form-label text-dark d-block">When to publish (for Schedule)</span>
                            <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Exact or random time">
                                <input type="radio" class="btn-check" name="whenMode" id="whenExact" value="exact" autocomplete="off" checked>
                                <label class="btn btn-outline-primary" for="whenExact"><i class="bx bx-time me-1"></i>Exact time</label>
                                <input type="radio" class="btn-check" name="whenMode" id="whenRandom" value="random" autocomplete="off">
                                <label class="btn btn-outline-primary" for="whenRandom"><i class="bx bx-shuffle me-1"></i>Random time in a window</label>
                            </div>
                            <div class="row g-2" id="whenExactBox">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="cWhen">Publish on</label>
                                    <input type="datetime-local" class="form-control" id="cWhen" min="{{ $now->format('Y-m-d\TH:i') }}">
                                    <div class="form-text">Philippine time.</div>
                                </div>
                            </div>
                            <div class="row g-2 d-none" id="whenRandomBox">
                                <div class="col-md-4">
                                    <label class="form-label text-dark" for="rDate">Day</label>
                                    <input type="date" class="form-control" id="rDate" value="{{ $now->toDateString() }}" min="{{ $now->toDateString() }}">
                                </div>
                                <div class="col-6 col-md-4">
                                    <label class="form-label text-dark" for="rFrom">From</label>
                                    <input type="time" class="form-control" id="rFrom" value="09:00">
                                </div>
                                <div class="col-6 col-md-4">
                                    <label class="form-label text-dark" for="rTo">Until</label>
                                    <input type="time" class="form-control" id="rTo" value="17:00">
                                </div>
                                <div class="col-12"><div class="form-text">We pick a random minute in this window (Philippine time), and tell you which.</div></div>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 justify-content-md-end mt-3">
                            <button type="button" class="btn btn-outline-secondary" data-save="draft"><i class="bx bx-save me-1"></i>Save draft</button>
                            <button type="button" class="btn btn-primary" data-save="schedule"><i class="bx bx-calendar-check me-1"></i>Schedule</button>
                            <button type="button" class="btn btn-success" data-save="now"><i class="bx bx-rocket me-1"></i>Publish now</button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Preview --}}
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark">Preview</h5>
                        <div class="preview-card">
                            <div class="who">
                                <div class="pic">
                                    @if ($settings->mePictureUrl)
                                        <img src="{{ $settings->mePictureUrl }}" alt="" referrerpolicy="no-referrer">
                                    @else
                                        {{ $initials ?: 'in' }}
                                    @endif
                                </div>
                                <div>
                                    <div class="fw-semibold text-dark">{{ $myName }}</div>
                                    <div class="sub">{{ $settings->meHeadline ?: 'LinkedIn' }} · <i class="bx bx-world"></i></div>
                                </div>
                            </div>
                            <div class="body" id="pBody"><span class="text-secondary">Your post shows here as you type.</span></div>
                            <a href="#" class="sub d-none" id="pMore">…see more</a>
                            <div class="pics" id="pPics"></div>
                        </div>
                        <p class="sub mt-2 mb-0">LinkedIn cuts long posts after about three lines with "…see more", so make the opening count.</p>
                    </div>
                </div>
            </div>
        </div>

        {{-- The posts --}}
        <div class="card">
            <div class="card-body">
                <div class="bar">
                    <div class="chips" id="tabs">
                        <button type="button" class="chip is-on" data-tab="upcoming">Scheduled <span class="n" data-count="upcoming">0</span></button>
                        <button type="button" class="chip" data-tab="drafts">Drafts <span class="n" data-count="drafts">0</span></button>
                        <button type="button" class="chip" data-tab="published">Published <span class="n" data-count="published">0</span></button>
                        <button type="button" class="chip" data-tab="failed">Failed <span class="n" data-count="failed">0</span></button>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary push" id="reload"><i class="bx bx-refresh me-1"></i>Refresh</button>
                </div>
                <div id="list"><div class="skel"></div><div class="skel"></div></div>
            </div>
        </div>
    </div>

    {{-- Confirm --}}
    <div class="modal fade li-modal" id="confirmModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="confirmTitle">Are you sure?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0" id="confirmText"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmOk">Yes</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const URLS = {
        data: @json(route('linkedin-posts.data')),
        save: @json(route('linkedin-posts.save')),
        del: @json(route('linkedin-posts.delete')),
        autoReply: @json(route('linkedin-posts.autoreply')),
        ai: @json(route('linkedin-posts.ai'))
    };
    const MAX_LENGTH = {{ (int) $maxLength }};
    const MAX_IMAGES = {{ (int) $maxImages }};
    const $body = $('#cBody');

    let editing = null;   // the post being edited: {id, media: [{path, name, url}]}
    let kept = [];        // its pictures still kept: [{path, name, url}]
    let added = [];       // new files: [{file, url}]
    let tab = 'upcoming';
    let posts = {};

    /* Confirm in a modal; resolves when "Yes" is pressed. */
    const ask = (title, text, okText, okClass) => new Promise((resolve) => {
        $('#confirmTitle').text(title);
        $('#confirmText').text(text);
        $('#confirmOk').attr('class', 'btn ' + (okClass || 'btn-primary')).text(okText || 'Yes').off('click').on('click', () => { $('#confirmModal').modal('hide'); resolve(); });
        $('#confirmModal').modal('show');
    });

    // ------------------------------------------------------------------
    // Composer
    // ------------------------------------------------------------------

    countInto($body, $('#cCount'), MAX_LENGTH);

    function pictures() {
        return kept.map((m) => ({ url: m.url, name: m.name, kind: 'kept', key: m.path }))
            .concat(added.map((a, i) => ({ url: a.url, name: a.file.name, kind: 'added', key: i })));
    }

    function drawPictures() {
        const list = pictures();
        $('#cThumbs').html(list.map((p) =>
            '<div class="thumb" title="' + esc(p.name) + '"><img src="' + esc(p.url) + '" alt=""><button type="button" aria-label="Remove picture" data-remove="' + esc(p.kind) + '" data-key="' + esc(p.key) + '">&times;</button></div>'
        ).join(''));
        $('#pPics').html(list.map((p) => '<img src="' + esc(p.url) + '" alt="">').join(''));
    }

    function drawPreview() {
        const text = $body.val();
        const $p = $('#pBody');
        if (!text.trim()) {
            $p.removeClass('clamped').html('<span class="text-secondary">Your post shows here as you type.</span>');
            $('#pMore').addClass('d-none');
            return;
        }
        $p.text(text);
        const long = text.length > 210 || text.split('\n').length > 3;
        $p.toggleClass('clamped', long);
        $('#pMore').toggleClass('d-none', !long).text('…see more');
    }

    $body.on('input', drawPreview);
    $('#pMore').on('click', function (e) {
        e.preventDefault();
        const $p = $('#pBody');
        $p.toggleClass('clamped');
        $(this).text($p.hasClass('clamped') ? '…see more' : 'see less');
    });

    $('#cFiles').on('change', function () {
        const files = Array.from(this.files || []);
        let skipped = 0;
        files.forEach((file) => {
            if (!/^image\/(jpeg|png|gif)$/.test(file.type)) { skipped++; return; }
            if (file.size > 8 * 1024 * 1024) { toastr.warning(file.name + ' is over 8 MB.'); return; }
            if (pictures().length >= MAX_IMAGES) { skipped++; return; }
            added.push({ file: file, url: URL.createObjectURL(file) });
        });
        if (skipped) { toastr.warning('Some pictures were left out (JPG, PNG or GIF only, up to ' + MAX_IMAGES + ').'); }
        this.value = '';
        drawPictures();
    });

    $('#cThumbs').on('click', '[data-remove]', function () {
        const kind = $(this).data('remove'), key = $(this).data('key');
        if (kind === 'kept') {
            kept = kept.filter((m) => m.path !== String(key));
        } else {
            const gone = added.splice(Number(key), 1)[0];
            if (gone) { URL.revokeObjectURL(gone.url); }
        }
        drawPictures();
    });

    function resetComposer() {
        added.forEach((a) => URL.revokeObjectURL(a.url));
        editing = null; kept = []; added = [];
        $body.val('').trigger('input');
        $('#cWhen').val('');
        setWhenMode('exact');
        $('#cTitle').text('New post');
        $('#cReset').addClass('d-none');
        drawPictures();
    }
    $('#cReset').on('click', resetComposer);

    function edit(p) {
        resetComposer();
        editing = p;
        kept = (p.media || []).slice();
        $body.val(p.body || '').trigger('input');
        $('#cWhen').val(p.scheduledAt || '');
        $('#cTitle').text(p.status === 'scheduled' ? 'Edit scheduled post' : (p.status === 'failed' ? 'Fix and try again' : 'Edit draft'));
        $('#cReset').removeClass('d-none');
        drawPictures();
        $('html, body').animate({ scrollTop: $('#li').offset().top - 80 }, 250);
        $body.trigger('focus');
    }

    const randomMode = () => $('input[name=whenMode]:checked').val() === 'random';
    const setWhenMode = (mode) => {
        $('#whenExact').prop('checked', mode !== 'random');
        $('#whenRandom').prop('checked', mode === 'random');
        $('#whenExactBox').toggleClass('d-none', mode === 'random');
        $('#whenRandomBox').toggleClass('d-none', mode !== 'random');
    };
    $('input[name=whenMode]').on('change', function () { setWhenMode(this.value); });

    function save(action, $btn) {
        if (!$body.val().trim()) { toastr.error('Write the post first.'); return; }
        const random = action === 'schedule' && randomMode();
        if (action === 'schedule' && !random && !$('#cWhen').val()) { toastr.error('Pick the date and time to publish.'); $('#cWhen').trigger('focus'); return; }
        if (random && (!$('#rDate').val() || !$('#rFrom').val() || !$('#rTo').val())) { toastr.error('Pick the day and the window for the random time.'); return; }
        if (random && $('#rTo').val() <= $('#rFrom').val()) { toastr.error('The window must end after it starts.'); $('#rTo').trigger('focus'); return; }
        const fd = new FormData();
        if (editing) { fd.append('id', editing.id); }
        fd.append('body', $body.val());
        fd.append('action', action);
        if (random) {
            fd.append('randomTime', '1');
            fd.append('randomDate', $('#rDate').val());
            fd.append('windowFrom', $('#rFrom').val());
            fd.append('windowTo', $('#rTo').val());
        } else if (action === 'schedule') {
            fd.append('scheduledAt', $('#cWhen').val());
        }
        kept.forEach((m) => fd.append('keep[]', m.path));
        added.forEach((a) => fd.append('images[]', a.file, a.file.name));

        busy($btn, true, action === 'now' ? 'Publishing' : 'Saving');
        $.ajax({ url: URLS.save, type: 'POST', data: fd, processData: false, contentType: false })
            .done((r) => {
                // A random time is named in the message, so give it time to be read.
                toastr.success(r.message || 'Saved.', '', random ? { timeOut: 9000 } : {});
                resetComposer();
                showTab(action === 'schedule' ? 'upcoming' : (action === 'now' ? 'published' : 'drafts'));
            })
            .fail((xhr) => {
                fail(xhr, 'The post could not be saved.');
                // A post that failed on "Publish now" was still saved; keep editing that one.
                const d = xhr.responseJSON && xhr.responseJSON.data;
                if (d && d.id) { editing = d; kept = (d.media || []).slice(); added.forEach((a) => URL.revokeObjectURL(a.url)); added = []; drawPictures(); load(); }
            })
            .always(() => busy($btn, false));
    }

    $('[data-save]').on('click', function () {
        const $btn = $(this), action = $btn.data('save');
        if (action === 'now') {
            ask('Publish now?', 'This goes out on your LinkedIn profile right away, for everyone to see.', 'Publish now', 'btn-success').then(() => save('now', $btn));
        } else {
            save(action, $btn);
        }
    });

    function writeWithAi(improve, $btn) {
        const topic = $('#aiTopic').val().trim();
        if (!topic) { toastr.error('Tell the AI what the post is about.'); $('#aiTopic').trigger('focus'); return; }
        const go = () => {
            busy($btn, true, 'Writing');
            post(URLS.ai, { topic: topic, tone: $('#aiTone').val(), length: $('#aiLength').val(), draft: improve ? $body.val() : '' })
                .done((r) => { $body.val(r.data.text).trigger('input'); toastr.success(r.message || 'Written.'); })
                .fail((xhr) => fail(xhr, 'The AI could not write the post.'))
                .always(() => busy($btn, false));
        };
        if (!improve && $body.val().trim()) {
            ask('Replace your text?', 'The AI writes a new post in place of what is in the box now.', 'Replace').then(go);
        } else {
            go();
        }
    }
    $('#aiWrite').on('click', function () { writeWithAi(false, $(this)); });
    $('#aiImprove').on('click', function () {
        if (!$body.val().trim()) { toastr.error('Write a draft first, then the AI improves it.'); return; }
        writeWithAi(true, $(this));
    });

    // ------------------------------------------------------------------
    // The list
    // ------------------------------------------------------------------

    function card(p) {
        const when = p.status === 'published' ? (p.publishedLabel ? 'Published ' + p.publishedLabel : 'Published')
            : (p.scheduledLabel ? (p.status === 'draft' ? 'Was set for ' : 'Goes out ') + p.scheduledLabel : (p.status === 'draft' ? 'Not scheduled' : ''));
        const pics = (p.media || []).length;
        let html = '<div class="item" data-id="' + esc(p.id) + '">'
            + '<div class="d-flex flex-wrap justify-content-between gap-2 mb-2">'
            + '<div class="d-flex flex-wrap align-items-center gap-2">' + badge(p.statusBadge, p.statusLabel)
            + (p.source === 'linkedin' ? badge('bg-light text-dark', 'Posted on LinkedIn') : '')
            + '<span class="meta">' + esc(when) + (pics ? ' · ' + pics + (pics === 1 ? ' picture' : ' pictures') : '') + '</span></div>'
            + '<div class="actions">'
            + (p.url ? '<a class="btn btn-sm btn-outline-primary" href="' + esc(p.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open on LinkedIn</a>' : '')
            + (p.editable ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-edit="' + esc(p.id) + '"><i class="bx bx-edit me-1"></i>Edit</button>' : '')
            + '<button type="button" class="btn btn-sm btn-outline-danger" data-delete="' + esc(p.id) + '"><i class="bx bx-trash"></i></button>'
            + '</div></div>'
            + '<div class="text">' + esc(p.body && p.body.length > 400 ? p.body.slice(0, 400) + '…' : p.body) + '</div>';
        if (p.status === 'failed' && p.lastError) {
            html += '<div class="text-danger small mt-2"><i class="bx bx-error-circle"></i> ' + esc(p.lastError) + '</div>';
        } else if (p.lastError && p.status === 'scheduled') {
            html += '<div class="text-secondary small mt-2"><i class="bx bx-time-five"></i> Trying again: ' + esc(p.lastError) + '</div>';
        }
        if (p.status === 'published') {
            html += '<div class="d-flex flex-wrap align-items-center gap-3 mt-2">'
                + '<span class="meta"><i class="bx bx-like"></i> ' + num(p.reactions) + ' reactions</span>'
                + '<span class="meta"><i class="bx bx-comment"></i> ' + num(p.comments) + ' comments</span>'
                + '<span class="meta"><i class="bx bx-repost"></i> ' + num(p.reposts) + ' reposts</span>'
                + (p.impressions !== null && p.impressions !== undefined ? '<span class="meta"><i class="bx bx-show"></i> ' + num(p.impressions) + ' views</span>' : '')
                + '<div class="form-check form-switch mb-0 ms-md-auto">'
                + '<input class="form-check-input" type="checkbox" id="ar' + esc(p.id) + '" data-autoreply="' + esc(p.id) + '"' + (p.autoReply ? ' checked' : '') + '>'
                + '<label class="form-check-label text-dark small" for="ar' + esc(p.id) + '">Answer comments</label></div>'
                + '</div>';
        }
        return html + '</div>';
    }

    const EMPTY = {
        upcoming: ['bx-calendar', 'Nothing scheduled.', 'Write a post above and press Schedule.'],
        drafts: ['bx-edit', 'No drafts.', 'Press Save draft to keep a post for later.'],
        published: ['bx-news', 'Nothing published yet.', 'Published posts and your other recent LinkedIn posts show here with their reactions and comments.'],
        failed: ['bx-check-circle', 'No failed posts.', 'Posts LinkedIn refused show here with the reason.']
    };

    function load() {
        return $.get(URLS.data, { tab: tab }).done((r) => {
            posts = {};
            r.data.posts.forEach((p) => { posts[p.id] = p; });
            Object.entries(r.data.counts).forEach(([k, n]) => {
                $('[data-count="' + k + '"]').text(num(n)).closest('.chip').toggleClass('is-hot', k === 'failed' && n > 0);
            });
            $('#list').html(r.data.posts.length ? r.data.posts.map(card).join('') : emptyBox(...EMPTY[tab]));
        }).fail((xhr) => fail(xhr, 'The posts could not be loaded.'));
    }

    function showTab(name) {
        tab = name;
        $('#tabs .chip').removeClass('is-on').filter('[data-tab="' + name + '"]').addClass('is-on');
        $('#list').html('<div class="skel"></div><div class="skel"></div>');
        load();
    }

    $('#tabs').on('click', '.chip', function () { showTab($(this).data('tab')); });
    $('#reload').on('click', function () { const $b = $(this); busy($b, true, ''); load().always(() => busy($b, false)); });

    $('#list').on('click', '[data-edit]', function () {
        const p = posts[$(this).data('edit')];
        if (p) { edit(p); }
    });

    $('#list').on('click', '[data-delete]', function () {
        const p = posts[$(this).data('delete')];
        if (!p) { return; }
        const published = p.status === 'published';
        ask(published ? 'Remove from this list?' : 'Delete this post?',
            published ? 'It stays on LinkedIn; it is only removed here (and its comments are no longer answered).' : 'The post and its pictures are deleted. This cannot be undone.',
            published ? 'Remove' : 'Delete', 'btn-danger').then(() => {
            post(URLS.del, { id: p.id })
                .done((r) => { toastr.success(r.message || 'Deleted.'); if (editing && editing.id === p.id) { resetComposer(); } load(); })
                .fail((xhr) => fail(xhr, 'Could not delete.'));
        });
    });

    $('#list').on('change', '[data-autoreply]', function () {
        const $sw = $(this), on = $sw.is(':checked');
        post(URLS.autoReply, { id: $sw.data('autoreply'), on: on ? 1 : 0 })
            .done((r) => toastr.success(r.message || 'Saved.'))
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not save.'); });
    });

    drawPreview();
    drawPictures();
    load();
});
</script>
@endsection
