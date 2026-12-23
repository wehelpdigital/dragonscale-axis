@extends('layouts.master')

@section('title') Settings · Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Settings @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            <form class="row g-3 fbm-set" id="fbmSettings" novalidate>
                <div class="col-xl-7">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">About you, for the AI</h5>
                            <p class="text-secondary small mb-3">What the reply flows' AI may tell every buyer. It answers only from this, the listing and its notes, and never makes up a price, a place or a time.</p>
                            <div class="mb-3">
                                <label for="about" class="form-label text-dark fw-semibold">Meet-ups, payment, delivery, when you answer</label>
                                <textarea class="form-control" id="about" name="about" rows="7" maxlength="4000" placeholder="e.g. Meet-up at SM Cabanatuan or Robinsons Townville, weekdays after 5 PM and weekends. Cash or GCash on meet-up. Delivery by Lalamove, buyer pays the fee. No reservations without a down payment.">{{ $settings['about'] }}</textarea>
                            </div>
                            <div class="mb-0">
                                <label for="location" class="form-label text-dark fw-semibold">Where your items are</label>
                                <input type="text" class="form-control" id="location" name="location" maxlength="120" value="{{ $settings['location'] }}" placeholder="e.g. Cabanatuan City, Nueva Ecija">
                                <small class="text-body-secondary">The place a listing goes up with when it has none of its own.</small>
                            </div>
                            @unless ($ai)
                                <div class="alert alert-info text-dark py-2 mt-3 mb-0"><i class="bx bx-bot me-1"></i>No AI key is set yet (Studio &gt; Settings): AI replies and decisions wait until there is one.</div>
                            @endunless
                        </div>
                    </div>
                </div>
                <div class="col-xl-5">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">Pace</h5>
                            <p class="text-secondary small mb-3">The extension does one thing at a time, like a person, and shares your Chrome with Studio's shares and the friend finder.</p>
                            <h6>Hours (Manila)</h6>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label text-dark" for="dayStart">From</label>
                                    <select class="form-select" id="dayStart" name="dayStart">
                                        @for ($h = 0; $h <= 23; $h++)<option value="{{ $h }}" @selected($settings['dayStart'] === $h)>{{ \Illuminate\Support\Carbon::createFromTime($h)->format('g A') }}</option>@endfor
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark" for="dayEnd">Until</label>
                                    <select class="form-select" id="dayEnd" name="dayEnd">
                                        @for ($h = 1; $h <= 24; $h++)<option value="{{ $h }}" @selected($settings['dayEnd'] === $h)>{{ $h === 24 ? 'midnight' : \Illuminate\Support\Carbon::createFromTime($h)->format('g A') }}</option>@endfor
                                    </select>
                                </div>
                            </div>
                            <h6>The inbox</h6>
                            <div class="row g-2 mb-3">
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="inboxEvery">Read it every</label>
                                    <div class="input-group"><input type="number" class="form-control" id="inboxEvery" name="inboxEvery" min="3" max="240" value="{{ $settings['inboxEvery'] }}"><span class="input-group-text">min</span></div>
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="repliesPerDay">Flow replies a day, at most</label>
                                    <input type="number" class="form-control" id="repliesPerDay" name="repliesPerDay" min="1" max="500" value="{{ $settings['repliesPerDay'] }}">
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="replyMin">A reply goes after at least</label>
                                    <div class="input-group"><input type="number" class="form-control" id="replyMin" name="replyMin" min="0" max="120" value="{{ $settings['replyMin'] }}"><span class="input-group-text">min</span></div>
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="replyMax">and at most</label>
                                    <div class="input-group"><input type="number" class="form-control" id="replyMax" name="replyMax" min="0" max="240" value="{{ $settings['replyMax'] }}"><span class="input-group-text">min</span></div>
                                </div>
                            </div>
                            <h6>Listings</h6>
                            <div class="row g-2 mb-3">
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="listingsPerDay">New listings a day, at most</label>
                                    <input type="number" class="form-control" id="listingsPerDay" name="listingsPerDay" min="1" max="50" value="{{ $settings['listingsPerDay'] }}">
                                </div>
                                <div class="col-sm-6">
                                    <label class="form-label text-dark" for="listingGap">At least this far apart</label>
                                    <div class="input-group"><input type="number" class="form-control" id="listingGap" name="listingGap" min="5" max="600" value="{{ $settings['listingGap'] }}"><span class="input-group-text">min</span></div>
                                </div>
                                <div class="col-12">
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="publish" id="publishAuto" value="auto" @checked($settings['publish'] === 'auto')>
                                        <label class="form-check-label text-dark" for="publishAuto">The extension presses Publish</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="publish" id="publishReview" value="review" @checked($settings['publish'] === 'review')>
                                        <label class="form-check-label text-dark" for="publishReview">It fills in the form and leaves the tab open for me to press Publish</label>
                                    </div>
                                </div>
                            </div>
                            <div class="fbm-note mb-3">
                                <i class="bx bx-shield-quarter me-1"></i>
                                Facebook limits new Marketplace sellers and can restrict an account run by an extension. When it shows a limit, everything here stops for 12 hours by itself.
                            </div>
                            <button type="submit" class="btn btn-primary" id="fbmSave"><i class="bx bx-save me-1"></i>Save</button>
                        </div>
                    </div>
                </div>
                {{-- (2026-12-24, the user: "have a regular interval once a month ... to recheck the structure of marketplace ... put this schedule in the settings but of course all of these should be at somewhat random"; "listings in marketplace get expired ... auto do that as well on regular random intervals") --}}
                <div class="col-12" id="fbmUpkeep">
                    <div class="card mb-0">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-1">
                                <h5 class="card-title text-dark mb-0">Automatic upkeep</h5>
                                <button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                            </div>
                            <p class="text-secondary small mb-3">What the manager does by itself, each at a random time inside your hours (never the same minute twice), while it is on.</p>
                            <div id="upAgent"></div>
                            <div class="row g-4">
                                <div class="col-lg-6">
                                    <h6><i class="bx bx-revision text-primary me-1" aria-hidden="true"></i>Renew expired listings</h6>
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="renew" name="renew" value="1" @checked($settings['renew'])>
                                        <label class="form-check-label text-dark" for="renew">Look on Your listings for ones Facebook asks to renew, and renew them</label>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 mb-2">
                                        <label class="form-label text-dark mb-0 text-nowrap" for="renewDays">About every</label>
                                        <input type="number" class="form-control form-control-sm" id="renewDays" name="renewDays" min="1" max="30" value="{{ $settings['renewDays'] }}" style="width: 80px;">
                                        <span class="text-dark small">day(s), at a random time (give or take a day)</span>
                                    </div>
                                    <div class="small text-dark mb-2" id="upRenew"></div>
                                    <button type="button" class="btn btn-sm btn-light" data-upkeep="renew"><i class="bx bx-revision me-1"></i>Renew now</button>
                                    <small class="text-body-secondary d-block mt-2">It presses only the Renew (or Relist) that Facebook itself shows on a listing, and never on one set as not needed, sold out or sold. A listing the daily read finds expired brings the next look forward.</small>

                                    <h6 class="mt-4"><i class="bx bx-user-check text-primary me-1" aria-hidden="true"></i>Buyers' profiles</h6>
                                    <div class="form-check form-switch mb-1">
                                        <input class="form-check-input" type="checkbox" role="switch" id="buyerProfiles" name="buyerProfiles" value="1" @checked($settings['buyerProfiles'])>
                                        <label class="form-check-label text-dark" for="buyerProfiles">Open each new buyer's Marketplace profile once and keep what it shows (rating, ratings, joined, where)</label>
                                    </div>
                                    <div class="small text-secondary" id="upBuyers"></div>
                                </div>
                                <div class="col-lg-6">
                                    <h6><i class="bx bx-scan text-primary me-1" aria-hidden="true"></i>The AI checks Facebook's pages</h6>
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="scan" name="scan" value="1" @checked($settings['scan'])>
                                        <label class="form-check-label text-dark" for="scan">The extension looks at your Marketplace pages (only looking), and the AI learns the words Facebook uses now, so reading keeps working when Facebook changes them</label>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 mb-2">
                                        <label class="form-label text-dark mb-0 text-nowrap" for="scanDays">About every</label>
                                        <input type="number" class="form-control form-control-sm" id="scanDays" name="scanDays" min="7" max="90" value="{{ $settings['scanDays'] }}" style="width: 80px;">
                                        <span class="text-dark small">days (give or take 5), and sooner when reads go wrong twice in a day</span>
                                    </div>
                                    <div class="small text-dark mb-2" id="upScan"></div>
                                    <button type="button" class="btn btn-sm btn-light" data-upkeep="scan"><i class="bx bx-scan me-1"></i>Check now</button>
                                    <div id="upResult" class="mt-3"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        @endif
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if ($installed)
<script>
$(document).ready(function () {
@include('facebook.marketplace._helpers')
    const PAGE = { mine: 'Your listings', inbox: 'Your inbox', chat: 'A chat', item: 'A listing\'s page', create: 'The new listing form' };

    /* (2026-12-24) Automatic upkeep: when renewing and the page check ran and run next, what the AI found and learned */
    function renderUpkeep(u) {
        $('#upAgent').html(u.agentNew ? '' : '<div class="alert alert-warning py-2 text-dark small"><i class="bx bx-extension me-1"></i>Renewing, buyers\' profiles and the page check need the Sharer extension <b>' + esc(u.newVersion)
            + '</b>: <a href="' + esc(U.download) + '">download it</a>, unzip it over the old folder, and press Reload on chrome://extensions.</div>');
        const r = u.renew || {};
        $('#upRenew').html('Last looked: <b>' + esc(r.last || 'not yet') + '</b> · next: <b>' + esc(r.next || 'set at the next step') + '</b><br>'
            + num(r.renewed) + ' renewed in the last 30 days' + (r.expired ? ' · <span class="text-danger">' + num(r.expired) + ' expired now</span>' : ''));
        $('#upBuyers').text(num(u.buyers) + ' buyer profile' + (u.buyers === 1 ? '' : 's') + ' read so far.');
        const sc = u.scan || {};
        $('#upScan').html('Last check: <b>' + esc(sc.last || 'not yet') + '</b> · next: <b>' + esc(sc.next || 'set at the next step') + '</b>'
            + (sc.why === 'issues' ? ' <span class="badge bg-warning text-dark">sooner: reads went wrong</span>' : sc.why === 'you' ? ' <span class="badge bg-light text-dark">asked by you</span>' : '')
            + (sc.going ? '<br><span class="text-primary"><i class="bx bx-loader-alt bx-spin me-1"></i>The extension is looking at the pages now.</span>' : '')
            + (sc.aiReading ? '<br><span class="text-primary"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is reading them now (a minute or two).</span>' : ''));
        const out = [];
        const res = sc.result;
        if (res) {
            const tone = res.error ? 'text-danger' : res.healthy === true ? 'text-success' : res.healthy === false ? 'text-danger' : 'text-dark';
            out.push('<div class="small ' + tone + ' fw-semibold mb-1"><i class="bx ' + (res.error ? 'bx-error-circle' : res.healthy === false ? 'bx-error' : 'bx-check-circle') + ' me-1"></i>'
                + (res.error ? esc(res.error) : res.healthy === true ? 'The pages read as expected' : res.healthy === false ? 'Facebook\'s pages changed: see what the AI found' : 'Looked at') + (res.when ? ' <span class="text-secondary fw-normal">(' + esc(res.when) + ')</span>' : '') + '</div>');
            if ((res.findings || []).length) { out.push('<ul class="small text-dark ps-3 mb-2">' + res.findings.map((f) => '<li>' + esc(f) + '</li>').join('') + '</ul>'); }
            if ((res.pages || []).length) {
                out.push('<div class="small text-secondary mb-2">' + res.pages.map((p) => (p.ok ? '<i class="bx bx-check text-success"></i>' : '<i class="bx bx-x text-danger"></i>') + ' ' + esc(PAGE[p.kind] || p.kind)
                    + (p.ok ? ' (' + num(p.lines) + ' lines)' : p.why ? ': ' + esc(p.why) : '')).join(' · ') + '</div>');
            }
        }
        const learned = sc.learned || {};
        const names = Object.keys(learned);
        if (names.length) {
            out.push('<details class="small"><summary class="text-dark" style="cursor:pointer">Words the AI learned (' + names.reduce((a, k) => a + learned[k].length, 0) + ')</summary><div class="mt-2">'
                + names.map((k) => '<div class="mb-2"><div class="text-dark fw-semibold">' + esc((sc.lists || {})[k] || k) + '</div><div class="d-flex flex-wrap gap-1 mt-1">'
                    + learned[k].map((w) => '<span class="badge bg-light text-dark">' + esc(w) + ' <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-danger align-baseline" data-unlearn="' + esc(k) + '" data-word="' + esc(w) + '" aria-label="Forget ' + esc(w) + '">×</button></span>').join('')
                    + '</div></div>').join('') + '</div></details>');
        }
        if ((sc.issues || []).length) {
            out.push('<details class="small mt-1"><summary class="text-dark" style="cursor:pointer">Reads that went wrong lately (' + sc.issues.length + ')</summary><ul class="ps-3 mt-2 mb-0">'
                + sc.issues.map((i) => '<li class="text-dark">' + esc(i.note) + ' <span class="text-secondary">' + esc(i.at || '') + '</span></li>').join('') + '</ul></details>');
        }
        $('#upResult').html(out.join(''));
    }
    renderUpkeep(@json($upkeep));

    $('#fbmSettings').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#fbmSave');
        busy($b, true, 'Saving');
        post(U.settingsSave, $(this).serialize()).done((res) => { toastr.success(res.message); if (res.data && res.data.upkeep) { renderUpkeep(res.data.upkeep); } })
            .fail((xhr) => fail(xhr, 'Could not save the settings.')).always(() => busy($b, false));
    });
    $('#fbmUpkeep').on('click', '[data-upkeep]', function () {
        const $b = $(this);
        busy($b, true, 'Asking');
        post(U.upkeep, { action: $b.data('upkeep') }).done((res) => { toastr.success(res.message, '', { timeOut: 9000 }); renderUpkeep(res.data.upkeep); })
            .fail((xhr) => fail(xhr, 'Could not ask for it.')).always(() => busy($b, false));
    }).on('click', '[data-unlearn]', function () {
        const list = String($(this).data('unlearn'));
        const word = String($(this).data('word'));
        fbmConfirm({ title: 'Forget this word?', text: '"' + word + '" is no longer taken as ' + list + ' when the extension reads Facebook\'s pages.', okText: 'Forget it', danger: true })
            .then((ok) => { if (ok) { post(U.upkeep, { action: 'unlearn', list: list, word: word }).done((res) => { toastr.success(res.message); renderUpkeep(res.data.upkeep); }).fail((xhr) => fail(xhr, 'Could not forget it.')); } });
    });

});
</script>
@endif
@endsection
