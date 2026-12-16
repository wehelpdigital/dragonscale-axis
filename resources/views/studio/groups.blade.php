@extends('layouts.master')

@section('title') Facebook Groups · Studio @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-groups.css') }}" rel="stylesheet" type="text/css" />
@endsection

@php
    $pageData = [
        'installed' => $installed,
        'routes' => $routes,
        'brand' => $brand,
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'website' => $b->website])->values(),
        'membership' => \App\Models\StudioFbGroup::MEMBERSHIP,
        'finder' => $finder,
        'ranking' => $ranking,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Facebook Groups @endslot
    @endcomponent

    <div id="studio" class="sg-page">
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>Facebook Groups are not installed on this server yet (php artisan migrate).</div>
        @else
            <div class="st-bar">
                <div id="sgAgent" class="d-flex flex-wrap align-items-center gap-2 small"><span class="text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span></div>
                <div id="sgToday" class="small text-secondary"></div>
                <div class="push d-flex flex-wrap gap-2">
                    @if ($campaigns)
                        <a class="btn btn-sm {{ $campaign ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ $routes['campaign'] }}"><i class="bx bx-target-lock me-1"></i>Group campaign</a>
                    @endif
                    <a class="btn btn-sm btn-light" href="{{ $routes['scheduler'] }}"><i class="bx bx-calendar me-1"></i>Scheduler</a>
                    <a class="btn btn-sm btn-light" href="{{ $routes['shareSettings'] }}"><i class="bx bx-extension me-1"></i>Extension &amp; sharing hours</a>
                </div>
            </div>

            @if ($campaign)
                {{-- 2026-12-16: a group campaign is on, so the regular group sharing is off --}}
                <div class="alert alert-info text-dark sg-campaign-on d-flex flex-wrap align-items-center gap-2" role="status">
                    <i class="bx bx-target-lock fs-4"></i>
                    <div class="flex-grow-1 small">
                        <b>The group campaign "{{ $campaign->name }}" is {{ $campaign->status === 'paused' ? 'paused' : 'running' }}.</b>
                        The regular group sharing below is off until it ends: no group shares are planned here, and only the campaign's shares go out. Membership checks, approval checks and number reads go on.
                    </div>
                    <a class="btn btn-sm btn-primary" href="{{ $routes['campaign'] }}"><i class="bx bx-right-arrow-alt me-1"></i>Open the campaign</a>
                </div>
            @endif

            <div class="alert alert-warning text-dark sg-risk" role="note">
                <div class="d-flex gap-2">
                    <i class="bx bx-error-circle fs-4 flex-none"></i>
                    <div class="small">
                        @if ($share->agentVersion && ! \App\Services\Studio\StudioGroupShares::agentCanGroups($share))
                            <div class="alert alert-warning py-2 mb-2 text-dark"><i class="bx bx-error me-1"></i>Your extension is version {{ $share->agentVersion }}; Facebook Groups needs version {{ \App\Services\Studio\StudioGroupShares::MIN_AGENT }}. Download it again from <a href="{{ $routes['shareSettings'] }}">Studio &gt; Settings</a>, then press "Reload" on it in chrome://extensions.</div>
                        @endif
                        <b>Before you use this.</b> The <b>DS AXIS Facebook Sharer</b> Chrome extension shares each company's Page posts into these groups from <b>your own personal Facebook</b>, signed in to Chrome, one group at a time at random times in your sharing hours, the way you would by hand. Your personal account must be a <b>member</b> of each group: it is checked first, and a group you have not joined is never shared to.
                        Facebook does not let apps post in groups, limits how often anyone can post in them, and may restrict or block an account that posts the same link to many groups. Keep it low (<b>3 a day or fewer</b>, fewer still for a newer account), the same group at most once a week, and the words varied: the AI writes new words for each group, so read them before you approve. Many groups have their admins approve each post, so some shares wait as "pending". When Facebook changes its pages, a step can stop working until the extension is updated. You use this at your own risk.
                    </div>
                </div>
            </div>

            <ul class="nav nav-tabs nav-tabs-custom sg-tabs mb-3" role="tablist" id="sgTabs">
                @foreach ($brands as $b)
                    <li class="nav-item" role="presentation">
                        <button type="button" class="nav-link {{ $b->id === $brand ? 'active' : '' }}" role="tab" data-brand="{{ $b->id }}" aria-selected="{{ $b->id === $brand ? 'true' : 'false' }}">
                            <span class="sg-tab-logo">@include('studio._brand-logo', ['b' => $b])</span>
                            <span class="text-dark">{{ $b->name }}</span>
                            <span class="badge bg-light text-dark ms-1" data-count="{{ $b->id }}">0</span>
                            <span class="badge bg-warning text-dark d-none" data-review="{{ $b->id }}" title="Words waiting for your OK"></span>
                        </button>
                    </li>
                @endforeach
            </ul>

            <div class="card">
                <div class="card-body">
                    <div class="st-bar mb-2">
                        <h5 class="card-title text-dark mb-0"><i class="bx bx-group me-1"></i>Groups for <span data-brand-name></span></h5>
                        <small class="text-secondary push">Add the groups one by one. Your personal Facebook must have joined each.</small>
                    </div>
                    <form id="sgAdd" class="row g-2 align-items-end mb-3" autocomplete="off">
                        <div class="col-lg-5">
                            <label class="form-label text-dark small mb-1" for="sgAddUrl">Group address <span class="text-danger">*</span></label>
                            <input type="url" class="form-control form-control-sm" id="sgAddUrl" name="url" maxlength="500" placeholder="https://www.facebook.com/groups/123456789/" required>
                        </div>
                        <div class="col-lg-3">
                            <label class="form-label text-dark small mb-1" for="sgAddName">Name <span class="text-secondary">(optional; read from Facebook)</span></label>
                            <input type="text" class="form-control form-control-sm" id="sgAddName" name="name" maxlength="190" placeholder="e.g. Pinoy Farmers Hub">
                        </div>
                        <div class="col-lg-4 d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#sgAddNotesBox" aria-expanded="false"><i class="bx bx-note me-1"></i>Posting rules</button>
                            <button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-plus me-1"></i>Add group</button>
                        </div>
                        <div class="col-12 collapse" id="sgAddNotesBox">
                            <textarea class="form-control form-control-sm" name="notes" rows="2" maxlength="2000" placeholder="What the group is about and its rules, e.g. &quot;Farming tips only. No selling on weekdays. Taglish is fine.&quot; The AI follows them when it writes the words."></textarea>
                        </div>
                    </form>
                    @if ($ranking)
                        {{-- 2026-12-15: groups ranked by how well sharing to them works (StudioGroupRank) --}}
                        <div class="st-bar mb-2 sg-rankbar">
                            <button type="button" class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#sgRankHow" aria-expanded="false" aria-controls="sgRankHow"><i class="bx bx-help-circle me-1"></i>How groups are ranked</button>
                            <div class="st-chips push" id="sgSort" role="group" aria-label="Sort the groups">
                                <span class="small text-secondary me-1">Sort:</span>
                                <button type="button" class="st-chip is-on" data-sort="rank" aria-pressed="true"><i class="bx bx-sort-up" aria-hidden="true"></i> By rank</button>
                                <button type="button" class="st-chip" data-sort="added" aria-pressed="false"><i class="bx bx-list-ol" aria-hidden="true"></i> Order added</button>
                            </div>
                        </div>
                        <div class="collapse" id="sgRankHow">
                            <div class="sg-rank-how small mb-3">
                                <p class="text-dark mb-2"><b>In one sentence:</b> a group's score is what one share there is worth, the chance a share goes up in the group times (1 + the reactions, comments, shares and link clicks a share that went up gets there), with recent shares counting more and every group starting from a fair guess, so one result never makes or breaks it.</p>
                                <ul class="text-secondary mb-2 ps-3">
                                    <li><b class="text-dark">Goes up</b>: the share is in the group. <b class="text-dark">Held back</b>: declined by the group's admins, removed after it went up, still waiting for the admins after {{ \App\Services\Studio\StudioGroupRank::PENDING_DAYS }} days, or Facebook did not let you post. Shares still on their way, waiting less than {{ \App\Services\Studio\StudioGroupRank::PENDING_DAYS }} days, or that failed on our side do not count.</li>
                                    <li><b class="text-dark">Recent counts more</b>: a share from {{ \App\Services\Studio\StudioGroupRank::HALF_LIFE_DAYS }} days ago counts half, from {{ 2 * \App\Services\Studio\StudioGroupRank::HALF_LIFE_DAYS }} days ago a quarter.</li>
                                    <li><b class="text-dark">A fair start</b>: every group starts as if {{ \App\Services\Studio\StudioGroupRank::PRIOR_LIVE }} shares went up and {{ \App\Services\Studio\StudioGroupRank::PRIOR_BLOCKED }} did not, and as if {{ \App\Services\Studio\StudioGroupRank::PRIOR_SHARES }} shares got your groups' average interactions.</li>
                                    <li><b class="text-dark">Each day</b>: groups already tested go first, best score first; about <b class="text-dark" data-explore-pct>{{ $cfg['explorePct'] ?? \App\Services\Studio\StudioGroupRank::EXPLORE_DEFAULT }}</b>% of the shares go to groups <b class="text-dark">being tested</b> (fewer than {{ \App\Services\Studio\StudioGroupRank::TEST_TRIES }} results, such as newly joined ones), picked with a fair draw that favours the promising ones; groups with <b class="text-dark">low interaction</b> come last. The daily limit, the days between shares to a group, the minutes between shares and your hours always hold.</li>
                                    <li><b class="text-dark">Rested</b>: after {{ \App\Services\Studio\StudioGroupRank::REST_IN_A_ROW }} shares in a row are held back, or when under {{ (int) (\App\Services\Studio\StudioGroupRank::REST_BELOW * 100) }}% went up after {{ \App\Services\Studio\StudioGroupRank::REST_MIN_TRIES }} or more, a group is not shared to for {{ \App\Services\Studio\StudioGroupRank::REST_DAYS }} days, then it is tested again.</li>
                                    <li><b class="text-dark">Low interaction</b>: shares go up, but {{ \App\Services\Studio\StudioGroupRank::LOW_MIN_MEASURED }} or more with numbers average under {{ (int) \App\Services\Studio\StudioGroupRank::LOW_AVG }} reaction, comment, share or click each. It stays on the list and moves down.</li>
                                </ul>
                                <p class="text-secondary mb-0">Numbers come from the extension (it reads each group post {{ implode(', ', $cfg['metricsDays'] ?? [1, 3, 7]) }} days after it went up) and from tracked-link clicks. Use <i class="bx bx-slider-alt"></i> on a group to always include it, never share to it, or reset its score.</p>
                            </div>
                        </div>
                    @endif
                    <div id="sgGroups"></div>
                </div>
            </div>

            @if ($finder && $join)
                <div class="card" id="join">
                    <div class="card-body">
                        <div class="st-bar mb-2">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-search-alt me-1"></i>Find and join groups for <span data-brand-name></span></h5>
                            <div id="sgJoinStatus" class="small text-secondary push"></div>
                        </div>
                        <p class="text-secondary small mb-2">The extension searches Facebook for these words now and then, in your own Chrome. Groups that fit the requirements below are joined with your personal Facebook, one at a time at random times in your sharing hours, and added to this company's list above. When a group asks questions before it lets you in, the AI answers them for you. A request the group's admins have not accepted <b>30 days</b> later is marked <b>unjoinable</b>: it is never joined again or shared to.</p>
                        <form id="sgTermAdd" class="d-flex flex-wrap gap-2 align-items-center mb-2" autocomplete="off">
                            <input type="text" class="form-control form-control-sm sg-term-input" name="term" maxlength="120" placeholder="Search words, e.g. organic farming Philippines" aria-label="Search words">
                            <button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-plus me-1"></i>Add search words</button>
                        </form>
                        <div id="sgTerms" class="sg-terms mb-3"></div>

                        <form id="sgJoinSettings" class="sg-join-settings">
                            <h6 class="text-dark mb-2">Joining settings <small class="text-secondary fw-normal">(all companies)</small></h6>
                            <div class="row g-3">
                                <div class="col-lg-4">
                                    <label class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="joinEnabled" value="1" @checked($join['enabled'])>
                                        <span class="form-check-label text-dark"><b>Find and join groups automatically</b></span>
                                    </label>
                                    <label class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="joinAnswer" value="1" @checked($join['answer'])>
                                        <span class="form-check-label text-dark"><b>Let the AI answer join questions</b> <span class="text-secondary small">(off: groups that ask are skipped)</span></span>
                                    </label>
                                    <label class="form-label text-dark small mb-1" for="sgJoinAbout">About me, for the answers</label>
                                    <textarea class="form-control form-control-sm" id="sgJoinAbout" name="joinAbout" rows="4" maxlength="2000" placeholder="{{ $share->voice ? 'Empty: your sharing voice is used (' . \Illuminate\Support\Str::limit($share->voice, 80) . ')' : 'e.g. I am Ana, I run anee.io, an AI farming app for Filipino farmers. I grow rice in Nueva Ecija.' }}">{{ $join['about'] }}</textarea>
                                    <div class="form-text text-body-secondary">The only facts the AI may use about you. It never invents others, and gives an email or phone number only if you write one here.</div>
                                </div>
                                <div class="col-lg-8">
                                    <div class="row g-2">
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgJoinDaily">Joins a day</label>
                                            <input type="number" class="form-control form-control-sm" id="sgJoinDaily" name="joinDailyMax" min="1" max="10" value="{{ $join['dailyMax'] }}">
                                            <div class="form-text text-body-secondary">All companies together. 3 or fewer is safer.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgJoinSearches">Searches a day</label>
                                            <input type="number" class="form-control form-control-sm" id="sgJoinSearches" name="joinSearchesPerDay" min="1" max="6" value="{{ $join['searchesPerDay'] }}">
                                            <div class="form-text text-body-secondary">The same words again after {{ \App\Services\Studio\StudioGroupFinder::SEARCH_AGAIN_DAYS }} days.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1">Minutes between joins (random)</label>
                                            <div class="input-group input-group-sm">
                                                <input type="number" class="form-control" name="joinGapMin" min="20" max="600" value="{{ $join['gapMin'] }}" aria-label="Shortest wait in minutes">
                                                <span class="input-group-text">to</span>
                                                <input type="number" class="form-control" name="joinGapMax" min="20" max="720" value="{{ $join['gapMax'] }}" aria-label="Longest wait in minutes">
                                            </div>
                                            <div class="form-text text-body-secondary">Searches too. Never within {{ \App\Services\Studio\StudioGroupFinder::SHARE_DISTANCE }} minutes of a share.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1">Members</label>
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text">at least</span>
                                                <input type="number" class="form-control" name="joinMinMembers" min="0" value="{{ $join['minMembers'] }}" aria-label="At least this many members">
                                            </div>
                                            <div class="input-group input-group-sm mt-1">
                                                <span class="input-group-text">at most</span>
                                                <input type="number" class="form-control" name="joinMaxMembers" min="1" value="{{ $join['maxMembers'] }}" placeholder="no limit" aria-label="At most this many members">
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgJoinPrivacy">Privacy</label>
                                            <select class="form-select form-select-sm" id="sgJoinPrivacy" name="joinPrivacy">
                                                @foreach (['any' => 'Public and private', 'public' => 'Public groups only', 'private' => 'Private groups only'] as $k => $label)
                                                    <option value="{{ $k }}" @selected($join['privacy'] === $k)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                            <label class="form-label text-dark small mb-1 mt-2" for="sgJoinPosts">Posts a week, at least</label>
                                            <input type="number" class="form-control form-control-sm" id="sgJoinPosts" name="joinMinPostsWeek" min="0" max="1000" value="{{ $join['minPostsWeek'] }}">
                                            <div class="form-text text-body-secondary">0: any. Skips quiet groups.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgJoinSkip">Skip groups that mention</label>
                                            <textarea class="form-control form-control-sm" id="sgJoinSkip" name="joinSkipWords" rows="3" maxlength="500" placeholder="buy and sell, loan, casino">{{ implode(', ', $join['skipWords']) }}</textarea>
                                            <div class="form-text text-body-secondary">Commas between words. Checked in the name and description.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save joining settings</button>
                        </form>
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-body">
                    <div class="st-bar mb-2">
                        <h5 class="card-title text-dark mb-0"><i class="bx bx-list-check me-1"></i>Group shares for <span data-brand-name></span></h5>
                        <div class="st-chips push" id="sgFilter">
                            <button type="button" class="st-chip is-on" data-filter="open">To do &amp; coming up</button>
                            <button type="button" class="st-chip" data-filter="done">Shared</button>
                            <button type="button" class="st-chip" data-filter="all">All</button>
                        </div>
                    </div>
                    <p class="text-secondary small mb-2">Each day up to your limit of group shares is planned across all companies{{ $ranking ? ', best-ranked groups first, with a part for groups still being tested' : '' }}: a joined group gets the newest Page post of its company it has not had yet, with words the AI writes for that group. Edit the words, then approve; or share now, write again, or skip.</p>
                    <div id="sgQueue"></div>
                </div>
            </div>

            @if ($share && $cfg)
                <div class="card" id="settings">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1"><i class="bx bx-slider-alt me-1"></i>Group sharing settings <small class="text-secondary fw-normal">(all companies)</small></h5>
                        <p class="text-secondary small mb-3">Sharing hours ({{ $share->dayStart ?: '08:00' }}–{{ $share->dayEnd ?: '21:00' }}, Philippine time) and the extension are set in <a href="{{ $routes['shareSettings'] }}">Studio &gt; Settings &gt; Share to my Facebook profile</a>; group shares, checks and number reads happen only inside those hours.</p>
                        <form id="sgSettings">
                            <div class="row g-3">
                                <div class="col-lg-4">
                                    <label class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="groupsEnabled" value="1" @checked($cfg['enabled'])>
                                        <span class="form-check-label text-dark"><b>Share Page posts into the groups</b></span>
                                    </label>
                                    <label class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="groupsReviewFirst" value="1" @checked($cfg['reviewFirst'])>
                                        <span class="form-check-label text-dark"><b>Let me approve the words first</b> <span class="text-secondary small">(off: the AI's words go out on their own)</span></span>
                                    </label>
                                    <label class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" name="groupsLink" value="1" @checked($cfg['link'])>
                                        <span class="form-check-label text-dark"><b>Add a tracked link</b> <span class="text-secondary small">(to the company website, so clicks are counted; off: only the Page post itself is shared, with its photo)</span></span>
                                    </label>
                                </div>
                                <div class="col-lg-8">
                                    <div class="row g-2">
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgDaily">Group shares a day</label>
                                            <input type="number" class="form-control form-control-sm" id="sgDaily" name="groupsDailyMax" min="1" max="10" value="{{ $cfg['dailyMax'] }}">
                                            <div class="form-text text-body-secondary">All companies together. 3 or fewer for a newer account.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgGap">Same group again after (days)</label>
                                            <input type="number" class="form-control form-control-sm" id="sgGap" name="groupsGapDays" min="1" max="90" value="{{ $cfg['gapDays'] }}">
                                            <div class="form-text text-body-secondary">7 or more is safest.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgMinGap">Minutes between any two shares</label>
                                            <input type="number" class="form-control form-control-sm" id="sgMinGap" name="groupsMinGapMinutes" min="15" max="720" value="{{ $cfg['minGap'] }}">
                                            <div class="form-text text-body-secondary">Profile and group shares alike.</div>
                                        </div>
                                        <div class="col-sm-4">
                                            <label class="form-label text-dark small mb-1" for="sgDays">Read the numbers after (days)</label>
                                            <input type="text" class="form-control form-control-sm" id="sgDays" name="metricsDays" maxlength="20" value="{{ implode(',', $cfg['metricsDays']) }}" placeholder="1,3,7">
                                            <div class="form-text text-body-secondary">Reactions, comments, shares and views, read by the extension.</div>
                                        </div>
                                        @if ($ranking)
                                            <div class="col-sm-4">
                                                <label class="form-label text-dark small mb-1" for="sgExplore">Shares for groups being tested (%)</label>
                                                <input type="number" class="form-control form-control-sm" id="sgExplore" name="groupsExplorePct" min="0" max="{{ \App\Services\Studio\StudioGroupRank::EXPLORE_MAX }}" value="{{ $cfg['explorePct'] }}">
                                                <div class="form-text text-body-secondary">The rest go to the best-ranked groups. 20 keeps trying new groups; 0 only when no tested group is free.</div>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save group settings</button>
                        </form>
                    </div>
                </div>
            @endif
        @endunless
    </div>

    <div class="modal fade st-modal" id="sgEditModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="sgEditForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-group me-2"></i>Group</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id">
                    <p class="small text-secondary mb-2" data-edit-url></p>
                    <div class="mb-3">
                        <label class="form-label text-dark" for="sgEditName">Name</label>
                        <input type="text" class="form-control" id="sgEditName" name="name" maxlength="190">
                        <div class="form-text text-body-secondary">Left empty, the extension fills in the group's name from Facebook.</div>
                    </div>
                    <div>
                        <label class="form-label text-dark" for="sgEditNotes">What the group is about and its rules</label>
                        <textarea class="form-control" id="sgEditNotes" name="notes" rows="4" maxlength="2000"></textarea>
                        <div class="form-text text-body-secondary">The AI follows these when it writes the words for this group.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    @if ($ranking)
        {{-- 2026-12-15: the admin's say over one group's ranking --}}
        <div class="modal fade st-modal" id="sgRankModal" tabindex="-1" aria-labelledby="sgRankTitle">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="sgRankForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="sgRankTitle"><i class="bx bx-slider-alt me-2"></i>Ranking of <span data-rank-name></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id">
                        <div class="sg-rank-now mb-3" data-rank-now></div>
                        <fieldset>
                            <legend class="form-label text-dark small fw-semibold mb-1">Who decides when it gets a share</legend>
                            @foreach (\App\Models\StudioFbGroup::RANK_MODES as $k => $label)
                                <label class="form-check mb-1">
                                    <input class="form-check-input" type="radio" name="rankMode" value="{{ $k }}">
                                    <span class="form-check-label text-dark">{{ $label }}
                                        <small class="d-block text-secondary">{{ ['auto' => 'By its score: tested groups first, a part of each day for groups being tested, rested when it keeps holding posts back.', 'always' => 'First in line whenever it can take a share (the daily limit, the days between shares and your hours still hold). Never rested.', 'never' => 'Never planned. It stays on the list, and its numbers stay.'][$k] }}</small>
                                    </span>
                                </label>
                            @endforeach
                        </fieldset>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <button type="button" class="btn btn-light text-danger" data-rank-reset><i class="bx bx-reset me-1"></i>Reset the score</button>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@section('script')
<script>window.STUDIO_GROUPS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-groups']])
@endsection
