{{-- Lead Finder > Flows > Sender health: draws partials/_sender-health from outreach.health.data. --}}
<script>
(function ($) {
    'use strict';

    var HL = {
        data: '{{ route('outreach.health.data') }}',
        check: '{{ route('outreach.health.check') }}',
        settings: '{{ route('outreach.health.settings') }}',
        resume: '{{ route('outreach.health.resume') }}',
        test: '{{ route('outreach.health.test') }}',
        token: '{{ csrf_token() }}'
    };
    var GRADE_ICON = { good: 'bx-check-circle', watch: 'bx-error', risk: 'bx-error-circle', bad: 'bx-x-circle', unknown: 'bx-help-circle' };
    var STATE_COLOR = function (state) {
        var s = (window.AxisCharts && AxisCharts.palette.status) || {};
        return { good: s.good, watch: s.warning, risk: s.serious, bad: s.critical }[state] || '#b5b5b5';
    };
    var RANK = { none: 0, slow: 1, half: 2, pause: 3 };
    var TONE_ICON = { good: 'bx-check text-success', watch: 'bx-error text-warning', bad: 'bx-x text-danger', none: 'bx-minus text-secondary' };
    var state = { payload: null, opened: false, loading: false, loadedAt: 0, open: {}, asTable: {}, poll: null };

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function errorText(xhr, fallback) {
        return (xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    function setTabInUrl(tab) {
        if (!window.history || !window.history.replaceState) { return; }
        var url = new URL(window.location.href);
        if (tab) { url.searchParams.set('tab', tab); } else { url.searchParams.delete('tab'); }
        window.history.replaceState(null, '', url.toString());
    }

    function post(url, body, $btn, busyText) {
        var old = $btn ? $btn.html() : null;
        if ($btn) { $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(busyText || 'Working...')); }
        return $.ajax({ url: url, type: 'POST', data: $.extend({ _token: HL.token }, body || {}) })
            .done(function (res) {
                if (res && res.success) {
                    toastr.success(res.message || 'Done.');
                    if (res.data && res.data.cards) { draw(res.data); }
                } else {
                    toastr.error((res && res.message) || 'Something went wrong.');
                }
            })
            .fail(function (xhr) { toastr.error(errorText(xhr, 'Something went wrong.')); })
            .always(function () { if ($btn) { $btn.prop('disabled', false).html(old); } });
    }

    function load(quiet) {
        if (state.loading) { return; }
        state.loading = true;
        $.getJSON(HL.data)
            .done(function (res) {
                if (res && res.success) { draw(res.data); }
                else if (!quiet) { empty('bx-error-circle', (res && res.message) || 'Could not read the sender health.', ''); }
            })
            .fail(function (xhr) {
                if (!quiet) { empty('bx-error-circle', errorText(xhr, 'Could not read the sender health.'), 'Try again in a minute.'); }
            })
            .always(function () { state.loading = false; state.loadedAt = Date.now(); });
    }

    function empty(icon, text, sub) {
        $('#hlCards').html('<div class="card"><div class="card-body"><div class="axc-empty"><i class="bx ' + icon + '"></i><p>' + esc(text) + '</p><small>' + esc(sub) + '</small></div></div></div>');
    }

    // ==================== DRAWING ====================

    function draw(p) {
        state.payload = p;
        $('#hlUpdated').text('Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));

        // settings
        $('#hlAutoSlow').prop('checked', !!p.options.autoSlow);
        $('#hlAutoTests').prop('checked', !!p.options.autoTests);
        $('#hlTestsPerWeek').val(String(p.options.testsPerWeek)).prop('disabled', !p.options.autoTests);
        $('#hlSpamhausKey').attr('placeholder', p.spamhausKeySet ? 'Set (hidden). Paste a new one to change it' : 'Not set');
        $('#hlClearKey').toggleClass('d-none', !p.spamhausKeySet);
        $('#hlSeeds').html(p.seeds.count
            ? 'Each mailbox sends its real first email to your ' + p.seeds.count + ' test inbox' + (p.seeds.count === 1 ? '' : 'es') + ' (' + esc(p.seeds.names.join(', ')) + ') and looks where it landed. Add or remove them on the Flows tab (Spam check).'
            : '<span class="text-danger"><i class="bx bx-error me-1"></i>No test inbox yet.</span> Add one or two on the Flows tab (Spam check > Add test inbox): a Gmail and a Yahoo address you own, with an app password.');

        $('#hlCards .hl-chart').each(function () { AxisCharts.clear(this); });

        if (!p.cards.length) {
            empty('bx-envelope', 'No mailbox is set up yet.', 'Add the main mailbox\'s sending email in Mailbox > Settings; its health shows here.');
            return;
        }

        $('#hlCards').html(p.cards.map(card).join(''));
        p.cards.forEach(function (c) { chart(c); });

        // while a test is being checked, look again every minute
        clearInterval(state.poll);
        if (p.cards.some(function (c) { return c.testing; })) {
            state.poll = setInterval(function () {
                if (!document.hidden && $('#paneHealth').hasClass('active')) { load(true); }
            }, 60000);
        }
    }

    function card(c) {
        var score = c.score === null || c.score === undefined
            ? '<div class="hl-score">&ndash;</div>'
            : '<div class="hl-score">' + esc(c.score) + '<small> / 100</small></div>';
        var grade = '<span class="hl-grade ' + esc(c.grade) + '"><i class="bx ' + (GRADE_ICON[c.grade] || GRADE_ICON.unknown) + '"></i>' + esc(c.gradeLabel) + '</span>';
        var head = '<div class="hl-head">'
            + '<div><div class="text-dark fw-semibold"><span class="hl-dot" style="background:' + esc(c.color) + '"></span>' + esc(c.name) + '</div>'
            + '<div class="small text-secondary">' + esc(c.address) + (c.checkedAt ? ' &middot; read ' + esc(c.checkedAt) : '') + '</div></div>'
            + '<div class="d-flex flex-wrap gap-2">'
            + '<button type="button" class="btn btn-light btn-sm" data-hl-test="' + esc(c.key) + '"' + (c.smtp ? '' : ' disabled') + '><i class="bx bx-send me-1"></i>Test now</button>'
            + '<button type="button" class="btn btn-light btn-sm" data-hl-check="' + esc(c.key) + '"><i class="bx bx-refresh me-1"></i>Check now</button>'
            + '</div></div>';

        var html = '<div class="hl-card" data-hl-card="' + esc(c.key) + '">' + head
            + '<div class="row g-4"><div class="col-xl-5">'
            + '<div class="hl-hero">' + score + '<div>' + grade + '</div></div>'
            + action(c) + changes(c) + test(c)
            + '</div><div class="col-xl-7">'
            + '<div class="axc-card-head"><div class="text-dark small fw-semibold">Score day by day (30 days at most)</div>'
            + '<button type="button" class="axc-table-toggle" data-hl-table="' + esc(c.key) + '">' + (state.asTable[c.key] ? 'Show as chart' : 'Show as table') + '</button></div>'
            + '<div class="hl-chart" id="hlChart-' + esc(c.key) + '"></div>'
            + '</div></div>'
            + '<div class="mt-3"><div class="text-dark small fw-semibold mb-1">What makes it up</div>'
            + '<div class="axc-meters">' + c.parts.map(function (part) { return partRow(c, part); }).join('') + '</div></div>'
            + '</div>';

        return html;
    }

    function action(c) {
        var cap = c.capToday + ' of its ' + c.fullCap + ' email' + (c.fullCap === 1 ? '' : 's') + ' a day';

        if (c.resumed) {
            return '<div class="hl-action none"><i class="bx bx-fast-forward text-primary"></i><div class="small text-dark">'
                + '<strong>At full pace until ' + esc(c.resumeUntil) + '</strong>, as you asked. Sender health would have it ' + esc(labelOf(c.heldAction)) + '.'
                + (c.actionWhy ? ' ' + esc(c.actionWhy) + '.' : '')
                + ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-hl-resume="' + esc(c.key) + '" data-stop="1">Back to Sender health\'s pace</button></div></div>';
        }

        if (c.action !== 'none') {
            var icon = c.action === 'pause' ? 'bx-pause-circle text-danger' : 'bx-tachometer text-warning';
            return '<div class="hl-action ' + esc(c.action) + '"><i class="bx ' + icon + '"></i><div class="small text-dark">'
                + '<strong>' + esc(c.actionLabel) + '</strong>' + (c.action === 'pause' ? '.' : ': today up to ' + esc(cap) + '.')
                + (c.actionWhy ? ' Why: ' + esc(c.actionWhy) + '.' : '')
                + ((RANK[c.wanted] || 0) < (RANK[c.action] || 0) ? ' It is better again: it speeds up one step a day.' : '')
                + '<div class="mt-1"><button type="button" class="btn btn-light btn-sm" data-hl-resume="' + esc(c.key) + '"><i class="bx bx-fast-forward me-1"></i>Send at full pace anyway for a day</button></div>'
                + '</div></div>';
        }

        if (c.wanted !== 'none' && state.payload && !state.payload.options.autoSlow) {
            return '<div class="hl-action slow"><i class="bx bx-info-circle text-warning"></i><div class="small text-dark">'
                + 'Sender health would have it: <strong>' + esc(c.wantedLabel) + '</strong>' + (c.actionWhy ? ' (' + esc(c.actionWhy) + ')' : '')
                + ', but "Slow down or pause by itself" is off.</div></div>';
        }

        return '<div class="hl-action none"><i class="bx bx-check-circle text-success"></i><div class="small text-dark">'
            + (c.read ? 'Sending at its normal pace: today up to ' + esc(cap) + '.' : 'Not read yet.') + '</div></div>';
    }

    function labelOf(action) {
        return { none: 'its normal pace', slow: 'slowed down to 3/4 of its daily limit', half: 'slowed down to half of its daily limit', pause: 'paused' }[action] || 'its normal pace';
    }

    function changes(c) {
        var lines = [];
        (c.caps || []).forEach(function (cap) {
            lines.push('<li><i class="bx bx-lock-alt text-danger"></i>Held at ' + esc(cap.at) + ' at most: ' + esc(cap.why) + '.</li>');
        });
        (c.changes || []).forEach(function (ch) {
            lines.push('<li><i class="bx ' + (ch.tone === 'up' ? 'bx-trending-up text-success' : 'bx-trending-down text-danger') + '"></i>' + esc(ch.text) + '</li>');
        });

        return lines.length ? '<ul class="hl-changes">' + lines.join('') + '</ul>' : '';
    }

    function test(c) {
        var t = c.lastTest;
        var words;

        if (c.testing) {
            words = '<i class="bx bx-loader-alt bx-spin me-1 text-secondary"></i>An inbox test is being checked: the result shows here in a few minutes.';
        } else if (t && t.status === 'done') {
            words = '<i class="bx bx-envelope me-1 text-secondary"></i>Last inbox test ' + esc(t.when || t.sentAt || '') + ': ' + esc(t.inbox) + ' of ' + esc(t.total) + ' in the inbox.';
        } else if (t && t.status === 'failed') {
            words = '<i class="bx bx-error me-1 text-danger"></i>The last inbox test failed' + (t.error ? ': ' + esc(t.error) : '.');
        } else {
            words = '<i class="bx bx-envelope me-1 text-secondary"></i>No inbox test yet.';
        }

        if (c.nextTest && !c.testing) {
            words += ' <span class="text-secondary">' + esc(c.nextTest) + '</span>';
        }

        return '<div class="hl-test text-dark">' + words + '</div>';
    }

    function partRow(c, part) {
        var id = c.key + ':' + part.key;
        var has = part.score !== null && part.score !== undefined;
        var icon = { good: 'bx-check-circle text-success', watch: 'bx-error text-warning', risk: 'bx-error-circle text-warning', bad: 'bx-x-circle text-danger', none: 'bx-minus-circle text-secondary' }[part.state] || 'bx-minus-circle text-secondary';
        var open = !!state.open[id];
        var row = '<button type="button" class="hl-part-row axc-meter" data-hl-part="' + esc(id) + '" aria-expanded="' + (open ? 'true' : 'false') + '">'
            + '<span class="axc-meter-name"><i class="bx ' + icon + '"></i>' + esc(part.name) + ' <span class="text-secondary">(' + esc(part.weight) + '%)</span></span>'
            + '<span class="axc-meter-track"><span class="axc-meter-fill" style="width:' + (has ? part.score : 0) + '%;background:' + STATE_COLOR(part.state) + '"></span></span>'
            + '<span class="axc-meter-figure">' + (has ? esc(part.score) + ' / 100' : 'Not yet') + ' <i class="bx ' + (open ? 'bx-chevron-up' : 'bx-chevron-down') + ' text-secondary"></i></span>'
            + '</button>';

        var body = '<div class="hl-part-body' + (open ? '' : ' d-none') + '">'
            + '<div class="small text-dark mb-1">' + esc(part.summary) + '</div>';
        if (part.items && part.items.length) {
            body += '<table class="table table-sm hl-items mb-1"><tbody>' + part.items.map(function (it) {
                return '<tr><td class="text-dark" style="width:34%">' + esc(it.label) + '</td>'
                    + '<td class="text-dark"><i class="bx ' + (TONE_ICON[it.tone] || TONE_ICON.none) + ' me-1"></i>' + esc(it.value)
                    + (it.detail ? '<div class="text-secondary small">' + esc(it.detail) + '</div>' : '') + '</td></tr>';
            }).join('') + '</tbody></table>';
        }
        if (part.fix) {
            body += '<div class="hl-fix"><i class="bx bx-wrench me-1 text-primary"></i>' + esc(part.fix) + '</div>';
        }
        body += '</div>';

        return '<div class="hl-part">' + row + body + '</div>';
    }

    function chart(c) {
        var el = document.getElementById('hlChart-' + c.key);
        if (!el) { return; }
        var history = c.history || [];
        var points = history.filter(function (h) { return h.score !== null && h.score !== undefined; });
        // start at the first reading (a week at least), not at 30 empty days
        var first = history.findIndex(function (h) { return h.score !== null && h.score !== undefined; });
        var days = first < 0 ? history : history.slice(Math.max(0, Math.min(first, history.length - 7)));

        if (!points.length) {
            el.innerHTML = '<div class="axc-empty"><i class="bx bx-line-chart"></i><p>No score yet</p><small>Each day\'s score shows here once there is enough to go on.</small></div>';
            return;
        }

        if (state.asTable[c.key]) {
            el.innerHTML = '<table class="table table-sm axc-table mb-0"><thead><tr><th>Day</th><th class="text-end">Score</th></tr></thead><tbody>'
                + points.slice().reverse().map(function (h) {
                    return '<tr><td>' + esc(h.title) + '</td><td class="text-end">' + esc(h.score) + '</td></tr>';
                }).join('') + '</tbody></table>';
            return;
        }

        AxisCharts.render(el, AxisCharts.base('line', {
            chart: { height: 220 },
            series: [{ name: 'Score', data: days.map(function (h) { return h.score; }) }],
            colors: [AxisCharts.palette.series[0]],
            xaxis: { categories: days.map(function (h) { return h.label; }), tickAmount: Math.min(6, days.length - 1) },
            yaxis: { min: 0, max: 100, tickAmount: 4, forceNiceScale: false },
            legend: { show: false },
            markers: { size: points.length < 8 ? 4 : 0 },
            tooltip: {
                x: { formatter: function (v, o) { var h = days[o.dataPointIndex]; return h ? h.title : v; } },
                y: { formatter: function (v) { return v === null || v === undefined ? 'Not read' : v + ' / 100'; } }
            }
        }));
    }

    // ==================== ACTIONS ====================

    $(function () {
        $('#healthRoot').on('click', '[data-hl-part]', function () {
            var id = String($(this).data('hl-part'));
            state.open[id] = !state.open[id];
            $(this).attr('aria-expanded', state.open[id] ? 'true' : 'false')
                .find('.axc-meter-figure .bx').toggleClass('bx-chevron-down', !state.open[id]).toggleClass('bx-chevron-up', !!state.open[id]);
            $(this).next('.hl-part-body').toggleClass('d-none', !state.open[id]);
        });

        $('#healthRoot').on('click', '[data-hl-table]', function () {
            var key = String($(this).data('hl-table'));
            state.asTable[key] = !state.asTable[key];
            $(this).text(state.asTable[key] ? 'Show as chart' : 'Show as table');
            var c = ((state.payload && state.payload.cards) || []).filter(function (x) { return x.key === key; })[0];
            if (c) { AxisCharts.clear(document.getElementById('hlChart-' + key)); chart(c); }
        });

        $('#healthRoot').on('click', '[data-hl-check]', function () {
            post(HL.check, { mailbox: String($(this).data('hl-check')) }, $(this), 'Reading...');
        });

        $('#hlCheckAll').on('click', function () {
            post(HL.check, {}, $(this), 'Reading...');
        });

        $('#healthRoot').on('click', '[data-hl-test]', function () {
            var $btn = $(this);
            post(HL.test, { mailbox: String($btn.data('hl-test')) }, $btn, 'Sending...').done(function (res) {
                if (res && res.success) { load(true); }
            });
        });

        $('#healthRoot').on('click', '[data-hl-resume]', function () {
            var $btn = $(this);
            post(HL.resume, { mailbox: String($btn.data('hl-resume')), stop: $btn.data('stop') ? 1 : 0 }, $btn, 'Saving...');
        });

        $('#hlAutoSlow, #hlAutoTests').on('change', function () {
            post(HL.settings, { autoSlow: $('#hlAutoSlow').is(':checked') ? 1 : 0, autoTests: $('#hlAutoTests').is(':checked') ? 1 : 0 }, null);
        });
        $('#hlTestsPerWeek').on('change', function () {
            post(HL.settings, { testsPerWeek: $(this).val() }, null);
        });
        $('#hlSaveKey').on('click', function () {
            var key = $.trim($('#hlSpamhausKey').val());
            if (!key) { toastr.warning('Paste the key Spamhaus gave you first.'); return; }
            post(HL.settings, { spamhausKey: key }, $(this), 'Saving...').done(function (res) {
                if (res && res.success) { $('#hlSpamhausKey').val(''); }
            });
        });
        $('#hlClearKey').on('click', function () {
            post(HL.settings, { clearSpamhausKey: 1 }, $(this), 'Removing...');
        });

        // the Flows tab's "See Sender health" line opens the tab in place
        $(document).on('click', '[data-open-health]', function (e) {
            e.preventDefault();
            bootstrap.Tab.getOrCreateInstance(document.getElementById('tabHealth')).show();
        });

        function open() {
            if (!state.opened || Date.now() - state.loadedAt > 5 * 60000) {
                state.opened = true;
                load(false);
            }
        }

        $('#tabHealth').on('shown.bs.tab', function () {
            setTabInUrl('health');
            open();
            // charts drawn while the tab was hidden have no width: draw them again
            if (state.payload) { draw(state.payload); }
        });

        if ($('#paneHealth').hasClass('active')) { open(); }
    });
})(jQuery);
</script>
