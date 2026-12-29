@extends('layouts.master')

@section('title') Invite people @endsection

@section('css')
@include('facebook.comments._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Invite people @endslot
    @endcomponent

    <div class="fbc">
        @include('facebook.comments._top')

        @if ($installed)
            {{-- 2026-12-29 (the user: "auto automate this process to send invitation and add friends in .../professional_dashboard/invite_people and make sure ai decides when to avoid being flagged"):
                 the extension opens Invite people a few times a day, invites a few people a visit and sends a few friend requests there, at the pace the AI planned --}}
            <div class="card">
                <div class="card-body">
                    <div class="fbc-hero">
                        <div class="fbc-dot" id="fbiDot" aria-hidden="true"><i class="bx bx-user-plus"></i></div>
                        <div>
                            <p class="fbc-headline" id="fbiHeadline">Loading…</p>
                            <div class="fbc-facts" id="fbiFacts"></div>
                        </div>
                        <div class="acts">
                            <div class="form-check form-switch form-switch-lg mb-0 d-flex align-items-center gap-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="fbiSwitch" disabled>
                                <label class="form-check-label fw-semibold text-dark" for="fbiSwitch">Invite people by itself</label>
                            </div>
                        </div>
                    </div>
                    <div id="fbiBanners"></div>
                    <div id="fbiPlan"></div>
                </div>
            </div>

            <div class="fbc-kpis mb-4" id="fbiKpis">
                @foreach ([['bx-envelope', 'invitesToday', 'Invited today'], ['bx-user-plus', 'friendsToday', 'Friend requests today'], ['bx-group', 'invites', 'Invited in all'], ['bx-user-check', 'friends', 'Friend requests in all']] as [$icon, $key, $label])
                    <div class="fbc-kpi"><i class="bx {{ $icon }}"></i><div><b data-k="{{ $key }}">–</b><span>{{ $label }}</span></div></div>
                @endforeach
            </div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1"><i class="bx bx-list-ul text-primary me-1"></i>Who was invited</h5>
                            <p class="text-secondary small mb-3">The newest 100. "Already" means Facebook showed them as invited or a friend already, so nothing was sent.</p>
                            <div class="table-responsive">
                                <table class="fbc-people">
                                    <thead><tr><th class="text-dark">Person</th><th class="text-dark">What</th><th class="text-dark">How it went</th><th class="text-dark">When</th></tr></thead>
                                    <tbody id="fbiPeople"><tr><td colspan="4"><div class="fbc-skel" style="height:60px"></div></td></tr></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-shield-quarter text-primary me-1"></i>How it stays careful</h5>
                            <ul class="text-secondary small ps-3 mb-2">
                                <li>A few people a visit, a few visits a day, at random minutes inside the day's spells, and never right after a reply.</li>
                                <li>The AI plans the day each morning from what the account did the last 7 days: the replies, the group shares, the friend finder, the Marketplace messages. A new start begins slower for a week.</li>
                                <li>Friend requests here count in the friend finder's day: both together never pass its daily number.</li>
                                <li>"Invite all" is never pressed. A limit or security message from Facebook stops everything for two to four days.</li>
                            </ul>
                            <p class="small text-secondary mb-0">This lowers the risk of Facebook restricting the account; it cannot remove it. The numbers are in <a href="{{ route('fb-comments.settings') }}">Settings</a>.</p>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-history text-primary me-1"></i>What happened</h5>
                            <ul class="fbc-log" id="fbiLog"><li><i class="bx bx-loader-alt bx-spin"></i><span class="text-secondary">Loading…</span></li></ul>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if ($installed)
<script>
$(document).ready(function () {
@include('facebook.comments._helpers')
    const LOG_ICON = { invite: 'bx-user-plus', limit: 'bx-block', error: 'bx-error-circle', plan: 'bx-calendar-check' };
    const KIND = { invite: 'Invited to like the page', friend: 'Friend request' };
    const STATE = { done: ['bg-success', 'Sent'], already: ['bg-light text-dark', 'Already'], failed: ['bg-danger', 'Did not go'] };

    function render(d) {
        const s = d.status;
        const on = s.invites && !s.paused;
        $('#fbiDot').toggleClass('is-on', on).toggleClass('is-paused', !!s.paused);
        $('#fbiSwitch').prop('disabled', false).prop('checked', s.invites);
        $('#fbiHeadline').text(s.paused ? 'Paused until ' + s.paused.until : !s.invites ? 'Invite people is off' : s.nextVisit ? 'Next visit: ' + s.nextVisit : 'On');
        const facts = ['Works <b>' + esc(s.hours) + '</b> (Manila)' + (s.inHours ? '' : ', closed now')];
        if (s.lastVisit.at) facts.push('Last visit ' + esc(s.lastVisit.at) + (s.lastVisit.note ? ': ' + esc(s.lastVisit.note) : ''));
        else facts.push('Not visited yet');
        $('#fbiFacts').html(facts.map((f) => '<span>' + f + '</span>').join(''));
        $('#fbiBanners').html(fbcBanners(s, 'invites'));
        $('#fbiPlan').html(fbcPlan(s, 'invites'));
        Object.keys(d.numbers).forEach((k) => $('[data-k="' + k + '"]').text(num(d.numbers[k])));
        $('#fbiPeople').html(d.people.length ? d.people.map(function (p) {
            const st = STATE[p.state] || ['bg-light text-dark', p.state];
            return '<tr><td class="text-dark">' + (p.url ? '<a class="text-dark fw-semibold" href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(p.name || 'Someone') + '</a>' : esc(p.name || 'Someone')) + '</td>'
                + '<td class="text-secondary">' + esc(KIND[p.kind] || p.kind) + '</td><td><span class="badge ' + st[0] + '">' + esc(st[1]) + '</span></td><td class="text-secondary">' + esc(p.at || '') + '</td></tr>';
        }).join('') : '<tr><td colspan="4">' + emptyBox('bx-user-plus', 'Nobody invited yet.', s.invites ? 'The extension invites a few people at its next visit.' : 'Switch Invite people on: the extension invites a few people a visit, at the day\'s pace.') + '</td></tr>');
        $('#fbiLog').html(d.log.length ? d.log.map((l) => '<li class="is-' + esc(l.kind) + '"><i class="bx ' + (LOG_ICON[l.kind] || 'bx-info-circle') + '"></i><span>' + esc(l.message) + '<small>' + esc(l.at) + '</small></span></li>').join('')
            : '<li><i class="bx bx-info-circle"></i><span class="text-secondary">Nothing yet.</span></li>');
    }

    function load() {
        return $.get(U.invitesData).done((r) => render(r.data)).fail((x) => fail(x, 'Could not load Invite people'));
    }

    $('#fbiSwitch').on('change', function () {
        const $s = $(this).prop('disabled', true);
        post(U.action, { action: 'switch', what: 'invites', on: $s.prop('checked') ? 1 : 0 }).done(function (r) {
            toastr.success(r.message);
            load();
        }).fail(function (x) {
            $s.prop('checked', !$s.prop('checked'));
            fail(x, 'It could not be switched');
        }).always(() => $s.prop('disabled', false));
    });

    load();
    setInterval(function () { if (!document.hidden && !$('.modal.show').length) load(); }, 60000);
});
</script>
@endif
@endsection
