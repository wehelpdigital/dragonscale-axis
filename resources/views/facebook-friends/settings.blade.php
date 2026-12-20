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
                            <p class="text-secondary small mb-3">How much it does and when, for both divisions together: they send from the same account, so they share every number here. The defaults are slow on purpose.</p>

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

                            <h5 class="card-title text-dark mt-4 mb-1">Who gets a request</h5>
                            <p class="text-secondary small mb-3">A batch uses these unless it has its own. Saving looks again at everyone already read: who fits now goes in line, who does not is left out.</p>

                            <div class="fbf-division-set">
                                <h6><i class="bx {{ $pageData['sources']['groups']['icon'] }} text-primary me-1"></i>{{ $pageData['sources']['groups']['label'] }}</h6>
                                <div class="form-check form-switch mb-3">
                                    <input type="checkbox" class="form-check-input" id="needPro" name="needPro" value="1" @checked($s['needPro'])>
                                    <label class="form-check-label text-dark" for="needPro">Professional accounts only</label>
                                    <small class="form-text d-block">Facebook's professional mode: "Profile · Digital creator", or followers shown under the name.</small>
                                </div>
                                <div class="row g-3">
                                    <div class="col-sm-4">
                                        <label class="form-label text-dark" for="minFollowers">Fewest followers</label>
                                        <input type="number" class="form-control" id="minFollowers" name="minFollowers" min="0" max="10000000" value="{{ $s['minFollowers'] }}" required>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label text-dark" for="minPostsWeek">Posts a week</label>
                                        <input type="number" class="form-control" id="minPostsWeek" name="minPostsWeek" min="0" max="50" step="0.5" value="{{ $s['minPostsWeek'] }}" required>
                                    </div>
                                    <div class="col-sm-4">
                                        <label class="form-label text-dark" for="scoreMin">AI score needed</label>
                                        <input type="number" class="form-control" id="scoreMin" name="scoreMin" min="0" max="100" value="{{ $s['scoreMin'] }}" required>
                                    </div>
                                </div>
                            </div>

                            <div class="fbf-division-set">
                                <h6><i class="bx {{ $pageData['sources']['friends']['icon'] }} text-primary me-1"></i>{{ $pageData['sources']['friends']['label'] }}</h6>
                                <div class="form-check form-switch mb-3">
                                    <input type="checkbox" class="form-check-input" id="fofNeedPro" name="fofNeedPro" value="1" @checked($s['fofNeedPro'])>
                                    <label class="form-check-label text-dark" for="fofNeedPro">Professional accounts only</label>
                                </div>
                                <div class="row g-3">
                                    <div class="col-sm-3 col-6">
                                        <label class="form-label text-dark" for="fofMinFollowers">Fewest followers</label>
                                        <input type="number" class="form-control" id="fofMinFollowers" name="fofMinFollowers" min="0" max="10000000" value="{{ $s['fofMinFollowers'] }}" required>
                                    </div>
                                    <div class="col-sm-3 col-6">
                                        <label class="form-label text-dark" for="fofMinFriends">or friends</label>
                                        <input type="number" class="form-control" id="fofMinFriends" name="fofMinFriends" min="0" max="5000" value="{{ $s['fofMinFriends'] }}" required>
                                    </div>
                                    <div class="col-sm-3 col-6">
                                        <label class="form-label text-dark" for="fofMinPostsWeek">Posts a week</label>
                                        <input type="number" class="form-control" id="fofMinPostsWeek" name="fofMinPostsWeek" min="0" max="50" step="0.5" value="{{ $s['fofMinPostsWeek'] }}" required>
                                    </div>
                                    <div class="col-sm-3 col-6">
                                        <label class="form-label text-dark" for="fofScoreMin">AI score needed</label>
                                        <input type="number" class="form-control" id="fofScoreMin" name="fofScoreMin" min="0" max="100" value="{{ $s['fofScoreMin'] }}" required>
                                    </div>
                                </div>
                                <small class="form-text d-block mt-2">Followers or friends: having one of the two is enough. The AI score says how close their work, interests and posts are to the batch's topics.</small>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-sm-4">
                                    <label class="form-label text-dark" for="activeWeeks">Posts counted over (weeks)</label>
                                    <input type="number" class="form-control" id="activeWeeks" name="activeWeeks" min="1" max="12" value="{{ $s['activeWeeks'] }}" required>
                                </div>
                                <div class="col-sm-8 d-flex align-items-end">
                                    <small class="form-text">8 weeks is about two months: "1 post a week" then means 8 posts or more in that time. A number set to 0 is not asked for. Friend requests on Facebook carry no note, so none is sent.</small>
                                </div>
                            </div>

                            <h6>Reading Facebook a day</h6>
                            <div class="row g-3 mb-2">
                                <div class="col-sm-3 col-6">
                                    <label class="form-label text-dark" for="scansPerDay">Groups read</label>
                                    <input type="number" class="form-control" id="scansPerDay" name="scansPerDay" min="1" max="6" value="{{ $s['scansPerDay'] }}" required>
                                </div>
                                <div class="col-sm-3 col-6">
                                    <label class="form-label text-dark" for="listsPerDay">Friends' lists read</label>
                                    <input type="number" class="form-control" id="listsPerDay" name="listsPerDay" min="1" max="6" value="{{ $s['listsPerDay'] }}" required>
                                </div>
                                <div class="col-sm-3 col-6">
                                    <label class="form-label text-dark" for="looksPerDay">Profiles read</label>
                                    <input type="number" class="form-control" id="looksPerDay" name="looksPerDay" min="5" max="60" value="{{ $s['looksPerDay'] }}" required>
                                </div>
                                <div class="col-sm-3 col-6">
                                    <label class="form-label text-dark" for="checksPerDay">Requests checked</label>
                                    <input type="number" class="form-control" id="checksPerDay" name="checksPerDay" min="5" max="60" value="{{ $s['checksPerDay'] }}" required>
                                </div>
                            </div>
                            <small class="form-text d-block mb-3">Profiles and checks are shared by both divisions, in turn. Only as many profiles are read as the requests need; checks include cancelling.</small>

                            <button type="submit" class="btn btn-primary" id="fbfSave"><i class="bx bx-save me-1"></i>Save</button>
                        </div>
                    </form>
                </div>

                <div class="col-xl-5">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-1">Batches</h5>
                            <p class="text-secondary small mb-3">Which groups to search, which topics, who to look for and the goal are set on each batch, not here.
                                The groups come from the ones each company joined in <a href="{{ route('studio-groups.index') }}">Studio &gt; Groups</a>.
                                The pace on this page is shared by every batch of both divisions: Facebook watches the account, not the batch.</p>
                            <a href="{{ route('fb-friends.index') }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-layer me-1"></i>Go to the batches</a>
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

    $('#fbfSettings').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#fbfSave');
        busy($b, true, 'Saving');
        post(U.settingsSave, $(this).serialize()).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            toastr.success(res.message);
            const s = res.data.settings;
            Object.keys(s).forEach(function (k) { const $f = $('#' + k); if (!$f.length) { return; } if (typeof s[k] === 'boolean') { $f.prop('checked', s[k]); } else { $f.val(s[k]); } });
        }).fail(function (xhr) { fail(xhr, 'Could not save the settings.'); })
            .always(function () { busy($b, false); });
    });

})();
</script>
@endif
@endsection
