{{--
    "Move to another step" (2026-12-25, the user: "in the lead finder flows add a feature where i can move a contact that has replied
    to a different card in the flow to go from there. like for example, if AI put it in a different path, i can move it to a different one").
    A picker drawn inside a modal that is already open (the timeline, the replies list): LfMove.render($box, runId, { onDone, onBack }).
    It lists every step of the lead's flow but Start, with the paths it sits on and what happens there, and posts
    runAction {action: 'move', nodeId}. Included by partials/_ai-flow-timeline and partials/_flow-emails (once per page).
--}}
@once
<style>
.lfm-steps { display: flex; flex-direction: column; gap: 6px; max-height: 46vh; overflow-y: auto; padding-right: 2px; }
.lfm-step { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #e3e6f0; border-radius: 8px; padding: 9px 12px; cursor: pointer; background: #fff; }
.lfm-step:hover { border-color: #c5cdf5; }
.lfm-step.is-picked { border-color: #556ee6; box-shadow: 0 0 0 1px #556ee6; background: #f5f7ff; }
.lfm-step.is-here { background: #f8f9fc; }
.lfm-step input { margin-top: 4px; flex: 0 0 auto; }
.lfm-step .lfm-path { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 3px; }
.lfm-step .lfm-what { font-size: 12.5px; color: #555b6d; margin-top: 2px; }
.lfm-quote { padding: 8px 12px; border-left: 3px solid #50a5f1; background: #f5f6fb; border-radius: 0 6px 6px 0; color: #191d24; font-size: 13px; overflow-wrap: anywhere; }
[data-bs-theme="dark"] .lfm-step { background: #2a3042; border-color: #3a4260; }
[data-bs-theme="dark"] .lfm-step.is-picked { background: #2f3651; }
[data-bs-theme="dark"] .lfm-quote { background: #2a3042; color: #eff2f7; }
</style>
<script>
window.LfMove = (function () {
    var URLS = {
        timeline: '{{ route('outreach.aiflows.timeline') }}',
        action: '{{ route('outreach.aiflows.runAction') }}'
    };
    var TOKEN = '{{ csrf_token() }}';
    var ICONS = {
        send: 'bx-send', wait: 'bx-time-five', wait_reply: 'bx-reply', decision: 'bx-git-branch', ai_reply: 'bx-bot',
        mark: 'bx-bookmark', handoff: 'bx-user-check', end: 'bx-flag', goto: 'bx-subdirectory-right'
    };

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /** What happens when the lead is put at this step. */
    function what(s) {
        switch (s.kind) {
            case 'send': return 'Sends this email to them, in the same thread.';
            case 'wait': return 'Waits, then goes on to the step after it.';
            case 'wait_reply': return 'Waits for their next reply.';
            case 'decision': return 'The AI reads their last reply again and picks a path.';
            case 'ai_reply': return s.approval ? 'The AI writes an answer to their last reply, for your OK (Review).' : 'The AI writes an answer to their last reply and sends it on its own.';
            case 'mark': return 'Marks the lead, then goes on to the step after it.';
            case 'handoff': return 'Hands them over to you in the Inbox.';
            case 'end': return 'Ends the flow for them.';
            case 'goto': return s.target ? 'Jumps to ' + s.target + '.' : 'Jumps to the step it points at.';
            default: return '';
        }
    }

    function stepHtml(s) {
        var title = 'Step ' + s.number + ' · ' + s.kindLabel + (s.title ? ': ' + s.title : '');
        return '<label class="lfm-step' + (s.here ? ' is-here' : '') + '" data-node="' + esc(s.id) + '">' +
            '<input type="radio" class="form-check-input" name="lfmStep" value="' + esc(s.id) + '"' + (s.here ? ' disabled' : '') + '>' +
            '<span class="flex-grow-1" style="min-width:0">' +
                '<span class="text-dark"><i class="bx ' + (ICONS[s.kind] || 'bx-right-arrow-alt') + ' me-1 text-primary" aria-hidden="true"></i>' + esc(title) + '</span>' +
                (s.here ? ' <span class="badge bg-primary">Here now</span>' : '') +
                (s.path.length ? '<span class="lfm-path">' + s.path.map(function (p, i) {
                    return (i ? '<i class="bx bx-chevron-right text-secondary" aria-hidden="true"></i>' : '') + '<span class="badge bg-light text-dark">' + esc(p) + '</span>';
                }).join('') + '</span>' : '<span class="lfm-path"><span class="badge bg-light text-dark">Main line</span></span>') +
                '<span class="d-block lfm-what">' + esc(what(s)) + '</span>' +
            '</span></label>';
    }

    /**
     * Draw the picker in $box (a modal's body). opts.onDone(message) after a move, opts.onBack() for "Back".
     */
    function render($box, runId, opts) {
        opts = opts || {};
        var picked = null;
        $box.html('<div class="text-center text-secondary py-4"><span class="spinner-border spinner-border-sm text-primary me-1" role="status" aria-hidden="true"></span>Loading the steps…</div>');
        $.get(URLS.timeline, { runId: runId }).done(function (res) {
            var d = res.data, run = d.run, lead = d.lead;
            var who = lead ? (lead.name || lead.email) : 'This lead';
            var now = run.live ? 'Now at ' + run.step + '.' : 'The flow ended for them' + (run.note ? ': ' + run.note : '.');
            var html = '<div class="d-flex align-items-start justify-content-between gap-2 mb-2">' +
                    '<div><h6 class="text-dark mb-1"><i class="bx bx-transfer-alt me-1 text-primary" aria-hidden="true"></i>Move ' + esc(who) + ' to another step</h6>' +
                    '<div class="small text-secondary">' + esc(run.flow) + ' · ' + esc(now) + '</div></div>' +
                    '<button type="button" class="btn btn-sm btn-light flex-shrink-0" data-lfm="back"><i class="bx bx-arrow-back me-1" aria-hidden="true"></i>Back</button></div>';
            if (d.lastReply) {
                html += '<div class="small text-dark mb-1">Their last reply (' + esc(d.lastReply.at) + '), the one the step works with:</div><div class="lfm-quote mb-3">' + esc(d.lastReply.text || '(no words)') + '</div>';
            }
            if (!run.canMove) {
                html += '<div class="alert alert-warning text-dark py-2 px-3 small mb-0" role="alert"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>' + esc(run.moveWhy || 'This lead cannot be moved now.') + '</div>';
                $box.html(html);
                return;
            }
            html += '<p class="small text-secondary mb-2">Pick the step to put them at. They go on from there right away' +
                (run.live ? ', and what was waiting to be sent or approved for them is cancelled.' : ': the flow takes them back in.') + '</p>' +
                '<div class="lfm-steps" role="radiogroup" aria-label="Steps of the flow">' + d.steps.map(stepHtml).join('') + '</div>' +
                '<div class="d-flex justify-content-end gap-2 mt-3">' +
                    '<button type="button" class="btn btn-light" data-lfm="back">Cancel</button>' +
                    '<button type="button" class="btn btn-primary" data-lfm="go" disabled><i class="bx bx-transfer-alt me-1" aria-hidden="true"></i>Move here</button></div>';
            $box.html(html);
        }).fail(function (xhr) {
            $box.html('<div class="d-flex justify-content-between align-items-start gap-2"><p class="text-danger mb-0">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the steps.') + '</p>' +
                '<button type="button" class="btn btn-sm btn-light" data-lfm="back">Back</button></div>');
        });

        $box.off('.lfm');
        $box.on('change.lfm', 'input[name="lfmStep"]', function () {
            picked = $(this).val();
            $box.find('.lfm-step').removeClass('is-picked').filter('[data-node="' + picked + '"]').addClass('is-picked');
            $box.find('[data-lfm="go"]').prop('disabled', !picked);
        });
        $box.on('click.lfm', '[data-lfm="back"]', function () {
            $box.off('.lfm');
            if (typeof opts.onBack === 'function') { opts.onBack(); }
        });
        $box.on('click.lfm', '[data-lfm="go"]', function () {
            if (!picked) { return; }
            var $btn = $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Moving…');
            $.post(URLS.action, { _token: TOKEN, runId: runId, action: 'move', nodeId: picked }).done(function (res) {
                $box.off('.lfm');
                toastr.success(res.message, '', { timeOut: 7000 });
                if (typeof opts.onDone === 'function') { opts.onDone(res.message); }
            }).fail(function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not move them.');
                $btn.prop('disabled', false).html('<i class="bx bx-transfer-alt me-1" aria-hidden="true"></i>Move here');
            });
        });
    }

    return { render: render };
})();
</script>
@endonce
