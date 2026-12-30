@extends('layouts.master')

@section('title') {{ $gameName }} Settings @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => false])
<style>
    #gs .moment { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: .8rem 1rem; height: 100%; }
    #gs .moment .form-check-label { font-weight: 600; }
</style>
@endsection

@php
    $moments = [
        'app_open' => ['bx-mobile', 'Every time the app opens', 'An "app open" ad as the game loads: on a fresh start (not the very first one ever), and when the player comes back to the app after a while (below).'],
        'run_start' => ['bx-run', 'Every run start', 'A full-screen ad just before the pre-story of a run.'],
        'death' => ['bx-ghost', 'Every time they get caught', 'A full-screen ad on the game-over screen, before they try again.'],
        'next_level' => ['bx-skip-next', 'Before the next level', 'A full-screen ad when they tap to go on after clearing a level.'],
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="gs">
        <div class="row">
            {{-- Ads --}}
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-1 text-dark"><i class="bx bx-tv me-1"></i>Ads</h4>
                        <p class="text-secondary small mb-3">{{ $gameName }} is free and earns from AdMob ads. The app reads these settings every time it starts, so a change here reaches players without a new version.
                            @if ($adsSavedAt)<span class="d-block mt-1">Last saved {{ $adsSavedAt->format('M j, Y g:i A') }}.</span>@endif</p>

                        @if ($testUnits)
                            <div class="alert alert-warning small">
                                <i class="bx bx-error me-1"></i><b>Test ads.</b> The ad units below are Google's sample units (or empty, so the app uses its built-in ones), which only ever show "Test Ad". Before the game is published, create the app and its two ad units in AdMob and put their ids here.
                            </div>
                        @endif

                        <form id="gsAdsForm" autocomplete="off">
                            <div class="alert alert-danger d-none" id="gsAdsError"></div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="adsEnabled" name="enabled" value="1" {{ $ads['enabled'] ? 'checked' : '' }}>
                                <label class="form-check-label text-dark fw-semibold" for="adsEnabled">Show ads (off = no ads anywhere in the game)</label>
                            </div>

                            <div class="row g-3 mb-3" id="gsMoments">
                                @foreach ($moments as $key => [$icon, $label, $help])
                                    <div class="col-md-6">
                                        <div class="moment">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" id="m_{{ $key }}" name="{{ $key }}" value="1" {{ $ads[$key] ? 'checked' : '' }}>
                                                <label class="form-check-label text-dark" for="m_{{ $key }}"><i class="bx {{ $icon }} me-1"></i>{{ $label }}</label>
                                            </div>
                                            <div class="sub mt-1">{{ $help }}</div>
                                            @php $s = $adStats[$key] ?? null; @endphp
                                            <div class="sub mt-1"><b class="text-dark">{{ number_format($s->shown ?? 0) }}</b> shown in the last 7 days<span>@if ($s && $s->failed) · {{ number_format($s->failed) }} could not show @endif</span></div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aGap">Least time between two ads (seconds)</label>
                                    <input type="number" class="form-control" id="aGap" name="min_gap_seconds" min="0" max="600" value="{{ $ads['min_gap_seconds'] }}">
                                    <div class="invalid-feedback"></div>
                                    <div class="form-text">Getting caught and starting again happen seconds apart: with 30, a player who retries straight away sees one ad, not two. 0 = an ad at every moment switched on.</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aHours">"App open" ad again after (hours away)</label>
                                    <input type="number" class="form-control" id="aHours" name="app_open_hours" min="0" max="72" value="{{ $ads['app_open_hours'] }}">
                                    <div class="invalid-feedback"></div>
                                    <div class="form-text">A fresh start shows one (except the very first time the app is ever opened, and only if the ad loads within 8 seconds). Coming back to the app shows one only after this many hours away (Google's guideline is 4). 0 = every time.</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aInter">Android interstitial ad unit</label>
                                    <input type="text" class="form-control mono" id="aInter" name="android_interstitial" value="{{ $ads['android_interstitial'] }}" placeholder="ca-app-pub-1234567890123456/1234567890" maxlength="80">
                                    <div class="invalid-feedback"></div>
                                    <div class="form-text">For run start, getting caught and the next level. Empty = the unit built into the app.</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aOpen">Android app open ad unit</label>
                                    <input type="text" class="form-control mono" id="aOpen" name="android_app_open" value="{{ $ads['android_app_open'] }}" placeholder="ca-app-pub-1234567890123456/1234567890" maxlength="80">
                                    <div class="invalid-feedback"></div>
                                    <div class="form-text">For the app opening. Empty = the unit built into the app.</div>
                                </div>
                            </div>
                            <p class="sub mt-3 mb-3">Never during a run, the tutorial or the practice run; players marked "No ads" on their page see none ({{ number_format($counts['adFree']) }} now). The AdMob <i>app</i> id is not set here: it is built into the app (TUPAD_ADMOB_APP_ID when the Android build is made).</p>
                            <button type="submit" class="btn btn-primary" id="gsSaveAds"><i class="bx bx-save me-1"></i>Save ads</button>
                        </form>
                    </div>
                </div>
            </div>

            {{-- The app's connection --}}
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-1 text-dark"><i class="bx bx-plug me-1"></i>The app's connection</h4>
                        <p class="text-secondary small mb-3">The app reports to AXIS itself: players, runs, ads, the cloud save and the leaderboard. Nothing to sync.</p>
                        <dl class="kv mb-0">
                            <dt>API address (built into the app)</dt>
                            <dd class="mono">{{ $api['url'] }}</dd>
                            <dt>Run signing key (TUPAD_API_KEY)</dt>
                            <dd>
                                @if ($api['keySet'])
                                    <span class="ok"><i class="bx bx-check-circle"></i> Set</span> <span class="sub">Runs must be signed by the app.</span>
                                @else
                                    <span class="bad"><i class="bx bx-error-circle"></i> Not set</span> <span class="sub">Runs are taken unsigned. Set the same key in the server's environment and in the app's build.</span>
                                @endif
                            </dd>
                            <dt>Google sign-in (TUPAD_GOOGLE_CLIENT_IDS)</dt>
                            <dd>
                                @if ($api['googleIds'])
                                    <span class="ok"><i class="bx bx-check-circle"></i> {{ $api['googleIds'] }} OAuth {{ \Illuminate\Support\Str::plural('client', $api['googleIds']) }}</span>
                                @else
                                    <span class="bad"><i class="bx bx-error-circle"></i> Not set</span> <span class="sub">"Sign in with Google" is turned off in the app until the game's OAuth client ids are in the server's environment.</span>
                                @endif
                            </dd>
                            <dt>Impossible score</dt>
                            <dd>More than {{ number_format($api['maxScorePerSecond']) }} points a second of running: kept, flagged, never ranked.</dd>
                        </dl>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-data me-1"></i>What AXIS keeps</h5>
                        <dl class="kv row mb-0">
                            <div class="col-6"><dt>Players</dt><dd>{{ number_format($counts['players']) }}</dd></div>
                            <div class="col-6"><dt>Cloud saves</dt><dd>{{ number_format($counts['saves']) }}</dd></div>
                            <div class="col-6"><dt>Runs</dt><dd>{{ number_format($counts['runs']) }}</dd></div>
                            <div class="col-6"><dt>Flagged runs</dt><dd>{{ number_format($counts['flagged']) }}</dd></div>
                        </dl>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('games.salpakan._script-helpers')

    const syncMoments = () => $('#gsMoments input').prop('disabled', !$('#adsEnabled').is(':checked'));
    $('#adsEnabled').on('change', syncMoments);
    syncMoments();

    $('#gsAdsForm').on('submit', function (e) {
        e.preventDefault();
        const $form = $(this);
        const $btn = $('#gsSaveAds');
        $form.find('.is-invalid').removeClass('is-invalid');
        $('#gsAdsError').addClass('d-none');
        const data = { _token: @json(csrf_token()) };
        $form.find('input[type=number], input[type=text]').each(function () { data[this.name] = $(this).val(); });
        $form.find('input[type=checkbox]').each(function () { data[this.name] = $(this).is(':checked') ? 1 : 0; });
        busy($btn, true, 'Saving');
        $.ajax({ url: @json(route('games-tupad-settings.ads')), type: 'POST', data: data })
            .done((r) => { toastr.success(r.message, 'Saved'); setTimeout(() => location.reload(), 900); })
            .fail((xhr) => {
                const errors = xhr.responseJSON?.errors || {};
                Object.keys(errors).forEach((field) => {
                    $form.find('[name="' + field + '"]').addClass('is-invalid').siblings('.invalid-feedback').text([].concat(errors[field])[0]);
                });
                $('#gsAdsError').removeClass('d-none').text(xhr.responseJSON?.message || 'The ads could not be saved.');
                fail(xhr, 'The ads could not be saved.');
            })
            .always(() => busy($btn, false));
    });
});
</script>
@endsection
