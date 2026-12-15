@extends('layouts.master')

@section('title') Flows: Review @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />

<style>
/* Colours for light and dark ([data-bs-theme="dark"] on <html>) */
:root {
    --aifr-reply-bg: #f5f6fb; --aifr-choice-bg: #f4f0fd; --aifr-muted: #5b626b; --aifr-tile: #fff; --aifr-border: #e9ebf3;
    --aifr-msg: #3f55c9; --aifr-msg-bg: #eef1fc; --aifr-need: #a15c00; --aifr-need-bg: #fdf3e1; --aifr-note: #1f6f9a; --aifr-note-bg: #e5f3fa;
    --aifr-ok: #1a7a4c; --aifr-ok-bg: #e3f4ec; --aifr-ease: cubic-bezier(.2, .7, .3, 1);
    --aifr-shadow: 0 1px 2px rgba(30, 40, 80, .05), 0 2px 8px rgba(30, 40, 80, .05);
    --aifr-shadow-hover: 0 6px 14px rgba(30, 40, 80, .08), 0 12px 24px rgba(30, 40, 80, .08);
}
[data-bs-theme="dark"] {
    --aifr-reply-bg: #262c3c; --aifr-choice-bg: rgba(124, 92, 219, .16); --aifr-muted: #b4bbd0; --aifr-tile: #2a3042; --aifr-border: #3a4260;
    --aifr-msg: #a9b6f6; --aifr-msg-bg: rgba(125, 143, 240, .16); --aifr-need: #f3c77a; --aifr-need-bg: rgba(241, 180, 76, .14); --aifr-note: #8fd3f5; --aifr-note-bg: rgba(80, 165, 241, .14);
    --aifr-ok: #6ee0ad; --aifr-ok-bg: rgba(52, 195, 143, .16);
    --aifr-shadow: 0 1px 2px rgba(0, 0, 0, .3), 0 2px 8px rgba(0, 0, 0, .2);
    --aifr-shadow-hover: 0 8px 18px rgba(0, 0, 0, .35), 0 12px 24px rgba(0, 0, 0, .25);
}
.aif-their-reply {
    white-space: pre-wrap;
    word-break: break-word;
    background: var(--aifr-reply-bg);
    border-left: 3px solid #50a5f1;
    border-radius: 6px;
    padding: 10px 12px;
    font-size: 13.5px;
}
.aif-choice {
    background: var(--aifr-choice-bg);
    border-left: 3px solid #7c5cdb;
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 13px;
}
.aif-approval .form-control { font-size: 14px; }
.aif-notice.is-new { border-left: 3px solid #f46a6a; }

/* Status strip: one tile per tab, a click opens that tab */
.aifr-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin: 4px 0 14px; }
.aifr-sum {
    display: flex; align-items: center; gap: 12px; min-width: 0; text-align: left; width: 100%;
    padding: 10px 14px; border-radius: 12px; border: 1px solid var(--aifr-border); background: var(--aifr-tile); box-shadow: var(--aifr-shadow);
    transition: translate .2s var(--aifr-ease), box-shadow .2s ease, border-color .2s ease;
}
.aifr-sum:hover { translate: 0 -2px; box-shadow: var(--aifr-shadow-hover); }
.aifr-sum:focus-visible { outline: 0; border-color: #556ee6; box-shadow: 0 0 0 .2rem rgba(85, 110, 230, .25); }
.aifr-sum.is-active { border-color: rgba(85, 110, 230, .55); }
.aifr-sum-icon { flex: none; width: 40px; height: 40px; border-radius: 11px; display: grid; place-items: center; font-size: 20px;
    background: var(--aifr-tone-bg); color: var(--aifr-tone); transition: background-color .3s ease, color .3s ease; }
.aifr-sum b { display: block; font-size: 20px; line-height: 1.2; font-weight: 600; font-variant-numeric: tabular-nums; }
.aifr-sum small { display: block; font-size: 12.5px; color: var(--aifr-muted); }
.aifr-sum[data-sum="approvals"] { --aifr-tone: var(--aifr-msg); --aifr-tone-bg: var(--aifr-msg-bg); }
.aifr-sum[data-sum="needs"] { --aifr-tone: var(--aifr-need); --aifr-tone-bg: var(--aifr-need-bg); }
.aifr-sum[data-sum="notices"] { --aifr-tone: var(--aifr-note); --aifr-tone-bg: var(--aifr-note-bg); }
.aifr-sum.is-clear { --aifr-tone: var(--aifr-ok); --aifr-tone-bg: var(--aifr-ok-bg); }

/* Cards: an accent by kind; what is new comes in, what is handled slides out */
.card.aif-approval { position: relative; overflow: hidden; border-left: 4px solid var(--aifr-accent, #556ee6); }
.card.aif-approval.is-answer { --aifr-accent: #50a5f1; }
.aif-approval .text-secondary, .aifr-needs .text-secondary, .aifr-notices .text-secondary { color: var(--aifr-muted) !important; }
.aifr-needs-card, .aifr-notices-card { border-left: 4px solid var(--aifr-accent); }
.aifr-needs-card { --aifr-accent: #f1b44c; }
.aifr-notices-card { --aifr-accent: #50a5f1; }
.aifr-enter { animation: aifr-in .34s var(--aifr-ease) backwards; animation-delay: var(--aifr-delay, 0ms); }
.aifr-out { animation: aifr-out .22s ease-in forwards; pointer-events: none; }
.aifr-bump { animation: aifr-bump .4s var(--aifr-ease); }
@keyframes aifr-in { from { opacity: 0; translate: 0 8px; } to { opacity: 1; translate: 0 0; } }
@keyframes aifr-out { to { opacity: 0; translate: 14px 0; } }
@keyframes aifr-bump { 0% { transform: scale(1); } 40% { transform: scale(1.25); } 100% { transform: scale(1); } }
@media (max-width: 767.98px) {
    .aifr-summary { gap: 8px; }
    .aifr-sum { flex-direction: column; align-items: flex-start; gap: 6px; padding: 9px 10px; }
    .aifr-sum-icon { width: 32px; height: 32px; font-size: 17px; border-radius: 9px; }
    .aifr-sum b { font-size: 18px; }
    .aifr-sum small { font-size: 11.5px; line-height: 1.25; }
}
@media (prefers-reduced-motion: reduce) {
    .aifr-sum, .aifr-sum-icon { transition: none; }
    .aifr-sum:hover { translate: none; }
    .aifr-enter, .aifr-out, .aifr-bump { animation: none; }
}
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') Flows: Review @endslot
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
        <div class="aifr-summary" id="reviewSummary">
            <button type="button" class="aifr-sum is-active" data-sum="approvals" data-tab="#tabApprovals"><span class="aifr-sum-icon" aria-hidden="true"><i class="bx bx-message-square-check"></i></span>
                <span><b class="text-dark" id="sumApprovals">0</b><small>replies to approve</small></span></button>
            <button type="button" class="aifr-sum" data-sum="needs" data-tab="#tabNeeds"><span class="aifr-sum-icon" aria-hidden="true"><i class="bx bx-user-voice"></i></span>
                <span><b class="text-dark" id="sumNeeds">0</b><small>leads that need you</small></span></button>
            <button type="button" class="aifr-sum" data-sum="notices" data-tab="#tabNotices"><span class="aifr-sum-icon" aria-hidden="true"><i class="bx bx-bell"></i></span>
                <span><b class="text-dark" id="sumNotices">0</b><small>new for you</small></span></button>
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

    function calm() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    // Entrances: the first load staggers in; later only what is new comes in. A refresh replays nothing.
    var seen = {};
    function entering(list, key, i) {
        if (calm() || (seen[list] && seen[list][key])) {
            return { cls: '', style: '' };
        }
        return { cls: ' aifr-enter', style: ' style="--aifr-delay: ' + (seen[list] ? 0 : Math.min(i, 6) * 50) + 'ms"' };
    }
    function remember(list, keys) {
        seen[list] = {};
        keys.forEach(function(k) { seen[list][k] = true; });
    }

    // Tab badges pop when their number changes; the status strip counts from what was shown.
    var shown = {};
    function setBadge(id, n) {
        var $b = $(id);
        var was = $b.data('n');
        $b.text(n).toggleClass('d-none', !n).data('n', n);
        if (was !== undefined && was !== n && n && !calm()) {
            $b.removeClass('aifr-bump');
            void $b[0].offsetWidth;
            $b.addClass('aifr-bump');
        }
    }
    function countTo(id, to) {
        var el = document.getElementById(id);
        var from = shown[id] === undefined ? 0 : shown[id];
        shown[id] = to;
        $(el).closest('.aifr-sum').toggleClass('is-clear', !to);
        if (calm() || from === to || !window.requestAnimationFrame) {
            el.textContent = Number(to).toLocaleString();
            return;
        }
        var start = null;
        var frame = function(ts) {
            if (start === null) { start = ts; }
            var t = Math.min(1, (ts - start) / 650);
            el.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - t, 3))).toLocaleString();
            if (t < 1) { window.requestAnimationFrame(frame); }
        };
        window.requestAnimationFrame(frame);
    }

    // A handled card slides out; the ones below glide up into its place.
    function leave($el, done) {
        var el = $el[0];
        if (!el || calm()) {
            $el.remove();
            if (done) { done(); }
            return;
        }
        el.classList.add('aifr-out');
        setTimeout(function() {
            var parent = el.parentNode;
            var sibs = parent ? Array.prototype.filter.call(parent.children, function(x) { return x !== el; }) : [];
            var tops = sibs.map(function(x) { return x.getBoundingClientRect().top; });
            $(el).remove();
            sibs.forEach(function(x, i) {
                var dy = tops[i] - x.getBoundingClientRect().top;
                if (Math.abs(dy) > .5) { x.style.transition = 'none'; x.style.transform = 'translateY(' + dy + 'px)'; }
            });
            if (parent) { void parent.offsetWidth; }
            sibs.forEach(function(x) {
                if (x.style.transform) {
                    x.style.transition = 'transform .28s cubic-bezier(.2, .7, .3, 1)';
                    x.style.transform = '';
                    setTimeout(function() { x.style.transition = ''; }, 320);
                }
            });
            if (done) { done(); }
        }, 220);
    }

    $('#reviewSummary').on('click', '.aifr-sum', function() {
        var link = document.querySelector('.nav-tabs a[href="' + $(this).data('tab') + '"]');
        if (link) { bootstrap.Tab.getOrCreateInstance(link).show(); }
    });
    $(document).on('shown.bs.tab', '.nav-tabs a[data-bs-toggle="tab"]', function() {
        var target = $(this).attr('href');
        $('#reviewSummary .aifr-sum').each(function() { $(this).toggleClass('is-active', $(this).data('tab') === target); });
    });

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
        setBadge('#countApprovals', d.counts.approvals);
        setBadge('#countNeeds', d.counts.needsYou);
        setBadge('#countNotices', d.counts.notices);
        countTo('sumApprovals', d.counts.approvals);
        countTo('sumNeeds', d.counts.needsYou);
        countTo('sumNotices', d.counts.notices);

        // ---------- approvals ----------
        if (!d.approvals.length) {
            $('#approvals').html(empty('bx bx-check-circle', 'Nothing waits for your OK.', 'AI emails set to "Let me approve it first" show up here.'));
            remember('approvals', []);
        } else {
            $('#approvals').html(d.approvals.map(function(a, i) {
                var e = entering('approvals', a.id, i);
                var html = '<div class="card aif-approval' + (a.reply ? ' is-answer' : '') + e.cls + '"' + e.style + ' data-id="' + a.id + '"><div class="card-body">';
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
            remember('approvals', d.approvals.map(function(a) { return a.id; }));
        }

        // ---------- needs you ----------
        if (!d.needsYou.length) {
            $('#needs').html(empty('bx bx-happy', 'Nothing needs you.', 'When the flow cannot go on by itself (for example the AI failed), the lead shows up here.'));
            remember('needs', []);
        } else {
            $('#needs').html('<div class="card aifr-needs-card aifr-needs"><div class="card-body"><div class="table-responsive"><table class="table align-middle mb-0"><thead class="table-light"><tr>' +
                '<th class="text-dark">Lead</th><th class="text-dark">Where</th><th class="text-dark">What happened</th><th class="text-dark text-end">What to do</th></tr></thead><tbody>' +
                d.needsYou.map(function(n, i) {
                    var e = entering('needs', n.runId, i);
                    var buttons = '';
                    $.each(n.branches || {}, function(key, label) {
                        buttons += '<button type="button" class="btn btn-sm btn-outline-primary run-act mb-1" data-run="' + n.runId + '" data-act="branch" data-branch="' + esc(key) + '">' + esc(label) + '</button> ';
                    });
                    buttons += '<button type="button" class="btn btn-sm btn-primary run-act mb-1" data-run="' + n.runId + '" data-act="retry"><i class="bx bx-refresh me-1"></i>Try again</button> ' +
                        '<button type="button" class="btn btn-sm btn-outline-danger run-act mb-1" data-run="' + n.runId + '" data-act="stop">Stop</button> ' +
                        '<button type="button" class="btn btn-sm btn-light open-timeline mb-1" data-run="' + n.runId + '">Timeline</button>';
                    return '<tr class="' + e.cls.trim() + '"' + e.style + '><td><span class="fw-semibold text-dark">' + esc(n.lead) + '</span><br><small class="text-secondary">' + esc(n.email) + '</small></td>' +
                        '<td><span class="small text-dark">' + esc(n.flow) + '</span><br><small class="text-secondary">' + esc(n.step) + '</small></td>' +
                        '<td class="small text-dark">' + esc(n.note) + '</td>' +
                        '<td class="text-end">' + buttons + '</td></tr>';
                }).join('') + '</tbody></table></div></div></div>');
            remember('needs', d.needsYou.map(function(n) { return n.runId; }));
        }

        // ---------- notices ----------
        if (!d.notices.length) {
            $('#notices').html(empty('bx bx-bell', 'No notices yet.', '"Notify me" steps and replies that stopped a flow show up here.'));
            remember('notices', []);
        } else {
            $('#notices').html('<div class="card aifr-notices-card aifr-notices"><div class="card-body"><ul class="list-group list-group-flush">' +
                d.notices.map(function(n, i) {
                    var e = entering('notices', n.id, i);
                    return '<li class="list-group-item aif-notice' + (n.seen ? '' : ' is-new') + e.cls + ' d-flex justify-content-between align-items-start gap-2"' + e.style + '>' +
                        '<div><div class="text-dark' + (n.seen ? '' : ' fw-semibold') + '">' + esc(n.text) + '</div>' +
                        '<small class="text-secondary">' + esc(n.flow) + ' · ' + esc(n.when) + '</small></div>' +
                        '<div class="text-nowrap">' + (n.runId ? '<button type="button" class="btn btn-sm btn-light open-timeline" data-run="' + n.runId + '" data-notice="' + n.id + '">Timeline</button> ' : '') +
                        (n.seen ? '' : '<button type="button" class="btn btn-sm btn-light notice-seen" data-id="' + n.id + '" title="Mark as seen" aria-label="Mark as seen"><i class="bx bx-check"></i></button>') +
                        '</div></li>';
                }).join('') + '</ul></div></div>');
            remember('notices', d.notices.map(function(n) { return n.id; }));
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
                leave($card, load);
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
