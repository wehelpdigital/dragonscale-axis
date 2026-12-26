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
            // 2026-12-26: posted by the Sharer extension (a TikTok account added through it; the Facebook profile and Reddit always)
            'via' => \App\Services\Studio\Platforms\StudioPlatforms::viaExtensionAccount($a) ? 'extension' : null,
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
        'preDraft' => $preDraft ?? null,
        'preNew' => $preNew ?? false,
        'preFailed' => $preFailed ?? false,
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
        ? '--q-fill:' . $p['fill'] . ';--q-ink:' . $p['ink'] . ';--p-line:' . $p['line'] . ';--p-line-dk:' . $p['lineDark'] : '';
    $companyVars = fn ($id) => ($c = ((array) $colors['companies'])[$id] ?? null)
        ? '--c-line:' . $c['line'] . ';--c-line-dk:' . $c['lineDark'] : '';
    // "All companies": a dot of every company's colour
    $coLines = collect((array) $colors['companies'])->pluck('line')->values();
    $allDot = $coLines->isEmpty() ? '' : 'background:conic-gradient(' . $coLines->map(fn ($c, $i) => $c . ' ' . round($i * 100 / $coLines->count(), 2) . '% ' . round(($i + 1) * 100 / $coLines->count(), 2) . '%')->implode(',') . ')';
    $noAccounts = $brands->every(fn ($b) => $b->accounts->isEmpty());
    $needN = $posts->count();
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Scheduler @endslot
    @endcomponent

    {{--
        2026-12-16 (the user: "the scheduler module looks too cluttered please fix and make it look better"):
        the notes in one quiet box; the calendar alone across the page with one toolbar (move, the view,
        the company, what waits for you, the colour key, New post); each post once per time on the
        calendar with its platforms as small coloured tiles, tinted in its company's colour.
    --}}
    <div id="studio">
        @if ($noAccounts || ! empty($extensionNotes) || $waitingShares > 0)
            <div class="sch-notes">
                @if ($noAccounts)
                    <div class="sch-note"><i class="bx bx-info-circle" aria-hidden="true"></i><span>No social accounts are connected yet. Connect each company's accounts in Studio &gt; Settings, then schedule here.</span><a href="{{ route('studio-settings.index') }}" class="btn btn-sm btn-light">Settings</a></div>
                @endif
                @foreach ($extensionNotes ?? [] as $note)
                    <div class="sch-note"><i class="bx bx-extension" aria-hidden="true"></i><span>{{ $note }}</span><a href="{{ route('studio-settings.index') }}#share" class="btn btn-sm btn-light">Settings</a></div>
                @endforeach
                @if ($waitingShares > 0)
                    <div class="sch-note"><i class="bx bx-check-shield" aria-hidden="true"></i><span>{{ $waitingShares }} {{ $waitingShares === 1 ? 'share' : 'shares' }} to your Facebook profile or groups {{ $waitingShares === 1 ? 'waits' : 'wait' }} for you. Where each post went, and what still needs your OK, is in Flows.</span><a href="{{ route('studio-flows.index') }}" class="btn btn-sm btn-light"><i class="bx bx-git-branch me-1"></i>Open Flows</a></div>
                @endif
            </div>
        @endif

        <div class="card sch-card"><div class="card-body">
            <div class="sch-tb">
                <div class="sch-tb-l">
                    <div class="btn-group" role="group" aria-label="Move the calendar">
                        <button type="button" class="btn btn-light btn-sm" id="schPrev" aria-label="Back"><i class="bx bx-chevron-left"></i></button>
                        <button type="button" class="btn btn-light btn-sm" id="schFwd" aria-label="Forward"><i class="bx bx-chevron-right"></i></button>
                    </div>
                    <button type="button" class="btn btn-light btn-sm" id="schToday">Today</button>
                    <h2 class="sch-title" id="schTitle" aria-live="polite"></h2>
                </div>
                <div class="sch-tb-r">
                    {{-- 2026-12-18: the drafts have their own page (Studio > Drafts) --}}
                    <a href="{{ route('studio-drafts.index') }}" class="btn btn-sm btn-light sch-drafts-btn" id="schDraftsBtn" title="Posts kept with Save to drafts, to finish later">
                        <i class="bx bx-save" aria-hidden="true"></i><span class="ms-1">Drafts</span>@if (($draftsCount ?? 0) > 0)<span class="sch-drafts-n">{{ $draftsCount }}</span>@endif
                    </a>
                    {{-- what waits for you: failed, partly published (the rest is on the calendar) --}}
                    <div class="dropdown" id="schNeedWrap" @if (! $needN) hidden @endif>
                        <button type="button" class="btn btn-sm sch-need-btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="schNeedBtn">
                            <i class="bx bx-error-circle" aria-hidden="true"></i><span id="schNeedLabel">{{ $needN }} {{ $needN === 1 ? 'needs' : 'need' }} you</span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end sch-need-menu" id="schList">
                            <div class="sch-menu-h">Failed, or partly posted</div>
                            @foreach ($posts as $p)
                                @php
                                    $th = $thumbs[$p->id] ?? ['thumb' => null, 'kind' => 'text', 'more' => 0];
                                    $with = $p->groupKey && isset($groupNames[$p->groupKey]) ? collect($groupNames[$p->groupKey])->except($p->id)->values() : collect();
                                @endphp
                                <button type="button" class="sch-need-row" data-post="{{ $p->id }}" data-brand="{{ $p->brandId }}" style="{{ $companyVars($p->brandId) }}">
                                    <span class="pic" aria-hidden="true">@if ($th['thumb'])<img src="{{ $th['thumb'] }}" alt="">@else<i class="bx {{ $th['kind'] === 'video' ? 'bx-video' : ($th['kind'] === 'text' ? 'bx-text' : ($th['kind'] === 'link' ? 'bx-link' : 'bx-image')) }}"></i>@endif</span>
                                    <span class="txt">
                                        <b>{{ $p->excerpt(60) }}</b>
                                        <small><span class="sch-co-dot" aria-hidden="true"></span>{{ optional($p->brand)->name }} · {{ $p->scheduledAt ? $p->scheduledAt->format('M j, g:i A') : 'No time yet' }}@if ($with->isNotEmpty()) · with {{ $with->implode(', ') }}@endif</small>
                                        <span class="pls">
                                            @foreach ($p->targets as $t)
                                                <span class="sch-pq @if ($t->status === 'failed') is-bad @endif" style="{{ $placeVars($t->platform) }}" title="{{ config('studio.platforms.' . $t->platform . '.label') }}: {{ \App\Models\StudioPostTarget::STATUSES[$t->status][0] ?? $t->status }}{{ $t->lastError ? ' (' . $t->lastError . ')' : '' }}"><i class="bx {{ config('studio.platforms.' . $t->platform . '.icon') }}"></i></span>
                                            @endforeach
                                        </span>
                                    </span>
                                    {!! $statusBadge($p->status, \App\Models\StudioPost::STATUSES) !!}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-light dropdown-toggle sch-co-btn" data-bs-toggle="dropdown" aria-expanded="false" id="schCoBtn" aria-label="Company shown">
                            <span class="sch-co-dot" id="schCoDot" style="{{ $allDot }}" data-all="{{ $allDot }}" aria-hidden="true"></span><span id="schCoName">All companies</span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end" id="schBrands">
                            <button type="button" class="dropdown-item is-on" data-brand="" aria-pressed="true"><span class="sch-co-dot" style="{{ $allDot }}" aria-hidden="true"></span>All companies</button>
                            @foreach ($brands as $b)
                                <button type="button" class="dropdown-item" data-brand="{{ $b->id }}" data-name="{{ $b->name }}" style="{{ $companyVars($b->id) }}" aria-pressed="false"><span class="sch-co-dot" aria-hidden="true"></span>{{ $b->name }}</button>
                            @endforeach
                        </div>
                    </div>

                    {{-- 2026-12-16 (the user: "have filters by default to hide failed or greyed out or done"): all three hidden on each visit --}}
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-light dropdown-toggle sch-show-btn is-filtering" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" id="schShowBtn" title="Hiding done, greyed out and failed posts">
                            <i class="bx bx-filter-alt" aria-hidden="true"></i><span class="t ms-1">Show</span><span class="sch-show-n" id="schShowN" hidden></span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end sch-show" id="schShowMenu">
                            <div class="sch-menu-h">Show on the calendar</div>
                            <label class="form-check form-switch"><input class="form-check-input" type="checkbox" data-show="posted"><span class="form-check-label text-dark">Done <small class="text-secondary">posted, shared, in the group</small></span></label>
                            <label class="form-check form-switch"><input class="form-check-input" type="checkbox" data-show="stopped"><span class="form-check-label text-dark">Greyed out <small class="text-secondary">canceled, skipped, declined</small></span></label>
                            <label class="form-check form-switch"><input class="form-check-input" type="checkbox" data-show="failed"><span class="form-check-label text-dark">Failed <small class="text-secondary">also listed under "need you"</small></span></label>
                            <small class="text-secondary d-block mt-2" id="schHiddenN" aria-live="polite"></small>
                        </div>
                    </div>

                    <div class="btn-group sch-views" role="group" aria-label="View">
                        <button type="button" class="btn btn-sm btn-light" data-view="dayGridMonth" aria-pressed="false">Month</button>
                        <button type="button" class="btn btn-sm btn-light" data-view="dayGridWeek" aria-pressed="false">Week</button>
                        <button type="button" class="btn btn-sm btn-light" data-view="listWeek" aria-pressed="false">List</button>
                    </div>

                    {{-- what the colours and the greyed days mean --}}
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-light sch-key-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="What the colours mean" aria-label="Colour key"><i class="bx bx-palette" aria-hidden="true"></i><span class="t ms-1">Key</span></button>
                        <div class="dropdown-menu dropdown-menu-end sch-key" id="schLegend">
                            <div class="sch-key-h">Companies <small>the post's tint and edge</small></div>
                            <div class="sch-key-g">
                                @foreach ($brands as $b)
                                    <span class="sch-key-co" style="{{ $companyVars($b->id) }}"><span class="sw" aria-hidden="true"></span>{{ $b->name }}</span>
                                @endforeach
                            </div>
                            <div class="sch-key-h">Platforms <small>the small tiles</small></div>
                            <div class="sch-key-g">
                                @foreach ($colors['places'] as $key => $pl)
                                    <span class="sch-key-pl" data-place="{{ $key }}" @if ($pl['off'] || $key === 'none') hidden data-only-used @endif><span class="sch-pq" style="{{ $placeVars($key) }}" aria-hidden="true"><i class="bx {{ $pl['icon'] }}"></i></span>{{ $pl['label'] }}</span>
                                @endforeach
                            </div>
                            <div class="sch-key-h">Days</div>
                            <div class="sch-key-days">
                                <span><span class="sw is-done" aria-hidden="true"></span><span class="sch-dm is-done"><i class="bx bx-check" aria-hidden="true"></i>All done</span> greyed out</span>
                                <span><span class="sw is-open" aria-hidden="true"></span>Still to go</span>
                                <span><span class="sch-dm is-attn"><i class="bx bx-error-circle" aria-hidden="true"></i>2 need you</span> something failed or waits for you</span>
                            </div>
                        </div>
                    </div>

                    <button type="button" class="btn btn-sm btn-primary" id="schNew"><i class="bx bx-plus me-1"></i>New<span class="d-none d-sm-inline"> post</span></button>
                </div>
            </div>
            <div class="sch-cal-err text-danger small" id="schCalErr" role="alert"></div>
            <div id="schCalendar"></div>
        </div></div>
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
                        <h6 class="sc2-h">Photos, video or a link</h6>
                        <p class="sc2-lead">Photos, videos or both together (drag them into the order they show), a link with its preview, or text only. A platform that cannot take them all together gets its own pick in the next step.</p>
                        <div id="schLibNote"></div>
                        {{-- 2026-12-18 (the user: "share a link or a youtube video ... it does not auto create the preview"): what the post shows --}}
                        <div class="sc-seg sc2-mode" id="schMode" role="group" aria-label="What the post shows">
                            <button type="button" class="is-on" data-mode="files" aria-pressed="true"><i class="bx bx-image"></i> Photos &amp; video</button>
                            <button type="button" data-mode="link" aria-pressed="false"><i class="bx bx-link"></i> Link or YouTube</button>
                            <button type="button" data-mode="text" aria-pressed="false"><i class="bx bx-text"></i> Text only</button>
                        </div>
                        <div class="sc2-linkpane" id="schLinkPane" hidden>
                            <div class="sc2-link-in">
                                <div class="sc-field flex-fill"><i class="bx bx-link"></i><input type="url" class="form-control" id="schLinkUrl" maxlength="2000" placeholder="Paste a YouTube video or a web page address" aria-label="Link address" autocomplete="off"></div>
                                <button type="button" class="btn btn-primary" id="schLinkGo"><i class="bx bx-search-alt me-1"></i>Get preview</button>
                            </div>
                            <small class="text-secondary d-block mt-1">The post carries the link and each platform shows its preview card (picture, title, site). You do not need the link in the caption.</small>
                            <div id="schLinkCard" class="mt-2" aria-live="polite"></div>
                        </div>
                        <div class="sc2-tray" id="schTray"></div>
                        {{-- 2026-12-26: two videos or more: reels in parts (a post each, "Part 1", "Part 2"...) or together --}}
                        <div class="sc2-parts" id="schParts" hidden></div>
                        <div class="sc2-fits" id="schFits"></div>
                        <div class="sc2-libbar" data-files-only>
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
                        <div class="sc-grid" id="schPick" data-files-only></div>
                    </section>
                    <section class="sc2-sec" data-sec="4" aria-label="Finish for each platform" hidden>
                        <h6 class="sc2-h">Finish for each platform</h6>
                        <p class="sc2-lead">Pick what goes to each platform when the post has photos and videos together, and give each its photos in its own shape. Drag a photo to move it in the frame, zoom to crop. What you see is what is posted.</p>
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
                                    <textarea class="form-control" id="schCaption" rows="7" placeholder="What do you want to say?" data-textstyle></textarea>
                                    <div class="sc-cap-bar">
                                        <button type="button" class="btn btn-sm btn-light" id="schTags" title="Add the company's usual hashtags"><i class="bx bx-hash"></i> Hashtags</button>
                                        <button type="button" class="btn btn-sm btn-light" id="schCredits" hidden title="Music credits this video's tracks ask for"><i class="bx bx-music"></i> Music credit</button>
                                        {{-- 2026-12-18 (the user: "a button to tag it as custom ... so that it slowly learns ... how i personally create my posts") --}}
                                        <button type="button" class="btn btn-sm btn-light sc2-custom" id="schCustom" aria-pressed="false" title="You wrote it: its words go to My writing, and the AI writer learns your way of writing from them"><i class="bx bx-pen"></i> Custom</button>
                                        <span class="st-count ms-auto" id="schCount"></span>
                                    </div>
                                    <div class="sc2-custom-note" id="schCustomNote" hidden><i class="bx bx-pen"></i><span>Custom: when you save, its words are kept in <a href="{{ route('studio-writing.index') }}" target="_blank" rel="noopener">My writing</a> and the AI writes more like you.</span></div>
                                    <div class="sc2-banner mt-2" id="schLinkTip" hidden><i class="bx bx-link"></i><div>Your caption has a link. Post it as a link post so the platforms show its preview card. <button type="button" class="btn btn-sm btn-primary ms-1" id="schLinkTipGo">Use it as a link post</button></div></div>
                                </div>
                                <div class="sc2-banner mt-2 mb-0" id="schPartsCap" hidden></div>
                                <div class="sc-field mt-2"><i class="bx bx-purchase-tag-alt"></i><input type="text" class="form-control form-control-sm" id="schPostTitle" maxlength="150" placeholder="Internal name (only you see it, optional)" aria-label="Internal name"></div>
                                <div class="sc2-sub">Each account</div>
                                <div id="schTargets"></div>
                            </div>
                            <div>
                                @if ($textAi)
                                    <div class="sc2-ai" id="schAi">
                                        <h6><i class="bx bx-bot text-primary"></i>Write with AI</h6>
                                        <label for="schAiPrompt">What is the post about?</label>
                                        <textarea class="form-control" id="schAiPrompt" rows="4" maxlength="1500" placeholder="e.g. Our free webinar on Saturday about saving money with AI tools. Friendly, short."></textarea>
                                        {{-- 2026-12-24: the AI looks at the post's photo or video (and hears what is said) before it writes --}}
                                        <div class="form-check sc2-ai-look mt-2" id="schAiLookWrap" hidden>
                                            <input class="form-check-input" type="checkbox" id="schAiLook">
                                            <label class="form-check-label" for="schAiLook"><span id="schAiLookWhat">Look at the photo or video first</span><small class="text-secondary d-block" id="schAiLookHint">The AI writes from what it shows and says, with your words above as the instructions.</small></label>
                                        </div>
                                        <div class="acts"><select class="form-select form-select-sm w-auto" id="schAiBrand" aria-label="In the voice of" hidden></select><select class="form-select form-select-sm w-auto" id="schAiEmoji" aria-label="Emojis"><option value="some">A few emojis</option><option value="many">Lots of emojis</option><option value="none">No emojis (text only)</option></select><button type="button" class="btn btn-sm btn-primary" id="schAiGo"><i class="bx bx-bot me-1"></i>Write it</button><small class="text-secondary">Your words stay here, so you can change them and write again.</small></div>
                                        <div id="schAiOut" hidden>
                                            <details class="sc2-ai-seen mt-3" id="schAiSeen" hidden>
                                                <summary><i class="bx bx-show me-1"></i>What the AI saw and heard</summary>
                                                <div class="text-dark" id="schAiSeenText"></div>
                                                <button type="button" class="btn btn-link btn-sm p-0 mt-1" id="schAiLookAgain"><i class="bx bx-refresh me-1"></i>Look again and write</button>
                                            </details>
                                            <label for="schAiResult" class="mt-3">What the AI wrote (you can change it)</label>
                                            <textarea class="form-control" id="schAiResult" rows="8" data-textstyle></textarea>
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
                            <label for="schWhenAuto"><i class="bx bx-bot"></i><b>Best time (AI picks)</b><small>The soonest good time for each account</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenDay" value="autoday">
                            <label for="schWhenDay"><i class="bx bx-calendar-star"></i><b>Best day &amp; time (AI picks)</b><small>The best day this week, at its best hour</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenPrio" value="priority">
                            <label for="schWhenPrio"><i class="bx bx-flag"></i><b>Priority (AI picks)</b><small>The nearest AI time; AI-picked posts after it move back</small></label>
                            <input type="radio" class="btn-check" name="schWhen" id="schWhenNow" value="now">
                            <label for="schWhenNow"><i class="bx bx-send"></i><b>Post now</b><small>Goes out in a minute</small></label>
                        </div>
                        <div class="mt-3" id="schAtRow">
                            <div class="sc-field" style="max-width:20rem"><i class="bx bx-calendar"></i><input type="datetime-local" class="form-control" id="schAt" aria-label="Date and time"></div>
                        </div>
                        <div id="schAutoRow" hidden>
                            <div class="sc2-banner mt-3"><i class="bx bx-bot"></i><div><span id="schAutoHow">The AI looks at when each account's past posts did best and picks a time for each.</span> <span id="schAutoAfter">After posts go out, the times of posts still waiting can move to better ones (never into the past, never within two hours of going out).</span></div></div>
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
                    {{-- 2026-12-18: keeps the post as it is, at any step, in Studio > Drafts --}}
                    <button type="button" class="btn btn-outline-secondary" id="schDraft" title="Keep it as it is in Studio > Drafts, and finish it later"><i class="bx bx-save me-1"></i><span>Save to drafts</span></button>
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
@include('studio._scripts', ['files' => ['studio-shrink', 'studio-scheduler']])
@endsection
