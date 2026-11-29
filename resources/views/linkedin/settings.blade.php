@extends('layouts.master')

@section('title') LinkedIn Settings @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
@endsection

@php
    $now = \App\Models\LinkedinSetting::now();
    $online = $settings->agentOnline();
    $state = (string) $settings->agentState;
    $dot = in_array($state, ['logged_out', 'challenge'], true) ? 'bad' : ($online ? ($state === 'error' ? 'warn' : 'on') : ($settings->agentLastSeenAt ? 'warn' : ''));
    $stateLabel = \App\Models\LinkedinSetting::AGENT_STATES[$state] ?? $state;
    $paused = $settings->pausedUntil && $settings->pausedUntil->gt($now);
    $invitesPaused = $settings->invitesPausedUntil && $settings->invitesPausedUntil->gt($now);
    $notesBlocked = $settings->notesBlockedUntil && $settings->notesBlockedUntil->gt($now);
    $connected = $settings->officialConnected();
    $daysLeft = $settings->tokenDaysLeft();
    $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $activeDays = $settings->activeDayList();
    $taskBadges = ['leased' => ['bg-info text-white', 'Running'], 'done' => ['bg-success', 'Done'], 'failed' => ['bg-danger', 'Failed'], 'expired' => ['bg-warning text-dark', 'No answer']];
    // [label, help, today's usage key]
    $limitFields = [
        'Outreach' => [
            'dailyInviteLimit' => ['Connect requests a day', 'About 20–25 a day is a common safe pace once the account is active; a new or quiet account should start nearer 10–15.', 'invitesToday'],
            'weeklyInviteLimit' => ['Connect requests a week', 'LinkedIn\'s own cap is about 100–200 a week; 100–120 keeps a safe margin. Keep an eye on how many people accept: many ignored requests are what gets accounts limited.', 'invitesWeek'],
            'dailyMessageLimit' => ['Messages a day', 'Welcome messages, follow-ups and messages to commenters.', 'messagesToday'],
            'dailySearchLimit' => ['Search pages a day', 'Each page brings about 10 people.', 'searchesToday'],
            'dailyWithdrawLimit' => ['Withdrawn requests a day', 'Old requests nobody answered.', 'withdrawsToday'],
            'withdrawAfterDays' => ['Withdraw unanswered requests after (days)', '0 = never (the default). Experimental: LinkedIn\'s withdraw call is the least reliable one; a request it will not withdraw is left for you to withdraw on LinkedIn.', null],
        ],
        'Comments' => [
            'dailyReplyLimit' => ['Comment replies a day', 'Replies to comments on your posts.', 'repliesToday'],
            'commentLookbackDays' => ['Watch comments on posts from the last (days)', 'Older posts are left alone.', null],
            'postsCheckMinutes' => ['Look for new comments every (minutes)', null, null],
        ],
        'Pacing' => [
            'minDelaySeconds' => ['Shortest pause between actions (seconds)', 'A random pause between these two is taken after every action.', null],
            'maxDelaySeconds' => ['Longest pause between actions (seconds)', null, null],
            'connectionsCheckMinutes' => ['Check for accepted requests every (minutes)', null, null],
            'repliesCheckMinutes' => ['Check for message replies every (minutes)', null, null],
        ],
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="li">
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="row">
            {{-- Chrome extension --}}
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-extension me-1"></i>Chrome extension</h5>

                        <div class="agent">
                            <div class="d-flex align-items-center gap-2">
                                <span class="dot {{ $dot }}"></span>
                                <div>
                                    <b>{{ $online ? ($state === 'ok' || $state === 'unknown' ? 'Working' : $stateLabel) : ($settings->agentLastSeenAt ? 'Not running right now' : 'Not connected yet') }}</b>
                                    <div class="sub">
                                        @if ($settings->agentLastSeenAt)
                                            Last checked in {{ $settings->agentLastSeenAt->diffForHumans() }} ({{ $settings->agentLastSeenAt->format('M j, g:i A') }})
                                        @else
                                            Follow the steps below.
                                        @endif
                                        @if ($settings->agentVersion) · version {{ $settings->agentVersion }} @endif
                                    </div>
                                    @if ($settings->agentMessage)
                                        <div class="sub text-danger">{{ $settings->agentMessage }}</div>
                                    @endif
                                </div>
                            </div>
                            @if ($settings->meProfileId)
                                <div class="d-flex align-items-center gap-2 ms-md-auto">
                                    <i class="bx bxl-linkedin-square fs-4 text-primary"></i>
                                    <div>
                                        <b>{{ trim($settings->meFirstName . ' ' . $settings->meLastName) ?: 'Your profile' }}</b>
                                        @if ($settings->mePublicId)
                                            <a href="https://www.linkedin.com/in/{{ rawurlencode($settings->mePublicId) }}/" target="_blank" rel="noopener" class="ms-1"><i class="bx bx-link-external"></i></a>
                                        @endif
                                        @if ($settings->meHeadline)<div class="sub">{{ $settings->meHeadline }}</div>@endif
                                    </div>
                                </div>
                            @endif
                        </div>

                        @if ($paused || $invitesPaused || $notesBlocked)
                            <div class="alert alert-warning">
                                @if ($paused)
                                    <div><i class="bx bx-pause-circle me-1"></i><b>Everything is paused until {{ $settings->pausedUntil->format('M j, g:i A') }}.</b> {{ $settings->pauseReason }}</div>
                                @endif
                                @if ($invitesPaused)
                                    <div><i class="bx bx-user-x me-1"></i>Connect requests are paused until {{ $settings->invitesPausedUntil->format('M j, g:i A') }} (LinkedIn's weekly limit).</div>
                                @endif
                                @if ($notesBlocked)
                                    <div><i class="bx bx-message-square-x me-1"></i>LinkedIn stopped taking connect notes; requests go without a note until {{ $settings->notesBlockedUntil->format('M j') }}.</div>
                                @endif
                                @if ($paused || $invitesPaused)
                                    <button type="button" class="btn btn-sm btn-warning mt-2" id="liResume"><i class="bx bx-play-circle me-1"></i>Resume now</button>
                                @endif
                            </div>
                        @endif

                        <ol class="steps mt-3">
                            <li>
                                <a href="{{ route('linkedin-settings.download') }}" class="btn btn-sm btn-primary"><i class="bx bx-download me-1"></i>Download the extension</a>
                                <div class="sub mt-1">Then unzip it to a folder you'll keep (for example in Documents).</div>
                            </li>
                            <li>
                                <span class="text-dark">In Chrome, open <code>chrome://extensions</code>, switch on <b>Developer mode</b> (top right), press <b>Load unpacked</b> and pick the unzipped folder.</span>
                                <div class="sub">Pin it from the puzzle-piece menu so you can see it.</div>
                            </li>
                            <li>
                                <span class="text-dark">Make a key for the extension.</span>
                                @if ($settings->agentTokenHint)
                                    <div class="sub">A key ending in <b class="text-dark">…{{ $settings->agentTokenHint }}</b> is in use. A new key replaces it, and the old one stops working.</div>
                                @endif
                                <div class="mt-2">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="liToken"><i class="bx bx-key me-1"></i>{{ $settings->agentTokenHint ? 'Make a new key' : 'Make a key' }}</button>
                                </div>
                                <div class="d-none mt-2" id="liTokenBox">
                                    <div class="keybox"><code id="liTokenValue"></code><button type="button" class="btn btn-sm btn-primary" id="liTokenCopy"><i class="bx bx-copy me-1"></i>Copy</button></div>
                                    <div class="sub text-danger mt-1"><i class="bx bx-error-circle"></i> This key is shown only once. Copy it now.</div>
                                </div>
                            </li>
                            <li><span class="text-dark">Click the extension's icon, paste the key and press <b>Connect</b>.</span></li>
                            <li><span class="text-dark">Stay signed in to LinkedIn in that Chrome. The extension works in a pinned LinkedIn tab during your active hours, while Chrome is open.</span></li>
                        </ol>

                        <h6 class="text-dark mt-2 mb-2">Last steps the extension took</h6>
                        @if ($recentTasks->isEmpty())
                            <p class="text-secondary mb-0">None yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead class="table-light"><tr><th>When</th><th>Step</th><th>Result</th><th>Note</th></tr></thead>
                                    <tbody>
                                        @foreach ($recentTasks as $task)
                                            @php [$cls, $label] = $taskBadges[$task->status] ?? ['bg-secondary', $task->status]; @endphp
                                            <tr>
                                                <td class="text-secondary text-nowrap">{{ $task->leasedAt ? $task->leasedAt->format('M j, g:i A') : '' }}</td>
                                                <td class="text-dark">{{ \App\Models\LinkedinAgentTask::TYPES[$task->type] ?? $task->type }}</td>
                                                <td><span class="badge {{ $cls }}">{{ $label }}</span></td>
                                                <td class="text-secondary">{{ $task->errorCode ? $task->errorCode . ': ' : '' }}{{ \Illuminate\Support\Str::limit((string) $task->error, 120) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                {{-- What runs --}}
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-plug me-1"></i>What runs</h5>
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" id="outreachEnabled" data-switch {{ $settings->outreachEnabled ? 'checked' : '' }}>
                            <label class="form-check-label text-dark fw-semibold" for="outreachEnabled">Outreach</label>
                        </div>
                        <p class="sub mb-3">Searches for people, sends connect requests and messages them once they accept, as set in <a href="{{ route('linkedin-campaigns.index') }}">Campaigns</a>. Only running campaigns are worked on.</p>
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" id="commentsEnabled" data-switch {{ $settings->commentsEnabled ? 'checked' : '' }}>
                            <label class="form-check-label text-dark fw-semibold" for="commentsEnabled">Comment replies</label>
                        </div>
                        <p class="sub mb-3">Reads comments on your posts and answers them by your <a href="{{ route('linkedin-comments.index') }}">Comments</a> rules. Comments written before you switch this on are never answered automatically.</p>
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" id="engageEnabled" data-switch {{ $settings->engageEnabled ? 'checked' : '' }}>
                            <label class="form-check-label text-dark fw-semibold" for="engageEnabled">Comment on target customers' posts</label>
                        </div>
                        <p class="sub mb-0">Looks at the recent posts of people in your campaigns and comments on some, at random times through the day. Set it up in <a href="{{ route('linkedin-engage.index') }}">Engage</a>.</p>
                    </div>
                </div>

                {{-- Active hours --}}
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-time-five me-1"></i>Active hours</h5>
                        <form id="fHours" data-section="hours">
                            <label class="form-label text-dark">Days</label>
                            <div class="d-flex flex-wrap gap-3 mb-3">
                                @foreach ($days as $n => $label)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="activeDays[]" value="{{ $n }}" id="day{{ $n }}" {{ in_array($n, $activeDays, true) ? 'checked' : '' }}>
                                        <label class="form-check-label text-dark" for="day{{ $n }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label text-dark" for="activeFrom">From</label>
                                    <input type="time" class="form-control" id="activeFrom" name="activeFrom" value="{{ $settings->activeFrom }}">
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark" for="activeTo">Until</label>
                                    <input type="time" class="form-control" id="activeTo" name="activeTo" value="{{ $settings->activeTo }}">
                                </div>
                            </div>
                            <p class="sub mt-2 mb-3">Philippine time. Nothing is done on LinkedIn outside these hours. Scheduled posts still go out at their time.</p>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="dayOffChance">Random day off</label>
                                <div class="input-group" style="max-width: 11rem;">
                                    <input type="number" class="form-control" id="dayOffChance" name="dayOffChance" value="{{ (int) $settings->dayOffChance }}" min="0" max="50" step="1">
                                    <span class="input-group-text">%</span>
                                </div>
                                <div class="form-text">Take a random day off now and then: this share of your active days has no new connect requests or comments. 0 = never.</div>
                            </div>
                            <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save hours</button>
                        </form>

                        <h6 class="text-dark mt-4 mb-2"><i class="bx bx-shuffle me-1"></i>Today's plan</h6>
                        @if ($plan['rest'])
                            <p class="text-dark mb-1"><b>Day off today.</b> {{ $plan['reason'] }}</p>
                            <p class="sub mb-0">No new connect requests or comments today. Replies to new connections and comments still follow.</p>
                        @else
                            <ul class="small text-dark mb-1 ps-3">
                                <li>
                                    @if ($plan['invites'] > 0)
                                        About <b>{{ $plan['invites'] }}</b> connect {{ $plan['invites'] === 1 ? 'request' : 'requests' }}{{ $plan['nextInvite'] ? ', the next one after ' . $plan['nextInvite'] : '' }}.
                                    @else
                                        No connect requests planned today.
                                    @endif
                                </li>
                                <li>
                                    @if ($plan['comments'] > 0)
                                        About <b>{{ $plan['comments'] }}</b> {{ $plan['comments'] === 1 ? 'comment' : 'comments' }} on prospects' posts{{ $plan['nextComment'] ? ', the next one after ' . $plan['nextComment'] : '' }}.
                                    @else
                                        No comments on prospects' posts planned today.
                                    @endif
                                </li>
                                @if ($plan['start'] && $plan['end'])
                                    <li>Between {{ $plan['start'] }} and {{ $plan['end'] }}.</li>
                                @endif
                            </ul>
                            <p class="sub mb-0">A new random plan is made every morning: how many, and at what times. Changing the limits or hours re-plans the rest of today.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            {{-- Official API --}}
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-2"><i class="bx bx-news me-1"></i>Posting to LinkedIn</h5>
                        <p class="text-secondary">Posts go out on <b class="text-dark">your own personal profile</b> (the account you sign in with when you press Connect LinkedIn), published from this server through LinkedIn's official API, so they go out on time even when your computer is off. It needs a free LinkedIn developer app:</p>
                        <ol class="steps">
                            <li>
                                <span class="text-dark">Go to <a href="https://www.linkedin.com/developers/apps" target="_blank" rel="noopener">linkedin.com/developers/apps</a> and press <b>Create app</b>.</span>
                                <div class="form-text">LinkedIn asks every app to be linked to a LinkedIn Page. Pick any Page you manage, or <a href="https://www.linkedin.com/company/setup/new/" target="_blank" rel="noopener">make a free one</a> in a minute. It is only for the app's paperwork: nothing is posted on that Page. If LinkedIn asks you to verify the app, use the <b>Verify</b> link on the app's Settings tab; as the Page's admin you approve it yourself.</div>
                            </li>
                            <li><span class="text-dark">Under <b>Products</b>, add <b>Share on LinkedIn</b> and <b>Sign In with LinkedIn using OpenID Connect</b>.</span></li>
                            <li>
                                <span class="text-dark">Under <b>Auth</b>, add this address to <b>Authorized redirect URLs</b>:</span>
                                <div class="keybox mt-1"><code id="liRedirect">{{ $redirect }}</code><button type="button" class="btn btn-sm btn-outline-primary" data-copy="#liRedirect"><i class="bx bx-copy me-1"></i>Copy</button></div>
                            </li>
                            <li><span class="text-dark">Copy the <b>Client ID</b> and <b>Client Secret</b> from Auth into the boxes below, save, then press <b>Connect LinkedIn</b>.</span></li>
                        </ol>

                        @if ($settings->liMemberId)
                            <div class="alert {{ $connected && ($daysLeft === null || $daysLeft >= 7) ? 'alert-success' : 'alert-warning' }}">
                                <i class="bx {{ $connected ? 'bx-check-circle' : 'bx-error-circle' }} me-1"></i>
                                Connected as <b>{{ $settings->liMemberName ?: 'your LinkedIn account' }}</b>
                                @if ($settings->liConnectedAt) since {{ $settings->liConnectedAt->format('M j, Y') }}@endif.
                                @if ($settings->liTokenExpiresAt)
                                    <div class="mt-1">
                                        @if ($daysLeft !== null && $daysLeft < 0)
                                            The sign-in ran out on {{ $settings->liTokenExpiresAt->format('M j, Y') }}. Press <b>Connect LinkedIn</b> again.
                                        @else
                                            The sign-in lasts until {{ $settings->liTokenExpiresAt->format('M j, Y') }} ({{ $daysLeft }} {{ $daysLeft === 1 ? 'day' : 'days' }} left).
                                            @if ($daysLeft !== null && $daysLeft < 7) LinkedIn makes you sign in again every 60 days: press <b>Connect LinkedIn</b>. @endif
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endif

                        <form id="fOfficial" data-section="official">
                            <div class="mb-3">
                                <label class="form-label text-dark" for="liClientId">Client ID</label>
                                <input type="text" class="form-control" id="liClientId" name="liClientId" value="{{ $settings->liClientId }}" autocomplete="off">
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="liClientSecret">Client Secret</label>
                                <input type="password" class="form-control" id="liClientSecret" name="liClientSecret" autocomplete="new-password"
                                       placeholder="{{ $settings->liClientSecret ? 'Saved. Leave blank to keep it' : '' }}">
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="liApiVersion">LinkedIn API version</label>
                                <input type="text" class="form-control" id="liApiVersion" name="liApiVersion" value="{{ $settings->liApiVersion ?: '202608' }}" maxlength="6" inputmode="numeric">
                                <div class="form-text">A year and month, like 202608. LinkedIn accepts versions from about the past year; change it only if posting says the version is wrong.</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="submit" class="btn btn-outline-primary"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-primary" id="liConnect"><i class="bx bx-log-in me-1"></i>{{ $settings->liMemberId ? 'Connect LinkedIn again' : 'Connect LinkedIn' }}</button>
                                @if ($settings->liMemberId)
                                    <button type="button" class="btn btn-outline-danger" id="liDisconnect"><i class="bx bx-unlink me-1"></i>Disconnect</button>
                                @endif
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            {{-- AI --}}
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-2"><i class="bx bx-bot me-1"></i>AI</h5>
                        <p class="text-secondary">Used to write posts, the comment replies of rules set to "Written by AI", and the comments on prospects' posts (Engage). Everything else works without it.</p>
                        <form id="fAi" data-section="ai">
                            <div class="mb-3">
                                <label class="form-label text-dark" for="aiProvider">Provider</label>
                                <select class="form-select" id="aiProvider" name="aiProvider">
                                    <option value="">None</option>
                                    @foreach ($providers as $key => $label)
                                        <option value="{{ $key }}" {{ $settings->aiProvider === $key ? 'selected' : '' }}>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="aiApiKey">API key</label>
                                <input type="password" class="form-control" id="aiApiKey" name="aiApiKey" autocomplete="new-password"
                                       placeholder="{{ $settings->hasAi() ? 'Saved. Leave blank to keep it' : '' }}">
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="aiModel">Model</label>
                                <input type="text" class="form-control" id="aiModel" name="aiModel" value="{{ $settings->aiModel }}" placeholder="{{ $defaultModels[$settings->aiProvider] ?? '' }}">
                                <div class="form-text">Leave blank for the default shown in the box.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="aiVoice">About you and how you write</label>
                                <textarea class="form-control" id="aiVoice" name="aiVoice" rows="5" maxlength="3000"
                                          placeholder="e.g. I run Dragon Scale Web Company in Manila. We build websites and online stores for small businesses. I write warmly and plainly, in English with a little Taglish, and never oversell.">{{ $settings->aiVoice }}</textarea>
                                <div class="form-text">The AI uses this for every post and reply.</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-outline-primary" id="liTestAi"><i class="bx bx-test-tube me-1"></i>Save and test</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        {{-- Safety limits --}}
        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-dark mb-2"><i class="bx bx-shield-quarter me-1"></i>Safety limits</h5>
                <div class="alert alert-warning">
                    <i class="bx bx-info-circle me-1"></i>LinkedIn's User Agreement doesn't allow automation, and accounts that act like robots get warnings or limits.
                    Low, human-paced numbers keep your account safe. New or quiet accounts should start lower and go up slowly over a few weeks.
                </div>
                <form id="fLimits" data-section="limits">
                    @foreach ($limitFields as $group => $fields)
                        <h6 class="text-dark mt-2 mb-2">{{ $group }}</h6>
                        <div class="row g-3 mb-2">
                            @foreach ($fields as $field => [$label, $help, $usageKey])
                                @php [$min, $max] = $ranges[$field]; @endphp
                                <div class="col-md-6 col-xl-4">
                                    <label class="form-label text-dark" for="{{ $field }}">{{ $label }}</label>
                                    <input type="number" class="form-control" id="{{ $field }}" name="{{ $field }}" value="{{ $settings->{$field} }}" min="{{ $min }}" max="{{ $max }}" step="1" required>
                                    <div class="form-text">
                                        {{ $help }}
                                        @if ($usageKey) <span class="text-dark">{{ $usageKey === 'invitesWeek' ? 'Last 7 days' : 'Today' }}: {{ number_format($usage[$usageKey] ?? 0) }}.</span>@endif
                                        <span>({{ $min }}–{{ number_format($max) }})</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                    <button type="submit" class="btn btn-primary mt-2"><i class="bx bx-save me-1"></i>Save limits</button>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const URLS = {
        save: @json(route('linkedin-settings.save')),
        token: @json(route('linkedin-settings.token')),
        resume: @json(route('linkedin-settings.resume')),
        testAi: @json(route('linkedin-settings.test-ai')),
        disconnect: @json(route('linkedin-settings.disconnect')),
        connect: @json(route('linkedin-oauth.start'))
    };
    const DEFAULT_MODELS = @json($defaultModels);

    const copy = (text) => {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).then(() => toastr.success('Copied.'));
        }
        const $t = $('<textarea>').val(text).css({ position: 'fixed', opacity: 0 }).appendTo('body');
        $t[0].select();
        try { document.execCommand('copy'); toastr.success('Copied.'); } catch (e) { toastr.error('Copy it by hand.'); }
        $t.remove();
        return Promise.resolve();
    };

    /* Each card's form saves its own section. */
    const saveSection = ($form) => post(URLS.save, $form.serialize() + '&section=' + encodeURIComponent($form.data('section')));
    $('form[data-section]').on('submit', function (e) {
        e.preventDefault();
        const $form = $(this);
        const $btn = $form.find('button[type="submit"]');
        busy($btn, true, 'Saving');
        saveSection($form)
            .done((r) => {
                toastr.success(r.message || 'Saved.');
                $form.find('input[type="password"]').each(function () { if (this.value) { this.value = ''; this.placeholder = 'Saved. Leave blank to keep it'; } });
            })
            .fail((xhr) => fail(xhr, 'Could not save.'))
            .always(() => busy($btn, false));
    });

    /* The switches save as soon as they change. */
    $('[data-switch]').on('change', function () {
        const $sw = $(this);
        post(URLS.save, {
            section: 'switches',
            outreachEnabled: $('#outreachEnabled').is(':checked') ? 1 : 0,
            commentsEnabled: $('#commentsEnabled').is(':checked') ? 1 : 0,
            engageEnabled: $('#engageEnabled').is(':checked') ? 1 : 0
        })
            .done(() => toastr.success($sw.next('label').text() + ($sw.is(':checked') ? ' switched on.' : ' switched off.')))
            .fail((xhr) => { $sw.prop('checked', !$sw.is(':checked')); fail(xhr, 'Could not save.'); });
    });

    $('#liToken').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Making');
        post(URLS.token)
            .done((r) => {
                $('#liTokenValue').text(r.data.token);
                $('#liTokenBox').removeClass('d-none');
                toastr.success(r.message || 'New key made.');
            })
            .fail((xhr) => fail(xhr, 'Could not make a key.'))
            .always(() => busy($btn, false));
    });
    $('#liTokenCopy').on('click', () => copy($('#liTokenValue').text()));
    $('[data-copy]').on('click', function () { copy($($(this).data('copy')).text().trim()); });

    $('#liResume').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Resuming');
        post(URLS.resume)
            .done((r) => { toastr.success(r.message || 'Resumed.'); setTimeout(() => location.reload(), 900); })
            .fail((xhr) => { busy($btn, false); fail(xhr, 'Could not resume.'); });
    });

    /* Connect saves what was typed first, then goes to LinkedIn. */
    $('#liConnect').on('click', function () {
        const $btn = $(this);
        if (!$('#liClientId').val().trim()) { toastr.error('Paste the Client ID of your LinkedIn app first.'); return; }
        busy($btn, true, 'Opening LinkedIn');
        saveSection($('#fOfficial'))
            .done(() => { window.location.href = URLS.connect; })
            .fail((xhr) => { busy($btn, false); fail(xhr, 'Could not save.'); });
    });

    $('#liDisconnect').on('click', function () {
        if (!window.confirm('Disconnect posting? Scheduled posts will wait until you connect again.')) { return; }
        const $btn = $(this);
        busy($btn, true, 'Disconnecting');
        post(URLS.disconnect)
            .done((r) => { toastr.success(r.message || 'Disconnected.'); setTimeout(() => location.reload(), 900); })
            .fail((xhr) => { busy($btn, false); fail(xhr, 'Could not disconnect.'); });
    });

    $('#aiProvider').on('change', function () { $('#aiModel').attr('placeholder', DEFAULT_MODELS[$(this).val()] || ''); });

    $('#liTestAi').on('click', function () {
        const $btn = $(this);
        busy($btn, true, 'Testing');
        saveSection($('#fAi'))
            .then(() => post(URLS.testAi))
            .done((r) => toastr.success(r.message || 'The AI answered.'))
            .fail((xhr) => fail(xhr, 'The AI did not answer.'))
            .always(() => { busy($btn, false); $('#aiApiKey').val(''); });
    });
});
</script>
@endsection
