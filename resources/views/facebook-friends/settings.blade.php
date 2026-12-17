@extends('layouts.master')

@section('title') Settings · Friend finder @endsection

@section('css')
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder · Settings @endslot
    @endcomponent

    <div class="fbf">
        @include('facebook-friends._top')

        @if ($installed)
            @php $s = $pageData['settings']; @endphp
            <div class="row g-3">
                <div class="col-xl-7">
                    <form class="card fbf-set" id="fbfSettings" novalidate>
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">Pace</h5>
                            <p class="text-secondary small mb-3">How much it does and when. The defaults are slow on purpose.</p>

                            <div class="fbf-safety mb-4">
                                <i class="bx bx-shield-quarter me-1"></i>
                                <strong>Facebook can still restrict the account.</strong> Sending friend requests from a browser extension is automation, and Facebook may
                                limit friend requests, ask you to confirm it is you, or block the feature for some days. Small, uneven numbers, gaps of minutes,
                                your waking hours, days off, a slow first two weeks, few open requests, and a stop of three to five days the moment Facebook
                                shows a limit or a check, all lower that risk. None of them make it undetectable, so keep the numbers low.
                            </div>

                            <h6>Friend requests a day</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="dailyMin">Fewest</label>
                                    <input type="number" class="form-control" id="dailyMin" name="dailyMin" min="1" max="{{ $pageData['hardMax'] }}" value="{{ $s['dailyMin'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="dailyMax">Most</label>
                                    <input type="number" class="form-control" id="dailyMax" name="dailyMax" min="1" max="{{ $pageData['hardMax'] }}" value="{{ $s['dailyMax'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">Each day a different number in between, never more than {{ $pageData['hardMax'] }}.</small>
                                </div>
                            </div>

                            <h6>Minutes between requests</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="gapMin">Shortest</label>
                                    <input type="number" class="form-control" id="gapMin" name="gapMin" min="3" max="240" value="{{ $s['gapMin'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="gapMax">Longest</label>
                                    <input type="number" class="form-control" id="gapMax" name="gapMax" min="3" max="480" value="{{ $s['gapMax'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">A random gap each time. Reading profiles and groups happens in between, a few minutes apart.</small>
                                </div>
                            </div>

                            <h6>Hours (Manila time)</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="dayStart">From</label>
                                    <input type="time" class="form-control" id="dayStart" name="dayStart" min="{{ $pageData['earliest'] }}" max="{{ $pageData['latest'] }}" value="{{ $s['dayStart'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="dayEnd">To</label>
                                    <input type="time" class="form-control" id="dayEnd" name="dayEnd" min="{{ $pageData['earliest'] }}" max="{{ $pageData['latest'] }}" value="{{ $s['dayEnd'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">Kept between {{ $pageData['earliest'] }} and {{ $pageData['latest'] }}, at least two hours long. The first request of a day comes a random while after the start.</small>
                                </div>
                            </div>

                            <h6>Days off and the warm-up</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="restDays">Days off a week</label>
                                    <select class="form-select" id="restDays" name="restDays">
                                        @foreach ([0 => 'None', 1 => 'About 1', 2 => 'About 2', 3 => 'About 3'] as $v => $label)
                                            <option value="{{ $v }}" @selected($s['restDays'] === $v)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="warmupDays">Warm-up (days)</label>
                                    <input type="number" class="form-control" id="warmupDays" name="warmupDays" min="0" max="30" value="{{ $s['warmupDays'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">Random days with nothing sent. During the warm-up a day's number starts at about a third and grows to the full number. It starts again after Facebook shows a limit.</small>
                                </div>
                            </div>

                            <h6>Unanswered requests</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="cancelAfterDays">Cancel after (days)</label>
                                    <input type="number" class="form-control" id="cancelAfterDays" name="cancelAfterDays" min="3" max="60" value="{{ $s['cancelAfterDays'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="pendingMax">Most open at once</label>
                                    <input type="number" class="form-control" id="pendingMax" name="pendingMax" min="10" max="200" value="{{ $s['pendingMax'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">Many open requests is a sign Facebook watches for: at the most, the oldest (5 days or more) are cancelled first and no new one goes out.</small>
                                </div>
                            </div>

                            <h6>Who gets a request</h6>
                            <div class="row g-3 mb-3">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="scoreMin">AI score needed</label>
                                    <input type="number" class="form-control" id="scoreMin" name="scoreMin" min="0" max="100" value="{{ $s['scoreMin'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="minFollowers">Fewest followers</label>
                                    <input type="number" class="form-control" id="minFollowers" name="minFollowers" min="0" max="10000000" value="{{ $s['minFollowers'] }}" required>
                                </div>
                                <div class="col-sm-4 d-flex align-items-end">
                                    <small class="form-text">Claude scores reach and fit 0–100; the highest scores go first. Friend requests on Facebook carry no note, so none is sent.</small>
                                </div>
                            </div>

                            <h6>Reading Facebook a day</h6>
                            <div class="row g-3 mb-2">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="scansPerDay">Groups read</label>
                                    <input type="number" class="form-control" id="scansPerDay" name="scansPerDay" min="1" max="6" value="{{ $s['scansPerDay'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="looksPerDay">Profiles read</label>
                                    <input type="number" class="form-control" id="looksPerDay" name="looksPerDay" min="5" max="60" value="{{ $s['looksPerDay'] }}" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="checksPerDay">Requests checked</label>
                                    <input type="number" class="form-control" id="checksPerDay" name="checksPerDay" min="5" max="60" value="{{ $s['checksPerDay'] }}" required>
                                </div>
                            </div>
                            <small class="form-text d-block mb-3">Only as many profiles are read as the requests need; checks include cancelling.</small>

                            <button type="submit" class="btn btn-primary" id="fbfSave"><i class="bx bx-save me-1"></i>Save</button>
                        </div>
                    </form>
                </div>

                <div class="col-xl-5">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">Industries</h5>
                            <p class="text-secondary small mb-3">Worked on one at a time, top to bottom. Each is a company with the Facebook groups it has joined in
                                <a href="{{ route('studio-groups.index') }}">Studio &gt; Groups</a>. Pick which of its groups to read and tell the AI who to look for.</p>
                            <div id="fbfIndList"></div>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2">Your profile</h5>
                            @if ($pageData['self'])
                                <p class="text-dark mb-1">The extension is signed in to Facebook as
                                    @if ($pageData['self']['url'])<a href="{{ $pageData['self']['url'] }}" target="_blank" rel="noopener">{{ $pageData['self']['name'] }}</a>@else{{ $pageData['self']['name'] }}@endif.</p>
                                <small class="text-secondary">Friend requests go from that profile. Make sure it is John Tugare's.</small>
                            @else
                                <p class="text-dark mb-1">Not read yet.</p>
                                <small class="text-secondary">Once on, the extension reads your own profile (name and follower count) once a day. Friend requests go from the Facebook account Chrome is signed in to.</small>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
(function () {
    'use strict';
@include('facebook-friends._script-helpers')
    const PAGE = @json($pageData);
    const U = PAGE.routes;
    let list = PAGE.list || [];

    $('#fbfSettings').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#fbfSave');
        busy($b, true, 'Saving');
        post(U.settingsSave, $(this).serialize()).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            const s = res.data.settings;
            Object.keys(s).forEach(function (k) { const $f = $('#' + k); if ($f.length && typeof s[k] !== 'boolean') { $f.val(s[k]); } });
        }).fail(function (xhr) { fail(xhr, 'Could not save the settings.'); })
            .always(function () { busy($b, false); });
    });

    function card(i, n) {
        const all = !i.groupIds;
        const groups = i.groups.length ? i.groups.map((g) => '<div class="form-check"><input class="form-check-input" type="checkbox" value="' + g.id + '" id="g' + i.id + '-' + g.id + '"'
            + (all || (i.groupIds || []).includes(g.id) ? ' checked' : '') + (all ? ' disabled' : '') + '><label class="form-check-label text-dark" for="g' + i.id + '-' + g.id + '">' + esc(g.name)
            + (g.members ? ' <small class="text-secondary">' + big(g.members) + ' members</small>' : '') + '</label></div>').join('')
            : '<small class="text-secondary">No joined groups for this company. Find and join some in Studio &gt; Groups.</small>';
        return '<div class="fbf-ind mb-3' + (i.current ? ' is-current' : '') + '" data-id="' + i.id + '">'
            + '<div class="d-flex gap-2 align-items-center mb-2">'
            + '<input type="text" class="form-control form-control-sm fw-semibold" data-f="name" maxlength="120" value="' + esc(i.name) + '" aria-label="Industry name">'
            + '<div class="form-check form-switch m-0 text-nowrap"><input class="form-check-input" type="checkbox" role="switch" data-f="status" id="st' + i.id + '"' + (i.status === 'active' ? ' checked' : '') + '>'
            + '<label class="form-check-label small text-dark" for="st' + i.id + '">On</label></div>'
            + '<div class="btn-group btn-group-sm"><button type="button" class="btn btn-light" data-move="-1" aria-label="Move up"' + (n === 0 ? ' disabled' : '') + '><i class="bx bx-chevron-up"></i></button>'
            + '<button type="button" class="btn btn-light" data-move="1" aria-label="Move down"' + (n === list.length - 1 ? ' disabled' : '') + '><i class="bx bx-chevron-down"></i></button></div></div>'
            + '<label class="form-label small text-secondary mb-1" for="lf' + i.id + '">Who to look for (the AI reads this)</label>'
            + '<textarea class="form-control form-control-sm mb-2" rows="3" maxlength="1500" data-f="lookFor" id="lf' + i.id + '">' + esc(i.lookFor) + '</textarea>'
            + '<div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" data-f="allGroups" id="ag' + i.id + '"' + (all ? ' checked' : '') + '>'
            + '<label class="form-check-label small text-dark" for="ag' + i.id + '">All of the company\'s joined groups</label></div>'
            + '<div class="fbf-groups mb-2">' + groups + '</div>'
            + '<div class="d-flex justify-content-between align-items-center"><small class="text-secondary">' + num(i.found) + ' found · ' + num(i.accepted) + ' friends' + (i.current ? ' · <strong class="text-primary">working on it now</strong>' : '') + '</small>'
            + '<button type="button" class="btn btn-sm btn-primary" data-save><i class="bx bx-save me-1"></i>Save</button></div>'
            + '</div>';
    }

    function render() {
        $('#fbfIndList').html(list.length ? list.map(card).join('')
            : '<div class="fbf-empty"><i class="bx bx-group"></i><p class="text-dark mt-2 mb-1">No industries yet.</p><small class="text-secondary">Join Facebook groups for a company in Studio &gt; Groups; each company with joined groups shows here.</small></div>');
    }

    $('#fbfIndList').on('change', '[data-f="allGroups"]', function () {
        const $box = $(this).closest('.fbf-ind').find('.fbf-groups input');
        $box.prop('disabled', this.checked);
        if (this.checked) { $box.prop('checked', true); }
    });
    $('#fbfIndList').on('click', '[data-save]', function () {
        const $c = $(this).closest('.fbf-ind');
        const $b = $(this);
        const all = $c.find('[data-f="allGroups"]').is(':checked');
        const data = {
            id: $c.data('id'),
            name: $c.find('[data-f="name"]').val(),
            lookFor: $c.find('[data-f="lookFor"]').val(),
            status: $c.find('[data-f="status"]').is(':checked') ? 'active' : 'paused',
            allGroups: all ? 1 : 0,
            groupIds: all ? [] : $c.find('.fbf-groups input:checked').map(function () { return this.value; }).get()
        };
        busy($b, true, 'Saving');
        post(U.industrySave, data).done(function (res) {
            if (res.success) { toastr.success(res.message); } else { toastr.error(res.message); }
        }).fail(function (xhr) { fail(xhr, 'Could not save the industry.'); })
            .always(function () { busy($b, false); });
    });
    $('#fbfIndList').on('click', '[data-move]', function () {
        const id = $(this).closest('.fbf-ind').data('id');
        const from = list.findIndex((i) => i.id === id);
        const to = from + parseInt($(this).data('move'), 10);
        if (from < 0 || to < 0 || to >= list.length) { return; }
        const moved = list.splice(from, 1)[0];
        list.splice(to, 0, moved);
        // move the card itself, so what is typed in the others stays
        const $c = $(this).closest('.fbf-ind');
        if (to > from) { $c.insertAfter($c.next('.fbf-ind')); } else { $c.insertBefore($c.prev('.fbf-ind')); }
        $('#fbfIndList .fbf-ind').each(function (n, el) {
            $(el).find('[data-move="-1"]').prop('disabled', n === 0);
            $(el).find('[data-move="1"]').prop('disabled', n === list.length - 1);
        });
        post(U.industrySave, { order: list.map((i) => i.id) }).done(function (res) {
            if (!res.success) { toastr.error(res.message); }
        }).fail(function (xhr) { fail(xhr, 'Could not save the order.'); });
    });

    render();
})();
</script>
@endif
@endsection
