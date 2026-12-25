{{--
    One lead's path through a flow, in a modal. Include it inside @section('script'),
    after jQuery + toastr. Open with AiFlowTimeline.open(runId); set AiFlowTimeline.onChange
    to reload the page's lists after Stop / Try again / pick a path / Move to another step (2026-12-25, partials/_flow-move).
--}}
@include('outreach::partials._flow-move')
<div class="modal fade" id="aifTimelineModal" tabindex="-1" aria-labelledby="aifTimelineTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title text-dark" id="aifTimelineTitle">Timeline</h5>
                    <div class="small text-secondary" id="aifTimelineSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="aifTimelineHead" class="mb-3"></div>
                <div id="aifTimelineBody"></div>
                <div id="aifTimelineMove" hidden></div>
            </div>
            <div class="modal-footer justify-content-between">
                <div id="aifTimelineActions" class="d-flex flex-wrap gap-2"></div>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<style>
.aif-tl { list-style: none; margin: 0; padding: 0; position: relative; }
.aif-tl::before { content: ''; position: absolute; left: 15px; top: 6px; bottom: 6px; width: 2px; background: #e3e6f0; }
.aif-tl li { position: relative; padding: 0 0 14px 44px; }
.aif-tl-dot { position: absolute; left: 2px; top: 0; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 15px; background: #74788d; }
.aif-tl-text { white-space: pre-wrap; word-break: break-word; background: #f5f6fb; border-radius: 6px; padding: 8px 10px; margin-top: 6px; font-size: 13px; }
</style>

<script>
window.AiFlowTimeline = (function () {
    var URLS = {
        timeline: '{{ route('outreach.aiflows.timeline') }}',
        action: '{{ route('outreach.aiflows.runAction') }}'
    };
    var TYPES = {
        enter: ['bx bx-log-in', '#34c38f'],
        step: ['bx bx-right-arrow-alt', '#74788d'],
        sent: ['bx bx-send', '#556ee6'],
        opened: ['bx bx-envelope-open', '#1f8f6a'],
        wait: ['bx bx-time-five', '#f1b44c'],
        reply: ['bx bx-reply', '#50a5f1'],
        branch: ['bx bx-git-branch', '#7c5cdb'],
        draft: ['bx bx-edit-alt', '#e83e8c'],
        approved: ['bx bx-check', '#34c38f'],
        skipped: ['bx bx-skip-next', '#74788d'],
        mark: ['bx bx-bookmark', '#fd7e14'],
        notify: ['bx bx-bell', '#f46a6a'],
        blocked: ['bx bx-block', '#f46a6a'],
        error: ['bx bx-error', '#f46a6a'],
        end: ['bx bx-flag', '#343a40'],
        handoff: ['bx bx-user-check', '#0f9d8a'],
        moved: ['bx bx-transfer-alt', '#556ee6']
    };
    var STATUS = {
        active: 'bg-primary', approval: 'bg-warning text-dark', needs_you: 'bg-danger', done: 'bg-success', stopped: 'bg-secondary'
    };
    var current = null;
    var api = { open: open, onChange: null };

    function esc(text) {
        return $('<div>').text(text === null || text === undefined ? '' : String(text)).html();
    }

    /** The timeline, or the "Move to another step" picker in its place. */
    function moving(on) {
        $('#aifTimelineMove').prop('hidden', !on);
        $('#aifTimelineHead, #aifTimelineBody').prop('hidden', on);
        $('#aifTimelineActions').toggleClass('invisible', on);
        if (!on) { $('#aifTimelineMove').html(''); }
    }

    function open(runId) {
        current = runId;
        moving(false);
        $('#aifTimelineTitle').text('Timeline');
        $('#aifTimelineSub').text('');
        $('#aifTimelineHead').html('');
        $('#aifTimelineActions').html('');
        $('#aifTimelineBody').html('<div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div>');
        $('#aifTimelineModal').modal('show');
        load();
    }

    function load() {
        $.get(URLS.timeline, { runId: current }).done(function (res) {
            if (!res.success) {
                $('#aifTimelineBody').html('<p class="text-danger mb-0">' + esc(res.message) + '</p>');
                return;
            }
            render(res.data);
        }).fail(function (xhr) {
            $('#aifTimelineBody').html('<p class="text-danger mb-0">' + esc(xhr.responseJSON?.message || 'Could not load the timeline.') + '</p>');
        });
    }

    function render(d) {
        var run = d.run, lead = d.lead;
        $('#aifTimelineTitle').text(lead ? (lead.name || lead.email) : 'Deleted lead');
        $('#aifTimelineSub').html(lead ? esc(lead.email) + (lead.place ? ' · ' + esc(lead.place) : '') : '');

        var head = '<div class="d-flex flex-wrap align-items-center gap-2">' +
            '<span class="badge ' + (STATUS[run.status] || 'bg-light text-dark') + '">' + esc(run.statusLabel) + '</span>' +
            (run.flowUrl ? '<a href="' + esc(run.flowUrl) + '" class="small">' + esc(run.flow) + '</a>' : '<span class="small text-secondary">' + esc(run.flow) + '</span>') +
            (lead && lead.stage ? '<span class="badge bg-light text-dark">Stage: ' + esc(lead.stage) + '</span>' : '') +
            (lead && lead.interest && lead.interest !== 'unknown' ? '<span class="badge bg-info text-white">' + esc(lead.interest.replace('_', ' ')) + '</span>' : '') +
            '</div>';
        if (run.step) {
            head += '<div class="mt-2 text-dark small"><strong>Now at:</strong> ' + esc(run.step) + '</div>';
        }
        if (run.note) {
            head += '<div class="small text-secondary">' + esc(run.note) + '</div>';
        }
        if (run.inboxUrl) {
            head += '<a href="' + esc(run.inboxUrl) + '" class="btn btn-sm btn-success mt-2"><i class="bx bx-envelope-open me-1"></i>Open in the Inbox</a>';
        }
        $('#aifTimelineHead').html(head);

        if (!d.events.length) {
            $('#aifTimelineBody').html('<p class="text-secondary mb-0">Nothing has happened yet.</p>');
        } else {
            $('#aifTimelineBody').html('<ul class="aif-tl">' + d.events.map(function (e) {
                var t = (e.type === 'end' && e.kind === 'handoff' ? TYPES.handoff : TYPES[e.type]) || TYPES.step;
                return '<li>' +
                    '<span class="aif-tl-dot" style="background:' + t[1] + '"><i class="' + t[0] + '"></i></span>' +
                    '<div class="text-dark">' + esc(e.summary) + (e.ai ? ' <span class="badge bg-info text-white">AI</span>' : '') +
                        (e.opens ? ' <span class="badge bg-success" title="The lead\'s email app showed this email (a rough sign)"><i class="bx bx-envelope-open me-1"></i>Opened' + (e.opens > 1 ? ' ' + e.opens + '×' : '') + '</span>' : '') + '</div>' +
                    '<div class="small text-secondary">' + esc(e.at) + (e.step ? ' · ' + esc(e.step) : '') + '</div>' +
                    (e.text ? '<div class="aif-tl-text text-dark">' + esc(e.text) + '</div>' : '') +
                    '</li>';
            }).join('') + '</ul>');
        }

        var actions = '';
        if (run.live && (run.status === 'needs_you' || run.atDecision)) {
            $.each(run.branches || {}, function (key, label) {
                actions += '<button type="button" class="btn btn-sm btn-outline-primary aif-tl-act" data-act="branch" data-branch="' + esc(key) + '">Go to "' + esc(label) + '"</button>';
            });
        }
        if (run.status === 'needs_you') {
            actions += '<button type="button" class="btn btn-sm btn-primary aif-tl-act" data-act="retry"><i class="bx bx-refresh me-1"></i>Try again</button>';
        }
        if (run.canMove) {
            actions += '<button type="button" class="btn btn-sm btn-outline-primary aif-tl-move"><i class="bx bx-transfer-alt me-1"></i>' + (run.live ? 'Move to another step' : 'Put back into the flow') + '</button>';
        }
        if (run.live) {
            actions += '<button type="button" class="btn btn-sm btn-outline-danger aif-tl-act" data-act="stop"><i class="bx bx-stop-circle me-1"></i>Stop the flow for this lead</button>';
        }
        $('#aifTimelineActions').html(actions);
    }

    $(document).on('click', '.aif-tl-move', function () {
        moving(true);
        LfMove.render($('#aifTimelineMove'), current, {
            onBack: function () { moving(false); },
            onDone: function () {
                moving(false);
                load();
                if (typeof api.onChange === 'function') {
                    api.onChange();
                }
            }
        });
    });

    $(document).on('click', '.aif-tl-act', function () {
        var $btn = $(this);
        $('.aif-tl-act').prop('disabled', true);
        $.post(URLS.action, { runId: current, action: $btn.data('act'), branch: $btn.data('branch') || '' }).done(function (res) {
            if (res.success) {
                toastr.success(res.message);
            } else {
                toastr.error(res.message);
            }
            load();
            if (typeof api.onChange === 'function') {
                api.onChange();
            }
        }).fail(function (xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not do that.');
            $('.aif-tl-act').prop('disabled', false);
        });
    });

    return api;
})();
</script>
