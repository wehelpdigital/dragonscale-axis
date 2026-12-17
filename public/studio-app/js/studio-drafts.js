/*
 * DS AXIS Studio: Drafts (/studio-drafts, 2026-12-18). The posts kept with "Save to drafts" in the
 * Scheduler's New post, finished or not: one card per post (a post made for several companies is one
 * card) with its picture, words, companies, where it goes and what it still needs; Continue opens it
 * in the composer again (/studio-scheduler?draft=), Delete takes it away. By company, searchable.
 */
$(function () {
    'use strict';

    const C = window.STUDIO_DRAFTS;
    if (!C || !document.getElementById('drList')) return;
    const esc = Studio.esc;
    const R = C.routes;
    let brand = '';
    let req = 0;
    let timer = null;

    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const continueUrl = (d) => R.scheduler + '?draft=' + d.id;

    function kindOf(d) {
        if (d.kind === 'video') return { icon: 'bx-video', text: 'Video' };
        if (d.kind === 'image') return { icon: 'bx-image', text: d.files > 1 ? plural(d.files, 'photo') : 'Photo' };
        if (d.kind === 'link') return { icon: 'bx-link', text: d.link ? d.link.site : 'Link' };
        return { icon: 'bx-text', text: 'Text only' };
    }

    function picHtml(d) {
        const k = kindOf(d);
        let inner;
        if (d.thumb) {
            inner = '<img src="' + esc(d.thumb) + '" alt="" loading="lazy">' + (d.kind === 'video' ? '<span class="dr-play" aria-hidden="true"><i class="bx bx-play"></i></span>' : '');
        } else if (d.text) {
            inner = '<span class="dr-words text-dark">' + esc(d.text.slice(0, 160)) + '</span>';
        } else {
            inner = '<span class="dr-none" aria-hidden="true"><i class="bx ' + k.icon + '"></i></span>';
        }
        return '<a class="dr-pic is-' + esc(d.kind) + '" href="' + esc(continueUrl(d)) + '" tabindex="-1" aria-hidden="true">' + inner
            + '<span class="dr-kind"><i class="bx ' + k.icon + '"></i>' + esc(k.text) + (d.more && d.kind !== 'image' ? ' +' + d.more : '') + '</span>'
            + (d.custom ? '<span class="dr-custom" title="Tagged Custom: the AI writer learns from its words"><i class="bx bx-pen"></i>Custom</span>' : '')
            + '</a>';
    }

    function companiesHtml(d) {
        if (!d.brands.length) return '';
        const shown = d.brands.slice(0, 2);
        return '<div class="dr-cos">' + shown.map((b) => '<span class="dr-co"><span class="st-brand">' + (C.logos[b.id] || '') + '</span><span class="text-dark">' + esc(b.name) + '</span></span>').join('')
            + (d.brands.length > 2 ? '<span class="dr-co-more text-secondary" title="' + esc(d.brands.slice(2).map((b) => b.name).join(', ')) + '">+' + (d.brands.length - 2) + '</span>' : '') + '</div>';
    }

    function placesHtml(d) {
        if (!d.places.length) return '<div class="dr-places is-none"><i class="bx bx-error-circle"></i><span>No account ticked yet</span></div>';
        return '<div class="dr-places" aria-label="Where it goes">' + d.places.map((p) => '<span class="dr-place" style="--pc:' + esc(p.color) + '" title="' + esc(p.label + (p.name ? ': ' + p.name : '') + (p.own ? ' (its own caption)' : '')) + '"><i class="bx ' + esc(p.icon) + '"></i></span>').join('')
            + '<small class="text-secondary ms-1">' + plural(d.places.length, 'place') + '</small></div>';
    }

    function stateHtml(d) {
        if (!d.problems.length) return '<div class="dr-state is-ready"><i class="bx bx-check-circle"></i><span>Ready to schedule</span></div>';
        const more = d.problems.length - 1;
        return '<div class="dr-state is-todo" title="' + esc(d.problems.join('\n')) + '"><i class="bx bx-list-check"></i><span><b>Still to do:</b> ' + esc(d.problems[0])
            + (more > 0 ? ' <span class="text-secondary">(+' + more + ' more)</span>' : '') + '</span></div>';
    }

    function cardHtml(d, i) {
        const head = d.title || (d.text ? d.text.split('\n')[0] : '') || (d.link ? d.link.title || d.link.url : '') || 'Untitled draft';
        const body = d.title ? d.text : d.text.split('\n').slice(1).join(' ').trim();
        return '<div class="col-xxl-3 col-xl-4 col-md-6"><article class="dr-card" data-id="' + d.id + '" style="--i:' + Math.min(i, 12) + '">'
            + picHtml(d)
            + '<div class="dr-body">' + companiesHtml(d)
            + '<h3 class="dr-title text-dark">' + esc(head) + '</h3>'
            + (body ? '<p class="dr-text text-secondary">' + esc(body) + '</p>' : '')
            + placesHtml(d) + stateHtml(d) + '</div>'
            + '<div class="dr-foot"><small class="text-secondary me-auto" title="' + esc(d.savedAt || '') + '"><i class="bx bx-time-five me-1"></i>Saved ' + esc(d.savedAgo || '') + '</small>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-del="' + d.id + '" aria-label="Delete this draft" title="Delete"><i class="bx bx-trash"></i></button>'
            + '<a class="btn btn-sm btn-primary" href="' + esc(continueUrl(d)) + '"><i class="bx bx-edit-alt me-1"></i>Continue</a></div>'
            + '</article></div>';
    }

    function emptyHtml(total, q) {
        if (total && (q || brand)) {
            return '<div class="col-12"><div class="card mb-0"><div class="card-body dr-empty"><i class="bx bx-search-alt"></i><p class="text-dark mb-1">No draft matches.</p>'
                + '<small class="text-secondary">Try other words, or All companies.</small></div></div></div>';
        }
        return '<div class="col-12"><div class="card mb-0"><div class="card-body dr-empty">'
            + '<span class="dr-empty-ic" aria-hidden="true"><i class="bx bx-save"></i></span>'
            + '<h5 class="text-dark">No drafts yet</h5>'
            + '<p class="text-secondary">In the Scheduler\'s New post, press <b class="text-dark">Save to drafts</b> at any step. The post is kept here as it is, to finish later.</p>'
            + '<a href="' + esc(R.scheduler) + '?new=1" class="btn btn-primary"><i class="bx bx-plus"></i>New post</a></div></div></div>';
    }

    async function load() {
        const mine = ++req;
        const q = String($('#drQ').val() || '').trim();
        try {
            const d = (await Studio.get(R.data, { brand, q, sort: $('#drSort').val() })).data;
            if (mine !== req) return;
            $('#drList').html(d.drafts.length ? d.drafts.map(cardHtml).join('') : emptyHtml(d.total, q));
            const by = d.byBrand || {};
            $('#drBrands [data-n]').each(function () {
                const k = this.dataset.n;
                const n = k === '' ? d.total : Number(by[k] || 0);
                $(this).text(n ? n : '');
            });
        } catch (e) {
            if (mine === req) $('#drList').html('<div class="col-12"><div class="alert alert-danger mb-0">' + esc(e.message) + '</div></div>');
        }
    }

    $('#drBrands').on('click', '[data-brand]', function () {
        brand = String(this.dataset.brand || '');
        $('#drBrands [data-brand]').each(function () {
            const on = String(this.dataset.brand || '') === brand;
            $(this).toggleClass('is-on', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        load();
    });
    $('#drQ').on('input', () => {
        clearTimeout(timer);
        timer = setTimeout(load, 250);
    });
    $('#drSort').on('change', load);

    $('#drList').on('click', '[data-del]', async function () {
        const id = Number(this.dataset.del);
        const $card = $(this).closest('.col-xxl-3');
        if (!(await Studio.confirm('It goes for good, with the other companies\' copies made together with it. Files stay in the Media library.', { title: 'Delete this draft?', ok: 'Delete', danger: true, icon: 'bx-trash' }))) return;
        try {
            const res = await Studio.api('POST', R.action, { action: 'delete', id });
            Studio.toast('success', res.message);
            $card.fadeOut(250, load);
        } catch (e) {
            Studio.toast('error', e.message, 'Not deleted');
        }
    });

    load();
});
