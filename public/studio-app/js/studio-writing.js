/*
 * DS AXIS Studio: My writing (/studio-writing, 2026-12-18). The AI writer's library of the
 * admin's own posts: the ones tagged Custom in the Scheduler or the Post library, and the ones
 * pasted here. Shows what the AI learned from them (its notes, "Learn again"), adds a post,
 * lists every post it learns from (by company, searchable) and lets one go.
 * (2026-12-29) Replies to Facebook comments written or changed in Facebook > Comments manager
 * are kept here too, each with the comment it answered, and have notes of their own.
 */
$(function () {
    'use strict';

    const C = window.STUDIO_WRITING;
    if (!C || !document.getElementById('wrList')) return;
    const esc = Studio.esc;
    const R = C.routes;
    const P = new Map((C.platforms || []).map((p) => [p.key, p]));
    let brand = '';
    let rows = [];
    let open = new Set(); // posts shown whole

    $('#wrPlatform').html('<option value="">Any platform</option>' + (C.platforms || []).map((p) => '<option value="' + esc(p.key) + '">' + esc(p.label) + '</option>').join(''));

    function notesHtml(d) {
        if (!d.notes && d.commentNotes) return '<p class="text-secondary small mb-0">Nothing learned from your posts yet.</p>' + talkHtml(d);
        if (!d.notes) {
            const need = Math.max(0, (C.min || 3) - d.count);
            return '<div class="wr-empty"><i class="bx bx-pen text-secondary"></i><p class="text-dark mb-1">Nothing learned yet.</p><small class="text-secondary">'
                + (need ? 'It starts once there ' + (need === 1 ? 'is 1 more post' : 'are ' + need + ' more posts') + ' you wrote (' + d.count + ' of ' + (C.min || 3) + ').' : 'There are enough posts: press Learn again, or wait a few minutes.')
                + ' Until then, the AI still reads the posts below as examples.</small></div>';
        }
        const lines = String(d.notes.text || '').split(/\n+/).map((l) => l.replace(/^\s*[-*•]\s*/, '').trim()).filter(Boolean);
        return '<ul class="wr-notes">' + lines.map((l) => '<li class="text-dark">' + esc(l) + '</li>').join('') + '</ul>'
            + '<small class="text-secondary d-block">From ' + Number(d.notes.from || 0) + ' post' + (Number(d.notes.from) === 1 ? '' : 's') + (d.notes.at ? ', ' + esc(d.notes.at) : '') + '.'
            + (d.stale ? ' <span class="badge bg-warning text-dark">New posts since: read again soon</span>' : '') + '</small>'
            + talkHtml(d);
    }

    /** (2026-12-29) How the admin answers comments (from the replies approved in their own words). */
    function talkHtml(d) {
        if (!d.commentNotes) return '';
        const lines = String(d.commentNotes.text || '').split(/\n+/).map((l) => l.replace(/^\s*[-*•]\s*/, '').trim()).filter(Boolean);
        return '<b class="text-dark d-block mt-3 mb-1"><i class="bx bx-message-rounded-dots text-primary me-1"></i>How you answer comments</b>'
            + '<ul class="wr-notes">' + lines.map((l) => '<li class="text-dark">' + esc(l) + '</li>').join('') + '</ul>'
            + '<small class="text-secondary d-block">From ' + Number(d.commentNotes.from || 0) + ' repl' + (Number(d.commentNotes.from) === 1 ? 'y' : 'ies') + (d.commentNotes.at ? ', ' + esc(d.commentNotes.at) : '') + '.</small>';
    }

    function rowHtml(s) {
        const p = s.platform ? P.get(s.platform) : null;
        const long = s.text.length > 420 || s.text.split('\n').length > 8;
        const whole = open.has(s.id);
        return '<article class="wr-row" data-id="' + s.id + '">'
            + '<div class="wr-meta">'
            + (s.brand ? '<span class="wr-chip text-dark"><i class="bx bx-buildings"></i>' + esc(s.brand) + '</span>' : '<span class="wr-chip text-secondary">Any company</span>')
            + (p ? '<span class="wr-chip text-dark"><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i>' + esc(p.label) + '</span>' : '')
            + '<span class="wr-chip text-secondary"><i class="bx ' + (s.source === 'manual' ? 'bx-paste' : s.source === 'library' ? 'bx-library' : s.source === 'comment' ? 'bx-message-rounded-dots' : 'bx-calendar') + '"></i>' + esc(s.sourceLabel) + '</span>'
            + '<small class="text-secondary">' + esc(s.at || '') + ' · ' + Number(s.words) + ' words</small>'
            + '<button type="button" class="btn btn-sm btn-light text-danger ms-auto" data-rm="' + s.id + '" title="The AI no longer learns from it (the post itself stays)" aria-label="Remove it from My writing"><i class="bx bx-trash"></i></button>'
            + '</div>'
            + (s.context ? '<div class="text-secondary small mb-1" style="white-space:pre-line;border-left:3px solid #e1e4ea;padding-left:.5rem">' + esc(s.context) + '</div>' : '')
            + '<div class="wr-text text-dark' + (long && !whole ? ' is-cut' : '') + '">' + esc(s.text) + '</div>'
            + '<div class="wr-foot">'
            + (long ? '<button type="button" class="btn btn-link btn-sm p-0" data-more="' + s.id + '">' + (whole ? 'Show less' : 'Show all') + '</button>' : '')
            + (s.from ? '<a class="small ms-auto" href="' + esc(s.from.url) + '"><i class="bx bx-link-external me-1"></i>' + esc(s.from.label) + '</a>' : '')
            + '</div></article>';
    }

    function renderList() {
        const q = String($('#wrQ').val() || '').trim().toLowerCase();
        const list = q ? rows.filter((s) => s.text.toLowerCase().includes(q) || String(s.brand || '').toLowerCase().includes(q)) : rows;
        if (!rows.length) {
            $('#wrList').html('<div class="wr-empty py-4"><i class="bx bx-pen text-secondary"></i><p class="text-dark mt-2 mb-1">No posts here yet.</p>'
                + '<small class="text-secondary">Tag a post you wrote <b>Custom</b> in the <a href="' + esc(R.scheduler) + '">Scheduler</a> (Words step) or on a Post library post, or paste one on the left.</small></div>');
            return;
        }
        if (!list.length) {
            $('#wrList').html('<div class="wr-empty py-4"><p class="text-dark mb-0">Nothing matches "' + esc(q) + '".</p></div>');
            return;
        }
        $('#wrList').html(list.map(rowHtml).join(''));
    }

    async function load() {
        try {
            const d = (await Studio.get(R.data, brand ? { brand } : {})).data;
            rows = d.samples || [];
            $('#wrNotes').html(notesHtml(d));
            $('#wrTotal').text(rows.length);
            const by = d.byBrand || {};
            $('#wrBrands [data-n]').each(function () {
                const k = this.dataset.n;
                const n = k === '' ? d.count : Number(by[k] || 0);
                $(this).text(n ? n : '');
            });
            $('#wrLearn').prop('disabled', !C.ai).attr('title', C.ai ? 'Have the AI read your posts again now' : 'Add an AI key in Studio > Settings first');
            renderList();
        } catch (e) {
            $('#wrList').html('<div class="text-danger small py-3">' + esc(e.message) + '</div>');
        }
    }

    $('#wrBrands').on('click', '[data-brand]', function () {
        brand = String(this.dataset.brand || '');
        $('#wrBrands [data-brand]').each(function () {
            const on = String(this.dataset.brand || '') === brand;
            $(this).toggleClass('is-on', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        if (brand) $('#wrBrand').val(brand);
        load();
    });
    $('#wrQ').on('input', renderList);

    $('#wrList').on('click', '[data-more]', function () {
        const id = Number(this.dataset.more);
        if (open.has(id)) open.delete(id);
        else open.add(id);
        renderList();
    }).on('click', '[data-rm]', async function () {
        const id = Number(this.dataset.rm);
        if (!(await Studio.confirm('The post itself stays where it is; only the AI writer stops learning from it.', { title: 'Remove it from My writing?', ok: 'Remove', danger: true }))) return;
        try {
            const res = await Studio.api('POST', R.action, { action: 'remove', id });
            Studio.toast('success', res.message);
            load();
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    });

    $('#wrText').on('input', function () {
        const n = String(this.value || '').trim().split(/\s+/).filter(Boolean).length;
        $('#wrCount').text(n ? n + ' word' + (n === 1 ? '' : 's') : '');
    });
    $('#wrAdd').on('submit', async (e) => {
        e.preventDefault();
        const text = String($('#wrText').val() || '').trim();
        if (!text) {
            $('#wrText').trigger('focus');
            return Studio.toast('warning', 'Paste a post you wrote.');
        }
        const btn = $('#wrSave').prop('disabled', true);
        try {
            const res = await Studio.api('POST', R.save, { text, brandId: $('#wrBrand').val() || null, platform: $('#wrPlatform').val() || null });
            Studio.toast('success', res.message);
            $('#wrText').val('').trigger('input');
            load();
        } catch (err) {
            Studio.toast('error', err.message, 'Not kept');
        } finally {
            btn.prop('disabled', false);
        }
    });

    $('#wrLearn').on('click', async function () {
        const btn = $(this).prop('disabled', true);
        const html = btn.html();
        btn.html('<i class="bx bx-loader-alt bx-spin me-1"></i>Reading…');
        try {
            const res = await Studio.api('POST', R.action, { action: 'learn' });
            Studio.toast('success', res.message);
            await load();
        } catch (e) {
            Studio.toast('error', e.message, 'Not learned');
        } finally {
            btn.prop('disabled', !C.ai).html(html);
        }
    });

    load();
});
