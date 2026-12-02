@extends('layouts.master')

@section('title') LinkedIn Campaigns @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Campaigns @endslot
    @endcomponent

    @php
        $inviteTemplates = $templates->where('kind', 'invite_note')->values();
        $messageTemplates = $templates->where('kind', 'message')->values();
        $templateBodies = $templates->pluck('body', 'id');
    @endphp

    <div id="li">
        @include('linkedin._status', ['status' => $status])
        @if ($settings->messagesEnabled === false)
            <div class="alert alert-warning d-flex align-items-start gap-2 py-2" role="alert">
                <i class="bx bx-pause-circle fs-5 mt-1"></i>
                <div class="text-dark"><strong>Messages are paused.</strong> Connect requests keep going, but nobody gets a welcome message, a follow-up or a DM until you switch Messages back on in <a href="{{ route('linkedin-settings.index') }}">Settings &gt; What runs</a>. Update your campaigns' messages first.</div>
            </div>
        @endif

        @php $noNotes = $inviteTemplates->isEmpty() && ! $hasAi; $noMessages = $messageTemplates->isEmpty() && ! $hasAi; @endphp
        @if ($noNotes || $noMessages)
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-message-square-detail fs-4"></i>
                <div class="text-dark">
                    @if ($noNotes && $noMessages)
                        You have no saved connect notes or messages yet, and no AI set up to write personal notes
                        (set it up in <a href="{{ route('linkedin-settings.index') }}" class="fw-semibold">Settings</a>).
                    @elseif ($noNotes)
                        You have no saved connect notes yet (requests can still go without one), and no AI set up to write personal notes
                        (set it up in <a href="{{ route('linkedin-settings.index') }}" class="fw-semibold">Settings</a>).
                    @else
                        You have no saved messages yet, so nobody gets a message after they accept.
                    @endif
                    Write them in <a href="{{ route('linkedin-messages.index') }}" class="fw-semibold">LinkedIn &rsaquo; Messages</a>.
                </div>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <div class="mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Outreach campaigns</h4>
                        <p class="text-secondary mb-0 small">
                            How a campaign works: it searches LinkedIn for the people you describe <i class="bx bx-right-arrow-alt"></i>
                            sends each a connect request (with your note, if you chose one) <i class="bx bx-right-arrow-alt"></i>
                            once they accept, it waits the hours you set and sends your message <i class="bx bx-right-arrow-alt"></i>
                            if they don't answer, an optional follow-up goes after the days you set. It stops for anyone who replies.
                            Daily limits and active hours come from Settings. Times are Philippine time.
                        </p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                        @include('linkedin._check-accepted')
                        <button type="button" class="btn btn-primary" id="liNew"><i class="bx bx-plus me-1"></i>New campaign</button>
                    </div>
                    <div class="small text-secondary mt-1" id="liAcceptedNote"></div>
                </div>

                <div id="liList">
                    <div class="skel"></div><div class="skel"></div>
                </div>
            </div>
        </div>
    </div>

    {{-- Create / edit --}}
    <div class="modal fade li-modal" id="liCampaign" tabindex="-1" aria-labelledby="liCampaignTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
            <div class="modal-content">
                <form id="liCampaignForm" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="liCampaignTitle"><i class="bx bx-target-lock me-1"></i>New campaign</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id" id="cId">

                        <div class="mb-3">
                            <label for="cName" class="form-label text-dark">Campaign name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="cName" name="name" maxlength="150" placeholder="e.g. Restaurant owners in Metro Manila" required>
                        </div>

                        <div class="sec">
                            <h6>Who to find</h6>
                            <div class="btn-group w-100 mb-3" role="group" aria-label="How to describe the search">
                                <input type="radio" class="btn-check" name="searchMode" id="cModeBuilder" value="builder" autocomplete="off" checked>
                                <label class="btn btn-outline-primary" for="cModeBuilder"><i class="bx bx-edit-alt me-1"></i>Simple search</label>
                                <input type="radio" class="btn-check" name="searchMode" id="cModeUrl" value="url" autocomplete="off">
                                <label class="btn btn-outline-primary" for="cModeUrl"><i class="bx bx-link me-1"></i>Paste a LinkedIn search</label>
                            </div>

                            <div id="cBuilder">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label for="cKeywords" class="form-label text-dark">Keywords</label>
                                        <input type="text" class="form-control" id="cKeywords" name="searchKeywords" maxlength="255" placeholder="e.g. restaurant owner">
                                    </div>
                                    <div class="col-md-6">
                                        <label for="cTitle" class="form-label text-dark">Job title</label>
                                        <input type="text" class="form-control" id="cTitle" name="searchTitle" maxlength="255" placeholder="e.g. Owner OR Founder OR CEO">
                                    </div>
                                </div>
                                <div class="mt-3">
                                    <span class="form-label text-dark d-block">Connection level</span>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" id="cNetS" name="searchNetwork[]" value="S" checked>
                                        <label class="form-check-label text-dark" for="cNetS">2nd</label>
                                    </div>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" id="cNetO" name="searchNetwork[]" value="O" checked>
                                        <label class="form-check-label text-dark" for="cNetO">3rd and beyond</label>
                                    </div>
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" id="cNetF" name="searchNetwork[]" value="F">
                                        <label class="form-check-label text-dark" for="cNetF">1st</label>
                                    </div>
                                    <div class="form-text">1st-degree people are already your connections, so they are skipped.</div>
                                </div>
                                <div class="form-text mt-2"><i class="bx bx-map me-1"></i>Need a location, industry or company filter? Set those on LinkedIn itself and use "Paste a LinkedIn search".</div>
                            </div>

                            <div id="cUrlBox" class="d-none">
                                <label for="cUrl" class="form-label text-dark">LinkedIn search address <span class="text-danger">*</span></label>
                                <textarea class="form-control li-mono" id="cUrl" name="searchUrl" rows="3" maxlength="4000" placeholder="https://www.linkedin.com/search/results/people/?keywords=..."></textarea>
                                <ol class="small text-secondary mt-2 mb-0 ps-3">
                                    <li>On LinkedIn, search for something and choose <strong class="text-dark">People</strong>.</li>
                                    <li>Set the filters you want: Locations, Industry, Current company, Connections and so on.</li>
                                    <li>Copy the address from the browser bar and paste it here. (Regular LinkedIn people searches only; Sales Navigator searches are not supported.)</li>
                                </ol>
                            </div>

                            <div class="row g-3 mt-1">
                                <div class="col-md-8">
                                    <label for="cExclude" class="form-label text-dark">Skip people whose name or headline has</label>
                                    <input type="text" class="form-control" id="cExclude" name="excludeKeywords" maxlength="2000" placeholder="e.g. recruiter, student, intern, hiring">
                                    <div class="form-text">Comma separated, whole words.</div>
                                </div>
                                <div class="col-md-4">
                                    <label for="cMax" class="form-label text-dark">Most people to find</label>
                                    <input type="number" class="form-control" id="cMax" name="maxProspects" min="1" max="5000" value="300" required>
                                </div>
                            </div>
                        </div>

                        <div class="sec">
                            <h6>Messages</h6>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="cInvite" class="form-label text-dark">Connect note</label>
                                    <select class="form-select" id="cInvite" name="inviteTemplateId">
                                        <option value="ai" {{ $hasAi ? '' : 'disabled' }}>A personal note by the AI for each person{{ $hasAi ? '' : ' (set up the AI in Settings first)' }}</option>
                                        <option value="">No note</option>
                                        @foreach ($inviteTemplates as $t)
                                            <option value="{{ $t->id }}">{{ $t->name }}</option>
                                        @endforeach
                                    </select>
                                    <div class="sample mt-2 d-none" id="cInvitePreview"></div>
                                    <div class="mt-2 d-none" id="cInviteAi">
                                        <div class="form-text mt-0">The AI writes each note for the person: their first name and one thing about them (a recent post Engage saw, else their role, business or place), and why connecting makes sense. Up to 200 characters, never a pitch.
                                            Free LinkedIn accounts can add a note to only a few requests a month; after that, requests go without one.</div>
                                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="cAiNoteTry"><i class="bx bx-bot me-1"></i>Write an example</button>
                                        <div class="sample mt-2 d-none" id="cAiNoteSample"></div>
                                    </div>
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="checkbox" id="cWithoutNote" name="sendWithoutNote" value="1" checked>
                                        <label class="form-check-label text-dark small" for="cWithoutNote">If LinkedIn refuses the note (free accounts get only a few a month), send the request without it</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label for="cMessage" class="form-label text-dark">Message once they accept</label>
                                    <select class="form-select" id="cMessage" name="messageTemplateId">
                                        <option value="ai" {{ $hasAi ? '' : 'disabled' }}>A personal message by the AI for each person{{ $hasAi ? '' : ' (set up the AI in Settings first)' }}</option>
                                        <option value="">Don't message</option>
                                        @foreach ($messageTemplates as $t)
                                            <option value="{{ $t->id }}">{{ $t->name }}</option>
                                        @endforeach
                                    </select>
                                    <div class="sample mt-2 d-none" id="cMessagePreview"></div>
                                    <div class="mt-2 d-none" id="cMessageAi">
                                        <div class="form-text mt-0">The AI writes each person's first message: thanks by first name, one thing about them (a recent post Engage saw, else their role, business or place) and one easy question to start talking. Never a pitch.
                                            Only people who accepted in the last {{ \App\Services\Linkedin\LinkedinWelcomeMessages::WINDOW_DAYS }} days get one.</div>
                                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="cAiMsgTry"><i class="bx bx-bot me-1"></i>Write an example</button>
                                        <div class="sample mt-2 d-none" id="cAiMsgSample"></div>
                                    </div>
                                    <label for="cDelay" class="form-label text-dark mt-2">Wait this many hours after they accept</label>
                                    <input type="number" class="form-control" id="cDelay" name="messageDelayHours" min="0" max="336" value="4" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="cFollowup" class="form-label text-dark">Follow-up if they don't reply</label>
                                    <select class="form-select" id="cFollowup" name="followupTemplateId">
                                        <option value="">No follow-up</option>
                                        @foreach ($messageTemplates as $t)
                                            <option value="{{ $t->id }}">{{ $t->name }}</option>
                                        @endforeach
                                    </select>
                                    <div class="sample mt-2 d-none" id="cFollowupPreview"></div>
                                </div>
                                <div class="col-md-6">
                                    <label for="cFollowupDays" class="form-label text-dark">Send the follow-up after (days without a reply)</label>
                                    <input type="number" class="form-control" id="cFollowupDays" name="followupDelayDays" min="1" max="60" value="5" required>
                                </div>
                            </div>
                            @if ($templates->isEmpty())
                                <p class="small text-secondary mt-2 mb-0">No saved messages yet. <a href="{{ route('linkedin-messages.index') }}">Write them in Messages</a>, then come back and choose them here.</p>
                            @endif
                        </div>

                        <div class="sec">
                            <h6>Engage</h6>
                            <label for="cEngage" class="form-label text-dark">Comment on their posts</label>
                            <select class="form-select" id="cEngage" name="engageMode">
                                @foreach ($engageModes as $value => $label)
                                    <option value="{{ $value }}" {{ $value === 'both' ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                            <div class="form-text">"Before and after connecting" comments on everyone the campaign finds, whether or not they have accepted yet. Comments on their posts go out at random times through the day (see <a href="{{ route('linkedin-engage.index') }}">Engage</a>, where you switch it on and set how many).</div>
                        </div>

                        <div class="sec">
                            <h6>Notes</h6>
                            <textarea class="form-control" id="cNotes" name="notes" rows="2" maxlength="2000" placeholder="Anything to remember about this campaign (only you see this)"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="cSave"><i class="bx bx-save me-1"></i>Save campaign</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- Delete --}}
    <div class="modal fade li-modal" id="liDelete" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete campaign</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark">Delete <strong id="liDeleteName"></strong>?</p>
                    <p class="small text-secondary mb-0">People it found but never contacted are removed. Anyone already contacted stays in Prospects and is never invited twice.</p>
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
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

@include('linkedin._check-accepted-script')
    // people who accepted show in the campaigns' counts at once
    $(document).on('li:accepted', () => load());

    const U = {
        data: @json(route('linkedin-campaigns.data')),
        save: @json(route('linkedin-campaigns.save')),
        status: @json(route('linkedin-campaigns.status')),
        del: @json(route('linkedin-campaigns.delete')),
        searchNow: @json(route('linkedin-campaigns.search-now')),
        aiNote: @json(route('linkedin-campaigns.ai-note')),
    };
    const HAS_AI = @json($hasAi);
    const BODIES = @json($templateBodies);
    const modal = new bootstrap.Modal(document.getElementById('liCampaign'));
    const delModal = new bootstrap.Modal(document.getElementById('liDelete'));
    let rows = [];
    let toDelete = null;

    const shorten = (s, n) => { s = String(s || ''); return s.length > n ? s.slice(0, n - 1) + '…' : s; };
    const NETWORK = { F: '1st', S: '2nd', O: '3rd+' };

    function searchHtml(c) {
        if (c.searchKeywords || c.searchTitle) {
            const bits = [];
            if (c.searchKeywords) { bits.push('<span class="text-dark">' + esc(c.searchKeywords) + '</span>'); }
            if (c.searchTitle) { bits.push('<span class="text-secondary">title:</span> <span class="text-dark">' + esc(c.searchTitle) + '</span>'); }
            const net = String(c.searchNetwork || '').split(',').filter(Boolean).map((n) => NETWORK[n] || n).join(', ');
            return '<i class="bx bx-search me-1 text-secondary"></i>' + bits.join(' · ') + (net ? ' <span class="sub">(' + esc(net) + ')</span>' : '')
                + ' <a href="' + esc(c.searchUrl) + '" target="_blank" rel="noopener" class="small ms-1">open on LinkedIn <i class="bx bx-link-external"></i></a>';
        }
        return '<i class="bx bx-link me-1 text-secondary"></i><span class="text-dark">LinkedIn search link</span> <span class="li-mono text-secondary">' + esc(shorten(c.searchUrl, 70)) + '</span>'
            + ' <a href="' + esc(c.searchUrl) + '" target="_blank" rel="noopener" class="small ms-1">open <i class="bx bx-link-external"></i></a>';
    }

    function card(c) {
        const k = c.counts || {};
        const buttons = [];
        if (c.status !== 'active') { buttons.push('<button type="button" class="btn btn-sm btn-success" data-status="active" data-id="' + esc(c.id) + '"><i class="bx bx-play me-1"></i>' + (c.status === 'paused' ? 'Resume' : 'Start') + '</button>'); }
        if (c.status === 'active') { buttons.push('<button type="button" class="btn btn-sm btn-warning" data-status="paused" data-id="' + esc(c.id) + '"><i class="bx bx-pause me-1"></i>Pause</button>'); }
        if (c.status !== 'done') { buttons.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-status="done" data-id="' + esc(c.id) + '"><i class="bx bx-flag me-1"></i>Finish</button>'); }
        if (!c.searchExhausted || !k.total) { buttons.push('<button type="button" class="btn btn-sm btn-outline-info" data-search-now="' + esc(c.id) + '" title="Read one search page now, whatever the hours"><i class="bx bx-search-alt me-1"></i>Search now</button>'); }
        buttons.push('<button type="button" class="btn btn-sm btn-outline-primary" data-edit="' + esc(c.id) + '"><i class="bx bx-edit-alt me-1"></i>Edit</button>');
        buttons.push('<button type="button" class="btn btn-sm btn-outline-danger" data-delete="' + esc(c.id) + '"><i class="bx bx-trash"></i></button>');

        const msgs = [
            ['Note', c.inviteTemplate || 'No note'],
            ['Message', c.messageTemplate ? c.messageTemplate + ' (after ' + c.messageDelayHours + ' h)' : "Don't message"],
            ['Follow-up', c.followupTemplate ? c.followupTemplate + ' (after ' + c.followupDelayDays + ' days)' : 'None'],
        ].map((m) => '<span class="text-secondary">' + esc(m[0]) + ':</span> <span class="text-dark">' + esc(m[1]) + '</span>').join(' <span class="text-secondary">·</span> ');

        const facts = [];
        facts.push(c.lastSearched ? 'Last searched ' + esc(c.lastSearched) : 'Not searched yet');
        if (c.searchExhausted && !k.total) {
            facts.push('<span class="text-danger"><i class="bx bx-error-circle me-1"></i>LinkedIn showed nobody for this search. Open it on LinkedIn to check it lists people, then press Search now or edit the search.</span>');
        } else if (c.searchExhausted) {
            facts.push('<span class="text-dark"><i class="bx bx-check-double me-1"></i>Search finished: no more new people to find</span>');
        }
        if (k.skipped) { facts.push(esc(num(k.skipped)) + ' skipped'); }
        facts.push('up to ' + esc(num(c.maxProspects)) + ' people');

        return '<div class="item">'
            + '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">'
            +   '<div class="min-w-0"><h6>' + esc(c.name) + ' ' + badge(c.statusBadge, c.statusLabel)
            +     (c.engageMode && c.engageMode !== 'off' ? ' <span class="badge bg-light text-dark" title="Comments on their posts"><i class="bx bx-conversation me-1"></i>' + esc(c.engageLabel || 'Engage') + '</span>' : '') + '</h6>'
            +     '<div class="meta mt-1">' + searchHtml(c) + '</div>'
            +     '<div class="meta mt-1">' + msgs + '</div></div>'
            +   '<div class="actions">' + buttons.join('') + '</div>'
            + '</div>'
            + '<div class="funnel">'
            +   '<div><b>' + esc(num(k.total)) + '</b><span>Found</span></div>'
            +   '<div><b>' + esc(num(k.new)) + '</b><span>Waiting</span></div>'
            +   '<div><b>' + esc(num(k.invited)) + '</b><span>Invited</span></div>'
            +   '<div><b>' + esc(num(k.connected)) + '</b><span>Connected</span></div>'
            +   '<div><b>' + esc(num(k.messaged)) + '</b><span>Messaged</span></div>'
            + '</div>'
            + '<div class="d-flex flex-wrap justify-content-between gap-2 mt-2">'
            +   '<div class="meta">' + facts.join(' · ') + '</div>'
            +   '<div class="meta"><i class="bx bx-message-rounded-check me-1"></i><span class="text-dark fw-semibold">' + esc(num(k.replied)) + '</span> replied</div>'
            + '</div>'
            + (c.notes ? '<div class="meta mt-1"><i class="bx bx-note me-1"></i>' + esc(c.notes) + '</div>' : '')
            + '</div>';
    }

    function load() {
        return $.get(U.data).done((r) => {
            rows = r.data || [];
            $('#liList').html(rows.length ? rows.map(card).join('')
                : emptyBox('bx-target-lock', 'No campaigns yet.', 'Press "New campaign" to describe who you want to connect with.')
                  + '<div class="text-center mt-3"><button type="button" class="btn btn-primary" data-new><i class="bx bx-plus me-1"></i>New campaign</button></div>');
        }).fail((x) => { $('#liList').html(emptyBox('bx-error', 'The campaigns could not be loaded.', 'Refresh the page to try again.')); fail(x, 'The campaigns could not be loaded.'); });
    }

    // ---- editor
    const setMode = (mode) => {
        $('#cModeBuilder').prop('checked', mode === 'builder');
        $('#cModeUrl').prop('checked', mode === 'url');
        $('#cBuilder').toggleClass('d-none', mode !== 'builder');
        $('#cUrlBox').toggleClass('d-none', mode !== 'url');
    };
    $('input[name=searchMode]').on('change', function () { setMode(this.value); });

    const preview = ($select, $box) => {
        const body = BODIES[$select.val()];
        $box.text(body || '').toggleClass('d-none', !body);
    };
    const previews = () => {
        preview($('#cInvite'), $('#cInvitePreview'));
        $('#cInviteAi').toggleClass('d-none', $('#cInvite').val() !== 'ai');
        preview($('#cMessage'), $('#cMessagePreview'));
        $('#cMessageAi').toggleClass('d-none', $('#cMessage').val() !== 'ai');
        preview($('#cFollowup'), $('#cFollowupPreview'));
    };
    $('#cInvite, #cMessage, #cFollowup').on('change', previews);

    function openEditor(c) {
        const form = document.getElementById('liCampaignForm');
        form.reset();
        $('#cId').val(c ? c.id : '');
        $('#cAiNoteTry').data('id', c ? c.id : null);
        $('#cAiNoteSample').addClass('d-none').text('');
        $('#cAiMsgTry').data('id', c ? c.id : null);
        $('#cAiMsgSample').addClass('d-none').text('');
        $('#liCampaignTitle').html('<i class="bx bx-target-lock me-1"></i>' + (c ? 'Edit campaign' : 'New campaign'));
        if (c) {
            $('#cName').val(c.name);
            const builder = !!(c.searchKeywords || c.searchTitle);
            setMode(builder ? 'builder' : 'url');
            $('#cKeywords').val(c.searchKeywords || '');
            $('#cTitle').val(c.searchTitle || '');
            const net = String(c.searchNetwork || 'S,O').split(',');
            $('#cNetS').prop('checked', net.includes('S'));
            $('#cNetO').prop('checked', net.includes('O'));
            $('#cNetF').prop('checked', net.includes('F'));
            $('#cUrl').val(builder ? '' : (c.searchUrl || ''));
            $('#cExclude').val(c.excludeKeywords || '');
            $('#cMax').val(c.maxProspects);
            $('#cInvite').val(c.inviteAi ? 'ai' : (c.inviteTemplateId ? String(c.inviteTemplateId) : ''));
            $('#cAiNoteTry').data('id', c.id);
            $('#cWithoutNote').prop('checked', !!c.sendWithoutNote);
            $('#cMessage').val(c.messageAi ? 'ai' : (c.messageTemplateId ? String(c.messageTemplateId) : ''));
            $('#cDelay').val(c.messageDelayHours);
            $('#cFollowup').val(c.followupTemplateId ? String(c.followupTemplateId) : '');
            $('#cFollowupDays').val(c.followupDelayDays);
            $('#cNotes').val(c.notes || '');
            $('#cEngage').val(c.engageMode || 'off');
        } else {
            setMode('builder');
            $('#cEngage').val('both');
            $('#cInvite').val(HAS_AI ? 'ai' : '');
            $('#cMessage').val(HAS_AI ? 'ai' : '');
        }
        previews();
        modal.show();
    }

    // ---- an example of the AI's personal note, for the next person this campaign would ask
    $('#cAiNoteTry').on('click', function () {
        const $btn = $(this);
        const id = $btn.data('id');
        if (!id) { toastr.info('Save the campaign first: the example is written for one of its people.'); return; }
        busy($btn, true, 'Writing');
        post(U.aiNote, { id: id })
            .done((r) => {
                const d = r.data || {};
                $('#cAiNoteSample').removeClass('d-none').text('To ' + d.who + (d.headline ? ' (' + d.headline + ')' : '') + ':\n\n' + d.note + '\n\n' + d.length + ' / 200 characters');
            })
            .fail((x) => fail(x, 'The example could not be written.'))
            .always(() => busy($btn, false));
    });

    // ---- an example of the AI's welcome message, for someone of this campaign who accepted (else the next person)
    $('#cAiMsgTry').on('click', function () {
        const $btn = $(this);
        const id = $btn.data('id');
        if (!id) { toastr.info('Save the campaign first: the example is written for one of its people.'); return; }
        busy($btn, true, 'Writing');
        post(U.aiNote, { id: id, kind: 'message' })
            .done((r) => {
                const d = r.data || {};
                $('#cAiMsgSample').removeClass('d-none').text('To ' + d.who + (d.headline ? ' (' + d.headline + ')' : '') + ':\n\n' + d.note + '\n\n' + d.length + ' / ' + d.max + ' characters');
            })
            .fail((x) => fail(x, 'The example could not be written.'))
            .always(() => busy($btn, false));
    });

    $('#liNew').on('click', () => openEditor(null));
    $('#liList').on('click', '[data-new]', () => openEditor(null));
    $('#liList').on('click', '[data-edit]', function () { openEditor(rows.find((c) => String(c.id) === String($(this).data('edit')))); });

    $('#liCampaignForm').on('submit', function (e) {
        e.preventDefault();
        const data = {
            id: $('#cId').val(),
            name: $('#cName').val(),
            searchMode: $('input[name=searchMode]:checked').val(),
            searchUrl: $('#cUrl').val(),
            searchKeywords: $('#cKeywords').val(),
            searchTitle: $('#cTitle').val(),
            searchNetwork: $('input[name="searchNetwork[]"]:checked').map(function () { return this.value; }).get(),
            excludeKeywords: $('#cExclude').val(),
            maxProspects: $('#cMax').val(),
            inviteTemplateId: $('#cInvite').val(),
            sendWithoutNote: $('#cWithoutNote').is(':checked') ? 1 : 0,
            messageTemplateId: $('#cMessage').val(),
            messageDelayHours: $('#cDelay').val(),
            followupTemplateId: $('#cFollowup').val(),
            followupDelayDays: $('#cFollowupDays').val(),
            engageMode: $('#cEngage').val() || 'off',
            notes: $('#cNotes').val(),
        };
        if (!data.id) { delete data.id; }
        const $btn = $('#cSave');
        busy($btn, true, 'Saving');
        post(U.save, data).done((r) => {
            toastr.success(r.message || 'Campaign saved.', 'Saved');
            modal.hide();
            load();
        }).fail((x) => fail(x, 'The campaign could not be saved.')).always(() => busy($btn, false));
    });

    // ---- start / pause / finish
    $('#liList').on('click', '[data-status]', function () {
        const $btn = $(this);
        busy($btn, true, '');
        post(U.status, { id: $btn.data('id'), status: $btn.data('status') })
            .done((r) => { toastr.success(r.message || 'Updated.', 'Done'); load(); })
            .fail((x) => { fail(x, 'The campaign could not be changed.'); busy($btn, false); });
    });

    // ---- search now (one page, at the extension's next check), then refresh the list for a few minutes
    let refresher = null;
    $('#liList').on('click', '[data-search-now]', function () {
        const $btn = $(this);
        busy($btn, true, 'Asking');
        post(U.searchNow, { id: $btn.data('search-now') })
            .done((r) => {
                toastr.success(r.message || 'Asked.', 'Search now');
                let rounds = 0;
                clearInterval(refresher);
                refresher = setInterval(() => { rounds++; load(); if (rounds >= 12) { clearInterval(refresher); } }, 15000);
            })
            .fail((x) => fail(x, 'The search could not be asked for.'))
            .always(() => busy($btn, false));
    });

    // ---- delete
    $('#liList').on('click', '[data-delete]', function () {
        toDelete = rows.find((c) => String(c.id) === String($(this).data('delete')));
        if (!toDelete) { return; }
        $('#liDeleteName').text(toDelete.name);
        delModal.show();
    });
    $('#liDeleteGo').on('click', function () {
        if (!toDelete) { return; }
        const $btn = $(this);
        busy($btn, true, 'Deleting');
        post(U.del, { id: toDelete.id }).done((r) => {
            delModal.hide();
            toastr.success(r.message || 'Campaign deleted.', 'Deleted');
            load();
        }).fail((x) => fail(x, 'The campaign could not be deleted.')).always(() => { busy($btn, false); toDelete = null; });
    });

    load();
});
</script>
@endsection
