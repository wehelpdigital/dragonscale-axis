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
    $('#fbmSettings').on('submit', function (e) {
        e.preventDefault();
        const $b = $('#fbmSave');
        busy($b, true, 'Saving');
        post(U.settingsSave, $(this).serialize()).done((res) => toastr.success(res.message)).fail((xhr) => fail(xhr, 'Could not save the settings.')).always(() => busy($b, false));
    });
});
</script>
@endif
@endsection
