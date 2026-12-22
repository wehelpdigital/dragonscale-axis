@extends('layouts.master')

@section('title') Group campaign · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-group-campaign.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'installed' => $installed,
        'routes' => $routes,
        'picked' => $picked,
        'limits' => $limits,
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
        'today' => \App\Services\Studio\StudioGroupCampaigns::now()->format('Y-m-d'),
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio-groups.index') }}">Facebook</a> @endslot
        @slot('title') Group campaign @endslot
    @endcomponent

    <div id="studio" class="gc-page">
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>Group campaigns are not installed on this server yet (php artisan migrate).</div>
        @else
            <div class="st-bar">
                <div id="gcAgent" class="d-flex flex-wrap align-items-center gap-2 small"><span class="text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span></div>
                <div id="gcToday" class="small text-secondary"></div>
                <div class="push d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-primary" id="gcNew"><i class="bx bx-plus me-1"></i>New campaign</button>
                    <a class="btn btn-sm btn-light" href="{{ $routes['groups'] }}"><i class="bx bx-group me-1"></i>FB Groups</a>
                    <a class="btn btn-sm btn-light" href="{{ $routes['shareSettings'] }}"><i class="bx bx-extension me-1"></i>Extension &amp; sharing hours</a>
                </div>
            </div>

            <div class="card gc-intro">
                <div class="card-body">
                    <div class="d-flex gap-3">
                        <div class="gc-intro-ic" aria-hidden="true"><i class="bx bx-target-lock"></i></div>
                        <div class="small">
                            <p class="text-dark mb-1"><b>Share one company's Page posts more often into a few groups.</b> Pick the groups yourself, or let their results so far pick the best ones. The Sharer extension shares the posts the same way as on the FB Groups page: the AI writes new words for each group, and each group gets each post once.</p>
                            <p class="text-secondary mb-0"><i class="bx bx-shield-quarter me-1"></i>While a campaign is <b class="text-dark">running or paused</b>, the regular group sharing on the FB Groups page is <b class="text-dark">off</b>, so the two never share at once. It comes back when the campaign ends. One campaign at a time.</p>
                        </div>
                    </div>
                    <div class="alert alert-warning text-dark small mt-3 mb-0" role="note">
                        <i class="bx bx-error-circle me-1"></i><b>Keep it low.</b> Facebook limits how often anyone posts in groups and may restrict an account that shares the same post to many groups. <b>3 to 5 shares a day</b> and <b>2 days or more</b> before the same group again are safer, fewer for a newer account. The sharing hours (<span data-hours>{{ ($share->dayStart ?? '08:00') }}–{{ ($share->dayEnd ?? '21:00') }}</span>) and the {{ $cfg['minGap'] ?? 60 }} minutes between any two shares still hold.
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-3 col-lg-4">
                    <div class="card h-100 mb-0">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-3"><i class="bx bx-list-ul me-1"></i>Campaigns</h5>
                            <div id="gcList"><span class="small text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-9 col-lg-8">
                    <div id="gcDetail"></div>
                </div>
            </div>
        @endunless
    </div>

    @if ($installed)
        {{-- 2026-12-23: what is behind a number (studio-group-campaign-report.js) --}}
        <div class="modal fade st-modal" id="gcWho" tabindex="-1" aria-labelledby="gcWhoTitle">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <div class="min-w-0">
                            <h5 class="modal-title" id="gcWhoTitle">Results</h5>
                            <small class="text-secondary d-block" id="gcWhoScope"></small>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" id="gcWhoBody"></div>
                    <div class="modal-footer">
                        <small class="text-secondary me-auto">Read by the Sharer extension with the numbers. Names and words are as Facebook showed them.</small>
                        <button type="button" class="btn btn-light" id="gcWhoRead" style="display: none;"><i class="bx bx-refresh me-1"></i>Read these again</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade st-modal" id="gcModal" tabindex="-1" aria-labelledby="gcModalTitle">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <form class="modal-content" id="gcForm" autocomplete="off" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title" id="gcModalTitle"><i class="bx bx-target-lock me-2"></i><span data-title>New group campaign</span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id">
                        <div class="row g-3">
                            <div class="col-md-7">
                                <label class="form-label text-dark" for="gcName">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="gcName" name="name" maxlength="120" placeholder="e.g. December sale in the farm groups" required>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label text-dark" for="gcBrand">Company <span class="text-danger">*</span></label>
                                <select class="form-select" id="gcBrand" name="brandId">
                                    @foreach ($brands as $b)
                                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                                    @endforeach
                                </select>
                                <small class="text-body-secondary d-none" data-brand-locked>The company stays once the campaign has started.</small>
                            </div>
                        </div>

                        <div class="gc-sec">
                            <h6 class="text-dark"><span class="gc-step">1</span>Which groups</h6>
                            <div class="st-chips mb-2" role="radiogroup" aria-label="How the groups are picked">
                                <label class="st-chip"><input type="radio" class="visually-hidden" name="groupMode" value="auto"> <i class="bx bx-trophy" aria-hidden="true"></i> The best by their results</label>
                                <label class="st-chip"><input type="radio" class="visually-hidden" name="groupMode" value="pick"> <i class="bx bx-check-square" aria-hidden="true"></i> I pick them</label>
                            </div>
                            <div data-when-group="auto">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <label class="text-dark small mb-0" for="gcAutoCount">Share to the best</label>
                                    <input type="number" class="form-control form-control-sm gc-num" id="gcAutoCount" name="autoCount" min="1" max="{{ $limits['autoMax'] }}" value="{{ $limits['autoDefault'] }}">
                                    <span class="text-dark small">groups, worked out again each day from their results.</span>
                                </div>
                                <small class="text-body-secondary d-block mb-2">"Always include" groups come first, then the top groups, mixed results, the groups being tested (one that had a post go up first), and groups with low interaction last. Paused, rested, "never" and not-joined groups are left out.</small>
                                <div id="gcAutoPreview" class="gc-preview"></div>
                            </div>
                            <div data-when-group="pick">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <input type="search" class="form-control form-control-sm gc-filter" id="gcGroupFilter" placeholder="Find a group" aria-label="Find a group">
                                    <button type="button" class="btn btn-sm btn-light" data-tick-best="5"><i class="bx bx-trophy me-1"></i>Tick the best 5</button>
                                    <button type="button" class="btn btn-sm btn-light" data-tick-none><i class="bx bx-x me-1"></i>Untick all</button>
                                    <span class="small text-dark ms-auto"><b data-group-count>0</b> ticked</span>
                                </div>
                                <div id="gcGroupPick" class="gc-pick"></div>
                            </div>
                        </div>

                        <div class="gc-sec">
                            <h6 class="text-dark"><span class="gc-step">2</span>Which posts</h6>
                            <div class="st-chips mb-2" role="radiogroup" aria-label="Which Page posts">
                                <label class="st-chip"><input type="radio" class="visually-hidden" name="postMode" value="newest"> <i class="bx bx-time-five" aria-hidden="true"></i> The newest Page posts</label>
                                <label class="st-chip"><input type="radio" class="visually-hidden" name="postMode" value="pick"> <i class="bx bx-check-square" aria-hidden="true"></i> I pick them</label>
                            </div>
                            <div data-when-post="newest">
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                    <label class="text-dark small mb-0" for="gcPostDays">The company's Facebook Page posts of the last</label>
                                    <input type="number" class="form-control form-control-sm gc-num" id="gcPostDays" name="postDays" min="1" max="{{ $limits['postDaysMax'] }}" value="{{ $limits['postDaysDefault'] }}">
                                    <span class="text-dark small">days, newest first. New posts join as they go up.</span>
                                </div>
                                <small class="text-body-secondary d-block">Posts you set to "No groups" in the Scheduler stay out.</small>
                            </div>
                            <div data-when-post="pick">
                                <small class="text-body-secondary d-block mb-2">The company's Facebook Page posts of the last {{ $limits['pickDays'] }} days. The first you pick goes first (the numbers show the order). At most {{ $limits['pickMax'] }}.</small>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <input type="search" class="form-control form-control-sm gc-filter" id="gcPostFilter" placeholder="Find a post" aria-label="Find a post">
                                    <button type="button" class="btn btn-sm btn-light" data-pick-none><i class="bx bx-x me-1"></i>Unpick all</button>
                                    <span class="small text-dark ms-auto"><b data-post-count>0</b> picked</span>
                                </div>
                                <div id="gcPostPick" class="gc-pick gc-posts"></div>
                            </div>
                        </div>

                        <div class="gc-sec">
                            <h6 class="text-dark"><span class="gc-step">3</span>How often</h6>
                            <div class="row g-3">
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small" for="gcDaily">Group shares a day</label>
                                    <input type="number" class="form-control" id="gcDaily" name="dailyMax" min="1" max="{{ $limits['dailyMax'] }}" value="{{ $limits['dailyDefault'] }}" required>
                                    <small class="text-body-secondary" data-daily-hint>3 to 5 is safer.</small>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small" for="gcGap">Days before the same group again</label>
                                    <input type="number" class="form-control" id="gcGap" name="gapDays" min="1" max="{{ $limits['gapMax'] }}" value="{{ $limits['gapDefault'] }}" required>
                                    <small class="text-body-secondary" data-gap-hint></small>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small" for="gcEnds">Ends on <span class="text-secondary">(optional)</span></label>
                                    <input type="date" class="form-control" id="gcEnds" name="endsOn" min="{{ $pageData['today'] }}">
                                    <small class="text-body-secondary">It ends by itself at the end of that day.</small>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <div class="gc-pace small text-dark" data-pace></div>
                                </div>
                            </div>
                        </div>

                        <div class="gc-sec">
                            <h6 class="text-dark"><span class="gc-step">4</span>A note for the AI <span class="text-secondary fw-normal small">(optional)</span></h6>
                            <textarea class="form-control" name="brief" rows="2" maxlength="{{ $limits['briefMax'] }}" placeholder="e.g. Mention the December sale and the free delivery in Metro Manila. Ask what they plant this season."></textarea>
                            <div class="d-flex justify-content-between">
                                <small class="text-body-secondary">The AI keeps it in mind when it writes the words for each group, with the group's own rules.</small>
                                <small class="text-secondary"><span data-brief-count>0</span>/{{ $limits['briefMax'] }}</small>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <small class="text-secondary me-auto" data-start-note>Starting turns the regular group sharing off until the campaign ends.</small>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-light" data-save="0"><i class="bx bx-save me-1"></i>Save</button>
                        <button type="submit" class="btn btn-primary" data-save="1"><i class="bx bx-play me-1"></i><span>Save &amp; start</span></button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@section('script')
<script>window.STUDIO_GROUP_CAMPAIGN = @json($pageData);</script>
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ \App\Services\Studio\StudioStorage::versioned('axis-charts/axis-charts.js') }}"></script>
@include('studio._scripts', ['files' => ['studio-group-campaign-report', 'studio-group-campaign']])
@endsection
