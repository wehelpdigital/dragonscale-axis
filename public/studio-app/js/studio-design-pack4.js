/*
 * DS AXIS Studio: Post designer templates, pack 4 (2026-12-09): tall photos and
 * "you + speech bubbles". The user: "templates that has vertical images in
 * it ... also templates with background images of you, a person, with
 * bubbles to say something, or show data of something".
 *
 *   photo  tall (vertical) photo boxes: taller than wide on every canvas
 *          (square, portrait, story, landscape)
 *   talk   your photo fills the post; speech bubbles (shape 'bubble') say
 *          the words, or a chart / numbers sit beside you. Bubbles keep to
 *          the top, the foot and the left side (you stand right of the
 *          middle when a column of bubbles needs the room), so a face
 *          stays clear. Wide posts: the photo on the right, the words on
 *          the dark left side.
 *
 * Photo boxes fill with the newest library photo; click one to choose another.
 */
(function () {
    'use strict';

    const D = window.Studio.D;
    const { T, HEAD, SUB, LABEL, BUTTON, S, PANEL, P, LOGO, LOGOC, PAGE, geo, column, CHART, LIST } = D.B;

    /** The height (a share of H) of a box `w` wide (a share of W) that is k times taller than wide. */
    const tallH = (g, w, k) => g.sq(w) * k;
    /** The width (a share of W) of a box `h` high (a share of H) that is k times taller than wide. */
    const tallW = (g, h, k) => h / g.sq(1) / k;
    const near = (g) => !g.land && !g.tall && g.sq(1) > 0.9; // a square-ish canvas

    // ------------------------------------------------------------------
    // Tall photos
    // ------------------------------------------------------------------

    D.addTemplates('photo', {
        vtside: {
            label: 'Tall photo + words', hint: 'A tall, vertical photo in the brand frame, the words beside it',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    LABEL({ text: s.vtLabel }),
                    HEAD({ text: s.vtHead, size: g.land ? 56 : g.tall ? 84 : 60 }),
                    SUB({ text: s.vtSub, size: g.land ? 28 : g.tall ? 40 : 32 }),
                    BUTTON({ text: s.vtCta, size: g.tall ? 36 : 30 }),
                ];
                if (g.land) {
                    const ph = 0.84, pw = tallW(g, ph, 1.25), cx = 0.05 + pw + 0.05;
                    column(words, cx, 1 - cx - g.M, [0.2, 0.9], { g });
                    return { bg: PAGE, layers: [P({ name: 'Tall photo', frame: 'kit', x: 0.05, y: 0.08, w: pw, h: ph }), LOGO({ x: cx, y: 0.07, w: 0.3, size: 32 }), ...words] };
                }
                if (g.tall) {
                    const pw = 0.66, ph = Math.min(0.46, tallH(g, pw, 1.4));
                    column(words, g.M, g.CW, [0.1 + ph + 0.04, 0.95], { g, center: true });
                    return { bg: PAGE, layers: [LOGOC(g, { y: 0.035, size: 36 }), P({ name: 'Tall photo', frame: 'kit', x: (1 - pw) / 2, y: 0.1, w: pw, h: ph }), ...words] };
                }
                const pw = 0.44, ph = Math.min(0.8, tallH(g, pw, 2)), cx = 0.06 + pw + 0.05;
                column(words, cx, 1 - cx - 0.06, [0.17, 0.9], { g });
                return { bg: PAGE, layers: [P({ name: 'Tall photo', frame: 'kit', x: 0.06, y: (1 - ph) / 2, w: pw, h: ph }), LOGO({ x: cx, y: (1 - ph) / 2, w: 1 - cx - 0.06, size: 30 }), ...words] };
            },
        },
        vtbleed: {
            label: 'Tall photo, edge to edge', hint: 'A tall, vertical photo down one side of the post, the words on the other',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.vtbLabel }), HEAD({ text: s.vtbHead, size: g.land ? 58 : g.tall ? 86 : 64 }), SUB({ text: s.vtbSub, size: g.land ? 28 : g.tall ? 40 : 32 })];
                if (g.tall) {
                    const ph = 0.68;
                    column(words, g.M, g.CW, [ph + 0.04, 0.9], { g });
                    return {
                        bg: PAGE,
                        layers: [
                            P({ name: 'Tall photo', x: 0, y: 0, w: 1, h: ph }),
                            S({ name: 'Shade', x: 0, y: 0, w: 1, h: 0.12, fill: 'black@0.45', fill2: 'black@0', angle: 90 }),
                            LOGO({ x: g.M, y: 0.03, w: 0.42, size: 38, white: 'light' }),
                            ...words,
                        ],
                    };
                }
                const pw = g.land ? tallW(g, 1, 1.3) : 0.47;
                column(words, g.M, 1 - pw - g.M - 0.05, g.land ? [0.22, 0.9] : [0.18, 0.88], { g });
                return { bg: PAGE, layers: [P({ name: 'Tall photo', x: 1 - pw, y: 0, w: pw, h: 1 }), LOGO({ x: g.M, y: 0.07, w: Math.min(0.36, 1 - pw - g.M - 0.05), size: g.land ? 32 : 34 }), ...words] };
            },
        },
        vtcard: {
            label: 'Tall photo card', hint: 'One big tall, vertical photo, the headline on a card over its foot',
            make(W, H, s) {
                const g = geo(W, H);
                const pad = 44;
                const words = [LABEL({ text: s.vtcLabel }), HEAD({ text: s.vtcHead, size: g.land ? 52 : g.tall ? 78 : 58, color: 'k.panelInk' })];
                if (g.land) {
                    const ph = 0.84, pw = tallW(g, ph, 1.3);
                    const photo = P({ name: 'Tall photo', frame: 'kit', x: 0.06, y: 0.08, w: pw, h: ph });
                    const cx = 0.06 + pw - 0.05, cw = Math.min(0.5, 0.95 - cx);
                    column(words, cx + g.fx(pad + 6), cw - g.fx(pad + 6) * 2, [0.18, 0.82], { g });
                    const card = PANEL({ name: 'Card', x: cx, w: cw, wrap: words.map((L) => L.id), pad });
                    return { bg: PAGE, layers: [photo, card, ...words, LOGO({ x: 0.95 - 0.3, y: 0.86, w: 0.3, size: 30, align: 'right' })] };
                }
                const pw = g.tall ? 0.72 : near(g) ? 0.46 : 0.56;
                const ph = Math.min(g.tall ? 0.64 : near(g) ? 0.6 : 0.64, tallH(g, pw, g.tall ? 1.6 : 1.32));
                const photo = P({ name: 'Tall photo', frame: 'kit', x: (1 - pw) / 2, y: g.tall ? 0.07 : 0.05, w: pw, h: ph });
                const cx = g.tall ? 0.1 : 0.12, cw = 1 - cx * 2;
                column(words, cx + g.fx(pad + 6), cw - g.fx(pad + 6) * 2, null, { g, center: true });
                words[0].y = photo.y + ph - g.fy(90) + g.fy(pad);
                const card = PANEL({ name: 'Card', x: cx, w: cw, wrap: words.map((L) => L.id), pad });
                return { bg: PAGE, layers: [photo, card, ...words, LOGOC(g, { y: g.tall ? 0.925 : near(g) ? 0.915 : 0.92, size: 32 })] };
            },
        },
        vtquote: {
            label: 'Tall photo + quote', hint: 'A tall, vertical photo of them, their words beside it',
            make(W, H, s) {
                const g = geo(W, H);
                const mark = T({ name: 'Quote mark', text: '“', size: g.land ? 140 : 170, weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.9 });
                const q = T({ name: 'Quote', role: 'quote', text: s.quote, size: g.land ? 40 : g.tall ? 58 : 44, weight: 700, font: 'body', color: 'k.ink', lh: 1.3, gap: -40 });
                const name = T({ name: 'Name', role: 'name', text: s.name, size: g.land ? 30 : g.tall ? 40 : 34, weight: 800, color: 'k.ink', hl: '', gap: 30 });
                const words = [mark, q, name];
                if (g.land) {
                    const ph = 0.84, pw = tallW(g, ph, 1.25), cx = 0.05 + pw + 0.055;
                    column(words, cx, 1 - cx - g.M, [0.14, 0.82], { g });
                    return { bg: PAGE, layers: [P({ name: 'Tall photo', frame: 'kit', x: 0.05, y: 0.08, w: pw, h: ph }), ...words, LOGO({ x: cx, y: 0.86, w: 0.3, size: 30 })] };
                }
                if (g.tall) {
                    const pw = 0.68, ph = Math.min(0.52, tallH(g, pw, 1.4));
                    column(words, g.M + 0.02, g.CW - 0.04, [0.06 + ph + 0.03, 0.89], { g, center: true });
                    return { bg: PAGE, layers: [P({ name: 'Tall photo', frame: 'kit', x: (1 - pw) / 2, y: 0.06, w: pw, h: ph }), ...words, LOGOC(g, { y: 0.925, size: 34 })] };
                }
                const pw = 0.42, ph = Math.min(0.8, tallH(g, pw, 2)), cx = 0.06 + pw + 0.055;
                column(words, cx, 1 - cx - 0.06, [0.12, 0.84], { g });
                return { bg: PAGE, layers: [P({ name: 'Tall photo', frame: 'kit', x: 0.06, y: (1 - ph) / 2, w: pw, h: ph }), ...words, LOGO({ x: cx, y: (1 + ph) / 2 - g.fy(44), w: 1 - cx - 0.06, size: 28 })] };
            },
        },
        vt2: {
            label: 'Two tall photos', hint: 'Two tall, vertical photos side by side, a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.vt2Label }), HEAD({ text: s.vt2Head, size: g.land ? 54 : g.tall ? 72 : 62 })];
                const gap = 0.022;
                if (g.land) {
                    const ph = 0.84, pw = Math.min(0.29, tallW(g, ph, 1.5)), x0 = 1 - g.M - (pw * 2 + gap);
                    column(words, g.M, x0 - g.M - 0.04, [0.22, 0.86], { g });
                    const photos = [0, 1].map((i) => P({ name: 'Tall photo ' + (i + 1), role: i ? 'photo2' : 'photo', frame: 'kit', x: x0 + i * (pw + gap), y: 0.08, w: pw, h: ph }));
                    return { bg: PAGE, layers: [LOGO({ x: g.M, y: 0.07, w: 0.28, size: 30 }), ...words, ...photos] };
                }
                column(words, g.M, g.CW, [0.05, g.tall ? 0.24 : 0.27], { g });
                const top = g.tall ? 0.27 : near(g) ? 0.31 : 0.29, bottom = g.tall ? 0.86 : 0.875;
                const pw = (g.CW - gap) / 2, ph = Math.min(bottom - top - (g.tall ? 0.07 : 0), tallH(g, pw, g.tall ? 2.35 : 1.9));
                const photos = [0, 1].map((i) => P({ name: 'Tall photo ' + (i + 1), role: i ? 'photo2' : 'photo', frame: 'kit', x: g.M + i * (pw + gap), y: top, w: pw, h: ph }));
                const layers = [...words, ...photos];
                if (g.tall) {
                    const sub = SUB({ text: s.vt2Sub, size: 40 });
                    column([sub], g.M, g.CW, null, { g, center: true, after: photos[0] });
                    sub.gap = 50;
                    layers.push(sub);
                }
                layers.push(LOGOC(g, { y: g.tall ? 0.925 : near(g) ? 0.915 : 0.92, size: 30 }));
                return { bg: PAGE, layers };
            },
        },
        vt3: {
            label: 'Three tall photos', hint: 'A strip of three tall, vertical photos, a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.vt3Label }), HEAD({ text: s.vt3Head, size: g.land ? 52 : g.tall ? 72 : 62 })];
                const gap = g.land ? 0.014 : 0.02;
                if (g.land) {
                    const ph = 0.84, pw = Math.min(0.175, tallW(g, ph, 1.6)), x0 = 1 - g.M - (pw * 3 + gap * 2);
                    column(words, g.M, x0 - g.M - 0.035, [0.22, 0.86], { g });
                    const photos = [0, 1, 2].map((i) => P({ name: 'Tall photo ' + (i + 1), role: i ? 'photo' + (i + 1) : 'photo', frame: 'kit', x: x0 + i * (pw + gap), y: 0.08, w: pw, h: ph }));
                    return { bg: PAGE, layers: [LOGO({ x: g.M, y: 0.07, w: 0.26, size: 30 }), ...words, ...photos] };
                }
                column(words, g.M, g.CW, [0.05, g.tall ? 0.24 : 0.27], { g });
                const top = g.tall ? 0.27 : near(g) ? 0.31 : 0.29, bottom = g.tall ? 0.86 : 0.875;
                const pw = (g.CW - gap * 2) / 3, ph = Math.min(bottom - top - (g.tall ? 0.07 : 0), tallH(g, pw, g.tall ? 3.1 : 2.3));
                const photos = [0, 1, 2].map((i) => P({ name: 'Tall photo ' + (i + 1), role: i ? 'photo' + (i + 1) : 'photo', frame: 'kit', x: g.M + i * (pw + gap), y: top, w: pw, h: ph }));
                const layers = [...words, ...photos];
                if (g.tall) {
                    const sub = SUB({ text: s.vt3Sub, size: 40 });
                    column([sub], g.M, g.CW, null, { g, center: true, after: photos[0] });
                    sub.gap = 50;
                    layers.push(sub);
                }
                layers.push(LOGOC(g, { y: g.tall ? 0.925 : near(g) ? 0.915 : 0.92, size: 30 }));
                return { bg: PAGE, layers };
            },
        },
    });

    // ------------------------------------------------------------------
    // You + speech bubbles (your photo is the page)
    // ------------------------------------------------------------------

    /**
     * Your photo as the page. Square, portrait and story: the whole post
     * (side: true runs the box past the right edge, so you stand right of
     * the middle and the bubbles have the left side). Wide: the photo takes
     * the right side and fades into the dark on the left, where the words go.
     * A soft shade at the foot for the logo (and at the top with top: true).
     */
    const DARK = '#111216'; // the wide post's left side
    function personPage(g, o) {
        o = o || {};
        if (g.land) {
            const out = [
                P({ name: 'Your photo', x: 0.36, y: 0, w: 0.64, h: 1 }),
                S({ name: 'Shade', x: 0.355, y: 0, w: 0.3, h: 1, fill: DARK, fill2: DARK + '@0', angle: 0 }),
            ];
            if (o.top) out.push(S({ name: 'Shade', x: 0.36, y: 0, w: 0.64, h: 0.22, fill: 'black@0.55', fill2: 'black@0', angle: 90 }));
            return out;
        }
        const out = [
            P({ name: 'Your photo', x: 0, y: 0, w: o.side ? (g.tall ? 1.5 : 1.34) : 1, h: 1 }),
            S({ name: 'Shade', x: 0, y: 0.72, w: 1, h: 0.28, fill: 'black@0', fill2: 'black@0.6', angle: 90 }),
        ];
        if (o.top) out.push(S({ name: 'Shade', x: 0, y: 0, w: 1, h: 0.2, fill: 'black@0.55', fill2: 'black@0', angle: 90 }));
        return out;
    }
    const BUBBLE = (p) => S(Object.assign({ name: 'Speech bubble', shape: 'bubble', fill: 'k.panel', shadow: true, tail: 'br', tailLen: 50, radius: 46, pad: 42 }, p));
    /** Words in the brand's card colours (bubble 'k.panel'), or its button colours ('k.btn'). */
    const INK = { panel: 'k.panelInk', btn: 'k.btnInk' };
    /**
     * A bubble around words: they flow down inside it. box: x, w, and y (the
     * bubble's top), or o.after (a layer id) + o.gap (px) to follow it.
     * Returns [bubble, ...words].
     */
    function bubbleAround(g, words, box, o) {
        o = o || {};
        const pad = o.pad || 42;
        const padX = g.fx(o.padX || pad + 8);
        column(words, box.x + padX, box.w - padX * 2, null, { g, center: !!o.center });
        if (o.after) {
            words[0].after = o.after;
            words[0].gap = o.gap;
        } else words[0].y = box.y + g.fy(pad);
        const b = BUBBLE(Object.assign({ x: box.x, w: box.w, wrap: words.map((L) => L.id), pad }, o.bubble || {}));
        return [b, ...words];
    }
    /** The logo at the foot (left; right: true on the right). Wide: always left, on the dark side. */
    const footLogo = (g, right) => (g.land
        ? LOGO({ x: 0.045, y: 0.87, w: 0.28, size: 30, white: 'light' })
        : LOGO(Object.assign({ y: g.tall ? 0.93 : 0.905, w: 0.38, size: 34, white: 'light' }, right ? { x: 1 - g.M - 0.38, align: 'right' } : { x: g.M })));
    /** The main bubble: the top left (wide: the dark left side). */
    const topLeft = (g, wide) => (g.land ? { x: 0.045, y: 0.1, w: wide ? 0.5 : 0.44 } : { x: 0.05, y: g.tall ? 0.06 : 0.05, w: wide ? 0.84 : g.tall ? 0.74 : 0.62 });
    /** The tail toward you: down from a bubble above you; on a wide post, out of its right side. */
    const toYou = (g) => (g.land ? 'rb' : 'br');
    const dark = { fill: DARK };

    D.addTemplates('talk', {
        saybig: {
            label: 'You + speech bubble', hint: 'Your photo fills the post; a big speech bubble says it',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    HEAD({ text: s.bbSay, size: g.land ? 50 : g.tall ? 62 : near(g) ? 50 : 54, color: INK.panel }),
                    SUB({ text: s.bbSaySub, size: g.land ? 26 : 32, color: 'k.panelMuted', gap: 20 }),
                ];
                const box = g.land ? topLeft(g) : { x: 0.05, y: g.tall ? 0.06 : 0.05, w: g.tall ? 0.78 : near(g) ? 0.74 : 0.7 };
                return { bg: dark, layers: [...personPage(g), ...bubbleAround(g, words, box, { bubble: { tail: toYou(g) } }), footLogo(g)] };
            },
        },
        sayqa: {
            label: 'Question + your answer', hint: 'Two speech bubbles on your photo: the question, then your answer in the brand colour',
            make(W, H, s) {
                const g = geo(W, H);
                const ask = [HEAD({ text: s.bbAsk, size: g.land ? 44 : g.tall ? 58 : 52, color: INK.panel })];
                const answer = [SUB({ text: s.bbAnswer, size: g.land ? 30 : g.tall ? 42 : 38, weight: 700, color: INK.btn, lh: 1.25 })];
                const q = bubbleAround(g, ask, topLeft(g), { bubble: { tail: g.land ? 'rt' : 'bl' } });
                const a = g.land
                    ? bubbleAround(g, answer, { x: 0.1, w: 0.42 }, { after: ask[0].id, gap: 42 * 2 + 46, bubble: { fill: 'k.btn', tail: 'rb', name: 'Answer bubble' } })
                    : bubbleAround(g, answer, g.tall ? { x: 0.2, y: 0.69, w: 0.75 } : near(g) ? { x: 0.38, y: 0.64, w: 0.57 } : { x: 0.33, y: 0.66, w: 0.62 }, { bubble: { fill: 'k.btn', tail: 'tl', name: 'Answer bubble' } });
                return { bg: dark, layers: [...personPage(g), ...q, ...a, footLogo(g)] };
            },
        },
        say3: {
            label: '3 speech bubbles', hint: 'Three short things you say, in bubbles down one side of your photo',
            make(W, H, s) {
                const g = geo(W, H);
                const head = T({ name: 'Headline', role: 'headline', text: s.bb3Head, x: g.land ? 0.045 : g.M, y: g.land ? 0.08 : 0.05, w: g.land ? 0.5 : g.CW, size: g.land ? 34 : g.tall ? 38 : 40, weight: 900, color: INK.btn, hl: '', bg: 'k.btn', pill: true, fitW: true, padX: 0.8, padY: 0.4 });
                const pad = 32;
                const pts = (s.bb3Points || []).slice(0, 3).map((t, i) => T({ name: 'Point ' + (i + 1), role: 'point' + (i + 1), text: t, size: g.land ? 30 : g.tall ? 36 : near(g) ? 32 : 34, weight: 700, font: 'body', color: INK.panel, lh: 1.25 }));
                const cx = g.land ? 0.045 : 0.05, cw = g.land ? 0.42 : near(g) ? 0.42 : 0.44;
                const padX = g.fx(pad + 8);
                column(pts, cx + padX, cw - padX * 2, g.land ? [0.24, 0.84] : [g.tall ? 0.15 : 0.17, g.tall ? 0.86 : 0.84], { g });
                pts.forEach((L, i) => { if (i) L.gap = pad * 2 + 34; });
                const layers = [...personPage(g, { side: true })];
                pts.forEach((L, i) => layers.push(BUBBLE({ name: 'Bubble ' + (i + 1), x: cx, w: cw, wrap: [L.id], pad, tail: 'rc', tailLen: 40, radius: 38 }), L));
                layers.push(head, footLogo(g, true));
                return { bg: dark, layers };
            },
        },
        sayquote: {
            label: 'Your quote in a bubble', hint: 'Your words in a speech bubble, your name under them',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    T({ name: 'Quote mark', text: '“', size: g.land ? 100 : 120, weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.85 }),
                    T({ name: 'Quote', role: 'quote', text: s.bbQuote, size: g.land ? 36 : g.tall ? 50 : 42, weight: 700, font: 'body', color: INK.panel, lh: 1.3, gap: -30 }),
                    T({ name: 'Name', role: 'name', text: s.bbName, size: g.land ? 26 : g.tall ? 34 : 30, weight: 800, color: 'k.panelMuted', hl: '', gap: 22 }),
                ];
                return { bg: dark, layers: [...personPage(g), ...bubbleAround(g, words, topLeft(g, true), { pad: 44, bubble: { tail: g.land ? 'rb' : 'bl', tailLen: 54 } }), footLogo(g, true)] };
            },
        },
        saynum: {
            label: 'You + a big number', hint: 'A speech bubble with one big number and what it means',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    LABEL({ text: s.bbNumLabel }),
                    T({ name: 'Number', role: 'number', text: '*' + s.bbNum + '*', size: g.land ? 120 : g.tall ? 170 : near(g) ? 130 : 150, weight: 900, color: INK.panel, lh: 1, gap: 16 }),
                    T({ name: 'What it means', role: 'sub', text: s.bbNumLine, size: g.land ? 28 : g.tall ? 38 : 34, weight: 700, font: 'body', color: INK.panel, lh: 1.25, gap: 14 }),
                ];
                const box = g.land ? { x: 0.045, y: 0.1, w: 0.42 } : { x: 0.05, y: g.tall ? 0.06 : 0.05, w: g.tall ? 0.7 : near(g) ? 0.55 : 0.58 };
                return { bg: dark, layers: [...personPage(g), ...bubbleAround(g, words, box, { bubble: { tail: toYou(g) } }), footLogo(g)] };
            },
        },
        saychart: {
            label: 'You + a chart', hint: 'Your photo with a speech bubble and a bar chart in a brand card',
            make(W, H, s) {
                const g = geo(W, H);
                const head = [HEAD({ text: s.bbChartHead, size: g.land ? 42 : g.tall ? 56 : 48, color: INK.panel })];
                const box = g.land ? { x: 0.045, y: 0.07, w: 0.44 } : { x: 0.05, y: g.tall ? 0.05 : 0.045, w: 0.54 };
                const bubble = bubbleAround(g, head, box, { pad: 36, bubble: { tail: toYou(g), tailLen: 44 } });
                const data = { name: 'Bar chart', chart: 'bar', data: s.bbChartData, suffix: s.bbChartSuffix || '', card: true };
                const chart = g.land
                    ? CHART(Object.assign(data, { x: 0.045, y: 0.45, w: 0.44, h: 0.47, size: 24 }))
                    : CHART(Object.assign(data, { x: g.M, w: g.CW, y: g.tall ? 0.68 : near(g) ? 0.64 : 0.66, h: g.tall ? 0.24 : near(g) ? 0.3 : 0.27, size: g.tall ? 28 : 26 }));
                const logo = LOGO({ x: 1 - (g.land ? 0.045 : g.M) - 0.3, y: g.land ? 0.07 : 0.05, w: 0.3, size: g.land ? 30 : 34, white: 'light', align: 'right' });
                return { bg: dark, layers: [...personPage(g, { top: true }), ...bubble, chart, logo] };
            },
        },
        saystats: {
            label: 'You + 3 numbers', hint: 'Your photo with a speech bubble and three numbers in cards down one side',
            make(W, H, s) {
                const g = geo(W, H);
                const head = [HEAD({ text: s.bbStatsHead, size: g.land ? 40 : g.tall ? 54 : 46, color: INK.panel })];
                const box = g.land ? { x: 0.045, y: 0.07, w: 0.44 } : { x: 0.05, y: g.tall ? 0.05 : 0.045, w: g.tall ? 0.56 : near(g) ? 0.5 : 0.52 };
                const bubble = bubbleAround(g, head, box, { pad: 36, bubble: { tail: 'rb', tailLen: 40 } });
                const list = LIST({ name: 'Numbers', role: 'stats', items: s.bbStats, marker: 'none', style: 'cards', cols: 1, x: box.x, w: g.land ? 0.42 : near(g) ? 0.42 : 0.44, size: g.land ? 40 : g.tall ? 54 : near(g) ? 44 : 48, descScale: 0.5, weight: 900, pad: g.land ? 22 : 26, lh: 1.05, after: head[0].id, gap: 36 + 40 });
                return { bg: dark, layers: [...personPage(g, { side: true }), ...bubble, list, footLogo(g, true)] };
            },
        },
    });

    // ------------------------------------------------------------------
    // Sample words, in each company's voice
    // ------------------------------------------------------------------

    D.addSamples({
        generic: {
            vtLabel: 'NEW THIS WEEK', vtHead: 'Made for the way *you* work', vtSub: 'One short line that tells people more.', vtCta: 'Learn more →',
            vtbLabel: 'UP CLOSE', vtbHead: 'The details make the *difference*', vtbSub: 'A closer look at what we do.',
            vtcLabel: 'SPOTLIGHT', vtcHead: 'A moment worth *sharing*',
            vt2Label: 'THIS OR THAT', vt2Head: 'Two *favourites*, one week', vt2Sub: 'Which one is yours? Tell us 👇',
            vt3Label: 'HIGHLIGHTS', vt3Head: 'Our week in *three* photos', vt3Sub: 'More in the comments 👇',
            bbSay: 'Here\'s the *one thing* I wish I knew sooner', bbSaySub: 'Start small. Start today.',
            bbAsk: 'Is it *too late* to start?', bbAnswer: 'No. The best time was yesterday. The next best time is today.',
            bb3Head: '3 THINGS I ALWAYS SAY', bb3Points: ['Start before you feel ready.', 'Done beats perfect.', 'Ask for help early.'],
            bbQuote: 'Small steps every day beat one big push once a year.', bbName: 'Your name · Founder',
            bbNumLabel: 'DID YOU KNOW?', bbNum: '7 in 10', bbNumLine: 'customers read reviews before they buy',
            bbChartHead: 'What our customers *love* most', bbChartData: [['Fast service', 82], ['Fair prices', 74], ['Friendly team', 69]], bbChartSuffix: '%',
            bbStatsHead: 'Our year in *numbers*', bbStats: ['*500+* — happy customers', '*98%* — would recommend us', '*24h* — average reply'],
        },
        anee: {
            vtLabel: 'FIELD NOTES', vtHead: 'Ang *healthy* na palay, ganito ang itsura', vtSub: 'Week 8: green, tall and evenly spaced.', vtCta: 'Ask Anee →',
            vtbLabel: 'FROM THE FIELD', vtbHead: 'Every *tanim* tells a story', vtbSub: 'Snap a photo. Anee tells you what it needs.',
            vtcLabel: 'FARMER SPOTLIGHT', vtcHead: 'Meet *Aling Nena* of Isabela',
            vt2Label: 'BEFORE & AFTER', vt2Head: 'Same field, *two* seasons', vt2Sub: 'Planned with Anee, step by step.',
            vt3Label: 'FROM SEED TO HARVEST', vt3Head: 'Tatlong *stages* ng palay', vt3Sub: 'Planting, growing, harvest 🌾',
            bbSay: 'Hindi kailangang *hulaan* ang next step sa farm', bbSaySub: 'Anee tells you what to do and when.',
            bbAsk: 'Kailan ba dapat mag-*abono*?', bbAnswer: 'Depende sa stage ng palay. Anee sends the reminder, on time.',
            bb3Head: '3 BAGAY NA LAGI KONG SINASABI', bb3Points: ['Test your soil before you plant.', 'Log every task, kahit maliit.', 'Ask early, huwag nang hintayin.'],
            bbQuote: 'Ang magandang ani, nagsisimula sa magandang plano.', bbName: 'Mang Ramon · Palay farmer',
            bbNumLabel: 'ALAM MO BA?', bbNum: '40%', bbNumLine: 'ng ani can be lost to pests caught too late',
            bbChartHead: 'Ano ang *pinaka-worry* ng farmers?', bbChartData: [['Pests', 78], ['Weather', 71], ['Fertilizer cost', 64]], bbChartSuffix: '%',
            bbStatsHead: 'Anee in *numbers*', bbStats: ['*10,000* — farmers plan with Anee', '*31* — provinces', '*24/7* — answers sa field'],
        },
        dragonscale: {
            vtLabel: 'BEHIND THE SCENES', vtHead: 'Every board starts as a *sketch*', vtSub: 'From paper to a bright 3D battlefield.', vtCta: 'Play free',
            vtbLabel: 'UP CLOSE', vtbHead: 'Pieces made to be *played*', vtbSub: 'Bold colours, clear ranks, big fun.',
            vtcLabel: 'NEW BOARD', vtcHead: 'The *Volcano* map is here',
            vt2Label: 'THIS OR THAT', vt2Head: 'Which board is *your* favourite?', vt2Sub: 'Vote in the comments 👇',
            vt3Label: 'IN THE STUDIO', vt3Head: 'A game in *three* steps', vt3Sub: 'Sketch, build, play 🎮',
            bbSay: 'We make games you can *play together*', bbSaySub: 'Pick one up in a minute. Play for years.',
            bbAsk: 'Can I play with my *barkada*?', bbAnswer: 'Yes! Invite them and battle online, free.',
            bb3Head: '3 THINGS WE BELIEVE', bb3Points: ['Fun first, always.', 'Easy to learn, hard to master.', 'Better with friends.'],
            bbQuote: 'We build the games we wanted to play as kids.', bbName: 'The Dragon Scale team',
            bbNumLabel: 'BY THE NUMBERS', bbNum: '50K', bbNumLine: 'battles played on our boards',
            bbChartHead: 'What players *love* most', bbChartData: [['Bluffing', 84], ['Power-ups', 72], ['Playing friends', 69]], bbChartSuffix: '%',
            bbStatsHead: 'Our games in *numbers*', bbStats: ['*50,000* — battles played', '*222* — power-up cards', '*10 min* — a full match'],
        },
        johntugare: {
            vtLabel: 'AI BUILD', vtHead: 'An AI agent that books while you *sleep*', vtSub: 'Built on your own data, with a person checking it.', vtCta: "Let's talk →",
            vtbLabel: 'IN THE FIELD', vtbHead: 'AI built for *real* businesses', vtbSub: 'Not in a deck. In the work.',
            vtcLabel: 'NEW PROJECT', vtcHead: 'From *idea* to launch in 30 days',
            vt2Label: 'BEFORE & AFTER', vt2Head: 'Same team, *half* the busywork', vt2Sub: 'What AI took off their plate.',
            vt3Label: 'HOW I WORK', vt3Head: 'Map, build, *measure*', vt3Sub: 'Three steps, every project.',
            bbSay: 'Start with the task that eats the *most time*', bbSaySub: 'That\'s where AI pays for itself first.',
            bbAsk: 'Is AI *worth it* for a small business?', bbAnswer: 'If it saves your team 10 hours a week, yes. Measure hours, not demos.',
            bb3Head: '3 THINGS I TELL EVERY CLIENT', bb3Points: ['Ground the AI in your own data.', 'Automate the boring part first.', 'Measure hours saved.'],
            bbQuote: 'No endless pilots, and no AI for AI\'s sake.', bbName: 'John Tugare · AI solutions architect',
            bbNumLabel: 'TRACK RECORD', bbNum: '13+', bbNumLine: 'years building for the web',
            bbChartHead: 'Where AI saves the *most* hours', bbChartData: [['Lead replies', 40], ['Scheduling', 28], ['Reports', 22]], bbChartSuffix: '%',
            bbStatsHead: 'Results in *numbers*', bbStats: ['*13+* — years building for the web', '*11* — certifications', '*60+* — farm tools on anee.io'],
        },
        fridaytech: {
            vtLabel: 'TAMBAYAN NOTES', vtHead: 'Ang *setup* sa likod ng bawat episode', vtSub: 'Kape, mic, at maraming tabs.', vtCta: 'Join the tambayan →',
            vtbLabel: 'GADGET CHECK', vtbHead: 'Worth it ba ang *bagong* phone?', vtbSub: 'We tried it for a week. Here\'s the tea.',
            vtcLabel: 'NEW EPISODE', vtcHead: 'The *AI tools* episode is out',
            vt2Label: 'THIS OR THAT', vt2Head: 'iPhone or *Android*?', vt2Sub: 'Sagot sa comments 👇',
            vt3Label: 'THIS WEEK', vt3Head: 'Tatlong *apps* na sulit', vt3Sub: 'Full list sa episode 🎧',
            bbSay: 'Hindi mo kailangang maging *techie* para gumamit ng AI', bbSaySub: 'Start with one tool. Tara, kape muna.',
            bbAsk: 'Ano ang *best* free AI tool?', bbAnswer: 'Yung gagamitin mo talaga araw-araw. Try one this week.',
            bb3Head: '3 TECH TIPS NA LAGI KONG SINASABI', bb3Points: ['Update your apps, lagi.', 'Backup your photos weekly.', 'Use a password manager.'],
            bbQuote: 'One tech thing a week, and by December, ibang level ka na.', bbName: 'Friday Tech Tambayan',
            bbNumLabel: 'ALAM MO BA?', bbNum: '52', bbNumLine: 'Fridays a year of tech talk, kape included',
            bbChartHead: 'Saan ginagamit ng listeners ang *AI*?', bbChartData: [['Work emails', 64], ['School', 48], ['Side hustle', 37]], bbChartSuffix: '%',
            bbStatsHead: 'The tambayan in *numbers*', bbStats: ['*52* — episodes a year', '*1* — kape per episode', '*100%* — tech talk'],
        },
        touristguide: {
            vtLabel: 'TRAVEL NOTES', vtHead: 'A morning in *Siargao*, surf first', vtSub: 'Waves at sunrise, breakfast after.', vtCta: 'Read the guide →',
            vtbLabel: 'UP CLOSE', vtbHead: 'The *Rice Terraces* of the Cordilleras', vtbSub: 'Carved by hand, and still farmed today.',
            vtcLabel: 'NEW GUIDE', vtcHead: 'The *Palawan* guide is out',
            vt2Label: 'THIS OR THAT', vt2Head: 'El Nido or *Coron*?', vt2Sub: 'Tell us in the comments 👇',
            vt3Label: 'THIS WEEK', vt3Head: 'Three *dishes* to try in Cebu', vt3Sub: 'The full list is in the guide 🍽️',
            bbSay: 'You don\'t need to see *every* island on your first trip', bbSaySub: 'Pick two or three. Go slowly. Come back.',
            bbAsk: 'When is the *dry season*?', bbAnswer: 'Roughly December to May. Pack a light rain jacket either way.',
            bb3Head: '3 TRAVEL TIPS I ALWAYS GIVE', bb3Points: ['Keep a spare day for weather.', 'Carry small bills for rides.', 'Learn "salamat": thank you.'],
            bbQuote: 'Plan the big hops. Leave the rest of the day to the island.', bbName: 'TouristGuide.ph',
            bbNumLabel: 'DID YOU KNOW?', bbNum: '7,641', bbNumLine: 'islands, by the 2016 official count',
            bbChartHead: 'What you ask us about *most*', bbChartData: [['Getting around', 64], ['When to go', 48], ['What to eat', 37]], bbChartSuffix: '%',
            bbStatsHead: 'The Philippines in *numbers*', bbStats: ['*7,641* — islands', '*2* — official languages', '*1* — time zone, UTC+8'],
        },
        salpakan: {
            vtLabel: 'ON THE BOARD', vtHead: 'The *Spy* waits in the shadows', vtSub: 'Hidden ranks. Bold bluffs.', vtCta: 'Play free',
            vtbLabel: 'BATTLE READY', vtbHead: 'Hide your *Flag* well', vtbSub: 'One capture ends the war.',
            vtcLabel: 'NEW SEASON', vtcHead: 'Season 2 is *live*',
            vt2Label: 'THIS OR THAT', vt2Head: 'Spy or *General*?', vt2Sub: 'Vote in the comments 👇',
            vt3Label: 'HOW TO WIN', vt3Head: 'Hide, clash, *capture*', vt3Sub: 'Three moves to victory ⚔️',
            bbSay: 'Never trust a *quiet* piece', bbSaySub: 'It might be the Spy.',
            bbAsk: 'Who beats the *General*?', bbAnswer: 'The Spy. Every single time.',
            bb3Head: '3 RULES OF EVERY GENERAL', bb3Points: ['Guard your Flag.', 'Bluff with your Privates.', 'Save the Spy.'],
            bbQuote: 'Win the mind game first, then the board.', bbName: 'A Five-Star General',
            bbNumLabel: 'BY THE NUMBERS', bbNum: '21', bbNumLine: 'pieces, and only one Flag to capture',
            bbChartHead: 'Players\' *favourite* pieces', bbChartData: [['The Spy', 46], ['The General', 31], ['The Flag', 23]], bbChartSuffix: '%',
            bbStatsHead: 'The battlefield in *numbers*', bbStats: ['*21* — pieces each', '*1* — Flag to capture', '*10 min* — a full match'],
        },
    });
})();
