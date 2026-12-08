@extends('layouts.master')

@section('title') LinkedIn Engage @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    #li .quote.clamp { max-height: 9.2rem; overflow: hidden; }
</style>
@endsection

@php
    $ranges = \App\Models\LinkedinSetting::LIMIT_RANGES;
    $engagingCampaigns = $campaigns->filter(fn ($c) => ($c->engageMode ?: 'off') !== 'off');
    $statusBadges = \App\Models\LinkedinCampaign::STATUS_BADGES;
    $statusLabels = \App\Models\LinkedinCampaign::STATUSES;
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Engage @endslot
    @endcomponent

    <div id="li">
        @unless ($settings->engageEnabled)
            <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-info-circle fs-4"></i>
                <div class="text-dark">
                    <strong>Engage is switched off.</strong> Nothing is read or commented on until you switch it on below. You can set it up first.
                </div>
            </div>
        @endunless
        @unless ($hasAi)
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-bot fs-4"></i>
                <div class="text-dark">
                    <strong>No AI is set up.</strong> Without it, every comment waits for your approval and starts from one of your saved
                    "Comment on their post" messages ({{ $commentTemplates }} saved{{ $commentTemplates < 1 ? ', so you write each comment yourself' : '' }}).
                    Set up the AI in <a href="{{ route('linkedin-settings.index') }}" class="fw-semibold">Settings</a> for comments written from each post,
                    or add messages in <a href="{{ route('linkedin-messages.index') }}" class="fw-semibold">Messages</a>.
                </div>
            </div>
        @endunless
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
        @if ($engagingCampaigns->isEmpty())
            <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-target-lock fs-4"></i>
                <div class="text-dark">
                    <strong>No campaign is set to comment on its people's posts yet.</strong> Open a campaign in
                    <a href="{{ route('linkedin-campaigns.index') }}" class="fw-semibold">Campaigns</a>, choose "Comment on their posts", and save.
                </div>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <h4 class="card-title mb-1 text-dark">Comment on your target customers' posts</h4>
                <p class="text-dark mb-2">The extension looks at the recent posts of people in your campaigns (you choose which campaigns, and before or after connecting), and when they have nothing, your own connections',
                    the AI writes a comment specific to each post and person in your voice, and the comments go out at random times through the day.</p>
                <p class="text-secondary small mb-0"><i class="bx bx-error-circle me-1"></i>Comments are public and carry your name. LinkedIn treats automated engagement as against its rules,
                    so keep the numbers low, and use "Hold each comment for my approval" until you trust what the AI writes.</p>
            </div>
        </div>

        <div class="row">
            {{-- Today --}}
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-shuffle me-1"></i>Today</h5>
                        @if ($plan['rest'])
                            <p class="text-dark mb-1"><b>Day off today.</b></p>
                            <p class="text-secondary mb-0">{{ $plan['reason'] }}. No comments go out today.</p>
                        @else
                            <div class="row g-2 mb-3">
                                <div class="col-6"><div class="stat"><div><b>{{ number_format($usage['commentsToday']) }} <small class="d-inline">/ {{ number_format($plan['comments']) }}</small></b><span>comments today / planned</span></div></div></div>
                                <div class="col-6"><div class="stat"><div><b>{{ number_format($usage['postChecksToday']) }} <small class="d-inline">/ {{ number_format((int) $settings->dailyPostChecks) }}</small></b><span>profiles looked at</span></div></div></div>
                            </div>
                            <ul class="small text-dark mb-0 ps-3">
                                @if ($plan['comments'] > 0)
                                    <li>{{ $plan['nextComment'] ? 'Next comment after ' . $plan['nextComment'] . '.' : 'All of today\'s planned times have come; ready comments go out at the next free moment.' }}</li>
                                @else
                                    <li>No comments planned today{{ $settings->engageEnabled ? '' : ' (Engage is off)' }}.</li>
                                @endif
                                @if ($plan['start'] && $plan['end'])
                                    <li>Today's window: {{ $plan['start'] }} – {{ $plan['end'] }} (Philippine time).</li>
                                @endif
                            </ul>
                        @endif
                        <p class="sub mt-3 mb-0">A new random plan is made each morning: a random number of comments between your minimum and maximum, each at a random time.</p>
                    </div>
                </div>

                {{-- Campaigns --}}
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-target-lock me-1"></i>Campaigns</h5>
                            <a href="{{ route('linkedin-campaigns.index') }}" class="btn btn-sm btn-outline-primary">Change</a>
                        </div>
                        @forelse ($campaigns as $c)
                            @php $mode = $c->engageMode ?: 'off'; @endphp
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 border-bottom">
                                <div class="min-w-0">
                                    <span class="text-dark fw-semibold">{{ $c->name }}</span>
                                    <span class="badge {{ $statusBadges[$c->status] ?? 'bg-secondary' }}">{{ $statusLabels[$c->status] ?? $c->status }}</span>
                                </div>
                                <span class="badge {{ $mode === 'off' ? 'bg-light text-dark' : 'bg-primary' }}"><i class="bx bx-conversation me-1"></i>{{ $engageModes[$mode] ?? $mode }}</span>
                            </div>
                        @empty
                            <p class="text-secondary mb-0">No campaigns yet. Make one in <a href="{{ route('linkedin-campaigns.index') }}">Campaigns</a>.</p>
                        @endforelse
                        <p class="sub mt-2 mb-0">Only running campaigns are used.</p>
                    </div>
                </div>
            </div>

            {{-- Settings --}}
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-cog me-1"></i>How it comments</h5>
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" id="engageEnabled" {{ $settings->engageEnabled ? 'checked' : '' }}>
                            <label class="form-check-label text-dark fw-semibold" for="engageEnabled">Comment on target customers' posts</label>
                        </div>
                        <form id="fEngage" novalidate>
                            <div class="row g-3">
                                <div class="col-6 col-md-3">
                                    <label class="form-label text-dark" for="dailyCommentMin">Fewest a day</label>
                                    <input type="number" class="form-control" id="dailyCommentMin" name="dailyCommentMin" value="{{ (int) $settings->dailyCommentMin }}" min="{{ $ranges['dailyCommentMin'][0] }}" max="{{ $ranges['dailyCommentMin'][1] }}" required>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label text-dark" for="dailyCommentMax">Most a day</label>
                                    <input type="number" class="form-control" id="dailyCommentMax" name="dailyCommentMax" value="{{ (int) $settings->dailyCommentMax }}" min="{{ $ranges['dailyCommentMax'][0] }}" max="{{ $ranges['dailyCommentMax'][1] }}" required>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label text-dark" for="dailyPostChecks">Profiles looked at a day</label>
                                    <input type="number" class="form-control" id="dailyPostChecks" name="dailyPostChecks" value="{{ (int) $settings->dailyPostChecks }}" min="{{ $ranges['dailyPostChecks'][0] }}" max="{{ $ranges['dailyPostChecks'][1] }}" required>
                                </div>
                                <div class="col-6 col-md-3">
                                    <label class="form-label text-dark" for="engageMaxPostAgeDays">Posts from the last (days)</label>
                                    <input type="number" class="form-control" id="engageMaxPostAgeDays" name="engageMaxPostAgeDays" value="{{ (int) $settings->engageMaxPostAgeDays }}" min="{{ $ranges['engageMaxPostAgeDays'][0] }}" max="{{ $ranges['engageMaxPostAgeDays'][1] }}" required>
                                </div>
                                <div class="col-12">
                                    <div class="form-text mt-0">Each day takes a random number of comments between the fewest and the most. "Profiles looked at a day" limits only looking at people one by one (most of them have not posted recently);
                                        with comments on your connections switched on, your feed is also read, up to {{ \App\Services\Linkedin\LinkedinPlanner::FEED_READS_A_DAY }} times a day, which finds far more fresh posts. Older posts are left alone.</div>
                                </div>
                                <div class="col-md-7">
                                    <label class="form-label text-dark" for="engageApproval">Before a comment goes out</label>
                                    <select class="form-select" id="engageApproval" name="engageApproval">
                                        <option value="review" {{ $settings->engageApproval === 'review' ? 'selected' : '' }}>Hold each comment for my approval</option>
                                        <option value="auto" {{ $settings->engageApproval === 'auto' ? 'selected' : '' }}>Send AI comments by themselves</option>
                                    </select>
                                    <div class="form-text">{{ $hasAi ? 'Without AI, comments are always held, whatever this says.' : 'No AI is set up, so every comment is held for now.' }}</div>
                                </div>
                                <div class="col-md-5 d-flex align-items-center">
                                    <div class="form-check mt-md-3">
                                        <input class="form-check-input" type="checkbox" id="engageLike" {{ $settings->engageLike ? 'checked' : '' }}>
                                        <label class="form-check-label text-dark" for="engageLike">Like the post too</label>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <div class="form-check form-switch mb-1">
                                        <input class="form-check-input" type="checkbox" id="engageContacts" {{ $settings->engageContacts ? 'checked' : '' }}>
                                        <label class="form-check-label text-dark" for="engageContacts">When my prospects have nothing to comment on, comment on my connections' posts</label>
                                    </div>
                                    <div class="form-text mt-0">
                                        Keeps you visible to the people you already know: their fresh posts are found in your feed and on their profiles. Your campaigns' people always come first.
                                        {{ number_format($contactsKnown) }} of your connections known so far.
                                        @if (! $readsFeed)
                                            <span class="text-danger">Your Chrome extension is {{ $settings->agentVersion ? 'version ' . $settings->agentVersion : 'an older version' }}: it cannot read your feed{{ $readsContacts ? '' : ' or all your connections' }}.
                                            Download version {{ $feedVersion }} in <a href="{{ route('linkedin-settings.index') }}">Settings</a>, copy it over the old folder, and press reload on it in chrome://extensions.</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="col-12">
                                    <div class="form-check form-switch mb-1">
                                        <input class="form-check-input" type="checkbox" id="engageReplies" {{ $settings->engageReplies !== false ? 'checked' : '' }}>
                                        <label class="form-check-label text-dark" for="engageReplies">When someone replies to a comment Engage posted for me, like their reply and answer it</label>
                                    </div>
                                    <div class="form-text mt-0">
                                        Each prospect's or connection's post you comment on here is looked at again for {{ \App\Services\Linkedin\LinkedinEngageReplies::WATCH_DAYS }} days. The AI reads each reply and answers what it says, a little later, as a person would;
                                        the answer waits for your OK when comments do ("Before a comment goes out"). At most {{ \App\Services\Linkedin\LinkedinEngageReplies::ANSWERS_PER_THREAD }} answers in one thread, then it is yours to carry on.
                                        Answers count toward "Comment replies a day" in Settings. Comments on your own posts are answered under Comments.
                                        @if (! $repliesSupported)
                                            <span class="text-danger">Your Chrome extension is {{ $settings->agentVersion ? 'version ' . $settings->agentVersion : 'an older version' }}: it cannot look for replies yet.
                                            Download version {{ $repliesVersion }} in <a href="{{ route('linkedin-settings.index') }}">Settings</a>, copy it over the old folder, and press reload on it in chrome://extensions.</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="engageInstructions">How you like to comment</label>
                                    <textarea class="form-control" id="engageInstructions" name="engageInstructions" rows="3" maxlength="2000"
                                              placeholder="e.g. Share a quick tip from experience, or ask a question about what they wrote.">{{ $settings->engageInstructions }}</textarea>
                                    <div class="form-text">The AI also uses "About you and how you write" from Settings. It skips posts about sensitive news, job ads and posts with nothing to add.</div>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label text-dark" for="engageMention">Bring in what you offer</label>
                                    <select class="form-select" id="engageMention" name="engageMention">
                                        @foreach (\App\Models\LinkedinSetting::ENGAGE_MENTIONS as $value => $label)
                                            <option value="{{ $value }}" {{ ($settings->engageMention ?: 'off') === $value ? 'selected' : '' }}>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <div class="form-text" id="engageMentionHelp"></div>
                                </div>
                                <div class="col-md-7">
                                    <label class="form-label text-dark" for="engageServices">What you offer and how it helps</label>
                                    <textarea class="form-control" id="engageServices" name="engageServices" rows="3" maxlength="2000"
                                              placeholder="e.g. We build fast websites and online stores for small businesses, and set up online booking and payments so owners spend less time answering the same messages.">{{ $settings->engageServices }}</textarea>
                                    <div class="form-text">Never a pitch: one short line on how your work helps with what they posted, said as experience. No prices, links or "message me". Left blank, "About you and how you write" is used.</div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3" id="engageSave"><i class="bx bx-save me-1"></i>Save</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        {{-- The comments --}}
        <div class="card">
            <div class="card-body">
                <div class="bar">
                    <div class="chips" id="liTabs"></div>
                    <button type="button" class="btn btn-sm btn-primary push" id="liCheckNow" title="Look at {{ \App\Services\Linkedin\LinkedinPlanner::ENGAGE_NOW_PROFILES }} target customers' recent posts now, whatever the hours and today's plan"><i class="bx bx-search-alt me-1"></i>Check posts now</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="liRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
                </div>
                <div id="liRound" class="alert d-none mb-3" role="status"></div>
                <div id="liList"><div class="skel"></div><div class="skel"></div></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const U = {
        data: @json(route('linkedin-engage.data')),
        action: @json(route('linkedin-engage.action')),
        replyAction: @json(route('linkedin-engage.reply-action')),
        checkReplies: @json(route('linkedin-engage.check-replies')),
        checkNow: @json(route('linkedin-engage.check-now')),
        checkStop: @json(route('linkedin-engage.check-stop')),
        save: @json(route('linkedin-settings.save')),
    };
    const HAS_AI = @json($hasAi);
    const MAX = 1250;
    const TABS = [['review', 'Needs your OK'], ['queued', 'Queued'], ['commented', 'Commented'], ['replies', 'Replies to you'], ['other', 'Skipped / failed']];
    let tab = 'review';
    let rows = [];

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    $('#engageEnabled').on('change', function () {
        const $sw = $(this), on = $sw.is(':checked');
        post(U.save, { section: 'engage', engageEnabled: on ? 1 : 0 })
            .done((r) => toastr.success(on ? 'Engage switched on.' : 'Engage switched off.'))
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not save.'); });
    });

    const MENTION_HELP = {
        always: 'A post it cannot honestly tie to your work is skipped rather than forced.',
        fits: 'Posts about other things get a plain comment.',
        off: 'Comments never mention your work.',
    };
    function mentionHelp() { $('#engageMentionHelp').text(MENTION_HELP[$('#engageMention').val()] || ''); }
    $('#engageMention').on('change', mentionHelp);
    mentionHelp();

    $('#fEngage').on('submit', function (e) {
        e.preventDefault();
        const $btn = $('#engageSave');
        busy($btn, true, 'Saving');
        post(U.save, {
            section: 'engage',
            dailyCommentMin: $('#dailyCommentMin').val(),
            dailyCommentMax: $('#dailyCommentMax').val(),
            dailyPostChecks: $('#dailyPostChecks').val(),
            engageMaxPostAgeDays: $('#engageMaxPostAgeDays').val(),
            engageApproval: $('#engageApproval').val(),
            engageLike: $('#engageLike').is(':checked') ? 1 : 0,
            engageContacts: $('#engageContacts').is(':checked') ? 1 : 0,
            engageReplies: $('#engageReplies').is(':checked') ? 1 : 0,
            engageInstructions: $('#engageInstructions').val(),
            engageMention: $('#engageMention').val(),
            engageServices: $('#engageServices').val(),
        })
            .done((r) => toastr.success(r.message || 'Saved.', '', { timeOut: 7000 }))
            .fail((xhr) => fail(xhr, 'Could not save.'))
            .always(() => busy($btn, false));
    });

    // ------------------------------------------------------------------
    // The comments
    // ------------------------------------------------------------------

    function tabChips(counts) {
        counts = counts || {};
        $('#liTabs').html(TABS.map(([key, label]) => {
            const n = counts[key] || 0;
            const hot = (key === 'review' && n > 0) || (key === 'replies' && (counts.repliesHeld || 0) > 0);
            return '<button type="button" class="chip' + (tab === key ? ' is-on' : '') + (hot ? ' is-hot' : '') + '" data-tab="' + esc(key) + '">' + esc(label) + ' <span class="n">' + esc(num(n)) + '</span></button>';
        }).join(''));
    }

    function card(e) {
        const head = '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
            + '<div class="min-w-0">'
            +   '<h6>' + esc(e.authorName) + '</h6>'
            +   (e.authorHeadline ? '<div class="meta text-truncate" style="max-width: 36rem;">' + esc(e.authorHeadline) + '</div>' : '')
            +   '<div class="meta">' + (e.contact ? 'Your connection · ' : (e.campaign ? 'Campaign: ' + esc(e.campaign) + ' · ' : '')) + (e.posted ? 'Posted ' + esc(e.posted) : 'Post date unknown')
            +     (e.postUrl ? ' · <a href="' + esc(e.postUrl) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '') + '</div>'
            + '</div>'
            + '<div class="text-end">' + badge(e.statusBadge, e.statusLabel) + '</div>'
            + '</div>';
        const long = String(e.postText || '').length > 420 || String(e.postText || '').split('\n').length > 6;
        const quote = '<div class="quote' + (long ? ' clamp' : '') + '" data-quote="' + esc(e.id) + '">' + esc(e.postText || '') + '</div>'
            + (long ? '<a href="#" class="small" data-more="' + esc(e.id) + '">Show more</a>' : '');
        const notes = (e.statusNote ? '<div class="meta mt-2"><i class="bx bx-info-circle me-1"></i>' + esc(e.statusNote) + '</div>' : '')
            + (e.lastError ? '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1"></i>' + esc(e.lastError) + '</div>' : '');

        let body = '';
        if (e.status === 'commented') {
            const replies = e.replyCount > 0 ? num(e.replyCount) + (e.replyCount === 1 ? ' reply' : ' replies') + ' under it' : 'No replies yet';
            const looked = e.repliesChecked ? ' · looked ' + esc(e.repliesChecked) : '';
            const next = e.repliesNext ? ' · next look around ' + esc(e.repliesNext) : (e.repliesChecked ? ' · no longer watched' : '');
            body = '<div class="meta mt-2 mb-1">Commented' + (e.commented ? ' ' + esc(e.commented) : '') + (e.liked ? ' ' + badge('bg-info text-white', 'Liked') : '') + '</div>'
                + '<div class="reply">' + esc(e.commentText || '') + '</div>'
                + '<div class="d-flex flex-wrap align-items-center gap-2 mt-2">'
                +   '<span class="meta"><i class="bx bx-message-rounded-dots me-1"></i>' + esc(replies) + looked + next + '</span>'
                +   '<button type="button" class="btn btn-sm btn-outline-primary" data-check-replies="' + esc(e.id) + '" title="Look under your comment for replies at the extension\'s next step"><i class="bx bx-search-alt me-1"></i>Check replies now</button>'
                + '</div>';
        } else if (e.editable) {
            body = '<div class="d-flex justify-content-between align-items-end mt-3">'
                +   '<label class="form-label text-dark small mb-1" for="c' + esc(e.id) + '">Your comment</label>'
                +   '<span class="counter" data-counter="' + esc(e.id) + '"></span>'
                + '</div>'
                + '<textarea class="form-control mb-2" id="c' + esc(e.id) + '" rows="3" maxlength="' + MAX + '" data-text="' + esc(e.id) + '" placeholder="'
                +   (e.commentText ? '' : (awaitsAi(e) ? 'The AI is writing this comment…' : 'Write a comment about what they posted…')) + '">' + esc(e.commentText || '') + '</textarea>'
                + '<div class="meta mb-2 d-none" data-writing="' + esc(e.id) + '"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is writing this comment from their post…</div>'
                + '<div class="small text-danger mb-2 d-none" data-autoerr="' + esc(e.id) + '"></div>'
                + '<div class="d-flex flex-wrap align-items-center gap-2">'
                +   '<button type="button" class="btn btn-sm btn-success" data-approve="' + esc(e.id) + '"><i class="bx bx-check me-1"></i>' + (e.status === 'queued' ? 'Save' : 'Approve') + '</button>'
                +   '<button type="button" class="btn btn-sm btn-primary" data-now="' + esc(e.id) + '" title="Post this comment at the extension\'s next step, whatever the hours and today\'s plan"><i class="bx bx-send me-1"></i>Comment now</button>'
                +   '<button type="button" class="btn btn-sm btn-outline-primary" data-draft="' + esc(e.id) + '"' + (HAS_AI ? '' : ' disabled title="Set up the AI in Settings first"') + '><i class="bx bx-bot me-1"></i>Write with AI</button>'
                +   (e.status !== 'skipped' ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-skip="' + esc(e.id) + '">Skip</button>' : '')
                +   '<div class="form-check ms-sm-2 mb-0"><input class="form-check-input" type="checkbox" id="l' + esc(e.id) + '" data-like="' + esc(e.id) + '"' + (e.likeIt ? ' checked' : '') + '>'
                +     '<label class="form-check-label small text-dark" for="l' + esc(e.id) + '">Like the post too</label></div>'
                + '</div>'
                + (e.status === 'queued' ? '<div class="meta mt-2"><i class="bx bx-time-five me-1"></i>Goes out at one of today\'s planned times.</div>' : '');
        }
        return '<div class="item" data-engagement="' + esc(e.id) + '">' + head + quote + notes + body + '</div>';
    }

    // A reply someone wrote under one of your comments, and your answer to it.
    function replyCard(r) {
        const key = 'r' + r.id;
        const head = '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
            + '<div class="min-w-0">'
            +   '<h6>' + esc(r.authorName) + ' <span class="meta fw-normal">replied to your comment on ' + esc(r.postAuthor) + '\'s post</span></h6>'
            +   (r.authorHeadline ? '<div class="meta text-truncate" style="max-width: 36rem;">' + esc(r.authorHeadline) + '</div>' : '')
            +   '<div class="meta">' + (r.written ? 'Written ' + esc(r.written) : (r.found ? 'Found ' + esc(r.found) : ''))
            +     (r.link ? ' · <a href="' + esc(r.link) + '" target="_blank" rel="noopener">Open on LinkedIn <i class="bx bx-link-external"></i></a>' : '') + '</div>'
            + '</div>'
            + '<div class="text-end">' + badge(r.statusBadge, r.statusLabel) + '</div>'
            + '</div>';
        const mine = r.myComment
            ? '<div class="meta mb-1">Your comment</div><div class="quote clamp mb-2" style="max-height: 4.6rem;">' + esc(r.myComment) + '</div>' : '';
        const theirs = '<div class="meta mb-1">Their reply</div><div class="reply">' + esc(r.body || '') + '</div>';
        const notes = (r.statusNote ? '<div class="meta mt-2"><i class="bx bx-info-circle me-1"></i>' + esc(r.statusNote) + '</div>' : '')
            + (r.lastError ? '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1"></i>' + esc(r.lastError) + '</div>' : '');

        let body = '';
        if (r.status === 'replied') {
            body = '<div class="meta mt-3 mb-1">' + (r.likeOnly ? 'Liked' : 'Answered') + (r.answered ? ' ' + esc(r.answered) : '')
                + (r.liked && !r.likeOnly ? ' ' + badge('bg-info text-white', 'Liked') : '') + '</div>'
                + (r.replyText && !r.likeOnly ? '<div class="reply">' + esc(r.replyText) + '</div>' : '');
        } else if (r.editable) {
            const waiting = HAS_AI && !r.likeOnly && !String(r.replyText || '').trim() && (r.status === 'held' || r.status === 'queued');
            body = '<div class="d-flex justify-content-between align-items-end mt-3">'
                +   '<label class="form-label text-dark small mb-1" for="t' + esc(key) + '">Your answer</label>'
                +   '<span class="counter" data-counter="' + esc(key) + '"></span>'
                + '</div>'
                + '<textarea class="form-control mb-2" id="t' + esc(key) + '" rows="3" maxlength="' + MAX + '" data-text="' + esc(key) + '" placeholder="'
                +   (r.likeOnly ? 'Only a like goes out. Write here to answer too…' : (waiting ? 'The AI is reading their reply and writing your answer (within a minute)…' : 'Answer what they wrote…')) + '">'
                +   esc(r.replyText || '') + '</textarea>'
                + '<div class="d-flex flex-wrap align-items-center gap-2">'
                +   '<button type="button" class="btn btn-sm btn-success" data-rapprove="' + esc(r.id) + '"><i class="bx bx-check me-1"></i>' + (r.status === 'queued' ? 'Save' : 'Approve') + '</button>'
                +   '<button type="button" class="btn btn-sm btn-primary" data-rnow="' + esc(r.id) + '" title="Like their reply and answer it at the extension\'s next step, whatever the hours"><i class="bx bx-send me-1"></i>Reply now</button>'
                +   '<button type="button" class="btn btn-sm btn-outline-primary" data-rdraft="' + esc(r.id) + '"' + (HAS_AI ? '' : ' disabled title="Set up the AI in Settings first"') + '><i class="bx bx-bot me-1"></i>Write with AI</button>'
                +   (r.status !== 'skipped' ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-rskip="' + esc(r.id) + '">Skip</button>' : '')
                +   '<div class="form-check ms-sm-2 mb-0"><input class="form-check-input" type="checkbox" id="k' + esc(key) + '" data-rlike="' + esc(r.id) + '"' + (r.likeIt ? ' checked' : '') + '>'
                +     '<label class="form-check-label small text-dark" for="k' + esc(key) + '">Like their reply too</label></div>'
                + '</div>'
                + (r.status === 'queued' ? '<div class="meta mt-2"><i class="bx bx-time-five me-1"></i>' + (r.due ? 'Goes out after ' + esc(r.due) + ' (a short pause, as a person would take).' : 'Goes out at the extension\'s next steps.') + '</div>' : '');
        }
        return '<div class="item" data-reply="' + esc(r.id) + '">' + head + mine + theirs + notes + body + '</div>';
    }

    /* A comment still blank that the AI should write: it is written as the list opens. */
    const awaitsAi = (e) => HAS_AI && e.editable && !String(e.commentText || '').trim() && (e.status === 'held' || e.status === 'queued');

    const EMPTY = {
        review: ['bx-check-circle', 'Nothing waiting for your OK.', 'Comments held for approval show up here.'],
        queued: ['bx-time-five', 'No comments waiting to go out.', 'Approved comments wait here for one of today\'s planned times.'],
        commented: ['bx-conversation', 'No comments made yet.', 'Comments on your target customers\' posts show up here once they are posted.'],
        other: ['bx-comment-x', 'Nothing here.', 'Posts you or the AI skipped, and comments that failed, show up here.'],
        replies: ['bx-message-rounded-dots', 'No replies to your comments yet.', 'When someone replies under one of your comments, it shows here with the answer the AI wrote after reading it.'],
    };

    function refreshCounters() {
        $('[data-text]').each(function () {
            const id = $(this).data('text');
            const n = (this.value || '').length;
            $('[data-counter="' + id + '"]').text(num(n) + ' / ' + num(MAX)).toggleClass('over', n > MAX);
        });
    }

    let refresher = null;

    // Refreshes the list every 20 seconds for up to 8 minutes, while "Check posts now" runs.
    function watch() {
        let rounds = 0;
        clearInterval(refresher);
        refresher = setInterval(() => {
            rounds++;
            if (rounds >= 24) { clearInterval(refresher); refresher = null; }
            // Never while a comment is being changed: the list would lose the edit.
            if (!$('#liList textarea:focus, #liList textarea[data-edited]').length) { load(); }
        }, 20000);
    }

    // How the last "Check posts now" is going (or how it ended).
    function showRound(round) {
        const $box = $('#liRound');
        if (!round) { $box.addClass('d-none'); return; }
        const cls = round.stuck ? 'alert-warning' : (round.done ? 'alert-success' : 'alert-info');
        const icon = round.stuck ? 'bx-error-circle' : (round.done ? 'bx-check-circle' : 'bx-loader-alt bx-spin');
        $box.removeClass('d-none alert-warning alert-success alert-info').addClass(cls)
            .html('<div class="d-flex flex-wrap align-items-start gap-2"><div class="flex-grow-1"><i class="bx ' + icon + ' me-1"></i><span class="text-dark"><b>Check posts now'
                + (round.done ? ' (' + esc(round.at) + ')' : '') + ':</b> ' + esc(round.text) + '</span></div>'
                + (round.done ? '' : '<button type="button" class="btn btn-sm btn-outline-danger" id="liCheckStop"><i class="bx bx-stop-circle me-1"></i>Stop</button>') + '</div>');
        if (round.done && refresher) { clearInterval(refresher); refresher = null; }
        if (!round.done && !round.stuck && !refresher) { watch(); }
    }

    function load() {
        return $.get(U.data, { tab: tab }).done((r) => {
            const d = r.data || {};
            tabChips(d.counts);
            showRound(d.round);
            if (tab === 'replies') {
                const replies = d.replies || [];
                rows = [];
                $('#liList').html(replies.length ? replies.map(replyCard).join('') : emptyBox(...EMPTY.replies));
                refreshCounters();
                // answers the AI is still writing (linkedin:run, every minute): the list refreshes until they are in
                if (HAS_AI && replies.some((x) => !x.likeOnly && !String(x.replyText || '').trim() && (x.status === 'held' || x.status === 'queued')) && !refresher) { watch(); }
                return;
            }
            rows = d.engagements || [];
            $('#liList').html(rows.length ? rows.map(card).join('') : emptyBox(...EMPTY[tab]));
            refreshCounters();
            autoWrite();
        }).fail((x) => { $('#liList').html(emptyBox('bx-error', 'The comments could not be loaded.', 'Press Refresh to try again.')); fail(x, 'The comments could not be loaded.'); });
    }

    // ------------------------------------------------------------------
    // The AI writes the blank comments, one at a time, as the list opens
    // (linkedin:run also writes them every minute); each is kept, ready to approve.
    // ------------------------------------------------------------------

    const tried = new Set();
    let writing = false;

    function autoWrite() {
        if (writing) { return; }
        const todo = rows.filter((e) => awaitsAi(e) && !tried.has(e.id)).slice(0, 10);
        if (!todo.length) { return; }
        writing = true;
        let failures = 0, skipped = 0;
        const box = (id) => $('[data-text="' + id + '"]');
        const finish = () => { writing = false; if (skipped) { load(); } else { autoWrite(); } };
        const next = () => {
            const e = todo.shift();
            if (!e) { finish(); return; }
            tried.add(e.id);
            if (!box(e.id).length || (box(e.id).val() || '').trim() !== '') { next(); return; } // gone, or being typed in
            $('[data-writing="' + e.id + '"]').removeClass('d-none');
            post(U.action, { id: e.id, action: 'draft', auto: 1 })
                .done((r) => {
                    const d = r.data || {};
                    failures = 0;
                    if (d.skipped) {
                        skipped++;
                        $('[data-engagement="' + e.id + '"]').fadeOut(300, function () { $(this).remove(); });
                        return;
                    }
                    e.commentText = d.text || '';
                    if ((box(e.id).val() || '').trim() === '') { box(e.id).val(e.commentText); refreshCounters(); }
                })
                .fail((x) => {
                    failures++;
                    const msg = (x && x.responseJSON && x.responseJSON.message) || 'The AI could not write this comment (HTTP ' + (x ? x.status : '?') + ').';
                    $('[data-autoerr="' + e.id + '"]').text(msg).removeClass('d-none');
                    box(e.id).attr('placeholder', 'Write a comment about what they posted…');
                })
                .always(() => {
                    $('[data-writing="' + e.id + '"]').addClass('d-none');
                    if (failures >= 2) {
                        // the same error each time (a key or model problem): stop and say so once
                        writing = false;
                        toastr.error($('[data-autoerr="' + e.id + '"]').text() + ' Check the AI in Settings.', 'The AI is not writing');
                        return;
                    }
                    next();
                });
        };
        next();
    }

    $('#liTabs').on('click', '[data-tab]', function () {
        tab = String($(this).data('tab'));
        $('#liList').html('<div class="skel"></div><div class="skel"></div>');
        load();
    });
    // ---- check posts now (at the extension's next steps), then refresh the list for a few minutes
    $('#liCheckNow').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Asking');
        post(U.checkNow, {})
            .done((r) => {
                if ((r.data || {}).count === 0) {
                    toastr.info(r.message, 'Nobody new to look at yet', { timeOut: 20000, extendedTimeOut: 10000 });
                    return;
                }
                toastr.success(r.message || 'Asked.', 'Check posts now', { timeOut: 9000 });
                watch();
                load();
            })
            .fail((x) => fail(x, 'The check could not be asked for.'))
            .always(() => busy($btn, false));
    });

    // ---- stop the running check
    $('#liRound').on('click', '#liCheckStop', function () {
        const $btn = $(this);
        busy($btn, true, 'Stopping');
        post(U.checkStop, {})
            .done((r) => { toastr.info(r.message || 'Stopped.'); showRound((r.data || {}).round); })
            .fail((x) => { busy($btn, false); fail(x, 'Could not stop it.'); });
    });

    $('#liList').on('input', 'textarea', function () { $(this).attr('data-edited', '1'); });

    $('#liRefresh').on('click', function () { const $b = $(this); busy($b, true, 'Loading'); load().always(() => busy($b, false)); });

    $('#liList').on('input', '[data-text]', refreshCounters);
    $('#liList').on('click', '[data-more]', function (ev) {
        ev.preventDefault();
        const $q = $('[data-quote="' + $(this).data('more') + '"]');
        $q.toggleClass('clamp');
        $(this).text($q.hasClass('clamp') ? 'Show more' : 'Show less');
    });

    $('#liList').on('click', '[data-approve]', function () {
        const id = $(this).data('approve');
        const $btn = $(this);
        const text = ($('[data-text="' + id + '"]').val() || '').trim();
        if (!text) { toastr.warning('Write the comment first.', 'Almost'); return; }
        if (text.length > MAX) { toastr.warning('A comment can be up to 1,250 characters.', 'Too long'); return; }
        busy($btn, true, 'Saving');
        post(U.action, { id: id, action: 'approve', commentText: text, like: $('[data-like="' + id + '"]').is(':checked') ? 1 : 0 })
            .done((r) => { toastr.success(r.message || 'Comment queued.', 'Approved'); load(); })
            .fail((x) => { fail(x, 'The comment could not be queued.'); busy($btn, false); });
    });
    $('#liList').on('click', '[data-now]', function () {
        const id = $(this).data('now');
        const $btn = $(this);
        const text = ($('[data-text="' + id + '"]').val() || '').trim();
        if (!text) { toastr.warning('Write the comment first.', 'Almost'); return; }
        if (text.length > MAX) { toastr.warning('A comment can be up to 1,250 characters.', 'Too long'); return; }
        busy($btn, true, 'Asking');
        post(U.action, { id: id, action: 'now', commentText: text, like: $('[data-like="' + id + '"]').is(':checked') ? 1 : 0 })
            .done((r) => { toastr.success(r.message || 'Commenting now.', 'Comment now', { timeOut: 9000 }); $('[data-text="' + id + '"]').removeAttr('data-edited'); watch(); load(); })
            .fail((x) => { fail(x, 'The comment could not be sent now.'); busy($btn, false); });
    });
    $('#liList').on('click', '[data-draft]', function () {
        const id = $(this).data('draft');
        const $btn = $(this);
        busy($btn, true, 'Writing');
        post(U.action, { id: id, action: 'draft' })
            .done((r) => { $('[data-text="' + id + '"]').val((r.data && r.data.text) || '').trigger('focus'); $('[data-autoerr="' + id + '"]').addClass('d-none'); refreshCounters(); toastr.info(r.message || 'Draft written.', 'AI'); })
            .fail((x) => fail(x, 'The AI could not write a comment.'))
            .always(() => busy($btn, false));
    });
    // ---- replies under your comments
    $('#liList').on('click', '[data-check-replies]', function () {
        const $btn = $(this);
        busy($btn, true, 'Asking');
        post(U.checkReplies, { id: $btn.data('check-replies') })
            .done((r) => { toastr.success(r.message || 'Asked.', 'Check replies now', { timeOut: 9000 }); busy($btn, false); })
            .fail((x) => { fail(x, 'The check could not be asked for.'); busy($btn, false); });
    });
    function replyText(id) { return ($('[data-text="r' + id + '"]').val() || '').trim(); }
    function sendReply($btn, id, action, label) {
        const text = replyText(id);
        const row = $btn.closest('[data-reply]');
        if (text.length > MAX) { toastr.warning('An answer can be up to 1,250 characters.', 'Too long'); return; }
        busy($btn, true, label);
        post(U.replyAction, { id: id, action: action, replyText: text, like: $('[data-rlike="' + id + '"]').is(':checked') ? 1 : 0 })
            .done((r) => {
                toastr.success(r.message || 'Done.', action === 'now' ? 'Reply now' : 'Approved', { timeOut: 9000 });
                row.find('textarea').removeAttr('data-edited');
                if (action === 'now') { watch(); }
                load();
            })
            .fail((x) => { fail(x, 'The answer could not be queued.'); busy($btn, false); });
    }
    $('#liList').on('click', '[data-rapprove]', function () { sendReply($(this), $(this).data('rapprove'), 'approve', 'Saving'); });
    $('#liList').on('click', '[data-rnow]', function () { sendReply($(this), $(this).data('rnow'), 'now', 'Asking'); });
    $('#liList').on('click', '[data-rdraft]', function () {
        const id = $(this).data('rdraft');
        const $btn = $(this);
        busy($btn, true, 'Writing');
        post(U.replyAction, { id: id, action: 'draft' })
            .done((r) => { $('[data-text="r' + id + '"]').val((r.data && r.data.text) || '').trigger('focus'); refreshCounters(); toastr.info(r.message || 'Answer written.', 'AI'); })
            .fail((x) => fail(x, 'The AI could not write an answer.'))
            .always(() => busy($btn, false));
    });
    $('#liList').on('click', '[data-rskip]', function () {
        const $btn = $(this);
        busy($btn, true, '');
        post(U.replyAction, { id: $btn.data('rskip'), action: 'skip' })
            .done((r) => { toastr.success(r.message || 'Skipped.', 'Done'); load(); })
            .fail((x) => { fail(x, 'That could not be skipped.'); busy($btn, false); });
    });

    $('#liList').on('click', '[data-skip]', function () {
        const $btn = $(this);
        busy($btn, true, '');
        post(U.action, { id: $btn.data('skip'), action: 'skip' })
            .done((r) => { toastr.success(r.message || 'Skipped.', 'Done'); load(); })
            .fail((x) => { fail(x, 'That could not be skipped.'); busy($btn, false); });
    });

    load();
});
</script>
@endsection
