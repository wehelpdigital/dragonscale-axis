/*
 * DS AXIS Studio: tracked links (2026-12-04).
 *
 *   Studio > Settings  #stLinksForm  saves shorten on/off, UTM codes on/off, the short address
 *   Studio > Results   #slCard       the "Link clicks" section: follows the page's period
 *                                    (#saRange), company (#saBrand) and platform (#saPlatform)
 *
 * Classic script after studio-core.js (Studio.api, Studio.get, Studio.esc); jQuery and toastr
 * come from the page. ApexCharts is loaded by the Results page.
 */
(function () {
    'use strict';

    const esc = (v) => (window.Studio && Studio.esc ? Studio.esc(v) : String(v === null || v === undefined ? '' : v));
    const n = (v) => (v === null || v === undefined ? '–' : Number(v).toLocaleString());

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    function settings() {
        const form = document.getElementById('stLinksForm');
        if (!form) return;
        $(form).on('submit', async function (e) {
            e.preventDefault();
            const $btn = $(form).find('[type=submit]');
            const html = $btn.html();
            $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving…');
            try {
                const res = await Studio.api('POST', form.getAttribute('data-url'), {
                    enabled: form.elements.enabled.checked ? 1 : 0,
                    utm: form.elements.utm.checked ? 1 : 0,
                    base: form.elements.base.value.trim(),
                });
                const d = res.data || {};
                $('#stLinksSample').text((d.base || '') + '/go?c=Ab3xY7q');
                $('#stLinksBadge').text(d.enabled ? 'On' : 'Off').toggleClass('bg-success', !!d.enabled).toggleClass('bg-secondary', !d.enabled);
                toastr.success(res.message, 'Saved');
            } catch (err) {
                toastr.error(err.message, 'Not saved');
            } finally {
                $btn.prop('disabled', false).html(html);
            }
        });
    }

    // ------------------------------------------------------------------
    // Results: Link clicks
    // ------------------------------------------------------------------

    const CHANNELS = {
        facebook: ['Facebook Page', 'bxl-facebook-circle', '#1877f2'],
        instagram: ['Instagram', 'bxl-instagram', '#e1306c'],
        youtube: ['YouTube', 'bxl-youtube', '#ff0000'],
        tiktok: ['TikTok', 'bxl-tiktok', '#111111'],
        linkedin: ['LinkedIn', 'bxl-linkedin-square', '#0a66c2'],
        x: ['X', 'bx-x-logo', '#000000'],
        group: ['Facebook groups', 'bx-group', '#4267b2'],
        profile: ['My Facebook profile', 'bx-user-circle', '#5b7bd5'],
    };
    const chIcon = (k, title) => {
        const c = CHANNELS[k] || [k || 'Other', 'bx-link', '#74788d'];
        return '<span class="sa-pl" style="background:' + esc(c[2]) + '" title="' + esc(title || c[0]) + '"><i class="bx ' + esc(c[1]) + '"></i></span>';
    };
    const empty = (icon, text, sub) => '<div class="st-empty py-3"><i class="bx ' + icon + '"></i><p class="text-dark mb-0">' + esc(text) + '</p>' + (sub ? '<small class="text-secondary">' + sub + '</small>' : '') + '</div>';

    function results() {
        const card = document.getElementById('slCard');
        if (!card) return;
        const url = card.getAttribute('data-url');
        const settingsUrl = card.getAttribute('data-settings');
        const groupsUrl = card.getAttribute('data-groups');
        const state = {
            days: Number($('#saRange .st-chip.is-on').data('days')) || 30,
            brand: $('#saBrand').val() || '',
            channel: $('#saPlatform').val() || '',
        };
        let chart = null;
        let busy = 0;

        async function load() {
            const ticket = ++busy;
            try {
                const res = await Studio.get(url, { days: state.days, brand: state.brand, channel: state.channel });
                if (ticket === busy) render(res.data);
            } catch (err) {
                if (ticket === busy) toastr.error(err.message, 'Link clicks');
            }
        }

        function render(d) {
            const t = d.totals || {};
            const k = $('#slKpis .sl-kpi b');
            k.eq(0).text(n(t.clicks));
            k.eq(1).text(n(t.unique));
            k.eq(2).text(n(t.links));
            k.eq(3).text(n(t.bots));
            $('#slNote').html(d.enabled
                ? 'Links look like <code>' + esc(d.base) + '/go?c=…</code>'
                : '<span class="text-danger">Shortening links is off</span> · <a href="' + esc(settingsUrl) + '">Settings</a>');

            renderChart(d.byDay || []);
            renderChannels(d.byChannel || [], t.clicks || 0);
            renderPosts(d.topPosts || []);
            renderGroups(d.topGroups || []);
            renderBars('#slDevices', d.byDevice || [], 'bx-devices', 'No clicks yet.');
            renderFrom(d.byReferrer || [], d.byCountry || []);
            renderRecent(d.recent || []);
        }

        function renderChart(days) {
            const el = document.getElementById('slChart');
            if (!window.ApexCharts) return;
            const opts = {
                chart: { type: 'line', height: 240, toolbar: { show: false }, fontFamily: 'inherit', foreColor: getComputedStyle(document.body).getPropertyValue('--bs-secondary-color') || '#74788d' },
                series: [{ name: 'Clicks', type: 'column', data: days.map((x) => x.clicks) }, { name: 'Unique people', type: 'line', data: days.map((x) => x.unique) }],
                xaxis: { categories: days.map((x) => x.label), tickAmount: Math.min(10, days.length), labels: { rotate: 0, hideOverlappingLabels: true } },
                yaxis: { labels: { formatter: (v) => n(Math.round(v)) }, min: 0, forceNiceScale: true },
                colors: ['#556ee6', '#f1b44c'],
                stroke: { width: [0, 2], curve: 'smooth' },
                plotOptions: { bar: { columnWidth: '60%', borderRadius: 3 } },
                dataLabels: { enabled: false },
                legend: { position: 'top', horizontalAlign: 'left' },
                grid: { borderColor: 'rgba(127,127,127,.15)' },
                tooltip: { shared: true, intersect: false, y: { formatter: (v) => n(v) } },
                noData: { text: 'No clicks in this period' },
            };
            if (chart) chart.destroy();
            chart = new ApexCharts(el, opts);
            chart.render();
        }

        function renderChannels(rows, total) {
            if (!rows.length) {
                $('#slChannels').html(empty('bx-share-alt', 'No clicks in this period.', 'Links in posts published from now on are counted.'));
                return;
            }
            const max = Math.max(1, ...rows.map((r) => r.clicks));
            $('#slChannels').html(rows.map((r) => '<div class="sa-prow">' + chIcon(r.key, r.label)
                + '<div class="flex-fill" style="min-width:0"><div class="d-flex justify-content-between"><b class="text-dark">' + esc(r.label) + '</b><span class="text-dark">' + n(r.clicks) + '</span></div>'
                + '<div class="sa-bar"><span style="width:' + Math.round(r.clicks / max * 100) + '%;background:' + esc(r.color) + '"></span></div>'
                + '<small class="text-secondary">' + n(r.unique) + ' unique' + (total ? ' · ' + Math.round(r.clicks / total * 100) + '% of clicks' : '') + '</small></div></div>').join(''));
        }

        function renderPosts(rows) {
            if (!rows.length) {
                $('#slPosts').html(empty('bx-link', 'No post links clicked yet.'));
                return;
            }
            // data-post opens the page's own post details
            $('#slPosts').html(rows.map((r) => '<div class="sa-item" data-post="' + Number(r.postId) + '" role="button">'
                + '<div class="pic">' + (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>') + '</div>'
                + '<div class="txt"><b>' + esc(r.excerpt) + '</b><small class="text-secondary">' + esc(r.brand || '') + '</small>'
                + '<div class="sl-chips">' + (r.channels || []).map((c) => chIcon(c.key, ((CHANNELS[c.key] || [c.key])[0]) + ': ' + c.clicks + ' clicks')).join('') + '</div></div>'
                + '<div class="sc"><b class="text-dark">' + n(r.clicks) + '</b><small class="text-secondary">' + n(r.unique) + ' unique</small></div></div>').join(''));
        }

        function renderGroups(rows) {
            if (!rows.length) {
                $('#slGroups').html(empty('bx-group', 'No group clicks yet.', groupsUrl ? 'Links shared into <a href="' + esc(groupsUrl) + '">Facebook groups</a> show here.' : ''));
                return;
            }
            $('#slGroups').html(rows.map((r) => '<div class="sa-prow">' + chIcon('group', 'Facebook group')
                + '<div class="flex-fill" style="min-width:0"><div class="d-flex justify-content-between gap-2"><b class="text-dark text-truncate">'
                + (r.url ? '<a class="text-dark" href="' + esc(r.url) + '" target="_blank" rel="noopener">' + esc(r.name) + ' <i class="bx bx-link-external small"></i></a>' : esc(r.name))
                + '</b><span class="text-dark">' + n(r.clicks) + '</span></div>'
                + '<small class="text-secondary">' + n(r.unique) + ' unique · ' + n(r.shares) + ' share' + (r.shares === 1 ? '' : 's')
                + (groupsUrl && r.brandId ? ' · <a href="' + esc(groupsUrl + '?brand=' + r.brandId) + '">groups page</a>' : '') + '</small></div></div>').join(''));
        }

        function renderBars(sel, rows, icon, none) {
            if (!rows.length) {
                $(sel).html('<small class="text-secondary">' + esc(none) + '</small>');
                return;
            }
            const total = rows.reduce((a, r) => a + r.clicks, 0) || 1;
            $(sel).html(rows.map((r) => '<div class="sl-mini"><span class="text-dark">' + esc(r.label || r.key) + '</span><span class="text-secondary">' + n(r.clicks) + ' · ' + Math.round(r.clicks / total * 100) + '%</span></div>').join(''));
        }

        function renderFrom(refs, countries) {
            const rows = refs.map((r) => '<div class="sl-mini"><span class="text-dark text-truncate">' + esc(r.key) + '</span><span class="text-secondary">' + n(r.clicks) + '</span></div>');
            if (countries.length) {
                rows.push('<div class="sl-mini"><span class="text-dark">Countries</span><span class="text-secondary">' + countries.map((c) => esc(c.key) + ' ' + n(c.clicks)).join(', ') + '</span></div>');
            }
            $('#slFrom').html(rows.length ? rows.join('') : '<small class="text-secondary">Apps often hide where a click came from.</small>');
        }

        function renderRecent(rows) {
            if (!rows.length) {
                $('#slRecent').html('<tr><td colspan="6" class="text-center text-secondary py-3">No clicks in this period.</td></tr>');
                return;
            }
            $('#slRecent').html(rows.map((r) => '<tr>'
                + '<td class="text-nowrap text-dark" title="' + esc(r.at) + '">' + esc(r.ago) + (r.unique ? ' <span class="badge bg-success">new</span>' : '') + '</td>'
                + '<td class="text-nowrap">' + chIcon(r.channel, r.channelLabel) + ' <span class="text-dark">' + esc(r.channelLabel) + '</span></td>'
                + '<td class="text-dark" style="max-width:18rem"><div class="text-truncate" title="' + esc(r.url) + '">' + esc(r.post || r.url) + '</div></td>'
                + '<td class="text-secondary text-nowrap">' + esc([r.device, r.os, r.browser].filter(Boolean).join(' · ') || '–') + '</td>'
                + '<td class="text-dark">' + esc(r.country || '–') + '</td>'
                + '<td class="text-secondary">' + esc(r.referrer || '–') + '</td></tr>').join(''));
        }

        $('#saRange').on('click', '.st-chip', function () {
            state.days = Number($(this).data('days')) || 30;
            load();
        });
        $('#saBrand').on('change', function () { state.brand = $(this).val() || ''; load(); });
        $('#saPlatform').on('change', function () { state.channel = $(this).val() || ''; load(); });
        load();
    }

    $(function () {
        settings();
        results();
    });
})();
