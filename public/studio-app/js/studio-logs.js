/*
 * DS AXIS Studio: Logs (2026-12-08).
 *
 * One history, newest first, of every post on every platform, every share to
 * my Facebook profile and every share into a Facebook group. Each row opens in
 * place to show where it is posted (the post on the platform, the post inside
 * the group, the group itself), its words, its times, its numbers and any
 * problem, with a way into Flows for that company.
 * Data: window.STUDIO_LOGS.routes.data (?brand=&type=&status=&days=&q=&page=).
 *
 * Classic script, loaded after studio-core.js (Studio.get, Studio.esc).
 */
$(function () {
    'use strict';

    const C = window.STUDIO_LOGS;
    const list = document.getElementById('lgList');
    if (!C || !list) {
        return;
    }
    const esc = Studio.esc;
    const S = { brand: C.brand || '', type: C.type || 'all', status: C.status || 'all', days: C.days || 30, q: C.q || '', page: 1, items: [], open: {}, seq: 0 };
    const $more = $('#lgMore');
    const $summary = $('#lgSummary');

    // ---------------- small helpers ----------------
    const web = (u) => (/^https?:\/\//i.test(String(u || '')) ? String(u) : '');
    const short = (v) => {
        v = Number(v);
        return v >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : v >= 1e4 ? Math.round(v / 1e3) + 'K' : v >= 1e3 ? (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K' : String(v);
    };
    const ext = (url, label, icon, cls) => (web(url) ? '<a class="btn btn-sm ' + (cls || 'btn-light') + '" href="' + esc(web(url)) + '" target="_blank" rel="noopener"><i class="bx ' + esc(icon || 'bx-link-external') + ' me-1"></i>' + esc(label) + '</a>' : '');
    const pic = (r) => (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : r.kind ? 'bx-image' : 'bx-news') + '"></i>');
    const NUMS = [['views', 'bx-show', 'Views'], ['reactions', 'bx-heart', 'Reactions'], ['comments', 'bx-comment', 'Comments'], ['shares', 'bx-share', 'Shares']];
    const nums = (m) => NUMS.filter(([k]) => m && m[k] !== undefined && m[k] !== null)
        .map(([k, icon, label]) => '<span title="' + label + '"><i class="bx ' + icon + '"></i>' + short(m[k]) + '</span>').join('');

    // ---------------- rows ----------------
    function row(r) {
        const open = !!S.open[r.key];
        const n = nums(r.numbers);
        return '<div class="lg-row lg-' + esc(r.type) + (open ? ' is-open' : '') + '" data-key="' + esc(r.key) + '">'
            + '<div class="lg-head" role="button" tabindex="0" aria-expanded="' + (open ? 'true' : 'false') + '">'
            + '<div class="lg-when"><b>' + esc(r.at || '–') + '</b><small>' + esc(r.when || '') + '</small></div>'
            + '<div class="lg-pic">' + pic(r) + '<span class="lg-mark" style="background:' + esc(r.color || '#74788d') + '"><i class="bx ' + esc(r.icon || 'bx-globe') + '"></i></span></div>'
            + '<div class="lg-txt">'
            + '<div class="lg-title"><span class="lg-type">' + esc(r.typeLabel) + '</span><b>' + esc(r.title) + '</b></div>'
            + '<small class="text-secondary">' + (r.brand ? esc(r.brand) + ' · ' : '') + esc(r.excerpt || '') + '</small>'
            + (n ? '<div class="lg-nums">' + n + '</div>' : '')
            + '</div>'
            + '<div class="lg-side"><span class="badge ' + esc(r.statusClass || 'bg-secondary') + '">' + esc(r.statusLabel || r.status) + '</span>'
            + (web(r.url) ? '<a class="lg-go" href="' + esc(web(r.url)) + '" target="_blank" rel="noopener" title="' + esc(r.urlLabel) + '"><i class="bx bx-link-external"></i></a>' : '')
            + '<i class="bx bx-chevron-down lg-caret"></i></div>'
            + '</div>'
            + (open ? more(r) : '')
            + '</div>';
    }

    /** The opened row: where it is, its words, times, numbers and any problem. */
    function more(r) {
        const where = [ext(r.url, r.urlLabel, r.type === 'group' ? 'bx-group' : 'bx-link-external', 'btn-primary')]
            .concat((r.links || []).map((l) => ext(l.url, l.label, l.icon)))
            .filter(Boolean);
        let html = '<div class="lg-more">';
        html += '<div class="lg-where">' + (where.length ? where.join('') : '<span class="text-secondary">' + esc(noLink(r)) + '</span>')
            + '<a class="btn btn-sm btn-light" href="' + esc(r.flows) + '"><i class="bx bx-git-branch me-1"></i>Open in Flows</a></div>';
        if (r.error) {
            html += '<div class="alert alert-warning text-dark py-2 mb-2"><i class="bx bx-error-circle me-1"></i>' + esc(r.error) + '</div>';
        }
        if (r.failed) {
            html += '<div class="lg-where">' + Studio.failedActs(r.failed, C.routes.scheduler) + '</div>';
        }
        html += '<div class="lg-grid">';
        html += '<div><h6>Words</h6>' + (r.text ? '<div class="lg-words">' + esc(r.text) + '</div>' : '<small class="text-secondary">No words yet.</small>') + '</div>';
        html += '<div>';
        if (r.times && r.times.length) {
            html += '<h6>Times</h6><dl class="lg-times">' + r.times.map((t) => '<dt>' + esc(t[0]) + '</dt><dd>' + esc(t[1]) + '</dd>').join('') + '</dl>';
        }
        const n = nums(r.numbers);
        html += '<h6>Numbers</h6>' + (n ? '<div class="lg-nums is-big">' + n + '</div>' : '<small class="text-secondary">' + (r.state === 'done' ? 'Not read yet; they come in over the first days.' : 'They come in after it goes out.') + '</small>');
        html += '</div></div></div>';
        return html;
    }

    function noLink(r) {
        if (r.state === 'upcoming') return 'Not out yet, so there is no link to open.';
        if (r.type === 'group') return 'Facebook gave no link for this group post.';
        return 'The platform gave no link for this one.';
    }

    function draw() {
        if (!S.items.length) {
            list.innerHTML = '<div class="st-empty"><i class="bx bx-history"></i><p class="text-dark mb-1">Nothing here.</p>'
                + '<small class="text-secondary d-block">' + (S.q ? 'No post or share matches "' + esc(S.q) + '".' : 'No posts or shares in this time. Try a longer time or another company.') + '</small></div>';
            return;
        }
        list.innerHTML = S.items.map(row).join('');
    }

    // ---------------- data ----------------
    function params() {
        const p = { type: S.type, status: S.status, days: S.days };
        if (S.brand) p.brand = S.brand;
        if (S.q) p.q = S.q;
        return p;
    }

    async function load(append) {
        const seq = ++S.seq;
        if (!append) {
            S.page = 1;
            list.classList.add('is-loading');
        }
        $more.prop('disabled', true);
        try {
            const res = await Studio.get(C.routes.data, Object.assign(params(), { page: S.page }));
            if (seq !== S.seq) return;
            const d = res.data || {};
            S.items = append ? S.items.concat(d.items || []) : (d.items || []);
            Object.entries(d.counts || {}).forEach(([k, v]) => $('[data-count="' + k + '"]').text(v));
            $summary.text(d.total ? 'Showing ' + S.items.length + ' of ' + d.total + ', newest first.' : '');
            $more.toggleClass('d-none', !d.hasMore);
            draw();
            history.replaceState(null, '', location.pathname + '?' + new URLSearchParams(params()).toString());
        } catch (e) {
            if (seq !== S.seq) return;
            if (!append) {
                list.innerHTML = '<div class="st-empty"><i class="bx bx-error-circle"></i><p class="text-dark mb-1">The logs could not load.</p><small class="text-secondary d-block">' + esc(e.message) + '</small></div>';
            } else {
                S.page -= 1;
                Studio.toast('error', e.message);
            }
        } finally {
            if (seq === S.seq) {
                list.classList.remove('is-loading');
                $more.prop('disabled', false);
            }
        }
    }

    // ---------------- events ----------------
    function toggle(head) {
        const el = head.closest('.lg-row');
        const key = el.getAttribute('data-key');
        const r = S.items.find((x) => x.key === key);
        if (!r) return;
        S.open[key] = !S.open[key];
        el.outerHTML = row(r);
    }

    $(list).on('click', '.lg-head', function (e) {
        if (e.target.closest('a, button')) return;
        toggle(this);
    });
    $(list).on('keydown', '.lg-head', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            const key = this.closest('.lg-row').getAttribute('data-key');
            toggle(this);
            const again = list.querySelector('.lg-row[data-key="' + CSS.escape(key) + '"] .lg-head');
            if (again) again.focus();
        }
    });

    $('#lgBrands').on('click', '[data-brand]', function () {
        $('#lgBrands [data-brand]').removeClass('is-on');
        $(this).addClass('is-on');
        S.brand = String($(this).data('brand') || '');
        load(false);
    });
    $('#lgTypes').on('click', '[data-type]', function () {
        $('#lgTypes [data-type]').removeClass('is-on');
        $(this).addClass('is-on');
        S.type = String($(this).data('type'));
        load(false);
    });
    $('#lgStatus').on('change', function () {
        S.status = this.value;
        load(false);
    });
    $('#lgDays').on('change', function () {
        S.days = Number(this.value) || 30;
        load(false);
    });
    let typing = null;
    $('#lgSearch').on('input', function () {
        clearTimeout(typing);
        const v = this.value.trim();
        typing = setTimeout(() => {
            if (v === S.q) return;
            S.q = v;
            load(false);
        }, 350);
    });
    // a failed post's Retry / "It went out" (2026-12-18)
    Studio.onFailedActs(list, C.routes.postAction, () => load(false));
    $more.on('click', function () {
        S.page += 1;
        load(true);
    });

    load(false);
});
