@extends('layouts.master')

@section('title') Listings · Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Listings @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
                        <div class="fbm-chips" id="fbmShow" role="group" aria-label="Show">
                            <button type="button" class="fbm-chip is-on" data-show="selling">Selling</button>
                            <button type="button" class="fbm-chip" data-show="draft">Drafts</button>
                            <button type="button" class="fbm-chip" data-show="listed">Listed</button>
                            <button type="button" class="fbm-chip" data-show="needs_you">Needs you</button>
                            <button type="button" class="fbm-chip" data-show="sold">Sold</button>
                            <button type="button" class="fbm-chip" data-show="imported" title="Listings that were on Facebook before the manager">From Facebook</button>
                            <button type="button" class="fbm-chip" data-show="">All</button>
                        </div>
                        <div class="d-flex gap-2">
                            <input type="search" class="form-control form-control-sm" id="fbmSearch" placeholder="Search the titles" aria-label="Search the titles" style="max-width: 220px;">
                            <button type="button" class="btn btn-primary btn-sm text-nowrap" id="fbmNew"><i class="bx bx-plus me-1"></i>New listing</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="row g-3" id="fbmGrid"></div>
        @endif
    </div>

    @if ($installed)
    {{-- New / edit a listing --}}
    <div class="modal fade fbm-modal" id="itemModal" tabindex="-1" aria-labelledby="itemTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" id="itemForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="itemTitle"><i class="bx bx-purchase-tag-alt text-primary me-2"></i>New listing</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="itemId">
                    <div class="mb-3">
                        <label class="form-label text-dark fw-semibold">Photos <span class="text-danger">*</span></label>
                        <div class="fbm-photos" id="itemPhotos"></div>
                        <small class="text-body-secondary d-block mt-1">Up to {{ $maxPhotos }} (JPG, PNG or WEBP, 10 MB each). The first one is the cover on Marketplace.</small>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="itemName" class="form-label text-dark fw-semibold">Title <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="itemName" maxlength="100" placeholder="e.g. Rice thresher, 7 HP, gas engine">
                        </div>
                        <div class="col-md-4">
                            <label for="itemPrice" class="form-label text-dark fw-semibold">Price (₱) <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="itemPrice" min="0" step="1" placeholder="0 = free">
                        </div>
                        <div class="col-md-6">
                            <label for="itemCategory" class="form-label text-dark fw-semibold">Category <span class="text-danger">*</span></label>
                            <select class="form-select" id="itemCategory">
                                <option value="">- Pick one -</option>
                                @foreach ($categories as $cat)<option value="{{ $cat }}">{{ $cat }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="itemCondition" class="form-label text-dark fw-semibold">Condition <span class="text-danger">*</span></label>
                            <select class="form-select" id="itemCondition">
                                <option value="">- Pick one -</option>
                                @foreach ($conditions as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <div class="d-flex align-items-end justify-content-between">
                                <label for="itemDescription" class="form-label text-dark fw-semibold">Description</label>
                                <button type="button" class="btn btn-sm btn-soft-primary mb-1" id="itemWrite" @disabled(! $ai) title="{{ $ai ? 'The AI writes the title and description from what you typed' : 'No AI key is set (Studio > Settings)' }}"><i class="bx bx-bot me-1"></i>Write it with AI</button>
                            </div>
                            <textarea class="form-control" id="itemDescription" rows="6" maxlength="5000" placeholder="What it is, its condition, what comes with it, meet-up or delivery."></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="itemLocation" class="form-label text-dark fw-semibold">Where</label>
                            <input type="text" class="form-control" id="itemLocation" maxlength="120" placeholder="{{ $location ?: 'e.g. Cabanatuan City, Nueva Ecija' }}">
                            <small class="text-body-secondary">Empty: the place in Settings{{ $location ? ' (' . $location . ')' : '' }}. Facebook picks from its own list of places.</small>
                        </div>
                        <div class="col-md-6">
                            <label for="itemFlow" class="form-label text-dark fw-semibold">Reply flow for its chats</label>
                            <select class="form-select" id="itemFlow">
                                <option value="">The default flow</option>
                                @foreach ($flows as $f)<option value="{{ $f->id }}">{{ $f->name }}{{ $f->isOn ? '' : ' (off)' }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="itemNotes" class="form-label text-dark fw-semibold">Notes for the AI (not shown on Facebook)</label>
                            <textarea class="form-control" id="itemNotes" rows="3" maxlength="3000" placeholder="e.g. Lowest price 14,500. Meet-up at SM Cabanatuan weekends only. Cash or GCash. 2 left."></textarea>
                            <small class="text-body-secondary">What the reply flows' AI may tell buyers beyond the description: the lowest price, meet-ups, payment, stock. It never says more than this.</small>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-light" id="itemSave"><i class="bx bx-save me-1"></i>Save</button>
                    <button type="button" class="btn btn-primary" id="itemSaveList"><i class="bx bx-store-alt me-1"></i>Save and list it</button>
                </div>
            </form>
        </div>
    </div>
    @endif
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if ($installed)
<script>
$(document).ready(function () {
@include('facebook.marketplace._helpers')
    const MAX = {{ (int) $maxPhotos }};
    const STATUS_BADGE = { draft: 'bg-secondary', queued: 'bg-info text-white', posting: 'bg-info text-white', listed: 'bg-success', needs_you: 'bg-warning text-dark', failed: 'bg-danger', sold: 'bg-dark', removed: 'bg-light text-dark' };
    // (?q=: a chat's listing, from the Inbox: found among all of them)
    const startQ = new URLSearchParams(location.search).get('q') || '';
    let show = startQ ? '' : 'selling';
    let items = {};
    let editing = null;   // the listing being edited (null: new)
    let added = [];       // new File objects
    let removed = new Set();

    function card(l) {
        // a compact card (2026-12-23, the user: "cards are too big it looks bad and blurry"): a small square photo
        // (sharp even from Facebook's small cover), the facts beside it, the next thing to do, the rest under "More"
        const cover = l.cover || null;
        const btn = (act, icon, label, cls) => '<button type="button" class="btn btn-sm ' + (cls || 'btn-light') + '" data-act="' + act + '" data-id="' + l.id + '"><i class="bx ' + icon + ' me-1" aria-hidden="true"></i>' + esc(label) + '</button>';
        const item = (act, icon, label, cls) => '<li><button type="button" class="dropdown-item' + (cls ? ' ' + cls : '') + '" data-act="' + act + '" data-id="' + l.id + '"><i class="bx ' + icon + ' me-2" aria-hidden="true"></i>' + esc(label) + '</button></li>';
        const main = [btn('edit', 'bx-edit', 'Edit')];
        const menu = [];
        if (l.status === 'draft') { main.push(btn('queue', 'bx-store-alt', 'List it', 'btn-primary')); }
        if (l.status === 'queued') { main.push(btn('draft', 'bx-pause', 'Hold back')); }
        if (['failed', 'needs_you', 'removed'].includes(l.status)) { main.push(btn('again', 'bx-revision', 'List it again', 'btn-primary')); }
        if (['needs_you', 'failed', 'queued', 'draft'].includes(l.status)) { menu.push(item('listed', 'bx-check', 'It is listed')); }
        if (l.status === 'listed') { main.push(btn('sold', 'bx-badge-check', 'Sold', 'btn-success')); menu.push(item('removed', 'bx-hide', 'Taken down')); }
        if (l.status === 'sold') { main.push(btn('unsold', 'bx-undo', 'Back on sale')); }
        if (l.listingUrl) { menu.push('<li><a class="dropdown-item" href="' + esc(l.listingUrl) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-2" aria-hidden="true"></i>Open on Facebook</a></li>'); }
        if (menu.length) { menu.push('<li><hr class="dropdown-divider"></li>'); }
        menu.push(item('delete', 'bx-trash', 'Delete', 'text-danger'));
        const meta = [l.conditionText, l.category, l.location].filter(Boolean).map(esc).join(' · ');
        const chats = '<i class="bx bx-chat" aria-hidden="true"></i> ' + num(l.chats) + ' chat' + (l.chats === 1 ? '' : 's') + (l.flow ? ' · flow: ' + esc(l.flow) : '')
            + (l.listedAt ? ' · listed ' + esc(l.listedAt) : l.queuedAt && l.status === 'queued' ? ' · waiting since ' + esc(l.queuedAt) : '');
        return '<div class="col-md-6 col-xxl-4"><div class="fbm-item">'
            + '<div class="top">'
            + '<div class="pic' + (cover ? '' : ' is-empty') + '">' + (cover ? '<img src="' + esc(cover) + '" alt="" loading="lazy" decoding="async">' : '<i class="bx bx-image-alt" aria-hidden="true"></i>')
            + (l.photos.length > 1 ? '<span class="count" title="' + l.photos.length + ' photos"><i class="bx bx-images" aria-hidden="true"></i> ' + l.photos.length + '</span>'
                : l.photosComing ? '<span class="count" title="Its photos are coming from Facebook"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i></span>' : '') + '</div>'
            + '<div class="body">'
            + '<div class="line1"><span class="price">' + esc(l.priceText) + '</span><span class="badge ' + (STATUS_BADGE[l.status] || 'bg-secondary') + '">' + esc(l.statusText) + '</span>'
            + (l.imported ? '<span class="badge bg-light text-dark" title="It was on Facebook before the manager">From Facebook</span>' : '') + '</div>'
            + '<div class="title" title="' + esc(l.title) + '">' + esc(l.title) + '</div>'
            + (meta ? '<div class="meta one" title="' + meta + '">' + meta + '</div>' : '')
            + '<div class="meta one">' + chats + '</div>'
            + (l.fbStatus ? '<div class="meta one"><i class="bx bxl-facebook-circle" aria-hidden="true"></i> On Facebook: ' + esc(l.fbStatus) + (l.fbSeen ? ' (read ' + esc(l.fbSeen) + ')' : '') + '</div>' : '')
            + '</div></div>'
            + (l.reading ? '<div class="meta note text-primary"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i> Its words and photos are read from Facebook at one of the next steps</div>' : '')
            + (l.lastError && ['needs_you', 'failed', 'queued', 'removed'].includes(l.status) ? '<div class="err">' + esc(l.lastError) + '</div>' : '')
            + '<div class="acts">' + main.join('')
            + '<div class="dropdown ms-auto"><button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for ' + esc(l.title) + '" title="More">'
            + '<i class="bx bx-dots-horizontal-rounded" aria-hidden="true"></i></button><ul class="dropdown-menu dropdown-menu-end">' + menu.join('') + '</ul></div></div>'
            + '</div></div>';
    }

    function load() {
        $('#fbmGrid').addClass('fbm-loading');
        $.get(U.listingsData, { show: show, q: $('#fbmSearch').val() }).done(function (res) {
            items = {};
            res.data.listings.forEach((l) => { items[l.id] = l; });
            $('#fbmGrid').html(res.data.listings.length ? res.data.listings.map(card).join('')
                : '<div class="col-12"><div class="card"><div class="card-body">' + emptyBox('bx-purchase-tag-alt', 'No listings here yet.', 'Press "New listing", add photos, a price and the words, then "Save and list it".') + '</div></div></div>');
        }).fail((xhr) => fail(xhr, 'Could not load the listings.')).always(() => $('#fbmGrid').removeClass('fbm-loading'));
    }

    // ---- the form ----

    function drawPhotos() {
        const html = [];
        let shown = 0;
        (editing ? editing.photos : []).forEach(function (p) {
            const gone = removed.has(p.i);
            if (!gone) { shown++; }
            html.push('<div class="fbm-photo' + (gone ? ' is-gone' : '') + '" style="background-image:url(\'' + esc(p.url) + '\')">'
                + '<button type="button" data-keep="' + p.i + '" aria-label="' + (gone ? 'Keep this photo' : 'Remove this photo') + '"><i class="bx ' + (gone ? 'bx-undo' : 'bx-x') + '"></i></button></div>');
        });
        added.forEach(function (f, k) {
            shown++;
            html.push('<div class="fbm-photo" style="background-image:url(\'' + esc(URL.createObjectURL(f)) + '\')"><span class="tag">new</span>'
                + '<button type="button" data-drop="' + k + '" aria-label="Remove this photo"><i class="bx bx-x"></i></button></div>');
        });
        if (shown < MAX) {
            html.push('<label class="fbm-drop"><input type="file" class="d-none" id="itemFiles" accept="image/jpeg,image/png,image/webp" multiple><span><i class="bx bx-image-add fs-3 d-block"></i>Add photos</span></label>');
        }
        $('#itemPhotos').html(html.join(''));
    }

    function openForm(l) {
        editing = l || null;
        added = [];
        removed = new Set();
        $('#itemTitle').html('<i class="bx bx-purchase-tag-alt text-primary me-2"></i>' + (l ? 'Edit listing' : 'New listing'));
        $('#itemId').val(l ? l.id : '');
        $('#itemName').val(l ? l.title : '');
        $('#itemPrice').val(l ? Math.round(l.price) : '');
        $('#itemCategory').val(l ? (l.category || '') : '');
        $('#itemCondition').val(l ? (l.condition || '') : '');
        $('#itemDescription').val(l ? l.description : '');
        $('#itemLocation').val(l ? l.location : '');
        $('#itemFlow').val(l && l.flowId ? String(l.flowId) : '');
        $('#itemNotes').val(l ? l.aiNotes : '');
        $('#itemSaveList').toggleClass('d-none', !!(l && ['listed', 'sold', 'posting'].includes(l.status)));
        drawPhotos();
        $('#itemModal').modal('show');
    }

    $('#itemPhotos').on('change', '#itemFiles', function () {
        const room = MAX - added.length - (editing ? editing.photos.length - removed.size : 0);
        const files = Array.from(this.files || []).filter((f) => /^image\/(jpeg|png|webp)$/.test(f.type));
        if (files.length > room) { toastr.warning('A listing has at most ' + MAX + ' photos: the first ' + room + ' were added.'); }
        added = added.concat(files.slice(0, Math.max(0, room)));
        drawPhotos();
    }).on('click', '[data-keep]', function () {
        const i = parseInt($(this).data('keep'), 10);
        removed.has(i) ? removed.delete(i) : removed.add(i);
        drawPhotos();
    }).on('click', '[data-drop]', function () {
        added.splice(parseInt($(this).data('drop'), 10), 1);
        drawPhotos();
    });

    function save(queue, $btn) {
        const fd = new FormData();
        const id = $('#itemId').val();
        if (id) { fd.append('id', id); }
        fd.append('title', $('#itemName').val().trim());
        fd.append('price', $('#itemPrice').val() === '' ? '' : $('#itemPrice').val());
        fd.append('category', $('#itemCategory').val());
        fd.append('condition', $('#itemCondition').val());
        fd.append('description', $('#itemDescription').val());
        fd.append('location', $('#itemLocation').val().trim());
        fd.append('flowId', $('#itemFlow').val());
        fd.append('aiNotes', $('#itemNotes').val());
        fd.append('queue', queue ? 1 : 0);
        added.forEach((f) => fd.append('photos[]', f, f.name));
        removed.forEach((i) => fd.append('removePhotos[]', i));
        busy($btn, true, 'Saving');
        $.ajax({ url: U.listingSave, type: 'POST', data: fd, processData: false, contentType: false }).done(function (res) {
            $('#itemModal').modal('hide');
            /^Saved, not sent/.test(res.message) ? toastr.warning(res.message, '', { timeOut: 9000 }) : toastr.success(res.message, '', { timeOut: 7000 });
            load();
        }).fail((xhr) => fail(xhr, 'Could not save the listing.')).always(() => busy($btn, false));
    }

    $('#itemForm').on('submit', function (e) { e.preventDefault(); save(false, $('#itemSave')); });
    $('#itemSaveList').on('click', function () { save(true, $(this)); });

    $('#itemWrite').on('click', function () {
        const $b = $(this);
        busy($b, true, 'Writing');
        post(U.listingWrite, { title: $('#itemName').val(), price: $('#itemPrice').val(), condition: $('#itemCondition').val(), category: $('#itemCategory').val(),
            location: $('#itemLocation').val(), description: $('#itemDescription').val(), aiNotes: $('#itemNotes').val() }).done(function (res) {
            if (res.data.title) { $('#itemName').val(res.data.title); }
            if (res.data.description) { $('#itemDescription').val(res.data.description); }
            toastr.success(res.message);
        }).fail((xhr) => fail(xhr, 'The AI could not write it.')).always(() => busy($b, false));
    });

    $('#fbmNew').on('click', () => openForm(null));

    // ---- the cards' buttons ----

    function act(id, action, extra) {
        return post(U.listingAction, Object.assign({ id: id, action: action }, extra || {})).done(function (res) {
            toastr.success(res.message, '', { timeOut: 7000 });
            load();
        }).fail((xhr) => fail(xhr, 'Could not do that.'));
    }

    $('#fbmGrid').on('click', '[data-act]', function () {
        const id = $(this).data('id');
        const a = $(this).data('act');
        const l = items[id];
        if (a === 'edit') { openForm(l); return; }
        if (a === 'listed') {
            fbmConfirm({ title: 'It is on Marketplace', text: 'Mark "' + l.title + '" as listed. Paste its Marketplace address if you have it (optional).', okText: 'It is listed',
                input: { label: 'Marketplace address (optional)', placeholder: 'https://www.facebook.com/marketplace/item/...', value: l.listingUrl || '' } })
                .then((url) => { if (url !== null) { act(id, 'listed', { url: url.trim() }); } });
            return;
        }
        if (a === 'delete') {
            fbmConfirm({ title: 'Delete this listing?', text: '"' + l.title + '" and its photos are deleted here. A listing on Facebook stays there until you delete it on Facebook.', okText: 'Delete', danger: true })
                .then((ok) => { if (ok) { act(id, 'delete'); } });
            return;
        }
        act(id, a);
    });

    $('#fbmShow').on('click', '[data-show]', function () {
        show = String($(this).data('show'));
        $('#fbmShow .fbm-chip').removeClass('is-on');
        $(this).addClass('is-on');
        load();
    });
    let searchTimer = null;
    $('#fbmSearch').on('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(load, 350); });

    if (startQ) {
        $('#fbmSearch').val(startQ);
        $('#fbmShow .fbm-chip').removeClass('is-on').filter('[data-show=""]').addClass('is-on');
    }
    load();
    setInterval(function () { if (!document.hidden && !$('#itemModal').hasClass('show')) { load(); } }, 60000);
});
</script>
@endif
@endsection
