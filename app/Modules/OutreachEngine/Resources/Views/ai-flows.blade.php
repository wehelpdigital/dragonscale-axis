@extends('layouts.master')

@section('title') AI Flows @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />

<style>
.aif-starter {
    display: block;
    width: 100%;
    height: 100%;
    text-align: left;
    padding: 14px 16px;
    border: 1px solid #e3e6f0;
    border-radius: 10px;
    background: #fff;
    transition: border-color .12s ease, box-shadow .12s ease;
}
.aif-starter:hover, .aif-starter:focus-visible {
    border-color: #556ee6;
    box-shadow: 0 6px 18px rgba(30, 40, 80, .12);
    outline: none;
}
.aif-starter i { font-size: 26px; color: #556ee6; }
.aif-starter.is-busy { opacity: .6; pointer-events: none; }
.aif-review-pill { font-size: 13px; }
.aif-flow-name { font-weight: 600; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') AI Flows @endslot
@endcomponent

@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<!-- Intro + new flow -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-start gap-3">
            <div class="flex-grow-1">
                <h4 class="card-title mb-1">AI Flows</h4>
                <p class="text-secondary mb-0">
                    Build what happens to each lead, step by step: send an email, wait, wait for a reply,
                    let the AI read the reply and pick a path, let the AI answer, notify you.
                    Every email still goes through your sending hours, daily limit, slow start, unsubscribe link and do-not-email list.
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('outreach.aiflows.review') }}" class="btn btn-light">
                    <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                </a>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#startersModal">
                    <i class="bx bx-plus me-1"></i>New flow
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Setup notes -->
<div id="setupNotes"></div>

<!-- Flows -->
<div class="card">
    <div class="card-body">
        <h5 class="card-title mb-3">Your flows</h5>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="text-dark">Flow</th>
                        <th class="text-dark text-center">Steps</th>
                        <th class="text-dark text-center">In the flow</th>
                        <th class="text-dark text-center">Needs you</th>
                        <th class="text-dark text-center">Finished</th>
                        <th class="text-dark text-center">Emails sent</th>
                        <th class="text-dark">Changed</th>
                        <th class="text-dark text-end">Actions</th>
                    </tr>
                </thead>
                <tbody id="flowRows">
                    <tr><td colspan="8" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- How it works with the Email Flow emails -->
<div class="card">
    <div class="card-body">
        <h5 class="card-title mb-2"><i class="bx bx-info-circle me-1 text-primary"></i>Your Email Flow emails</h5>
        <p class="text-dark mb-1" id="sequenceNote">&mdash;</p>
        <p class="text-secondary small mb-0">
            Only one flow can hold a lead at a time, and nobody gets both. A lead goes into a flow only if it was never emailed.
            Replies that ask to stop always put the address on the do-not-email list, whatever the flow says.
        </p>
    </div>
</div>

<!-- Starters -->
<div class="modal fade" id="startersModal" tabindex="-1" aria-labelledby="startersTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="startersTitle"><i class="bx bx-git-branch me-2 text-primary"></i>Start a new flow</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">Pick a ready-made flow and change it, or start empty. It stays off until you switch it on.</p>
                <div class="row g-3">
                    @foreach($starters as $key => $starter)
                        <div class="col-md-6">
                            <button type="button" class="aif-starter" data-starter="{{ $key }}">
                                <div class="d-flex gap-3">
                                    <i class="{{ $starter['icon'] }}"></i>
                                    <div>
                                        <div class="fw-semibold text-dark mb-1">{{ $starter['name'] }}</div>
                                        <div class="text-secondary small">{{ $starter['text'] }}</div>
                                    </div>
                                </div>
                            </button>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Delete -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-1">Delete <strong id="deleteName"></strong>?</p>
                <p class="text-secondary small mb-0">Leads in it leave the flow. Nothing more is sent to them from it. Emails already sent stay in your Inbox.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        data: '{{ route('outreach.aiflows.data') }}',
        create: '{{ route('outreach.aiflows.create') }}',
        destroy: '{{ route('outreach.aiflows.destroy') }}',
        settings: '{{ route('outreach.settings') }}',
        emailFlow: '{{ route('outreach.flow') }}',
        review: '{{ route('outreach.aiflows.review') }}'
    };

    function esc(text) {
        return $('<div>').text(text === null || text === undefined ? '' : String(text)).html();
    }

    function num(n, cls) {
        return n > 0 ? '<span class="fw-semibold ' + (cls || 'text-dark') + '">' + n + '</span>' : '<span class="text-secondary">0</span>';
    }

    function load() {
        $.get(URLS.data).done(function(res) {
            if (!res.success) {
                toastr.error(res.message || 'Could not load the flows.');
                return;
            }
            render(res.data);
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not load the flows.');
        });
    }

    function render(d) {
        var notes = [];
        if (!d.setup.saved || !d.setup.smtp) {
            notes.push(['warning', 'bx bx-envelope', 'Add your sending email (SMTP) in <a href="' + URLS.settings + '">Settings</a> before you switch a flow on.']);
        }
        if (!d.setup.ai) {
            notes.push(['warning', 'bx bx-bot', 'AI steps need an AI provider and key in <a href="' + URLS.settings + '">Settings</a>.']);
        }
        if (!d.setup.imap) {
            notes.push(['warning', 'bx bx-inbox', 'Add your inbox (IMAP) in <a href="' + URLS.settings + '">Settings</a>, or the flows never see replies.']);
        }
        if (!d.sending) {
            notes.push(['info', 'bx bx-power-off', 'Automatic sending is off, so flows do not send yet. Switch it on in <a href="' + URLS.emailFlow + '">Email Flow</a> (the same switch, hours and daily limit work for flows).']);
        }
        $('#setupNotes').html(notes.map(function(n) {
            return '<div class="alert alert-' + n[0] + ' d-flex align-items-center gap-2 py-2" role="alert"><i class="' + n[1] + ' fs-5"></i><div class="text-dark">' + n[2] + '</div></div>';
        }).join(''));

        var waiting = d.review.approvals + d.review.needsYou + d.review.notices;
        $('#reviewBadge').text(waiting).toggleClass('d-none', waiting === 0);

        if (!d.flows.length) {
            $('#flowRows').html(
                '<tr><td colspan="8" class="text-center py-5">' +
                '<i class="bx bx-git-branch text-secondary" style="font-size: 2.5rem;"></i>' +
                '<p class="text-dark mt-2 mb-1">No flows yet.</p>' +
                '<small class="text-secondary">Click "New flow" and pick a ready-made one to start.</small>' +
                '</td></tr>'
            );
        } else {
            $('#flowRows').html(d.flows.map(function(f) {
                return '<tr>' +
                    '<td><a href="' + esc(f.editUrl) + '" class="aif-flow-name text-dark">' + esc(f.name) + '</a><br>' +
                        (f.on ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-light text-dark">Off</span>') +
                        (f.usesAi ? ' <span class="badge bg-info text-white"><i class="bx bx-bot"></i> AI</span>' : '') + '</td>' +
                    '<td class="text-center text-dark">' + f.steps + '</td>' +
                    '<td class="text-center">' + num(f.inFlow) + '</td>' +
                    '<td class="text-center">' + num(f.needsYou, 'text-danger') + '</td>' +
                    '<td class="text-center">' + num(f.finished) + '</td>' +
                    '<td class="text-center">' + num(f.sent) + '</td>' +
                    '<td class="text-secondary small">' + esc(f.updated) + '</td>' +
                    '<td class="text-end text-nowrap">' +
                        '<a href="' + esc(f.editUrl) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit-alt me-1"></i>Open</a> ' +
                        '<button type="button" class="btn btn-sm btn-outline-danger delete-btn" data-id="' + f.id + '" data-name="' + esc(f.name) + '" aria-label="Delete"><i class="bx bx-trash"></i></button>' +
                    '</td></tr>';
            }).join(''));
        }

        var seq = d.sequence;
        var text;
        if (d.anyOn) {
            text = 'A flow is on, so new leads go into it instead of your Email Flow emails.';
            if (seq.inProgress > 0) {
                text += ' ' + seq.inProgress + ' lead(s) already in those emails still get their follow-ups there.';
            }
        } else if (seq.emails > 0) {
            text = 'No flow is on, so your ' + seq.emails + ' Email Flow email(s) keep sending as before. When you switch a flow on, new leads go into the flow, and people already in those emails finish there.';
        } else {
            text = 'You have no Email Flow emails. Leads are emailed only by the flows you switch on.';
        }
        $('#sequenceNote').text(text);
    }

    $('.aif-starter').on('click', function() {
        var $btn = $(this);
        $('.aif-starter').addClass('is-busy');
        $.post(URLS.create, { starter: $btn.data('starter') }).done(function(res) {
            if (res.success) {
                window.location.href = res.data.editUrl;
            } else {
                toastr.error(res.message);
                $('.aif-starter').removeClass('is-busy');
            }
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not make the flow.');
            $('.aif-starter').removeClass('is-busy');
        });
    });

    var toDelete = null;
    $(document).on('click', '.delete-btn', function() {
        toDelete = { id: $(this).data('id'), row: $(this).closest('tr') };
        $('#deleteName').text($(this).data('name'));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function() {
        if (!toDelete) {
            return;
        }
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');
        $.post(URLS.destroy, { id: toDelete.id }).done(function(res) {
            if (res.success) {
                $('#deleteModal').modal('hide');
                toastr.success(res.message);
                load();
            } else {
                toastr.error(res.message);
            }
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not delete the flow.');
        }).always(function() {
            $btn.prop('disabled', false).html('Delete');
            toDelete = null;
        });
    });

    load();
});
</script>
@endsection
