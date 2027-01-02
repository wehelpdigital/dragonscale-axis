/*
 * DS AXIS Studio: the Scheduler (/studio-scheduler). The calendar and its
 * toolbar (with the "need you" menu), a post's window, and the composer.
 *
 * 2026-12-14 (moved here from the page; the user: "do not lock per company ...
 * first step is to select which platforms it will be posted ... then where it
 * will be shared ... finalize the images first for each platform"): the
 * composer goes in six steps.
 *   1 Where to post: every account of every company, ticked across companies.
 *   2 Where it gets shared: per Facebook Page post, the admin's own Facebook
 *     profile yes / no and which Facebook groups (the system picks, these
 *     ones, none). Saved on the target as options.shareProfile / shareGroups.
 *     2026-12-24: the words of the share to the profile: the AI's (with an optional
 *     note for it), the post's own caption, or the admin's own (options.profileWords,
 *     profileCaption, profileNote).
 *   3 Files: none (words only), one video, several photos, or (2026-12-24) photos and
 *     videos together, in order.
 *   4 Finish for each platform: the photos in each platform's shape (fit /
 *     fill, drag to move, zoom to crop), drawn here and saved as that
 *     platform's own files; or opened in the Post designer at that size.
 *   5 Words: the caption, each account's own, and "Write with AI" with the
 *     prompt and the result in separate boxes (the prompt stays).
 *   6 When: a time, "Best time (AI picks)" (a time per account, may move
 *     later), now, or a draft.
 * Saving makes one post per company, all with one groupKey.
 *
 * 2026-12-18 (the user: "share a link or a youtube video ... it does not auto create the
 * preview ... the ability to do a post that is text only as well as a post with emojis ...
 * a button to tag it as custom"): step 3 shows Photos & video, a Link (its preview read by
 * the server, st.link; each platform shows the link's card) or Text only (st.view); step 5
 * has Custom (st.custom: its words go to Studio > My writing for the AI writer to learn
 * from) and an emoji choice for Write with AI. Captions get the styled-letters / emoji bar
 * (studio-textstyle.js, textarea[data-textstyle]).
 *
 * 2026-12-24 (the user: "allow combination of image and video when creating a post ... after
 * the next step in the creation of post itself"): step 3 takes photos and videos together, in
 * one order. A platform that takes them together (config mixed: Instagram's carousel, the
 * Facebook profile) gets them all; any other gets what it takes of them (photos, or one video),
 * picked by itself from the post's first file (pickOf) and changeable in step 4, where each
 * platform's tab shows the post's files with a tick on the ones that go to it (slot.pick).
 * A platform's pick that is not all the files is saved as its own files (target mediaIds).
 */
$(function () {
    'use strict';

    const C = window.STUDIO_SCHED;
    if (!C || !document.getElementById('schCalendar')) return;
    Studio.routes = C.routes;
    const esc = Studio.esc;
    const P = C.platforms || {};
    const SH = C.shares || {};
    const SIZES = C.sizes || {};
    const SHAPES = C.shapes || {};
    const FILE_FOR = C.fileFor || {};
    const media = new Map(C.media.map((m) => [m.id, m]));
    const designs = new Set((C.designs || []).map(Number));
    const MAX_FILES = 20;
    const STEPS = [
        [1, 'Where to post'],
        [2, 'Where it gets shared'],
        [3, 'Photos, video, link'],
        [4, 'Finish for each'],
        [5, 'Words'],
        [6, 'When'],
    ];
    let brandFilter = '';
    let st = null; // the composer's state
    const tiktokInfo = {};
    const finished = new Map(); // a photo drawn in a shape → its library id (kept while the page is open)
    const imgCache = new Map();

    const plat = (k) => P[k] || { label: k, icon: 'bx-globe', color: '#6c757d', captionMax: 2200 };
    const brandOf = (id) => C.brands.find((b) => Number(b.id) === Number(id));
    const plural = (n, one, many) => n + ' ' + (n === 1 ? one : (many || one + 's'));

    // every account, by id, with its company
    const ACC = new Map();
    C.brands.forEach((b) => b.accounts.forEach((a) => ACC.set(a.id, Object.assign({}, a, { brandId: b.id, brandName: b.name }))));

    /*
     * The LinkedIn profile (config oneForAll) is ONE sign-in, kept as a copy of the
     * account under every company that uses it. The composer shows it once ("Your
     * LinkedIn profile"). The post goes out once, under the company picked in "Goes
     * with": by default the first company with other accounts ticked (else the one
     * the composer was opened for, else the first that has it). Its target is that
     * company's copy of the account, so the LinkedIn post sits in that company's post
     * of the group (and its numbers count for that company). (2026-12-31) Each admin's
     * own: the page gets only the signed-in admin's copies, so the post goes on their profile.
     */
    const oneForAll = (platform) => !!plat(platform).oneForAll;
    const liRows = () => {
        const seen = new Set();
        return Array.from(ACC.values()).filter((a) => oneForAll(a.platform) && !seen.has(a.brandId) && seen.add(a.brandId));
    };

    /** 2026-12-26: an account the Sharer extension posts for (a TikTok account added through it; the profile and Reddit always). */
    const isExt = (acc) => !!acc && (acc.via === 'extension' || ['fbprofile', 'reddit', 'fbgroup'].includes(acc.platform));

    /*
     * 2026-12-26 (the user: "if i upload 8 videos, it will auto append part 1 part 2 and so on on the titles
     * and upload all in just one schedule"): reels in parts. Two videos or more (videos only) can go as a
     * post each, in order, "Part 1", "Part 2"... added to the captions and titles (StudioPost::withPart on the
     * server), Part 1 at the time picked and each next one a gap after it. One save makes them all.
     */
    const PART_EVERY = [5, 10, 15, 30, 60, 120, 180, 360, 720, 1440, 2880, 10080];
    const gapText = (m) => (m % 10080 === 0 ? plural(m / 10080, 'week') : m % 1440 === 0 ? plural(m / 1440, 'day') : m % 60 === 0 ? plural(m / 60, 'hour') : plural(m, 'minute'));
    /** A longer span in words: "1 hour 45 minutes", "3 days 12 hours". */
    function spanText(m) {
        if (m < 60 || m % 1440 === 0 || (m < 1440 && m % 60 === 0)) return gapText(m);
        if (m < 1440) return plural(Math.floor(m / 60), 'hour') + ' ' + plural(m % 60, 'minute');
        const h = Math.round((m % 1440) / 60);
        return plural(Math.floor(m / 1440), 'day') + (h ? ' ' + plural(h, 'hour') : '');
    }
    function partWords(k, n, label) {
        return label === 'partOf' ? 'Part ' + k + ' of ' + n : label === 'slash' ? k + '/' + n : 'Part ' + k;
    }
    /** The words with their part: at the end of the first line with words ("Title - Part 3"), or at its start ("Part 3: Title"). */
    function withPart(text, k, n) {
        const tag = partWords(k, n, st.parts.label);
        const lines = String(text || '').split(/\r\n|\r|\n/);
        const at = lines.findIndex((l) => l.trim() !== '');
        if (at === -1) return tag;
        lines[at] = st.parts.place === 'start' ? tag + ': ' + lines[at].replace(/^\s+/, '') : lines[at].replace(/\s+$/, '') + ' - ' + tag;
        return lines.join('\n');
    }
    /** The post's files can go as reels in parts: two videos or more, nothing else, not a Post library post. */
    function partsCan() {
        if (!st || st.view !== 'files' || st.lib || st.files.length < 2) return false;
        const list = mediaOf(st.files);
        return list.length === st.files.length && list.every((m) => m.kind === 'video');
    }
    const partsOn = () => partsCan() && st.parts.on !== false;

    function toLocal(d) {
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
    function niceTime(value) {
        const d = new Date(value);
        if (isNaN(d)) return '';
        return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }) + ', ' + d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
    }
    /** "9:16" for the sizes the Studio makes, else width×height. */
    function ratioOf(w, h) {
        if (!w || !h) return '';
        const r = w / h;
        const known = [[9 / 16, '9:16'], [4 / 5, '4:5'], [1, '1:1'], [16 / 9, '16:9'], [1.91, '1.91:1'], [2 / 3, '2:3'], [3 / 4, '3:4'], [4 / 3, '4:3']];
        const hit = known.find(([v]) => Math.abs(v - r) < 0.02);
        return hit ? hit[1] : w + '×' + h;
    }
    const shortDate = (s) => String(s || '').replace(/, \d{4}.*$/, '');

    // ==================================================================
    // Calendar
    //
    // 2026-12-15 (the user: "grey out already posted or done days ... change
    // colors based on the platform and the company"): done days greyed, each
    // place a post goes in its platform's and its company's colours.
    //
    // 2026-12-16 (the user: "the scheduler module looks too cluttered please fix
    // and make it look better"):
    //   - one toolbar of our own (FullCalendar's is off): back / forward /
    //     Today, the range, then what waits for you, the company, the view, the
    //     colour key and New post;
    //   - the places of one post that go at the same time with the same state
    //     are one item (StudioCalendar sends one per place; merged here): its
    //     platforms as small tiles in their own colours, the item tinted in its
    //     company's colour with that colour on its left edge;
    //   - done items grey, failed / needs-you ones in their status colour with
    //     an icon and a word; a done day greyed with "All done", a day where
    //     something failed or waits for you with a red "N need(s) you"; a day
    //     still going has no mark (its items say it);
    //   - Week is a row of days, each listing its posts in time order (no
    //     hour grid), and List a week's posts one under the other.
    // The colours are Studio's one map (StudioColors), handed in as C.colors.
    // ==================================================================

    const COL = C.colors || { places: {}, order: [], companies: {} };
    const ORDER = COL.order || [];
    const GREY = { label: '', icon: 'bx-globe', fill: '#6c757d', ink: '#ffffff', line: '#6c757d', lineDark: '#9aa1a8', name: '', initials: '?' };
    const placeOf = (k) => COL.places[k] || COL.places.none || GREY;
    const companyOf = (id) => COL.companies[id] || GREY;
    const VIEW_KEY = 'studio.sched.view';
    const VIEWS = ['dayGridMonth', 'dayGridWeek', 'listWeek'];
    const calEl = document.getElementById('schCalendar');
    let startView = 'dayGridMonth';
    try {
        const v = localStorage.getItem(VIEW_KEY);
        if (VIEWS.includes(v)) startView = v;
    } catch (e) { /* private mode: the month */ }
    let days = {};          // 'Y-m-d' → {state, total, done, todo, needs, failed} of the last load
    let loaded = null;      // the range that load covered: {from, to} ('Y-m-d', to not included)
    let loadSeq = 0;
    let loadedAt = 0;

    const pad2 = (n) => String(n).padStart(2, '0');
    const dayKey = (d) => d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
    const BUSY = ['publishing', 'processing', 'sharing', 'writing'];
    const WORDS = { done: 'Done', todo: 'To go', needs: 'Needs you', failed: 'Failed' };
    const need = (d) => d.needs + d.failed;

    // 2026-12-16 (the user: "have filters by default to hide failed or greyed out or done"): the
    // toolbar's "Show" menu; done items (posted / shared), greyed-out ones (canceled, skipped,
    // declined) and failed ones are hidden until it is ticked there. Each visit starts hidden;
    // the "need you" menu still lists the failed posts.
    // (2026-12-18) ?show=failed, from Flows: the failed ones shown, and their list open.
    const SHOW = { posted: false, stopped: false, failed: !!C.preFailed };
    if (C.preFailed) $('#schShowMenu [data-show="failed"]').prop('checked', true);
    let lastEvents = [];    // every item of the last load, hidden ones too (to count what the menu hides)
    /** Whether an item (one place of a post) is shown under the "Show" menu. */
    function shown(e) {
        const x = e.extendedProps || {};
        if (x.state === 'failed') return SHOW.failed;
        if (x.state === 'done') return x.posted ? SHOW.posted : SHOW.stopped;
        return true;
    }
    /** A day as the page shows it: with failed items hidden, they no longer make it need you. */
    function dayView(d) {
        if (!d || SHOW.failed || !d.failed) return d;
        const v = Object.assign({}, d, { failed: 0, hiddenFailed: d.failed });
        v.state = v.needs ? 'attention' : (v.todo ? 'open' : 'done');
        return v;
    }

    /** A day's mark: "All done" or "N need(s) you" / "N failed" (an icon and words, never colour alone); none while it is still going. */
    function dayMark(d) {
        const parts = [];
        if (d.done) parts.push(d.done + ' done');
        if (d.todo) parts.push(d.todo + ' to go');
        if (d.needs) parts.push(plural(d.needs, 'needs you', 'need you'));
        if (d.failed) parts.push(d.failed + ' failed');
        if (d.hiddenFailed) parts.push(d.hiddenFailed + ' failed (hidden: tick Failed under Show)');
        const title = esc(parts.join(', '));
        if (d.state === 'done' && d.hiddenFailed) return '<span class="sch-dm is-done" title="' + title + '"><i class="bx bx-check" aria-hidden="true"></i>Done</span>';
        if (d.state === 'done') return '<span class="sch-dm is-done" title="Every post of this day is done: ' + title + '"><i class="bx bx-check" aria-hidden="true"></i>All done</span>';
        if (need(d)) {
            const words = !d.needs ? ' failed' : (need(d) === 1 ? ' needs you' : ' need you');
            return '<span class="sch-dm is-attn" title="' + title + '"><i class="bx ' + (d.needs ? 'bx-error-circle' : 'bx-x-circle') + '" aria-hidden="true"></i>' + need(d) + words + '</span>';
        }
        return '';
    }

    /**
     * Marks every day the view shows (month and week cells, the week's day headers, the list's day rows)
     * with data-sch = done | attention | open | quiet (a past day with nothing) and puts its mark in.
     * Days outside what was loaded are left alone until their data comes.
     */
    function paintDays() {
        if (!calEl) return;
        const today = dayKey(new Date());
        const week = cal && cal.view && cal.view.type === 'dayGridWeek';
        calEl.querySelectorAll('[data-date]').forEach((el) => {
            const cls = el.classList;
            let host = null;
            if (cls.contains('fc-daygrid-day')) host = week ? null : el.querySelector('.fc-daygrid-day-top');
            else if (cls.contains('fc-col-header-cell')) host = week ? el.querySelector('.fc-scrollgrid-sync-inner') : null;
            else if (cls.contains('fc-list-day')) host = el.querySelector('.fc-list-day-cushion');
            else return;
            const key = el.getAttribute('data-date');
            if (!loaded || key < loaded.from || key >= loaded.to) return;
            const d = dayView(days[key]);
            const state = d ? d.state : (key < today ? 'quiet' : '');
            if (state) el.setAttribute('data-sch', state);
            else el.removeAttribute('data-sch');
            if (!host) return;
            const html = d ? dayMark(d) : '';
            let b = host.querySelector(':scope > .sch-dm');
            if (b && b.dataset.html === html) return;
            if (b) b.remove();
            if (!html) return;
            const wrap = document.createElement('span');
            wrap.innerHTML = html;
            b = wrap.firstChild;
            b.dataset.html = html;
            host.appendChild(b);
        });
    }

    let paintTimer = 0;
    /** Once, after FullCalendar has drawn what it is drawing now. */
    function paintSoon() {
        if (paintTimer) return;
        paintTimer = setTimeout(() => {
            paintTimer = 0;
            paintDays();
        }, 0);
    }

    /** Turned-off places (X, LinkedIn Page) and "No account yet" show in the key only when the calendar has them. */
    function keyPlaces(events) {
        const used = new Set(events.map((e) => (e.extendedProps || {}).place));
        document.querySelectorAll('#schLegend [data-only-used]').forEach((el) => { el.hidden = !used.has(el.dataset.place); });
    }

    /**
     * One item per post, time and state: the places it goes then (each account, the group shares,
     * the profile share) become its list of places, in the fixed place order.
     */
    function mergeItems(list) {
        const out = [];
        const byKey = new Map();
        list.forEach((e) => {
            const x = e.extendedProps || {};
            // a group campaign's day is its own item (it has no post)
            const key = x.kind === 'campaign' ? 'c|' + e.id : x.postId + '|' + e.start + '|' + x.state;
            let m = byKey.get(key);
            if (!m) {
                m = { id: 'm-' + e.id, title: e.title, start: e.start, extendedProps: Object.assign({}, x, { places: [] }) };
                byKey.set(key, m);
                out.push(m);
            }
            m.extendedProps.places.push({ place: x.place, account: x.account || '', label: x.label || '', status: x.status, detail: x.detail || '', count: x.count || 0 });
            if (x.auto) m.extendedProps.auto = true;
            if (x.priority) m.extendedProps.priority = true;
        });
        const pos = (k) => {
            const i = ORDER.indexOf(k);
            return i < 0 ? 99 : i;
        };
        out.forEach((m) => {
            const x = m.extendedProps;
            x.places.sort((a, b) => pos(a.place) - pos(b.place));
            const labels = Array.from(new Set(x.places.map((q) => q.label).filter(Boolean)));
            x.label = labels.length === 1 ? labels[0] : WORDS[x.state] || '';
            x.place = x.places[0].place;
            x.busy = x.state === 'todo' && x.places.some((q) => BUSY.includes(q.status));
            x.waiting = x.state === 'todo' && x.places.some((q) => q.status === 'pending');
        });
        return out;
    }

    /** A place's small tile: its icon on its colour. */
    function tile(q, extra) {
        const p = placeOf(q.place);
        return '<span class="sch-pq' + (extra || '') + '" style="--q-fill:' + p.fill + ';--q-ink:' + p.ink + '"><i class="bx ' + esc(p.icon) + '"></i></span>';
    }
    function tiles(places, max) {
        const shown = max && places.length > max ? places.slice(0, max - 1) : places;
        return shown.map((q) => tile(q)).join('') + (shown.length < places.length ? '<span class="sch-pq-more">+' + (places.length - shown.length) + '</span>' : '');
    }
    /** "Facebook Page (anee.io Page), Instagram (@anee.io)" */
    function placeWords(x) {
        return x.places.map((q) => placeOf(q.place).label + (q.account ? ' (' + q.account + ')' : '')).join(', ');
    }

    const cal = new FullCalendar.Calendar(calEl, {
        initialView: startView,
        height: 'auto',
        headerToolbar: false,
        timeZone: 'local',
        eventDisplay: 'block',
        // "9a", "8:30p" in a day's box; "9:00am" in the list
        eventTimeFormat: { hour: 'numeric', minute: '2-digit', omitZeroMinute: true, meridiem: 'narrow' },
        views: {
            // the worst first in a day, so "+N more" hides done ones
            dayGridMonth: { eventOrder: 'rank,start,title', dayMaxEvents: 4 },
            dayGridWeek: { eventOrder: 'start,rank,title', dayMaxEvents: false, dayHeaderFormat: { weekday: 'short', month: 'short', day: 'numeric' } },
            listWeek: {
                eventTimeFormat: { hour: 'numeric', minute: '2-digit', meridiem: 'short' },
                listDayFormat: { weekday: 'long' }, listDaySideFormat: { month: 'long', day: 'numeric', year: 'numeric' },
            },
        },
        events: (info, ok, bad) => {
            const seq = ++loadSeq;
            Studio.get(C.routes.data, { start: info.startStr, end: info.endStr, brand: brandFilter }).then((res) => {
                const data = res.data || {};
                const events = data.events || [];
                if (seq === loadSeq) {
                    days = data.days || {};
                    loaded = { from: dayKey(info.start), to: dayKey(info.end) };
                    loadedAt = Date.now();
                    keyPlaces(events);
                    $('#schCalErr').text('');
                }
                if (seq === loadSeq) {
                    lastEvents = events;
                    setTimeout(() => showCount(hiddenInView()), 0);
                }
                ok(mergeItems(events.filter(shown)));
                paintSoon();
            }).catch((e) => {
                if (seq === loadSeq) $('#schCalErr').text('The calendar could not be loaded: ' + e.message);
                bad(e);
            });
        },
        // an empty list: say when the "Show" menu hides what is there
        noEventsContent: () => {
            const n = hiddenInView();
            return n ? 'Nothing still to go this week. ' + plural(n, 'done, greyed-out or failed item is', 'done, greyed-out or failed items are') + ' hidden: turn them on under Show.' : 'No posts this week.';
        },
        eventClassNames: (arg) => ['sch-fc', 'is-' + (arg.event.extendedProps.state || 'todo')],
        eventDidMount: (arg) => {
            const x = arg.event.extendedProps || {};
            const c = companyOf(x.brandId);
            arg.el.style.setProperty('--c-line', c.line);
            arg.el.style.setProperty('--c-line-dk', c.lineDark);
            const lines = [[arg.timeText, c.name, x.label].filter(Boolean).join(' · '), x.text || arg.event.title];
            x.places.forEach((q) => lines.push(placeOf(q.place).label + (q.account ? ' (' + q.account + ')' : '') + (q.label && q.label !== x.label ? ': ' + q.label : '')));
            x.places.forEach((q) => { if (q.detail) lines.push(q.detail); });
            if (x.priority) lines.push('Priority post: it took the nearest AI-picked time; it stays at this time.');
            else if (x.auto) lines.push('The AI picked this time; it may move to a better one.');
            if (x.group > 1) lines.push('Made together with ' + plural(x.group - 1, 'other company', 'other companies') + '.');
            arg.el.title = lines.join('\n');
        },
        eventContent: (arg) => {
            const x = arg.event.extendedProps || {};
            const c = companyOf(x.brandId);
            const sr = '<span class="visually-hidden">' + esc([placeWords(x), c.name, x.label].filter(Boolean).join('; ')) + '. </span>';
            const icon = x.state === 'failed' ? 'bx-x-circle' : x.state === 'needs' ? 'bx-error-circle' : x.state === 'done' ? 'bx-check' : '';
            const flag = x.busy ? '<i class="bx bx-loader-alt bx-spin sch-ev-f" aria-hidden="true"></i>' : x.waiting ? '<i class="bx bx-hourglass sch-ev-f" aria-hidden="true"></i>' : '';
            if (arg.view.type.indexOf('list') === 0) {
                // where it went: each account's name, or its platform where the name is just the company's
                const where = Array.from(new Set(x.places.map((q) => (q.account && q.account !== c.name ? q.account : placeOf(q.place).label))));
                const more = [c.name, where.join(', ')]
                    .concat(x.priority ? ['priority'] : x.auto ? ['AI-picked time'] : []).concat(x.group > 1 ? ['made with ' + plural(x.group - 1, 'other company', 'other companies')] : []);
                return { html: '<div class="sch-li">' + sr
                    + '<span class="sch-li-pqs" aria-hidden="true">' + tiles(x.places) + '</span>'
                    + '<span class="sch-li-x" aria-hidden="true"><b>' + esc(x.text || arg.event.title) + '</b>'
                    + '<small><span class="sch-co-dot"></span>' + esc(more.filter(Boolean).join(' · ')) + '</small></span>'
                    + '<span class="sch-li-st is-' + esc(x.state) + '">' + (icon ? '<i class="bx ' + icon + '" aria-hidden="true"></i>' : flag) + esc(x.label) + '</span></div>' };
            }
            const week = arg.view.type === 'dayGridWeek';
            const time = arg.timeText ? '<b class="sch-ev-t">' + esc(arg.timeText) + '</b>' : '';
            // a failed / needs-you item: its icon and word on a line of their own, so the word is never cut off
            const word = x.state === 'failed' ? 'Failed' : x.state === 'needs' ? 'Needs you' : '';
            return { html: '<div class="sch-ev' + (word ? ' is-2l' : '') + '">' + sr
                + (word ? '<span class="sch-ev-w" aria-hidden="true"><i class="bx ' + icon + '"></i>' + word + '</span>' : '')
                + '<span class="sch-ev-row" aria-hidden="true"><span class="sch-ev-pqs">' + tiles(x.places, week ? 0 : 3) + '</span>' + time + flag
                + (week ? '' : '<span class="sch-ev-x">' + esc(x.text || arg.event.title) + '</span>') + '</span>'
                + (week ? '<span class="sch-ev-x" aria-hidden="true">' + esc(x.text || arg.event.title) + '</span>' : '')
                + '</div>' };
        },
        eventsSet: () => paintSoon(),
        datesSet: (arg) => {
            $('#schTitle').text(arg.view.title);
            const now = new Date();
            $('#schToday').prop('disabled', now >= arg.view.currentStart && now < arg.view.currentEnd);
            $('.sch-views [data-view]').each(function () {
                const on = this.dataset.view === arg.view.type;
                this.classList.toggle('active', on);
                this.setAttribute('aria-pressed', String(on));
            });
            calEl.dataset.view = arg.view.type;
            paintSoon();
            showCount(hiddenInView()); // a view inside what was loaded fetches nothing: count again here
        },
        dayCellDidMount: () => paintSoon(),
        eventClick: (arg) => {
            const x = arg.event.extendedProps || {};
            if (x.kind === 'campaign' && x.url) {
                window.location.href = x.url; // a group campaign's day: its page
                return;
            }
            showPost(Number(x.postId));
        },
        dateClick: (arg) => {
            const d = new Date(arg.date);
            if (arg.allDay) d.setHours(10, 0, 0, 0);
            if (d < new Date()) return;
            openComposer({ at: toLocal(d) });
        },
    });
    cal.render();

    $('#schPrev').on('click', () => cal.prev());
    $('#schFwd').on('click', () => cal.next());
    $('#schToday').on('click', () => cal.today());
    $('.sch-views').on('click', '[data-view]', function () {
        cal.changeView(this.dataset.view);
        try {
            localStorage.setItem(VIEW_KEY, this.dataset.view);
        } catch (e) { /* private mode: for this visit only */ }
    });

    // what is going out changes on its own: read it again every minute while the page is in view
    // (not under an open window), and on coming back to the tab
    setInterval(() => {
        if (!document.hidden && !document.querySelector('.modal.show')) cal.refetchEvents();
    }, 60000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() - loadedAt > 30000 && !document.querySelector('.modal.show')) cal.refetchEvents();
    });

    /** How many items (as the calendar draws them) the "Show" menu hides in the days the view shows now. */
    function hiddenInView() {
        const v = cal && cal.view;
        if (!v || !lastEvents.length) return 0;
        return mergeItems(lastEvents.filter((e) => {
            const at = new Date(e.start);
            return !shown(e) && at >= v.activeStart && at < v.activeEnd;
        })).length;
    }

    /** The "Show" menu: what it hides now (its button's title), and how many items of this view that hides (its count). */
    function showCount(n) {
        const off = [['posted', 'done'], ['stopped', 'greyed out'], ['failed', 'failed']].filter(([k]) => !SHOW[k]).map(([, w]) => w);
        const words = off.length ? 'Hiding ' + off.join(', ').replace(/, ([^,]+)$/, ' and $1') + ' posts' : 'Showing every post';
        $('#schShowBtn').toggleClass('is-filtering', off.length > 0).attr('title', words);
        if (n === undefined) return;
        $('#schShowN').text(n + ' hidden').prop('hidden', !n);
        $('#schHiddenN').text(n ? plural(n, 'item') + ' hidden in this view.' : 'Nothing hidden in this view.');
    }
    $('#schShowMenu').on('change', 'input[data-show]', function () {
        SHOW[this.dataset.show] = this.checked;
        showCount();
        cal.refetchEvents();
    });
    showCount();

    /** The "need you" menu: only the company shown; hidden when nothing is left in it. */
    function filterNeeds() {
        let n = 0;
        $('#schList [data-post]').each(function () {
            const on = !brandFilter || String($(this).data('brand')) === brandFilter;
            this.hidden = !on;
            if (on) n++;
        });
        $('#schNeedLabel').text(n + (n === 1 ? ' needs you' : ' need you'));
        $('#schNeedWrap').prop('hidden', n === 0);
    }

    $('#schBrands').on('click', '[data-brand]', function () {
        $('#schBrands [data-brand]').removeClass('is-on').attr('aria-pressed', 'false');
        $(this).addClass('is-on').attr('aria-pressed', 'true');
        brandFilter = String($(this).data('brand') || '');
        const dot = document.getElementById('schCoDot');
        const btn = document.getElementById('schCoBtn');
        $('#schCoName').text(brandFilter ? String($(this).data('name')) : 'All companies');
        if (brandFilter) {
            const c = companyOf(brandFilter);
            btn.style.setProperty('--c-line', c.line);
            btn.style.setProperty('--c-line-dk', c.lineDark);
            dot.setAttribute('style', '');
        } else {
            dot.setAttribute('style', dot.dataset.all || '');
        }
        filterNeeds();
        cal.refetchEvents();
    });
    $('#schList').on('click', '[data-post]', function () {
        const dd = window.bootstrap && bootstrap.Dropdown.getInstance(document.getElementById('schNeedBtn'));
        if (dd) dd.hide();
        showPost(Number($(this).data('post')));
    });
    $('#schNew').on('click', () => openComposer({}));

    // ==================================================================
    // The composer: state
    // ==================================================================

    function newSlot() {
        // pick (2026-12-24): of a post with photos and videos together, the ids this account gets (null = pickOf's)
        return { caption: '', own: false, options: {}, fixed: null, files: null, mode: 'same', shape: null, crops: {}, out: null, libApplied: false, pick: null };
    }
    function slot(key) {
        return st.slots[key] || (st.slots[key] = newSlot());
    }
    /** The account a picked key posts with: 'a12' account 12, 'r12' account 12 with the Post library reel, 'li' the LinkedIn profile. */
    function slotAcc(key) {
        if (key === 'li') {
            const rows = liRows();
            return rows.find((a) => Number(a.brandId) === Number(st.liBrand)) || rows[0] || null;
        }
        return ACC.get(Number(String(key).slice(1))) || null;
    }
    const picked = () => st.pick.filter((k) => slotAcc(k) && !st.lockedKeys.includes(k));
    const pickedBrands = () => Array.from(new Set(picked().map((k) => slotAcc(k).brandId)));

    /** A Post library post's own file for this account (its picture, or its reel), when the composer came from one. */
    function libSlot(key) {
        if (!st.lib) return null;
        const acc = slotAcc(key);
        if (!acc || Number(acc.brandId) !== Number(st.lib.brandId)) return null;
        if (key[0] === 'r') return st.lib.slots.find((s) => s.variant === 'reel' && s.platform === acc.platform) || null;
        const file = FILE_FOR[acc.platform] || acc.platform;
        return st.lib.slots.find((s) => s.variant === 'picture' && s.platform === file) || null;
    }
    function applyLib(key) {
        const s = slot(key);
        const ls = libSlot(key);
        if (ls) {
            s.fixed = ls.files.slice();
            if (!s.libApplied) {
                s.caption = ls.caption || '';
                s.own = true;
                s.options = Object.assign({}, ls.options || {}, s.options);
                s.libApplied = true;
            }
        } else if (s.libApplied) {
            s.fixed = null;
        }
    }

    /** The files an account's post carries: the Post library's, its own saved ones, or the post's (of a mix, its pick). */
    function filesOf(key) {
        const s = slot(key);
        if (s.fixed) return s.fixed;
        if (st.view !== 'files') return []; // a link post or text only carries no files
        if (partsOn()) return st.files; // reels in parts: every video, a post each
        if (s.mode === 'saved' && s.files) return s.files;
        return chosenOf(key);
    }
    const mediaOf = (ids) => ids.map((id) => media.get(Number(id))).filter(Boolean);
    const hasVideo = (ids) => mediaOf(ids).some((m) => m.kind === 'video');
    const hasPhoto = (ids) => mediaOf(ids).some((m) => m.kind === 'image');
    /** One video alone (a reel / video post: its own options). */
    const oneVideo = (ids) => { const l = mediaOf(ids); return l.length === 1 && l[0].kind === 'video'; };
    /** 2026-12-24: photos and videos together, or several videos: only a platform with config mixed posts it as it is. */
    const isMix = (ids) => { const l = mediaOf(ids); return l.length > 1 && l.some((m) => m.kind === 'video'); };
    const sameIds = (a, b) => a.length === b.length && a.every((id, i) => Number(id) === Number(b[i]));
    /** "3 photos", "1 video", "2 photos and 1 video" */
    function filesWords(ids) {
        const l = mediaOf(ids);
        const v = l.filter((m) => m.kind === 'video').length;
        return [l.length - v ? plural(l.length - v, 'photo') : '', v ? plural(v, 'video') : ''].filter(Boolean).join(' and ') || 'no file';
    }

    /**
     * What an account gets of a post with photos and videos together until it is picked in step 4:
     * all of them where the platform takes both together; else what it takes, by the post's first
     * file: its photos (at most as many as it takes), or its first video.
     */
    function pickOf(key) {
        const p = plat(slotAcc(key).platform);
        const list = mediaOf(st.files);
        if (p.mixed) return st.files.slice();
        const max = Number(p.images || (p.image ? 1 : 0));
        const video = list.find((m) => m.kind === 'video');
        const photos = () => list.filter((m) => m.kind === 'image').slice(0, Math.max(1, max)).map((m) => m.id);
        if (!video || !p.video) return photos();
        if (!p.image || max < 1 || !hasPhoto(st.files)) return [video.id];
        return list[0].kind === 'video' ? [video.id] : photos();
    }
    /** The post's files this account gets: all of them, or of a mix its pick (in the post's order). */
    function chosenOf(key) {
        if (!isMix(st.files) || partsOn()) return st.files;
        const s = slot(key);
        const ids = Array.isArray(s.pick) ? s.pick : pickOf(key);
        return st.files.filter((id) => ids.includes(id));
    }

    /** Whether an account takes what it would get, and in a few words why not. */
    function fitOf(key) {
        const acc = slotAcc(key);
        const p = plat(acc.platform);
        const s = slot(key);
        const list = mediaOf(filesOf(key));
        // 2026-12-24: of a mix, it may be left with nothing ticked (step 4)
        const picking = st.view === 'files' && !s.fixed && !(s.mode === 'saved' && s.files) && isMix(st.files);
        if (!list.length && picking) return { ok: false, text: 'has none of the files ticked: tick what goes to it in step 4', fix: true, pick: true };
        if (!list.length && st.view === 'link' && !s.fixed) {
            // a link post: the platform shows the link's preview card (config studio.platforms.*.link)
            if (!p.link) {
                return { ok: false, text: ['youtube', 'tiktok'].includes(acc.platform) ? 'takes videos only, not a link' : 'does not show link previews' };
            }
            if (p.link === 'image' && st.link && !st.link.image) return { ok: false, text: 'pins a picture, and this link has no preview picture' };
            return { ok: true, text: st.link ? 'the link\'s preview' : 'a link' };
        }
        if (!list.length) {
            return p.text ? { ok: true, text: 'text only' } : { ok: false, text: 'needs a photo or video', soft: !s.fixed && st.view === 'files' };
        }
        if (partsOn() && !s.fixed) {
            // reels in parts: each video goes on its own, so each is checked as one video
            if (!p.video) return { ok: false, text: 'does not take videos from the Studio' };
            const longest = acc.platform === 'facebook' && (s.options.as || 'reel') === 'reel' ? 90 : Number(p.maxSeconds || 0);
            const long = list.map((m, i) => (longest && m.duration && m.duration > longest + 0.5 ? i + 1 : 0)).filter(Boolean);
            if (long.length) {
                return { ok: false, text: 'takes videos up to ' + Studio.time(longest) + ': ' + (long.length > 1 ? 'parts ' + long.join(', ') + ' are' : 'part ' + long[0] + ' is') + ' longer'
                    + (acc.platform === 'facebook' ? ' (post them as regular videos, step 5)' : ''), fix: acc.platform === 'facebook' };
            }
            return { ok: true, text: plural(list.length, 'part') + ', a video each' };
        }
        // "only 2 photos" where it gets some of a mix
        const some = (t) => (picking && list.length < st.files.length ? 'only ' : '') + t;
        const video = list.find((m) => m.kind === 'video');
        const max = Number(p.images || (p.image ? 1 : 0));
        const igPhotos = () => {
            if (acc.platform !== 'instagram' || s.fixed || s.mode === 'finish') return null;
            const bad = list.find((m) => m.kind === 'image' && (m.mime !== 'image/jpeg' || (m.width && m.height && (m.width / m.height < 0.79 || m.width / m.height > 1.92))));
            return bad ? { ok: false, text: 'needs its photos finished (4:5 or square, JPEG) in step 4', fix: true } : null;
        };
        if (video && list.length > 1) {
            // photos and videos together (or several videos)
            const fix = picking;
            if (!p.video) return { ok: false, text: 'takes photos only, not videos: untick the videos in step 4', fix, pick: fix };
            if (!p.image || max < 1) return { ok: false, text: 'takes one video, not photos: tick only one video in step 4', fix, pick: fix };
            if (!p.mixed) return { ok: false, text: 'takes photos or one video in a post, not both: pick in step 4', fix, pick: fix };
            if (list.length > max) return { ok: false, text: 'takes up to ' + max + ' photos and videos in one post', fix, pick: fix };
            const longest = Number(p.mixVideoSeconds || p.maxSeconds || 0);
            const bad = list.find((m) => m.kind === 'video' && m.duration && (m.duration > longest + 0.5 || (p.mixVideoSeconds && m.duration < 3)));
            if (longest && bad) return { ok: false, text: 'takes videos of ' + (p.mixVideoSeconds ? '3 seconds to ' : 'up to ') + Studio.time(longest) + ' in a post with several files', fix, pick: fix };
            return igPhotos() || { ok: true, text: some(filesWords(list.map((m) => m.id))) };
        }
        if (video) {
            if (!p.video) return { ok: false, text: 'does not take videos from the Studio' };
            const longest = acc.platform === 'facebook' && (s.options.as || 'reel') === 'reel' ? 90 : Number(p.maxSeconds || 0);
            if (longest && video.duration && video.duration > longest + 0.5) {
                return { ok: false, text: 'takes videos up to ' + Studio.time(longest) + (acc.platform === 'facebook' ? ' as a Reel: post it as a regular video (step 5)' : ''), fix: acc.platform === 'facebook' };
            }
            return { ok: true, text: some('the video') };
        }
        if (!p.image || max < 1) return { ok: false, text: 'does not take photos from the Studio' };
        if (list.length > max) return { ok: false, text: 'takes up to ' + plural(max, 'photo') + ' in one post' };
        return igPhotos() || { ok: true, text: some(plural(list.length, 'photo')) };
    }

    function accLabel(key) {
        const acc = slotAcc(key);
        if (!acc) return '';
        const p = plat(acc.platform);
        if (key === 'li') return 'Your LinkedIn profile';
        if (key[0] === 'r') return acc.platform === 'youtube' ? 'YouTube Short' : acc.platform === 'tiktok' ? 'TikTok' : p.label + ' Reel';
        return p.label;
    }
    /** "anee.io · Facebook Page" */
    function accTitle(key) {
        const acc = slotAcc(key);
        return acc ? (key === 'li' ? accLabel(key) + ' (with ' + acc.brandName + ')' : acc.brandName + ' · ' + accLabel(key)) : '';
    }

    // ==================================================================
    // Opening the composer
    // ==================================================================

    /**
     * o: {at, files: [ids], brand, lib: handoff from the Post library, edit: {groupKey, posts}}
     */
    function openComposer(o) {
        o = o || {};
        st = {
            step: 1,
            pick: [],
            slots: {},
            files: (o.files || []).map(Number).filter((id) => media.has(id)),
            liBrand: null,
            liChosen: false,
            lib: o.lib || null,
            groupKey: null,
            editId: null,
            locked: [],
            lockedKeys: [],
            caption: '',
            title: '',
            when: 'later',
            at: o.at || C.now,
            picks: {}, // "Best time (AI picks)": accountId -> {at, text, reason, avoided, times[], warn}
            dayPicks: {}, // "Best day & time (AI picks)" (2026-12-16): the same, the best day of the coming week too
            offered: { time: {}, day: {} }, // 2026-12-18: accountId -> the times "Pick again" already showed (never offered again while another is left)
            prioPicks: {}, // "Priority (AI picks)" (2026-12-17): accountId -> {at, text, reason, kept, times[], moves[], warn}
            prioSig: null, // the accounts (one per ticked place) the priority picks were worked out for
            preBrand: Number(o.brand || C.preBrand || 0) || null,
            designWait: null,
            seen: {},
            view: 'files', // 2026-12-18: what the post shows: files | link | text
            link: null, // a link post's preview {url, title, description, image, site, kind, videoId, note}
            custom: false, // the admin wrote it: its words go to My writing
            wasDraft: false, // 2026-12-18: the post opened is a draft (Save to drafts keeps it one)
            fromDrafts: !!o.fromDrafts, // opened from Studio > Drafts: closing it goes back there
            leaving: false, // saved: the page is about to change
            // 2026-12-26: reels in parts (on: null = yes when the files can; false = together in one post)
            parts: { on: null, every: 15, label: 'part', place: 'end' },
            part: null, // the post opened is one part of a series: {part, of, gap, parts: [...]}
        };
        const rows = liRows();
        st.liBrand = (st.preBrand && rows.some((a) => a.brandId === st.preBrand) ? st.preBrand : (rows[0] || {}).brandId) || null;

        if (o.lib) {
            o.lib.slots.forEach((s) => s.media.forEach((m) => media.set(m.id, m)));
            o.lib.slots.forEach((s) => (s.files = s.media.map((m) => m.id)));
            st.preBrand = Number(o.lib.brandId);
            st.title = o.lib.title || '';
            if (rows.some((a) => a.brandId === st.preBrand)) st.liBrand = st.preBrand;
            // its accounts ticked: each takes its own picture or the reel, with its caption
            const b = brandOf(o.lib.brandId);
            (b ? b.accounts : []).forEach((a) => {
                if (a.status !== 'connected') return;
                const key = oneForAll(a.platform) ? 'li' : 'a' + a.id;
                if (libSlot(key) && !st.pick.includes(key)) st.pick.push(key);
                if (!oneForAll(a.platform) && libSlot('r' + a.id)) st.pick.push('r' + a.id);
            });
            st.pick.forEach(applyLib);
            // a words-only post leaves out the accounts that need a photo (Instagram, Pinterest, ...)
            const cannot = st.pick.filter((k) => { const f = fitOf(k); return !f.ok && !f.soft && !f.fix; });
            st.pick = st.pick.filter((k) => !cannot.includes(k));
            if (cannot.length) Studio.toast('info', 'Left out ' + cannot.map((k) => accLabel(k)).join(', ') + ': ' + (cannot.length > 1 ? 'they need' : 'it needs') + ' a photo or video.');
        }
        if (o.edit) fromEdit(o.edit);

        $('#schModalTitle').text(o.edit ? (o.edit.posts.length > 1 ? 'Edit ' + o.edit.posts.length + ' posts made together' : 'Edit post') : o.lib ? 'Schedule a Post library post' : 'New post');
        $('#schModalSub').text(o.lib ? '"' + (o.lib.title || 'Post') + '": its pictures and captions are ready. Check where it goes and when.'
            : st.part ? 'Part ' + st.part.part + ' of ' + st.part.of + ' of reels in parts: only this part changes; the other parts keep their own times and words.'
                : 'Where it goes, what it shows, what it says, and when.');
        $('#schCaption').val(st.caption);
        $('#schPostTitle').val(st.title);
        $('#schAt').val(st.at);
        $('input[name="schWhen"][value="' + st.when + '"]').prop('checked', true);
        $('#schAiOut').prop('hidden', true);
        $('#schAiResult').val('');
        $('#schErr').text('');
        if (!o.edit) $('#schAiPrompt').val('');
        $('#schLinkUrl').val(st.link ? st.link.url : '');
        renderCustom();
        go(1);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('schModal')).show();
    }

    /** A group of posts (one per company) back into the composer. */
    function fromEdit(edit) {
        st.groupKey = edit.groupKey || null;
        st.editId = edit.posts[0].id;
        const open = edit.posts.filter((p) => p.editable);
        const first = open[0] || edit.posts[0];
        st.files = (first.postMediaIds || []).map(Number);
        (first.postFiles || []).forEach((m) => media.set(m.id, m));
        st.link = first.link && first.link.url ? first.link : null;
        st.view = st.link ? 'link' : 'files';
        st.custom = !!first.custom;
        st.caption = first.caption || '';
        st.title = first.title || '';
        // 2026-12-26: a draft kept as reels in parts opens as one; any other post with several videos stays together
        const series = first.series || null;
        st.parts = series && series.parts
            ? { on: true, every: Number(series.every) || 15, label: series.label || 'part', place: series.place || 'end' }
            : Object.assign(st.parts, { on: false });
        st.part = series && series.part ? series : null;
        // 2026-12-18: a draft opens on Schedule; "Save draft" in the footer keeps it a draft
        st.wasDraft = edit.posts.every((p) => p.status === 'draft' || !p.editable);
        st.when = st.wasDraft ? 'later' : first.priority ? 'priority' : first.autoTime ? (first.autoDay ? 'autoday' : 'auto') : 'later';
        if (first.scheduledAt) st.at = first.scheduledAt;
        st.preBrand = first.brandId;
        edit.posts.forEach((p) => {
            const locked = !p.editable;
            if (locked) st.locked.push(p.brandId);
            p.targets.forEach((t) => {
                if (t.status === 'published' && !locked) return; // what went out stays; the rest is edited
                (t.files || []).forEach((m) => media.set(m.id, m));
                let key = oneForAll(t.platform) ? 'li' : 'a' + t.accountId;
                if (key === 'li') st.liBrand = p.brandId;
                if (st.pick.includes(key) && key[0] === 'a') key = 'r' + t.accountId; // the same account twice: a picture and a reel
                if (!slotAcc(key)) return;
                if (!st.pick.includes(key)) st.pick.push(key);
                if (locked) {
                    st.lockedKeys.push(key);
                    return;
                }
                const s = slot(key);
                s.caption = t.caption || '';
                s.own = !!t.caption;
                s.options = Object.assign({}, t.options || {});
                if (t.mediaIds && t.mediaIds.length) {
                    const own = t.mediaIds.map(Number);
                    // 2026-12-24: some of the post's photos and videos (its pick), else files finished for it
                    if (isMix(st.files) && own.every((id) => st.files.includes(id))) {
                        s.pick = own;
                    } else {
                        s.files = own;
                        s.mode = 'saved';
                    }
                }
                if (t.autoTime && t.scheduledAt && !first.priority) { // a priority post's times come from the server (it keeps them)
                    const acc = slotAcc(key);
                    const bag = first.autoDay ? st.dayPicks : st.picks;
                    const one = { at: t.scheduledAt, text: t.when };
                    if (bag[acc.id]) bag[acc.id].times.push(one); // the same account twice (a picture and a reel): its second time
                    else bag[acc.id] = Object.assign({ reason: t.timeReason || '', avoided: null, warn: null, times: [one] }, one);
                }
            });
        });
        st.liChosen = true;
    }

    // ==================================================================
    // Steps
    // ==================================================================

    function go(n) {
        st.step = Math.min(6, Math.max(1, n));
        $('#schModal .sc2-sec').each(function () { this.hidden = Number(this.dataset.sec) !== st.step; });
        render(st.step);
        renderSteps();
        renderSummary();
        const body = document.querySelector('#schModal .modal-body');
        if (body) body.scrollTop = 0;
    }
    function render(n) {
        if (n === 1) renderAccounts();
        if (n === 2) renderShares();
        if (n === 3) {
            renderLibNote();
            renderMode();
            renderTray();
            renderParts();
            renderPick();
            renderFits();
        }
        if (n === 4) renderFinish();
        if (n === 5) {
            renderTargets();
            renderAiFor();
            renderCount();
            renderPartsCap();
        }
        if (n === 6) renderWhen();
    }

    function stepInfo(n) {
        const keys = picked();
        if (n === 1) {
            const b = pickedBrands().length;
            return { note: keys.length ? plural(keys.length, 'account') + (b > 1 ? ', ' + b + ' companies' : '') : 'Nothing ticked', ok: keys.length > 0 };
        }
        if (n === 2) {
            const fb = keys.filter((k) => slotAcc(k).platform === 'facebook');
            return { note: fb.length ? 'Profile and groups' : 'Nothing to share', ok: true, skip: !fb.length };
        }
        if (n === 3) {
            const bad = keys.some((k) => !fitOf(k).ok && !fitOf(k).fix);
            const list = mediaOf(st.files);
            const note = st.view === 'link' ? (st.link ? 'Link: ' + (st.link.site || hostOf(st.link.url)) : 'Link (paste it)') : !list.length ? 'Text only'
                : partsOn() ? plural(list.length, 'part') : filesWords(st.files);
            const noLink = st.view === 'link' && !st.link;
            return { note, ok: !bad && !noLink, warn: bad || noLink };
        }
        if (n === 4) {
            const withPhotos = keys.filter((k) => mediaOf(filesOf(k)).some((m) => m.kind === 'image') && !slot(k).fixed);
            const fin = withPhotos.filter((k) => slot(k).mode !== 'same').length;
            const needs = keys.some((k) => fitOf(k).fix && !fitOf(k).ok);
            // 2026-12-24: photos and videos together: what goes to each platform is picked here
            const picks = st.view === 'files' && isMix(st.files) && !partsOn() && keys.some((k) => !slot(k).fixed);
            return { note: !withPhotos.length ? (picks ? 'What goes where' : 'Nothing to finish') : fin ? fin + ' finished' : picks ? 'What goes where' : 'As they are', ok: !needs, warn: needs, skip: !withPhotos.length && !picks };
        }
        if (n === 5) {
            const cap = String($('#schCaption').val() || '').trim();
            const own = keys.filter((k) => slot(k).own).length;
            return { note: cap ? cap.slice(0, 26) + (cap.length > 26 ? '…' : '') : own ? own + ' own caption' + (own === 1 ? '' : 's') : 'No caption yet', ok: !!cap || own > 0 };
        }
        const when = $('input[name="schWhen"]:checked').val();
        return { note: when === 'now' ? 'Right away' : when === 'draft' ? 'Draft' : when === 'auto' ? 'AI picks the time' : when === 'autoday' ? 'AI picks day + time' : when === 'priority' ? 'Priority (AI time)' : niceTime($('#schAt').val()) || 'Pick a time', ok: true };
    }
    function renderSteps() {
        $('#schSteps').html(STEPS.map(([n, label]) => {
            const i = stepInfo(n);
            const cls = n === st.step ? ' is-on' : i.warn ? ' is-warn' : i.skip ? ' is-skip' : n < st.step && i.ok ? ' is-done' : '';
            return '<button type="button" class="sc2-step' + cls + '" data-go="' + n + '"' + (n === st.step ? ' aria-current="step"' : '') + '><span class="n">' + (cls === ' is-done' ? '<i class="bx bx-check"></i>' : n) + '</span>'
                + '<span class="l"><b>' + esc(label) + '</b><small>' + esc(i.note) + '</small></span></button>';
        }).join(''));
        $('#schBack').prop('hidden', st.step === 1);
        $('#schNext').prop('hidden', st.step === 6);
        // a new post is saved from the last step; an edit can be saved from any
        $('#schSave').prop('hidden', st.step !== 6 && !st.groupKey && !st.editId);
    }
    $('#schSteps').on('click', '[data-go]', function () { go(Number(this.dataset.go)); });
    $('#schBack').on('click', () => go(st.step - 1));
    $('#schNext').on('click', () => {
        $('#schErr').text('');
        if (st.step === 1 && !picked().length) {
            $('#schErr').text('Tick at least one account to post to.');
            return;
        }
        let next = st.step + 1;
        // a step with nothing in it is passed by
        while (next < 6 && stepInfo(next).skip) next++;
        go(next);
    });

    // ==================================================================
    // Step 1: where to post
    // ==================================================================

    function accItem(key) {
        const acc = slotAcc(key);
        const p = plat(acc.platform);
        const on = st.pick.includes(key);
        const locked = st.lockedKeys.includes(key);
        const f = fitOf(key);
        const notes = [];
        let off = false;
        let bad = false;
        if (locked) {
            off = true;
            notes.push(['Its post has started going out: it cannot be changed.', false]);
        } else {
            if (!f.ok && !f.soft && !f.fix) {
                if (on) bad = true;
                else off = true;
                notes.push([p.label + ' ' + f.text + '.', true]);
            } else if (!f.ok && f.soft) {
                notes.push(['Needs a photo or video (step 3).', false]);
            } else if (!f.ok && f.pick) {
                notes.push(['Pick what goes to it in step 4.', false]);
            } else if (!f.ok && f.fix) {
                notes.push(['Its photos get finished for it in step 4.', false]);
            }
            if (acc.status !== 'connected') {
                notes.push(['Needs to be connected again (Settings).', true]);
                if (on) bad = true;
            } else if (acc.daysLeft !== null && acc.daysLeft !== undefined && acc.daysLeft <= 7) {
                notes.push(['Its sign-in runs out ' + (acc.endsText || 'soon') + '.', acc.daysLeft <= 2]);
            }
            const ls = libSlot(key);
            if (ls) notes.push([key[0] === 'r' ? 'Takes the post\'s reel and its caption.' : ls.media.length ? 'Takes the post\'s own picture and caption.' : 'Takes the post\'s words.', false]);
        }
        const sub = key === 'li' ? acc.name + ' · one sign-in for every company'
            : acc.platform === 'tiktok' && isExt(acc) ? acc.name + ' · posted by the Sharer extension' : acc.name;
        return '<label class="sc2-acc' + (on && !off ? ' is-on' : '') + (off ? ' is-off' : '') + (bad ? ' is-bad' : '') + '" data-key="' + esc(key) + '">'
            + '<input class="form-check-input" type="checkbox"' + (on ? ' checked' : '') + (off ? ' disabled' : '') + ' aria-label="' + esc(accTitle(key)) + '">'
            + '<span class="ic" style="background:' + esc(p.color || '#777') + '"><i class="bx ' + esc(p.icon || 'bx-globe') + '"></i></span>'
            + '<span class="who"><b>' + esc(accLabel(key)) + '</b><small>' + esc(sub) + '</small>'
            + notes.map(([t, w]) => '<span class="why' + (w ? ' warn' : '') + '">' + esc(t) + '</span>').join('') + '</span></label>';
    }

    function brandLogo(b) {
        return b.icon
            ? '<span class="lg has-img"><img src="' + esc(b.icon) + '" alt=""></span>'
            : '<span class="lg" style="background:' + esc(b.tile.bg) + ';color:' + esc(b.tile.ink) + '">' + esc(b.initials) + '</span>';
    }

    function renderAccounts() {
        const order = C.brands.slice().sort((x, y) => (Number(y.id) === st.preBrand) - (Number(x.id) === st.preBrand));
        let html = '';
        let any = false;
        order.forEach((b) => {
            const keys = [];
            b.accounts.forEach((a) => {
                if (oneForAll(a.platform) || !P[a.platform]) return;
                const k = 'a' + a.id;
                // a Post library post: the account shows with its picture, its reel, or both
                const pic = !st.lib || Number(b.id) !== Number(st.lib.brandId) || libSlot(k) || st.pick.includes(k);
                if (pic) keys.push(k);
                // the same account a second time: with the Post library post's reel
                if ((st.lib && libSlot('r' + a.id)) || st.pick.includes('r' + a.id)) keys.push('r' + a.id);
            });
            if (!keys.length) return;
            any = true;
            html += '<div class="sc2-co"><div class="sc2-co-h">' + brandLogo(b) + '<b>' + esc(b.name) + '</b>'
                + (st.locked.includes(b.id) ? '<span class="badge bg-warning text-dark">Going out</span>' : '')
                + '<button type="button" class="btn btn-link ms-auto" data-all="' + b.id + '">Tick all that fit</button></div>'
                + '<div class="sc2-accs">' + keys.map(accItem).join('') + '</div></div>';
        });
        const rows = liRows();
        if (rows.length) {
            any = true;
            html += '<div class="sc2-co sc2-me"><div class="sc2-co-h"><span class="lg" style="background:#0a66c2;color:#fff"><i class="bx bxl-linkedin"></i></span><b>Your LinkedIn profile</b>'
                + '<label class="ms-auto small text-dark d-flex align-items-center gap-2 mb-0 text-nowrap" for="schLiBrand">Goes with'
                + '<select class="form-select form-select-sm w-auto" id="schLiBrand">' + rows.map((a) => '<option value="' + a.brandId + '"' + (Number(a.brandId) === Number(st.liBrand) ? ' selected' : '') + '>' + esc(a.brandName) + '\'s post</option>').join('') + '</select></label></div>'
                + '<div class="sc2-accs">' + accItem('li') + '</div>'
                + '<small class="text-secondary d-block mt-2">One post on your profile, made with the company you pick (it uses that company\'s caption and look, and counts for it).</small></div>';
        }
        if (!any) {
            html = '<div class="st-empty"><i class="bx bx-link"></i><p class="text-dark mb-1">No accounts are connected yet.</p><small class="text-secondary">Connect each company\'s accounts in <a href="' + esc(C.routes.settings) + '">Studio &gt; Settings</a>.</small></div>';
        }
        $('#schAccounts').html(html);
    }

    function pickKey(key, on) {
        const i = st.pick.indexOf(key);
        if (on && i === -1) {
            st.pick.push(key);
            applyLib(key);
            if (key === 'li' && !st.liChosen) {
                // with the first company that has other accounts ticked
                const rows = liRows();
                const b = pickedBrands().find((id) => rows.some((a) => a.brandId === id));
                if (b) st.liBrand = b;
            }
            const acc = slotAcc(key);
            if (acc && acc.platform === 'tiktok' && !isExt(acc) && tiktokInfo[acc.id] === undefined) loadTiktok(acc);
        } else if (!on && i !== -1) {
            st.pick.splice(i, 1);
        }
    }

    $('#schAccounts').on('change', '.sc2-acc input', function () {
        pickKey(String($(this).closest('[data-key]').data('key')), this.checked);
        $('#schErr').text('');
        renderAccounts();
        renderSteps();
        renderSummary();
    });
    $('#schAccounts').on('click', '[data-all]', function () {
        const b = brandOf(this.dataset.all);
        b.accounts.forEach((a) => {
            if (oneForAll(a.platform) || a.status !== 'connected') return;
            ['a' + a.id].concat(st.lib && libSlot('r' + a.id) ? ['r' + a.id] : []).forEach((k) => {
                if (st.lockedKeys.includes(k)) return;
                const f = fitOf(k);
                if (f.ok || f.soft || f.fix) pickKey(k, true);
            });
        });
        renderAccounts();
        renderSteps();
        renderSummary();
    });
    $('#schAccounts').on('change', '#schLiBrand', function () {
        st.liBrand = Number(this.value);
        st.liChosen = true;
        applyLib('li');
        renderAccounts();
        renderSummary();
    });

    // ==================================================================
    // Step 2: where it gets shared
    // ==================================================================

    function renderShares() {
        const fb = picked().filter((k) => slotAcc(k).platform === 'facebook');
        if (!fb.length) {
            $('#schShares').html('<div class="sc2-banner"><i class="bx bx-info-circle"></i><div>Sharing is for Facebook Page posts, and none is ticked in step 1. Nothing to set here.</div></div>');
            return;
        }
        let html = '';
        if (!SH.set) {
            html += '<div class="sc2-banner warn"><i class="bx bx-extension"></i><div>The Facebook Sharer extension is not set up yet (<a href="' + esc(C.routes.settings) + '#share" target="_blank" rel="noopener">Studio &gt; Settings</a>). What you choose here is kept, and nothing is shared until it is set up.</div></div>';
        } else if (!SH.online) {
            html += '<div class="sc2-banner warn"><i class="bx bx-extension"></i><div>The Sharer extension has not checked in lately. Shares wait until Chrome is open with it running.</div></div>';
        }
        const [dmin, dmax] = SH.delay || [20, 90];
        const [h1, h2] = SH.hours || ['08:00', '21:00'];
        html += fb.map((key) => {
            const acc = slotAcc(key);
            const o = slot(key).options;
            const profDefault = !!(SH.profileOn && (SH.profileBrands || []).map(Number).includes(Number(acc.brandId)));
            const prof = o.shareProfile === undefined ? profDefault : !!o.shareProfile;
            const groups = (SH.groups || {})[acc.brandId] || [];
            // 2026-12-16: while a group campaign is on, the regular group sharing is off; the choice counts after it ends
            const g = o.shareGroups === undefined ? (SH.groupsOn || (SH.campaign && SH.groupsSwitch) ? 'auto' : 'none') : o.shareGroups;
            const mode = Array.isArray(g) ? 'pick' : g;
            const id = 'sh' + key;
            const p = plat('facebook');
            return '<div class="sc2-share" data-key="' + esc(key) + '">'
                + '<div class="sc2-share-h"><span class="ic" style="background:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i></span><div><b class="text-dark">' + esc(accTitle(key)) + '</b><small class="text-secondary d-block">' + esc(acc.name) + '</small></div></div>'
                + '<div class="sc2-share-row"><div><b>Your Facebook profile</b><small>' + esc(SH.me ? SH.me + ', as signed in to Facebook in your Chrome' : 'As signed in to Facebook in your Chrome') + '</small></div><div>'
                + '<div class="btn-group btn-group-sm" role="radiogroup" aria-label="Share to your profile">'
                + '<input type="radio" class="btn-check" name="' + id + 'p" id="' + id + 'py" value="1" data-sp' + (prof ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'py">Share it there</label>'
                + '<input type="radio" class="btn-check" name="' + id + 'p" id="' + id + 'pn" value="0" data-sp' + (prof ? '' : ' checked') + '><label class="btn btn-outline-primary" for="' + id + 'pn">Don\'t</label></div>'
                + '<small class="text-secondary d-block mt-1">' + (o.shareProfile === undefined ? 'As set in Settings for ' + esc(acc.brandName) + '. ' : '') + 'Shared ' + dmin + ' to ' + dmax + ' minutes after the Page post, between ' + esc(h1) + ' and ' + esc(h2) + '.</small>'
                + (prof ? profileWords(o, id) : '') + '</div></div>'
                + '<div class="sc2-share-row"><div><b>Facebook groups</b><small>' + esc(acc.brandName) + '\'s groups you have joined</small></div><div>'
                + '<div class="btn-group btn-group-sm flex-wrap" role="radiogroup" aria-label="Share to groups">'
                + [['auto', 'Let the system pick'], ['pick', 'Pick the groups'], ['none', 'No groups']].map(([v, l]) => '<input type="radio" class="btn-check" name="' + id + 'g" id="' + id + 'g' + v + '" value="' + v + '" data-sg' + (mode === v ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'g' + v + '">' + l + '</label>').join('')
                + '</div>'
                + (mode === 'pick' ? (groups.length
                    ? '<div class="sc2-groups">' + groups.map((gr) => '<label><input class="form-check-input mt-0" type="checkbox" data-gid="' + gr.id + '"' + (Array.isArray(g) && g.map(Number).includes(gr.id) ? ' checked' : '') + '><span>' + esc(gr.name) + ' <small>' + (gr.members ? Number(gr.members).toLocaleString() + ' members' : '') + (gr.approval ? ' · posts need approval' : '') + (gr.last ? ' · last shared ' + esc(gr.last) : '') + '</small></span></label>').join('') + '</div>'
                    : '<small class="text-dark d-block mt-2">No joined groups for ' + esc(acc.brandName) + ' yet. Add them on the <a href="' + esc(C.routes.groups) + '" target="_blank" rel="noopener">Groups</a> page.</small>') : '')
                + (SH.campaign ? '<small class="text-dark d-block mt-1"><i class="bx bx-target-lock me-1"></i>The group campaign <a href="' + esc(SH.campaign.url) + '" target="_blank" rel="noopener">' + esc(SH.campaign.name) + '</a> is on, so the regular group sharing is off until it ends. What you pick here counts after that, for Page posts up to 7 days old.</small>'
                    : '<small class="text-secondary d-block mt-1">' + (SH.groupsOn ? 'Up to ' + plural(Number(SH.groupsDaily || 3), 'group') + ' a day in all; the same group at most once every ' + plural(Number(SH.groupsGap || 7), 'day') + '.' : 'Sharing to groups is turned off in Settings, so no group gets it until it is turned on.') + '</small>')
                + '</div></div></div>';
        }).join('');
        $('#schShares').html(html);
    }
    /** 2026-12-24 (the user: "add an option to specify the caption as well to my profile"): the words of the share to the profile. */
    function profileWords(o, id) {
        const mode = ['ai', 'post', 'mine'].includes(o.profileWords) ? o.profileWords : 'ai';
        return '<div class="sc2-pw mt-2"><small class="text-dark d-block mb-1">The words you add when it is shared there</small>'
            + '<div class="btn-group btn-group-sm flex-wrap" role="radiogroup" aria-label="The words on your profile">'
            + [['ai', 'The AI writes them'], ['post', 'The post\'s own caption'], ['mine', 'My own words']].map(([v, l]) => '<input type="radio" class="btn-check" name="' + id + 'w" id="' + id + 'w' + v + '" value="' + v + '" data-pw' + (mode === v ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'w' + v + '">' + l + '</label>').join('')
            + '</div>'
            + (mode === 'mine'
                ? '<textarea class="form-control form-control-sm mt-2" rows="3" maxlength="2000" data-pc aria-label="Your words for your profile" placeholder="What you want to say on your profile, e.g. Proud of our team! Take a look, friends 👇">' + esc(o.profileCaption || '') + '</textarea>'
                    + '<small class="text-secondary d-block mt-1">Shared just as you write them. Left empty, the AI writes them.</small>'
                : mode === 'post'
                    ? '<small class="text-secondary d-block mt-1">The same words as the Page post\'s caption.</small>'
                    : '<input type="text" class="form-control form-control-sm mt-2" maxlength="500" data-pn aria-label="What the AI should say" placeholder="Tell the AI what to say (optional), e.g. I am proud of the team; invite friends to the webinar" value="' + esc(o.profileNote || '') + '">'
                        + '<small class="text-secondary d-block mt-1">Short, in the first person, in your voice (Studio &gt; Settings). You can still change them in Flows before they go.</small>')
            + '</div>';
    }
    $('#schShares').on('input', '[data-pc], [data-pn]', function () {
        const o = slot(String($(this).closest('[data-key]').data('key'))).options;
        if (this.hasAttribute('data-pc')) {
            o.profileCaption = this.value;
        } else {
            o.profileNote = this.value;
        }
    });
    $('#schShares').on('change', '[data-sp], [data-sg], [data-gid], [data-pw]', function () {
        const key = String($(this).closest('[data-key]').data('key'));
        const o = slot(key).options;
        if (this.hasAttribute('data-pw')) {
            o.profileWords = this.value;
            renderShares();
        } else if (this.hasAttribute('data-sp')) {
            o.shareProfile = this.value === '1';
            renderShares();
        } else if (this.hasAttribute('data-sg')) {
            o.shareGroups = this.value === 'pick' ? (Array.isArray(o.shareGroups) ? o.shareGroups : []) : this.value;
            renderShares();
        } else {
            const ids = $(this).closest('.sc2-groups').find('[data-gid]:checked').map(function () { return Number(this.dataset.gid); }).get();
            o.shareGroups = ids;
        }
        renderSteps();
    });

    // ==================================================================
    // Step 3: files
    // ==================================================================

    function renderLibNote() {
        if (!st.lib) {
            $('#schLibNote').html('');
            return;
        }
        $('#schLibNote').html('<div class="sc2-banner"><i class="bx bx-library"></i><div>From the Post library: <b>' + esc(st.lib.title || 'the post') + '</b>. '
            + esc(st.lib.brandName || 'Its company') + '\'s accounts take the post\'s own pictures, reel and captions. Files picked here go to any other account you ticked.</div></div>');
    }

    // ------------------------------------------------------------------
    // 2026-12-18: what the post shows. Photos & video (the library below),
    // a link (the server reads its preview; no files), or text only.
    // A Post library post keeps its own files: no link there.
    // ------------------------------------------------------------------

    const hostOf = (url) => {
        try {
            return new URL(url).hostname.replace(/^www\./, '');
        } catch (e) {
            return '';
        }
    };

    function renderMode() {
        $('#schMode').prop('hidden', !!st.lib);
        $('#schMode [data-mode]').each(function () {
            const on = this.dataset.mode === st.view;
            $(this).toggleClass('is-on', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        $('#schLinkPane').prop('hidden', st.view !== 'link');
        $('#schModal [data-files-only]').prop('hidden', st.view !== 'files');
        renderLinkCard();
    }

    /** The link's card as the platforms show it (picture, site, title, words). */
    function linkCardHtml(l, removable, stacked) {
        const yt = l.kind === 'youtube';
        return '<div class="sc2-linkcard' + (yt ? ' is-yt' : '') + (stacked ? ' is-stacked' : '') + '">'
            + (l.image ? '<div class="pic"><img src="' + esc(l.image) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' + (yt ? '<span class="play" aria-hidden="true"><i class="bx bx-play"></i></span>' : '') + '</div>'
                : '<div class="pic none" aria-hidden="true"><i class="bx bx-link"></i></div>')
            + '<div class="txt"><small class="site">' + (yt ? '<i class="bx bxl-youtube"></i> ' : '') + esc(l.site || hostOf(l.url)) + '</small>'
            + '<b class="text-dark">' + esc(l.title || l.url) + '</b>'
            + (l.description ? '<span class="d text-secondary">' + esc(l.description) + '</span>' : '')
            + '<a href="' + esc(l.url) + '" target="_blank" rel="noopener noreferrer" class="u">' + esc(l.url) + ' <i class="bx bx-link-external"></i></a></div>'
            + (removable ? '<button type="button" class="btn btn-sm btn-light x" data-link-rm aria-label="Take the link off"><i class="bx bx-x"></i></button>' : '')
            + '</div>';
    }

    function renderLinkCard() {
        if (st.view !== 'link') return;
        if (!st.link) {
            $('#schLinkCard').html('<div class="text-secondary small">Paste the address and press <b>Get preview</b> to see the card each platform shows.</div>');
            return;
        }
        $('#schLinkCard').html(linkCardHtml(st.link, true)
            + (st.link.note ? '<div class="sc2-banner warn mt-2 mb-0"><i class="bx bx-info-circle"></i><div>' + esc(st.link.note) + '</div></div>' : ''));
    }

    async function setView(view) {
        if (view === st.view) return;
        if (view !== 'files' && st.files.length) {
            const what = oneVideo(st.files) ? 'the video' : filesWords(st.files);
            if (!(await Studio.confirm(view === 'link' ? 'A link post shows the link\'s own picture.' : 'A text-only post has no photo or video.', { title: 'Take off ' + what + '?', ok: 'Take ' + (st.files.length > 1 ? 'them' : 'it') + ' off' }))) return;
            st.files = [];
        }
        st.view = view;
        if (view !== 'link') st.link = null;
        renderMode();
        filesChanged();
        if (view === 'link') setTimeout(() => $('#schLinkUrl').trigger('focus'), 50);
    }
    $('#schMode').on('click', '[data-mode]', function () { setView(this.dataset.mode); });

    async function getLink(url) {
        url = String(url || '').trim();
        if (!url) {
            $('#schLinkUrl').trigger('focus');
            return Studio.toast('warning', 'Paste the link first.');
        }
        const btn = $('#schLinkGo').prop('disabled', true);
        const html = btn.html();
        btn.html('<i class="bx bx-loader-alt bx-spin me-1"></i>Reading…');
        try {
            const res = await Studio.api('POST', C.routes.linkPreview, { url: url.slice(0, 2000) });
            st.link = res.data.link;
            st.view = 'link';
            $('#schLinkUrl').val(st.link.url);
            renderMode();
            filesChanged();
            return st.link;
        } catch (e) {
            Studio.toast('error', e.message, 'Link');
            return null;
        } finally {
            btn.prop('disabled', false).html(html);
        }
    }
    $('#schLinkGo').on('click', () => getLink($('#schLinkUrl').val()));
    $('#schLinkUrl').on('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            getLink($('#schLinkUrl').val());
        }
    }).on('paste', () => setTimeout(() => {
        const v = String($('#schLinkUrl').val() || '').trim();
        if (/^https?:\/\/\S+$/i.test(v) && (!st.link || st.link.url !== v)) getLink(v);
    }, 0));
    $('#schLinkCard').on('click', '[data-link-rm]', () => {
        st.link = null;
        $('#schLinkUrl').val('').trigger('focus');
        renderLinkCard();
        filesChanged();
    });

    /** Untick the accounts that cannot take what the post shows (a link, text only). */
    $('#schFits').on('click', '[data-untick]', () => {
        const out = picked().filter((k) => { const f = fitOf(k); return !f.ok && !f.soft && !f.fix; });
        st.pick = st.pick.filter((k) => !out.includes(k));
        Studio.toast('info', 'Unticked ' + out.map(accTitle).join(', ') + '.');
        filesChanged();
    });

    // Custom (step 5): the admin wrote it; its words go to My writing for the AI writer
    function renderCustom() {
        const on = !!(st && st.custom);
        $('#schCustom').toggleClass('is-on', on).attr('aria-pressed', on ? 'true' : 'false')
            .html('<i class="bx ' + (on ? 'bx-check' : 'bx-pen') + '"></i> Custom');
        $('#schCustomNote').prop('hidden', !on);
    }
    $('#schCustom').on('click', () => {
        st.custom = !st.custom;
        renderCustom();
        renderSummary();
    });

    /** A tile: the picture whole on a blurred copy of itself, so every size fits the grid. */
    function frame(thumb, kind, inner) {
        return '<div class="fr' + (thumb ? '' : ' none ' + (kind === 'video' ? 'is-video' : 'is-image')) + '">'
            + (thumb ? '<img class="bg" src="' + esc(thumb) + '" alt="" loading="lazy"><img class="fg" src="' + esc(thumb) + '" alt="" loading="lazy">'
                : '<i class="bx ' + (kind === 'video' ? 'bx-movie-play' : 'bx-image') + '"></i>')
            + inner + '</div>';
    }

    function renderTray() {
        const list = mediaOf(st.files);
        const tray = $('#schTray').toggleClass('has-files', list.length > 0).prop('hidden', st.view === 'link');
        if (!list.length) {
            tray.html(st.view === 'text'
                ? '<div class="sc2-none"><i class="bx bx-text"></i><div><b class="text-dark d-block">Text only</b><small class="text-secondary">Words only: no photo, video or link. Facebook, LinkedIn and Reddit take it. Write it with emojis, or with none, in step 5; the bar above the caption also makes <b>bold</b>, <i>italic</i> and other styled letters.</small></div></div>'
                : '<div class="sc2-none"><i class="bx bx-text"></i><div><b class="text-dark d-block">Text only, for now</b><small class="text-secondary">No photo or video yet. Facebook, LinkedIn and Reddit take a post with words only; pick photos or a video below for the rest.</small></div></div>');
            return;
        }
        tray.html(list.map((m, i) => '<div class="sc2-tf" draggable="' + (list.length > 1 ? 'true' : 'false') + '" data-i="' + i + '" title="' + esc(m.name) + '">'
            + '<div class="fr">' + (m.thumb || m.kind === 'image' ? '<img src="' + esc(m.thumb || m.url) + '" alt="">' : '<i class="bx bx-movie-play"></i>')
            + '<span class="no">' + (m.kind === 'video' ? '<i class="bx bx-play"></i>' + (list.length > 1 ? ' ' + (i + 1) : '') : i + 1) + '</span>'
            + '<button type="button" class="x" data-rm="' + m.id + '" aria-label="Take it out"><i class="bx bx-x"></i></button></div>'
            + (list.length > 1 ? '<div class="mv"><button type="button" data-mv="-1" aria-label="Move left"' + (i === 0 ? ' disabled' : '') + '><i class="bx bx-chevron-left"></i></button><button type="button" data-mv="1" aria-label="Move right"' + (i === list.length - 1 ? ' disabled' : '') + '><i class="bx bx-chevron-right"></i></button></div>' : '')
            + '<small>' + (partsOn() ? '<b class="text-dark">Part ' + (i + 1) + '</b> · ' : '') + esc(ratioOf(m.width, m.height) || (m.kind === 'video' ? 'Video' : 'Photo')) + (m.duration ? ' · ' + esc(Studio.time(m.duration)) : '') + '</small></div>').join(''));
    }

    /** Step 3 (2026-12-26): two videos or more: reels in parts (a post each, "Part 1", "Part 2"...) or together in one post. */
    function renderParts() {
        const $p = $('#schParts');
        if (!partsCan()) {
            $p.prop('hidden', true).html('');
            return;
        }
        const on = partsOn();
        const n = st.files.length;
        const seg = '<div class="sc-seg" role="group" aria-label="How the videos go">'
            + '<button type="button" data-parts="1" class="' + (on ? 'is-on' : '') + '" aria-pressed="' + on + '"><i class="bx bx-list-ol"></i> Reels in parts</button>'
            + '<button type="button" data-parts="0" class="' + (on ? '' : 'is-on') + '" aria-pressed="' + !on + '"><i class="bx bx-images"></i> Together in one post</button></div>';
        let html = '<div class="sc2-parts-h"><i class="bx bx-layer"></i><b class="text-dark">' + n + ' videos</b>' + seg + '</div>';
        if (!on) {
            html += '<p class="text-secondary small mb-0">One post with every video: Instagram (a carousel) and your Facebook profile take several videos together; each other platform gets one of them (step 4).</p>';
            $p.prop('hidden', false).html(html);
            return;
        }
        const opt = (v, label, cur) => '<option value="' + esc(v) + '"' + (String(v) === String(cur) ? ' selected' : '') + '>' + esc(label) + '</option>';
        const first = String($('#schCaption').val() || '').split(/\r\n|\r|\n/).find((l) => l.trim() !== '') || String($('#schPostTitle').val() || '').trim() || 'Your caption';
        const ex = [1, 2, n].filter((k, i, a) => a.indexOf(k) === i).map((k) => '<li><span class="text-secondary">Part ' + k + ':</span> <span class="text-dark">' + esc(withPart(first.slice(0, 80), k, n)) + '</span></li>').join('');
        html += '<p class="text-dark small mb-2">Each video becomes its own post, in the order above (drag them into order). Part 1 goes at the time you pick in step 6, and each next part one gap after the one before, on every account ticked. One save schedules them all.</p>'
            + '<div class="sc2-parts-opts">'
            + '<label>Written as <select class="form-select form-select-sm" data-part-opt="label">' + opt('part', 'Part 1, Part 2…', st.parts.label) + opt('partOf', 'Part 1 of ' + n + '…', st.parts.label) + opt('slash', '1/' + n + ', 2/' + n + '…', st.parts.label) + '</select></label>'
            + '<label>Where <select class="form-select form-select-sm" data-part-opt="place">' + opt('end', 'At the end of the first line', st.parts.place) + opt('start', 'At the start', st.parts.place) + '</select></label>'
            + '<label>One every <select class="form-select form-select-sm" data-part-opt="every">' + PART_EVERY.map((m) => opt(m, gapText(m), st.parts.every)).join('') + '</select></label>'
            + '</div>'
            + '<ul class="sc2-parts-ex">' + ex + (n > 3 ? '<li class="text-secondary">…</li>' : '') + '</ul>'
            + '<small class="text-secondary d-block">The same goes on titles (YouTube, Pinterest, Reddit) and on each account\'s own caption.</small>';
        $p.prop('hidden', false).html(html);
    }
    $('#schParts').on('click', '[data-parts]', function () {
        st.parts.on = this.dataset.parts === '1';
        filesChanged();
    }).on('change', '[data-part-opt]', function () {
        const k = this.dataset.partOpt;
        st.parts[k] = k === 'every' ? Number(this.value) : this.value;
        renderParts();
        renderReview();
        renderSummary();
    });
    /** Step 5: what reels in parts adds to the words. */
    function renderPartsCap() {
        const on = partsOn();
        $('#schPartsCap').prop('hidden', !on).html(on ? '<i class="bx bx-layer"></i><div>Reels in parts: "' + esc(st.parts.place === 'start' ? partWords(1, st.files.length, st.parts.label) + ': ' : ' - ' + partWords(1, st.files.length, st.parts.label))
            + '", then ' + esc(partWords(2, st.files.length, st.parts.label)) + ' and so on, is added ' + (st.parts.place === 'start' ? 'at the start' : 'at the end') + ' of the first line of each caption and title when you save. Write it once for all the parts.</div>' : '');
    }

    let kindFilter = '';
    function renderPick() {
        const q = String($('#schMediaQ').val() || '').toLowerCase();
        const list = Array.from(media.values()).filter((m) => m.status !== 'generating' && m.url && (!q || String(m.name).toLowerCase().includes(q)) && (!kindFilter || m.kind === kindFilter) && (m.kind === 'video' || m.kind === 'image'));
        // designs and videos saved in the Studio but never exported: only a file can be posted
        const drafts = (C.unexported || []).filter((d) => (!q || d.name.toLowerCase().includes(q)) && (!kindFilter || (d.design ? 'image' : 'video') === kindFilter));
        let html = list.map((m) => {
            const at = st.files.indexOf(m.id);
            const badge = m.kind === 'video'
                ? '<span class="kind"><i class="bx bx-play"></i>' + (at !== -1 && st.files.length > 1 ? ' ' + (at + 1) + ' ·' : '') + (m.duration ? ' ' + esc(Studio.time(m.duration)) : '') + '</span>'
                : '<span class="kind"><i class="bx bx-image"></i>' + (at !== -1 ? ' ' + (at + 1) : '') + '</span>';
            const ratio = ratioOf(m.width, m.height);
            return '<button type="button" class="sc-tile' + (at !== -1 ? ' is-on' : '') + '" data-m="' + m.id + '" title="' + esc(m.name) + '" aria-pressed="' + (at !== -1) + '">'
                + frame(m.thumb || (m.kind === 'image' ? m.url : null), m.kind, badge + (ratio ? '<span class="ar">' + esc(ratio) + '</span>' : '') + '<span class="tick"><i class="bx bx-check"></i></span>')
                + '<span class="cap"><b>' + esc(m.name) + '</b><small>' + esc(m.sourceLabel || '') + (m.createdAt ? ' · ' + esc(shortDate(m.createdAt)) : '') + '</small></span></button>';
        }).join('');
        if (!list.length) {
            html += '<div class="sc-note">' + (q || kindFilter ? 'Nothing matches.' : drafts.length ? 'Nothing exported yet.' : '<i class="bx bx-info-circle"></i> No videos or photos yet. Upload one, or make one with <b>Design a post</b> or <b>Create &amp; edit</b>.') + '</div>';
        }
        if (drafts.length) {
            html += '<div class="sc-note">Not exported yet: press one to export it and come back with it picked.</div>'
                + drafts.map((d) => '<a class="sc-tile is-draft" href="' + esc(d.url) + '" data-draft="' + d.id + '" title="Open ' + esc(d.name) + ', export it, and come back">'
                + frame(d.thumb, d.design ? 'image' : 'video', '<span class="kind"><i class="bx ' + (d.design ? 'bx-palette' : 'bx-movie') + '"></i></span><span class="go"><i class="bx bx-export"></i> Export &amp; schedule</span>')
                + '<span class="cap"><b>' + esc(d.name) + '</b><small>' + (d.design ? 'Design' : 'Video') + ' · ' + esc(d.size) + '</small></span></a>').join('');
        }
        $('#schPick').html(html);
    }

    function renderFits() {
        const keys = picked();
        $('#schFits').html(keys.map((k) => {
            const f = fitOf(k);
            const acc = slotAcc(k);
            const p = plat(acc.platform);
            const cls = f.ok ? 'ok' : f.fix || f.soft ? '' : 'no';
            return '<span class="sc2-fit ' + cls + '" title="' + esc(accTitle(k)) + '"><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i>'
                + esc((pickedBrands().length > 1 && k !== 'li' ? acc.brandName + ' ' : '') + accLabel(k)) + ': ' + esc(slot(k).fixed ? 'its own ' + (hasVideo(slot(k).fixed) ? 'reel' : slot(k).fixed.length ? 'picture' : 'words') : slot(k).mode === 'saved' && slot(k).files ? 'its own ' + plural(slot(k).files.length, 'file') + ' (finished earlier)' : f.text)
                + (f.ok ? ' <i class="bx bx-check"></i>' : f.pick ? ' <i class="bx bx-select-multiple"></i>' : f.fix ? ' <i class="bx bx-crop"></i>' : ' <i class="bx bx-error-circle"></i>') + '</span>';
        }).join('')
            // 2026-12-18: a link or text only can leave some ticked accounts out
            + (st.view !== 'files' && keys.some((k) => { const f = fitOf(k); return !f.ok && !f.soft && !f.fix; }) ? '<button type="button" class="btn btn-sm btn-light" data-untick><i class="bx bx-x-circle me-1"></i>Untick the ones that cannot take it</button>' : ''));
    }

    function filesChanged() {
        // files picked again: crops of photos taken out go (files an account had finished
        // earlier stay its own until "As they are" or "Finish" is picked for it in step 4)
        Object.keys(st.slots).forEach((k) => {
            const s = st.slots[k];
            Object.keys(s.crops).forEach((id) => { if (!st.files.includes(Number(id))) delete s.crops[id]; });
            if (Array.isArray(s.pick)) s.pick = s.pick.filter((id) => st.files.includes(id));
            // nothing to finish once its files have no photo (one video, or the videos of a mix)
            if (s.mode === 'finish' && slotAcc(k) && !hasPhoto(chosenOf(k))) s.mode = 'same';
        });
        renderTray();
        renderParts();
        renderPick();
        renderFits();
        renderSteps();
        renderSummary();
        $('#schCredits').prop('hidden', !creditsOf().length);
    }

    async function addFile(id, ask) {
        const m = media.get(id);
        if (!m) return;
        if (st.view !== 'files') { // a file picked (e.g. back from the designer): a files post again
            st.view = 'files';
            st.link = null;
            renderMode();
        }
        const i = st.files.indexOf(id);
        if (i !== -1) {
            st.files.splice(i, 1);
            return filesChanged();
        }
        // 2026-12-24 (the user: "allow combination of image and video when creating a post"): photos and
        // videos go together; a platform that does not take both gets its own pick of them (step 4)
        if (st.files.length >= MAX_FILES) {
            Studio.toast('warning', 'A post can have ' + MAX_FILES + ' photos and videos at most.');
            return;
        }
        const wasMix = isMix(st.files);
        st.files.push(id);
        // a pick made in step 4 takes the new file where it would go with the others
        Object.keys(st.slots).forEach((k) => {
            const s = st.slots[k];
            const acc = slotAcc(k);
            if (!Array.isArray(s.pick) || !acc) return;
            const p = plat(acc.platform);
            const kinds = mediaOf(s.pick).map((x) => x.kind);
            if (p.mixed || (m.kind === 'image' && p.image && kinds.every((x) => x === 'image'))) s.pick.push(id);
        });
        filesChanged();
        if (!wasMix && isMix(st.files) && ask) {
            const some = picked().filter((k) => !slot(k).fixed && !plat(slotAcc(k).platform).mixed);
            if (some.length) Studio.toast('info', 'Photos and videos together: ' + some.map(accTitle).join(', ') + (some.length > 1 ? ' take' : ' takes') + ' only some of them. See what goes where in step 4.');
        }
    }

    $('#schKind').on('click', '[data-kind]', function () {
        kindFilter = String($(this).data('kind') || '');
        $('#schKind [data-kind]').removeClass('is-on');
        $(this).addClass('is-on');
        renderPick();
    });
    $('#schMediaQ').on('input', renderPick);
    $('#schPick').on('click', '[data-m]', function () { addFile(Number($(this).data('m')), true); });
    $('#schPick').on('click', '[data-draft]', async function (e) {
        e.preventDefault();
        const href = this.href;
        if (await Studio.confirm('What you set up here is not kept. Export it there, then schedule it from the export.', { title: 'Leave this post to export it first?', ok: 'Leave and export' })) {
            window.location.href = href;
        }
    });
    $('#schTray').on('click', '[data-rm]', function (e) {
        e.stopPropagation();
        const id = Number(this.dataset.rm);
        st.files = st.files.filter((x) => x !== id);
        filesChanged();
    });
    $('#schTray').on('click', '[data-mv]', function () {
        const i = Number($(this).closest('[data-i]').data('i'));
        const j = i + Number(this.dataset.mv);
        if (j < 0 || j >= st.files.length) return;
        [st.files[i], st.files[j]] = [st.files[j], st.files[i]];
        filesChanged();
    });
    // dragging the photos into order
    let dragFrom = null;
    const tray = document.getElementById('schTray');
    tray.addEventListener('dragstart', (e) => {
        const el = e.target.closest('[data-i]');
        if (!el) return;
        dragFrom = Number(el.dataset.i);
        el.classList.add('is-drag');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', String(dragFrom)); } catch (err) { /* old browsers */ }
    });
    tray.addEventListener('dragover', (e) => {
        const el = e.target.closest('[data-i]');
        if (dragFrom === null || !el) return;
        e.preventDefault();
        tray.querySelectorAll('.is-over').forEach((x) => x.classList.remove('is-over'));
        el.classList.add('is-over');
    });
    tray.addEventListener('drop', (e) => {
        const el = e.target.closest('[data-i]');
        if (dragFrom === null || !el) return;
        e.preventDefault();
        const to = Number(el.dataset.i);
        const [moved] = st.files.splice(dragFrom, 1);
        st.files.splice(to, 0, moved);
        dragFrom = null;
        filesChanged();
    });
    tray.addEventListener('dragend', () => {
        dragFrom = null;
        tray.querySelectorAll('.is-drag, .is-over').forEach((x) => x.classList.remove('is-drag', 'is-over'));
    });

    $('#schUpload').on('change', async function () {
        const files = Array.from(this.files || []);
        this.value = '';
        const prog = $('#schUpProg');
        for (let i = 0; i < files.length; i++) {
            const f = files[i];
            try {
                prog.html('<i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(f.name) + (files.length > 1 ? ' (' + (i + 1) + ' of ' + files.length + ')' : '') + '…');
                const row = await Studio.upload(f, { name: f.name, source: 'upload' }, (x) => prog.html('<i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(f.name) + '… ' + Math.round(x * 100) + '%'));
                media.set(row.id, row);
                if (st) await addFile(row.id, i === 0);
            } catch (e) {
                Studio.toast('error', e.message, f.name);
            }
        }
        prog.text('');
        if (st) renderPick();
    });

    // ==================================================================
    // Step 4: finish for each platform
    // ==================================================================

    let finTab = null;
    const defaultCrop = () => ({ fit: 'fill', zoom: 1, x: 0.5, y: 0.5 });
    function cropOf(s, id) {
        return s.crops[id] || (s.crops[id] = defaultCrop());
    }
    function shapeOf(key) {
        const s = slot(key);
        const acc = slotAcc(key);
        const list = SHAPES[acc.platform] || ['ig_portrait', 'ig_square'];
        if (!s.shape || !list.includes(s.shape)) s.shape = list[0];
        return s.shape;
    }
    /** The ratio a platform shows a video in (Reels, Shorts and TikTok: 9:16). */
    function videoRatio(key, m) {
        const acc = slotAcc(key);
        const s = slot(key);
        if (key[0] === 'r' || ['instagram', 'tiktok'].includes(acc.platform) || (acc.platform === 'facebook' && (s.options.as || 'reel') === 'reel')) return [9, 16];
        if (acc.platform === 'youtube' && m.width && m.height && m.height > m.width) return [9, 16];
        if (acc.platform === 'pinterest') return [2, 3];
        return [m.width || 16, m.height || 9];
    }

    function renderFinish() {
        if (partsOn()) {
            // 2026-12-26: reels in parts: every account gets each video, one a post: nothing to pick or finish
            $('#schFinTabs').html('');
            $('#schFin').html('<div class="sc2-banner"><i class="bx bx-layer"></i><div>Reels in parts: every account ticked gets each video as its own post, Part 1 to ' + st.files.length + '. Nothing to pick or finish here.</div></div>');
            return;
        }
        // a platform left with nothing of a mix keeps its tab (to tick something there)
        const mix = st.view === 'files' && isMix(st.files);
        const keys = picked().filter((k) => filesOf(k).length || (mix && !slot(k).fixed));
        if (!keys.length) {
            $('#schFinTabs').html('');
            $('#schFin').html('<div class="sc2-banner"><i class="bx bx-text"></i><div>Nothing to finish: this post has no photos or video' + (picked().length ? '' : ' and no account ticked') + '.</div></div>');
            return;
        }
        if (!finTab || !keys.includes(finTab)) finTab = keys.find((k) => fitOf(k).fix && !fitOf(k).ok) || keys[0];
        $('#schFinTabs').html(keys.map((k) => {
            const s = slot(k);
            const f = fitOf(k);
            const p = plat(slotAcc(k).platform);
            const dot = !f.ok ? 'bad' : s.mode !== 'same' || s.fixed ? 'fin' : '';
            return '<button type="button" class="sc2-tab' + (k === finTab ? ' is-on' : '') + '" role="tab" aria-selected="' + (k === finTab) + '" data-tab="' + esc(k) + '"><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i>'
                + esc((pickedBrands().length > 1 && k !== 'li' ? slotAcc(k).brandName + ' · ' : '') + accLabel(k)) + '<span class="dot ' + dot + '"></span></button>';
        }).join(''));
        $('#schFin').html(finHtml(finTab));
        drawCrops();
    }

    function asIsHtml(ids) {
        return '<div class="sc2-asis">' + mediaOf(ids).map((m, i) => '<div><div class="fr" style="aspect-ratio:' + (m.width || 4) + '/' + (m.height || 5) + '">'
            + (m.kind === 'video' ? '<video src="' + esc(m.url) + '"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' controls playsinline preload="none"></video>' : '<img src="' + esc(m.thumb || m.url) + '" alt="">')
            + '</div><small>' + (i + 1) + ' · ' + esc(ratioOf(m.width, m.height) || '') + (m.kind === 'image' && m.mime && m.mime !== 'image/jpeg' ? ' · ' + esc(String(m.mime).replace('image/', '').toUpperCase()) : '') + '</small></div>').join('') + '</div>';
    }

    /**
     * 2026-12-24: of a post with photos and videos together, the files that go to this platform:
     * each with a tick; what the platform takes is said above them.
     */
    function pickHtml(key) {
        const acc = slotAcc(key);
        const p = plat(acc.platform);
        const s = slot(key);
        const mine = chosenOf(key);
        const max = Number(p.images || (p.image ? 1 : 0));
        const says = p.mixed ? 'takes photos and videos together (up to ' + max + '). Untick what should not go to it.'
            : !p.video ? 'takes photos only: the videos stay off it.'
                : !p.image || max < 1 ? 'takes one video: tick the one it gets.'
                    : 'takes photos or one video in a post, not both: tick the photos, or one video.';
        return '<div class="sc2-pickf"><div class="text-dark small mb-1"><b>What goes to ' + esc(accLabel(key)) + '</b> · ' + esc(p.label + ' ' + says)
            + (s.mode === 'saved' && s.files ? ' <span class="text-secondary">(Now: its files finished earlier. Ticking here uses these again.)</span>' : '')
            + (!p.mixed && !Array.isArray(s.pick) ? ' <span class="text-secondary">Picked by itself; tick to change it.</span>' : '') + '</div>'
            + '<div class="sc2-pickf-row" role="group" aria-label="Files for ' + esc(accLabel(key)) + '">' + mediaOf(st.files).map((m, i) => {
                const on = !(s.mode === 'saved' && s.files) && mine.includes(m.id);
                const off = (m.kind === 'video' && !p.video) || (m.kind === 'image' && (!p.image || max < 1));
                const thumb = m.thumb || (m.kind === 'image' ? m.url : null);
                return '<button type="button" class="sc2-pf' + (on ? ' is-on' : '') + '" data-pf="' + m.id + '" aria-pressed="' + on + '"' + (off ? ' disabled title="' + esc(p.label) + ' does not take ' + (m.kind === 'video' ? 'videos' : 'photos') + '"' : ' title="' + esc(m.name) + '"') + '>'
                    + '<span class="pic">' + (thumb ? '<img src="' + esc(thumb) + '" alt="" loading="lazy">' : '<i class="bx bx-movie-play"></i>') + '<span class="tick"><i class="bx bx-check"></i></span></span>'
                    + '<small>' + (m.kind === 'video' ? '<i class="bx bx-play"></i> ' : '') + (i + 1) + ' · ' + (m.kind === 'video' ? 'Video' + (m.duration ? ' ' + esc(Studio.time(m.duration)) : '') : 'Photo') + '</small></button>';
            }).join('') + '</div></div>';
    }

    /** A tick in pickHtml: where the platform takes one kind only, the other kind's ticks go. */
    $('#schFin').on('click', '[data-pf]', function () {
        const key = finTab;
        const s = slot(key);
        const p = plat(slotAcc(key).platform);
        const id = Number(this.dataset.pf);
        const m = media.get(id);
        if (!m) return;
        const fromSaved = s.mode === 'saved' && s.files;
        let next = fromSaved ? [] : chosenOf(key).slice();
        if (next.includes(id)) {
            next = next.filter((x) => x !== id);
        } else if (p.mixed) {
            next.push(id);
        } else if (m.kind === 'video') {
            next = [id]; // a video goes alone here
        } else {
            next = next.filter((x) => (media.get(x) || {}).kind === 'image').concat(id);
        }
        const max = Number(p.images || (p.image ? 1 : 0));
        if (max > 0 && next.length > max) {
            Studio.toast('warning', p.label + ' takes up to ' + max + (p.mixed ? ' photos and videos' : ' photos') + ' in one post.');
            return;
        }
        s.pick = st.files.filter((x) => next.includes(x));
        if (fromSaved) s.mode = 'same';
        if (s.mode === 'finish' && !hasPhoto(s.pick)) s.mode = 'same';
        renderFinish();
        renderFits();
        renderSteps();
        renderSummary();
    });

    function finHtml(key) {
        const acc = slotAcc(key);
        const p = plat(acc.platform);
        const s = slot(key);
        const f = fitOf(key);
        const list = mediaOf(filesOf(key));
        let html = '';
        if (!f.ok) html += '<div class="sc2-banner warn"><i class="bx bx-error-circle"></i><div>' + esc(p.label + ' ' + f.text) + '.</div></div>';
        if (s.fixed) {
            return html + '<p class="text-dark small">Made in the Post library for ' + esc(p.label) + ': posted as it is.</p>' + asIsHtml(s.fixed);
        }
        // 2026-12-24: photos and videos together: the ones that go to this platform, ticked
        if (st.view === 'files' && isMix(st.files)) html += pickHtml(key);
        if (!list.length) return html;
        const chosen = list.map((m) => m.id);
        if (list.length === 1 && list[0].kind === 'video') {
            const video = list[0];
            const [w, h] = videoRatio(key, video);
            return html + '<div class="sc2-vid"><div class="fr" style="aspect-ratio:' + w + '/' + h + '"><video src="' + esc(video.url) + '"' + (video.thumb ? ' poster="' + esc(video.thumb) + '"' : '') + ' controls playsinline preload="metadata"></video></div>'
                + '<div><p class="text-dark mb-2">Videos are posted as they are; this is how ' + esc(accLabel(key)) + ' shows it (' + w + ':' + h + ').</p>'
                + '<small class="text-secondary d-block">To change its size, open it in the video editor (Create &amp; edit), pick the platform\'s size, and export it.</small></div></div>';
        }
        if (!hasPhoto(chosen) && s.mode !== 'saved') {
            // videos only (an Instagram carousel of videos): nothing to crop
            return html + '<p class="text-dark small mb-2">' + esc(accLabel(key)) + ' gets the videos as they are, in this order.</p>' + asIsHtml(chosen);
        }
        const shapes = SHAPES[acc.platform] || ['ig_portrait', 'ig_square'];
        html += '<div class="sc2-modes"><div class="sc-seg" role="group" aria-label="How the photos go">'
            + '<button type="button" data-mode="same" class="' + (s.mode === 'same' ? 'is-on' : '') + '">As they are</button>'
            + '<button type="button" data-mode="finish" class="' + (s.mode === 'finish' ? 'is-on' : '') + '"><i class="bx bx-crop"></i> Finish for ' + esc(p.label) + '</button>'
            + (s.files ? '<button type="button" data-mode="saved" class="' + (s.mode === 'saved' ? 'is-on' : '') + '">Finished earlier</button>' : '')
            + '</div>';
        if (s.mode === 'finish') {
            const shape = shapeOf(key);
            html += '<div class="sc2-shapes" role="group" aria-label="Shape">' + shapes.map((k) => {
                const z = SIZES[k] || { width: 1, height: 1, label: k };
                const r = z.width / z.height;
                const sw = r >= 1 ? 1.1 : 1.1 * r;
                const sh = r >= 1 ? 1.1 / r : 1.1;
                return '<button type="button" data-shape="' + esc(k) + '" class="' + (k === shape ? 'is-on' : '') + '"><span class="sw" style="width:' + sw.toFixed(2) + 'em;height:' + sh.toFixed(2) + 'em"></span>' + esc(ratioOf(z.width, z.height)) + '</button>';
            }).join('') + '</div>'
                + (picked().filter((k) => k !== key && !slot(k).fixed && hasPhoto(chosenOf(k)) && st.view === 'files').length ? '<button type="button" class="btn btn-sm btn-light" data-copy><i class="bx bx-copy me-1"></i>Same for every platform</button>' : '');
        }
        html += '</div>';
        const mine = chosenOf(key);
        if (s.mode === 'same') {
            html += '<p class="text-dark small mb-2">' + esc(accLabel(key)) + ' gets the ' + (hasVideo(mine) ? 'photos and videos' : 'photos') + ' as they are' + (mine.length > 1 ? ', in this order' : '') + '.</p>' + asIsHtml(mine);
        } else if (s.mode === 'saved') {
            html += '<p class="text-dark small mb-2">Finished for ' + esc(accLabel(key)) + ' when this post was saved. Press "Finish for ' + esc(p.label) + '" to do it again.</p>' + asIsHtml(s.files);
        } else {
            const z = SIZES[s.shape] || { width: 1080, height: 1350 };
            html += '<p class="text-dark small mb-2">Drag a photo to move it in the frame; zoom to crop. Saved at ' + z.width + '×' + z.height + ' as JPEG when you save the post.' + (hasVideo(mine) ? ' The videos go as they are.' : '') + '</p>'
                + '<div class="sc2-crops">' + mediaOf(mine).map((m, i) => {
                    if (m.kind === 'video') {
                        // a video among the photos: posted as it is, in its place
                        return '<div class="sc2-crop is-video"><div class="sc2-crop-stage" style="aspect-ratio:' + z.width + '/' + z.height + '"><video src="' + esc(m.url) + '"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' controls playsinline preload="none"></video><span class="no"><i class="bx bx-play"></i> ' + (i + 1) + '</span></div>'
                            + '<div class="sc2-crop-bar"><small class="text-secondary">Video' + (m.duration ? ' · ' + esc(Studio.time(m.duration)) : '') + ': posted as it is</small></div></div>';
                    }
                    const c = cropOf(s, m.id);
                    const design = m.projectId && designs.has(Number(m.projectId));
                    return '<div class="sc2-crop" data-mid="' + m.id + '"><div class="sc2-crop-stage" style="aspect-ratio:' + z.width + '/' + z.height + '"><canvas data-crop="' + m.id + '" aria-label="Photo ' + (i + 1) + ' in its frame: drag to move"></canvas><span class="no">' + (i + 1) + '</span></div>'
                        + '<div class="sc2-crop-bar"><div class="sc-seg" role="group" aria-label="Fit"><button type="button" data-fit="fill" class="' + (c.fit === 'fill' ? 'is-on' : '') + '">Fill</button><button type="button" data-fit="fit" class="' + (c.fit === 'fit' ? 'is-on' : '') + '">Fit</button></div>'
                        + '<i class="bx bx-zoom-in text-secondary" aria-hidden="true"></i><input type="range" class="form-range" min="1" max="3" step="0.01" value="' + c.zoom + '" data-zoom aria-label="Zoom">'
                        + '<button type="button" class="btn btn-sm btn-light py-0" data-reset title="Back to the middle">Reset</button></div>'
                        + (design ? '<a class="small d-inline-block mt-1" href="' + esc(designUrl(m, s.shape)) + '" target="_blank" rel="noopener" data-design="' + m.id + '"><i class="bx bx-palette me-1"></i>Open in Post designer at this size</a>' : '')
                        + '</div>';
                }).join('') + '</div>';
        }
        return html;
    }

    function designUrl(m, shape) {
        // the designer's Back comes back here (agent D's ?back=); ?size= asks it for this platform's size
        return C.routes.design + '?id=' + encodeURIComponent(m.projectId) + '&size=' + encodeURIComponent(shape || '') + '&back=' + encodeURIComponent('/studio-scheduler');
    }

    function loadImg(m) {
        if (!imgCache.has(m.id)) {
            imgCache.set(m.id, (async () => {
                // through a blob: the picture never taints the canvas, wherever it is stored
                const blob = await Studio.fetchBlob(m.url);
                const img = new Image();
                img.src = URL.createObjectURL(blob);
                await img.decode();
                return img;
            })().catch((e) => {
                imgCache.delete(m.id);
                throw e;
            }));
        }
        return imgCache.get(m.id);
    }

    /** One photo in a W×H frame: c = {fit: fill|fit, zoom 1..3, x, y 0..1}. The same here and for the saved file. */
    function drawCrop(ctx, img, W, H, c) {
        const iw = img.naturalWidth;
        const ih = img.naturalHeight;
        const cover = Math.max(W / iw, H / ih);
        const contain = Math.min(W / iw, H / ih);
        ctx.clearRect(0, 0, W, H);
        if (c.fit === 'fit') {
            ctx.save();
            ctx.filter = 'blur(' + Math.round(Math.max(W, H) / 40) + 'px) brightness(0.7)';
            const bw = iw * cover * 1.12;
            const bh = ih * cover * 1.12;
            ctx.drawImage(img, (W - bw) / 2, (H - bh) / 2, bw, bh);
            ctx.restore();
        }
        const scale = (c.fit === 'fit' ? contain : cover) * c.zoom;
        const dw = iw * scale;
        const dh = ih * scale;
        ctx.drawImage(img, (W - dw) * c.x, (H - dh) * c.y, dw, dh);
    }

    function drawOne(canvas) {
        const key = finTab;
        const s = slot(key);
        const m = media.get(Number(canvas.dataset.crop));
        const z = SIZES[s.shape] || { width: 1080, height: 1350 };
        const W = 540;
        const H = Math.round(W * z.height / z.width);
        if (canvas.width !== W) canvas.width = W;
        if (canvas.height !== H) canvas.height = H;
        const img = canvas._img;
        if (img) drawCrop(canvas.getContext('2d'), img, W, H, cropOf(s, m.id));
    }

    function drawCrops() {
        document.querySelectorAll('#schFin canvas[data-crop]').forEach((cv) => {
            const m = media.get(Number(cv.dataset.crop));
            if (!m) return;
            drawOne(cv);
            loadImg(m).then((img) => {
                cv._img = img;
                drawOne(cv);
            }).catch((e) => Studio.toast('error', 'Could not load ' + m.name + ': ' + e.message));
        });
    }

    $('#schFinTabs').on('click', '[data-tab]', function () {
        finTab = String(this.dataset.tab);
        renderFinish();
    });
    $('#schFin').on('click', '[data-mode]', function () {
        const s = slot(finTab);
        s.mode = this.dataset.mode;
        if (s.mode === 'finish') shapeOf(finTab);
        renderFinish();
        renderSteps();
    });
    $('#schFin').on('click', '[data-shape]', function () {
        slot(finTab).shape = this.dataset.shape;
        renderFinish();
    });
    $('#schFin').on('click', '[data-copy]', function () {
        const s = slot(finTab);
        let n = 0;
        picked().forEach((k) => {
            if (k === finTab || slot(k).fixed || !hasPhoto(chosenOf(k))) return;
            const o = slot(k);
            const shapes = SHAPES[slotAcc(k).platform] || [];
            o.mode = 'finish';
            o.shape = shapes.includes(s.shape) ? s.shape : shapes[0];
            o.crops = JSON.parse(JSON.stringify(s.crops));
            n++;
        });
        Studio.toast('success', 'The same crops for ' + plural(n, 'other platform') + ' (each in its own shape where it takes another).');
        renderFinish();
        renderSteps();
    });
    $('#schFin').on('click', '[data-fit]', function () {
        const id = Number($(this).closest('[data-mid]').data('mid'));
        const c = cropOf(slot(finTab), id);
        c.fit = this.dataset.fit;
        c.zoom = 1;
        c.x = 0.5;
        c.y = 0.5;
        $(this).closest('.sc2-crop').find('[data-zoom]').val(1);
        $(this).siblings().removeClass('is-on');
        $(this).addClass('is-on');
        drawOne($(this).closest('.sc2-crop').find('canvas')[0]);
    });
    $('#schFin').on('input', '[data-zoom]', function () {
        const id = Number($(this).closest('[data-mid]').data('mid'));
        cropOf(slot(finTab), id).zoom = Number(this.value);
        drawOne($(this).closest('.sc2-crop').find('canvas')[0]);
    });
    $('#schFin').on('click', '[data-reset]', function () {
        const id = Number($(this).closest('[data-mid]').data('mid'));
        const s = slot(finTab);
        s.crops[id] = Object.assign(defaultCrop(), { fit: cropOf(s, id).fit });
        $(this).closest('.sc2-crop').find('[data-zoom]').val(1);
        drawOne($(this).closest('.sc2-crop').find('canvas')[0]);
    });
    // drag to move the photo in its frame
    const fin = document.getElementById('schFin');
    fin.addEventListener('pointerdown', (e) => {
        const cv = e.target.closest('canvas[data-crop]');
        if (!cv || !cv._img) return;
        const c = cropOf(slot(finTab), Number(cv.dataset.crop));
        cv.setPointerCapture(e.pointerId);
        cv._drag = { x: e.clientX, y: e.clientY, cx: c.x, cy: c.y };
        e.preventDefault();
    });
    fin.addEventListener('pointermove', (e) => {
        const cv = e.target.closest('canvas[data-crop]');
        if (!cv || !cv._drag) return;
        const s = slot(finTab);
        const c = cropOf(s, Number(cv.dataset.crop));
        const img = cv._img;
        const rect = cv.getBoundingClientRect();
        const k = cv.width / rect.width;
        const W = cv.width;
        const H = cv.height;
        const scale = (c.fit === 'fit' ? Math.min(W / img.naturalWidth, H / img.naturalHeight) : Math.max(W / img.naturalWidth, H / img.naturalHeight)) * c.zoom;
        const roomX = W - img.naturalWidth * scale;
        const roomY = H - img.naturalHeight * scale;
        if (Math.abs(roomX) > 0.5) c.x = Studio.clamp(cv._drag.cx + ((e.clientX - cv._drag.x) * k) / roomX, 0, 1);
        if (Math.abs(roomY) > 0.5) c.y = Studio.clamp(cv._drag.cy + ((e.clientY - cv._drag.y) * k) / roomY, 0, 1);
        drawOne(cv);
    });
    const endDrag = (e) => {
        const cv = e.target.closest && e.target.closest('canvas[data-crop]');
        if (cv) cv._drag = null;
    };
    fin.addEventListener('pointerup', endDrag);
    fin.addEventListener('pointercancel', endDrag);
    fin.addEventListener('dblclick', (e) => {
        const cv = e.target.closest('canvas[data-crop]');
        if (!cv) return;
        const s = slot(finTab);
        const id = Number(cv.dataset.crop);
        s.crops[id] = Object.assign(defaultCrop(), { fit: cropOf(s, id).fit });
        $(cv).closest('.sc2-crop').find('[data-zoom]').val(1);
        drawOne(cv);
    });
    // the Post designer opened at a platform's size: its next export comes back for that platform
    $('#schFin').on('click', '[data-design]', function () {
        const m = media.get(Number(this.dataset.design));
        st.designWait = { key: finTab, mediaId: m.id, projectId: Number(m.projectId), since: Math.max.apply(null, Array.from(media.keys()).concat([0])) };
    });
    window.addEventListener('focus', async () => {
        if (!st || !st.designWait) return;
        const w = st.designWait;
        try {
            const res = await Studio.get(C.routes.library, { kind: 'image', per: 30 });
            const fresh = (res.data || []).filter((m) => m.status === 'ready' && Number(m.projectId) === w.projectId && m.id > w.since).sort((a, b) => b.id - a.id)[0];
            (res.data || []).forEach((m) => { if (m.status === 'ready' && !media.has(m.id)) media.set(m.id, m); });
            if (!fresh || !st || st.designWait !== w) return;
            const s = slot(w.key);
            const base = (s.mode === 'saved' && s.files ? s.files : chosenOf(w.key)).slice();
            const i = base.indexOf(w.mediaId);
            if (i !== -1) base[i] = fresh.id;
            else base.unshift(fresh.id);
            s.files = base;
            s.mode = 'saved';
            st.designWait = null;
            Studio.toast('success', 'The new design is used for ' + accTitle(w.key) + '.');
            if (st.step === 4) renderFinish();
            renderSteps();
        } catch (e) { /* offline for a moment */ }
    });

    /**
     * Draws and saves the photos finished for one account; resolves with the library ids of its
     * files in order (2026-12-24: the videos among them as they are, in their places).
     */
    async function finishSlot(key, say) {
        const s = slot(key);
        const acc = slotAcc(key);
        const z = SIZES[shapeOf(key)];
        const out = [];
        const list = mediaOf(chosenOf(key));
        const photos = list.filter((m) => m.kind === 'image');
        let i = -1;
        for (const m of list) {
            if (m.kind !== 'image') {
                out.push(m.id);
                continue;
            }
            i++;
            const c = cropOf(s, m.id);
            const sig = [m.id, s.shape, c.fit, c.zoom.toFixed(3), c.x.toFixed(4), c.y.toFixed(4)].join('|');
            if (finished.has(sig)) {
                out.push(finished.get(sig));
                continue;
            }
            say('Finishing ' + accTitle(key) + ': photo ' + (i + 1) + ' of ' + photos.length + '…');
            const img = await loadImg(m);
            const cv = document.createElement('canvas');
            cv.width = z.width;
            cv.height = z.height;
            drawCrop(cv.getContext('2d'), img, z.width, z.height, c);
            const blob = await new Promise((r) => cv.toBlob(r, 'image/jpeg', 0.92));
            const name = (String(m.name || 'photo').replace(/\.[a-z0-9]{2,5}$/i, '').slice(0, 120) + ' (' + plat(acc.platform).label + ' ' + ratioOf(z.width, z.height) + ').jpg');
            const row = await Studio.upload(blob, {
                kind: 'image', name, source: 'upload', width: z.width, height: z.height, duration: null,
                thumb: Studio.snapshot(cv, cv.width, cv.height, 480), meta: { presetKey: s.shape },
            });
            media.set(row.id, row);
            finished.set(sig, row.id);
            out.push(row.id);
        }
        return out;
    }

    // ==================================================================
    // Step 5: words
    // ==================================================================

    function optHtml(key, acc, s) {
        const o = s.options || {};
        const id = 'o' + key;
        // a video post's own options (a Reel or a regular video...): one video alone, not one among photos (each part of reels in parts too)
        const video = oneVideo(filesOf(key)) || (partsOn() && !s.fixed);
        const chk = (k, label, def) => '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-opt="' + k + '" id="' + id + k + '"' + ((o[k] === undefined ? def : o[k]) ? ' checked' : '') + '><label class="form-check-label text-dark" for="' + id + k + '">' + label + '</label></div>';
        let h = '';
        if (acc.platform === 'facebook' && video) {
            h += '<div class="btn-group btn-group-sm mb-2" role="group"><input type="radio" class="btn-check" name="' + id + 'as" id="' + id + 'r" value="reel" data-opt="as"' + ((o.as || 'reel') === 'reel' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'r">Reel (up to 90 s)</label>'
                + '<input type="radio" class="btn-check" name="' + id + 'as" id="' + id + 'v" value="video" data-opt="as"' + (o.as === 'video' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'v">Regular video</label></div>';
        } else if (acc.platform === 'instagram' && video) {
            h += chk('shareToFeed', 'Also show the Reel in the main feed', true);
        } else if (acc.platform === 'youtube') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="100" placeholder="Video title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '" aria-label="YouTube title">'
                + '<select class="form-select form-select-sm mb-2" data-opt="privacy" aria-label="Who can see it">' + [['public', 'Public'], ['unlisted', 'Unlisted'], ['private', 'Private']].map(([v, l]) => '<option value="' + v + '"' + ((o.privacy || 'public') === v ? ' selected' : '') + '>' + l + '</option>').join('') + '</select>'
                + chk('madeForKids', 'Made for kids', false) + chk('aiGenerated', 'Contains AI-made or altered realistic content', false)
                + '<div class="form-text">Vertical videos up to 3 minutes show as Shorts.</div>';
        } else if (acc.platform === 'tiktok' && isExt(acc)) {
            // 2026-12-26: posted by the Sharer extension on TikTok Studio's upload page (no TikTok app, so it can be public)
            const who = [['PUBLIC_TO_EVERYONE', 'Everyone'], ['MUTUAL_FOLLOW_FRIENDS', 'Friends'], ['SELF_ONLY', 'Only me']];
            h += '<select class="form-select form-select-sm mb-2" data-opt="privacy" aria-label="Who can watch it">' + who.map(([v, l]) => '<option value="' + v + '"' + ((o.privacy || 'PUBLIC_TO_EVERYONE') === v ? ' selected' : '') + '>Who can watch: ' + l + '</option>').join('') + '</select>'
                + chk('allowComment', 'Allow comments', o.disableComment !== true) + chk('allowDuet', 'Allow Duet', o.disableDuet !== true) + chk('allowStitch', 'Allow Stitch', o.disableStitch !== true)
                + chk('aiGenerated', 'AI-generated content', false)
                + '<div class="form-text">Posted as ' + esc(acc.name) + ' by the DS AXIS Facebook Sharer extension on tiktok.com (version 1.18.0 or newer), in your Chrome signed in to TikTok. One video a post.</div>';
        } else if (acc.platform === 'tiktok') {
            const info = tiktokInfo[acc.id];
            const privacy = info && info.privacy && info.privacy.length ? info.privacy : ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'SELF_ONLY'];
            const labels = { PUBLIC_TO_EVERYONE: 'Everyone', MUTUAL_FOLLOW_FRIENDS: 'Friends', FOLLOWER_OF_CREATOR: 'Followers', SELF_ONLY: 'Only me' };
            h += '<div class="small text-dark mb-2">' + (info ? 'Posting as <b>' + esc(info.nickname || info.username || acc.name) + '</b>' : '<i class="bx bx-loader-alt bx-spin"></i> Asking TikTok what this account may post…') + '</div>'
                + '<div class="btn-group btn-group-sm mb-2" role="group"><input type="radio" class="btn-check" name="' + id + 'mode" id="' + id + 'md" value="direct" data-opt="mode"' + ((o.mode || 'direct') === 'direct' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'md">Post it</label>'
                + '<input type="radio" class="btn-check" name="' + id + 'mode" id="' + id + 'mi" value="inbox" data-opt="mode"' + (o.mode === 'inbox' ? ' checked' : '') + '><label class="btn btn-outline-primary" for="' + id + 'mi">Send to my TikTok drafts</label></div>'
                + '<div class="st-tt-direct"' + (o.mode === 'inbox' ? ' hidden' : '') + '>'
                + '<select class="form-select form-select-sm mb-2" data-opt="privacy" aria-label="Who can see it"><option value="">Who can see it? (choose)</option>' + privacy.map((v) => '<option value="' + v + '"' + (o.privacy === v ? ' selected' : '') + '>' + esc(labels[v] || v) + '</option>').join('') + '</select>'
                + chk('allowComment', 'Allow comments', o.disableComment === false) + chk('allowDuet', 'Allow Duet', o.disableDuet === false) + chk('allowStitch', 'Allow Stitch', o.disableStitch === false)
                + chk('aiGenerated', 'AI-generated content', false)
                + '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" data-opt="consent" id="' + id + 'consent"' + (o.consent ? ' checked' : '') + '><label class="form-check-label text-dark small" for="' + id + 'consent">By posting, I agree to TikTok\'s <a href="https://www.tiktok.com/legal/page/global/music-usage-confirmation/en" target="_blank" rel="noopener">Music Usage Confirmation</a>.</label></div>'
                + (info && info.maxSeconds ? '<div class="form-text">This account can post videos up to ' + Studio.time(info.maxSeconds) + '.</div>' : '')
                + '<div class="form-text">Until TikTok audits the app, it can only post "Only me" videos.</div></div>'
                + '<div class="form-text st-tt-inbox"' + (o.mode === 'inbox' ? '' : ' hidden') + '>TikTok sends it to your inbox; you finish the post in the TikTok app.</div>';
        } else if ((acc.platform === 'linkedin' || acc.platform === 'linkedin_page') && video) {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="150" placeholder="Video title (optional)" value="' + esc(o.title || '') + '" aria-label="Video title">';
        } else if (acc.platform === 'pinterest') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="100" placeholder="Pin title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '" aria-label="Pin title">'
                + '<input class="form-control form-control-sm mb-2" data-opt="link" maxlength="500" placeholder="Link the pin opens (the caption\'s first link, else the website)" value="' + esc(o.link || '') + '" aria-label="Pin link">'
                + '<input class="form-control form-control-sm mb-2" data-opt="alt" maxlength="500" placeholder="Picture description for screen readers (optional)" value="' + esc(o.alt || '') + '" aria-label="Picture description">'
                + '<div class="form-text">The caption is the pin\'s description (500 characters). Tall 2:3 pictures do best.</div>';
        } else if (acc.platform === 'reddit') {
            h += '<input class="form-control form-control-sm mb-2" data-opt="title" maxlength="300" placeholder="Post title (the caption\'s first line if empty)" value="' + esc(o.title || '') + '" aria-label="Reddit title">'
                + '<div class="form-text">Posted by the DS AXIS Facebook Sharer extension, signed in to Reddit in your Chrome. Hashtags are left out; write it the way people talk in that subreddit.</div>';
        } else if (acc.platform === 'fbprofile') {
            h += '<div class="form-text">Posted on your own Facebook profile by the DS AXIS Facebook Sharer extension in your Chrome, at the time you pick.</div>';
        } else if (acc.platform === 'fbgroup') {
            h += '<div class="form-text">Posted in this Facebook group by the DS AXIS Facebook Sharer extension in your Chrome, at the time you pick, as the Facebook profile signed in there (it must be a member). A group that checks new posts shows it once its admins approve it.</div>';
        }
        return h;
    }

    function renderTargets() {
        const keys = picked();
        if (!keys.length) {
            $('#schTargets').html('<div class="text-dark small">No account ticked yet (step 1).</div>');
            return;
        }
        $('#schTargets').html(keys.map((key) => {
            const acc = slotAcc(key);
            const p = plat(acc.platform);
            const s = slot(key);
            const opts = optHtml(key, acc, s);
            const id = 'c' + key;
            return '<div class="sc2-pcap" data-key="' + esc(key) + '"><div class="sc2-pcap-h"><span class="ic" style="background:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i></span>'
                + '<span class="who"><b>' + esc(accTitle(key)) + '</b><small>' + esc(acc.name) + (s.fixed ? ' · from the Post library' : '') + '</small></span>'
                + '<span class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" data-own id="' + id + 'own"' + (s.own ? ' checked' : '') + '><label class="form-check-label small text-dark" for="' + id + 'own">Its own caption</label></span></div>'
                + '<div' + (s.own ? '' : ' hidden') + ' data-capbox><textarea class="form-control form-control-sm mt-2" data-cap data-textstyle rows="4" placeholder="Caption for ' + esc(accLabel(key)) + ' only" aria-label="Caption for ' + esc(accTitle(key)) + '">' + esc(s.caption || '') + '</textarea>'
                + '<small class="st-count" data-n></small></div>'
                + (opts ? '<div class="opts">' + opts + '</div>' : '') + '</div>';
        }).join(''));
        keys.forEach(countOwn);
        keys.map(slotAcc).filter((a) => a.platform === 'tiktok' && !isExt(a) && tiktokInfo[a.id] === undefined).forEach(loadTiktok);
    }

    function countOwn(key) {
        const box = $('#schTargets [data-key="' + key + '"]');
        const s = slot(key);
        const max = plat(slotAcc(key).platform).captionMax || 2200;
        const n = Array.from(s.caption || '').length;
        box.find('[data-n]').text(n + ' / ' + max).toggleClass('over', n > max);
    }

    function loadTiktok(acc) {
        tiktokInfo[acc.id] = null;
        Studio.get(C.routes.tiktok, { account: acc.id }).then((res) => {
            tiktokInfo[acc.id] = res.data;
            if (st && st.step === 5) renderTargets();
        }).catch((e) => {
            tiktokInfo[acc.id] = { privacy: [], nickname: acc.name, error: e.message };
            Studio.toast('warning', e.message, 'TikTok');
            if (st && st.step === 5) renderTargets();
        });
    }

    $('#schTargets').on('change input', '[data-opt], [data-own], [data-cap]', function () {
        const box = $(this).closest('[data-key]');
        const key = String(box.data('key'));
        const s = slot(key);
        if (this.hasAttribute('data-own')) {
            s.own = this.checked;
            if (s.own && !s.caption) s.caption = String($('#schCaption').val() || '');
            box.find('[data-capbox]').prop('hidden', !this.checked);
            box.find('[data-cap]').val(s.caption);
            countOwn(key);
        } else if (this.hasAttribute('data-cap')) {
            s.caption = this.value;
            countOwn(key);
        } else {
            const k = this.getAttribute('data-opt');
            if (this.type === 'radio') {
                if (this.checked) s.options[k] = this.value;
                if (k === 'mode') {
                    box.find('.st-tt-direct').prop('hidden', this.value === 'inbox');
                    box.find('.st-tt-inbox').prop('hidden', this.value !== 'inbox');
                }
            } else if (this.type === 'checkbox') {
                if (k === 'allowComment') s.options.disableComment = !this.checked;
                else if (k === 'allowDuet') s.options.disableDuet = !this.checked;
                else if (k === 'allowStitch') s.options.disableStitch = !this.checked;
                else s.options[k] = this.checked;
            } else {
                s.options[k] = this.value;
            }
        }
        renderCount();
    });

    function renderCount() {
        const n = Array.from($('#schCaption').val() || '').length;
        const limits = picked().filter((k) => !slot(k).own).map((k) => ({ name: accLabel(k), max: plat(slotAcc(k).platform).captionMax || 2200 }));
        const tight = limits.sort((x, y) => x.max - y.max)[0];
        $('#schCount').text(n + ' characters' + (tight ? ' · ' + tight.name + ' takes up to ' + tight.max : '')).toggleClass('over', !!tight && n > tight.max);
        // 2026-12-18: a link in the words of a post with nothing else shows no card: offer a link post
        $('#schLinkTip').prop('hidden', !(st && !st.lib && st.view !== 'link' && !st.files.length && captionUrl()));
        renderSteps();
        renderSummary();
    }
    /** The first web address in the main caption. */
    function captionUrl() {
        const m = String($('#schCaption').val() || '').match(/https?:\/\/[^\s<>"']+/i);
        return m ? m[0].replace(/[).,!?;:]+$/, '') : '';
    }
    $('#schLinkTipGo').on('click', async () => {
        const url = captionUrl();
        if (!url) return;
        $('#schLinkUrl').val(url);
        const got = await getLink(url);
        if (got) {
            renderCount();
            Studio.toast('success', 'A link post now: each platform shows its card (step 3).');
        }
    });
    $('#schCaption').on('input', renderCount);

    function creditsOf() {
        const out = [];
        mediaOf(st ? st.files : []).forEach((m) => (m.credits || []).forEach((c) => { if (!out.includes(c)) out.push(c); }));
        return out;
    }
    $('#schTags').on('click', () => {
        const b = brandOf(pickedBrands()[0] || st.preBrand);
        if (!b || !b.hashtags) return Studio.toast('info', 'Add the company\'s usual hashtags in Settings first.');
        const cap = String($('#schCaption').val() || '').trim();
        $('#schCaption').val(cap + (cap ? '\n\n' : '') + b.hashtags).trigger('input');
    });
    $('#schCredits').on('click', () => {
        const credits = creditsOf();
        if (!credits.length) return;
        const cap = String($('#schCaption').val() || '').trim();
        $('#schCaption').val(cap + (cap ? '\n\n' : '') + '🎵 ' + credits.join('\n🎵 ')).trigger('input');
    });

    // Write with AI: the prompt stays in its own box; the result comes in another, to change and use
    function renderAiFor() {
        $('#schCredits').prop('hidden', !creditsOf().length);
        const keys = picked();
        const keep = $('#schAiFor').val();
        $('#schAiFor').html('<option value="">Put it in the main caption</option>' + keys.map((k) => '<option value="' + esc(k) + '">Only ' + esc(accTitle(k)) + '</option>').join(''));
        if (keep && keys.includes(keep)) $('#schAiFor').val(keep);
        const brands = pickedBrands();
        const keepB = Number($('#schAiBrand').val());
        $('#schAiBrand').html(brands.map((id) => '<option value="' + id + '">In ' + esc((brandOf(id) || {}).name || '') + '\'s voice</option>').join('')).prop('hidden', brands.length < 2);
        if (keepB && brands.includes(keepB)) $('#schAiBrand').val(keepB);
        // the "Look at it first" choice, when the post carries a photo or video
        const lf = lookFiles();
        const vid = lf.some((m) => m.kind === 'video');
        $('#schAiLookWrap').prop('hidden', !lf.length);
        $('#schAiLookWhat').text(vid ? 'Look at the video first: what it shows and what is said' : 'Look at the ' + (lf.length > 1 ? 'photos' : 'photo') + ' first');
        $('#schAiLookHint').text(vid ? 'The AI watches it and listens to it, then writes from that, with your words above as the instructions. Takes a little longer.' : 'The AI writes from what ' + (lf.length > 1 ? 'they show' : 'it shows') + ', with your words above as the instructions.');
    }

    // ------------------------------------------------------------------
    // Look at the photo or video first (2026-12-24, the user: "have a checkbox to analyze the content
    // (image or video) + the prompt to create a better writeup output"). The browser takes out a few
    // frames of the video and the photos (small JPEGs) and the video's sound (16 kHz mono WAV in pieces
    // of 90 s, its first 6 minutes); the server writes the sound down and the AI looks (StudioLook).
    // What it saw is kept per set of files, so Write again does not look again.
    // ------------------------------------------------------------------
    const LOOK = { frames: 6, photoPx: 1024, framePx: 768, piece: 90, maxSound: 360, rate: 16000, maxBytes: 250 * 1024 * 1024 };
    const seenCache = new Map();

    /** The files the AI looks at: the account's being written for, else the post's; one video and a few photos. */
    function lookFiles() {
        const forKey = $('#schAiFor').val();
        let ids = forKey ? filesOf(forKey) : (st.view === 'files' ? st.files : []);
        if (!ids.length && !forKey) {
            for (const k of picked()) {
                if (filesOf(k).length) { ids = filesOf(k); break; }
            }
        }
        const list = mediaOf(ids).filter((m) => m.kind === 'image' || m.kind === 'video');
        const video = list.find((m) => m.kind === 'video');
        return (video ? [video] : []).concat(list.filter((m) => m.kind === 'image').slice(0, video ? 2 : 4));
    }
    const fileUrl = (m) => C.routes.mediaFile + '?id=' + Number(m.id);
    function toJpeg(src, w, h, max) {
        const k = Math.min(1, max / Math.max(w || 1, h || 1));
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round((w || 1) * k));
        c.height = Math.max(1, Math.round((h || 1) * k));
        c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
        return c.toDataURL('image/jpeg', 0.8);
    }
    function photoFrame(url) {
        return new Promise((resolve) => {
            const img = new Image();
            img.onload = () => {
                try { resolve(toJpeg(img, img.naturalWidth, img.naturalHeight, LOOK.photoPx)); } catch (e) { resolve(null); }
            };
            img.onerror = () => resolve(null);
            img.src = url;
        });
    }
    /** `count` frames spread over the video (its own length, else the one the server knows). */
    function videoFrames(url, known) {
        return new Promise((resolve) => {
            const v = document.createElement('video');
            v.muted = true;
            v.preload = 'auto';
            v.playsInline = true;
            const out = [];
            let times = [];
            let i = 0;
            let over = false;
            const done = () => {
                if (over) return;
                over = true;
                clearTimeout(timer);
                v.removeAttribute('src');
                v.load();
                resolve(out);
            };
            const timer = setTimeout(done, 60000);
            const next = () => {
                if (i >= times.length) { done(); return; }
                v.currentTime = times[i];
            };
            v.addEventListener('loadedmetadata', () => {
                const d = isFinite(v.duration) && v.duration > 0 ? v.duration : Number(known) || 0;
                times = d > 0 ? Array.from({ length: LOOK.frames }, (_, k) => Math.max(0.05, Math.min(d - 0.1, (k + 0.5) * d / LOOK.frames))) : [0.05];
                next();
            });
            v.addEventListener('seeked', () => {
                try { out.push({ at: v.currentTime, data: toJpeg(v, v.videoWidth, v.videoHeight, LOOK.framePx) }); } catch (e) { /* not drawable */ }
                i++;
                next();
            });
            v.addEventListener('error', done);
            v.src = url;
        });
    }
    /** The video's sound as one channel at 16 kHz: {data, rate, total}. Read in pieces (Studio.fetchBlob): one long answer from the bucket can be cut off. */
    async function videoSound(url, say) {
        const blob = await Studio.fetchBlob(url, (f) => { if (f < 1) say('Reading the video… ' + Math.round(f * 100) + '%'); });
        const buf = await new OfflineAudioContext(1, 1, LOOK.rate).decodeAudioData(await blob.arrayBuffer());
        const n = Math.min(buf.length, Math.round(LOOK.maxSound * buf.sampleRate));
        const mono = new Float32Array(n);
        for (let c = 0; c < buf.numberOfChannels; c++) {
            const d = buf.getChannelData(c);
            for (let j = 0; j < n; j++) mono[j] += d[j] / buf.numberOfChannels;
        }
        return { data: mono, rate: buf.sampleRate, total: buf.duration };
    }
    function wavOf(samples, rate) {
        const b = new ArrayBuffer(44 + samples.length * 2);
        const v = new DataView(b);
        const put = (o, t) => { for (let j = 0; j < t.length; j++) v.setUint8(o + j, t.charCodeAt(j)); };
        put(0, 'RIFF'); v.setUint32(4, 36 + samples.length * 2, true); put(8, 'WAVE'); put(12, 'fmt ');
        v.setUint32(16, 16, true); v.setUint16(20, 1, true); v.setUint16(22, 1, true); v.setUint32(24, rate, true);
        v.setUint32(28, rate * 2, true); v.setUint16(32, 2, true); v.setUint16(34, 16, true); put(36, 'data'); v.setUint32(40, samples.length * 2, true);
        for (let j = 0; j < samples.length; j++) {
            const x = Math.max(-1, Math.min(1, samples[j]));
            v.setInt16(44 + j * 2, x < 0 ? x * 0x8000 : x * 0x7fff, true);
        }
        return new Blob([b], { type: 'audio/wav' });
    }
    const loudness = (a) => {
        let sum = 0;
        let n = 0;
        for (let j = 0; j < a.length; j += 4) { sum += a[j] * a[j]; n++; }
        return Math.sqrt(sum / Math.max(1, n));
    };
    /** What is said in the video (null: not heard), written down piece by piece on the server. */
    async function hearVideo(m, say, notes) {
        if (Number(m.size) > LOOK.maxBytes) {
            notes.push('The video is too big to listen to here, so the AI looked at its pictures only.');
            return null;
        }
        say('Listening to the video…');
        let sound;
        try {
            sound = await videoSound(fileUrl(m), say);
        } catch (e) {
            notes.push('Its sound could not be read (a video with no sound?), so the AI looked at its pictures only.');
            return null;
        }
        if (sound.total > LOOK.maxSound + 1) notes.push('Only its first ' + (LOOK.maxSound / 60) + ' minutes were listened to.');
        const size = LOOK.piece * sound.rate;
        const count = Math.ceil(sound.data.length / size);
        const parts = [];
        let tried = 0;
        let failed = 0;
        for (let j = 0; j < count; j++) {
            const piece = sound.data.subarray(j * size, (j + 1) * size);
            if (loudness(piece) < 0.004) continue; // silence
            tried++;
            say(count > 1 ? 'Listening… ' + (j + 1) + ' of ' + count : 'Listening to the video…');
            try {
                const res = await Studio.api('POST', C.routes.aiHear + '?mediaId=' + Number(m.id), wavOf(piece, sound.rate));
                if (res.data && res.data.said) parts.push(res.data.said);
            } catch (e) {
                if (e.data && e.data.code === 'no_hearer') {
                    notes.push(e.message);
                    return null;
                }
                failed++;
                if (failed === 1) notes.push('Some of its sound could not be written down: ' + e.message);
            }
        }
        return tried && failed === tried ? null : parts.join(' ');
    }
    /** {seen, notes}: what the AI saw (and heard) in these files. */
    async function seeFiles(files, about, say) {
        const key = files.map((m) => m.id).join(',');
        if (seenCache.has(key)) return seenCache.get(key);
        const frames = [];
        const notes = [];
        let heard = null;
        for (const m of files) {
            if (m.kind === 'image') {
                say('Looking at the photos…');
                const data = await photoFrame(fileUrl(m));
                if (data) frames.push({ mediaId: m.id, at: null, data });
            } else {
                say('Watching the video…');
                (await videoFrames(fileUrl(m), m.duration)).forEach((f) => frames.push({ mediaId: m.id, at: Math.round(f.at * 10) / 10, data: f.data }));
                heard = await hearVideo(m, say, notes);
            }
        }
        say('The AI is looking at it…');
        const res = await Studio.api('POST', C.routes.aiLook, { mediaIds: files.map((m) => m.id), frames, heard, about: about.slice(0, 1500) });
        const out = { seen: String(res.data.seen || ''), notes };
        seenCache.set(key, out);
        return out;
    }
    function showSeen(out) {
        $('#schAiSeen').prop('hidden', !out);
        if (!out) return;
        $('#schAiSeenText').html(esc(out.seen) + out.notes.map((n) => '<small class="note"><i class="bx bx-info-circle me-1"></i>' + esc(n) + '</small>').join(''));
    }
    try {
        $('#schAiLook').prop('checked', localStorage.getItem('studio.ai.look') === '1');
    } catch (e) { /* private mode */ }
    $('#schAiLook').on('change', function () {
        try {
            localStorage.setItem('studio.ai.look', this.checked ? '1' : '0');
        } catch (e) { /* private mode */ }
    });
    $('#schAiFor').on('change', renderAiFor);

    // the emoji choice stays from one post to the next
    try {
        const e = localStorage.getItem('studio.ai.emoji');
        if (['some', 'many', 'none'].includes(e)) $('#schAiEmoji').val(e);
    } catch (e) { /* private mode */ }
    $('#schAiEmoji').on('change', function () {
        try {
            localStorage.setItem('studio.ai.emoji', this.value);
        } catch (e) { /* private mode */ }
    });

    async function writeAi() {
        let about = String($('#schAiPrompt').val() || '').trim();
        const first = mediaOf(st.files)[0];
        // a link post: the AI is told what the link is (and writes about it when nothing else is said)
        if (st.view === 'link' && st.link) {
            const l = st.link;
            const what = 'Shared link: ' + String(l.title || l.url).slice(0, 200) + (l.description ? ' (' + String(l.description).slice(0, 300) + ')' : '') + (l.kind === 'youtube' ? ' [a YouTube video]' : '') + '. The link is attached to the post and shows its own preview card, so do not write the address.';
            about = about ? what + '\n\n' + about : 'Write a post that shares this link and makes people want to open it. ' + what;
        }
        const look = $('#schAiLook').prop('checked') && !$('#schAiLookWrap').prop('hidden') ? lookFiles() : [];
        if (!about && !first && !look.length) {
            Studio.toast('warning', 'Say in a few words what the post is about.');
            $('#schAiPrompt').trigger('focus');
            return;
        }
        const brandId = Number($('#schAiBrand').val()) || pickedBrands()[0] || st.preBrand || null;
        const forKey = $('#schAiFor').val();
        const all = Array.from(new Set(picked().map((k) => slotAcc(k).platform)));
        // One account: written for its platform. The main caption: written LONG for the platforms that take long
        // words; one asked for together with Pinterest (500) or X (280) came out as short as the strictest one.
        // Those get their own shorter caption when the long one is used (shortCaptions below).
        const roomy = all.filter((p) => (plat(p).captionMax || 2200) >= 1000);
        const platforms = forKey ? [slotAcc(forKey).platform] : (roomy.length ? roomy : all);
        const btns = $('#schAiGo, #schAiAgain, #schAiLookAgain').prop('disabled', true);
        const goHtml = $('#schAiGo').html();
        const say = (t) => $('#schAiGo').html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(t));
        let seen = null;
        if (look.length) {
            try {
                seen = await seeFiles(look, String($('#schAiPrompt').val() || '').trim(), say);
            } catch (e) {
                Studio.toast('warning', 'The AI could not look at the file (' + e.message + '). It writes from your words.', 'Not looked at');
            }
        }
        if (!about && !first && !seen) {
            btns.prop('disabled', false);
            $('#schAiGo').html(goHtml);
            return;
        }
        lastAi = { about: about.slice(0, 1500), mediaId: first ? first.id : null, brandId, emoji: $('#schAiEmoji').val() || 'some', seen: seen ? seen.seen : null };
        say('Writing…');
        try {
            const res = await Studio.api('POST', C.routes.aiText, Object.assign({ kind: 'caption', platforms }, lastAi));
            $('#schAiResult').val(res.data.caption || '');
            $('#schAiOut').prop('hidden', false);
            showSeen(seen);
            renderAiFor();
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        } finally {
            btns.prop('disabled', false);
            $('#schAiGo').html(goHtml);
        }
    }
    $('#schAiGo, #schAiAgain').on('click', writeAi);
    $('#schAiLookAgain').on('click', () => {
        seenCache.delete(lookFiles().map((m) => m.id).join(','));
        $('#schAiLook').prop('checked', true);
        writeAi();
    });
    $('#schAiUse').on('click', () => {
        const text = String($('#schAiResult').val() || '').trim();
        if (!text) return;
        const key = $('#schAiFor').val();
        if (key) {
            const s = slot(key);
            s.own = true;
            s.caption = text;
            renderTargets();
            Studio.toast('success', 'Put in ' + accTitle(key) + '\'s own caption.');
        } else {
            $('#schCaption').val(text).trigger('input');
            Studio.toast('success', 'Put in the main caption.');
            shortCaptions(text);
        }
        renderCount();
    });

    /** What the last "Write with AI" was asked, so short-limit platforms can get their own words from it. */
    let lastAi = null;

    /**
     * After a long main caption is used: every picked account whose platform takes fewer characters
     * (Pinterest 500, X 280) and has no caption of its own gets its own shorter one, written by the AI.
     */
    async function shortCaptions(text) {
        if (!lastAi) return;
        const n = Array.from(text).length;
        const keys = picked().filter((k) => !slot(k).own && n > (plat(slotAcc(k).platform).captionMax || 2200));
        const byPlatform = new Map();
        keys.forEach((k) => {
            const p = slotAcc(k).platform;
            if (!byPlatform.has(p)) byPlatform.set(p, []);
            byPlatform.get(p).push(k);
        });
        for (const [p, ks] of byPlatform) {
            try {
                const res = await Studio.api('POST', C.routes.aiText, Object.assign({ kind: 'caption', platforms: [p] }, lastAi));
                const words = String((res.data && res.data.caption) || '').trim();
                if (!words) continue;
                ks.forEach((k) => {
                    const s = slot(k);
                    if (s.own) return; // typed in by hand meanwhile
                    s.own = true;
                    s.caption = words;
                });
                renderTargets();
                renderCount();
                Studio.toast('info', plat(p).label + ' takes at most ' + (plat(p).captionMax || 0) + ' characters, so it got its own shorter caption.');
            } catch (e) {
                Studio.toast('warning', plat(p).label + ' needs a shorter caption (at most ' + (plat(p).captionMax || 0) + ' characters): ' + e.message);
            }
        }
    }

    // ==================================================================
    // Step 6: when
    // ==================================================================

    /** The AI choice on: 'time' (Best time), 'day' (Best day & time), 'priority' (Priority) or null. */
    function aiMode(when) {
        when = when || $('input[name="schWhen"]:checked').val();
        return when === 'autoday' ? 'day' : when === 'auto' ? 'time' : when === 'priority' ? 'priority' : null;
    }
    function picksOf(mode) {
        return mode === 'day' ? st.dayPicks : mode === 'priority' ? st.prioPicks : st.picks;
    }
    /** Priority: one account id per ticked place (an account ticked twice, for a picture and a reel, takes two times). */
    function prioIds() {
        return picked().map((k) => slotAcc(k).id);
    }
    function prioSig() {
        return prioIds().slice().sort((a, b) => a - b).join(',');
    }
    /** Priority: the time of this ticked place ({at, text}), or null before the AI has worked it out. */
    function prioAt(k) {
        const acc = slotAcc(k);
        const x = st.prioPicks[acc.id];
        if (!x || st.prioSig !== prioSig()) return null;
        const i = Math.max(0, picked().filter((j) => slotAcc(j).id === acc.id).indexOf(k));
        return (x.times || [])[i] || { at: x.at, text: x.text };
    }
    /** How many ticked places go to this account (a picture and a reel on one account are two posts, so two times). */
    function slotsOn(accId) {
        return picked().filter((j) => slotAcc(j).id === accId).length;
    }
    /**
     * Best time / Best day (2026-12-18): the time of this ticked place ({at, text}), or null before the AI picked it.
     * An account ticked twice has a time for each (the server keeps them apart).
     */
    function slotTime(k, mode) {
        if (mode === 'priority') return prioAt(k);
        const acc = slotAcc(k);
        const x = picksOf(mode)[acc.id];
        if (!x) return null;
        const i = Math.max(0, picked().filter((j) => slotAcc(j).id === acc.id).indexOf(k));
        return (x.times || [])[i] || { at: x.at, text: x.text };
    }
    /** Every ticked place has its AI time. */
    function picksReady(mode) {
        if (mode === 'priority') return st.prioSig === prioSig() && picked().every((k) => st.prioPicks[slotAcc(k).id]);
        return picked().every((k) => {
            const x = picksOf(mode)[slotAcc(k).id];
            return x && (x.times || [x]).length >= slotsOn(slotAcc(k).id);
        });
    }

    function renderWhen() {
        const mode = aiMode();
        $('#schAtRow').prop('hidden', $('input[name="schWhen"]:checked').val() !== 'later');
        $('#schAutoRow').prop('hidden', !mode);
        if (mode) {
            const clear = ' It keeps clear of what is already on the calendar (posts on the same account or profile, the company\'s other posts, busy days), and Pick again gives a different time.';
            $('#schAutoHow').text(mode === 'day'
                ? 'The AI looks at when each account\'s past posts did best and picks the best day of the coming week for each, at its best hour, even when that day is a few days away.' + clear
                : mode === 'priority'
                    ? 'Priority: on each account this post takes the nearest time the AI picks (not right away), and the AI-picked posts waiting after it each move back one time to make room. Posts at a time you set never move.'
                    : 'The AI looks at when each account\'s past posts did best and picks the soonest good time for each.' + clear);
            $('#schAutoAfter').text(mode === 'priority'
                ? 'A priority post keeps its time; the posts it moved back can still move to better times later (never within two hours of going out).'
                : 'After posts go out, the times of posts still waiting can move to better ones (never into the past, never within two hours of going out).');
            if (!picksReady(mode)) fetchPicks(mode);
            else renderPicks();
        }
        renderReview();
    }
    $('input[name="schWhen"]').on('change', () => {
        if (!st) return;
        renderWhen();
        renderSteps();
        renderSummary();
    });
    $('#schAt').on('change input', () => {
        if (!st) return;
        renderReview();
        renderSteps();
        renderSummary();
    });

    let pickSeq = 0;
    async function fetchPicks(mode) {
        mode = mode || aiMode() || 'time';
        const ids = Array.from(new Set(picked().map((k) => slotAcc(k).id)));
        if (!ids.length) {
            $('#schPicks').html('<div class="text-dark small">Tick the accounts first (step 1).</div>');
            return;
        }
        const seq = ++pickSeq;
        $('#schPickNote').html('<i class="bx bx-loader-alt bx-spin"></i> ' + (mode === 'day' ? 'Picking the best days and times…' : mode === 'priority' ? 'Finding the nearest AI time and what moves for it…' : 'Picking the best times…'));
        try {
            if (mode === 'priority') {
                // the whole set at once: an account ticked twice takes two times, and the post being edited keeps its own
                const sig = prioSig();
                const res = await Studio.api('POST', C.routes.bestTime, { accountIds: prioIds(), mode, groupKey: st.groupKey, id: st.groupKey ? null : st.editId });
                if (!st) return;
                if (sig === prioSig()) {
                    st.prioPicks = res.data.picks || {};
                    st.prioSig = sig;
                }
            } else {
                // one id per ticked place (an account ticked twice gets two times), the post being edited
                // left out of what is in the way, and the times "Pick again" already showed not given again
                const avoid = {};
                const offered = st.offered[mode] || {};
                ids.forEach((id) => { if ((offered[id] || []).length) avoid[id] = offered[id].slice(-40); });
                const res = await Studio.api('POST', C.routes.bestTime, { accountIds: prioIds(), mode, avoid, groupKey: st.groupKey, id: st.groupKey ? null : st.editId });
                if (!st) return;
                Object.assign(picksOf(mode), res.data.picks || {}); // kept even when the other choice was clicked meanwhile
            }
            if (seq !== pickSeq) return;
            $('#schPickNote').text('');
        } catch (e) {
            if (seq !== pickSeq) return;
            $('#schPickNote').html('<span class="text-danger">' + esc(e.message) + '</span>');
        }
        renderPicks();
        renderReview();
        renderSummary();
    }
    $('#schPickAgain').on('click', () => {
        const mode = aiMode() || 'time';
        if (mode === 'priority') st.prioSig = null;
        else {
            // 2026-12-18 (the user: "i tried to repick but still doing that"): what was shown is not offered again
            const offered = st.offered[mode] = st.offered[mode] || {};
            picked().forEach((k) => {
                const id = slotAcc(k).id;
                const x = picksOf(mode)[id];
                if (x) (x.times || [x]).forEach((t) => { if (t && t.at && !(offered[id] = offered[id] || []).includes(t.at)) offered[id].push(t.at); });
                delete picksOf(mode)[id];
            });
        }
        fetchPicks(mode);
    });
    function renderPicks() {
        const mode = aiMode();
        const bag = picksOf(mode);
        const shown = {};
        $('#schPicks').html(picked().map((k) => {
            const acc = slotAcc(k);
            const p = plat(acc.platform);
            const x = mode === 'priority' && st.prioSig !== prioSig() ? null : bag[acc.id];
            const at = slotTime(k, mode);
            let more = '';
            // 2026-12-18: what the pick kept clear of (a post already there, a time offered before), once for each account
            if (mode !== 'priority' && x && x.avoided && !shown[acc.id]) {
                shown[acc.id] = true;
                more += '<small class="sc2-avoided"><i class="bx bx-calendar-x me-1" aria-hidden="true"></i>' + esc(x.avoided) + '</small>';
            }
            if (mode === 'priority' && x && !shown[acc.id]) {
                shown[acc.id] = true; // what moves is shown once for each account
                if (x.kept) more += '<small class="text-dark"><i class="bx bx-flag me-1"></i>It keeps its priority time; nothing moves again.</small>';
                if (x.moves && x.moves.length) {
                    more += '<ul class="sc2-moves" aria-label="Posts that move back">' + x.moves.slice(0, 3).map((m) => '<li><i class="bx bx-right-arrow-alt"></i> "' + esc(m.title) + '": ' + esc(m.from) + ' → <b class="text-dark">' + esc(m.to) + '</b></li>').join('')
                        + (x.moves.length > 3 ? '<li>and ' + plural(x.moves.length - 3, 'more post') + ' move back one time each</li>' : '') + '</ul>';
                }
            }
            return '<div class="sc2-pick"><span class="ic" style="background:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i></span>'
                + '<div><b>' + esc(accTitle(k)) + '</b><small>' + esc(x ? x.reason || 'Picked from when its posts do best.' : 'Not picked yet.') + '</small>'
                + (x && x.warn ? '<small class="text-danger">' + esc(x.warn) + '</small>' : '') + more + '</div>'
                + '<span class="t">' + esc(at ? at.text || niceTime(at.at) : '…') + '</span></div>';
        }).join(''));
    }

    function whenText(k) {
        const when = $('input[name="schWhen"]:checked').val();
        if (when === 'now') return 'right away';
        if (when === 'draft') return 'kept as a draft';
        if (aiMode(when) === 'priority') {
            const x = prioAt(k);
            return x ? (x.text || niceTime(x.at)) + ' (priority)' : 'at the nearest AI time (priority)';
        }
        if (aiMode(when)) {
            const x = slotTime(k, aiMode(when));
            return x ? (x.text || niceTime(x.at)) + ' (AI)' : aiMode(when) === 'day' ? 'on the AI\'s best day and time' : 'at the AI\'s best time';
        }
        return niceTime($('#schAt').val()) || 'pick a time';
    }
    function renderReview() {
        const keys = picked();
        if (!keys.length) {
            $('#schReview').html('');
            return;
        }
        const byBrand = {};
        keys.forEach((k) => (byBrand[slotAcc(k).brandId] = byBrand[slotAcc(k).brandId] || []).push(k));
        $('#schReview').html('<div class="sc2-sub mt-0">What happens</div><ul class="mb-0 ps-3">' + Object.keys(byBrand).map((b) => '<li><b class="text-dark">' + esc((brandOf(b) || {}).name || '') + ':</b> '
            + byBrand[b].map((k) => {
                const list = mediaOf(filesOf(k));
                const what = !list.length ? (st.view === 'link' && !slot(k).fixed ? 'the link\'s card' : 'text only') : partsOn() ? plural(list.length, 'part') : oneVideo(list.map((m) => m.id)) ? 'video' : filesWords(list.map((m) => m.id));
                return esc(accLabel(k)) + ' (' + esc(what) + ', ' + esc(whenText(k)) + (partsOn() ? ' for Part 1' : '') + ')';
            }).join('; ') + '</li>').join('') + '</ul>'
            // 2026-12-26: reels in parts: when the rest go
            + (partsOn() ? '<div class="sc2-banner mt-2"><i class="bx bx-layer"></i><div>' + st.files.length + ' posts, one per video: Part 1 ' + esc(whenText(keys[0])) + ', then one every ' + esc(gapText(st.parts.every))
                + ' after it on each account (Part ' + st.files.length + ' ' + esc(spanText(st.parts.every * (st.files.length - 1))) + ' after Part 1). Their times stay as they are, so the parts keep their order.</div></div>' : ''));
    }

    // ==================================================================
    // The footer, saving
    // ==================================================================

    function renderSummary() {
        if (!st) return;
        const keys = picked();
        const when = $('input[name="schWhen"]:checked').val();
        const list = mediaOf(st.files);
        const parts = [];
        parts.push(partsOn() ? '<i class="bx bx-layer"></i> ' + list.length + ' reels in parts, one every ' + esc(gapText(st.parts.every))
            : list.length ? '<i class="bx ' + (oneVideo(st.files) ? 'bx-video' : isMix(st.files) ? 'bx-images' : 'bx-image') + '"></i> ' + (oneVideo(st.files) ? 'Video' : esc(filesWords(st.files))) : st.lib ? '<i class="bx bx-library"></i> Post library files'
            : st.view === 'link' ? '<i class="bx bx-link"></i> ' + (st.link ? 'Link: ' + esc(st.link.site || hostOf(st.link.url)) : 'Link (not added yet)') : '<i class="bx bx-text"></i> Text only');
        if (st.custom) parts.push('<i class="bx bx-pen"></i> Custom');
        const nb = pickedBrands().length;
        parts.push(keys.length ? '<i class="bx bx-share-alt"></i> ' + plural(keys.length, 'account') + (nb > 1 ? ' in ' + nb + ' companies' : '') : '<span class="text-secondary">No account ticked</span>');
        if (when === 'later') parts.push('<i class="bx bx-time-five"></i> ' + esc(niceTime($('#schAt').val()) || 'pick a time'));
        else if (when === 'auto') parts.push('<i class="bx bx-bot"></i> best times');
        else if (when === 'autoday') parts.push('<i class="bx bx-calendar-star"></i> best days and times');
        else if (when === 'priority') parts.push('<i class="bx bx-flag"></i> priority, nearest AI time');
        else if (when === 'now') parts.push('<i class="bx bx-send"></i> right away');
        else parts.push('<i class="bx bx-save"></i> kept as a draft');
        $('#schSum').html(parts.join('<span class="dot">·</span>'));
        if (!$('#schSave').prop('disabled')) $('#schSave').html(saveLabel());
        renderDraftBtn();
    }
    /** "Save to drafts" (2026-12-18): a new post, a draft again, or a scheduled post taken off the calendar. Not when a company's post already went out. */
    function renderDraftBtn() {
        const $b = $('#schDraft');
        $b.prop('hidden', !!(st && st.locked.length));
        if ($b.prop('disabled')) return;
        $b.find('span').text(!st || !(st.groupKey || st.editId) ? 'Save to drafts' : st.wasDraft ? 'Save draft' : 'Move to drafts');
    }
    function saveLabel() {
        const when = $('input[name="schWhen"]:checked').val();
        if (st && partsOn() && when !== 'draft') return when === 'now' ? '<i class="bx bx-send me-1"></i>Post Part 1 now (' + st.files.length + ' parts)' : '<i class="bx bx-calendar-check me-1"></i>Schedule ' + st.files.length + ' parts';
        if (when === 'now') return '<i class="bx bx-send me-1"></i>Post now';
        if (when === 'draft') return '<i class="bx bx-save me-1"></i>Save draft';
        // a draft opened again is still to be scheduled: "Schedule", not "Save changes"
        return '<i class="bx bx-calendar-check me-1"></i>' + (st && (st.groupKey || st.editId) && !st.wasDraft ? 'Save changes' : 'Schedule');
    }

    $('#schSave').on('click', function () { save(false, $(this)); });
    // 2026-12-18 (the user: "add a feature to save a post to drafts in the new post and have a module to go
    // back to those"): kept as it is, at any step, finished or not; Studio > Drafts lists it
    $('#schDraft').on('click', async function () {
        if (st && (st.groupKey || st.editId) && !st.wasDraft && !(await Studio.confirm('It comes off the calendar and nothing of it goes out until you schedule it again from Studio > Drafts.', { title: 'Move it to drafts?', ok: 'Move to drafts', icon: 'bx-save' }))) return;
        save(true, $(this));
    });

    async function save(asDraft, $btn) {
        const when = asDraft ? 'draft' : $('input[name="schWhen"]:checked').val();
        const keys = picked();
        $('#schErr').text('');
        // 2026-12-18: a link post needs its link (typed and not previewed yet: the server reads it); a draft keeps what there is
        const linkUrl = st.view === 'link' ? (st.link ? st.link.url : String($('#schLinkUrl').val() || '').trim()) : '';
        if (asDraft) {
            const words = String($('#schCaption').val() || '').trim() || String($('#schPostTitle').val() || '').trim() || keys.some((k) => String(slot(k).caption || '').trim());
            if (!keys.length && !(st.view === 'files' && st.files.length) && !linkUrl && !words) {
                $('#schErr').text('Nothing to keep yet: tick where it goes, add a photo, video or link, or write something first.');
                return;
            }
        } else {
            if (!keys.length) {
                $('#schErr').text('Tick at least one account to post to (step 1).');
                return;
            }
            if (when === 'later' && !$('#schAt').val()) {
                $('#schErr').text('Pick the date and time.');
                return;
            }
            if (st.view === 'link' && !linkUrl) {
                $('#schErr').text('Paste the link (step 3), or pick Photos & video or Text only there.');
                return;
            }
            // 2026-12-24: of photos and videos together, an account left with nothing ticked
            const none = keys.find((k) => { const f = fitOf(k); return f.pick && !f.ok && !filesOf(k).length; });
            if (none) {
                $('#schErr').text(accTitle(none) + ' has none of the photos and videos ticked: tick what goes to it in step 4.');
                return;
            }
        }
        const label = $btn.html();
        $('#schSave, #schDraft').prop('disabled', true);
        const say = (t) => $btn.html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(t));
        try {
            const mode = aiMode(when);
            if (mode && !picksReady(mode)) {
                say(mode === 'day' ? 'Picking the best days and times…' : mode === 'priority' ? 'Finding the nearest AI time…' : 'Picking the best times…');
                await fetchPicks(mode);
            }
            // the photos finished for a platform are drawn and saved first
            for (const k of keys) {
                const s = slot(k);
                s.out = null;
                if (!s.fixed && st.view === 'files' && s.mode === 'finish' && hasPhoto(chosenOf(k))) s.out = await finishSlot(k, say);
            }
            say('Saving…');
            const targets = keys.map((k) => {
                const acc = slotAcc(k);
                const s = slot(k);
                const options = Object.assign({}, s.options);
                if (acc.platform === 'tiktok' && !isExt(acc)) { // TikTok's API: off until ticked (through the extension, the page's own: on)
                    ['disableComment', 'disableDuet', 'disableStitch'].forEach((x) => { if (options[x] === undefined) options[x] = true; });
                }
                if (acc.platform === 'tiktok' && isExt(acc) && !options.privacy) options.privacy = 'PUBLIC_TO_EVERYONE';
                // 2026-12-24: of photos and videos together, what it gets (when not all of them) is its own
                const mine = chosenOf(k);
                const own = s.fixed ? s.fixed : st.view !== 'files' ? null : s.out ? s.out : s.mode === 'saved' && s.files ? s.files
                    : !sameIds(mine, st.files) ? mine : null;
                const pick = mode && mode !== 'priority' ? picksOf(mode)[acc.id] : null; // a priority time is worked out again when it is saved
                const time = pick ? slotTime(k, mode) : null; // this place's own (an account ticked twice has two)
                return {
                    accountId: acc.id,
                    caption: s.own ? s.caption : null,
                    options,
                    mediaIds: own && own.length ? own : null,
                    scheduledAt: time ? time.at : null,
                    timeReason: pick ? (pick.reason || '').slice(0, 255) : null,
                };
            });
            const res = await Studio.api('POST', C.routes.saveUrl, {
                group: true,
                groupKey: st.groupKey,
                id: st.groupKey ? null : st.editId,
                brandId: (st.lib && st.lib.brandId) || pickedBrands()[0] || st.preBrand || (C.brands[0] && C.brands[0].id),
                mediaIds: st.view === 'files' ? st.files : [],
                link: linkUrl ? { url: linkUrl } : null,
                custom: !!st.custom,
                title: String($('#schPostTitle').val() || '').trim() || null,
                caption: $('#schCaption').val(),
                when,
                scheduledAt: when === 'later' ? String($('#schAt').val()).replace('T', ' ') : null,
                targets,
                // 2026-12-26: reels in parts: each video its own post, "Part 1", "Part 2"... (a draft keeps them together until scheduled)
                parts: partsOn() ? { every: st.parts.every, label: st.parts.label, place: st.parts.place } : null,
            });
            if (st.lib && !asDraft) await noteLibrary(res.data, keys); // a draft is not scheduled yet
            Studio.toast('success', res.message, 'Saved');
            st.leaving = true;
            bootstrap.Modal.getInstance(document.getElementById('schModal')).hide();
            // a draft saved from Studio > Drafts goes back there; anything else shows the calendar
            setTimeout(() => location.assign(asDraft && st.fromDrafts ? C.routes.drafts : C.routes.scheduler), 700);
        } catch (e) {
            $('#schErr').text(e.message);
        } finally {
            $('#schSave, #schDraft').prop('disabled', false);
            if (asDraft) $btn.html(label);
            $('#schSave').html(saveLabel());
            renderDraftBtn();
        }
    }
    // opened from Studio > Drafts and closed without saving: back to the drafts
    $('#schModal').on('hidden.bs.modal', () => {
        if (st && st.fromDrafts && !st.leaving) location.assign(C.routes.drafts);
    });

    /** The Post library notes which post each of its files went into (and counts the scheduling). */
    async function noteLibrary(data, keys) {
        const mediaMap = {};
        const postFor = {};
        keys.forEach((k) => {
            const ls = libSlot(k);
            const acc = slotAcc(k);
            const postId = data.posts && data.posts[acc.brandId];
            if (!ls || !postId) return;
            if (ls.media[0]) mediaMap[ls.fileId] = ls.media[0].id;
            postFor[ls.fileId] = postId;
        });
        try {
            sessionStorage.removeItem('studio.sched.library');
        } catch (e) { /* private mode */ }
        if (!Object.keys(postFor).length) return;
        try {
            await Studio.api('POST', C.routes.postsAction, { id: st.lib.id, action: 'scheduled', media: mediaMap, postFor });
        } catch (e) {
            Studio.toast('warning', 'Scheduled, but the Post library could not note it: ' + e.message);
        }
    }

    // ==================================================================
    // A post's window
    // ==================================================================

    function strip(files) {
        return '<div class="sc2-strip">' + files.map((m) => (m.kind === 'video' ? '<video src="' + esc(m.url) + '"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' controls playsinline preload="metadata"></video>' : '<img src="' + esc(m.thumb || m.url) + '" alt="">')).join('') + '</div>';
    }

    async function showPost(id) {
        try {
            const p = (await Studio.get(C.routes.show, { id })).data;
            const statusMap = C.statuses;
            const many = p.group && p.group.length > 0;
            let files = p.postFiles && p.postFiles.length ? p.postFiles : [];
            if (!files.length) {
                const t = p.targets.find((x) => x.files && x.files.length);
                files = t ? t.files : [];
            }
            let html = '<div class="row g-3"><div class="col-md-5">'
                + (files.length === 1 ? '<div class="st-prev">' + (files[0].kind === 'video' ? '<video src="' + esc(files[0].url) + '" controls playsinline preload="metadata"></video>' : '<img src="' + esc(files[0].url) + '" alt="">') + '</div>'
                    : files.length ? strip(files) : p.link ? linkCardHtml(p.link, false, true) : '<div class="sc2-words-only"><i class="bx bx-text fs-3 text-primary"></i><span>Text only: no photo, video or link.</span></div>')
                + '</div><div class="col-md-7"><div class="mb-2"><span class="badge ' + esc((statusMap[p.status] || [])[1] || 'bg-secondary') + '">' + esc((statusMap[p.status] || [p.status])[0]) + '</span> '
                + '<span class="text-secondary small">' + esc(p.brand || '') + (p.scheduledAt ? ' · ' + esc(niceTime(p.scheduledAt)) : '') + '</span>'
                + (p.priority && ['scheduled', 'draft'].includes(p.status) ? ' <span class="sc2-ai-badge" title="It took the nearest AI-picked time and stays there"><i class="bx bx-flag"></i>Priority</span>'
                    : p.autoTime && ['scheduled', 'draft'].includes(p.status) ? ' <span class="sc2-ai-badge" title="It may move to a better time before it goes out"><i class="bx ' + (p.autoDay ? 'bx-calendar-star' : 'bx-bot') + '"></i>' + (p.autoDay ? 'AI-picked day and time' : 'AI-picked time') + '</span>' : '')
                + (p.custom ? ' <a class="sc2-ai-badge" href="' + esc(C.routes.writing || '#') + '" title="You wrote it: its words are in My writing, for the AI writer to learn from"><i class="bx bx-pen"></i>Custom</a>' : '') + '</div>'
                + (p.priority && p.status === 'scheduled' ? '<div class="small text-dark mb-2">A priority post: on each account it took the nearest time the AI picked, and the AI-picked posts after it moved back to make room. It stays at this time.</div>'
                    : p.autoTime && p.status === 'scheduled' ? '<div class="small text-dark mb-2">The AI picked each time from how past posts did; times still waiting may move to better ones (never within two hours of going out).</div>' : '')
                // 2026-12-26: reels in parts: this part and the others
                + (p.series && p.series.part ? '<div class="small text-dark mb-2"><i class="bx bx-layer me-1"></i><b>Part ' + p.series.part + ' of ' + p.series.of + '</b> of reels in parts'
                    + (p.series.gap ? ' (one every ' + esc(p.series.gap) + ')' : '') + ': ' + (p.series.parts || []).filter((x) => x.id !== p.id).map((x) => '<a href="#" data-open="' + x.id + '" title="' + esc((x.brand ? x.brand + ' · ' : '') + x.statusLabel + (x.when ? ' · ' + x.when : '')) + '">Part ' + x.part + '</a>').join(', ') + '.</div>'
                    : p.series && p.series.parts === true ? '<div class="small text-dark mb-2"><i class="bx bx-layer me-1"></i>Reels in parts: each video becomes its own post (one every ' + esc(p.series.gap || '') + ') when it is scheduled. Open it with Edit to schedule it.</div>' : '')
                + (many ? '<div class="small text-dark mb-2"><i class="bx bx-link-alt me-1"></i>Made together with ' + p.group.map((g) => '<a href="#" data-open="' + g.id + '">' + esc(g.brand) + '</a> (' + esc((statusMap[g.status] || [g.status])[0]) + ')').join(', ') + '.</div>' : '')
                + '<div class="text-dark small mb-3" style="white-space:pre-wrap">' + esc(p.caption || '(no caption)') + '</div>';
            html += p.targets.map((t) => '<div class="st-acc mb-2" style="display:flex;gap:.6rem;align-items:flex-start;border:1px solid var(--bs-border-color);border-radius:.7rem;padding:.55rem .7rem">'
                + '<span class="ic" style="flex:0 0 2rem;width:2rem;height:2rem;border-radius:.5rem;display:grid;place-items:center;color:#fff;background:' + esc(plat(t.platform).color || '#777') + '"><i class="bx ' + esc(plat(t.platform).icon || 'bx-globe') + '"></i></span>'
                + '<div class="flex-fill" style="min-width:0"><b class="text-dark">' + esc(plat(t.platform).label || t.platform) + '</b> <span class="text-secondary small">' + esc(t.account) + '</span>'
                + '<div class="small"><span class="text-dark">' + esc(t.statusLabel) + '</span>' + (t.publishedAt ? ' · ' + esc(t.publishedAt) : t.when && ['scheduled', 'draft'].includes(t.status) ? ' · ' + esc(t.when) : '') + (t.externalUrl ? ' · <a href="' + esc(t.externalUrl) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '') + '</div>'
                + (t.autoTime && t.timeReason && t.status === 'scheduled' ? '<div class="small text-secondary"><i class="bx ' + (t.priority ? 'bx-flag' : 'bx-bot') + ' me-1"></i>' + esc(t.timeReason) + '</div>' : '')
                + (t.files && t.files.length ? '<div class="d-flex gap-1 mt-1">' + t.files.slice(0, 6).map((m) => '<img src="' + esc(m.thumb || m.url) + '" alt="" style="height:2.6rem;border-radius:.3rem">').join('') + '<small class="text-secondary align-self-center">its own ' + (t.files.length === 1 ? 'file' : 'files') + '</small></div>' : '')
                + (t.lastError ? '<div class="small text-danger mt-1" style="overflow-wrap:anywhere">' + esc(t.lastError) + '</div>' : '')
                + shrinkBox(t)
                // the buttons under the message, in a row (2026-12-10: beside a long message they were squeezed thin)
                + (() => {
                    if (shrinking.has(t.id)) return '';
                    const acts = (t.status === 'failed' && t.shrink ? '<button type="button" class="btn btn-sm btn-primary text-nowrap" data-shrink="' + t.id + '" title="Makes a smaller copy of the video here (' + esc(Studio.bytes(t.shrink.size)) + ' now; ' + esc(plat(t.platform).label || t.platform) + ' takes up to ' + esc(Studio.bytes(t.shrink.maxBytes)) + ') and posts that"><i class="bx bx-collapse-alt me-1"></i>Optimize video &amp; repost</button>' : '')
                        + (t.status === 'failed' ? '<button type="button" class="btn btn-sm btn-warning text-nowrap" data-retry="' + t.id + '"><i class="bx bx-revision me-1"></i>Retry</button>' : '')
                        // 2026-12-24: one platform taken off (a failed one, or one still waiting while the post goes to others)
                        + (t.status === 'failed' || (['scheduled', 'draft'].includes(t.status) && p.targets.filter((x) => x.status !== 'canceled').length > 1)
                            ? '<button type="button" class="btn btn-sm btn-light text-nowrap" data-cancel-t="' + t.id + '" title="Do not post it on ' + esc(plat(t.platform).label || t.platform) + '. The other platforms of the post are not changed."><i class="bx bx-x-circle me-1"></i>Cancel</button>' : '')
                        // Facebook profile / Reddit: the Sharer extension posts them; a waiting one can be stopped, one finished by hand marked
                        + (t.ext && t.status === 'processing' ? '<button type="button" class="btn btn-sm btn-light text-nowrap" data-stop="' + t.id + '" title="Take it back before the extension posts it"><i class="bx bx-block me-1"></i>Stop</button>' : '')
                        + (t.ext && ['processing', 'failed'].includes(t.status) ? '<button type="button" class="btn btn-sm btn-light text-nowrap" data-posted="' + t.id + '" title="You posted it yourself in Chrome (e.g. after a captcha)"><i class="bx bx-check me-1"></i>It went out</button>' : '');
                    return acts ? '<div class="d-flex flex-wrap gap-2 mt-2">' + acts + '</div>' : '';
                })()
                + '</div></div>').join('');
            html += '</div></div>';
            $('#schShowBody').html(html);
            const editable = ['draft', 'scheduled', 'failed', 'canceled'].includes(p.status);
            const scope = many ? '<div class="w-100 d-flex flex-wrap align-items-center gap-3 small mb-1" role="radiogroup" aria-label="Which posts"><span class="text-dark">Delete, cancel or post now:</span>'
                + '<div class="form-check mb-0"><input class="form-check-input" type="radio" name="schScope" id="schScopeOne" value="one" checked><label class="form-check-label text-dark" for="schScopeOne">this post (' + esc(p.brand) + ')</label></div>'
                + '<div class="form-check mb-0"><input class="form-check-input" type="radio" name="schScope" id="schScopeAll" value="group"><label class="form-check-label text-dark" for="schScopeAll">all ' + (p.group.length + 1) + ' made together</label></div></div>' : '';
            $('#schShowActs').html(scope
                + '<button type="button" class="btn btn-outline-danger me-auto" data-act="delete"><i class="bx bx-trash me-1"></i>Delete</button>'
                + '<button type="button" class="btn btn-light" data-act="duplicate"><i class="bx bx-duplicate me-1"></i>Copy</button>'
                + (['scheduled', 'draft'].includes(p.status) ? '<button type="button" class="btn btn-light" data-act="cancel"><i class="bx bx-block me-1"></i>Cancel</button><button type="button" class="btn btn-success" data-act="publishNow"><i class="bx bx-send me-1"></i>Post now</button>' : '')
                + (editable || many ? '<button type="button" class="btn btn-primary" data-act="edit"><i class="bx bx-edit me-1"></i>Edit' + (many ? ' all' : '') + '</button>' : ''));
            $('#schShowActs').off('click').on('click', '[data-act]', async function () {
                const act = $(this).data('act');
                const all = many && $('input[name="schScope"]:checked').val() === 'group';
                const n = p.group.length + 1;
                if (act === 'edit') {
                    bootstrap.Modal.getInstance(document.getElementById('schShow')).hide();
                    return editPost(p.id);
                }
                if (act === 'delete' && !(await Studio.confirm('Posts already published stay on the platforms.', { title: all ? 'Delete all ' + n + ' posts made together?' : 'Delete this post' + (many ? ' (' + p.brand + ' only)' : '') + '?', ok: 'Delete', danger: true }))) return;
                if (act === 'cancel' && !(await Studio.confirm('Nothing more of ' + (all ? 'them' : 'it') + ' is posted. You can edit and schedule ' + (all ? 'them' : 'it') + ' again later.', { title: all ? 'Cancel all ' + n + ' posts made together?' : 'Cancel this post' + (many ? ' (' + p.brand + ' only)' : '') + '?', ok: 'Cancel ' + (all ? 'them' : 'it'), cancel: 'Keep', danger: true }))) return;
                if (act === 'publishNow' && !(await Studio.confirm(all ? 'Every account of the ' + n + ' posts gets it in a minute.' : 'Every account of this post gets it in a minute.', { title: 'Post ' + (all ? 'them' : 'it') + ' now?', ok: 'Post now', icon: 'bx-send text-success' }))) return;
                await doAction({ id: p.id, action: act, scope: all ? 'group' : 'one' });
            });
            $('#schShowBody').off('click').on('click', '[data-retry]', function () {
                doAction({ id: p.id, action: 'retry', targetId: Number($(this).data('retry')) });
            }).on('click', '[data-shrink]', function () {
                const t = p.targets.find((x) => x.id === Number($(this).data('shrink')));
                if (t && t.shrink) shrinkAndRepost(p, t);
            }).on('click', '[data-shrink-cancel]', function () {
                const job = shrinking.get(Number($(this).data('shrink-cancel')));
                if (job) job.ctl.abort();
            }).on('click', '[data-cancel-t]', async function () {
                const t = p.targets.find((x) => x.id === Number($(this).data('cancel-t')));
                if (!t) return;
                const where = (plat(t.platform).label || t.platform) + (t.account ? ' (' + t.account + ')' : '');
                if (!(await Studio.confirm('It will not be posted on ' + where + '. The other platforms of this post are not changed.', { title: 'Cancel it on ' + (plat(t.platform).label || t.platform) + '?', ok: 'Cancel it there', cancel: 'Keep', danger: true }))) return;
                doAction({ id: p.id, action: 'cancelTarget', targetId: t.id });
            }).on('click', '[data-stop]', function () {
                doAction({ id: p.id, action: 'stopTarget', targetId: Number($(this).data('stop')) });
            }).on('click', '[data-posted]', async function () {
                const targetId = Number($(this).data('posted'));
                const url = await Studio.ask('The address of the post, to link it (optional).', { title: 'Mark it as posted', placeholder: 'https://', ok: 'Mark as posted', icon: 'bx-check-circle text-success' });
                if (url === null) return;
                doAction({ id: p.id, action: 'markPosted', targetId, url: url.trim() });
            }).on('click', '[data-open]', function (e) {
                e.preventDefault();
                showPost(Number(this.dataset.open));
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('schShow')).show();
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    }

    async function editPost(id, fromDrafts) {
        try {
            const res = await Studio.get(C.routes.show, { id, group: 1 });
            openComposer({ edit: res.data, fromDrafts: !!fromDrafts });
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    }

    // ==================================================================
    // "Optimize video & repost" (2026-12-17): a platform refused the video as too big
    // (the Sharer extension posts up to 200 MB on a Facebook profile, Instagram takes
    // 300 MB). A smaller copy is made in this tab (studio-shrink.js), saved to the
    // library, put on that platform and posted again. Progress shows in the post window,
    // and carries on if the window is closed and opened again.
    // ==================================================================

    const shrinking = new Map(); // targetId -> { ctl, f, text }

    function shrinkBox(t) {
        return '<div data-shrink-box="' + t.id + '"' + (shrinking.has(t.id) ? '>' + shrinkInner(t.id) : ' hidden>') + '</div>';
    }

    function shrinkInner(id) {
        const job = shrinking.get(id);
        if (!job) return '';
        return '<div class="progress mt-2 mb-1" style="height:6px"><div class="progress-bar" style="width:' + Math.round(job.f * 100) + '%"></div></div>'
            + '<div class="d-flex align-items-center gap-2"><small class="text-dark flex-fill" data-shrink-text>' + esc(job.text) + '</small>'
            + '<button type="button" class="btn btn-sm btn-light" data-shrink-cancel="' + id + '">Cancel</button></div>'
            + '<small class="text-secondary d-block">Keep this tab open until it is done. The original video stays in your library.</small>';
    }

    function shrinkShow(id, f, text) {
        const job = shrinking.get(id);
        if (!job) return;
        job.f = Math.max(0, Math.min(1, f));
        if (text) job.text = text;
        document.querySelectorAll('[data-shrink-box="' + id + '"]').forEach((box) => {
            const bar = box.querySelector('.progress-bar');
            const label = box.querySelector('[data-shrink-text]');
            if (bar && label) {
                bar.style.width = Math.round(job.f * 100) + '%';
                label.textContent = job.text;
            } else {
                box.hidden = false;
                box.innerHTML = shrinkInner(id);
            }
        });
    }

    async function shrinkAndRepost(p, t) {
        if (shrinking.has(t.id)) return;
        const s = t.shrink;
        const ctl = new AbortController();
        shrinking.set(t.id, { ctl, f: 0, text: 'Getting the video (' + Studio.bytes(s.size) + ')…' });
        // the row's buttons (d-flex: a hidden attribute would not hide it) go while it runs
        document.querySelectorAll('[data-shrink="' + t.id + '"]').forEach((b) => b.parentElement.classList.add('d-none'));
        shrinkShow(t.id, 0);
        const pct = (f) => Math.round(f * 100) + '%';
        try {
            const blob = await Studio.fetchBlob(s.url, (f) => shrinkShow(t.id, f * 0.15, 'Getting the video… ' + pct(f)), ctl.signal);
            if (ctl.signal.aborted) throw new Error('Canceled.');
            const small = await Studio.shrinkVideo(blob, {
                maxBytes: s.maxBytes,
                signal: ctl.signal,
                onProgress: (f, label) => shrinkShow(t.id, 0.15 + f * 0.7, label + ' · ' + pct(f)),
            });
            if (ctl.signal.aborted) throw new Error('Canceled.');
            const name = String(s.name || 'video').replace(/\.[a-z0-9]{2,4}$/i, '') + ' (smaller).mp4';
            const media = await Studio.upload(small, {
                kind: 'video', name, source: 'export', projectId: s.projectId || null,
                meta: { attributions: s.credits || [], coverMs: s.coverMs || null },
            }, (f) => shrinkShow(t.id, 0.85 + f * 0.15, 'Saving the smaller video (' + Studio.bytes(small.size) + ') to your library… ' + pct(f)));
            shrinkShow(t.id, 1, 'Posting it…');
            const res = await Studio.api('POST', C.routes.action, { id: p.id, action: 'useSmaller', targetId: t.id, mediaId: media.id });
            shrinking.delete(t.id);
            Studio.toast('success', res.message);
            setTimeout(() => location.reload(), 900);
        } catch (e) {
            shrinking.delete(t.id);
            const canceled = ctl.signal.aborted;
            document.querySelectorAll('[data-shrink-box="' + t.id + '"]').forEach((box) => {
                box.hidden = false;
                box.innerHTML = '<div class="small mt-2 ' + (canceled ? 'text-secondary' : 'text-danger') + '" style="overflow-wrap:anywhere">'
                    + (canceled ? 'Canceled: nothing was changed.' : 'Could not optimize it: ' + esc(e.message || String(e))) + '</div>';
            });
            document.querySelectorAll('[data-shrink="' + t.id + '"]').forEach((b) => b.parentElement.classList.remove('d-none'));
            if (!canceled) Studio.toast('error', e.message || String(e), 'Not optimized');
        }
    }

    async function doAction(body) {
        try {
            const res = await Studio.api('POST', C.routes.action, body);
            Studio.toast('success', res.message);
            setTimeout(() => location.reload(), 700);
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    }

    // ==================================================================
    // Opened with ?media= / ?brand= / ?post= / ?library= / ?draft= / ?new=1
    // ==================================================================

    // After this whole script has run (2026-12-10: called earlier, the composer threw on
    // something declared further down, never opened, and the page's buttons were never wired).
    setTimeout(() => {
        if (C.preLibrary) {
            let lib = null;
            try {
                lib = JSON.parse(sessionStorage.getItem('studio.sched.library') || 'null');
            } catch (e) { /* private mode */ }
            if (lib && Number(lib.id) === Number(C.preLibrary)) openComposer({ lib });
            else Studio.toast('warning', 'Open the post in the Post library and press Schedule there again.');
        } else if (C.preMediaIds && C.preMediaIds.length) {
            openComposer({ files: C.preMediaIds, brand: C.preBrand });
        } else if (C.preMedia) {
            openComposer({ files: [C.preMedia], brand: C.preBrand });
        } else if (C.preDraft) {
            editPost(C.preDraft, true);
        } else if (C.prePost) {
            showPost(C.prePost);
        } else if (C.preNew) {
            openComposer({});
        } else if (C.preFailed && !$('#schNeedWrap').prop('hidden')) {
            bootstrap.Dropdown.getOrCreateInstance(document.getElementById('schNeedBtn')).show();
        }
    }, 0);
});
