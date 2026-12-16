@extends('layouts.master')

@section('title') {{ $flow->name }} - LinkedIn Flow @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<!-- Shared flow builder -->
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.3.0" rel="stylesheet" type="text/css" />
<style>
    #li .lif-name { font-size: 17px; font-weight: 600; }
    #li .lif-builder .card-body { padding: 12px; }
    #li .lif-runs td { vertical-align: middle; }
    /* the comment flow's steps are fixed: nothing is added between them */
    #li .lif-posts .afb-add, #li .lif-posts .afb-add + .afb-line { display: none; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Flow @endslot
    @endcomponent

    <div id="li">
        <div id="liSetup"></div>

        <!-- Name, on/off, settings -->
        <div class="card">
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-lg-5">
                        <label for="flowName" class="form-label text-dark fw-semibold">Flow name</label>
                        <input type="text" class="form-control lif-name" id="flowName" maxlength="190" value="{{ $flow->name }}">
                    </div>
                    <div class="col-lg-4">
                        <div class="form-check form-switch form-switch-lg mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" id="flowSwitch" @checked($flow->isOn())>
                            <label class="form-check-label fw-semibold text-dark" for="flowSwitch" id="flowSwitchLabel">{{ $flow->isOn() ? ($posts ? 'On: comments go out' : 'On: new people go in') : 'Off' }}</label>
                        </div>
                        <small class="text-body-secondary">{{ $posts ? 'Off: no posts are looked at, nothing is commented on and replies are not answered.' : 'Off: nobody new goes in, and people in it wait where they are.' }}</small>
                    </div>
                    <div class="col-lg-3 text-lg-end">
                        <a href="{{ route('linkedin-flows.review') }}" class="btn btn-light mb-1">
                            <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                        </a>
                        <a href="{{ route('linkedin-flows.index') }}" class="btn btn-light mb-1"><i class="bx bx-list-ul me-1"></i>All flows</a>
                    </div>
                </div>

                @unless ($posts)
                <div class="mt-3">
                    <a class="fw-semibold" data-bs-toggle="collapse" href="#flowSettings" role="button" aria-expanded="false" aria-controls="flowSettings">
                        <i class="bx bx-cog me-1"></i>Flow settings: about you, and replies at other steps
                    </a>
                    <div class="collapse mt-3" id="flowSettings">
                        <div class="row g-3">
                            <div class="col-lg-7">
                                <label for="aboutMe" class="form-label text-dark fw-semibold">About me and my work</label>
                                <textarea class="form-control" id="aboutMe" rows="5" maxlength="6000" placeholder="What you do, for whom, what you can help with, a link people may ask for. The AI uses only this, each step's facts and their profile; it does not make things up.">{{ $flow->aboutMe }}</textarea>
                                <div class="form-text text-body-secondary">Every AI step in this flow reads this. How you write comes from LinkedIn &gt; Settings &gt; AI.</div>
                            </div>
                            <div class="col-lg-5">
                                <label class="form-label text-dark fw-semibold">When they reply while the flow is at another step</label>
                                <div class="form-text text-body-secondary mt-0 mb-2">For example during a Wait. ("Wait for a reply", the AI decision and AI replies handle replies themselves.) A message waiting to go out is never sent after they reply.</div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="radio" name="replyRule" id="replyContinue" value="continue" @checked(($flow->replyRule ?: 'continue') === 'continue')>
                                    <label class="form-check-label text-dark" for="replyContinue">Go on: the next "Wait for a reply" sees their reply at once</label>
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="radio" name="replyRule" id="replyStop" value="stop" @checked($flow->replyRule === 'stop')>
                                    <label class="form-check-label text-dark" for="replyStop">Stop the flow for them and tell me (I answer on LinkedIn)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="replyRule" id="replyGoto" value="goto" @checked($flow->replyRule === 'goto')>
                                    <label class="form-check-label text-dark" for="replyGoto">Go to a step:</label>
                                </div>
                                <select class="form-select mt-2" id="replyTarget" aria-label="Step to go to when they reply"></select>
                            </div>
                        </div>
                    </div>
                </div>
                @endunless
                @if ($posts)
                    <p class="text-secondary small mt-3 mb-0"><i class="bx bx-error-circle me-1"></i>Comments are public and carry your name. LinkedIn treats automated engagement as against its rules,
                        so keep the numbers low, and let the comments wait for your OK until you trust what the AI writes.</p>
                @endif
            </div>
        </div>

        @if ($posts)
            {{-- What the Engage page said about the extension (2026-12-15: Engage is this flow now) --}}
            @if ($refusedComments > 0 && version_compare((string) ($settings->agentVersion ?: '0'), '1.5.0', '<'))
                <div class="alert alert-info d-flex align-items-start gap-2" role="alert" id="liCommentWay">
                    <i class="bx bx-comment-error fs-4"></i>
                    <div class="text-dark">
                        <strong>LinkedIn refused {{ $refusedComments }} comment{{ $refusedComments === 1 ? '' : 's' }} from the extension.</strong>
                        Extension {{ $extensionVersion }} types each comment into LinkedIn's own comment box on the post's page and presses Post, as you do by hand.
                        Download it in <a href="{{ route('linkedin-settings.index') }}">Settings</a> (yours: {{ $settings->agentVersion ?: 'unknown' }}), copy it over the old folder,
                        press reload on it in chrome://extensions, then press <b>Comment now</b> on a refused comment under Skipped / failed.
                    </div>
                </div>
            @endif
            @if ($settings->agentTokenHash && (! $readsFeed || ! $repliesSupported))
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert" id="liPostsUpdate">
                    <i class="bx bx-download fs-4"></i>
                    <div class="text-dark">
                        Your Chrome extension is {{ $settings->agentVersion ? 'version ' . $settings->agentVersion : 'an older version' }}:
                        it cannot {{ ! $readsFeed ? 'read your feed' . ($readsContacts ? '' : ' or all your connections') : '' }}{{ ! $readsFeed && ! $repliesSupported ? ', nor ' : '' }}{{ ! $repliesSupported ? 'look for replies under your comments' : '' }} yet.
                        Download version {{ ! $repliesSupported && version_compare($repliesVersion, $feedVersion, '>') ? $repliesVersion : (! $readsFeed ? $feedVersion : $repliesVersion) }}
                        in <a href="{{ route('linkedin-settings.index') }}">Settings</a>, copy it over the old folder, and press reload on it in chrome://extensions.
                    </div>
                </div>
            @endif
        @endif

        <!-- Builder -->
        <div class="card lif-builder {{ $posts ? 'lif-posts' : '' }}">
            <div class="card-body">
                <div id="flowBuilder">
                    <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow&hellip;</div>
                </div>
                <div class="small text-body-secondary mt-2">
                    @if ($posts)
                        Click a step to change it. These steps are fixed: the comment flow looks at fresh posts every day, so nobody goes "into" it, and it runs beside your other flows.
                        Ctrl+S saves, Ctrl+Z undoes.
                    @else
                        Click a step to change it. Click <strong>+</strong> to add a step there. Drag the empty space to move around. Ctrl+S saves, Ctrl+Z undoes.
                        The numbers on the steps: people who reached it, what was done, and who is there now.
                    @endif
                </div>
            </div>
        </div>

        @if ($posts)
        <!-- The comment flow's comments and answers -->
        <div class="card">
            <div class="card-body">
                <h5 class="card-title mb-3">Comments and answers</h5>
                @include('linkedin._engage-list', ['checkNow' => true])
            </div>
        </div>
        @else
        <!-- People in this flow -->
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <h5 class="card-title mb-0">People in this flow</h5>
                    <div class="d-flex gap-2 align-items-center">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Which people">
                            <button type="button" class="btn btn-outline-primary active" data-show="live">In the flow</button>
                            <button type="button" class="btn btn-outline-primary" data-show="attention">Waiting for you</button>
                            <button type="button" class="btn btn-outline-primary" data-show="finished">Finished</button>
                        </div>
                        <button type="button" class="btn btn-sm btn-light" id="refreshRuns" title="Refresh" aria-label="Refresh"><i class="bx bx-refresh"></i></button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover lif-runs mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-dark">Person</th>
                                <th class="text-dark">Where</th>
                                <th class="text-dark">Status</th>
                                <th class="text-dark">Next look</th>
                                <th class="text-dark text-end"></th>
                            </tr>
                        </thead>
                        <tbody id="runRows">
                            <tr><td colspan="5" class="text-center text-secondary py-4">Loading&hellip;</td></tr>
                        </tbody>
                    </table>
                </div>
                <small class="text-secondary d-block mt-2">The newest 200 are shown.</small>
            </div>
        </div>
        @endif
    </div>

    {{-- A person's timeline --}}
    <div class="modal fade li-modal" id="timelineModal" tabindex="-1" aria-labelledby="timelineTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="timelineTitle"><i class="bx bx-history text-primary me-2"></i>Timeline</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="timelineBody"></div>
                <div class="modal-footer" id="timelineFoot">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<!-- Shared flow builder -->
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.3.0"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const FLOW_ID = {{ (int) $flow->id }};
    // the comment flow (what Engage was): fixed steps built from its settings
    const POSTS = @json((bool) $posts);
    const U = {
        searchNow: @json(route('linkedin-flows.search-now')),
        tryAi: @json(route('linkedin-flows.try-ai')),
        get: @json(route('linkedin-flows.get')),
        save: @json(route('linkedin-flows.save')),
        check: @json(route('linkedin-flows.check')),
        toggle: @json(route('linkedin-flows.switch')),
        runs: @json(route('linkedin-flows.runs')),
        timeline: @json(route('linkedin-flows.timeline')),
        runAction: @json(route('linkedin-flows.run-action')),
        settings: @json(route('linkedin-settings.index')),
        messages: @json(route('linkedin-messages.index'))
    };
    const CTX = @json($options);
    CTX.readsFeed = @json((bool) $readsFeed);
    CTX.feedVersion = @json((string) $feedVersion);
    CTX.repliesSupported = @json((bool) $repliesSupported);
    CTX.repliesVersion = @json((string) $repliesVersion);
    CTX.searches = [];
    const UNITS = [{ value: 'minutes', label: 'Minutes' }, { value: 'hours', label: 'Hours' }, { value: 'days', label: 'Days' }];
    const APPROVAL = [
        { value: 'approve', label: 'Let me approve it first', help: 'It waits on the Review page, where you can edit it.' },
        { value: 'auto', label: 'Send on its own' }
    ];
    const FRIENDLY = 'Write like me: plain, friendly and short. Never salesy, no pitch, no links.';
    const NEW_EXT = 'Needs the LinkedIn extension ' + CTX.needVersion + '.';
    // "Try it": the AI writes one example for someone this flow found (never saved; the flow must be saved first)
    const tryAi = (kind) => function () {
        return new Promise(function (resolve, reject) {
            post(U.tryAi, { id: FLOW_ID, kind: kind }).done(function (res) {
                res.success ? resolve({ title: 'For ' + res.data.who + ' (' + res.data.length + ' of ' + res.data.max + ' characters)', text: res.data.text }) : reject(res.message);
            }).fail(function (xhr) {
                reject((xhr.responseJSON && xhr.responseJSON.message) || 'The AI could not write an example.');
            });
        });
    };

    let builder = null;
    let showRuns = 'live';

    const clip = (text, max) => {
        text = String(text || '').replace(/\s+/g, ' ').trim();
        return text.length > max ? text.slice(0, max - 1).trim() + '…' : text;
    };
    const dur = (amount, unit) => {
        amount = parseInt(amount, 10) || 0;
        const word = unit === 'minutes' ? 'minute' : unit === 'hours' ? 'hour' : 'day';
        return amount + ' ' + word + (amount === 1 ? '' : 's');
    };
    const days = (n) => dur(n, 'days');
    const pickLabel = (list, id) => {
        const hit = (list || []).find((o) => String(o.value) === String(id));
        return hit ? hit.label : null;
    };

    // ==================== LinkedIn step kinds ====================

    const KINDS = {
        start: {
            label: 'Start',
            icon: 'bx bx-play-circle',
            color: '#34c38f',
            addable: false,
            fixed: true,
            single: true,
            defaults: { search: false, searchMode: 'builder', searchKeywords: '', searchTitle: '', searchNetwork: ['S', 'O'], searchUrl: '', maxProspects: 500, engageMode: 'off', engageWhileOff: false, searchNotes: '',
                campaigns: false, campaignIds: [], stage: 'new', contacts: false, commenters: false, commenterDays: 14, words: '', exclude: '', perDay: 10 },
            title: function () { return 'People go in'; },
            summary: function (d) {
                const who = [];
                if (d.search) {
                    const what = d.searchMode === 'url' ? 'a pasted LinkedIn search' : [d.searchKeywords, d.searchTitle].filter(Boolean).map((t) => '"' + clip(t, 30) + '"').join(' + ');
                    who.push('LinkedIn search: ' + (what || '(not set yet)') + ' · up to ' + (parseInt(d.maxProspects, 10) || 0) + ' people');
                }
                if (d.campaigns) {
                    who.push((d.campaignIds && d.campaignIds.length ? d.campaignIds.length + ' campaign(s)' : 'Campaign people')
                        + ({ new: ' (not invited yet)', connected: ' (connected)', both: '' }[d.stage] || ''));
                }
                if (d.contacts) { who.push('my connections'); }
                if (d.commenters) { who.push('people who comment on my posts'); }
                return (who.length ? who.join(', ') : 'Nobody picked yet')
                    + ((d.contacts || d.commenters || d.campaigns) ? '\nUp to ' + (parseInt(d.perDay, 10) || 0) + ' new a day' : '')
                    + (d.words ? ' · headline has: ' + clip(d.words, 40) : '')
                    + (d.search && d.engageMode && d.engageMode !== 'off' ? '\nThe comment flow comments on their posts' + (d.engageWhileOff ? ', also while this flow is off' : '') : '');
            },
            editorNote: 'People go in a few at a time while the flow is on. A person is only ever in one flow, and never goes into a flow twice. A search\'s people go in just ahead of their connect requests.',
            fields: function (d, node, ctx) {
                const isSearch = function (d) { return d.search; };
                const byWords = function (d) { return d.search && d.searchMode !== 'url'; };
                return [
                    { key: 'search', type: 'checkbox', label: 'People from a LinkedIn search', help: 'The extension reads the search a page at a time (about 10 people a page) and the people go in as the connect requests need them.' },
                    { key: 'searchMode', type: 'radio', label: 'The search', showIf: isSearch, options: [
                        { value: 'builder', label: 'Keywords and a job title' },
                        { value: 'url', label: 'Paste the address of a LinkedIn people search', help: 'On LinkedIn, search for people, set the filters, then copy the address from the browser bar. Sales Navigator searches are not supported.' }
                    ] },
                    { key: 'searchKeywords', type: 'text', label: 'Keywords', max: 255, placeholder: 'e.g. restaurant owner Manila', showIf: byWords },
                    { key: 'searchTitle', type: 'text', label: 'Job title (optional)', max: 255, placeholder: 'e.g. Owner', showIf: byWords },
                    { key: 'searchNetwork', type: 'multiselect', label: 'Connection degree', showIf: byWords, help: '1st = people you are connected to already.',
                      options: [{ value: 'S', label: '2nd' }, { value: 'O', label: '3rd+' }, { value: 'F', label: '1st' }] },
                    { key: 'searchUrl', type: 'textarea', rows: 3, label: 'LinkedIn search address', max: 4000, placeholder: 'https://www.linkedin.com/search/results/people/?keywords=...',
                      showIf: function (d) { return d.search && d.searchMode === 'url'; } },
                    { key: 'maxProspects', type: 'number', label: 'Most people to find', min: 1, max: 5000, col: 6, showIf: isSearch,
                      help: 'The search stops when it has found this many, or has no more pages.' },
                    { key: 'engageMode', type: 'select', label: 'Comment on their posts', col: 6, showIf: isSearch, options: function () { return ctx.engageModes; },
                      help: 'Done by the comment flow ("Comment on people\'s posts"), at its random times, while it and this flow are on.' },
                    { key: 'engageWhileOff', type: 'checkbox', label: 'Keep commenting on their posts while this flow is off',
                      help: 'No search, connect requests or messages while it is off; the comment flow still comments on the people it found.',
                      showIf: function (d) { return d.search && d.engageMode && d.engageMode !== 'off'; } },
                    { key: 'searchNotes', type: 'textarea', rows: 3, label: 'About these people (optional)', max: 2000, showIf: isSearch,
                      placeholder: 'e.g. Small restaurant owners who still take orders by phone. I help them take orders online.',
                      help: 'The AI reads this for connect notes and welcome messages to them.' },
                    { type: 'note', showIf: isSearch, text: function () {
                        return 'Up to ' + ctx.searchPages + ' search pages a day (Settings > Safety limits). People found before, already contacted, or in another flow are left out. "Search now" (below, after saving) reads one page at once.';
                    } },
                    { key: 'contacts', type: 'checkbox', label: 'My connections', help: 'Your 1st-degree connections the extension has read (LinkedIn > Prospects).' },
                    { key: 'commenters', type: 'checkbox', label: 'People who comment on my posts', help: 'Comments are read while Comment replies is on (Settings > What runs).' },
                    { key: 'commenterDays', type: 'number', label: 'Comments from the last', suffix: 'days', min: 1, max: 60, col: 6, showIf: function (d) { return d.commenters; } },
                    { key: 'campaigns', type: 'checkbox', label: 'People an old campaign search found', help: 'Searches made in Campaigns before they moved into flows.',
                      showIf: function (d) { return d.campaigns || (ctx.campaigns || []).length > 0; } },
                    { key: 'campaignIds', type: 'multiselect', label: 'Only these searches', help: 'Pick none for all of them.', emptyText: 'No old campaign searches.',
                      options: function () { return ctx.campaigns; }, showIf: function (d) { return d.campaigns; } },
                    { key: 'stage', type: 'radio', label: 'Which of them', showIf: function (d) { return d.campaigns; }, options: [
                        { value: 'new', label: 'Not invited yet', help: 'The flow sends the connect request.' },
                        { value: 'connected', label: 'Already connected', help: 'Ready for a message.' },
                        { value: 'both', label: 'Both' }
                    ] },
                    { key: 'words', type: 'text', label: 'Only people whose headline has one of these words (optional)', max: 500, placeholder: 'e.g. founder, owner, CEO', help: 'Separate them with commas.' },
                    { key: 'exclude', type: 'textarea', rows: 2, label: 'Leave out people whose name or headline has (optional)', max: 2000, placeholder: 'e.g. recruiter, student', help: 'Separate them with commas.' },
                    { key: 'perDay', type: 'number', label: 'New people a day', min: 1, max: 100, col: 6, showIf: function (d) { return d.contacts || d.commenters || d.campaigns; },
                      help: 'For connections, commenters and old searches. Your daily limits in Settings still apply to what they get.' }
                ];
            },
            actions: [{
                label: 'Search now', icon: 'bx bx-search-alt',
                help: 'Reads one page of this search at once, whatever the hours (the flow must be saved and on). The people it finds show in Prospects.',
                showIf: function (d) { return d.search; },
                run: function () {
                    return new Promise(function (resolve, reject) {
                        post(U.searchNow, { id: FLOW_ID }).done(function (res) {
                            res.success ? resolve(res.message) : reject(res.message);
                        }).fail(function (xhr) {
                            reject((xhr.responseJSON && xhr.responseJSON.message) || 'Could not ask for the search.');
                        });
                    });
                }
            }]
        },

        view_profile: {
            label: 'View their profile',
            icon: 'bx bx-show',
            color: '#50a5f1',
            group: 'Warm up',
            hint: 'Opens their profile, as you would. They may see that you looked.',
            defaults: {},
            title: function () { return 'View their profile'; },
            summary: function () { return 'Up to 40 a day'; },
            editorNote: 'The extension opens their profile in a tab of its own for a few seconds, then closes it. Up to 40 a day, never on your rest days. ' + NEW_EXT,
            fields: []
        },

        follow: {
            label: 'Follow them',
            icon: 'bx bx-user-voice',
            color: '#50a5f1',
            group: 'Warm up',
            hint: 'Follows them: their posts show in your feed and they see a new follower.',
            defaults: {},
            title: function () { return 'Follow them'; },
            summary: function () { return 'Up to 15 a day'; },
            editorNote: 'Presses Follow on their profile (or in its More menu). If you follow them already, it just moves on. Up to 15 a day. ' + NEW_EXT,
            fields: []
        },

        like_post: {
            label: 'Like their recent post',
            icon: 'bx bx-like',
            color: '#34c38f',
            group: 'Warm up',
            hint: 'A Like on their newest post.',
            defaults: { lookbackDays: 14, waitDays: 0 },
            title: function () { return 'Like their recent post'; },
            summary: function (d) {
                return 'A post from the last ' + days(d.lookbackDays) + (parseInt(d.waitDays, 10) > 0 ? ' · keeps looking for ' + days(d.waitDays) : ' · none: moves on');
            },
            editorNote: 'Up to 30 a day. ' + NEW_EXT,
            fields: [
                { key: 'lookbackDays', type: 'number', label: 'Only a post from the last', suffix: 'days', min: 1, max: 60, col: 6 },
                { key: 'waitDays', type: 'number', label: 'No post yet? Keep looking for', suffix: 'days', min: 0, max: 30, col: 6, help: '0 = move on at once. It looks again once a day.' }
            ]
        },

        comment_post: {
            label: 'Comment on their recent post',
            icon: 'bx bx-comment-detail',
            color: '#7c5cdb',
            group: 'Warm up',
            hint: 'The AI writes a comment on their newest post.',
            defaults: {
                instruction: 'Write a short, genuine comment on their post: one specific thing you liked or learned from it, in one or two sentences. No questions about selling, no links, no hashtags.\n' + FRIENDLY,
                approval: 'approve', like: true, lookbackDays: 14, waitDays: 0
            },
            title: function (d) { return d.approval === 'auto' ? 'The AI comments (on its own)' : 'The AI comments (you approve)'; },
            summary: function (d) { return clip(d.instruction, 100) + (d.like ? '\nAlso likes the post' : ''); },
            editorNote: 'Comments go out at the day\'s comment times, within your daily comment limit (Settings > Limits). Needs an AI provider.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 5, label: 'How should the AI comment?' },
                { key: 'approval', type: 'radio', label: 'Before it goes out', options: APPROVAL },
                { key: 'like', type: 'checkbox', label: 'Also like the post' },
                { key: 'lookbackDays', type: 'number', label: 'Only a post from the last', suffix: 'days', min: 1, max: 60, col: 6 },
                { key: 'waitDays', type: 'number', label: 'No post yet? Keep looking for', suffix: 'days', min: 0, max: 30, col: 6, help: '0 = move on at once.' }
            ]
        },

        connect: {
            label: 'Send a connect request',
            icon: 'bx bx-link',
            color: '#556ee6',
            group: 'Connect',
            hint: 'A connect request, with or without a short note.',
            defaults: { note: 'none', templateId: null, withoutNote: 'send' },
            title: function (d, node, ctx) {
                if (d.note === 'template') { return 'Connect with a saved note: ' + (pickLabel(ctx.notes, d.templateId) || '(pick one)'); }
                return d.note === 'ai' ? 'Connect with a short AI note' : 'Connect (no note)';
            },
            editorNote: 'Within your daily and weekly invite limits. People already connected move straight on; people you already invited are not invited again.',
            fields: function (d, node, ctx) {
                return [
                    { key: 'note', type: 'radio', label: 'Note', options: [
                        { value: 'none', label: 'No note', help: 'Free accounts can only add a few notes a month; requests without one are fine.' },
                        { value: 'template', label: 'A saved connect note', help: 'From LinkedIn > Messages.' },
                        { value: 'ai', label: 'The AI writes a short note', help: 'From their profile and "About me and my work". Under 200 characters.' }
                    ] },
                    { key: 'templateId', type: 'select', label: 'Saved note', placeholder: '- Pick a note -', options: function () { return ctx.notes; },
                      showIf: function (d) { return d.note === 'template'; }, help: ctx.notes.length ? '' : 'You have no saved connect notes yet.' },
                    { key: 'withoutNote', type: 'radio', label: 'When LinkedIn takes no notes (a free account\'s few notes a month are used up)',
                      showIf: function (d) { return d.note !== 'none'; }, options: [
                        { value: 'send', label: 'Send the request without the note' },
                        { value: 'wait', label: 'Wait until LinkedIn takes notes again', help: 'They wait at this step; nothing is sent to them until then.' }
                    ] },
                    { type: 'note', text: 'If LinkedIn refuses one note, that request goes without it.' }
                ];
            },
            actions: [{ label: 'Try it', icon: 'bx bx-bot', help: 'The AI writes one note for someone this flow found, to see how it reads. Not saved: each person gets their own.',
                showIf: function (d) { return d.note === 'ai'; }, run: tryAi('note') }]
        },

        wait_accept: {
            label: 'Wait until they accept',
            icon: 'bx bx-user-check',
            color: '#50a5f1',
            group: 'Connect',
            hint: 'Splits into "Accepted" and "Not accepted after ...".',
            defaults: { days: 14, withdraw: false },
            branches: function (d) { return [{ key: 'accepted', label: 'Accepted' }, { key: 'not_accepted', label: 'Not accepted after ' + days(d.days) }]; },
            continueBranch: 'accepted',
            title: function (d) { return 'Wait up to ' + days(d.days) + ' for them to accept'; },
            summary: function (d) { return d.withdraw ? 'Then takes the request back' : ''; },
            editorNote: 'Your connections list is checked a few times a day. When they accept they go down "Accepted" at once.',
            fields: [
                { key: 'days', type: 'number', label: 'Wait up to', suffix: 'days', min: 1, max: 90, col: 6 },
                { key: 'withdraw', type: 'checkbox', label: 'Not accepted by then? Take the request back (withdraw it)',
                  help: 'Keeps your pending invites low. LinkedIn may not let you invite them again for about 3 weeks.' }
            ]
        },

        is_connected: {
            label: 'Are we connected?',
            icon: 'bx bx-git-compare',
            color: '#74788d',
            group: 'Connect',
            hint: 'Splits into "Yes" and "Not connected".',
            defaults: {},
            branches: [{ key: 'yes', label: 'Yes, connected' }, { key: 'no', label: 'Not connected' }],
            continueBranch: 'yes',
            title: function () { return 'Are we connected?'; },
            editorNote: 'Uses what is known now (they accepted, came in as a connection, or are 1st-degree). Handy before a message for people who came in from different places.',
            fields: []
        },

        message: {
            label: 'Send a message',
            icon: 'bx bx-message-rounded-dots',
            color: '#556ee6',
            group: 'Messages',
            hint: 'A message you write, a saved one, or one the AI writes.',
            defaults: { mode: 'ai', text: '', templateId: null, instruction: 'A short, friendly message. Say one specific thing about their work. End with one easy question. Two or three sentences.\n' + FRIENDLY, approval: 'approve', delayHours: 0, onlyAfterSent: false },
            title: function (d, node, ctx) {
                if (d.mode === 'template') { return 'Saved message: ' + (pickLabel(ctx.messages, d.templateId) || '(pick one)'); }
                if (d.mode === 'welcome') { return d.approval === 'auto' ? 'The AI welcomes them (on its own)' : 'The AI welcomes them (you approve)'; }
                if (d.mode === 'ai') { return d.approval === 'auto' ? 'The AI writes a message (on its own)' : 'The AI writes a message (you approve)'; }
                return 'Message: ' + (clip(d.text, 50) || '(not written yet)');
            },
            summary: function (d) {
                const when = [parseInt(d.delayHours, 10) > 0 ? 'Goes out ' + dur(d.delayHours, 'hours') + ' after they get here' : '', d.onlyAfterSent ? 'Only if an earlier message went out' : ''].filter(Boolean).join(' · ');
                const what = d.mode === 'write' ? clip(d.text, 110) : d.mode === 'ai' ? clip(d.instruction, 110) : d.mode === 'welcome' ? 'A thank-you for connecting, from their profile' : '';
                return [what, when].filter(Boolean).join('\n');
            },
            editorNote: 'Only 1st-degree connections can get a message: anyone else moves on without one. It goes out within your daily message limit and only while Messages is switched on (Settings > What runs). If they reply before it goes out, it is not sent.',
            fields: function (d, node, ctx) {
                return [
                    { key: 'mode', type: 'radio', label: 'What to send', options: [
                        { value: 'write', label: 'Write it here' },
                        { value: 'template', label: 'A saved message', help: 'From LinkedIn > Messages.' },
                        { value: 'ai', label: 'Let the AI write it', help: 'A new message for each person, from your instruction and their profile.' },
                        { value: 'welcome', label: 'The AI\'s welcome after they accept', help: 'A short thank-you for connecting, from their profile, your voice (Settings > AI) and the Start step\'s "About these people". People who accepted more than 7 days before get none.' }
                    ] },
                    { key: 'text', type: 'textarea', rows: 7, label: 'Message', max: 8000, insertTokens: ctx.tokens, showIf: function (d) { return d.mode === 'write'; },
                      help: 'Merge fields like {first_name} are filled in for each person.' },
                    { key: 'templateId', type: 'select', label: 'Saved message', placeholder: '- Pick a message -', options: function () { return ctx.messages; },
                      showIf: function (d) { return d.mode === 'template'; }, help: ctx.messages.length ? '' : 'You have no saved messages yet.' },
                    { key: 'instruction', type: 'textarea', rows: 6, label: 'Tell the AI what to write', showIf: function (d) { return d.mode === 'ai'; },
                      help: 'It also reads "About me and my work" (flow settings), their profile and the messages before it.' },
                    { key: 'approval', type: 'radio', label: 'Before it goes out', options: APPROVAL, showIf: function (d) { return d.mode === 'ai' || d.mode === 'welcome'; } },
                    { key: 'delayHours', type: 'number', label: 'Send it after', suffix: 'hours', min: 0, max: 336, col: 6,
                      help: '0 = at once. It is written when they get here, so you can read it first.' },
                    { key: 'onlyAfterSent', type: 'checkbox', label: 'Only if an earlier message of this flow went out to them',
                      help: 'For a follow-up: nobody gets a follow-up to a message they never got.' }
                ];
            },
            actions: [{ label: 'Try it', icon: 'bx bx-bot', help: 'The AI writes one welcome for someone this flow found, to see how it reads. Not saved: each person gets their own.',
                showIf: function (d) { return d.mode === 'welcome'; }, run: tryAi('welcome') }]
        },

        wait: {
            label: 'Wait',
            icon: 'bx bx-time-five',
            color: '#f1b44c',
            group: 'Timing',
            hint: 'A random pause before the next step.',
            defaults: { min: 1, max: 2, unit: 'days', weekdaysOnly: true, activeHours: true },
            title: function (d) {
                const a = parseInt(d.min, 10) || 0, b = parseInt(d.max, 10) || 0;
                return 'Wait ' + (b > a ? a + ' to ' + dur(b, d.unit) : dur(a, d.unit));
            },
            summary: function (d) { return [d.weekdaysOnly ? 'Weekdays only' : '', d.activeHours ? 'then until my active hours' : ''].filter(Boolean).join(' · '); },
            editorNote: 'A random time in the range, so nothing looks automatic.',
            fields: [
                { key: 'min', type: 'number', label: 'At least', min: 1, max: 525600, col: 4 },
                { key: 'max', type: 'number', label: 'At most', min: 1, max: 525600, col: 4 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 4 },
                { key: 'weekdaysOnly', type: 'checkbox', label: 'Weekdays only (not Saturday or Sunday)' },
                { key: 'activeHours', type: 'checkbox', label: 'Then wait for my active hours (Settings)' }
            ]
        },

        wait_reply: {
            label: 'Wait for a reply',
            icon: 'bx bx-hourglass',
            color: '#50a5f1',
            group: 'Messages',
            hint: 'Splits into "Replied" and "No reply after ...".',
            defaults: { amount: 3, unit: 'days', weekdaysOnly: true },
            branches: function (d) { return [{ key: 'replied', label: 'Replied' }, { key: 'no_reply', label: 'No reply after ' + dur(d.amount, d.unit) }]; },
            continueBranch: 'no_reply',
            title: function (d) { return 'Wait up to ' + dur(d.amount, d.unit) + ' for a reply'; },
            summary: function (d) { return d.weekdaysOnly ? 'Weekdays only' : ''; },
            editorNote: 'Your messages are checked for their reply during your active hours. If they reply in time they go down "Replied" (an AI decision there can read it); if not, down "No reply".',
            fields: [
                { key: 'amount', type: 'number', label: 'Wait up to', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 },
                { key: 'weekdaysOnly', type: 'checkbox', label: 'Count weekdays only (not Saturday or Sunday)' }
            ]
        },

        decision: {
            label: 'AI decision',
            icon: 'bx bx-git-branch',
            color: '#7c5cdb',
            group: 'AI',
            hint: 'The AI reads their reply and picks a path.',
            defaults: function () {
                return {
                    instruction: '',
                    branches: [
                        { key: 'interested', label: 'Interested', description: 'They want to talk, know more about what I do, or ask for a call.' },
                        { key: 'question', label: 'A question', description: 'They ask me something about me or my work.' },
                        { key: 'not_now', label: 'Not now', description: 'Busy, maybe later, not interested, or just a thank-you.' }
                    ]
                };
            },
            branches: function (d) {
                return (d.branches || []).filter((b) => b.key !== 'other').map((b) => ({ key: b.key, label: b.label || 'Choice' })).concat([{ key: 'other', label: 'Anything else' }]);
            },
            continueBranch: 'other',
            title: function () { return 'If they replied...'; },
            summary: function (d) { return (d.branches || []).map((b) => b.label).filter(Boolean).concat(['Anything else']).join(' / '); },
            editorNote: 'The AI reads their newest reply and the messages before it, then picks one path and says why (you see it on the Review page and in their timeline). "Anything else" is always there for replies that fit no choice.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 3, label: 'Anything the AI should know? (optional)',
                  placeholder: 'e.g. A question about prices counts as "Interested".' },
                { key: 'branches', type: 'list', label: 'Choices', itemLabel: 'Choice', addLabel: 'Add a choice', min: 1, max: 10, keyField: 'key',
                  help: 'Give each one a short name and say when to pick it.',
                  newItem: function () { return { label: '', description: '' }; },
                  fields: [
                      { key: 'label', type: 'text', label: 'Name', max: 60, placeholder: 'e.g. Wants a call' },
                      { key: 'description', type: 'textarea', rows: 2, label: 'When to pick it', max: 300, placeholder: 'e.g. They ask for a call or a time to talk.' }
                  ] }
            ]
        },

        ai_reply: {
            label: 'AI reply',
            icon: 'bx bx-bot',
            color: '#e83e8c',
            group: 'AI',
            hint: 'The AI answers their reply.',
            defaults: {
                instruction: 'Answer their reply in 2 to 4 short sentences, like I would. Use only the facts given. If they want to talk, offer a short call and ask what time works.\n' + FRIENDLY,
                facts: '', approval: 'approve', delayMin: 20, delayMax: 90
            },
            title: function (d) { return d.approval === 'auto' ? 'The AI answers (sends on its own)' : 'The AI answers (you approve)'; },
            summary: function (d) {
                return clip(d.instruction, 100) + '\nGoes out ' + (parseInt(d.delayMin, 10) || 0) + ' to ' + (parseInt(d.delayMax, 10) || 0) + ' min later';
            },
            editorNote: 'If the AI is not sure what to say, it does not guess: the person waits for you on the Review page. Goes out only while Messages is switched on.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 5, label: 'How should the AI answer?' },
                { key: 'facts', type: 'textarea', rows: 4, label: 'Facts it may use (optional)', max: 4000,
                  placeholder: 'e.g. I build websites for small businesses. A call: https://...',
                  help: 'Plus "About me and my work" in the flow settings. The AI does not make up prices or promises.' },
                { key: 'approval', type: 'radio', label: 'Before it goes out', options: APPROVAL },
                { key: 'delayMin', type: 'number', label: 'Wait at least', suffix: 'min', min: 0, max: 1440, col: 6 },
                { key: 'delayMax', type: 'number', label: 'and at most', suffix: 'min', min: 0, max: 1440, col: 6 },
                { type: 'note', text: 'A random wait in that range makes it feel like a person answered.' }
            ]
        },

        check_comments: {
            label: 'Did they comment on my posts?',
            icon: 'bx bx-message-square-check',
            color: '#34c38f',
            group: 'Comments',
            hint: 'Splits into "Commented" and "No comment after ...".',
            defaults: { days: 7, lookbackDays: 14 },
            branches: function (d) { return [{ key: 'commented', label: 'Commented' }, { key: 'not_yet', label: 'No comment after ' + days(d.days) }]; },
            continueBranch: 'not_yet',
            title: function (d) { return 'Wait up to ' + days(d.days) + ' for a comment on my posts'; },
            editorNote: 'Looks at the comments on your own posts (read while Comments is on). If they comment, they go down "Commented" and "Reply to their comment" can answer it.',
            fields: [
                { key: 'days', type: 'number', label: 'Wait up to', suffix: 'days', min: 1, max: 60, col: 6 },
                { key: 'lookbackDays', type: 'number', label: 'Also count comments from', suffix: 'days before', min: 0, max: 60, col: 6 }
            ]
        },

        reply_comment: {
            label: 'Reply to their comment on my post',
            icon: 'bx bx-reply',
            color: '#7c5cdb',
            group: 'Comments',
            hint: 'The AI answers their comment under your post.',
            defaults: { instruction: 'Thank them by first name and answer what they said in one or two short sentences. If they asked something, answer it simply.\n' + FRIENDLY, approval: 'approve', like: true },
            title: function (d) { return d.approval === 'auto' ? 'The AI replies to their comment (on its own)' : 'The AI replies to their comment (you approve)'; },
            summary: function (d) { return clip(d.instruction, 100) + (d.like ? '\nAlso likes their comment' : ''); },
            editorNote: 'Answers their newest comment on one of your posts, as a reply under it.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 5, label: 'How should the AI reply?' },
                { key: 'approval', type: 'radio', label: 'Before it goes out', options: APPROVAL },
                { key: 'like', type: 'checkbox', label: 'Also like their comment' }
            ]
        },

        comment_answered: {
            label: 'Did they answer my comment?',
            icon: 'bx bx-conversation',
            color: '#50a5f1',
            group: 'Comments',
            hint: 'After "Comment on their recent post": did they reply to it?',
            defaults: { days: 5 },
            branches: function (d) { return [{ key: 'replied', label: 'Answered my comment' }, { key: 'no_reply', label: 'No answer after ' + days(d.days) }]; },
            continueBranch: 'no_reply',
            title: function (d) { return 'Wait up to ' + days(d.days) + ' for an answer to my comment'; },
            editorNote: 'Looks for their reply under the comment this flow left on their post.',
            fields: [
                { key: 'days', type: 'number', label: 'Wait up to', suffix: 'days', min: 1, max: 30, col: 6 }
            ]
        },

        notify: {
            label: 'Notify me / mark',
            icon: 'bx bx-bell',
            color: '#fd7e14',
            group: 'Other',
            hint: 'Tell you on the Review page, and set a stage.',
            defaults: { notify: true, message: '', stage: '' },
            title: function (d) { return d.message ? d.message : (d.notify ? 'Notify me' : 'Mark them'); },
            summary: function (d) { return [d.notify ? 'Shows on Review' : '', d.stage ? 'Stage: ' + d.stage : ''].filter(Boolean).join(' · '); },
            fields: [
                { key: 'notify', type: 'checkbox', label: 'Tell me on the Review page' },
                { key: 'message', type: 'text', label: 'Message', max: 500, placeholder: 'e.g. Wants a call: answer them today', showIf: function (d) { return d.notify; } },
                { key: 'stage', type: 'text', label: 'Stage (optional)', max: 60, placeholder: 'e.g. Call booked', help: 'A short word, shown in this flow\'s people list and timeline.' }
            ]
        },

        end: {
            label: 'End',
            icon: 'bx bx-stop-circle',
            color: '#74788d',
            group: 'Other',
            terminal: true,
            hint: 'The flow ends for this person.',
            defaults: { outcome: '' },
            title: function (d) { return d.outcome || 'End'; },
            fields: [
                { key: 'outcome', type: 'text', label: 'What happened (optional)', max: 120, placeholder: 'e.g. Not interested', help: 'Shown in their timeline.' }
            ]
        },

        goto: {
            label: 'Go to step',
            icon: 'bx bx-redo',
            color: '#343a40',
            group: 'Other',
            terminal: true,
            hint: 'Jump to another step, e.g. back to "If they replied...".',
            defaults: { target: '' },
            title: function (d, node, ctx, b) {
                const label = d.target ? b.nodeLabel(d.target) : '';
                return d.target ? 'Go to ' + (label || 'a step that was removed') : 'Go to... (pick a step)';
            },
            fields: [
                { key: 'target', type: 'node', label: 'Go to which step?', filter: function (n) { return n.kind !== 'start'; } },
                { type: 'note', text: 'For a loop, put a Wait or a "Wait for a reply" in it, so nobody gets messages back to back.' }
            ]
        }
    };

    // ==================== the comment flow's steps (fixed) ====================

    const range = (key) => (CTX.ranges && CTX.ranges[key]) || [0, 1000];
    const MENTION_HELP = {
        always: 'A post it cannot honestly tie to your work is skipped rather than forced.',
        fits: 'Posts about other things get a plain comment.',
        off: 'Comments never mention your work.'
    };
    const needs = (ok, version, what) => ok ? '' : ' Your Chrome extension cannot ' + what + ' yet: download version ' + version + ' in Settings, copy it over the old folder and press reload on it in chrome://extensions.';

    const POSTS_KINDS = {
        posts_start: {
            label: 'New posts from my people',
            icon: 'bx bx-news',
            color: '#34c38f',
            addable: false, fixed: true, single: true,
            defaults: { contacts: true, maxAgeDays: 7, checksPerDay: 25 },
            title: function () { return 'Look for fresh posts'; },
            summary: function (d, node, ctx) {
                // the search flows whose people get comments now: set to comment, and on (or "keep commenting while this flow is off")
                const flows = (ctx.searches || []).filter((s) => s.mode !== 'off' && (s.on || s.whileOff));
                return (flows.length ? flows.length + ' search flow(s)\' people' : 'No search flow\'s people yet')
                    + (d.contacts ? ', then my connections' : '')
                    + '\nPosts from the last ' + days(d.maxAgeDays) + ' · up to ' + (parseInt(d.checksPerDay, 10) || 0) + ' profiles a day';
            },
            editorNote: 'Every day it looks for fresh posts: first from the people of your search flows (at the stage each flow\'s Start step says under "Comment on their posts"), '
                + 'then, when they have nothing new, from your connections: in your home feed and on their profiles. A person\'s posts are looked at again only after 5 days, '
                + 'and the same person gets a comment at most every 10 days. Very short posts (under 40 characters) are left alone.',
            fields: function (d, node, ctx) {
                return [
                    { type: 'note', text: function () {
                        const list = ctx.searches || [];
                        if (!list.length) { return 'No search flow yet. In a flow that finds people with a LinkedIn search, set "Comment on their posts" in its Start step.'; }
                        return 'Search flows: ' + list.map((s) => s.flow + ' (' + s.label + (s.on ? '' : (s.whileOff && s.mode !== 'off' ? ', flow off, comments go on' : ', flow off')) + ')').join(' · ') + '. Change it in each flow\'s Start step.';
                    } },
                    { key: 'contacts', type: 'checkbox', label: 'When my flows\' people have nothing new, comment on my connections\' posts',
                      help: 'Keeps you visible to the people you already know.' + needs(ctx.readsFeed, ctx.feedVersion, 'read your feed') },
                    { key: 'maxAgeDays', type: 'number', label: 'Only posts from the last', suffix: 'days', min: range('engageMaxPostAgeDays')[0], max: range('engageMaxPostAgeDays')[1], col: 6 },
                    { key: 'checksPerDay', type: 'number', label: 'Profiles looked at a day', min: range('dailyPostChecks')[0], max: range('dailyPostChecks')[1], col: 6,
                      help: 'Only for looking at people one by one (most have not posted recently). The feed is read up to 8 times a day as well.' }
                ];
            }
        },

        post_comment: {
            label: 'The AI comments',
            icon: 'bx bx-comment-detail',
            color: '#7c5cdb',
            addable: false, fixed: true, single: true,
            defaults: { perDayMin: 8, perDayMax: 10, instruction: '', services: '', mention: 'fits', like: true, approval: 'approve' },
            title: function (d) { return d.approval === 'auto' ? 'The AI comments (sends on its own)' : 'The AI comments (you approve)'; },
            summary: function (d, node, ctx) {
                return (parseInt(d.perDayMin, 10) || 0) + ' to ' + (parseInt(d.perDayMax, 10) || 0) + ' a day, at random times' + (d.like ? ' · likes the post too' : '')
                    + '\nWhat I offer: ' + (pickLabel(ctx.mentions, d.mention) || 'Never').toLowerCase();
            },
            editorNote: 'Each morning a new random plan: a number of comments between the fewest and the most, each at a random time inside your active hours. '
                + 'The AI writes each one from the post and the person, in your voice (Settings > AI), and does not repeat itself. It skips posts about sensitive news, '
                + 'job ads and posts with nothing to add. Without AI, every comment waits for you.',
            fields: function (d, node, ctx) {
                return [
                    { key: 'perDayMin', type: 'number', label: 'Fewest a day', min: range('dailyCommentMin')[0], max: range('dailyCommentMin')[1], col: 6 },
                    { key: 'perDayMax', type: 'number', label: 'Most a day', min: range('dailyCommentMax')[0], max: range('dailyCommentMax')[1], col: 6 },
                    { key: 'instruction', type: 'textarea', rows: 3, max: 2000, label: 'How you like to comment (optional)',
                      placeholder: 'e.g. Share a quick tip from experience, or ask a question about what they wrote.' },
                    { key: 'mention', type: 'radio', label: 'Bring in what you offer', options: (ctx.mentions || []).map((m) => ({ value: m.value, label: m.label, help: MENTION_HELP[m.value] || '' })) },
                    { key: 'services', type: 'textarea', rows: 3, max: 2000, label: 'What you offer and how it helps', showIf: function (d) { return d.mention !== 'off'; },
                      placeholder: 'e.g. We build fast websites and online stores for small businesses, and set up online booking and payments.',
                      help: 'Never a pitch: one short line on how your work helps with what they posted, said as experience. No prices, links or "message me". Left blank, "About you and how you write" (Settings > AI) is used.' },
                    { key: 'like', type: 'checkbox', label: 'Like the post too' },
                    { key: 'approval', type: 'radio', label: 'Before a comment goes out', options: [
                        { value: 'approve', label: 'Let me approve it first', help: 'It waits below and on the Review page, where you can edit it.' },
                        { value: 'auto', label: 'Send on its own', help: 'Without AI, comments always wait for you.' }
                    ] }
                ];
            }
        },

        post_replies: {
            label: 'Answer replies to my comments',
            icon: 'bx bx-reply',
            color: '#e83e8c',
            addable: false, fixed: true, single: true,
            defaults: { on: true },
            title: function (d) { return d.on ? 'Like and answer replies under my comments' : 'Replies under my comments are not answered'; },
            summary: function (d) { return d.on ? 'Watched for 10 days · at most 3 answers a thread' : ''; },
            editorNote: 'Each post it commented on is looked at again for 10 days. The AI reads each reply and answers what it says a little later, as a person would, and likes it; '
                + 'a reply that is only an emoji gets a like and no answer. At most 3 answers in one thread, then it is yours to carry on. Replies already answered, and replies more '
                + 'than 5 days old when found, are left alone. Answers wait for your OK when comments do, and count toward "Comment replies a day" (Settings).',
            fields: function (d, node, ctx) {
                return [
                    { key: 'on', type: 'checkbox', label: 'Like and answer replies under my comments', help: needs(ctx.repliesSupported, ctx.repliesVersion, 'look for replies').trim() }
                ];
            }
        },

        end: {
            label: 'End',
            icon: 'bx bx-stop-circle',
            color: '#74788d',
            addable: false, fixed: true, single: true, terminal: true,
            defaults: { outcome: '' },
            title: function () { return 'Again tomorrow'; },
            fields: []
        }
    };

    // ==================== setup notes ====================

    function renderSetup(s) {
        const notes = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (!s.extension) {
            notes.push(box('warning', 'bx-plug', '<strong>The Chrome extension is not connected.</strong> Flows act through it. Connect it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        } else if (!s.newSteps) {
            notes.push(box('info', 'bx-download', '<strong>View, Follow and Like steps need the extension ' + esc(s.needVersion) + '</strong> (yours: ' + esc(s.version || 'unknown') + '). '
                + 'Download it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a> and press reload on it in chrome://extensions. People wait at those steps until then.'));
        }
        if (!s.messages && !POSTS) {
            notes.push(box('warning', 'bx-message-square-x', '<strong>Messages are switched off</strong> (Settings &gt; What runs). This flow\'s messages and AI replies wait at their step until you switch Messages on.'));
        }
        if (!s.ai) {
            notes.push(box('info', 'bx-bot', POSTS
                ? '<strong>No AI is set up.</strong> Every comment waits for your approval, and you write it. Add an AI provider in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a> for comments written from each post.'
                : '<strong>No AI is set up.</strong> A flow with AI steps cannot be switched on until you add an AI provider in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        }
        $('#liSetup').html(notes.join(''));
    }

    function renderReview(r) {
        if (!r) { return; }
        const n = (r.approvals || 0) + (r.needsYou || 0) + (r.notices || 0) + (r.comments || 0);
        $('#reviewBadge').text(n).toggleClass('d-none', n === 0);
    }

    // ==================== load, save, switch ====================

    function settingsPayload() {
        return {
            name: $('#flowName').val(),
            aboutMe: $('#aboutMe').val(),
            replyRule: $('input[name=replyRule]:checked').val() || 'continue',
            replyTarget: $('#replyTarget').val() || ''
        };
    }

    function fillReplyTargets(selected) {
        if (POSTS) { return; }
        const $sel = $('#replyTarget');
        const keep = selected !== undefined ? selected : $sel.val();
        let html = '<option value="">- Pick a step -</option>';
        (builder ? builder.nodes() : []).forEach(function (n) {
            if (n.kind !== 'start') {
                html += '<option value="' + esc(n.id) + '">' + esc(n.label) + '</option>';
            }
        });
        $sel.html(html).val(keep || '');
        $sel.prop('disabled', $('input[name=replyRule]:checked').val() !== 'goto');
    }

    function setSwitch(on) {
        $('#flowSwitch').prop('checked', on);
        $('#flowSwitchLabel').text(on ? (POSTS ? 'On: comments go out' : 'On: new people go in') : 'Off');
        if (builder) { builder.setLive(on); }   // the connectors flow while it is on
    }

    function save(flow, confirmed) {
        return new Promise(function (resolve) {
            const payload = $.extend({ id: FLOW_ID, graph: JSON.stringify(flow), confirm: confirmed ? 1 : 0 }, settingsPayload());
            post(U.save, payload).done(function (res) {
                if (!res.success) {
                    toastr.error(res.message);
                    resolve(false);
                    return;
                }
                builder.setFlow(res.data.graph, { keepHistory: true, validate: false });
                builder.setProblems({ errors: res.data.errors, warnings: res.data.warnings });
                builder.setStats(res.data.stats);
                fillReplyTargets();
                document.title = res.data.flow.name + ' - LinkedIn Flow';
                if (res.data.errors.length) {
                    toastr.warning(res.message);
                } else {
                    toastr.success(res.message);
                }
                resolve(true);
            }).fail(function (xhr) {
                const r = xhr.responseJSON || {};
                if (xhr.status === 409 && r.data && r.data.needsConfirm) {
                    builder.confirm({ title: 'Some people are at steps you removed', text: r.message, okText: 'Save anyway', danger: true }).then(function (ok) {
                        if (ok) {
                            save(flow, true).then(resolve);
                        } else {
                            resolve(false);
                        }
                    });
                    return;
                }
                if (r.data && r.data.errors) {
                    builder.setProblems({ errors: r.data.errors, warnings: r.data.warnings || [] });
                }
                fail(xhr, 'Could not save the flow.');
                resolve(false);
            });
        });
    }

    function validate(flow) {
        return new Promise(function (resolve) {
            post(U.check, { id: FLOW_ID, graph: JSON.stringify(flow) }).done(function (res) {
                resolve(res.success ? res.data : null);
            }).fail(function () {
                resolve(null);
            });
        });
    }

    function start() {
        $.get(U.get, { id: FLOW_ID }).done(function (res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            const d = res.data;
            CTX.searches = d.searches || [];
            builder = AiFlowBuilder.create(document.getElementById('flowBuilder'), {
                kinds: POSTS ? POSTS_KINDS : KINDS,
                flow: d.graph,
                stats: d.stats,
                live: !!d.flow.on,
                context: CTX,
                height: 'calc(100vh - 230px)',
                validate: validate,
                onSave: save,
                onChange: function () { fillReplyTargets(); }
            });
            builder.setProblems({ errors: d.errors, warnings: d.warnings });
            fillReplyTargets(d.flow.replyTarget);
            renderSetup(d.setup);
            renderReview(d.review);
            setSwitch(d.flow.on);
            builder.markSaved();
        }).fail(function (xhr) {
            $('#flowBuilder').html('<p class="text-danger text-center py-5 mb-0">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the flow.') + '</p>');
        });
    }

    function refreshNumbers() {
        $.get(U.get, { id: FLOW_ID }).done(function (res) {
            if (res.success && builder) {
                builder.setStats(res.data.stats);
                renderReview(res.data.review);
            }
        });
    }

    $('#flowName, #aboutMe').on('input', function () {
        if (builder) { builder.setDirty(true); }
    });

    $('input[name=replyRule], #replyTarget').on('change', function () {
        $('#replyTarget').prop('disabled', $('input[name=replyRule]:checked').val() !== 'goto');
        if (builder) { builder.setDirty(true); }
    });

    $('#flowSwitch').on('change', function () {
        const on = this.checked;
        const $sw = $(this).prop('disabled', true);
        const send = function () {
            post(U.toggle, { id: FLOW_ID, on: on ? 1 : 0 }).done(function (res) {
                if (res.success) {
                    setSwitch(res.data.flow.on);
                    toastr.success(res.message, '', { timeOut: 9000 });
                } else {
                    setSwitch(!on);
                    toastr.error(res.message, '', { timeOut: 9000 });
                }
            }).fail(function (xhr) {
                setSwitch(!on);
                const r = xhr.responseJSON || {};
                if (r.data && r.data.errors && builder) {
                    builder.setProblems({ errors: r.data.errors, warnings: [] });
                }
                fail(xhr, 'Could not switch the flow.');
            }).always(function () {
                $sw.prop('disabled', false);
            });
        };
        if (on && builder && builder.isDirty()) {
            builder.save().then(function (ok) {
                if (ok) {
                    send();
                } else {
                    setSwitch(false);
                    $sw.prop('disabled', false);
                }
            });
        } else {
            send();
        }
    });

    // ==================== people in the flow ====================

    const STATUS_BADGE = { active: 'bg-primary', approval: 'bg-warning text-dark', needs_you: 'bg-danger', done: 'bg-success', stopped: 'bg-secondary' };

    function loadRuns() {
        $.get(U.runs, { id: FLOW_ID, status: showRuns }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const runs = res.data.runs;
            if (!runs.length) {
                $('#runRows').html('<tr><td colspan="5" class="text-center py-4"><p class="text-dark mb-1">Nobody here.</p><small class="text-secondary">People go in when the flow is on, a few at a time.</small></td></tr>');
                return;
            }
            $('#runRows').html(runs.map(function (r) {
                const name = r.url ? '<a href="' + esc(r.url) + '" target="_blank" rel="noopener" class="fw-semibold text-dark">' + esc(r.name) + '</a>' : '<span class="fw-semibold text-dark">' + esc(r.name) + '</span>';
                return '<tr>'
                    + '<td>' + name + (r.stage ? ' <span class="badge bg-light text-dark">' + esc(r.stage) + '</span>' : '')
                    + '<br><small class="text-secondary">' + esc(r.source) + (r.headline ? ' · ' + esc(r.headline) : '') + '</small></td>'
                    + '<td><span class="text-dark small">' + esc(r.step || '-') + '</span>' + (r.note ? '<br><small class="text-secondary">' + esc(r.note) + '</small>' : '') + '</td>'
                    + '<td>' + badge(STATUS_BADGE[r.status] || 'bg-light text-dark', r.statusLabel) + '</td>'
                    + '<td class="text-secondary small">' + esc(r.next || '-') + '</td>'
                    + '<td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-light open-timeline" data-run="' + r.id + '"><i class="bx bx-history me-1"></i>Timeline</button></td>'
                    + '</tr>';
            }).join(''));
        }).fail(function (xhr) {
            fail(xhr, 'Could not load the people.');
        });
    }

    const EVENT_ICON = { enter: 'bx-log-in', step: 'bx-right-arrow-alt', branch: 'bx-git-branch', sent: 'bx-send', done: 'bx-check', reply: 'bx-message-dots',
        approval: 'bx-task', wait: 'bx-time-five', skipped: 'bx-skip-next', notice: 'bx-bell', error: 'bx-error-circle', end: 'bx-flag' };

    function openTimeline(runId) {
        $('#timelineBody').html('<div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div>');
        $('#timelineFoot').html('<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>');
        $('#timelineModal').modal('show');
        $.get(U.timeline, { run: runId }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const r = res.data.run;
            const live = ['active', 'approval', 'needs_you'].includes(r.status);
            $('#timelineTitle').html('<i class="bx bx-history text-primary me-2"></i>' + esc(r.name || 'LinkedIn member'));
            let html = '<p class="text-dark mb-1">' + badge(STATUS_BADGE[r.status] || 'bg-light text-dark', r.statusLabel) + ' <span class="ms-1">' + esc(r.step || '') + '</span>'
                + (r.stage ? ' <span class="badge bg-light text-dark">' + esc(r.stage) + '</span>' : '') + '</p>'
                + (r.headline ? '<p class="text-secondary small mb-2">' + esc(r.headline) + '</p>' : '')
                + (r.note ? '<div class="alert alert-warning py-2 text-dark small">' + esc(r.note) + '</div>' : '')
                + (r.url ? '<p class="small mb-3"><a href="' + esc(r.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open their LinkedIn profile</a></p>' : '');
            html += '<div class="sec"><h6>What happened</h6><div class="timeline">' + (res.data.events.map(function (e) {
                return '<div><span>' + esc(e.at) + (e.step ? ' · ' + esc(e.step) : '') + '</span>'
                    + '<i class="bx ' + (EVENT_ICON[e.type] || 'bx-dots-horizontal-rounded') + ' text-primary me-1"></i><span class="d-inline text-dark" style="font-size:.88rem">' + esc(e.summary) + '</span>'
                    + (e.text ? '<div class="pre mt-1">' + esc(e.text) + '</div>' : '')
                    + '</div>';
            }).join('') || '<p class="text-secondary mb-0">Nothing yet.</p>') + '</div></div>';
            $('#timelineBody').html(html);
            if (live) {
                $('#timelineFoot').html(
                    (r.status === 'needs_you' ? '<button type="button" class="btn btn-primary run-do" data-do="retry" data-run="' + r.id + '"><i class="bx bx-revision me-1"></i>Retry</button>'
                        + '<button type="button" class="btn btn-light run-do" data-do="skip" data-run="' + r.id + '"><i class="bx bx-skip-next me-1"></i>Skip this step</button>' : '')
                    + '<button type="button" class="btn btn-outline-danger run-do" data-do="stop" data-run="' + r.id + '"><i class="bx bx-stop-circle me-1"></i>Stop the flow for them</button>'
                    + '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>');
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not load the timeline.');
        });
    }

    $(document).on('click', '.open-timeline', function () { openTimeline($(this).data('run')); });

    $('#timelineFoot').on('click', '.run-do', function () {
        const $btn = $(this);
        const what = $btn.data('do');
        const go = function () {
            busy($btn, true);
            post(U.runAction, { run: $btn.data('run'), do: what }).done(function (res) {
                if (res.success) {
                    toastr.success(res.message);
                    $('#timelineModal').modal('hide');
                    loadRuns();
                    refreshNumbers();
                } else {
                    toastr.error(res.message);
                }
            }).fail(function (xhr) {
                fail(xhr, 'Could not do that.');
            }).always(function () {
                busy($btn, false);
            });
        };
        if (what === 'stop') {
            AiFlowBuilder.confirm({ title: 'Stop the flow for them?', text: 'Nothing more is sent to them by this flow, and they do not go into another flow.', okText: 'Stop', danger: true })
                .then(function (ok) { if (ok) { go(); } });
        } else {
            go();
        }
    });

    $('[data-show]').on('click', function () {
        $('[data-show]').removeClass('active');
        $(this).addClass('active');
        showRuns = $(this).data('show');
        loadRuns();
    });

    $('#refreshRuns').on('click', function () {
        loadRuns();
        refreshNumbers();
    });

    start();
    if (POSTS) {
        // the comments list (and the Review badge when its numbers change)
        $(document).on('li:engage-counts', refreshNumbers);
@include('linkedin._engage-list-script', ['hasAi' => $hasAi])
    } else {
        loadRuns();
    }
});
</script>
@endsection
