@extends('layouts.master')

@section('title') Email flows - {{ $a['name'] }} @endsection

@section('css')
@include('mailflows._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') {{ $a['crumb'] }} @endslot
        @slot('title') Email flows @endslot
    @endcomponent

    <div id="mf">
        @if (! empty($a['sales']))
            @include('mailflows._sales_nav')
        @elseif (! empty($a['crm']))
            @include('mailflows._crm_nav')
        @endif
        {{-- Who sends --}}
        @if (! $sender['type'])
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert" id="senderAlert">
                <i class="bx bx-mail-send fs-4"></i>
                <div class="text-dark"><strong>Nothing can send these emails yet.</strong> {{ $sender['problem'] }}
                    <a href="#" class="fw-semibold" data-bs-toggle="modal" data-bs-target="#settingsModal">Open the settings</a>.</div>
            </div>
        @elseif ($settings['paused'])
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-pause-circle fs-4"></i>
                <div class="text-dark"><strong>Every {{ $a['name'] }} email flow is paused</strong> (Settings). Nobody moves and nothing is sent until you switch it back.</div>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1">{{ $a['name'] }} email flows</h4>
                        <p class="text-secondary mb-0 small">
                            @if (! empty($a['sales']))
                                Emails to {{ $a['name'] }}'s buyers that go out by themselves: reminders when a checkout is not paid, and when a receipt comes in, a payment is not accepted or a sale is paid.
                                The ready-made ones are here switched off: open each, check its words and switch it on when it is right. Ignored sales and test payments never get them.
                            @elseif (! empty($a['crm']))
                                Emails to {{ $a['name'] }}'s contacts in the CRM: an offer to everyone whose email is live, a welcome for new contacts, a follow-up when a tag goes on,
                                and the people you put in from the CRM's contacts. Contacts marked Do not email, bounced or unsubscribed never get them.
                            @elseif ($a['key'] === 'touristguide')
                                Emails that go out by themselves when a business sends an inquiry, a traveler or a business owner signs up, or a business goes live; and newsletters.
                            @else
                                Emails that go out by themselves when a player signs up, stops playing or buys something; and newsletters to groups of players.
                            @endif
                            @if ($sender['type'])
                                <br>Sent from <strong class="text-dark">{{ $sender['label'] }}</strong>.
                            @endif
                        </p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="{{ $urls['people'] }}" class="btn btn-light"><i class="bx bx-group me-1"></i>People</a>
                        <button type="button" class="btn btn-light" data-bs-toggle="modal" data-bs-target="#settingsModal"><i class="bx bx-cog me-1"></i>Settings</button>
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newModal"><i class="bx bx-plus me-1"></i>New flow</button>
                    </div>
                </div>
                <div class="row g-3" id="flowList">
                    <div class="col-12 text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div>
                </div>
            </div>
        </div>

        @if ($a['key'] === 'touristguide')
        <div class="card">
            <div class="card-body">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h5 class="card-title mb-0">What the site sent lately</h5>
                    <button type="button" class="btn btn-sm btn-light" id="loadEvents"><i class="bx bx-refresh me-1"></i>Refresh</button>
                </div>
                <p class="text-secondary small">TouristGuide.ph tells DS AXIS about sign-ups and businesses going live (the inquiries come in on their own). If this stays empty after someone signs up, check that the site has RG_MOTHER_INQUIRY_URL and RG_MOTHER_INQUIRY_KEY set.</p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr><th class="text-dark">When</th><th class="text-dark">What</th><th class="text-dark">Who</th><th class="text-dark">Flows</th></tr></thead>
                        <tbody id="eventRows"><tr><td colspan="4" class="text-center text-secondary py-3">Loading&hellip;</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
        @endif
    </div>

    {{-- New flow --}}
    <div class="modal fade mf-modal" id="newModal" tabindex="-1" aria-labelledby="newTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="newTitle"><i class="bx bx-plus-circle text-primary me-2"></i>New email flow</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-secondary">Start from a ready-made flow and change anything in it, or start empty.</p>
                    <div class="row g-3" id="mfTemplates">
                        @foreach ($templates as $t)
                            <div class="col-md-6">
                                <div class="tpl" role="button" tabindex="0" data-template="{{ $t['key'] }}">
                                    <div class="fw-semibold text-dark mb-1"><i class="bx bx-envelope text-primary me-1"></i>{{ $t['name'] }}</div>
                                    <div class="small text-secondary">{{ $t['about'] }}</div>
                                </div>
                            </div>
                        @endforeach
                        <div class="col-md-6">
                            <div class="tpl" role="button" tabindex="0" data-template="">
                                <div class="fw-semibold text-dark mb-1"><i class="bx bx-file-blank text-primary me-1"></i>Empty flow</div>
                                <div class="small text-secondary">Only a Start step: pick who goes in and add the emails.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Settings --}}
    <div class="modal fade mf-modal" id="settingsModal" tabindex="-1" aria-labelledby="settingsTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="settingsTitle"><i class="bx bx-cog text-primary me-2"></i>{{ $a['name'] }} email settings</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="sSender" class="form-label text-dark fw-semibold">Who sends the emails</label>
                            <select class="form-select" id="sSender">
                                @foreach ($senders as $k => $label)
                                    <option value="{{ $k }}" @selected($settings['sender'] === $k)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <div class="form-text text-body-secondary">Mailboxes are set up in <a href="{{ route('mailbox.settings') }}">Mailbox &gt; Settings</a> (a company per business, each with its own mailbox). Replies go to that mailbox.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="sResendFrom" class="form-label text-dark fw-semibold">Resend From address</label>
                            <input type="text" class="form-control" id="sResendFrom" maxlength="191" value="{{ $settings['resendFrom'] }}" placeholder="hello@{{ $a['key'] === 'touristguide' || $a['key'] === 'sales_touristguide' ? 'touristguide.ph' : (in_array($a['key'], ['sales_lemonjuice'], true) ? 'lemonjuice.io' : (in_array($a['key'], ['sales_anee'], true) ? 'anee.io' : 'dragonscalegames.com')) }}">
                            <div class="form-text text-body-secondary">{{ $resendKey ? 'Only when Resend sends. Its domain must be verified in Resend.' : 'Resend has no key on this server (RESEND_KEY), so it cannot send yet.' }}</div>
                        </div>
                        <div class="col-md-6">
                            <label for="sReplyTo" class="form-label text-dark fw-semibold">Reply-to (Resend only)</label>
                            <input type="email" class="form-control" id="sReplyTo" maxlength="191" value="{{ $settings['replyTo'] }}" placeholder="Where replies go">
                        </div>
                        <div class="col-md-6">
                            <label for="sFromName" class="form-label text-dark fw-semibold">From name</label>
                            <input type="text" class="form-control" id="sFromName" maxlength="120" value="{{ $settings['fromName'] }}" placeholder="{{ $a['name'] }}">
                        </div>
                        @if (! empty($a['sales']))
                            <div class="col-12">
                                <label for="sPayLink" class="form-label text-dark fw-semibold">Where buyers pay (link)</label>
                                <input type="url" class="form-control" id="sPayLink" maxlength="500" value="{{ $settings['payLink'] }}" placeholder="{{ $a['site'] !== '' ? $a['site'] : 'https://...' }}">
                                <div class="form-text text-body-secondary">The {pay_link} of a sale that has no checkout page of its own{{ $a['key'] === 'sales_store' ? ' (store orders never do)' : '' }}. Empty: {{ $a['site'] !== '' ? $a['site'] : 'the link and its button are left out' }}.</div>
                            </div>
                        @endif
                        <div class="col-md-6">
                            <label for="sPostal" class="form-label text-dark fw-semibold">Address in the footer</label>
                            <input type="text" class="form-control" id="sPostal" maxlength="300" value="{{ $settings['postalAddress'] }}" placeholder="e.g. Makati City, Philippines">
                            <div class="form-text text-body-secondary">Newsletters should carry a postal address (anti-spam rules).</div>
                        </div>
                        <div class="col-12">
                            <label for="sAbout" class="form-label text-dark fw-semibold">About {{ $a['name'] }} (for emails the AI writes)</label>
                            <textarea class="form-control" id="sAbout" rows="4" maxlength="4000" placeholder="What it is, who it is for, what people can do, links the AI may use.">{{ $settings['about'] }}</textarea>
                            <div class="form-text text-body-secondary">{{ $ai ? 'The AI reads this for every email it writes.' : 'No AI key is set (Studio > Settings): emails can only be written by you for now.' }}</div>
                        </div>
                        <div class="col-md-4">
                            <label for="sFrom" class="form-label text-dark fw-semibold">Send from (hour)</label>
                            <input type="number" class="form-control" id="sFrom" min="0" max="23" value="{{ $settings['sendFrom'] }}">
                        </div>
                        <div class="col-md-4">
                            <label for="sUntil" class="form-label text-dark fw-semibold">Until (hour)</label>
                            <input type="number" class="form-control" id="sUntil" min="1" max="24" value="{{ $settings['sendUntil'] }}">
                        </div>
                        <div class="col-md-4">
                            <label for="sCap" class="form-label text-dark fw-semibold">Most emails a day</label>
                            <input type="number" class="form-control" id="sCap" min="1" max="5000" value="{{ $settings['dailyCap'] }}">
                        </div>
                        <div class="col-12">
                            <div class="form-text text-body-secondary mt-0">Philippine time. Emails marked "any hour" (the confirmations) go at once, day or night.</div>
                            <div class="form-check form-switch mt-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="sPaused" @checked($settings['paused'])>
                                <label class="form-check-label text-dark" for="sPaused">Pause every {{ $a['name'] }} email flow</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="saveSettings"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Delete --}}
    <div class="modal fade mf-modal" id="deleteModal" tabindex="-1" aria-labelledby="deleteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="deleteTitle"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0">Delete <strong id="deleteName"></strong>? The people in it stop where they are, and nothing more is sent by it.</p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('mailflows._helpers')
    const U = @json($urls);
    let toDelete = null;

    function load() {
        $.get(U.flows_data).done(function (res) {
            const flows = res.data.flows;
            if (!flows.length) {
                $('#flowList').html('<div class="col-12">' + emptyBox('bx-envelope', 'No email flows yet.', 'Press New flow and start from a ready-made one.') + '</div>');
                return;
            }
            $('#flowList').html(flows.map(function (f) {
                return '<div class="col-md-6 col-xl-4"><div class="flow-card">'
                    + '<div class="d-flex align-items-start justify-content-between gap-2">'
                    + '<a href="' + esc(f.url) + '" class="fw-semibold text-dark fs-6">' + esc(f.name) + '</a>'
                    + '<div class="form-check form-switch m-0" title="On / off"><input class="form-check-input flow-switch" type="checkbox" role="switch" data-id="' + f.id + '" aria-label="Switch ' + esc(f.name) + ' on or off"' + (f.on ? ' checked' : '') + '></div>'
                    + '</div>'
                    + '<div class="small text-secondary"><i class="bx bx-play-circle me-1"></i>' + esc(f.trigger) + '</div>'
                    + (f.problem ? '<div class="small text-danger"><i class="bx bx-error-circle me-1"></i>' + esc(f.problem) + '</div>' : '')
                    + '<div class="nums mt-1"><span><b>' + num(f.active) + '</b> in it now</span><span><b>' + num(f.done) + '</b> finished</span>'
                    + '<span><b>' + num(f.sent) + '</b> sent</span><span><b>' + pct(f.opened, f.sent) + '</b> opened</span><span><b>' + pct(f.clicked, f.sent) + '</b> clicked</span>'
                    + (f.failed ? '<span class="text-danger"><b class="text-danger">' + num(f.failed) + '</b> failed</span>' : '') + '</div>'
                    + '<div class="mt-auto pt-2 d-flex gap-2">'
                    + '<a href="' + esc(f.url) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit me-1"></i>Open</a>'
                    + '<button type="button" class="btn btn-sm btn-light flow-copy" data-id="' + f.id + '"><i class="bx bx-copy me-1"></i>Copy</button>'
                    + '<button type="button" class="btn btn-sm btn-light text-danger flow-delete" data-id="' + f.id + '" data-name="' + esc(f.name) + '"><i class="bx bx-trash"></i><span class="visually-hidden">Delete</span></button>'
                    + '</div></div></div>';
            }).join(''));
        }).fail(function (xhr) { fail(xhr, 'Could not load the flows.'); });
    }

    $(document).on('change', '.flow-switch', function () {
        const $sw = $(this).prop('disabled', true);
        const on = this.checked;
        post(U.flow_switch, { id: $sw.data('id'), on: on ? 1 : 0 }).done(function (res) {
            toastr.success(res.message);
        }).fail(function (xhr) {
            $sw.prop('checked', !on);
            fail(xhr, 'Could not switch it.');
        }).always(function () { $sw.prop('disabled', false); load(); });
    });

    $(document).on('click keydown', '.tpl', function (e) {
        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') { return; }
        e.preventDefault();
        const $t = $(this);
        if ($t.data('busy')) { return; }
        $t.data('busy', true).css('opacity', .6);
        post(U.flow_create, { template: $t.data('template') }).done(function (res) {
            window.location = res.data.url;
        }).fail(function (xhr) {
            $t.data('busy', false).css('opacity', 1);
            fail(xhr, 'Could not make the flow.');
        });
    });

    $(document).on('click', '.flow-copy', function () {
        const $b = $(this);
        busy($b, true, '');
        post(U.flow_copy, { id: $b.data('id') }).done(function (res) {
            toastr.success(res.message);
            load();
        }).fail(function (xhr) { fail(xhr, 'Could not copy it.'); }).always(function () { busy($b, false); });
    });

    $(document).on('click', '.flow-delete', function () {
        toDelete = $(this).data('id');
        $('#deleteName').text($(this).data('name'));
        $('#deleteModal').modal('show');
    });
    $('#confirmDelete').on('click', function () {
        if (!toDelete) { return; }
        const $b = $(this);
        busy($b, true, 'Deleting');
        post(U.flow_delete, { id: toDelete }).done(function (res) {
            $('#deleteModal').modal('hide');
            toastr.success(res.message);
            load();
        }).fail(function (xhr) { fail(xhr, 'Could not delete it.'); }).always(function () { busy($b, false); toDelete = null; });
    });

    $('#saveSettings').on('click', function () {
        const $b = $(this);
        busy($b, true, 'Saving');
        post(U.settings, {
            sender: $('#sSender').val(), resendFrom: $('#sResendFrom').val(), replyTo: $('#sReplyTo').val(), fromName: $('#sFromName').val(),
            postalAddress: $('#sPostal').val(), about: $('#sAbout').val(), sendFrom: $('#sFrom').val(), sendUntil: $('#sUntil').val(),
            dailyCap: $('#sCap').val(), paused: $('#sPaused').is(':checked') ? 1 : 0, payLink: $('#sPayLink').val() || ''
        }).done(function (res) {
            toastr.success(res.message + (res.data.sender.type ? ' Sending from ' + res.data.sender.label + '.' : ' ' + res.data.sender.problem));
            $('#settingsModal').modal('hide');
            setTimeout(function () { window.location.reload(); }, 900);
        }).fail(function (xhr) { fail(xhr, 'Could not save the settings.'); }).always(function () { busy($b, false); });
    });

    function loadEvents() {
        if (!$('#eventRows').length) { return; }
        $.get(U.events).done(function (res) {
            const ev = res.data.events;
            $('#eventRows').html(ev.length ? ev.map(function (e) {
                return '<tr><td class="text-secondary small text-nowrap">' + esc(e.at) + '</td><td class="text-dark small">' + esc(e.type.replace(/[._]/g, ' ')) + '</td>'
                    + '<td class="text-dark small">' + esc(e.email || '') + '</td><td class="text-secondary small">' + esc(e.note || '') + '</td></tr>';
            }).join('') : '<tr><td colspan="4" class="text-center py-3"><p class="text-dark mb-0">Nothing yet.</p><small class="text-secondary">Inquiries and sign-ups show here as they arrive.</small></td></tr>');
        }).fail(function (xhr) { fail(xhr, 'Could not load what the site sent.'); });
    }
    $('#loadEvents').on('click', loadEvents);

    load();
    loadEvents();
});
</script>
@endsection
