@extends('layouts.master')

@section('title') Scheduler · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-scheduler.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $brandData = $brands->map(fn ($b) => [
        'id' => $b->id,
        'name' => $b->name,
        'hashtags' => $b->defaultHashtags,
        'color' => optional($b->theme)->colors['primary'] ?? '#556ee6',
        'icon' => $b->iconUrl(),
        'initials' => $b->initials(),
        'tile' => $b->tileColors(),
        'personal' => $b->isPersonal(),
        // 2026-12-09: only the company's own platforms (never X)
        'accounts' => $b->accounts->filter(fn ($a) => $b->usesPlatform($a->platform))->map(fn ($a) => [
            'id' => $a->id, 'platform' => $a->platform, 'name' => $a->displayName(), 'avatar' => $a->avatarUrl,
            'status' => $a->status, 'daysLeft' => $a->daysLeft(), 'error' => $a->lastError,
            // when the sign-in has to be done again (a post set after it would fail)
            'ends' => optional($a->signInEndsAt())->timezone('Asia/Manila')?->format('Y-m-d\TH:i'),
            'endsText' => optional($a->signInEndsAt())->timezone('Asia/Manila')?->format('M j, g:i A'),
        ])->values(),
    ])->values();
    $mediaData = $media->map->toLibrary()->values();
    $pageData = [
        'brands' => $brandData,
        'media' => $mediaData,
        'unexported' => $unexported,
        'platforms' => $platforms,
        'routes' => $routes,
        'textAi' => $textAi,
        'preMedia' => $preMedia?->id,
        'preMediaIds' => $preMediaIds ?? [],
        'preBrand' => $preBrand,
        'prePost' => $prePost ?? null,
        'preLibrary' => $preLibrary ?? null,
        'shares' => $shares,
        'shapes' => $shapes,
        'sizes' => $sizes,
        'designs' => $designs ?? [],
        'fileFor' => $fileFor ?? [],
        'now' => now('Asia/Manila')->addMinutes(30)->format('Y-m-d\TH:i'),
        'statuses' => \App\Models\StudioPost::STATUSES,
        'colors' => $colors,
    ];
    $statusBadge = fn ($s, $map) => '<span class="badge ' . ($map[$s][1] ?? 'bg-secondary') . '">' . e($map[$s][0] ?? $s) . '</span>';
    // 2026-12-15: a place's / company's colours as CSS variables (StudioColors; studio-scheduler.css reads them)
    $placeVars = fn ($k) => ($p = $colors['places'][$k] ?? $colors['places']['none'])
        ? '--p-fill:' . $p['fill'] . ';--p-ink:' . $p['ink'] . ';--p-line:' . $p['line'] . ';--p-line-dk:' . $p['lineDark'] : '';
    $companyVars = fn ($id) => ($c = ((array) $colors['companies'])[$id] ?? null)
        ? '--c-fill:' . $c['fill'] . ';--c-ink:' . $c['ink'] . ';--c-line:' . $c['line'] . ';--c-line-dk:' . $c['lineDark'] : '';
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Scheduler @endslot
    @endcomponent

    <div id="studio">
        <div class="st-bar">
            <div class="st-chips" id="schBrands">
                <button type="button" class="st-chip is-on" data-brand="">All companies</button>
                @foreach ($brands as $b)
                    <button type="button" class="st-chip" data-brand="{{ $b->id }}"><span class="sch-co-dot me-1" style="{{ $companyVars($b->id) }}" aria-hidden="true"></span>{{ $b->name }}</button>
                @endforeach
            </div>
            <div class="push d-flex gap-2">
                <a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-light"><i class="bx bx-git-repo-forked me-1"></i>Flows</a>
                <a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-light"><i class="bx bx-link me-1"></i>Accounts</a>
                <button type="button" class="btn btn-sm btn-primary" id="schNew"><i class="bx bx-plus me-1"></i>New post</button>
            </div>
        </div>

        @if ($brands->every(fn ($b) => $b->accounts->isEmpty()))
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>No social accounts are connected yet. Connect each company's accounts in <a href="{{ route('studio-settings.index') }}">Studio &gt; Settings</a>, then schedule here.</div>
        @endif

        @foreach ($extensionNotes ?? [] as $note)
            <div class="alert alert-warning text-dark d-flex align-items-center gap-2"><i class="bx bx-extension fs-5"></i><span class="flex-fill">{{ $note }}</span><a href="{{ route('studio-settings.index') }}#share" class="btn btn-sm btn-dark">Settings</a></div>
        @endforeach
        @if ($waitingShares > 0)
            <div class="alert alert-warning text-dark d-flex align-items-center gap-2"><i class="bx bx-check-shield fs-5"></i><span class="flex-fill">{{ $waitingShares }} {{ $waitingShares === 1 ? 'share' : 'shares' }} to your Facebook profile or groups {{ $waitingShares === 1 ? 'waits' : 'wait' }} for you. Where each post went, and what still needs your OK, is in Flows.</span><a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-dark"><i class="bx bx-git-branch me-1"></i>Open Flows</a></div>
        @endif

        <div class="row">
            <div class="col-xl-8">
                <div class="card"><div class="card-body">
                    {{-- 2026-12-15: what the colours and the greyed days mean; "Colour by" swaps fill and stripe (studio-scheduler.js) --}}
                    <div class="sch-legend" id="schLegend">
                        <div class="sch-lg-top">
                            <div class="sch-lg-row" aria-label="What the days show">
                                <span class="sch-lg-h">Days</span>
                                <span class="sch-db is-open"><i class="bx bx-time-five" aria-hidden="true"></i><span>3 to go</span></span>
                                <span class="sch-db is-attn"><i class="bx bx-error-circle" aria-hidden="true"></i><span>1 needs you</span></span>
                                <span class="sch-db is-done"><i class="bx bx-check-circle" aria-hidden="true"></i><span>All done</span></span>
                                <small class="text-secondary">a done day is greyed out</small>
                            </div>
                            <div class="sch-by" role="group" aria-label="Colour the posts by">
                                <span class="sch-lg-h">Colour by</span>
                                <button type="button" data-by="platform" aria-pressed="true">Platform</button>
                                <button type="button" data-by="company" aria-pressed="false">Company</button>
                            </div>
                        </div>
                        <div class="sch-lg-row" aria-label="Platforms">
                            <span class="sch-lg-h">Platforms</span>
                            @foreach ($colors['places'] as $key => $pl)
                                <span class="sch-sw is-pl" data-place="{{ $key }}" style="{{ $placeVars($key) }}" @if ($pl['off'] || $key === 'none') hidden data-only-used @endif><span class="sw" aria-hidden="true"><i class="bx {{ $pl['icon'] }}"></i></span>{{ $pl['label'] }}</span>
                            @endforeach
                        </div>
                        <div class="sch-lg-row" aria-label="Companies">
                            <span class="sch-lg-h">Companies</span>
                            @foreach ($brands as $b)
                                <span class="sch-sw is-co" style="{{ $companyVars($b->id) }}"><span class="sw" aria-hidden="true">{{ $b->initials() }}</span>{{ $b->name }}</span>
                            @endforeach
                        </div>
                        <small class="sch-by-note text-secondary" id="schByNote">Each post is filled with its platform's colour; the stripe on its left edge is its company.</small>
                        <div class="sch-cal-err text-danger small" id="schCalErr" role="alert"></div>
                    </div>
                    <div id="schCalendar" class="sch-by-platform"></div>
                </div></div>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-list-ul me-1"></i>Posts</h5>
                        <div id="schList">
                            @forelse ($posts as $p)
                                @php
                                    $th = $thumbs[$p->id] ?? ['thumb' => null, 'kind' => 'text', 'more' => 0];
                                    $with = $p->groupKey && isset($groupNames[$p->groupKey]) ? collect($groupNames[$p->groupKey])->except($p->id)->values() : collect();
                                @endphp
                                <div class="st-post" data-post="{{ $p->id }}" data-brand="{{ $p->brandId }}" role="button">
                                    <div class="pic">
                                        @if ($th['thumb'])<img src="{{ $th['thumb'] }}" alt="">@else<i class="bx {{ $th['kind'] === 'video' ? 'bx-video' : ($th['kind'] === 'text' ? 'bx-text' : 'bx-image') }}" @if ($th['kind'] === 'text') title="Words only" @endif></i>@endif
                                        @if ($th['more'] > 0)<span class="more">+{{ $th['more'] }}</span>@endif
                                    </div>
                                    <div class="txt">
                                        <b>{{ $p->excerpt(60) }}</b>
                                        <small class="text-secondary d-block"><span class="sch-co-dot me-1" style="{{ $companyVars($p->brandId) }}" aria-hidden="true"></span>{{ optional($p->brand)->name }} · {{ $p->scheduledAt ? $p->scheduledAt->format('M j, g:i A') : 'No time yet' }}</small>
                                        @if ($with->isNotEmpty())<span class="grp"><i class="bx bx-link-alt me-1"></i>With {{ $with->implode(', ') }}</span>@endif
                                        {!! $statusBadge($p->status, \App\Models\StudioPost::STATUSES) !!}
                                        @if ($p->autoTime && in_array($p->status, ['scheduled', 'draft'], true))<span class="sc2-ai-badge" title="The AI picked this time; it may move to a better one"><i class="bx bx-bot"></i>AI time</span>@endif
                                        <div>
                                            @foreach ($p->targets as $t)
                                                <span class="tg" title="{{ \App\Models\StudioPostTarget::STATUSES[$t->status][0] ?? $t->status }}{{ $t->lastError ? ': ' . $t->lastError : '' }}">
                                                    <i class="bx {{ config('studio.platforms.' . $t->platform . '.icon') }} sch-pl-ic" style="{{ $placeVars($t->platform) }}"></i>
                                                    <i class="bx {{ ['published' => 'bx-check text-success', 'failed' => 'bx-x text-danger', 'processing' => 'bx-loader-alt bx-spin', 'publishing' => 'bx-loader-alt bx-spin'][$t->status] ?? 'bx-time-five text-secondary' }}"></i>
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @empty
                                <div class="st-empty"><i class="bx bx-calendar"></i><p class="text-dark mb-1">No posts yet.</p><small class="text-secondary">Press "New post", or export a video in the editor and press "Schedule this post".</small></div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- The composer (2026-12-14): six steps; studio-scheduler.js builds each one --}}
    <div class="modal fade st-modal sc-modal sc2" id="schModal" tabindex="-1" data-bs-backdrop="static" aria-labelledby="schModalTitle">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="sc-head">
                        <span class="sc-head-ic"><i class="bx bx-calendar-plus"></i></span>
                        <div>
                            <h5 class="modal-title text-dark mb-0" id="schModalTitle">New post</h5>
                            <small class="text-secondary" id="schModalSub">Where it goes, what it shows, what it says, and when.</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <nav class="sc2-steps" id="schSteps" aria-label="Steps"></nav>
                <div class="modal-body">
                    <section class="sc2-sec" data-sec="1" aria-label="Where to post">
                        <h6 class="sc2-h">Where to post</h6>
                        <p class="sc2-lead">Tick every account it goes to, of any company. Each company gets its own post, made together.</p>
                        <div id="schAccounts"></div>
                    </section>
                    <section class="sc2-sec" data-sec="2" aria-label="Where it gets shared" hidden>
                        <h6 class="sc2-h">Where it gets shared</h6>
                        <p class="sc2-lead">After a Facebook Page post goes out, the Sharer extension in your Chrome can share it to your own Facebook profile and to Facebook groups.</p>
                        <div id="schShares"></div>
                    </section>
                    <section class="sc2-sec" data-sec="3" aria-label="Files" hidden>
                        <h6 class="sc2-h">Photos or video</h6>
                        <p class="sc2-lead">None (words only), one video, or several photos. Drag the photos into the order they show.</p>
                        <div id="schLibNote"></div>
                        <div class="sc2-tray" id="schTray"></div>
                        <div class="sc2-fits" id="schFits"></div>
                        <div class="sc2-libbar">
                            <div class="sc-seg" id="schKind" role="group" aria-label="Show">
                                <button type="button" class="is-on" data-kind="">All</button>
                                <button type="button" data-kind="video"><i class="bx bx-video"></i> Videos</button>
                                <button type="button" data-kind="image"><i class="bx bx-image"></i> Photos</button>
                            </div>
                            <div class="sc-search"><i class="bx bx-search"></i><input type="search" class="form-control form-control-sm" id="schMediaQ" placeholder="Search" aria-label="Search the library"></div>
                            <label class="btn btn-sm btn-outline-primary mb-0" for="schUpload"><i class="bx bx-upload me-1"></i>Upload</label>
                            <input type="file" id="schUpload" accept="image/*,video/*" multiple hidden>
                            <span class="sc2-prog" id="schUpProg"></span>
                        </div>
                        <div class="sc-grid" id="schPick"></div>
                    </section>
                    <section class="sc2-sec" data-sec="4" aria-label="Finish for each platform" hidden>
                        <h6 class="sc2-h">Finish for each platform</h6>
                        <p class="sc2-lead">Each platform can have its photos in its own shape. Drag a photo to move it in the frame, zoom to crop. What you see is what is posted.</p>
                        <div class="sc2-tabs" id="schFinTabs" role="tablist"></div>
                        <div id="schFin"></div>
                    </section>
                    <section class="sc2-sec" data-sec="5" aria-label="Words" hidden>
                        <div class="sc2-words">
                            <div>
                                <h6 class="sc2-h">Caption</h6>
                                <p class="sc2-lead">Goes to every account, unless one has its own below.</p>
                                <div class="sc-cap">
                                    <label for="schCaption" class="visually-hidden">Caption</label>
                                    <textarea class="form-control" id="schCaption" rows="7" placeholder="What do you want to say?"></textarea>
                                    <div class="sc-cap-bar">
                                        <button type="button" class="btn btn-sm btn-light" id="schTags" title="Add the company's usual hashtags"><i class="bx bx-hash"></i> Hashtags</button>
                                        <button type="button" class="btn btn-sm btn-light" id="schCredits" hidden title="Music credits this video's tracks ask for"><i class="bx bx-music"></i> Music credit</button>
                                        <span class="st-count ms-auto" id="schCount"></span>
                                    </div>
                                </div>
                                <div class="sc-field mt-2"><i class="bx bx-purchase-tag-alt"></i><input type="text" class="form-control form-control-sm" id="schTitle" maxlength="150" placeholder="Internal name (only you see it, optional)" aria-label="Internal name"></div>
                                <div class="sc2-sub">Each account</div>
                                <div id="schTargets"></div>
                            </div>
                            <div>
                                @if ($textAi)
                                    <div class="sc2-ai" id="schAi">
                                        <h6><i class="bx bx-bot text-primary"></i>Write with AI</h6>
                                        <label for="schAiPrompt">What is the post about?</label>
                                        <textarea class="form-control" id="schAiPrompt" rows="4" maxlength="1500" placeholder="e.g. Our free webinar on Saturday about saving money with AI tools. Friendly, short."></textarea>
                                        <div class="acts"><select class="form-select form-select-sm w-auto" id="schAiBrand" aria-label="In the voice of" hidden></select><button type="button" class="btn btn-sm btn-primary" id="schAiGo"><i class="bx bx-bot me-1"></i>Write it</button><small class="text-secondary">Your words stay here, so you can change them and write again.</small></div>
                                        <div id="schAiOut" hidden>
                                            <label for="schAiResult" class="mt-3">What the AI wrote (you can change it)</label>
                                            <textarea class="form-control" id="schAiResult" rows="8"></textarea>
                                            <div class="acts">
                                                <select class="form-select form-select-sm w-auto" id="schAiFor" aria-label="Put it in"></select>
                                                <button type="button" class="btn btn-sm btn-success" id="schAiUse"><i class="bx bx-check me-1"></i>Use this</button>
                                                <button type="button" class="btn btn-sm btn-light" id="schAiAgain"><i class="bx bx-refresh me-1"></i>Write again</button>
                                            </div>
                                        </div>
                                    </div>
                                @else
                                    <div class="sc2-ai"><h6><i class="bx bx-bot text-primary"></i>Write with AI</h6><p class="text-dark small mb-0">Add an AI key in <a href="{{ route('studio-settings.index') }}">Studio &gt; Settings</a> to have captions written for you.</p></div>
                                @endif
                            </div>
                        </div>
                    </section>
                    <section class="sc2-sec" data-sec="6" aria-label="When" hidden>
                        <h6 class="sc2-h">When</h6>
                        <p class="sc2-lead">Philippine time.</p>
                        <div class="sc-when" role="radiogroup" aria-label="When">
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenLater" value="later" checked>
                            <label for="schWhenLater"><i class="bx bx-time-five"></i><b>Schedule</b><small>Pick a day and time</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenAuto" value="auto">
                            <label for="schWhenAuto"><i class="bx bx-bot"></i><b>Best time (AI picks)</b><small>Each account at its own best time</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenNow" value="now">
                            <label for="schWhenNow"><i class="bx bx-send"></i><b>Post now</b><small>Goes out in a minute</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenDraft" value="draft">
                            <label for="schWhenDraft"><i class="bx bx-save"></i><b>Draft</b><small>Keep it for later</small></label>
                        </div>
                        <div class="mt-3" id="schAtRow">
                            <div class="sc-field" style="max-width:20rem"><i class="bx bx-calendar"></i><input type="datetime-local" class="form-control" id="schAt" aria-label="Date and time"></div>
                        </div>
                        <div id="schAutoRow" hidden>
                            <div class="sc2-banner mt-3"><i class="bx bx-bot"></i><div>The AI looks at when each account's past posts did best and picks a time for each. After posts go out, the times of posts still waiting can move to better ones (never into the past, never within two hours of going out).</div></div>
                            <div class="d-flex align-items-center gap-2"><button type="button" class="btn btn-sm btn-outline-primary" id="schPickAgain"><i class="bx bx-refresh me-1"></i>Pick again</button><small class="text-secondary" id="schPickNote"></small></div>
                            <div class="sc2-picks" id="schPicks"></div>
                        </div>
                        <div class="sc2-review" id="schReview"></div>
                    </section>
                </div>
                <div class="modal-footer sc-foot">
                    <div class="sc-sum me-auto">
                        <div id="schSum" class="text-dark"></div>
                        <div class="text-danger small" id="schErr" role="alert"></div>
                    </div>
                    <button type="button" class="btn btn-light" id="schBack"><i class="bx bx-chevron-left me-1"></i>Back</button>
                    <button type="button" class="btn btn-outline-primary" id="schNext">Next<i class="bx bx-chevron-right ms-1"></i></button>
                    <button type="button" class="btn btn-primary" id="schSave"><i class="bx bx-check me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    {{-- A post's details --}}
    <div class="modal fade st-modal" id="schShow" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-detail me-2"></i>Post</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="schShowBody"></div>
                <div class="modal-footer flex-wrap" id="schShowActs"></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/fullcalendar/index.global.min.js') }}"></script>
<script>window.STUDIO_SCHED = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-scheduler']])
@endsection
