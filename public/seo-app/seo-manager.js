/*
 * SEO Manager (DS AXIS) - what its pages share: formats, AJAX with the CSRF token, a
 * Bootstrap modal instead of the browser's confirm/prompt, and the problem cards: with their
 * Approve / Write with AI / Mark done / Dismiss buttons in the action plan, only listed on a
 * site's page.
 * Needs jQuery, Bootstrap 5 and toastr (all on layouts.master).
 */
(function (w, $) {
    'use strict';

    if (w.toastr) {
        w.toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000, escapeHtml: true };
    }

    // a failed request is already shown in a toast; callers that do not catch it leave no console error
    w.addEventListener('unhandledrejection', function (e) {
        if (e.reason && e.reason.success === false) { e.preventDefault(); }
    });

    var esc = function (v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };
    var num = function (v, digits) {
        if (v === null || v === undefined || v === '' || isNaN(v)) { return '—'; }
        return Number(v).toLocaleString('en-PH', { maximumFractionDigits: digits === undefined ? 0 : digits });
    };
    var pct = function (v, digits) {
        if (v === null || v === undefined || isNaN(v)) { return '—'; }
        return (Number(v) * 100).toFixed(digits === undefined ? 1 : digits).replace(/\.0$/, '') + '%';
    };
    var csrf = function () { return $('meta[name="csrf-token"]').attr('content'); };
    var path = function (url) {
        if (!url) { return ''; }
        try { var u = new URL(url); return (u.pathname || '/') + (u.search || ''); } catch (e) { return url; }
    };

    function ajax(method, url, data, opts) {
        opts = opts || {};
        var settings = { url: url, type: method, dataType: 'json', headers: { 'X-CSRF-TOKEN': csrf() } };
        if (data instanceof FormData) {
            settings.data = data; settings.processData = false; settings.contentType = false;
        } else {
            settings.data = data || {};
        }
        return new Promise(function (resolve, reject) {
            $.ajax(settings).done(function (res) {
                if (res && res.success === false) {
                    if (!opts.quiet) { w.toastr && w.toastr.error(res.message || 'Something went wrong.'); }
                    reject(res);
                    return;
                }
                resolve(res);
            }).fail(function (xhr) {
                var res = xhr.responseJSON || {};
                var msg = res.message || (xhr.status === 419 ? 'The page was open too long. Reload it and try again.'
                    : [0, 408, 502, 503, 504, 520, 522, 524].indexOf(xhr.status) > -1 ? 'The server took too long, or could not be reached (' + (xhr.status || 'no answer') + '). Reload the page to see if it went through.'
                    : 'Something went wrong (' + xhr.status + ').');
                if (!opts.quiet) { w.toastr && w.toastr.error(msg); }
                reject({ success: false, message: msg, data: res.data || null, status: xhr.status });
            });
        });
    }

    /* A Bootstrap modal in place of window.confirm: Promise -> true / false. */
    function confirmBox(o) {
        o = o || {};
        return new Promise(function (resolve) {
            var id = 'seoConfirm' + Date.now();
            var $m = $('<div class="modal fade" tabindex="-1" role="dialog" aria-modal="true">' +
                '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">' +
                '<div class="modal-header"><h5 class="modal-title text-dark" id="' + id + '">' + (o.danger ? '<i class="bx bx-error-circle text-danger me-2"></i>' : '') + esc(o.title || 'Are you sure?') + '</h5>' +
                '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>' +
                '<div class="modal-body"><p class="text-dark mb-0">' + (o.html || esc(o.text || '')) + '</p></div>' +
                '<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">' + esc(o.cancelText || 'Cancel') + '</button>' +
                '<button type="button" class="btn ' + (o.danger ? 'btn-danger' : 'btn-primary') + ' seo-ok">' + esc(o.okText || 'OK') + '</button></div>' +
                '</div></div></div>');
            $m.attr('aria-labelledby', id);
            var answered = false;
            $m.on('click', '.seo-ok', function () { answered = true; modal.hide(); });
            $m.on('hidden.bs.modal', function () { $m.remove(); resolve(answered); });
            $('body').append($m);
            var modal = new bootstrap.Modal($m[0]);
            modal.show();
        });
    }

    /* POST something that asks Ubersuggest. Not connected yet: a window offers to connect it now. */
    function askUb(url, data) {
        return ajax('POST', url, data, { quiet: true }).catch(function (e) {
            var to = e && e.data && e.data.connect;
            if (to) {
                confirmBox({
                    title: 'Connect Ubersuggest first', okText: 'Connect Ubersuggest',
                    html: esc(e.message) + '<br><br>You sign in once, on Ubersuggest\'s own page. After that the research runs by itself.'
                }).then(function (yes) { if (yes) { w.location.href = to; } });
            } else {
                w.toastr && w.toastr.error((e && e.message) || 'Something went wrong.');
            }
            throw e;
        });
    }

    function copy(text) {
        var done = function () { w.toastr && w.toastr.success('Copied.'); };
        if (navigator.clipboard && w.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () { fallback(); });
        } else { fallback(); }
        function fallback() {
            var ta = document.createElement('textarea');
            ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); done(); } catch (e) { w.toastr && w.toastr.error('Could not copy; select the text and copy it.'); }
            document.body.removeChild(ta);
        }
    }

    var SEV = {
        critical: ['bg-danger', 'Critical', 'bx-error'],
        high: ['bg-warning text-dark', 'High', 'bx-error-circle'],
        medium: ['bg-info text-white', 'Medium', 'bx-info-circle'],
        low: ['bg-light text-dark', 'Low', 'bx-minus-circle']
    };
    var CAT = { technical: 'Technical', content: 'Content', links: 'Links', schema: 'Structured data', social: 'Social sharing', search: 'Google search', visitors: 'Visitors', keywords: 'Keywords', growth: 'Growth ideas' };
    var STATUS = {
        open: ['bg-light text-dark', 'Open'], manual: ['bg-primary', 'To do by hand'], applied: ['bg-success', 'Changed on the page'],
        done: ['bg-success', 'Done by hand'], gone: ['bg-success', 'Gone'], dismissed: ['bg-secondary', 'Dismissed']
    };

    function sevBadge(sev) {
        var s = SEV[sev] || SEV.low;
        return '<span class="badge ' + s[0] + '"><i class="bx ' + s[2] + ' me-1" aria-hidden="true"></i>' + s[1] + '</span>';
    }
    function statusBadge(st) {
        var s = STATUS[st] || [ 'bg-light text-dark', st ];
        return '<span class="badge ' + s[0] + '">' + esc(s[1]) + '</span>';
    }

    function evidence(ev) {
        if (!ev) { return ''; }
        var parts = [];
        if (ev.links && ev.links.length) {
            parts.push('<div class="small text-secondary mt-1">Broken: ' + ev.links.slice(0, 6).map(function (l) {
                return '<code>' + esc(path(l.url)) + '</code> (' + (l.status || 'no answer') + ')';
            }).join(', ') + (ev.links.length > 6 ? '…' : '') + '</div>');
        }
        // pictures and files that do not load: each with where it is on the page and what it answers
        if (ev.files && ev.files.length) {
            parts.push('<ul class="small text-secondary mt-1 mb-0 ps-3 seo-files">' + ev.files.slice(0, 8).map(function (f) {
                var name = f.url;
                try { var u = new URL(f.url); name = (u.host + u.pathname).replace(/^www\./, '') + (u.search || ''); } catch (e) { /* as it is */ }
                return '<li><a class="text-primary text-break" href="' + esc(f.url) + '" target="_blank" rel="noopener">' + esc(name.length > 90 ? name.slice(0, 89) + '…' : name) + '</a>' +
                    ' <span class="text-secondary">— ' + esc(f.where || f.kind || 'file') + ', ' + esc(f.why || (f.status ? 'answers ' + f.status : 'no answer')) + '</span></li>';
            }).join('') + (ev.files.length > 8 ? '<li>and ' + (ev.files.length - 8) + ' more (in the CSV export)</li>' : '') + '</ul>');
        }
        if (ev.pages && ev.pages.length) {
            parts.push('<div class="small text-secondary mt-1">Same title: ' + ev.pages.slice(0, 5).map(function (u) { return '<code>' + esc(path(u)) + '</code>'; }).join(', ') + '</div>');
        }
        if (ev.domains && ev.domains.length) {
            parts.push('<div class="small text-secondary mt-1">' + ev.domains.slice(0, 12).map(function (d) { return '<span class="badge bg-light text-dark me-1">' + esc(d) + '</span>'; }).join('') + '</div>');
        }
        // one problem for many pages: the pages, each with what is wrong there
        if (ev.affected && ev.affected.length) {
            var more = (ev.total || ev.affected.length) - Math.min(8, ev.affected.length);
            parts.push('<ul class="small text-secondary mt-1 mb-0 ps-3 seo-affected">' + ev.affected.slice(0, 8).map(function (a) {
                return '<li><a class="text-primary" href="' + esc(a.url) + '" target="_blank" rel="noopener">' + esc(path(a.url)) + '</a>' + (a.note ? ' — ' + esc(a.note) : '') + '</li>';
            }).join('') + (more > 0 ? '<li>and ' + more + ' more (in the CSV export)</li>' : '') + '</ul>');
        }
        if (ev.schema && ev.schema.length) {
            parts.push('<ul class="small text-secondary mt-1 mb-0 ps-3">' + ev.schema.slice(0, 6).map(function (e) {
                return '<li><strong class="text-dark">' + esc(e.type) + '</strong> is missing ' + esc((e.missing || []).join(', ')) + '</li>';
            }).join('') + '</ul>');
        }
        if (ev.problems && ev.problems.length) {
            parts.push('<div class="small text-secondary mt-1">' + ev.problems.slice(0, 3).map(esc).join('<br>') + '</div>');
        }
        if (ev.fixes && ev.fixes.length) {
            parts.push('<div class="small text-secondary mt-1">Biggest savings: ' + ev.fixes.slice(0, 4).map(esc).join('; ') + '</div>');
        }
        return parts.join('');
    }

    /*
     * One problem as a card. o.only: the thing to do is about this one problem, so "Mark done" and
     * "Skip" are the thing's own buttons. o.place(i): a site's page, which lists them without the
     * buttons that fix them: html saying where the problem is in the action plan.
     */
    function issueCard(i, o) {
        o = o || {};
        var open = i.status === 'open' || i.status === 'manual';
        var field = i.fixField === 'title' ? 'page title' : (i.fixField === 'description' ? 'meta description' : null);
        var max = i.fixField === 'title' ? 60 : 155;
        var h = '<div class="seo-issue card mb-2" data-id="' + i.id + '" data-sev="' + esc(i.severity) + '">' +
            '<div class="card-body py-3">' +
            '<div class="d-flex flex-wrap align-items-start gap-2">' +
            '<div class="flex-grow-1 min-w-0">' +
            '<div class="d-flex flex-wrap align-items-center gap-2 mb-1">' + sevBadge(i.severity) +
            '<span class="badge bg-light text-dark">' + esc(CAT[i.category] || i.category) + '</span>' +
            (i.fixType === 'auto' && open ? '<span class="badge bg-success-subtle text-success seo-can-fix"><i class="bx bx-check-shield me-1"></i>DS AXIS can change it</span>' : '') +
            (!open ? statusBadge(i.status) : '') +
            '</div>' +
            '<h6 class="mb-1 text-dark seo-issue-title">' + esc(i.title) + '</h6>' +
            (i.url ? '<a class="small text-primary text-break" href="' + esc(i.url) + '" target="_blank" rel="noopener">' + esc(path(i.url)) + ' <i class="bx bx-link-external"></i></a>' : '') +
            '<p class="text-dark small mb-0 mt-1 seo-issue-detail">' + esc(i.detail || '') + '</p>' + evidence(i.evidence) +
            '</div>' +
            '<div class="text-end small text-secondary">Found ' + esc(i.foundAt || '') + (i.appliedAt ? '<br>Changed ' + esc(i.appliedAt) : '') + (i.doneAt && i.status !== 'applied' ? '<br>Closed ' + esc(i.doneAt) : '') + '</div>' +
            '</div>';

        if (field && (open || i.status === 'applied')) {
            h += '<div class="seo-fix mt-2">' +
                '<div class="small text-secondary mb-1">Now (' + field + '):</div>' +
                '<div class="seo-now text-dark small">' + (i.currentValue ? esc(i.currentValue) : '<em class="text-secondary">empty</em>') + '</div>';
            if (open && !o.place) {
                h += '<label class="small text-secondary mt-2 mb-1" for="seoVal' + i.id + '">New ' + field +
                    (i.proposedBy && i.proposedValue ? ' <span class="badge bg-light text-dark">' + (i.proposedBy === 'ai' ? 'written by AI' : (i.proposedBy === 'you' ? 'yours' : 'cut to length')) + '</span>' : '') + '</label>' +
                    '<textarea class="form-control form-control-sm seo-val" id="seoVal' + i.id + '" rows="2" maxlength="' + (i.fixField === 'title' ? 120 : 320) + '" placeholder="Write it, or press Write with AI">' + esc(i.proposedValue || '') + '</textarea>' +
                    '<div class="small text-secondary mt-1"><span class="seo-count">' + (i.proposedValue || '').length + '</span> characters (aim for ' + (i.fixField === 'title' ? '50-60' : '140-155') + ', at most about ' + max + ')</div>';
            } else if (i.proposedValue) {
                h += '<div class="small text-secondary mt-2 mb-1">' + (open ? 'New ' + field + ', not on the page yet:' : 'Changed to:') + '</div><div class="text-dark small">' + esc(i.proposedValue) + '</div>';
            }
            h += '</div>';
        }
        if (i.instructions && open) {
            h += '<div class="seo-how mt-2"><div class="d-flex align-items-center justify-content-between"><span class="small text-secondary">How to fix it:</span>' +
                '<button type="button" class="btn btn-link btn-sm p-0 seo-copy" data-copy="how"><i class="bx bx-copy me-1"></i>Copy</button></div>' +
                '<div class="text-dark small seo-how-text">' + esc(i.instructions) + '</div></div>';
        }

        var auto = i.fixType === 'auto';
        var acts = o.place ? o.place(i) : '';
        if (open && !o.place) {
            acts = (auto ? '<button type="button" class="btn btn-success btn-sm seo-approve"><i class="bx bx-check me-1"></i>Approve &amp; change the page</button>' : '') +
                (field && !auto ? '<button type="button" class="btn btn-light btn-sm seo-copy" data-copy="val"><i class="bx bx-copy me-1"></i>Copy the new ' + field + '</button>' : '') +
                (o.only ? '' : '<button type="button" class="btn btn-sm seo-done ' + (auto ? 'btn-light' : 'btn-success') + '"><i class="bx bx-check-double me-1"></i>Mark done</button>') +
                '<button type="button" class="btn btn-light btn-sm seo-suggest"><i class="bx bx-bot me-1"></i>Write with AI</button>' +
                (o.only ? '' : '<button type="button" class="btn btn-light btn-sm seo-dismiss"><i class="bx bx-hide me-1"></i>Dismiss</button>');
        } else if (i.status === 'applied') {
            if (i.logId) { acts += '<button type="button" class="btn btn-light btn-sm seo-undo" data-log="' + i.logId + '"><i class="bx bx-undo me-1"></i>Undo</button>'; }
        } else if (!open && !o.only) {
            acts += '<button type="button" class="btn btn-light btn-sm seo-reopen"><i class="bx bx-revision me-1"></i>Open again</button>';
        }
        return h + (acts ? '<div class="d-flex flex-wrap align-items-center gap-2 mt-3 seo-actions">' + acts + '</div>' : '') + '</div></div>';
    }

    /*
     * Wire the buttons of the cards inside $box. routes: {approve, done, dismiss, reopen, suggest, undo}. after(issue|null) runs after
     * each change; card(issue) draws a card again when the AI wrote something for it.
     */
    function bindIssues($box, routes, after, card) {
        var find = function (btn) { var $c = $(btn).closest('.seo-issue'); return { $c: $c, id: $c.data('id') }; };
        var busy = function ($b, on, html) {
            if (on) { $b.data('html', $b.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + (html || 'Working…')); }
            else { $b.prop('disabled', false).html($b.data('html')); }
        };
        $box.on('input', '.seo-val', function () { $(this).closest('.seo-fix').find('.seo-count').text(this.value.length); });
        $box.on('click', '.seo-approve', function () {
            var t = find(this), $b = $(this);
            var $val = t.$c.find('.seo-val');
            var value = $val.length ? $val.val().trim() : null;
            var go = function () {
                busy($b, true, 'Changing…');
                ajax('POST', routes.approve, value !== null ? { id: t.id, value: value } : { id: t.id }).then(function (res) {
                    w.toastr.success(res.message);
                    after && after(res.data && res.data.issue);
                }, function () { busy($b, false); });
            };
            if ($val.length && !value) { w.toastr.warning('Write the new text first, or press Write with AI.'); $val.trigger('focus'); return; }
            confirmBox({
                title: 'Change the page?',
                html: 'DS AXIS will change this on the live site now:<br><span class="d-block mt-2 p-2 bg-light rounded text-dark">' + esc(value || '') + '</span><span class="small text-secondary d-block mt-2">The old text is kept; you can undo it.</span>',
                okText: 'Change it'
            }).then(function (yes) { if (yes) { go(); } });
        });
        $box.on('click', '.seo-suggest', function () {
            var t = find(this), $b = $(this);
            busy($b, true, 'Writing…');
            ajax('POST', routes.suggest, { id: t.id }).then(function (res) {
                w.toastr.success(res.message);
                t.$c.replaceWith((card || issueCard)(res.data));
            }, function () { busy($b, false); });
        });
        $box.on('click', '.seo-done', function () {
            var t = find(this), $b = $(this);
            busy($b, true);
            ajax('POST', routes.done, { id: t.id }).then(function (res) { w.toastr.success(res.message); after && after(res.data); }, function () { busy($b, false); });
        });
        $box.on('click', '.seo-dismiss', function () {
            var t = find(this);
            confirmBox({ title: 'Dismiss this problem?', text: 'Checks will not bring it back. You can open it again here, or under Dismissed on the page of its website.', okText: 'Dismiss' }).then(function (yes) {
                if (!yes) { return; }
                ajax('POST', routes.dismiss, { id: t.id }).then(function (res) { w.toastr.success(res.message); after && after(res.data); });
            });
        });
        $box.on('click', '.seo-reopen', function () {
            var t = find(this);
            ajax('POST', routes.reopen, { id: t.id }).then(function (res) { w.toastr.success(res.message); after && after(res.data); });
        });
        $box.on('click', '.seo-undo', function () {
            var log = $(this).data('log');
            confirmBox({ title: 'Undo this change?', text: 'The page gets its old text back.', okText: 'Undo', danger: true }).then(function (yes) {
                if (!yes) { return; }
                ajax('POST', routes.undo, { id: log }).then(function (res) { w.toastr.success(res.message); after && after(null); });
            });
        });
        $box.on('click', '.seo-copy', function () {
            var $c = $(this).closest('.seo-issue'), $val = $c.find('.seo-val');
            if ($(this).data('copy') !== 'val') { copy($c.find('.seo-how-text').text()); return; }
            if (!$val.val().trim()) { w.toastr.warning('Write the new text first, or press Write with AI.'); $val.trigger('focus'); return; }
            copy($val.val().trim());
        });
    }

    /* Score 0-100 as a small ring (colour + the number in words beside it, never colour alone). */
    function scoreRing(score) {
        if (score === null || score === undefined) { return '<span class="seo-ring seo-ring-none" title="Not checked yet">—</span>'; }
        var s = Math.max(0, Math.min(100, Number(score)));
        var cls = s >= 80 ? 'good' : (s >= 50 ? 'warn' : 'bad');
        return '<span class="seo-ring seo-ring-' + cls + '" style="--p:' + s + '" title="SEO score ' + s + ' out of 100"><span>' + s + '</span></span>';
    }

    function connBadge(status, label, err) {
        if (status === 'ok') { return '<span class="badge bg-success-subtle text-success"><i class="bx bx-check me-1"></i>' + label + '</span>'; }
        if (status === 'error') { return '<span class="badge bg-danger-subtle text-danger" title="' + esc(err || '') + '"><i class="bx bx-error me-1"></i>' + label + '</span>'; }
        return '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>' + label + '</span>';
    }

    /* A file download (a CSV export): the address with the non-empty params; the page stays. */
    function download(url, data, what) {
        var p = {};
        Object.keys(data || {}).forEach(function (k) {
            if (data[k] !== '' && data[k] !== null && data[k] !== undefined) { p[k] = data[k]; }
        });
        var qs = $.param(p);
        w.location.href = url + (qs ? (url.indexOf('?') < 0 ? '?' : '&') + qs : '');
        w.toastr.info('Making the ' + (what || 'CSV file') + ': it downloads in a moment.');
    }

    w.Seo = {
        esc: esc, num: num, pct: pct, path: path, download: download,
        get: function (url, data, opts) { return ajax('GET', url, data, opts); },
        post: function (url, data, opts) { return ajax('POST', url, data, opts); },
        askUb: askUb, confirm: confirmBox, copy: copy,
        sevBadge: sevBadge, statusBadge: statusBadge, issueCard: issueCard, bindIssues: bindIssues,
        scoreRing: scoreRing, connBadge: connBadge, CAT: CAT
    };
})(window, jQuery);
