{{-- The article window's script (seo::_article has its markup): SeoArticle.read(id), .act('publish'|'undo', id, button, format), .again(id), .onChange(fn). --}}
<script>
window.SeoArticle = (function () {
    'use strict';
    const R = {
        content: @json(route('seo.growth.content')), publish: @json(route('seo.growth.publish')), undo: @json(route('seo.growth.undo')), rewrite: @json(route('seo.growth.rewrite')),
    };
    const { esc } = Seo;
    const WHERE = { anee: 'anee.io\'s blog', tg: 'TouristGuide.ph\'s blog' };
    const modal = (id) => bootstrap.Modal.getOrCreateInstance(document.getElementById(id));
    let after = () => {};
    let againId = null;

    const inline = (s) => esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (m, w, u) => '<a href="' + u.replace(/"/g, '') + '" target="_blank" rel="noopener">' + w + '</a>');
    const para = (s) => String(s || '').split(/\n\s*\n/).map((p) => '<p>' + inline(p.trim()).replace(/\n/g, '<br>') + '</p>').join('');

    function aneeHtml(a) {
        let h = (a.heroImage ? '<figure><img src="' + esc(a.heroImage.src) + '" alt="' + esc(a.heroImage.alt) + '"><figcaption>Main picture. Alt text: ' + esc(a.heroImage.alt) + '</figcaption></figure>' : '') + '<h1>' + esc(a.title) + '</h1>' + para(a.excerpt);
        (a.blocks || []).forEach((b) => {
            switch (b.type) {
                case 'heading': h += '<h' + (b.level === 3 ? 3 : 2) + '>' + esc(b.text) + '</h' + (b.level === 3 ? 3 : 2) + '>'; break;
                case 'text': h += para(b.text); break;
                case 'list': h += (b.ordered ? '<ol>' : '<ul>') + (b.items || []).map((i) => '<li>' + inline(i) + '</li>').join('') + (b.ordered ? '</ol>' : '</ul>'); break;
                case 'steps': h += '<ol>' + (b.items || []).map((i) => '<li><strong>' + esc(i.title) + '</strong> ' + inline(i.text) + '</li>').join('') + '</ol>'; break;
                case 'table': h += '<table>' + (b.rows || []).map((r, n) => '<tr>' + r.map((c) => (n ? '<td>' : '<th>') + inline(c) + (n ? '</td>' : '</th>')).join('') + '</tr>').join('') + '</table>'; break;
                case 'callout': h += '<aside><strong>' + esc(b.title) + '</strong>' + para(b.text) + '</aside>'; break;
                case 'image': h += '<figure><img src="' + esc(b.src) + '" alt="' + esc(b.alt) + '"><figcaption>' + esc(b.caption) + '</figcaption></figure>'; break;
                case 'quote': h += '<blockquote>' + inline(b.text) + (b.cite ? '<br>— ' + esc(b.cite) : '') + '</blockquote>'; break;
                case 'faq': h += (b.items || []).map((i) => '<h3>' + esc(i.q) + '</h3>' + para(i.a)).join(''); break;
                case 'cta': h += '<aside><strong>' + esc(b.title) + '</strong><p>' + inline(b.text) + '</p></aside>'; break;
                case 'links': case 'sources': h += (b.title ? '<h3>' + esc(b.title) + '</h3>' : b.type === 'sources' ? '<h3>Sources</h3>' : '') + '<ul>' + (b.items || []).map((i) => '<li><a href="' + esc(i.url) + '" target="_blank" rel="noopener">' + esc(i.label) + '</a></li>').join('') + '</ul>'; break;
                case 'divider': h += '<hr>'; break;
            }
        });
        return h;
    }

    /** The article as it will show, how Google shows it, its checks, its summary box, structured data, meta tags and sources. */
    function read(id) {
        $('#saReadTitle').text('Article');
        $('#saReadBody').html('<div class="text-secondary"><i class="bx bx-loader-alt bx-spin me-1"></i>Opening…</div>');
        $('#saReadActs').html('');
        modal('saRead').show();
        Seo.get(R.content, { id: id }).then((res) => {
            const a = res.data;
            $('#saReadTitle').text(a.title || a.focusKeyword);
            const groups = {};
            (a.checks || []).forEach((c) => { (groups[c.group] = groups[c.group] || []).push(c); });
            const ICON = { pass: ['bx-check-circle text-success', 'Passes'], warn: ['bx-error text-warning', 'Could be better'], fail: ['bx-x-circle text-danger', 'Not right'] };
            const checks = Object.keys(a.groups).filter((g) => groups[g]).map((g) => '<div><h6 class="text-dark">' + esc(a.groups[g]) + '</h6>' + groups[g].map((c) => {
                const i = ICON[c.state] || ICON.warn;
                return '<div class="sa-check"><i class="bx ' + i[0] + '" aria-hidden="true"></i><div><span class="visually-hidden">' + i[1] + ': </span>' + esc(c.label) + '<small>' + esc(c.note) + '</small></div></div>';
            }).join('') + '</div>').join('');
            const body = a.anee ? aneeHtml(a.anee) : (a.html ? '<h1>' + esc(a.title || '') + '</h1>' + a.html : '<p>Nothing written yet.</p>');
            const doc = '<!doctype html><html><head><meta charset="utf-8"><base target="_blank"><style>body{font:16px/1.6 system-ui,sans-serif;color:#191919;max-width:760px;margin:16px auto;padding:0 16px}img{max-width:100%;height:auto;border-radius:6px}figcaption{font-size:13px;color:#555}table{border-collapse:collapse}td,th{border:1px solid #ddd;padding:4px 8px}aside,.key-points{background:#f6f8fb;border-radius:8px;padding:10px 14px;margin:12px 0}h1{font-size:28px;line-height:1.25}</style></head><body>' + body + '</body></html>';
            const pics = (a.images || []).filter((im) => !im.src && im.shows);
            $('#saReadBody').html(
                '<div class="row g-3"><div class="col-lg-7">' +
                    '<div class="sa-serp mb-3"><div class="small text-secondary mb-1">How Google shows it</div><div class="sa-serp-url">' + esc(a.meta.url || '') + '</div><div class="sa-serp-title">' + esc(a.meta.title || '') + '</div><div class="sa-serp-desc">' + esc(a.meta.description || '') + '</div></div>' +
                    '<iframe class="sa-read" sandbox="allow-popups allow-popups-to-escape-sandbox" title="The article as written" id="saFrame"></iframe>' +
                    (pics.length ? '<div class="mt-3"><h6 class="text-dark">Pictures the desktop app looks for</h6><ul class="small text-dark">' + pics.map((p) => '<li>' + esc(p.shows) + ' <span class="text-secondary">(alt: ' + esc(p.alt) + ')</span></li>').join('') + '</ul></div>' : '') +
                '</div><div class="col-lg-5">' +
                    '<div class="mb-2"><span class="badge bg-light text-dark">Checks ' + (a.score === null ? '—' : a.score + '/100') + '</span> <span class="small text-secondary">focus keyword "' + esc(a.focusKeyword) + '"</span></div>' +
                    (a.error ? '<div class="small text-danger mb-2"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>' + esc(a.error) + '</div>' : '') +
                    '<div>' + (checks || '<p class="text-secondary small">Not checked yet.</p>') + '</div>' +
                    (a.post ? '<h6 class="text-dark mt-3">Summary box</h6><div class="sa-code">' + esc((a.post.tldr || '') + (a.post.wwww_json ? '\n\n' + JSON.stringify(a.post.wwww_json, null, 2) : '')) + '</div>' : '') +
                    ((a.jsonld || []).length ? '<h6 class="text-dark mt-3">Structured data</h6><div class="sa-code">' + esc(JSON.stringify(a.jsonld, null, 2)) + '</div>' : (a.anee ? '<p class="small text-secondary mt-3">anee.io adds the structured data (Article, FAQ, HowTo, breadcrumbs) from the page itself.</p>' : '')) +
                    (a.head ? '<h6 class="text-dark mt-3">Meta tags</h6><div class="sa-code">' + esc(a.head) + '</div>' : '') +
                    ((a.sources || []).length ? '<h6 class="text-dark mt-3">Sources</h6><ul class="small">' + a.sources.map((s) => '<li><a class="text-primary" href="' + esc(s.url) + '" target="_blank" rel="noopener">' + esc(s.title || s.url) + '</a></li>').join('') + '</ul>' : '') +
                '</div></div>');
            document.getElementById('saFrame').srcdoc = doc;
            const acts = ['<button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>'];
            if (a.target) { acts.unshift('<a class="btn btn-light me-auto" href="' + esc(a.target) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1" aria-hidden="true"></i>Open the page<span class="visually-hidden"> (opens in a new tab)</span></a>'); }
            if (a.status === 'published') { acts.push('<button type="button" class="btn btn-light" data-sa-act="undo" data-id="' + a.id + '" data-format="' + esc(a.format) + '"><i class="bx bx-undo me-1" aria-hidden="true"></i>Undo</button>'); }
            if (['written', 'failed', 'undone'].includes(a.status)) { acts.push('<button type="button" class="btn btn-light" data-sa-act="again" data-id="' + a.id + '"><i class="bx bx-revision me-1" aria-hidden="true"></i>Write again</button>'); }
            if (a.status === 'written' && a.format !== 'article') { acts.push('<button type="button" class="btn btn-success" data-sa-act="publish" data-id="' + a.id + '" data-format="' + esc(a.format) + '"><i class="bx bx-upload me-1" aria-hidden="true"></i>Publish</button>'); }
            $('#saReadActs').html(acts.join(''));
        }).catch(() => { modal('saRead').hide(); });
    }

    /** Publish (anee.io, TouristGuide.ph) or Undo (taken down: a draft on the website again), each asked first. */
    function act(what, id, btn, format) {
        const $b = $(btn).prop('disabled', true);
        const run = () => Seo.post(R[what], { id: id }).then((res) => { toastr.success(res.message); return after(); }).catch(() => {}).finally(() => $b.prop('disabled', false));
        const ask = what === 'publish'
            ? { title: 'Publish this article?', okText: 'Publish', text: 'It goes on ' + (WHERE[format] || 'the website') + '. Undo takes it down again.' }
            : { title: 'Take it down?', okText: 'Take it down', danger: true, text: 'The article becomes a draft again on the website. Nothing written is lost.' };
        return Seo.confirm(ask).then((yes) => yes ? run() : $b.prop('disabled', false));
    }

    /** Write again, with what should be different (the writer follows it). */
    function again(id) {
        againId = id;
        $('#saAgainNote').val('');
        modal('saAgain').show();
    }
    document.getElementById('saAgain').addEventListener('shown.bs.modal', () => $('#saAgainNote').trigger('focus'));
    $('#saAgainGo').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.rewrite, { id: againId, note: $('#saAgainNote').val() }).then((res) => {
            modal('saAgain').hide();
            toastr.success(res.message);
            return after();
        }).catch(() => {}).finally(() => $b.prop('disabled', false));
    });
    $('#saReadActs').on('click', '[data-sa-act]', function () {
        const id = Number($(this).data('id')), what = String($(this).data('sa-act'));
        modal('saRead').hide();
        if (what === 'again') { return again(id); }
        act(what, id, this, String($(this).data('format') || ''));
    });

    return { read: read, act: act, again: again, onChange: (fn) => { after = fn; } };
})();
</script>
