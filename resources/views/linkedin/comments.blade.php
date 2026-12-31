@extends('layouts.master')

@section('title') LinkedIn Comments @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    /* the comments manager (2026-12-31): the conversation the AI read, its advice, the note box */
    #li .lc-thread { border: 1px solid var(--bs-border-color); border-radius: .6rem; padding: .45rem .7rem; background: var(--bs-tertiary-bg); }
    #li .lc-thread summary { cursor: pointer; font-weight: 500; }
    #li .lc-thread .lc-line { font-size: .84rem; padding: .35rem 0 .35rem .6rem; border-left: 2px solid var(--bs-border-color); margin-top: .4rem; white-space: pre-wrap; word-break: break-word; }
    #li .lc-thread .lc-line.is-reply { margin-left: .9rem; }
    #li .lc-thread .lc-line.is-mine { border-left-color: var(--bs-primary); }
    #li .lc-thread .lc-post { font-size: .84rem; margin-top: .4rem; white-space: pre-wrap; word-break: break-word; }
    #li .lc-parent { font-size: .84rem; border-left: 3px solid var(--bs-info); padding: .15rem 0 .15rem .65rem; margin-bottom: .45rem; white-space: pre-wrap; word-break: break-word; }
    #li .lc-advice { font-size: .84rem; border-radius: .5rem; padding: .4rem .65rem; background: rgb(var(--bs-warning-rgb) / .18); margin-bottom: .5rem; }
    #li .lc-writing { font-size: .85rem; border-radius: .5rem; padding: .45rem .7rem; background: rgb(var(--bs-primary-rgb) / .08); margin-bottom: .5rem; }
    #li .lc-pick { width: 1.1rem; height: 1.1rem; margin-top: .2rem; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Comments @endslot
    @endcomponent

    <div id="li">
        @unless ($settings->commentsEnabled)
            <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-info-circle fs-4"></i>
                <div class="text-dark">
                    <strong>Comment replies are switched off.</strong> Nothing is read or posted until you switch them on in
                    <a href="{{ route('linkedin-settings.index') }}" class="fw-semibold">LinkedIn &rsaquo; Settings</a>.
                    You can set up your reply rules now.
                </div>
            </div>
        @endunless

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div class="min-w-0">
                        <h4 class="card-title mb-1 text-dark">Comments on your posts</h4>
                        <p class="text-secondary mb-0 small">The extension reads the comments on your posts from the last {{ $settings->commentLookbackDays }} days and answers them using your reply rules.
                            @if ($manager) A comment no rule answers gets a reply the AI writes after reading your post and the comments around it; it waits in "To approve" for your OK. Replies you approve in your own words teach the AI how you answer (Studio &rsaquo; My writing).@else Replies set to "Hold for my approval" wait here for your OK.@endif
                            Times are Philippine time.</p>
                    </div>
                    @if ($manager)
                        <div class="form-check form-switch mb-0 ms-auto">
                            <input class="form-check-input" type="checkbox" id="liAiAll" {{ $settings->aiWritesEveryReply() ? 'checked' : '' }}>
                            <label class="form-check-label text-dark small" for="liAiAll">AI writes a reply for every comment</label>
                            @unless ($settings->hasAi())<div class="small text-danger">Set up the AI in <a href="{{ route('linkedin-settings.index') }}">Settings</a> first.</div>@endunless
                        </div>
                    @endif
                </div>

                <ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist">
                    <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#tabComments" role="tab"><i class="bx bx-comment-dots me-1"></i>Comments</a></li>
                    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#tabRules" role="tab"><i class="bx bx-list-check me-1"></i>Reply rules</a></li>
                    <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#tabPosts" role="tab"><i class="bx bx-news me-1"></i>Your posts</a></li>
                </ul>

                <div class="tab-content">
                    {{-- Comments --}}
                    <div class="tab-pane active" id="tabComments" role="tabpanel">
                        <div class="bar">
                            <div class="chips" id="liTabs"></div>
                            <button type="button" class="btn btn-sm btn-success push d-none" id="liApproveAll"><i class="bx bx-check-double me-1"></i>Approve every reply shown</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="liRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
                        </div>
                        <div id="liComments"><div class="skel"></div><div class="skel"></div></div>
                    </div>

                    {{-- Rules --}}
                    <div class="tab-pane" id="tabRules" role="tabpanel">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <ul class="small text-dark mb-0 ps-3">
                                <li>Rules are tried in order, lowest number first. The first rule that matches a comment decides the reply.</li>
                                <li><strong>Hold for my approval</strong> puts the reply in "To approve"; <strong>Send automatically</strong> posts it without asking (unless the AI advises skipping it: then it waits for you).</li>
                                <li>The optional direct message goes only to commenters who are already your 1st-degree connections, like "Comment GUIDE and I'll send it to you".</li>
                                <li>A person gets one reply per post, and comments from before you switched replies on are left alone.</li>
                            </ul>
                            <button type="button" class="btn btn-primary" id="liNewRule"><i class="bx bx-plus me-1"></i>New rule</button>
                        </div>
                        <div id="liRules"><div class="skel"></div></div>
                    </div>

                    {{-- Your posts --}}
                    <div class="tab-pane" id="tabPosts" role="tabpanel">
                        <p class="text-dark small mb-3">Your recent LinkedIn posts, as the extension last read them. Make and schedule posts in
                            @if (\Illuminate\Support\Facades\Route::has('studio-scheduler.index'))<a href="{{ route('studio-scheduler.index') }}" class="fw-semibold">Studio's scheduler</a>@else Studio's scheduler @endif;
                            their comments are answered here like any other post. Switch a post off to leave its comments alone.</p>
                        @forelse ($posts as $p)
                            <div class="item">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div class="min-w-0">
                                        <div class="text">{{ $p->excerpt(160) }}</div>
                                        <div class="meta mt-1">
                                            {{ $p->publishedAt ? $p->publishedAt->format('D, M j · g:i A') : 'Date unknown' }}
                                            · <i class="bx bx-like"></i> {{ number_format((int) $p->reactionsCount) }}
                                            · <i class="bx bx-comment"></i> {{ number_format((int) $p->commentsCount) }}
                                            @if ($p->linkedinUrl()) · <a href="{{ $p->linkedinUrl() }}" target="_blank" rel="noopener">Open on LinkedIn <i class="bx bx-link-external"></i></a>@endif
                                        </div>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="ar{{ $p->id }}" data-autoreply="{{ $p->id }}" {{ $p->autoReply ? 'checked' : '' }}>
                                        <label class="form-check-label text-dark small" for="ar{{ $p->id }}">Answer comments</label>
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="text-center py-4">
                                <i class="bx bx-news text-secondary" style="font-size: 2.5rem;"></i>
                                <p class="text-dark mt-2 mb-1">No posts read yet.</p>
                                <small class="text-secondary">With comment replies on, the extension reads your recent posts every so often.</small>
                            </div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Rule editor --}}
    <div class="modal fade li-modal" id="liRule" tabindex="-1" aria-labelledby="liRuleTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
            <div class="modal-content">
                <form id="liRuleForm" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="liRuleTitle"><i class="bx bx-list-check me-1"></i>New rule</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="rId">
                        <div class="row g-3">
                            <div class="col-md-7">
                                <label for="rName" class="form-label text-dark">Rule name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="rName" maxlength="120" placeholder="e.g. Thank everyone" required>
                            </div>
                            <div class="col-md-3">
                                <label for="rPriority" class="form-label text-dark">Order</label>
                                <input type="number" class="form-control" id="rPriority" min="1" max="999" value="10" required>
                            </div>
                            <div class="col-md-2 d-flex align-items-end">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" id="rActive" checked>
                                    <label class="form-check-label text-dark" for="rActive">On</label>
                                </div>
                            </div>
                        </div>

                        <div class="sec">
                            <h6>Which comments</h6>
                            <div class="row g-3">
                                <div class="col-md-5">
                                    <select class="form-select" id="rMatch" aria-label="Which comments">
                                        @foreach (\App\Models\LinkedinReplyRule::MATCH_TYPES as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-7" id="rKeywordsBox">
                                    <input type="text" class="form-control" id="rKeywords" maxlength="500" placeholder="e.g. guide, interested, price">
                                    <div class="form-text">Comma separated, whole words ("guide" doesn't match "guidelines").</div>
                                </div>
                            </div>
                        </div>

                        <div class="sec">
                            <h6>The reply</h6>
                            <select class="form-select mb-2" id="rMode" aria-label="How the reply is written">
                                @foreach (\App\Models\LinkedinReplyRule::REPLY_MODES as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <div id="rTemplateBox">
                                <div class="d-flex justify-content-between align-items-end">
                                    <label for="rBody" class="form-label text-dark mb-1">Reply text</label>
                                    <span class="counter" id="rBodyCounter"></span>
                                </div>
                                <textarea class="form-control" id="rBody" rows="3" maxlength="1250" placeholder="{Thanks|Thank you} {first_name|so much}! Glad this was useful."></textarea>
                                <div class="chips mt-2" data-fields-for="rBody">
                                    @foreach ($fields as $key => $label)
                                        <button type="button" class="chip field" data-field="{{ $key }}" title="{{ $label }}">{{ '{' . $key . '}' }}</button>
                                    @endforeach
                                </div>
                            </div>
                            <div id="rAiBox" class="d-none">
                                <label for="rAi" class="form-label text-dark">How to answer</label>
                                <textarea class="form-control" id="rAi" rows="3" maxlength="2000" placeholder="e.g. Thank them warmly and invite them to send me a message if they want the full guide."></textarea>
                                <div class="form-text">The AI reads your post and their comment and writes a short, personal reply in your voice (set in Settings).
                                    @unless ($settings->hasAi()) <span class="text-danger">AI is not set up in Settings yet.</span> @endunless
                                </div>
                            </div>
                            <div class="row g-3 mt-1">
                                <div class="col-md-7">
                                    <label for="rApproval" class="form-label text-dark">Before it is posted</label>
                                    <select class="form-select" id="rApproval">
                                        @foreach (\App\Models\LinkedinReplyRule::APPROVALS as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <div class="form-text" id="rApprovalHint"></div>
                                </div>
                                <div class="col-md-5 d-flex align-items-center">
                                    <div class="form-check mt-md-3">
                                        <input class="form-check-input" type="checkbox" id="rLike" checked>
                                        <label class="form-check-label text-dark" for="rLike">Also like the comment</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="sec">
                            <h6>Direct message (optional)</h6>
                            <div class="d-flex justify-content-between align-items-end">
                                <label for="rDm" class="form-label text-dark mb-1">Sent after the reply, only to 1st-degree connections</label>
                                <span class="counter" id="rDmCounter"></span>
                            </div>
                            <textarea class="form-control" id="rDm" rows="3" maxlength="8000" placeholder="Hi {first_name|there}, here's the guide I promised: ..."></textarea>
                            <div class="chips mt-2" data-fields-for="rDm">
                                @foreach ($fields as $key => $label)
                                    <button type="button" class="chip field" data-field="{{ $key }}" title="{{ $label }}">{{ '{' . $key . '}' }}</button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="rSave"><i class="bx bx-save me-1"></i>Save rule</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Approve every reply shown --}}
    <div class="modal fade li-modal" id="liAllModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-check-double text-success me-2"></i>Approve every reply shown</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">Approve <strong id="liAllN"></strong> as they are written now?</p>
                    <small class="text-secondary">The extension posts them one by one. Changes you typed into a reply box and did not approve are not saved: approve those on their own first.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success" id="liAllGo"><i class="bx bx-check-double me-1"></i>Approve them</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Delete rule --}}
    <div class="modal fade li-modal" id="liDelete" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete rule</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-0">Delete the rule <strong id="liDeleteName"></strong>? Replies it already queued stay as they are.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="liDeleteGo">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@php
    $matchLabels = \App\Models\LinkedinReplyRule::MATCH_TYPES;
    $modeLabels = \App\Models\LinkedinReplyRule::REPLY_MODES;
    $approvalLabels = \App\Models\LinkedinReplyRule::APPROVALS;
    $hasAi = $settings->hasAi();
@endphp
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const U = {
        data: @json(route('linkedin-comments.data')),
        action: @json(route('linkedin-comments.action')),
        rules: @json(route('linkedin-comments.rules')),
        saveRule: @json(route('linkedin-comments.rule-save')),
        deleteRule: @json(route('linkedin-comments.rule-delete')),
        autoReply: @json(route('linkedin-comments.autoreply')),
        aiAll: @json(route('linkedin-comments.ai')),
    };
    const MANAGER = @json($manager);

    $('#tabPosts').on('change', '[data-autoreply]', function () {
        const $sw = $(this), on = $sw.is(':checked');
        post(U.autoReply, { id: $sw.data('autoreply'), on: on ? 1 : 0 })
            .done((r) => toastr.success(r.message || 'Saved.'))
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not save.'); });
    });
    const HAS_AI = @json($hasAi);
    const MATCH = @json($matchLabels);
    const MODES = @json($modeLabels);
    const APPROVALS = @json($approvalLabels);
    const DISTANCE = { F: '1st', S: '2nd', O: '3rd+' };
    const DM_BADGES = { queued: ['bg-info text-white', 'Message queued'], sent: ['bg-success', 'Message sent'], skipped: ['bg-secondary', 'Message skipped'], failed: ['bg-danger', 'Message failed'] };
    const TABS = [['review', 'To approve'], ['queued', 'Replying'], ['replied', 'Done'], ['other', 'Skipped & other'], ['all', 'All']];
    let tab = @json($tab);
    let comments = [];
    let again = null;

    $('#liAiAll').on('change', function () {
        const $sw = $(this), on = $sw.is(':checked');
        post(U.aiAll, { on: on ? 1 : 0 })
            .done((r) => toastr.success(r.message || 'Saved.'))
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not save.'); });
    });

    // the conversation the AI read before it wrote: the post, the comment answered, the others
    function threadHtml(c) {
        const others = (c.thread || []).filter((x) => !x.answers);
        const postText = c.post && c.post.text ? '<div class="lc-post"><span class="meta">Your post</span><div class="text-dark">' + esc(c.post.text) + '</div></div>' : '';
        if (!others.length && !postText) { return ''; }
        const lines = others.map((x) => '<div class="lc-line' + (x.reply ? ' is-reply' : '') + (x.mine ? ' is-mine' : '') + '">'
            + '<strong class="text-dark">' + esc(x.mine ? 'You' : (x.name || 'Someone')) + '</strong>' + (x.reply ? ' <span class="meta">(a reply)</span>' : '')
            + '<div class="text-dark">' + esc(x.text) + '</div></div>').join('');
        return '<details class="lc-thread mb-2"><summary class="small text-primary">The conversation the AI reads'
            + (others.length ? ' · ' + esc(num(others.length)) + ' other comment' + (others.length === 1 ? '' : 's') : '') + '</summary>' + postText + lines + '</details>';
    }

    // ------------------------------------------------------------------
    // Comments
    // ------------------------------------------------------------------

    function tabChips(counts) {
        counts = counts || {};
        const all = (counts.review || 0) + (counts.queued || 0) + (counts.replied || 0) + (counts.other || 0);
        $('#liTabs').html(TABS.map(([key, label]) => {
            const n = key === 'all' ? all : (counts[key] || 0);
            const hot = key === 'review' && n > 0;
            return '<button type="button" class="chip' + (tab === key ? ' is-on' : '') + (hot ? ' is-hot' : '') + '" data-tab="' + esc(key) + '">' + esc(label) + ' <span class="n">' + esc(num(n)) + '</span></button>';
        }).join(''));
    }

    function commentCard(c) {
        const editable = ['held', 'new', 'failed', 'skipped', 'drafting'].includes(c.status);
        const pick = tab === 'review' && c.status === 'held' && (c.replyText || '').trim() !== '';
        const head = '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">'
            + (pick ? '<input type="checkbox" class="form-check-input lc-pick" data-pick="' + esc(c.id) + '" checked aria-label="Approve this one with the others">' : '')
            + '<div class="min-w-0 me-auto">'
            +   '<h6>' + (c.authorUrl ? '<a href="' + esc(c.authorUrl) + '" target="_blank" rel="noopener" class="text-dark">' + esc(c.authorName) + '</a>' : esc(c.authorName))
            +     (c.distance && DISTANCE[c.distance] ? ' ' + badge('bg-light text-dark', DISTANCE[c.distance]) : '') + '</h6>'
            +   (c.authorHeadline ? '<div class="meta text-truncate" style="max-width: 36rem;">' + esc(c.authorHeadline) + '</div>' : '')
            +   '<div class="meta">' + esc(c.when)
            +     (c.post ? ' · on ' + (c.post.url ? '<a href="' + esc(c.post.url) + '" target="_blank" rel="noopener">"' + esc(c.post.excerpt) + '"</a>' : '"' + esc(c.post.excerpt) + '"') : '')
            +   '</div>'
            + '</div>'
            + '<div class="text-end">' + badge(c.statusBadge, c.statusLabel)
            +   (c.rule ? '<div class="meta mt-1">Rule: ' + esc(c.rule) + '</div>' : '')
            + '</div>'
            + '</div>';
        const parent = (c.thread || []).find((x) => x.answers);
        const quote = (c.isReply ? '<div class="meta mb-1"><i class="bx bx-subdirectory-right me-1"></i>A reply in a thread</div>' : '')
            + (parent ? '<div class="lc-parent"><span class="meta">It answers ' + esc(parent.mine ? 'you' : (parent.name || 'someone')) + ':</span><div class="text-dark">' + esc(parent.text) + '</div></div>' : '')
            + '<div class="quote mb-2">' + esc(c.body) + '</div>';
        const notes = (c.statusNote && c.status !== 'drafting' ? '<div class="meta mb-2"><i class="bx bx-info-circle me-1"></i>' + esc(c.statusNote) + '</div>' : '')
            + (c.lastError ? '<div class="small text-danger mb-2"><i class="bx bx-error-circle me-1"></i>' + esc(c.lastError) + '</div>' : '');
        const advice = !editable ? '' : (c.status === 'drafting'
            ? '<div class="lc-writing text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>The AI is reading the conversation and writing a reply. It shows here in a minute or two; you can write your own meanwhile.</div>'
            : (c.aiSkip ? '<div class="lc-advice text-dark"><i class="bx bx-error me-1"></i><strong>The AI advises skipping this one</strong>' + (c.aiWhy ? ': ' + esc(c.aiWhy) : '') + '. A reply is written below in case you want it.</div>'
                : (c.aiWhy && c.aiWritten ? '<div class="meta mb-2"><i class="bx bx-bot me-1"></i>' + esc(c.aiWhy) + '</div>' : '')));

        let body = '';
        if (editable) {
            const written = (c.replyText || '').trim() !== '';
            body = threadHtml(c) + advice
                + '<label class="form-label text-dark small mb-1" for="reply' + esc(c.id) + '">Your reply' + (c.aiWritten ? ' <span class="meta">(written by the AI)</span>' : '') + '</label>'
                + '<textarea class="form-control mb-2" id="reply' + esc(c.id) + '" rows="2" maxlength="1250" data-reply="' + esc(c.id) + '" placeholder="Write a reply…">' + esc(c.replyText || '') + '</textarea>'
                + (HAS_AI ? '<div class="input-group input-group-sm mb-2"><input type="text" class="form-control" maxlength="500" data-note="' + esc(c.id) + '" value="' + esc(c.aiNote || '') + '" placeholder="A note for the AI (optional), e.g. shorter, ask what they grow, thank them in Filipino" aria-label="A note for the AI">'
                    + '<button type="button" class="btn btn-outline-primary" data-draft="' + esc(c.id) + '"><i class="bx bx-bot me-1"></i>' + (written ? 'Write again' : 'Write with AI') + '</button></div>' : '')
                + '<div class="d-flex flex-wrap align-items-center gap-2">'
                +   '<button type="button" class="btn btn-sm btn-success" data-approve="' + esc(c.id) + '"><i class="bx bx-check me-1"></i>Approve &amp; send</button>'
                +   (HAS_AI ? '' : '<button type="button" class="btn btn-sm btn-outline-primary" disabled title="Set up the AI in Settings first"><i class="bx bx-bot me-1"></i>Write with AI</button>')
                +   (c.status !== 'skipped' ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-skip="' + esc(c.id) + '">Skip</button>' : '')
                +   '<div class="form-check ms-sm-2 mb-0"><input class="form-check-input" type="checkbox" id="like' + esc(c.id) + '" data-like="' + esc(c.id) + '"' + (c.likeIt ? ' checked' : '') + '>'
                +     '<label class="form-check-label small text-dark" for="like' + esc(c.id) + '">Like their comment too</label></div>'
                + '</div>';
        } else if (c.replyText) {
            body = '<div class="meta mb-1">' + (c.status === 'replied' ? 'Replied' + (c.repliedAt ? ' ' + esc(c.repliedAt) : '') : 'Will reply') + (c.likeIt ? ' · and like it' : '') + '</div>'
                + '<div class="reply">' + esc(c.replyText) + '</div>'
                + (c.status === 'queued' ? '<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-skip="' + esc(c.id) + '">Cancel this reply</button></div>' : '');
        }
        const dm = c.dmText
            ? '<div class="mt-2"><div class="meta mb-1">Message to them ' + (c.dmStatus && DM_BADGES[c.dmStatus] ? badge(DM_BADGES[c.dmStatus][0], DM_BADGES[c.dmStatus][1]) : badge('bg-light text-dark', 'After the reply')) + '</div>'
              + '<div class="reply">' + esc(c.dmText) + '</div></div>'
            : '';

        return '<div class="item" data-comment="' + esc(c.id) + '">' + head + quote + notes + body + dm + '</div>';
    }

    const EMPTY = {
        review: ['bx-check-circle', 'Nothing waiting for your OK.', MANAGER ? 'The AI\'s replies and the ones your rules hold show up here.' : 'Replies held by your rules show up here.'],
        queued: ['bx-time-five', 'No replies waiting to go out.', ''],
        replied: ['bx-comment-check', 'No replies sent yet.', ''],
        other: ['bx-comment', 'Nothing here.', 'Comments no rule matched, skipped ones and failures show up here.'],
        all: ['bx-comment-dots', 'No comments found yet.', 'Once the extension reads your recent posts, their comments appear here.'],
    };

    function picked() {
        return $('#liComments [data-pick]:checked').map((i, el) => $(el).data('pick')).get();
    }
    function showApproveAll() {
        const n = picked().length;
        $('#liApproveAll').toggleClass('d-none', !(tab === 'review' && n > 0))
            .html('<i class="bx bx-check-double me-1"></i>Approve ' + (n === $('#liComments [data-pick]').length ? 'every reply shown' : n + ' ticked') + ' (' + n + ')');
    }

    function loadComments() {
        clearTimeout(again);
        return $.get(U.data, { tab: tab }).done((r) => {
            const d = r.data || {};
            comments = d.comments || [];
            tabChips(d.counts);
            $('#liComments').html(comments.length ? comments.map(commentCard).join('') : emptyBox(...EMPTY[tab]));
            showApproveAll();
            // the AI is still writing some: look again shortly
            if (comments.some((c) => c.status === 'drafting')) {
                again = setTimeout(() => { if (!$('#liComments textarea:focus, #liComments input:focus').length) { loadComments(); } }, 30000);
            }
        }).fail((x) => { $('#liComments').html(emptyBox('bx-error', 'The comments could not be loaded.', 'Press Refresh to try again.')); fail(x, 'The comments could not be loaded.'); });
    }

    $('#liComments').on('change', '[data-pick]', showApproveAll);
    const allModal = new bootstrap.Modal(document.getElementById('liAllModal'));
    $('#liApproveAll').on('click', function () {
        const n = picked().length;
        if (!n) { return; }
        $('#liAllN').text(n === 1 ? '1 reply' : n + ' replies');
        allModal.show();
    });
    $('#liAllGo').on('click', function () {
        const ids = picked();
        if (!ids.length) { allModal.hide(); return; }
        const $btn = $(this);
        busy($btn, true, 'Approving');
        post(U.action, { action: 'approve_all', ids: ids })
            .done((r) => { allModal.hide(); toastr.success(r.message || 'Approved.', 'Approved'); loadComments(); })
            .fail((x) => fail(x, 'They could not be approved.'))
            .always(() => busy($btn, false));
    });

    $('#liTabs').on('click', '[data-tab]', function () {
        tab = String($(this).data('tab'));
        $('#liComments').html('<div class="skel"></div><div class="skel"></div>');
        loadComments();
    });
    $('#liRefresh').on('click', function () { const $b = $(this); busy($b, true, 'Loading'); loadComments().always(() => busy($b, false)); });

    $('#liComments').on('click', '[data-approve]', function () {
        const id = $(this).data('approve');
        const $btn = $(this);
        const text = ($('[data-reply="' + id + '"]').val() || '').trim();
        if (!text) { toastr.warning('Write the reply first.', 'Almost'); return; }
        busy($btn, true, 'Queuing');
        post(U.action, { id: id, action: 'approve', replyText: text, like: $('[data-like="' + id + '"]').is(':checked') ? 1 : 0 })
            .done((r) => { toastr.success(r.message || 'Reply queued.', 'Approved'); loadComments(); })
            .fail((x) => { fail(x, 'The reply could not be queued.'); busy($btn, false); });
    });
    $('#liComments').on('click', '[data-draft]', function () {
        const id = $(this).data('draft');
        const $btn = $(this);
        busy($btn, true, 'Writing');
        post(U.action, { id: id, action: 'draft', note: ($('[data-note="' + id + '"]').val() || '').trim() })
            .done((r) => {
                const d = r.data || {};
                if (MANAGER) { toastr[d.skip ? 'warning' : 'info'](r.message || 'Reply written.', 'AI'); loadComments(); return; }
                $('[data-reply="' + id + '"]').val(d.text || '').trigger('focus');
                toastr.info(r.message || 'Draft written.', 'AI');
            })
            .fail((x) => fail(x, 'The AI could not write a reply.'))
            .always(() => busy($btn, false));
    });
    $('#liComments').on('keydown', '[data-note]', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); $('[data-draft="' + $(this).data('note') + '"]').trigger('click'); }
    });
    $('#liComments').on('click', '[data-skip]', function () {
        const $btn = $(this);
        busy($btn, true, '');
        post(U.action, { id: $btn.data('skip'), action: 'skip' })
            .done((r) => { toastr.success(r.message || 'Skipped.', 'Done'); loadComments(); })
            .fail((x) => { fail(x, 'That could not be skipped.'); busy($btn, false); });
    });

    // ------------------------------------------------------------------
    // Rules
    // ------------------------------------------------------------------

    let rules = [];
    const ruleModal = new bootstrap.Modal(document.getElementById('liRule'));
    const delModal = new bootstrap.Modal(document.getElementById('liDelete'));
    let toDelete = null;

    function ruleCard(r) {
        const facts = [
            'Order ' + esc(r.priority),
            r.matchType === 'keywords' ? 'When the comment has: <span class="text-dark">' + esc(r.keywords || '') + '</span>' : esc(MATCH.any),
            esc(MODES[r.replyMode] || r.replyMode),
            esc(APPROVALS[r.approval] || r.approval),
            r.likeComment ? 'Likes the comment' : '',
            r.dmBody ? 'Sends a message to 1st-degree connections' : '',
        ].filter(Boolean).join(' · ');
        const preview = r.replyMode === 'ai' ? (r.aiInstructions ? '<div class="meta mt-2"><i class="bx bx-bot me-1"></i>' + esc(r.aiInstructions) + '</div>' : '')
            : (r.replyBody ? '<div class="reply mt-2">' + esc(r.replyBody) + '</div>' : '');
        return '<div class="item">'
            + '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">'
            +   '<div class="min-w-0"><h6>' + esc(r.name) + ' ' + (r.isActive ? badge('bg-success', 'On') : badge('bg-secondary', 'Off')) + '</h6>'
            +     '<div class="meta mt-1">' + facts + '</div></div>'
            +   '<div class="actions">'
            +     '<button type="button" class="btn btn-sm btn-outline-primary" data-edit-rule="' + esc(r.id) + '"><i class="bx bx-edit-alt me-1"></i>Edit</button>'
            +     '<button type="button" class="btn btn-sm btn-outline-danger" data-delete-rule="' + esc(r.id) + '"><i class="bx bx-trash"></i></button>'
            +   '</div>'
            + '</div>' + preview + '</div>';
    }

    function loadRules() {
        return $.get(U.rules).done((r) => {
            rules = r.data || [];
            $('#liRules').html(rules.length ? rules.map(ruleCard).join('')
                : emptyBox('bx-list-check', 'No reply rules yet.', MANAGER ? 'Without a rule, the AI writes a reply to each comment for your OK (the switch at the top), or they are listed for you to answer.' : 'Without a rule, comments are only listed here for you to answer by hand.'));
        }).fail((x) => { $('#liRules').html(emptyBox('bx-error', 'The rules could not be loaded.', '')); fail(x, 'The rules could not be loaded.'); });
    }

    const showBoxes = () => {
        $('#rKeywordsBox').toggleClass('d-none', $('#rMatch').val() !== 'keywords');
        const ai = $('#rMode').val() === 'ai';
        $('#rTemplateBox').toggleClass('d-none', ai);
        $('#rAiBox').toggleClass('d-none', !ai);
        $('#rApprovalHint').text($('#rApproval').val() === 'auto'
            ? 'Replies go out without asking you. Start with "Hold for my approval" until you trust the rule.'
            : 'Each reply waits in "To approve" until you approve it.');
    };
    $('#rMatch, #rMode, #rApproval').on('change', showBoxes);
    countInto($('#rBody'), $('#rBodyCounter'), 1250);
    countInto($('#rDm'), $('#rDmCounter'), 8000);
    $('#liRule').on('click', '[data-field]', function () {
        const target = $(this).closest('[data-fields-for]').data('fields-for');
        insertAtCursor(document.getElementById(target), '{' + $(this).data('field') + '}');
    });

    function openRule(r) {
        $('#rId').val(r ? r.id : '');
        $('#liRuleTitle').html('<i class="bx bx-list-check me-1"></i>' + (r ? 'Edit rule' : 'New rule'));
        $('#rName').val(r ? r.name : '');
        $('#rPriority').val(r ? r.priority : (rules.reduce((m, x) => Math.max(m, Number(x.priority) || 0), 0) + 10));
        $('#rActive').prop('checked', r ? !!r.isActive : true);
        $('#rMatch').val(r ? r.matchType : 'any');
        $('#rKeywords').val(r ? (r.keywords || '') : '');
        $('#rMode').val(r ? r.replyMode : 'template');
        $('#rBody').val(r ? (r.replyBody || '') : '').trigger('input');
        $('#rAi').val(r ? (r.aiInstructions || '') : '');
        $('#rApproval').val(r ? r.approval : 'review');
        $('#rLike').prop('checked', r ? !!r.likeComment : true);
        $('#rDm').val(r ? (r.dmBody || '') : '').trigger('input');
        showBoxes();
        ruleModal.show();
    }

    $('#liNewRule').on('click', () => openRule(null));
    $('#liRules').on('click', '[data-edit-rule]', function () { openRule(rules.find((r) => String(r.id) === String($(this).data('edit-rule')))); });

    $('#liRuleForm').on('submit', function (e) {
        e.preventDefault();
        const data = {
            name: $('#rName').val(),
            priority: $('#rPriority').val(),
            isActive: $('#rActive').is(':checked') ? 1 : 0,
            matchType: $('#rMatch').val(),
            keywords: $('#rKeywords').val(),
            replyMode: $('#rMode').val(),
            replyBody: $('#rBody').val(),
            aiInstructions: $('#rAi').val(),
            approval: $('#rApproval').val(),
            likeComment: $('#rLike').is(':checked') ? 1 : 0,
            dmBody: $('#rDm').val(),
        };
        if ($('#rId').val()) { data.id = $('#rId').val(); }
        const $btn = $('#rSave');
        busy($btn, true, 'Saving');
        post(U.saveRule, data).done((r) => {
            toastr.success(r.message || 'Rule saved.', 'Saved');
            ruleModal.hide();
            loadRules();
        }).fail((x) => fail(x, 'The rule could not be saved.')).always(() => busy($btn, false));
    });

    $('#liRules').on('click', '[data-delete-rule]', function () {
        toDelete = rules.find((r) => String(r.id) === String($(this).data('delete-rule')));
        if (!toDelete) { return; }
        $('#liDeleteName').text(toDelete.name);
        delModal.show();
    });
    $('#liDeleteGo').on('click', function () {
        if (!toDelete) { return; }
        const $btn = $(this);
        busy($btn, true, 'Deleting');
        post(U.deleteRule, { id: toDelete.id }).done((r) => {
            delModal.hide();
            toastr.success(r.message || 'Rule deleted.', 'Deleted');
            loadRules();
        }).fail((x) => fail(x, 'The rule could not be deleted.')).always(() => { busy($btn, false); toDelete = null; });
    });

    loadComments();
    loadRules();
});
</script>
@endsection
