@extends('layouts.master')

@section('title') Group finder · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-group-finder.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'installed' => $installed,
        'routes' => $routes,
        'picked' => $picked,
        'limits' => $limits,
        'defaults' => $defaults,
        'voice' => $share && $share->voice ? \Illuminate\Support\Str::limit($share->voice, 80) : '',
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
        'membership' => \App\Models\StudioFbGroup::MEMBERSHIP,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio-groups.index') }}">Facebook</a> @endslot
        @slot('title') Group finder @endslot
    @endcomponent

    <div id="studio" class="gf-page">
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>The Group finder is not installed on this server yet (php artisan migrate).</div>
        @else
            <div class="st-bar">
                <div id="gfAgent" class="d-flex flex-wrap align-items-center gap-2 small"><span class="text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span></div>
                <div id="gfToday" class="small text-secondary"></div>
                <div class="push d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-primary" data-new><i class="bx bx-plus me-1"></i>New batch</button>
                    <a class="btn btn-sm btn-light" href="{{ $routes['groups'] }}"><i class="bx bx-group me-1"></i>Groups</a>
                    <a class="btn btn-sm btn-light" href="{{ $routes['shareSettings'] }}"><i class="bx bx-extension me-1"></i>Extension &amp; sharing hours</a>
                </div>
            </div>

            <div class="card gf-intro">
                <div class="card-body">
                    <div class="d-flex gap-3">
                        <div class="gf-intro-ic" aria-hidden="true"><i class="bx bx-search-alt"></i></div>
                        <div class="small">
                            <p class="text-dark mb-1"><b>Find and join Facebook groups for a company, in batches.</b> Each batch is for one company, with its own search words and settings. The Sharer extension searches Facebook for the words in your own Chrome, joins the groups that fit with your personal Facebook, one at a time at random times in your sharing hours, and adds them to that company's list on the <a href="{{ $routes['groups'] }}">Groups</a> page. When a group asks questions before it lets you in, the AI answers them for you.</p>
                            <p class="text-secondary mb-0"><i class="bx bx-shield-quarter me-1"></i>Several batches can run at once; they take turns. All of them together join at most <b class="text-dark">{{ $limits['joinsMax'] }} groups</b> and search at most <b class="text-dark">{{ $limits['searchesMax'] }} times</b> a day, at least {{ $limits['gapMinutes'] }} minutes apart and never within {{ $limits['shareDistance'] }} minutes of a share. A request the group's admins have not accepted <b class="text-dark">{{ $limits['unjoinableDays'] }} days</b> later is marked <b class="text-dark">unjoinable</b>: it is never joined again or shared to.</p>
                        </div>
                    </div>
                    <div class="alert alert-warning text-dark small mt-3 mb-0" role="note">
                        <i class="bx bx-error-circle me-1"></i><b>Keep it low.</b> Facebook limits how many groups anyone joins and may restrict an account that joins many at once. <b>3 joins a day or fewer</b> for each batch is safer, fewer still for a newer account. When Facebook refuses a join, every batch stops for a day.
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-3 col-lg-4">
                    <div class="card h-100 mb-0">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-2"><i class="bx bx-list-ul me-1"></i>Batches</h5>
                            <div class="st-chips mb-2" id="gfBrands" role="group" aria-label="Show the batches of"></div>
                            <div id="gfList"><span class="small text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-9 col-lg-8">
                    <div id="gfDetail"></div>
                </div>
            </div>
        @endunless
    </div>

    @if ($installed)
        <div class="modal fade st-modal" id="gfModal" tabindex="-1" aria-labelledby="gfModalTitle">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <form class="modal-content" id="gfForm" autocomplete="off" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title" id="gfModalTitle"><i class="bx bx-search-alt me-2"></i><span data-title>New batch</span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id">
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label text-dark" for="gfName">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="gfName" name="name" maxlength="120" placeholder="e.g. Rice farming groups" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label text-dark" for="gfBrand">Company <span class="text-danger">*</span></label>
                                <select class="form-select" id="gfBrand" name="brandId">
                                    @foreach ($brands as $b)
                                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                                    @endforeach
                                </select>
                                <small class="text-body-secondary d-block">The groups it joins go on this company's list.</small>
                                <small class="text-body-secondary d-none" data-brand-locked>The company stays once the batch has started.</small>
                            </div>
                            <div class="col-md-3" data-new-only>
                                <label class="form-label text-dark" for="gfCopy">Settings from</label>
                                <select class="form-select" id="gfCopy" aria-describedby="gfCopyHint"></select>
                                <small class="text-body-secondary" id="gfCopyHint">Start from another batch's settings.</small>
                            </div>
                        </div>

                        <div class="gf-sec" data-new-only>
                            <h6 class="text-dark"><span class="gf-step">1</span>Search words</h6>
                            <textarea class="form-control" id="gfWords" name="words" rows="3" maxlength="3000" placeholder="One per line, or commas between them, e.g.&#10;rice farming Philippines&#10;organic farming&#10;agriculture Nueva Ecija"></textarea>
                            <small class="text-body-secondary">What the groups are about. Facebook's group search is run for each, at most {{ $limits['termsMax'] }} a batch. You can add or pause words later.</small>
                        </div>

                        <div class="gf-sec">
                            <h6 class="text-dark"><span class="gf-step" data-step="2">2</span>Which groups to join</h6>
                            <div class="row g-3">
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1">Members</label>
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">at least</span>
                                        <input type="number" class="form-control" name="minMembers" min="0" aria-label="At least this many members">
                                    </div>
                                    <div class="input-group input-group-sm mt-1">
                                        <span class="input-group-text">at most</span>
                                        <input type="number" class="form-control" name="maxMembers" min="1" placeholder="no limit" aria-label="At most this many members">
                                    </div>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1" for="gfPrivacy">Privacy</label>
                                    <select class="form-select form-select-sm" id="gfPrivacy" name="privacy">
                                        @foreach (['any' => 'Public and private', 'public' => 'Public groups only', 'private' => 'Private groups only'] as $k => $label)
                                            <option value="{{ $k }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <label class="form-label text-dark small mb-1 mt-2" for="gfPosts">Posts a week, at least</label>
                                    <input type="number" class="form-control form-control-sm" id="gfPosts" name="minPostsWeek" min="0" max="1000">
                                    <div class="form-text text-body-secondary">0: any. Skips quiet groups.</div>
                                </div>
                                <div class="col-lg-6">
                                    <label class="form-label text-dark small mb-1" for="gfSkip">Skip groups that mention</label>
                                    <textarea class="form-control form-control-sm" id="gfSkip" name="skipWords" rows="3" maxlength="500" placeholder="buy and sell, loan, casino"></textarea>
                                    <div class="form-text text-body-secondary">Commas between words. Checked in the name and description.</div>
                                </div>
                            </div>
                        </div>

                        <div class="gf-sec">
                            <h6 class="text-dark"><span class="gf-step" data-step="3">3</span>How fast</h6>
                            <div class="row g-3">
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1" for="gfDaily">Joins a day</label>
                                    <input type="number" class="form-control form-control-sm" id="gfDaily" name="dailyMax" min="1" max="10">
                                    <div class="form-text text-body-secondary">For this batch. 3 or fewer is safer.</div>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1" for="gfSearches">Searches a day</label>
                                    <input type="number" class="form-control form-control-sm" id="gfSearches" name="searchesPerDay" min="1" max="6">
                                    <div class="form-text text-body-secondary">One search word each.</div>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1">Minutes between its steps (random)</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" class="form-control" name="gapMin" min="20" max="600" aria-label="Shortest wait in minutes">
                                        <span class="input-group-text">to</span>
                                        <input type="number" class="form-control" name="gapMax" min="20" max="720" aria-label="Longest wait in minutes">
                                    </div>
                                    <div class="form-text text-body-secondary">Joins and searches alike.</div>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label text-dark small mb-1" for="gfRepeat">Search the words again</label>
                                    <select class="form-select form-select-sm" id="gfRepeat" name="repeatDays">
                                        @foreach ($limits['repeats'] as $days => $label)
                                            <option value="{{ $days }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <div class="form-text text-body-secondary">Facebook shows new groups over time.</div>
                                </div>
                            </div>
                        </div>

                        <div class="gf-sec">
                            <h6 class="text-dark"><span class="gf-step" data-step="4">4</span>The groups' questions</h6>
                            <label class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="answer" value="1">
                                <span class="form-check-label text-dark"><b>Let the AI answer join questions</b> <span class="text-secondary small">(off: groups that ask are skipped)</span></span>
                            </label>
                            <label class="form-label text-dark small mb-1" for="gfAbout">About me, for the answers</label>
                            <textarea class="form-control form-control-sm" id="gfAbout" name="about" rows="3" maxlength="2000"></textarea>
                            <div class="form-text text-body-secondary">The only facts the AI may use about you. It never invents others, and gives an email or phone number only if you write one here.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <small class="text-secondary me-auto" data-start-note>It runs inside your sharing hours, through the Sharer extension.</small>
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
<script>window.STUDIO_GROUP_FINDER = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-group-finder']])
@endsection
