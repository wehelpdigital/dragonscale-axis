/*
 * DS AXIS Studio: Post designer templates for the Post library (2026-12-07).
 * The "lib..." ones are a real photo with the post's own words, in the
 * company's look; the "libw..." ones (2026-12-24, John Tugare's posts) are
 * words only on the company's page (its facets triangles, its glows...).
 * All fit a 4:5 portrait (Facebook, Instagram), a square (LinkedIn), a 16:9
 * (X) and a story. Studio.D.libDoc(template, W, H, brandId, words, mediaId)
 * builds a post's design: the words go in by role (label, headline, sub,
 * quote, name, points); a part the post has no words for is taken out and
 * what follows it moves up.
 */
(function () {
    'use strict';

    const D = window.Studio && window.Studio.D;
    if (!D) return;
    const { T, HEAD, SUB, LABEL, S, P, PANEL, LOGO, LOGOC, DECO_TR, WEB, PAGE, geo, badgeRow, column, stack, LIST } = D.B;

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
        touristguide: { libFoot: 'Tell us in the comments 👇' },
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
     * Trivia (2027-01-02, TouristGuide.ph's trivia pillar): the words by role
     * like the others: label ("DID YOU KNOW?"), headline (the fact or a
     * question) and sub (the answer, the one-line why). libttri: a "?" with the
     * label, the fact on a card, the answer on a highlighted card, a photo;
     * libttri2: the trivia on a full, darkened photo with a "?" sticker.
     */
    D.addSamples({
        generic: {
            triLabel: 'DID YOU KNOW?', triHead: 'Your *surprising* fact goes here', triSub: 'One short line on why it is true.',
            triAsk: 'A *question* people can guess?', triAnswer: 'The answer, in one short line.',
        },
        touristguide: {
            triLabel: 'DID YOU KNOW?', triHead: 'The Philippines has *7,641* islands', triSub: 'A 2016 count by the national mapping agency found 534 more than the old 7,107.',
            triAsk: 'Why are they called the *Chocolate Hills*?', triAnswer: 'In the dry season, the grass on these Bohol hills turns brown, like chocolate.',
        },
    });

    D.addTemplates('photo', {
        libttri: {
            label: 'Trivia card + photo', hint: 'A "?" and the label, the fact on a card, the answer, a photo',
            make(W, H, s) {
                const g = shape(W, H);
                // fromTemplate makes the words this much bigger on a wide or story canvas: the label beside the "?" keeps up
                const grow = g.land ? 1.2 : g.tall ? 1.08 : 1;
                const col = g.land ? { x: g.M, w: 0.43 } : { x: g.M, w: g.CW };
                const range = pick(g, [0.18, 0.9], [0.13, 0.935], [0.12, 0.935], [0.11, 0.94]);
                const pad = pick(g, 36, 40, 44, 46), bs = pick(g, 32, 36, 38, 42);
                const mark = T({ name: 'Trivia mark', kind: 'badge', text: '?', size: bs });
                const head = HEAD({ text: s.triHead, size: pick(g, 50, 56, 62, 76), color: 'k.panelInk', lh: 1.08 });
                column([mark, head], col.x, col.w, range, { g });
                // the label on the "?" row, rides with it (a label chip is about 1.8 times its size tall)
                const lx = col.x + g.fx(bs * 2 * grow + 24);
                const label = LABEL({ text: s.triLabel, x: lx, w: col.x + col.w - lx, y: mark.y + g.fy((bs * 2 - 54) / 2 * grow), with: mark.id });
                // the fact on a card (only the headline in it: a post without a label or an answer keeps it)
                head.x += g.fx(pad);
                head.w -= g.fx(pad) * 2;
                head.gap = 30 + pad;
                const card = PANEL({ name: 'Fact card', x: col.x, w: col.w, wrap: [head.id], pad });
                // the answer on a highlighted card under it
                const a = badgeRow(g, col.x, col.w, '!', s.triSub, card.id, 20, { role: 'sub', name: 'Answer', badgeName: 'Answer mark', cardName: 'Answer card', cardTone: 'hl', size: pick(g, 26, 30, 32, 36) });
                if (g.land) {
                    return { bg: PAGE, layers: [P({ name: 'Photo', frame: 'kit', x: 0.53, y: 0.08, w: 0.42, h: 0.84 }), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 34 }), mark, label, card, head, ...a] };
                }
                // the photo takes the room left under the words
                const photo = P({ name: 'Photo', frame: 'kit', x: col.x, w: col.w, after: a[0].id, gap: 36, fillTo: range[1], minH: g.square ? 0.24 : 0.28, maxH: 0.7 });
                return { bg: PAGE, layers: [LOGO({ x: g.M, y: 0.045, w: 0.4, size: g.square ? 36 : 40 }), mark, label, card, head, ...a, photo] };
            },
        },
        libttri2: {
            label: 'Trivia on a full photo', hint: 'The photo fills the post, a "?" sticker, the trivia on it',
            make(W, H, s) {
                const g = shape(W, H);
                const grow = g.land ? 1.2 : g.tall ? 1.08 : 1;
                const words = [
                    LABEL({ text: s.triLabel, ink: 'k.hl' }),
                    HEAD({ text: s.triAsk, size: pick(g, 60, 68, 74, 90), color: 'k.onDark', shadow: true }),
                    SUB({ text: s.triAnswer, size: pick(g, 28, 32, 34, 40), color: 'white@0.9', shadow: true }),
                ];
                column(words, g.M, g.land ? 0.6 : g.CW, pick(g, [0.36, 0.93], [0.42, 0.93], [0.46, 0.94], [0.5, 0.93]), { g });
                // the trivia sticker: a "?" on a burst in the top right corner (the "?" about half the burst's width)
                const bw = pick(g, 0.12, 0.2, 0.22, 0.26), bh = g.sq(bw);
                const bx = 1 - g.M - bw, by = pick(g, 0.06, 0.04, 0.035, 0.03);
                const size = Math.round(bw * W / g.u * 0.5 / grow);
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Shade', x: 0, y: 0, w: 1, h: 0.22, fill: 'black@0.45', fill2: 'black@0', angle: 90 }),
                        S({ name: 'Shade', x: 0, y: g.land ? 0.18 : 0.3, w: 1, h: g.land ? 0.82 : 0.7, fill: 'black@0', fill2: 'black@0.9', angle: 90 }),
                        LOGO({ x: g.M, y: 0.055, w: g.land ? 0.3 : 0.4, size: g.land ? 34 : 40, white: 'light' }),
                        S({ name: 'Trivia sticker', shape: 'burst', fill: 'k.btn', kitOutline: true, shadow: true, x: bx, y: by, w: bw, h: bh, rot: -10 }),
                        T({ name: 'Trivia mark', text: '?', x: bx, w: bw, y: by + bh / 2 - g.fy(size * grow * 0.52), size, weight: 900, color: 'k.btnInk', hl: '', align: 'center', lh: 1, rot: -10 }),
                        ...words,
                    ],
                };
            },
        },
    });

    /**
     * Words only (2026-12-24): the post's words on the company's own page, no
     * photo. Made for John Tugare's facets look (the triangles keep to the
     * corners and fade under the words), and they work in every look. `flips`:
     * the facets art may be mirrored for these (libDoc picks one by the words),
     * so a feed of them does not repeat the same corners.
     */
    /**
     * The logo top left and the website bottom right (the two corners the
     * facets art leaves free), the words in the room between, a little above
     * the middle (the art's lower corner stays clear of short words).
     */
    function wordsTop(g) {
        const range = g.tall ? [0.16, 0.82] : g.land ? [0.2, 0.8] : g.square ? [0.19, 0.8] : [0.17, 0.8];
        return { range, x: g.M, w: g.land ? 0.62 : g.CW };
    }
    function wordsFrame(g, layers) {
        const logo = LOGO({ x: g.M, y: g.tall ? 0.06 : g.land ? 0.075 : 0.065, w: g.land ? 0.32 : 0.44, size: g.land ? 40 : 46 });
        const web = WEB({ x: 0.5, y: g.tall ? 0.945 : g.land ? 0.915 : 0.93, w: 0.5 - g.M, align: 'right' });
        return { bg: PAGE, layers: [DECO_TR(g), logo, ...layers, web] };
    }

    D.addTemplates('announce', {
        libwhead: {
            label: 'Words: headline', hint: 'A label, a big headline and a line, no photo', flips: [0],
            make(W, H, s) {
                const g = shape(W, H), f = wordsTop(g);
                const words = [
                    LABEL({ text: s.label }),
                    HEAD({ text: s.headline, size: pick(g, 78, 86, 94, 108), lh: 1.08 }),
                    SUB({ text: s.sub, size: pick(g, 34, 38, 40, 46), wf: 0.92, gap: 34 }),
                ];
                column(words, f.x, f.w, f.range, { g });
                return wordsFrame(g, words);
            },
        },
        libwbold: {
            label: 'Words: centred statement', hint: 'A big centred line, the logo under it, no photo', flips: [0, 1],
            make(W, H, s) {
                const g = shape(W, H);
                const words = [
                    LABEL({ text: s.label }),
                    HEAD({ text: s.headline, size: pick(g, 86, 92, 102, 118), lh: 1.06 }),
                    SUB({ text: s.sub, size: pick(g, 34, 38, 40, 46), wf: 0.86, gap: 36 }),
                ];
                const x = g.land ? 0.16 : g.M, w = g.land ? 0.68 : g.CW;
                column(words, x, w, wordsTop(g).range, { g, center: true });
                return wordsFrame(g, words);
            },
        },
    });

    D.addTemplates('teach', {
        libwpanel: {
            label: 'Words: headline + card', hint: 'A headline, the line under it on a card, no photo', flips: [0],
            make(W, H, s) {
                const g = shape(W, H), f = wordsTop(g);
                const pad = 46;
                const label = LABEL({ text: s.label });
                const head = HEAD({ text: s.headline, size: pick(g, 74, 82, 90, 102), lh: 1.08 });
                const sub = SUB({ text: s.sub, size: pick(g, 34, 38, 42, 46), color: 'k.panelInk', weight: 500, lh: 1.36 });
                column([label, head, sub], f.x, f.w, f.range, { g });
                // the line sits inside its card: in by the padding, the card around it
                sub.x += g.fx(pad);
                sub.w -= g.fx(pad) * 2;
                sub.gap = 44 + pad;
                const card = PANEL({ name: 'Card', x: f.x, w: f.w, wrap: [sub.id], pad });
                return wordsFrame(g, [label, head, card, sub]);
            },
        },
        libwtips: {
            label: 'Words: three tips', hint: 'A title and three numbered tips, no photo', flips: [0],
            make(W, H, s) {
                const g = shape(W, H), f = wordsTop(g);
                const words = [
                    LABEL({ text: s.tipsLabel }),
                    HEAD({ text: s.tipsHead, size: pick(g, 64, 72, 80, 90) }),
                    LIST({ name: 'Tips', items: (s.tips || []).slice(0, 3), marker: 'number', style: 'cards', size: pick(g, 32, 38, 41, 46), gap: 44 }),
                ];
                column(words, f.x, g.land ? 0.7 : f.w, f.range, { g });
                return wordsFrame(g, words);
            },
        },
        libwmyth: {
            label: 'Words: myth vs fact', hint: 'The myth crossed out, the fact, no photo', flips: [0],
            make(W, H, s) {
                const g = shape(W, H), f = wordsTop(g);
                const w = g.land ? 0.7 : f.w;
                const label = LABEL({ text: s.mythLabel }), head = HEAD({ text: s.mythHead, size: pick(g, 64, 72, 80, 90) });
                column([label, head], f.x, w, f.range, { g });
                const size = pick(g, 30, 34, 38, 42);
                const a = badgeRow(g, f.x, w, '✕', s.myth, head.id, 44, { tone: 'no', role: 'point1', name: 'Myth', size });
                const b = badgeRow(g, f.x, w, '✓', s.fact, a[0].id, 22, { tone: 'ok', role: 'point2', name: 'Fact', size: size + 2, cardTone: 'hl', text: { font: 'heading', weight: 700 } });
                return wordsFrame(g, [label, head, ...a, ...b]);
            },
        },
    });

    D.addTemplates('engage', {
        libwask: {
            label: 'Words: question', hint: 'A question and two answers to pick, no photo', flips: [0],
            make(W, H, s) {
                const g = shape(W, H), f = wordsTop(g);
                const w = g.land ? 0.7 : f.w;
                const label = LABEL({ text: s.pollLabel }), head = HEAD({ text: s.question, size: pick(g, 70, 78, 86, 98) });
                column([label, head], f.x, w, f.range, { g });
                const size = pick(g, 32, 38, 42, 46);
                const a = badgeRow(g, f.x, w, 'A', s.optA, head.id, 46, { role: 'point1', name: 'Answer A', size, text: { font: 'heading', weight: 700 } });
                const b = badgeRow(g, f.x, w, 'B', s.optB, a[0].id, 20, { role: 'point2', name: 'Answer B', size, text: { font: 'heading', weight: 700 } });
                const foot = SUB({ name: 'Ask', role: 'ask', text: s.libFoot || s.pollFoot, x: f.x, w, size: pick(g, 28, 30, 32, 36), after: b[0].id, gap: 38 });
                return wordsFrame(g, [label, head, ...a, ...b, foot]);
            },
        },
    });

    D.addTemplates('people', {
        libwquote: {
            label: 'Words: quote', hint: 'A big quote and who said it, no photo', flips: [0, 1],
            make(W, H, s) {
                const g = shape(W, H);
                const words = [
                    T({ name: 'Quote mark', text: '“', size: pick(g, 150, 170, 190, 220), weight: 700, font: 'heading', color: 'k.hl', hl: '', lh: 0.72 }),
                    HEAD({ role: 'quote', text: s.quote, size: pick(g, 56, 62, 68, 80), weight: 700, italic: true, lh: 1.18, gap: 6 }),
                    T({ name: 'Name', role: 'name', text: '— ' + s.name, size: pick(g, 30, 32, 34, 40), weight: 600, font: 'body', color: 'k.muted', hl: '', gap: 40 }),
                ];
                const x = g.land ? 0.14 : g.M + 0.02, w = g.land ? 0.72 : g.CW - 0.04;
                column(words, x, w, wordsTop(g).range, { g, center: true });
                return wordsFrame(g, words);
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
        const key = D.TEMPLATES[template] ? template : 'libtop';
        const doc = D.fromTemplate(key, W, H, null, brandId);
        // the words-only ones: the facets corners mirrored by the words, so posts side by side differ
        const flips = D.TEMPLATES[key].flips;
        if (flips && flips.length > 1 && doc.bg) {
            const w = words || {};
            const str = String(w.headline || w.quote || '');
            let h = 0;
            for (let i = 0; i < str.length; i++) h = (h * 31 + str.charCodeAt(i)) >>> 0;
            doc.bg.flip = flips[h % flips.length];
        }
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
