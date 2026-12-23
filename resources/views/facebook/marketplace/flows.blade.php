@extends('layouts.master')

@section('title') Reply flows · Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Reply flows @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            @unless ($ai)
                <div class="alert alert-info d-flex align-items-start gap-2" role="alert"><i class="bx bx-bot fs-4"></i><div class="text-dark"><strong>No AI key is set.</strong> AI replies and AI decisions need one (Studio &gt; Settings). Flows with written messages only work without it.</div></div>
            @endunless
            {{-- (2026-12-24, the user: "reply flows are per product not as a whole so user needs to create one for each listing if needed but user can also duplicate from already existing") --}}
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <h5 class="card-title text-dark mb-0">Each listing's reply flow</h5>
                        <input type="search" class="form-control form-control-sm" id="fbmSearch" placeholder="Search the listings" aria-label="Search the listings" style="max-width: 240px;">
                    </div>
                    <p class="text-secondary small mb-2">
                        Each listing has its own flow: a buyer who writes about it goes into it, and a listing without one is not answered by itself.
                        Make one blank, from a ready-made flow, or as a copy of another listing's, then "Copy to listings" to give the same flow to others.
                        A chat is in one flow at a time; a buyer who writes after the flow ended starts it again.
                    </p>
                    <div id="fbmListings"></div>
                </div>
            </div>
            <div class="card d-none" id="fbmLooseCard">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-1">Flows on no listing</h5>
                    <p class="text-secondary small mb-2">Made before each listing had its own flow, or their listing was set as not needed or deleted. They answer nobody until you give each a listing ("Use it for").</p>
                    <div id="fbmLoose"></div>
                </div>
            </div>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-1">Start from a ready-made flow</h5>
                    <p class="text-secondary small mb-3">Pick one, then the listing it answers. Every step can be changed afterwards. A new flow is off until you switch it on.</p>
                    <div class="row g-3">
                        @foreach ($templates as $t)
                            <div class="col-md-6 col-xl-4">
                                <button type="button" class="fbm-tpl" data-template="{{ $t['key'] }}">
                                    <span class="d-block text-dark fw-semibold mb-1"><i class="bx bx-git-repo-forked text-primary me-1"></i>{{ $t['name'] }}</span>
                                    <small class="text-secondary">{{ $t['about'] }}</small>
                                </button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </div>

    @if ($installed)
    {{-- Make a listing's flow: blank, ready-made, or a copy of another listing's --}}
    <div class="modal fade fbm-modal" id="makeModal" tabindex="-1" aria-labelledby="makeTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="makeForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="makeTitle"><i class="bx bx-git-repo-forked text-primary me-2"></i>Make a reply flow</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label for="makeListing" class="form-label text-dark fw-semibold">For the listing</label>
                    <select class="form-select mb-3" id="makeListing"></select>
                    <fieldset>
                        <legend class="form-label text-dark fw-semibold fs-6 mb-1">Start from</legend>
                        <div class="form-check"><input class="form-check-input" type="radio" name="makeFrom" id="makeFromBlank" value="blank"><label class="form-check-label text-dark" for="makeFromBlank">Blank (only its Start step)</label></div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="makeFrom" id="makeFromTpl" value="template" checked><label class="form-check-label text-dark" for="makeFromTpl">A ready-made flow</label></div>
                        <select class="form-select form-select-sm mt-1 mb-2 ms-4" id="makeTemplate" style="width: calc(100% - 1.5rem);" aria-label="Ready-made flow">
                            @foreach ($templates as $t)<option value="{{ $t['key'] }}">{{ $t['name'] }}</option>@endforeach
                        </select>
                        <div class="form-check"><input class="form-check-input" type="radio" name="makeFrom" id="makeFromCopy" value="copy"><label class="form-check-label text-dark" for="makeFromCopy">A copy of another listing's flow</label></div>
                        <select class="form-select form-select-sm mt-1 ms-4" id="makeCopy" style="width: calc(100% - 1.5rem);" aria-label="The flow to copy"></select>
                    </fieldset>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="makeGo"><i class="bx bx-plus me-1"></i>Make it</button>
                </div>
            </form>
        </div>
    </div>

    {{-- One flow copied to other listings --}}
    <div class="modal fade fbm-modal" id="copyModal" tabindex="-1" aria-labelledby="copyTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" id="copyForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="copyTitle"><i class="bx bx-copy text-primary me-2"></i>Copy to listings</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark small mb-2" id="copyWhat"></p>
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="form-label text-dark fw-semibold mb-0">The listings</span>
                        <button type="button" class="btn btn-link btn-sm p-0" id="copyAll">Tick those without a flow</button>
                    </div>
                    <div class="fbm-pick" id="copyList"></div>
                    <div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="copyReplace"><label class="form-check-label text-dark small" for="copyReplace">Replace their flow when they have one (its chats leave the old one)</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="copyOn"><label class="form-check-label text-dark small" for="copyOn">Switch the copies on</label></div>
                    <small class="text-body-secondary d-block mt-1">Each listing gets its own copy: change one and the others stay as they are. The AI answers each from its own listing.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="copyGo"><i class="bx bx-copy me-1"></i>Copy</button>
                </div>
            </form>
        </div>
    </div>

    {{-- A flow on no listing given one --}}
    <div class="modal fade fbm-modal" id="attachModal" tabindex="-1" aria-labelledby="attachTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="attachForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="attachTitle"><i class="bx bx-link text-primary me-2"></i>Use it for a listing</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark small mb-2" id="attachWhat"></p>
                    <label for="attachListing" class="form-label text-dark fw-semibold">The listing it answers</label>
                    <select class="form-select" id="attachListing"></select>
                    <small class="text-body-secondary d-block mt-1">Only listings without a flow. For one that has its own, use "Copy to listings" with "Replace their flow".</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="attachGo"><i class="bx bx-link me-1"></i>Use it</button>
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
    const STATUS_BADGE = { draft: 'bg-secondary', queued: 'bg-info text-white', posting: 'bg-info text-white', listed: 'bg-success', needs_you: 'bg-warning text-dark', failed: 'bg-danger', sold: 'bg-dark' };
    const params = new URLSearchParams(location.search);
    let wanted = parseInt(params.get('listing') || '0', 10) || null;   // (?listing=: "Make one" from Listings or the Inbox)
    let data = { listings: [], loose: [] };
    let copying = null;
    let attaching = null;

    function flowPart(l) {
        const f = l.flow;
        if (!f) {
            return '<div class="m"><span class="text-secondary"><i class="bx bx-git-repo-forked" aria-hidden="true"></i> No reply flow: its buyers are not answered by themselves.</span></div>';
        }
        const warn = f.problem ? '<div class="small text-danger"><i class="bx bx-error-circle" aria-hidden="true"></i> ' + esc(f.problem) + '</div>'
            : l.inboxAfterFlow && !f.shows ? '<div class="small text-danger"><i class="bx bx-low-vision" aria-hidden="true"></i> Its chats wait with the AI until the flow shows them, and this flow has no "Show in my inbox" or "Hand over to me" step.</div>' : '';
        return '<div class="m"><span><span class="fbm-onoff' + (f.on ? ' is-on' : '') + '"></span> <a href="' + esc(f.url) + '" class="fw-semibold">' + esc(f.name) + '</a> ' + (f.on ? 'on' : 'off') + '</span>'
            + (f.ai ? '<span><i class="bx bx-bot" aria-hidden="true"></i> AI</span>' : '') + '<span><b>' + num(f.steps) + '</b> steps</span>'
            + '<span><b>' + num(f.active) + '</b> in it now</span><span><b>' + num(f.sent) + '</b> sent</span><span><b>' + num(f.handed) + '</b> handed to you</span></div>' + warn;
    }

    function row(l) {
        const f = l.flow;
        const acts = f
            ? '<div class="form-check form-switch mb-0 me-1"><input class="form-check-input" type="checkbox" role="switch" data-switch="' + f.id + '"' + (f.on ? ' checked' : '') + ' aria-label="' + esc(l.title) + ': its flow on or off"></div>'
                + '<a class="btn btn-sm btn-primary" href="' + esc(f.url) + '"><i class="bx bx-edit me-1"></i>Open</a>'
                + '<button type="button" class="btn btn-sm btn-light" data-copy="' + f.id + '"><i class="bx bx-copy me-1"></i>Copy to listings</button>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-delete="' + f.id + '" data-name="' + esc(f.name) + '" aria-label="Delete its flow"><i class="bx bx-trash"></i></button>'
            : '<button type="button" class="btn btn-sm btn-primary" data-make="' + l.id + '"><i class="bx bx-plus me-1"></i>Make one</button>';
        return '<div class="fbm-lrow" id="fbm-l-' + l.id + '"><div class="thumb">' + fbmImg(l.cover, '') + '</div>'
            + '<div style="min-width:0"><div class="t" title="' + esc(l.title) + '">' + esc(l.title) + '</div>'
            + '<div class="m"><b>' + esc(l.priceText) + '</b><span class="badge ' + (STATUS_BADGE[l.status] || 'bg-secondary') + '">' + esc(l.statusText) + '</span>'
            + '<span><i class="bx bx-chat" aria-hidden="true"></i> ' + num(l.chats) + '</span>'
            + (l.left !== null ? '<span>' + (l.left > 0 ? num(l.left) + ' left' : '<span class="text-danger">none left</span>') + '</span>' : '')
            + (l.inboxAfterFlow ? '<span title="Its chats show in your Inbox only when its flow says so"><i class="bx bx-low-vision" aria-hidden="true"></i> Inbox when the flow shows them</span>' : '') + '</div>'
            + flowPart(l) + '</div>'
            + '<div class="acts">' + acts + '</div></div>';
    }

    function looseRow(f) {
        return '<div class="fbm-lrow"><div class="thumb">' + fbmImg(null, '') + '</div>'
            + '<div style="min-width:0"><div class="t"><a href="' + esc(f.url) + '" class="text-dark">' + esc(f.name) + '</a></div>'
            + '<div class="m"><span>' + (f.listing ? 'Was for "' + esc(f.listing) + '"' : 'Made before each listing had its own flow') + '</span><span><b>' + num(f.steps) + '</b> steps</span>' + (f.ai ? '<span><i class="bx bx-bot"></i> AI</span>' : '') + '</div></div>'
            + '<div class="acts"><button type="button" class="btn btn-sm btn-primary" data-attach="' + f.id + '"><i class="bx bx-link me-1"></i>Use it for…</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-copy="' + f.id + '"><i class="bx bx-copy me-1"></i>Copy to listings</button>'
            + '<a class="btn btn-sm btn-light" href="' + esc(f.url) + '">Open</a>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-delete="' + f.id + '" data-name="' + esc(f.name) + '" aria-label="Delete"><i class="bx bx-trash"></i></button></div></div>';
    }

    function draw() {
        const q = ($('#fbmSearch').val() || '').trim().toLowerCase();
        const list = data.listings.filter((l) => !q || l.title.toLowerCase().includes(q));
        $('#fbmListings').html(list.length ? list.map(row).join('') : emptyBox('bx-purchase-tag-alt', q ? 'No listing matches.' : 'No listings yet.', q ? '' : 'Add one in Listings (or let the manager bring in what is on Facebook), then make its reply flow here.'));
        $('#fbmLooseCard').toggleClass('d-none', !data.loose.length);
        $('#fbmLoose').html(data.loose.map(looseRow).join(''));
    }

    function load() {
        return $.get(U.flowsData).done(function (res) {
            data = res.data;
            draw();
            if (wanted) {
                const l = data.listings.find((x) => x.id === wanted);
                wanted = null;
                if (l && !l.flow) { openMake(l.id); }
                else if (l) { const el = document.getElementById('fbm-l-' + l.id); if (el) { el.scrollIntoView({ block: 'center' }); el.style.background = 'var(--fbm-soft)'; } }
            }
        }).fail((xhr) => fail(xhr, 'Could not load the flows.'));
    }

    // ---- make one ----
    function openMake(listingId, template) {
        const free = data.listings.filter((l) => !l.flow);
        if (!free.length) { toastr.info('Every listing has its flow already. Open one to change it, or "Copy to listings" with "Replace their flow".'); return; }
        $('#makeListing').html(free.map((l) => '<option value="' + l.id + '">' + esc(l.title) + ' · ' + esc(l.priceText) + '</option>').join(''));
        if (listingId && free.some((l) => l.id === listingId)) { $('#makeListing').val(String(listingId)); }
        const others = data.listings.filter((l) => l.flow).map((l) => ({ id: l.flow.id, name: l.flow.name, of: l.title })).concat(data.loose.map((f) => ({ id: f.id, name: f.name, of: '' })));
        $('#makeCopy').html(others.length ? others.map((f) => '<option value="' + f.id + '">' + esc(f.name) + (f.of && f.name.indexOf(f.of) !== 0 ? ' (' + esc(f.of) + ')' : '') + '</option>').join('') : '<option value="">No flow to copy yet</option>');
        $('#makeFromCopy').prop('disabled', !others.length);
        if (template) { $('#makeTemplate').val(template); }
        $('input[name="makeFrom"][value="' + (template ? 'template' : others.length ? 'copy' : 'template') + '"]').prop('checked', true);
        $('#makeModal').modal('show');
    }
    $('#makeTemplate').on('change focus', () => $('#makeFromTpl').prop('checked', true));
    $('#makeCopy').on('change focus', () => { if (!$('#makeFromCopy').prop('disabled')) { $('#makeFromCopy').prop('checked', true); } });
    $('#makeForm').on('submit', function (e) {
        e.preventDefault();
        const from = $('input[name="makeFrom"]:checked').val();
        const body = { listingId: $('#makeListing').val() };
        if (from === 'template') { body.template = $('#makeTemplate').val(); }
        if (from === 'copy') { body.copyFrom = $('#makeCopy').val(); }
        const $b = $('#makeGo');
        busy($b, true, 'Making');
        post(U.flowCreate, body).done((res) => { location.href = res.data.url; })
            .fail((xhr) => { busy($b, false); if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.url) { location.href = xhr.responseJSON.data.url; return; } fail(xhr, 'Could not make the flow.'); });
    });
    $('[data-template]').on('click', function () { openMake(null, String($(this).data('template'))); });

    // ---- copy to listings ----
    function openCopy(flowId) {
        const own = data.listings.find((l) => l.flow && l.flow.id === flowId);
        const loose = data.loose.find((f) => f.id === flowId);
        copying = own ? own.flow : loose;
        if (!copying) { return; }
        const targets = data.listings.filter((l) => !own || l.id !== own.id);
        $('#copyWhat').text('A copy of "' + copying.name + '" for each listing you tick.');
        $('#copyList').html(targets.length ? targets.map((l) => '<div class="form-check"><input class="form-check-input" type="checkbox" value="' + l.id + '" id="cp' + l.id + '" data-has="' + (l.flow ? 1 : 0) + '">'
            + '<label class="form-check-label text-dark small" for="cp' + l.id + '">' + esc(l.title) + (l.flow ? ' <span class="badge bg-light text-dark">has its flow</span>' : '') + '</label></div>').join('')
            : '<p class="small text-secondary my-2">No other listing.</p>');
        $('#copyReplace').prop('checked', false);
        $('#copyOn').prop('checked', false).prop('disabled', !copying.on);
        $('#copyOn').next('label').text(copying.on ? 'Switch the copies on' : 'Switch the copies on (this flow is off: the copies stay off)');
        $('#copyModal').modal('show');
    }
    $('#copyAll').on('click', () => $('#copyList input[data-has="0"]').prop('checked', true));
    $('#copyForm').on('submit', function (e) {
        e.preventDefault();
        const ids = $('#copyList input:checked').map(function () { return this.value; }).get();
        if (!ids.length) { toastr.warning('Tick the listings to copy it to.'); return; }
        const $b = $('#copyGo');
        busy($b, true, 'Copying');
        post(U.flowCopy, { id: copying.id, listingIds: ids, replace: $('#copyReplace').is(':checked') ? 1 : 0, on: $('#copyOn').is(':checked') ? 1 : 0 })
            .done((res) => { $('#copyModal').modal('hide'); if (res.data && res.data.made) { toastr.success(res.message, '', { timeOut: 9000 }); } else { toastr.warning(res.message, '', { timeOut: 9000 }); } load(); })
            .fail((xhr) => fail(xhr, 'Could not copy it.')).always(() => busy($b, false));
    });

    // ---- use a flow on no listing ----
    function openAttach(flowId) {
        attaching = data.loose.find((f) => f.id === flowId);
        const free = data.listings.filter((l) => !l.flow);
        if (!attaching) { return; }
        if (!free.length) { toastr.info('Every listing has its flow already: use "Copy to listings" with "Replace their flow".'); return; }
        $('#attachWhat').text('"' + attaching.name + '" answers the buyers of the listing you pick.');
        $('#attachListing').html(free.map((l) => '<option value="' + l.id + '">' + esc(l.title) + '</option>').join(''));
        $('#attachModal').modal('show');
    }
    $('#attachForm').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#attachGo');
        busy($b, true, 'Saving');
        post(U.flowAttach, { id: attaching.id, listingId: $('#attachListing').val() })
            .done((res) => { $('#attachModal').modal('hide'); toastr.success(res.message, '', { timeOut: 8000 }); load(); })
            .fail((xhr) => fail(xhr, 'Could not do that.')).always(() => busy($b, false));
    });

    $('.fbm').on('change', '[data-switch]', function () {
        const $sw = $(this).prop('disabled', true);
        const on = this.checked;
        post(U.flowSwitch, { id: $sw.data('switch'), on: on ? 1 : 0 }).done((res) => { toastr.success(res.message, '', { timeOut: 8000 }); load(); })
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not switch it.'); }).always(() => $sw.prop('disabled', false));
    }).on('click', '[data-make]', function () { openMake(parseInt($(this).data('make'), 10)); })
      .on('click', '[data-copy]', function () { openCopy(parseInt($(this).data('copy'), 10)); })
      .on('click', '[data-attach]', function () { openAttach(parseInt($(this).data('attach'), 10)); })
      .on('click', '[data-delete]', function () {
        const id = $(this).data('delete');
        fbmConfirm({ title: 'Delete this flow?', text: '"' + $(this).data('name') + '" is deleted. Chats in it leave it, and its replies that did not go yet are not sent. Its listing is then not answered by itself.', okText: 'Delete', danger: true })
            .then((ok) => { if (ok) { post(U.flowDelete, { id: id }).done((res) => { toastr.success(res.message); load(); }).fail((xhr) => fail(xhr, 'Could not delete it.')); } });
    });
    let searchTimer = null;
    $('#fbmSearch').on('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(draw, 200); });

    load();
});
</script>
@endif
@endsection
