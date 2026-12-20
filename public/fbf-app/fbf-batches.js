/*
 * Facebook > Friend finder > Batches (2026-12-18): the status card, a card per batch
 * (where it is, its goal ring, its numbers, run / pause), New batch, and the log. A part
 * per division since 2026-12-20: influencers in groups, friends of friends.
 * Reloads itself every 30 seconds while the tab is shown. Needs fbf-common.js.
 */
(function (w, $) {
    'use strict';

    const F = w.FBF;
    const PAGE = w.FBF_PAGE || {};
    const U = PAGE.routes || {};
    const st = { list: [], req: null, sig: {} };
    const esc = F.esc;
    const num = F.num;

    F.routes(U);

    function goalBlock(b) {
        const g = b.goal;
        if (g.target) {
            const inner = '<span>' + Math.floor(g.pct || 0) + '%</span>';
            return F.ring(64, 7, inner) + '<div><b data-count="' + g.value + '">' + num(0) + '</b> <span class="text-secondary">of ' + (g.kind === 'reach' ? F.big(g.target) : num(g.target)) + '</span>'
                + '<div class="fbf-goal-text">' + esc(g.unit) + (g.reached ? ' · <strong class="text-success">goal reached</strong>' : g.eta ? ' · about ' + num(g.eta) + ' day' + (g.eta === 1 ? '' : 's') + ' to go' : '') + '</div></div>';
        }
        return F.ring(64, 7, '<i class="bx ' + esc(g.icon) + '"></i>') + '<div><b data-count="' + b.numbers.accepted + '">0</b> <span class="text-secondary">new friends</span>'
            + '<div class="fbf-goal-text">No number set' + (b.numbers.rate !== null ? ' · ' + b.numbers.rate + '% accept' : '') + '. It runs until its ' + (b.source === 'friends' ? 'friends\' lists' : 'groups') + ' are read through.</div></div>';
    }

    function card(b, i) {
        const n = b.numbers;
        const act = b.status === 'running'
            ? '<button type="button" class="btn btn-sm btn-light" data-act="pause" data-id="' + b.id + '"><i class="bx bx-pause me-1"></i>Pause</button>'
            : '<button type="button" class="btn btn-sm btn-primary" data-act="run" data-id="' + b.id + '"><i class="bx bx-play me-1"></i>' + (b.status === 'draft' ? 'Run' : b.status === 'done' ? 'Run again' : 'Resume') + '</button>';
        const when = b.status === 'draft' ? 'Made ' + esc(b.createdAt) : b.startedAt ? 'Started ' + esc(b.startedAt) + (b.finishedAt ? ' · ended ' + esc(b.finishedAt) : '') : '';
        return '<div class="col-xl-4 col-md-6"><article class="fbf-bcard is-' + esc(b.status) + '" style="--i:' + i + '" data-batch="' + b.id + '">'
            + '<div class="fbf-bcard-top">' + F.pill(b.status, b.statusLabel) + '<span class="fbf-logos">' + b.companies.map((c) => F.logo(c)).join('') + '</span></div>'
            + '<div><a class="fbf-bcard-name" href="' + esc(U.batch + '?id=' + b.id) + '">' + esc(b.name) + '</a>'
            + '<small class="text-secondary">' + (b.source === 'friends' ? '' : num(b.groups) + ' group' + (b.groups === 1 ? '' : 's') + (when ? ' · ' : '')) + when + '</small>'
            + (b.source === 'friends' ? '<div class="fbf-topics">' + b.topics.map((t) => '<span>' + esc(t) + '</span>').join('') + '</div>' : '')
            + '<div class="fbf-rules" title="Who gets a request">' + b.rules.map((r) => '<span><i class="bx bx-check" aria-hidden="true"></i>' + esc(r) + '</span>').join('') + '</div></div>'
            + '<div class="fbf-bcard-goal">' + goalBlock(b) + '</div>'
            + (b.note && b.status !== 'running' ? '<div class="fbf-bcard-note"><i class="bx bx-info-circle me-1"></i>' + esc(b.note) + '</div>' : '')
            + '<div class="fbf-nums"><span><b data-count="' + n.found + '">0</b>found</span><span><b data-count="' + n.sent + '">0</b>sent</span>'
            + '<span><b data-count="' + n.waiting + '">0</b>waiting</span><span><b data-count="' + n.accepted + '">0</b>friends</span></div>'
            + '<div class="fbf-bcard-foot"><a href="' + esc(U.batch + '?id=' + b.id) + '" class="btn btn-sm btn-outline-primary"><i class="bx bx-git-merge me-1"></i>Flow and report</a>'
            + '<div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-light" data-act="edit" data-id="' + b.id + '" aria-label="Edit ' + esc(b.name) + '"><i class="bx bx-edit"></i></button>' + act + '</div></div>'
            + '</article></div>';
    }

    const START = {
        groups: ['bx-group', 'No batch of influencers yet', 'Nothing is searched or sent until you make a batch and run it.', 'Pick the groups, by company'],
        friends: ['bx-share-alt', 'No batch of friends of friends yet', 'It reads your friends\' lists and picks people with a big circle whose work is about your topics.', 'Pick the topics, like agriculture']
    };

    /* One division's batches in its own part of the page. */
    function render(source, list) {
        const $box = $('#fbfBatches-' + source);
        const sig = JSON.stringify(list.map((b) => [b.id, b.status, b.name, b.groups, b.topics, b.rules, b.note, b.goal.target, b.goal.kind, b.companies.length]));
        if (!list.length) {
            if (st.sig[source] === sig) { return; }
            const s = START[source];
            $box.html('<div class="col-12"><div class="card mb-0"><div class="card-body fbf-start">'
                + '<span class="fbf-start-icon" aria-hidden="true"><i class="bx ' + s[0] + '"></i></span>'
                + '<h5 class="text-dark">' + esc(s[1]) + '</h5>'
                + '<p class="text-secondary">' + esc(s[2]) + '</p>'
                + '<ol class="fbf-start-steps"><li><span>1</span>Name it and set a goal</li><li><span>2</span>' + esc(s[3]) + '</li><li><span>3</span>Run it and follow its flow</li></ol>'
                + '<button type="button" class="btn btn-primary" data-act="new" data-source="' + source + '"><i class="bx bx-plus" aria-hidden="true"></i>Make the first batch</button></div></div></div>');
            st.sig[source] = sig;
            return;
        }
        // redrawn only when a card's shape changed; otherwise the numbers and rings move in place
        if (st.sig[source] !== sig) {
            $box.html(list.map(card).join('') + '<div class="col-xl-4 col-md-6"><button type="button" class="fbf-new" data-act="new" data-source="' + source + '"><span><i class="bx bx-plus-circle"></i>New batch</span></button></div>');
            st.sig[source] = sig;
        }
        list.forEach(function (b) {
            const el = $box.find('[data-batch="' + b.id + '"]')[0];
            if (!el) { return; }
            const n = b.numbers;
            const vals = b.goal.target ? [b.goal.value, n.found, n.sent, n.waiting, n.accepted] : [n.accepted, n.found, n.sent, n.waiting, n.accepted];
            $(el).find('[data-count]').each(function (k) { F.count(this, vals[k], b.goal.kind === 'reach' && k === 0 ? F.big : num); });
            const box = el.querySelector('.fbf-ringbox');
            // with no number, the ring is the share of requests accepted
            F.ringSet(box, b.goal.target ? b.goal.pct : (n.rate || 0), b.goal.reached);
            if (b.goal.target) { box.querySelector('.fbf-ring-label span').textContent = Math.floor(b.goal.pct || 0) + '%'; }
        });
    }

    function load() {
        if (st.req) { st.req.abort(); }
        st.req = $.get(U.data).done(function (res) {
            if (!res.success) { w.toastr.error(res.message); return; }
            st.list = res.data.batches;
            F.status(res.data.status);
            Object.keys(START).forEach((source) => render(source, st.list.filter((b) => (b.source || 'groups') === source)));
            F.log($('#fbfLog'), res.data.log, 'Nothing yet. Make a batch and run it; what happens shows here.');
            $('#fbfUpdated').text('Updated ' + res.data.at);
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort') { F.fail(xhr, 'Could not load the batches.'); }
        }).always(function () { st.req = null; });
    }

    const find = (id) => st.list.find((b) => b.id === id);

    $(document).on('click', '[data-act="new"]', function () { F.form.open(null, this.dataset.source || 'groups'); });
    $('.fbf-division').on('click', '[data-act]', function () {
        const id = parseInt(this.dataset.id, 10);
        const b = find(id);
        const $b = $(this);
        if (this.dataset.act === 'edit' && b) {
            F.form.open(b);
        } else if (this.dataset.act === 'run' && b) {
            F.busy($b, true, 'Starting');
            F.run(id, b.name).then((res) => { F.busy($b, false); if (res) { load(); } });
        } else if (this.dataset.act === 'pause' && b) {
            F.busy($b, true, 'Pausing');
            F.post(U.batchAction, { id: id, action: 'pause' }).done((res) => {
                if (res.success) { w.toastr.success(res.message); } else { w.toastr.error(res.message); }
                load();
            }).fail((xhr) => F.fail(xhr, 'Could not pause the batch.')).always(() => F.busy($b, false));
        }
    });

    F.form.init(PAGE.form, U, {
        onSaved: function (data, ran) {
            // a batch just run opens on its own page, where its flow moves
            if (ran && data && data.url) { w.location.assign(data.url); return; }
            load();
        }
    });
    F.statusInit(load);

    load();
    setInterval(function () { if (!document.hidden) { load(); } }, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { load(); } });
})(window, jQuery);
