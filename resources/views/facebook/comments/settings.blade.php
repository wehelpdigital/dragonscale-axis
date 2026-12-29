@extends('layouts.master')

@section('title') Comments manager settings @endsection

@section('css')
@include('facebook.comments._styles')
<style>
    .fbc-set h5 { font-size: 15px; }
    .fbc-set .form-text { color: var(--fbc-ink2); }
    .fbc-set .input-group-text { min-width: 64px; justify-content: center; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Comments manager settings @endslot
    @endcomponent

    <div class="fbc">
        @include('facebook.comments._top')

        @if ($installed)
            @php $s = $settings; @endphp
            <form id="fbcSettings" class="fbc-set" novalidate>
                <div class="row g-3">
                    <div class="col-xl-6">
                        <div class="card h-100">
                            <div class="card-body">
                                <h5 class="card-title text-dark mb-3"><i class="bx bx-time-five text-primary me-1"></i>When it works</h5>
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="dayStart">From</label>
                                        <select class="form-select" id="dayStart" name="dayStart">
                                            @for ($h = 5; $h <= 20; $h++)<option value="{{ $h }}" @selected($s['dayStart'] === $h)>{{ date('g A', mktime($h, 0)) }}</option>@endfor
                                        </select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="dayEnd">Until</label>
                                        <select class="form-select" id="dayEnd" name="dayEnd">
                                            @for ($h = 8; $h <= 24; $h++)<option value="{{ $h }}" @selected($s['dayEnd'] === $h)>{{ $h === 24 ? 'Midnight' : date('g A', mktime($h, 0)) }}</option>@endfor
                                        </select>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label text-dark" for="readEvery">Read the comments about every</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="readEvery" name="readEvery" min="15" max="360" value="{{ $s['readEvery'] }}">
                                            <span class="input-group-text">minutes</span>
                                        </div>
                                        <div class="form-text">Each read comes a little earlier or later at random. Manila time; nothing is read or written outside these hours, except a read you ask for.</div>
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" role="switch" id="aiPace" name="aiPace" value="1" @checked($s['aiPace'])>
                                            <label class="form-check-label text-dark" for="aiPace">The AI plans each day's pace</label>
                                        </div>
                                        <div class="form-text">Each morning it looks at the last 7 days of everything the extension did on this account (replies, invites, group shares, friend requests, Marketplace messages, any limit from Facebook) and picks today's numbers and spells, never above the ones here. Off: the rules plan it.@unless ($ai) <b>No AI key yet:</b> the rules plan it until one is added in Studio &gt; Settings.@endunless</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-6">
                        <div class="card h-100">
                            <div class="card-body">
                                <h5 class="card-title text-dark mb-3"><i class="bx bx-message-square-dots text-primary me-1"></i>Replies</h5>
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="repliesPerDay">At most a day</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="repliesPerDay" name="repliesPerDay" min="1" max="{{ $hard['replies'] }}" value="{{ $s['repliesPerDay'] }}">
                                            <span class="input-group-text">replies</span>
                                        </div>
                                        <div class="form-text">Up to {{ $hard['replies'] }}.</div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="perHour">At most an hour</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="perHour" name="perHour" min="1" max="{{ $hard['perHour'] }}" value="{{ $s['perHour'] }}">
                                            <span class="input-group-text">replies</span>
                                        </div>
                                        <div class="form-text">Up to {{ $hard['perHour'] }}.</div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="gapMin">Between two, at least</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="gapMin" name="gapMin" min="2" max="120" value="{{ $s['gapMin'] }}">
                                            <span class="input-group-text">minutes</span>
                                        </div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="gapMax">and at most</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="gapMax" name="gapMax" min="3" max="240" value="{{ $s['gapMax'] }}">
                                            <span class="input-group-text">minutes</span>
                                        </div>
                                    </div>
                                    <div class="col-12"><div class="form-text mt-0">Each gap is picked at random between the two, and now and then a longer break is taken, the way a person stops and comes back.</div></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-6">
                        <div class="card h-100">
                            <div class="card-body">
                                <h5 class="card-title text-dark mb-2"><i class="bx bx-brain text-primary me-1"></i>What the AI should know</h5>
                                <label class="form-label text-dark" for="about">About you, what you offer, what never to say</label>
                                <textarea class="form-control" id="about" name="about" rows="7" maxlength="2000" placeholder="e.g. I build websites and teach AI for marketing. If someone asks for my rates, ask them to message me. Never promise a date.">{{ $s['about'] }}</textarea>
                                <div class="form-text">Read by the AI before every reply. How you write is learned from <a href="{{ route('studio-writing.index') }}">Studio &gt; My writing</a>: every reply you change or write yourself is kept there.</div>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-6">
                        <div class="card h-100">
                            <div class="card-body">
                                <h5 class="card-title text-dark mb-3"><i class="bx bx-user-plus text-primary me-1"></i>Invite people</h5>
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="invitesPerDay">Invites a day, at most</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="invitesPerDay" name="invitesPerDay" min="1" max="{{ $hard['invites'] }}" value="{{ $s['invitesPerDay'] }}">
                                            <span class="input-group-text">people</span>
                                        </div>
                                        <div class="form-text">Up to {{ $hard['invites'] }}.</div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="perVisit">A visit, at most</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="perVisit" name="perVisit" min="1" max="10" value="{{ $s['perVisit'] }}">
                                            <span class="input-group-text">people</span>
                                        </div>
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" role="switch" id="addFriends" name="addFriends" value="1" @checked($s['addFriends'])>
                                            <label class="form-check-label text-dark" for="addFriends">Also send friend requests there</label>
                                        </div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark" for="friendsPerDay">Friend requests a day, at most</label>
                                        <div class="input-group">
                                            <input type="number" class="form-control" id="friendsPerDay" name="friendsPerDay" min="0" max="{{ $hard['friends'] }}" value="{{ $s['friendsPerDay'] }}">
                                            <span class="input-group-text">people</span>
                                        </div>
                                        <div class="form-text">Up to {{ $hard['friends'] }}. They count in the friend finder's day too, so both together stay within its daily number.</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card mt-3">
                    <div class="card-body d-flex flex-wrap align-items-center gap-3">
                        <p class="text-secondary small mb-0 flex-grow-1"><i class="bx bx-info-circle me-1"></i>Slow, human-looking numbers lower the risk of Facebook limiting the account, but no pace removes it. A limit or security message from Facebook stops the replies and invites for two to four days by itself.</p>
                        <button type="submit" class="btn btn-primary" id="fbcSave"><i class="bx bx-save me-1"></i>Save</button>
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
@include('facebook.comments._helpers')
    const $f = $('#fbcSettings');
    const friends = () => $('#friendsPerDay').prop('disabled', !$('#addFriends').prop('checked'));
    $('#addFriends').on('change', friends);
    friends();

    $f.on('submit', function (e) {
        e.preventDefault();
        const data = {};
        ['dayStart', 'dayEnd', 'readEvery', 'repliesPerDay', 'gapMin', 'gapMax', 'perHour', 'about', 'invitesPerDay', 'perVisit', 'friendsPerDay'].forEach((k) => { data[k] = $('#' + k).val(); });
        data.aiPace = $('#aiPace').prop('checked') ? 1 : 0;
        data.addFriends = $('#addFriends').prop('checked') ? 1 : 0;
        const $btn = $('#fbcSave');
        busy($btn, true, 'Saving');
        post(U.settingsSave, data).done((r) => toastr.success(r.message)).fail((x) => fail(x, 'The settings could not be saved')).always(() => busy($btn, false));
    });
});
</script>
@endif
@endsection
