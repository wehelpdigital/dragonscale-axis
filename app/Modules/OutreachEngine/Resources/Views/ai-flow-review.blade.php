@extends('layouts.master')

@section('title') AI Flows: Review @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />

<style>
.aif-their-reply {
    white-space: pre-wrap;
    word-break: break-word;
    background: #f5f6fb;
    border-left: 3px solid #50a5f1;
    border-radius: 6px;
    padding: 10px 12px;
    font-size: 13.5px;
}
.aif-choice {
    background: #f4f0fd;
    border-left: 3px solid #7c5cdb;
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 13px;
}
.aif-approval .form-control { font-size: 14px; }
.aif-notice.is-new { border-left: 3px solid #f46a6a; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') AI Flows: Review @endslot
@endcomponent

<div class="card">
    <div class="card-body pb-0">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
            <p class="text-secondary mb-0">
                AI emails that wait for your OK, leads the flow could not move on its own, and the "Notify me" steps.
                Approved emails go out within your sending hours and daily limit.
            </p>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-light btn-sm" id="reload"><i class="bx bx-refresh me-1"></i>Refresh</button>
                <a href="{{ route('outreach.aiflows') }}" class="btn btn-light btn-sm"><i class="bx bx-list-ul me-1"></i>All flows</a>
            </div>
        </div>
        <ul class="nav nav-tabs nav-tabs-custom" role="tablist">
            <li class="nav-item" role="presentation">
                <a class="nav-link active" data-bs-toggle="tab" href="#tabApprovals" role="tab" aria-selected="true">
                    Replies to approve <span class="badge bg-danger ms-1" id="countApprovals">0</span>
                </a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link" data-bs-toggle="tab" href="#tabNeeds" role="tab" aria-selected="false">
                    Needs you <span class="badge bg-danger ms-1" id="countNeeds">0</span>
                </a>
            </li>
            <li class="nav-item" role="presentation">
                <a class="nav-link" data-bs-toggle="tab" href="#tabNotices" role="tab" aria-selected="false">
                    For you <span class="badge bg-danger ms-1" id="countNotices">0</span>
                </a>
            </li>
        </ul>
    </div>
</div>

<div class="tab-content">
    <div class="tab-pane active" id="tabApprovals" role="tabpanel">
        <div id="approvals"><div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div></div>
    </div>
    <div class="tab-pane" id="tabNeeds" role="tabpanel">
        <div id="needs"></div>
    </div>
    <div class="tab-pane" id="tabNotices" role="tabpanel">
        <div class="d-flex justify-content-end mb-2">
            <button type="button" class="btn btn-sm btn-light" id="allSeen"><i class="bx bx-check-double me-1"></i>Mark all as seen</button>
        </div>
        <div id="notices"></div>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>

@include('outreach::partials._ai-flow-timeline')

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        data: '{{ route('outreach.aiflows.reviewData') }}',
        draft: '{{ route('outreach.aiflows.draftAction') }}',
        run: '{{ route('outreach.aiflows.runAction') }}',
        seen: '{{ route('outreach.aiflows.noticesSeen') }}'
    };

    function esc(text) {
        return $('<div>').text(text === null || text === undefined ? '' : String(text)).html();
    }

    function empty(icon, title, text) {
        return '<div class="card"><div class="card-body text-center py-5">' +
            '<i class="' + icon + ' text-secondary" style="font-size: 2.5rem;"></i>' +
            '<p class="text-dark mt-2 mb-1">' + title + '</p>' +
            '<small class="text-secondary">' + text + '</small></div></div>';
    }

    function load() {
        $.get(URLS.data).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            render(res.data);
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not load the review list.');
        });
    }

    function render(d) {
        $('#countApprovals').text(d.counts.approvals).toggleClass('d-none', !d.counts.approvals);
        $('#countNeeds').text(d.counts.needsYou).toggleClass('d-none', !d.counts.needsYou);
        $('#countNotices').text(d.counts.notices).toggleClass('d-none', !d.counts.notices);

        // ---------- approvals ----------
        if (!d.approvals.length) {
            $('#approvals').html(empty('bx bx-check-circle', 'Nothing waits for your OK.', 'AI emails set to "Let me approve it first" show up here.'));
        } else {
            $('#approvals').html(d.approvals.map(function(a) {
                var html = '<div class="card aif-approval" data-id="' + a.id + '"><div class="card-body">';
                html += '<div class="d-flex flex-wrap justify-content-between gap-2 mb-2">' +
                    '<div><h5 class="mb-0 text-dark">' + esc(a.lead) + '</h5><small class="text-secondary">' + esc(a.email) + '</small></div>' +
                    '<div class="text-end small"><span class="text-dark">' + esc(a.flow) + '</span>' + (a.flowOn ? '' : ' <span class="badge bg-light text-dark">flow off</span>') +
                    '<br><span class="text-secondary">' + esc(a.step) + ' · written ' + esc(a.written) + '</span></div></div>';

                if (a.reply) {
                    html += '<div class="mb-2"><div class="small text-secondary mb-1"><i class="bx bx-reply me-1"></i>They wrote ' + esc(a.reply.when) +
                        (a.reply.subject ? ' · ' + esc(a.reply.subject) : '') + '</div>' +
                        '<div class="aif-their-reply text-dark">' + esc(a.reply.text || '(empty)') + '</div></div>';
                }
                if (a.choice) {
                    html += '<div class="aif-choice text-dark mb-3"><i class="bx bx-git-branch me-1"></i>The AI chose <strong>' + esc(a.choice.label) + '</strong>' +
                        (a.choice.reason ? ': ' + esc(a.choice.reason) : '') + '</div>';
                }

                html += '<label class="form-label text-dark fw-semibold mb-1">' + (a.reply ? 'Your answer' : 'The email') +
                    (a.aiWritten ? ' <span class="badge bg-info text-white">written by AI</span>' : '') + '</label>';
                if (a.subjectEditable) {
                    html += '<input type="text" class="form-control mb-2 draft-subject" maxlength="500" value="' + esc(a.subject) + '" aria-label="Subject">';
                } else {
                    html += '<div class="small text-secondary mb-1">Subject: <span class="text-dark">' + esc(a.subject) + '</span></div>';
                }
                html += '<textarea class="form-control draft-text" rows="7" aria-label="Email text">' + esc(a.text) + '</textarea>';
                html += '<div class="d-flex flex-wrap gap-2 mt-3 align-items-center">' +
                    '<button type="button" class="btn btn-success draft-act" data-act="send"><i class="bx bx-send me-1"></i>Send</button>' +
                    '<button type="button" class="btn btn-light draft-act" data-act="skip"><i class="bx bx-x me-1"></i>Don\'t send</button>' +
                    '<div class="input-group input-group-sm ms-md-auto" style="max-width: 420px;">' +
                        '<input type="text" class="form-control draft-note" maxlength="1000" placeholder="e.g. Shorter, and mention the free trial" aria-label="What to change">' +
                        '<button type="button" class="btn btn-outline-primary draft-act" data-act="rewrite"><i class="bx bx-bot me-1"></i>Write again</button>' +
                    '</div>' +
                    '<button type="button" class="btn btn-link btn-sm open-timeline" data-run="' + a.runId + '">Timeline</button>' +
                    '</div>';
                html += '<small class="text-body-secondary d-block mt-2">"Don\'t send" stops the flow for this lead. Answer them yourself in the Inbox if you like.</small>';
                html += '</div></div>';
                return html;
            }).join(''));
        }

        // ---------- needs you ----------
        if (!d.needsYou.length) {
            $('#needs').html(empty('bx bx-happy', 'Nothing needs you.', 'When the flow cannot go on by itself (for example the AI failed), the lead shows up here.'));
        } else {
            $('#needs').html('<div class="card"><div class="card-body"><div class="table-responsive"><table class="table align-middle mb-0"><thead class="table-light"><tr>' +
                '<th class="text-dark">Lead</th><th class="text-dark">Where</th><th class="text-dark">What happened</th><th class="text-dark text-end">What to do</th></tr></thead><tbody>' +
                d.needsYou.map(function(n) {
                    var buttons = '';
                    $.each(n.branches || {}, function(key, label) {
                        buttons += '<button type="button" class="btn btn-sm btn-outline-primary run-act mb-1" data-run="' + n.runId + '" data-act="branch" data-branch="' + esc(key) + '">' + esc(label) + '</button> ';
                    });
                    buttons += '<button type="button" class="btn btn-sm btn-primary run-act mb-1" data-run="' + n.runId + '" data-act="retry"><i class="bx bx-refresh me-1"></i>Try again</button> ' +
                        '<button type="button" class="btn btn-sm btn-outline-danger run-act mb-1" data-run="' + n.runId + '" data-act="stop">Stop</button> ' +
                        '<button type="button" class="btn btn-sm btn-light open-timeline mb-1" data-run="' + n.runId + '">Timeline</button>';
                    return '<tr><td><span class="fw-semibold text-dark">' + esc(n.lead) + '</span><br><small class="text-secondary">' + esc(n.email) + '</small></td>' +
                        '<td><span class="small text-dark">' + esc(n.flow) + '</span><br><small class="text-secondary">' + esc(n.step) + '</small></td>' +
                        '<td class="small text-dark">' + esc(n.note) + '</td>' +
                        '<td class="text-end">' + buttons + '</td></tr>';
                }).join('') + '</tbody></table></div></div></div>');
        }

        // ---------- notices ----------
        if (!d.notices.length) {
            $('#notices').html(empty('bx bx-bell', 'No notices yet.', '"Notify me" steps and replies that stopped a flow show up here.'));
        } else {
            $('#notices').html('<div class="card"><div class="card-body"><ul class="list-group list-group-flush">' +
                d.notices.map(function(n) {
                    return '<li class="list-group-item aif-notice' + (n.seen ? '' : ' is-new') + ' d-flex justify-content-between align-items-start gap-2">' +
                        '<div><div class="text-dark' + (n.seen ? '' : ' fw-semibold') + '">' + esc(n.text) + '</div>' +
                        '<small class="text-secondary">' + esc(n.flow) + ' · ' + esc(n.when) + '</small></div>' +
                        '<div class="text-nowrap">' + (n.runId ? '<button type="button" class="btn btn-sm btn-light open-timeline" data-run="' + n.runId + '" data-notice="' + n.id + '">Timeline</button> ' : '') +
                        (n.seen ? '' : '<button type="button" class="btn btn-sm btn-light notice-seen" data-id="' + n.id + '" title="Mark as seen" aria-label="Mark as seen"><i class="bx bx-check"></i></button>') +
                        '</div></li>';
                }).join('') + '</ul></div></div>');
        }
    }

    $(document).on('click', '.draft-act', function() {
        var $btn = $(this);
        var $card = $btn.closest('.aif-approval');
        var act = $btn.data('act');
        var payload = {
            id: $card.data('id'),
            action: act,
            subject: $card.find('.draft-subject').val() || '',
            text: $card.find('.draft-text').val(),
            note: $card.find('.draft-note').val() || ''
        };
        var label = $btn.html();

        $card.find('button').prop('disabled', true);
        $btn.html('<i class="bx bx-loader-alt bx-spin"></i>');

        $.post(URLS.draft, payload).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            toastr.success(res.message);
            if (act === 'rewrite') {
                $card.find('.draft-text').val(res.data.bodyText || '');
                if (res.data.subject && $card.find('.draft-subject').length) {
                    $card.find('.draft-subject').val(res.data.subject);
                }
                $card.find('.draft-note').val('');
            } else {
                $card.fadeOut(300, function() { load(); });
            }
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not do that.');
        }).always(function() {
            $card.find('button').prop('disabled', false);
            $btn.html(label);
        });
    });

    $(document).on('click', '.run-act', function() {
        var $btn = $(this);
        $btn.closest('tr').find('button').prop('disabled', true);
        $.post(URLS.run, { runId: $btn.data('run'), action: $btn.data('act'), branch: $btn.data('branch') || '' }).done(function(res) {
            if (res.success) {
                toastr.success(res.message);
            } else {
                toastr.error(res.message);
            }
            load();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not do that.');
            $btn.closest('tr').find('button').prop('disabled', false);
        });
    });

    $(document).on('click', '.notice-seen', function() {
        $.post(URLS.seen, { ids: [$(this).data('id')] }).always(load);
    });

    $(document).on('click', '.open-timeline', function() {
        var notice = $(this).data('notice');
        if (notice) {
            $.post(URLS.seen, { ids: [notice] });
        }
        AiFlowTimeline.open($(this).data('run'));
    });

    $('#allSeen').on('click', function() {
        $.post(URLS.seen, { all: 1 }).done(function(res) {
            toastr.success(res.message);
            load();
        });
    });

    $('#reload').on('click', load);
    AiFlowTimeline.onChange = load;

    load();
});
</script>
@endsection
