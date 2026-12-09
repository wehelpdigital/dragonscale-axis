/*
 * DS AXIS Studio: Post designer templates for the Post library (2026-12-07).
 * Every one is a real photo with the post's own words, in the company's look,
 * and fits a 4:5 portrait (Facebook, Instagram), a square (LinkedIn), a 16:9
 * (X) and a story. Studio.D.libDoc(template, W, H, brandId, words, mediaId)
 * builds a post's design: the words go in by role (label, headline, sub,
 * quote, name, points); a part the post has no words for is taken out and
 * what follows it moves up.
 */
(function () {
    'use strict';

    const D = window.Studio && window.Studio.D;
    if (!D) return;
    const { T, HEAD, SUB, LABEL, S, P, LOGO, LOGOC, PAGE, geo, badgeRow, column, LIST } = D.B;

    /** The canvas, with a flag for the near-square ones (a LinkedIn post). */
    function shape(W, H) {
        const g = geo(W, H);
        g.sq = g.sq || ((w) => w * W / H);
        g.square = !g.land && !g.tall && W / H > 0.9;
        return g;
    }
    const pick = (g, land, square, portrait, tall) => (g.land ? land : g.square ? square : g.tall ? tall : portrait);

    /** A photo along the top (or down the left of a wide canvas), with the logo on it. */
    function photoStrip(g, hPortrait) {
        if (g.land) {
            return {
                layers: [
                    P({ name: 'Photo', x: 0, y: 0, w: 0.42, h: 1 }),
                    S({ name: 'Shade', x: 0, y: 0, w: 0.42, h: 0.22, fill: 'black@0.45', fill2: 'black@0', angle: 90 }),
                    LOGO({ x: 0.03, y: 0.06, w: 0.3, size: 32, white: 'light' }),
                ],
                col: { x: 0.47, w: 0.48 },
                range: [0.08, 0.93],
            };
        }
        const h = hPortrait;
        return {
            layers: [
                P({ name: 'Photo', x: 0, y: 0, w: 1, h }),
                S({ name: 'Shade', x: 0, y: 0, w: 1, h: Math.min(h, 0.13), fill: 'black@0.45', fill2: 'black@0', angle: 90 }),
                LOGO({ x: g.M, y: g.tall ? 0.03 : 0.035, w: 0.36, size: g.square ? 34 : 36, white: 'light' }),
            ],
            col: { x: g.M, w: g.CW },
            range: [h + (g.square ? 0.045 : 0.04), g.tall ? 0.94 : 0.95],
        };
    }

    D.addSamples({
        generic: { libFoot: 'Tell us in the comments 👇' },
        anee: { libFoot: 'Sagot sa comments 👇' },
        johntugare: { libFoot: 'Tell me in the comments 👇' },
        fridaytech: { libFoot: 'Sagot sa comments 👇' },
        dragonscale: { libFoot: 'Vote in the comments 👇' },
        salpakan: { libFoot: 'Vote in the comments 👇' },
    });

    D.addTemplates('photo', {
        libtop: {
            label: 'Words + photo', hint: 'A label, a headline and a line over a big photo',
            make(W, H, s) {
                const g = shape(W, H);
                const words = [LABEL({ text: s.photoLabel }), HEAD({ text: s.photoHead, size: pick(g, 54, 64, 68, 84) }), SUB({ text: s.sub, size: pick(g, 28, 32, 34, 38) })];
                if (g.land) {
                    column(words, g.M, 0.46, [0.18, 0.86], { g });
                    return { bg: PAGE, layers: [P({ name: 'Photo', x: 0.56, y: 0, w: 0.44, h: 1 }), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 34 }), ...words] };
                }
                const top = g.tall ? 0.12 : g.square ? 0.13 : 0.12;
                const photo = P({ name: 'Photo', frame: 'kit', fill: true, minH: g.square ? 0.26 : 0.3, maxH: 0.7, gap: 44 });
                column([...words, photo], g.M, g.CW, [top, g.tall ? 0.94 : 0.935], { g, room: 0 });
                return { bg: PAGE, layers: [LOGO({ x: g.M, y: g.tall ? 0.045 : 0.045, w: 0.4, size: g.square ? 36 : 40 }), ...words, photo] };
            },
        },
        libfull: {
            label: 'Full photo + words', hint: 'The photo fills the post, the words sit on it',
            make(W, H, s) {
                const g = shape(W, H);
                const words = [
                    LABEL({ text: s.photoLabel, ink: 'k.hl' }),
                    HEAD({ text: s.photoHead, size: pick(g, 60, 70, 76, 92), color: 'k.onDark', shadow: true }),
                    SUB({ text: s.sub, size: pick(g, 28, 32, 34, 40), color: 'white@0.9', shadow: true }),
                ];
                column(words, g.M, g.land ? 0.62 : g.CW, pick(g, [0.36, 0.93], [0.42, 0.93], [0.46, 0.94], [0.5, 0.93]), { g });
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Shade', x: 0, y: 0, w: 1, h: 0.2, fill: 'black@0.4', fill2: 'black@0', angle: 90 }),
                        S({ name: 'Shade', x: 0, y: g.land ? 0.2 : 0.32, w: 1, h: g.land ? 0.8 : 0.68, fill: 'black@0', fill2: 'black@0.9', angle: 90 }),
                        LOGO({ x: g.M, y: 0.055, w: g.land ? 0.3 : 0.4, size: g.land ? 34 : 40, white: 'light' }),
                        ...words,
                    ],
                };
            },
        },
        libsplit: {
            label: 'Framed photo + words', hint: 'A framed photo, the words beside or under it',
            make(W, H, s) {
                const g = shape(W, H);
                const words = [LABEL({ text: s.photoLabel }), HEAD({ text: s.photoHead, size: pick(g, 54, 60, 66, 80) }), SUB({ text: s.sub, size: pick(g, 28, 30, 32, 38) })];
                if (g.land) {
                    column(words, 0.55, 0.4, [0.12, 0.8], { g });
                    return { bg: PAGE, layers: [P({ name: 'Photo', frame: 'kit', x: 0.04, y: 0.08, w: 0.46, h: 0.84 }), ...words, LOGO({ x: 0.55, y: 0.85, w: 0.3, size: 32 })] };
                }
                const ph = pick(g, 0, 0.44, 0.47, 0.5);
                const photo = P({ name: 'Photo', frame: 'kit', x: g.M, y: 0.045, w: g.CW, h: ph });
                column(words, g.M, g.CW, [0.045 + ph + 0.04, g.tall ? 0.87 : 0.875], { g });
                return { bg: PAGE, layers: [photo, ...words, LOGO({ x: g.M, y: g.tall ? 0.92 : g.square ? 0.9 : 0.905, w: 0.4, size: 34 })] };
            },
        },
        libbold: {
            label: 'Bold take + round photo', hint: 'A strong line, the photo in a circle',
            make(W, H, s) {
                const g = shape(W, H);
                const words = [LABEL({ text: s.label }), HEAD({ text: s.headline, size: pick(g, 64, 74, 82, 98) }), SUB({ text: s.sub, size: pick(g, 30, 32, 36, 40) })];
                if (g.land) {
                    const pw = 0.3, ph = g.sq(pw);
                    column(words, g.M, 0.56, [0.2, 0.88], { g });
                    return { bg: PAGE, layers: [P({ name: 'Photo', circle: true, shadow: true, x: 0.65, y: 0.5 - ph / 2, w: pw, h: ph }), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 34 }), ...words] };
                }
                const pw = pick(g, 0, 0.3, 0.34, 0.42), ph = g.sq(pw);
                const photo = P({ name: 'Photo', circle: true, shadow: true, x: 1 - g.M - pw, y: 0.04, w: pw, h: ph });
                column(words, g.M, g.CW, [0.04 + ph + 0.05, g.tall ? 0.92 : 0.93], { g });
                return { bg: PAGE, layers: [photo, LOGO({ x: g.M, y: 0.06, w: 0.4, size: 38 }), ...words] };
            },
        },
        libtips: {
            label: 'Three tips + photo', hint: 'A photo, a title and three numbered tips',
            make(W, H, s) {
                const g = shape(W, H);
                const st = photoStrip(g, pick(g, 0, 0.24, 0.27, 0.3));
                const words = [
                    LABEL({ text: s.tipsLabel }),
                    HEAD({ text: s.tipsHead, size: pick(g, 50, 60, 66, 76) }),
                    LIST({ name: 'Tips', items: (s.tips || []).slice(0, 3), marker: 'number', style: 'cards', size: pick(g, 25, 32, 35, 38), gap: 18 }),
                ];
                column(words, st.col.x, st.col.w, st.range, { g });
                return { bg: PAGE, layers: [...st.layers, ...words] };
            },
        },
        libmyth: {
            label: 'Myth vs fact + photo', hint: 'A photo, the myth crossed out, the fact',
            make(W, H, s) {
                const g = shape(W, H);
                const st = photoStrip(g, pick(g, 0, 0.24, 0.27, 0.3));
                const label = LABEL({ text: s.mythLabel }), head = HEAD({ text: s.mythHead, size: pick(g, 50, 60, 66, 76) });
                column([label, head], st.col.x, st.col.w, st.range, { g });
                const size = pick(g, 27, 33, 36, 40);
                const a = badgeRow(g, st.col.x, st.col.w, '✕', s.myth, head.id, 40, { tone: 'no', role: 'point1', name: 'Myth', size });
                const b = badgeRow(g, st.col.x, st.col.w, '✓', s.fact, a[0].id, 20, { tone: 'ok', role: 'point2', name: 'Fact', size: size + 2, cardTone: 'hl', text: { font: 'heading', weight: 800 } });
                return { bg: PAGE, layers: [...st.layers, label, head, ...a, ...b] };
            },
        },
        libask: {
            label: 'Question + photo', hint: 'A photo, a question, two answers to pick',
            make(W, H, s) {
                const g = shape(W, H);
                const st = photoStrip(g, pick(g, 0, 0.26, 0.3, 0.32));
                const label = LABEL({ text: s.pollLabel }), head = HEAD({ text: s.question, size: pick(g, 56, 66, 74, 86) });
                column([label, head], st.col.x, st.col.w, st.range, { g });
                const size = pick(g, 30, 36, 40, 44);
                const a = badgeRow(g, st.col.x, st.col.w, 'A', s.optA, head.id, 40, { role: 'point1', name: 'Answer A', size, text: { font: 'heading', weight: 800 } });
                const b = badgeRow(g, st.col.x, st.col.w, 'B', s.optB, a[0].id, 18, { role: 'point2', name: 'Answer B', size, text: { font: 'heading', weight: 800 } });
                const foot = SUB({ name: 'Ask', role: 'ask', text: s.libFoot || s.pollFoot, x: st.col.x, w: st.col.w, size: pick(g, 26, 28, 30, 34), after: b[0].id, gap: 34 });
                return { bg: PAGE, layers: [...st.layers, label, head, ...a, ...b, foot] };
            },
        },
        libquote: {
            label: 'Quote on a photo', hint: 'A darkened photo, the quote and who said it',
            make(W, H, s) {
                const g = shape(W, H);
                const words = [
                    T({ name: 'Quote mark', text: '“', size: pick(g, 120, 140, 160, 180), weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.8 }),
                    HEAD({ role: 'quote', text: s.quote, size: pick(g, 50, 56, 62, 74), color: 'k.onDark', shadow: true, gap: 0 }),
                    T({ name: 'Name', role: 'name', text: '— ' + s.name, size: pick(g, 28, 30, 32, 36), weight: 700, font: 'body', color: 'white@0.88', hl: '', gap: 30 }),
                ];
                column(words, g.M + (g.land ? 0.06 : 0), g.CW - (g.land ? 0.12 : 0), pick(g, [0.12, 0.84], [0.13, 0.86], [0.13, 0.87], [0.14, 0.86]), { g, center: true });
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Darken', x: 0, y: 0, w: 1, h: 1, fill: 'black@0.62' }),
                        ...words,
                        LOGOC(g, { y: g.tall ? 0.92 : g.land ? 0.88 : 0.9, white: 'light', size: g.land ? 32 : 36 }),
                    ],
                };
            },
        },
        libquote2: {
            label: 'Photo + quote', hint: 'A photo beside or above the quote',
            make(W, H, s) {
                const g = shape(W, H);
                const st = photoStrip(g, pick(g, 0, 0.34, 0.38, 0.4));
                const words = [
                    T({ name: 'Quote mark', text: '“', size: pick(g, 110, 110, 130, 150), weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.8 }),
                    T({ name: 'Quote', role: 'quote', text: s.quote, size: pick(g, 42, 50, 54, 60), weight: 700, font: 'body', italic: true, color: 'k.ink', lh: 1.3, gap: 0 }),
                    T({ name: 'Name', role: 'name', text: '— ' + s.name, size: pick(g, 26, 28, 30, 34), weight: 800, color: 'k.muted', hl: '', gap: 26 }),
                ];
                column(words, st.col.x, st.col.w, st.range, { g });
                return { bg: PAGE, layers: [...st.layers, ...words] };
            },
        },
    });

    /**
     * Takes layers out of a design: a card goes with the row it holds, and a
     * layer that followed a dropped one takes its place (its position, or
     * what it followed).
     */
    function dropLayers(doc, ids) {
        const gone = new Set(ids);
        for (const L of doc.layers) {
            if (Array.isArray(L.wrap) && L.wrap.some((id) => gone.has(id))) {
                gone.add(L.id);
                L.wrap.forEach((id) => gone.add(id));
            }
        }
        if (!gone.size) return;
        const byId = new Map(doc.layers.map((L) => [L.id, L]));
        // what a follower of a dropped layer follows instead (a card: what its first row follows)
        const lead = (X) => (Array.isArray(X.wrap) && byId.get(X.wrap[0])) || X;
        for (let pass = 0; pass < 10; pass++) {
            let moved = false;
            for (const F of doc.layers) {
                if (gone.has(F.id) || !F.after || !gone.has(F.after)) continue;
                const X = lead(byId.get(F.after));
                if (X.after) {
                    F.after = X.after;
                    if (X.gap !== undefined) F.gap = X.gap;
                } else {
                    delete F.after;
                    delete F.gap;
                    F.y = X.y;
                    if (X.vcenter) F.vcenter = X.vcenter.slice();
                }
                moved = true;
            }
            if (!moved) break;
        }
        doc.layers = doc.layers.filter((L) => !gone.has(L.id));
    }
    D.dropLayers = dropLayers;

    /**
     * A post's words and photo into a design (made from one of the templates
     * above, or any). Since 2026-12-09 (the AI post maker) also the body, the
     * button (cta) and, left empty, a person's role, a number or details: a
     * part with no words is taken out.
     */
    D.libFill = function (doc, words, mediaId) {
        const w = words || {};
        const pts = (Array.isArray(w.points) ? w.points : []).map((p) => String(p || '').trim()).filter(Boolean);
        const name = String(w.name || '').trim();
        const map = {
            label: w.label, headline: w.headline, sub: w.sub, quote: w.quote,
            name: name ? (/^[—-]/.test(name) ? name : '— ' + name) : '',
            point1: pts[0], point2: pts[1], point3: pts[2],
            body: w.body, cta: w.cta, role: w.role, number: w.number, details: w.details,
        };
        const drop = [];
        for (const L of doc.layers) {
            if (L.type === 'image' && /^photo/.test(L.role || '')) L.mediaId = mediaId ? Number(mediaId) : null;
            if (L.type === 'list' && L.role === 'points') {
                if (pts.length) L.items = pts.slice(0, 6);
                else drop.push(L.id);
            }
            if (L.type === 'text' && L.role && Object.prototype.hasOwnProperty.call(map, L.role)) {
                const v = String(map[L.role] || '').trim();
                if (v) L.text = v;
                else if (L.role !== 'headline' && L.role !== 'quote') drop.push(L.id);
            }
        }
        dropLayers(doc, drop);
        return doc;
    };

    /** A post's design at W×H for its company. */
    D.libDoc = function (template, W, H, brandId, words, mediaId) {
        const doc = D.fromTemplate(D.TEMPLATES[template] ? template : 'libtop', W, H, null, brandId);
        return D.libFill(doc, words, mediaId);
    };

    /** The roles D.libFill fills (a layer with another role keeps the template's sample words). */
    D.LIB_ROLES = ['label', 'headline', 'sub', 'quote', 'name', 'point1', 'point2', 'point3', 'body', 'cta', 'role', 'number', 'details', 'website', 'ask'];

    /**
     * 2026-12-09: does a template take a post's words cleanly? Every text it
     * draws has a role libFill fills (or a short fixed mark such as "VS" or a
     * quote sign), its lists take the points, it has no chart, table, calendar
     * or card; `photo` says whether it shows a photo. The AI post maker offers
     * only these.
     */
    D.libFits = function (template) {
        const tpl = D.TEMPLATES[template];
        if (!tpl || tpl.group === 'ph') return null;
        let doc;
        try {
            doc = D.fromTemplate(template, 1080, 1350, null, null);
        } catch (e) {
            return null;
        }
        let photo = false;
        for (const L of doc.layers) {
            if (L.type === 'image') {
                if (/^photo/.test(L.role || '') && !/^photo\d/.test(L.role || '')) photo = true;
                else return null; // a second or third photo, a screenshot...
            } else if (L.type === 'text') {
                const t = String(L.text || '').trim();
                if (L.role ? D.LIB_ROLES.indexOf(L.role) === -1 : t.replace(/\{[a-z]+\}/g, '').length > 6) return null;
            } else if (L.type === 'list') {
                if (L.role !== 'points') return null;
            } else if (L.type !== 'shape' && L.type !== 'logo' && L.type !== 'deco') {
                return null;
            }
        }
        return { photo, roles: doc.layers.map((L) => L.role).filter(Boolean) };
    };
})();
