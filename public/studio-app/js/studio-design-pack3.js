/*
 * DS AXIS Studio: Post designer templates, pack 3: people & reviews, photos,
 * dates & schedules. Photo boxes fill with the newest library photo; click one
 * to choose another.
 */
(function () {
    'use strict';

    const D = window.Studio.D;
    const { T, HEAD, SUB, LABEL, BUTTON, BADGE, S, PANEL, P, LOGO, LOGOC, DECO, DECO_TR, PAGE, geo, stack, column, TABLE, LIST, CAL } = D.B;

    const big = (g) => (g.land ? 84 : g.tall ? 100 : 90);
    const mid = (g) => (g.land ? 66 : g.tall ? 80 : 72);
    const STARS = (p) => T(Object.assign({ name: 'Stars', text: '★★★★★', size: 38, color: 'k.hl', hl: '', ls: 0.08 }, p));

    /** A full-page photo, darkened toward the bottom (from: where the shade starts). */
    function photoPage(from, to) {
        return [
            P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
            S({ name: 'Shade', x: 0, y: from, w: 1, h: 1 - from, fill: 'black@0', fill2: 'black@' + (to || 0.86), angle: 90 }),
        ];
    }

    D.addTemplates('people', {
        review: {
            label: 'Review card', hint: 'A face, five stars and their words',
            make(W, H, s) {
                const g = geo(W, H);
                const pw = g.land ? 0.11 : 0.2;
                const photo = P({ name: 'Customer photo', circle: true, h: g.sq(pw) });
                const words = [
                    photo,
                    STARS({ gap: 30 }),
                    T({ name: 'Quote', role: 'quote', text: s.quote, size: g.land ? 40 : 48, weight: 700, color: 'k.panelInk', lh: 1.3, gap: 22 }),
                    T({ name: 'Name', role: 'name', text: s.name, size: 36, weight: 800, color: 'k.panelInk', hl: '', gap: 30 }),
                    T({ name: 'Role', role: 'role', text: s.role, size: 28, weight: 500, font: 'body', color: 'k.panelMuted', hl: '', gap: 8 }),
                ];
                const cx = g.land ? 0.2 : g.M + 0.06, cw = g.land ? 0.6 : g.CW - 0.12;
                column(words, cx, cw, g.land ? [0.12, 0.84] : [0.14, 0.82], { g, center: true });
                photo.w = pw;
                photo.x = 0.5 - pw / 2;
                const card = PANEL({ name: 'Card', x: cx - 0.05, w: cw + 0.1, wrap: words.map((L) => L.id), pad: 56 });
                return { bg: PAGE, layers: [DECO_TR(g), card, ...words, LOGOC(g, { y: g.tall ? 0.9 : 0.885, size: 44 })] };
            },
        },
        reviews3: {
            label: '3 short reviews', hint: 'Three quotes with stars',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.rv3Label }), HEAD({ text: s.rv3Head, size: mid(g) })],
                    body: [LIST({ name: 'Reviews', role: 'reviews', items: s.reviews3, marker: 'none', style: 'cards', size: g.land ? 29 : 35, descScale: 0.82, weight: 700 })],
                }, { split: 0.4 });
            },
        },
        testiphoto: {
            label: 'Testimonial + photo', hint: 'A big photo and what they said',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    STARS({}),
                    T({ name: 'Quote', role: 'quote', text: '“' + s.quote + '”', size: g.land ? 42 : 52, weight: 800, lh: 1.22, gap: 24 }),
                    T({ name: 'Name', role: 'name', text: s.name, size: 36, weight: 800, hl: '', gap: 30 }),
                    T({ name: 'Role', role: 'role', text: s.role, size: 28, weight: 500, font: 'body', color: 'k.muted', hl: '', gap: 8 }),
                ];
                if (g.land) {
                    column(words, 0.52, 0.43, g.VC, { g });
                    return { bg: PAGE, layers: [P({ name: 'Photo', frame: 'kit', x: 0.05, y: 0.08, w: 0.42, h: 0.84 }), ...words, LOGO({ x: 0.52, y: 0.06, w: 0.3, size: 34 })] };
                }
                const photo = P({ name: 'Photo', frame: 'kit', x: g.M, y: 0.06, w: g.CW, h: g.tall ? 0.42 : 0.4 });
                words[0].gap = 44;
                column(words, g.M, g.CW, null, { g, after: photo });
                return { bg: PAGE, layers: [photo, ...words, LOGO({ x: g.M, y: g.tall ? 0.92 : 0.915, size: 36 })] };
            },
        },
        casestudy: {
            label: 'Case study', hint: 'The client, three results, a quote',
            make(W, H, s) {
                const g = geo(W, H);
                const row = !g.tall && !g.land;
                return stack(W, H, {
                    top: [LABEL({ text: s.csLabel }), HEAD({ text: s.csHead, size: g.land ? 54 : 66 })],
                    body: [
                        LIST({ name: 'Results', role: 'stats', items: s.csStats, marker: 'none', style: 'cards', cols: row ? 3 : 1, size: g.land ? 40 : row ? 56 : 62, descScale: 0.46, weight: 900, pad: 28, lh: 1.05 }),
                        T({ name: 'Quote', role: 'quote', text: '“' + s.csQuote + '”', size: g.land ? 28 : 32, weight: 600, font: 'body', italic: true, color: 'k.muted', hl: '', lh: 1.35, gap: 34 }),
                    ],
                }, { split: 0.4 });
            },
        },
        team: {
            label: 'Meet the team', hint: 'A face, a name, fun facts',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Photo', circle: true, shadow: true, wf: g.land ? 0.62 : g.tall ? 0.46 : 0.32 });
                const facts = LIST({ name: 'Fun facts', items: s.teamFacts, style: 'chips', size: g.land ? 29 : 33, gap: 34 });
                const parts = g.land
                    ? { top: [LABEL({ text: s.teamLabel }), HEAD({ role: 'name', text: s.teamName, size: big(g) }), SUB({ name: 'Role', role: 'role', text: s.teamRole }), facts], body: [photo] }
                    : { top: [photo, LABEL({ text: s.teamLabel, gap: 36 }), HEAD({ role: 'name', text: s.teamName, size: g.tall ? 90 : 78 }), SUB({ name: 'Role', role: 'role', text: s.teamRole }), facts] };
                const out = stack(W, H, parts, { align: g.land ? 'left' : 'center', centerBody: true, deco: 'tr' });
                photo.h = g.sq(photo.w);
                return out;
            },
        },
        teamgrid: {
            label: 'Team grid', hint: 'Three faces with names',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.tgLabel }), head = HEAD({ text: s.tgHead, size: g.land ? 56 : 70 });
                column([label, head], g.M, g.CW, g.land ? [0.08, 0.86] : [0.1, 0.86], { g, center: true });
                const layers = [DECO_TR(g), label, head];
                (s.tgPeople || []).slice(0, 3).forEach(([name, role], i) => {
                    const pr = i ? 'photo' + (i + 1) : 'photo';
                    if (g.tall) {
                        const pw = 0.24, prev = i ? layers[layers.length - 3] : head;
                        const ph = P({ name: 'Photo ' + (i + 1), role: pr, circle: true, shadow: true, x: g.M, w: pw, h: g.sq(pw), after: prev.id, gap: i ? 36 : 56 });
                        const n = T({ name: 'Name ' + (i + 1), text: name, x: g.M + pw + 0.05, w: g.CW - pw - 0.05, size: 46, weight: 900, hl: '', after: prev.id, gap: (i ? 36 : 56) + 50 });
                        const r = T({ name: 'Role ' + (i + 1), text: role, x: g.M + pw + 0.05, w: g.CW - pw - 0.05, size: 30, weight: 600, font: 'body', color: 'k.muted', hl: '', after: n.id, gap: 8 });
                        layers.push(ph, n, r);
                    } else {
                        const cw = g.CW / 3, pw = Math.min(cw * 0.74, g.land ? 0.16 : 0.24), x = g.M + i * cw;
                        const ph = P({ name: 'Photo ' + (i + 1), role: pr, circle: true, shadow: true, x: x + (cw - pw) / 2, w: pw, h: g.sq(pw), after: head.id, gap: 56 });
                        const n = T({ name: 'Name ' + (i + 1), text: name, x, w: cw, size: g.land ? 34 : 40, weight: 900, hl: '', align: 'center', after: ph.id, gap: 24 });
                        const r = T({ name: 'Role ' + (i + 1), text: role, x: x + 0.01, w: cw - 0.02, size: g.land ? 24 : 28, weight: 600, font: 'body', color: 'k.muted', hl: '', align: 'center', after: n.id, gap: 6 });
                        layers.push(ph, n, r);
                    }
                });
                layers.push(LOGOC(g, { y: g.tall ? 0.91 : 0.895, size: 42 }));
                return { bg: PAGE, layers };
            },
        },
        founder: {
            label: "Founder's note", hint: 'A personal note and a signature',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.fnLabel }), HEAD({ text: s.fnHead, size: g.land ? 54 : 64 })],
                    body: [
                        LIST({ name: 'Note', role: 'body', items: [s.fnText], marker: 'none', style: 'card', size: g.land ? 33 : 40, weight: 600, lh: 1.4, pad: 54 }),
                        T({ name: 'Signature', role: 'name', text: '— ' + s.fnName, size: g.land ? 38 : 44, weight: 700, font: 'body', italic: true, hl: '', gap: 30 }),
                    ],
                }, { split: 0.36 });
            },
        },
        bts: {
            label: 'Behind the scenes', hint: 'A polaroid and a few words',
            make(W, H, s) {
                const g = geo(W, H);
                const pw = g.land ? 0.34 : g.tall ? 0.7 : 0.5;
                const pol = P({ name: 'Polaroid', frame: 'polaroid', caption: s.btsCaption, rot: -4, w: pw, h: Math.min(g.land ? 0.84 : 0.6, g.sq(pw) * 1.14) });
                const words = [LABEL({ text: s.btsLabel }), HEAD({ text: s.btsHead, size: g.land ? 60 : 68 })];
                if (g.land) {
                    Object.assign(pol, { x: 0.08, y: 0.5 - pol.h / 2 });
                    column(words, 0.5, 0.45, g.VC, { g });
                    return { bg: PAGE, layers: [DECO({ x: 0.02, y: 0.05, w: 0.48, h: 0.9 }), pol, ...words, LOGO({ x: 0.5, y: 0.08, w: 0.3, size: 36 })] };
                }
                Object.assign(pol, { x: (1 - pw) / 2, y: g.tall ? 0.08 : 0.06 });
                words[0].gap = 54;
                column(words, g.M, g.CW, null, { g, center: true, after: pol });
                return { bg: PAGE, layers: [DECO({ x: 0.1, y: 0.02, w: 0.8, h: pol.h + 0.06 }), pol, ...words, LOGOC(g, { y: g.tall ? 0.92 : 0.915, size: 38 })] };
            },
        },
        award: {
            label: 'Award / achievement', hint: 'A trophy, the win, confetti',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [BADGE({ name: 'Trophy', text: '🏆', size: g.land ? 60 : 76 }), LABEL({ text: s.awLabel, gap: 36 }), HEAD({ text: s.awHead, size: big(g) }), SUB({ text: s.awSub })],
                }, { align: 'center', deco: 'none', vc: g.land ? [0.16, 0.82] : [0.15, 0.84] });
                out.layers.unshift(DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 1, h: g.land ? 0.18 : 0.14 }));
                return out;
            },
        },
        thanks: {
            label: 'Thank you', hint: 'A big thank you and a note',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [HEAD({ text: s.tyHead, size: g.land ? 110 : g.tall ? 150 : 130, lh: 1 })],
                    body: [LIST({ name: 'Note', role: 'body', items: [s.tyText], marker: 'none', style: 'card', align: 'center', size: g.land ? 35 : 42, weight: 600, lh: 1.38, pad: 54, gap: 50 })],
                }, { align: 'center', deco: 'none', oneCol: true, web: true });
                out.layers.unshift(DECO({ name: 'Hearts', deco: 'hearts', x: 0.02, y: 0.02, w: 0.96, h: 0.14 }));
                return out;
            },
        },
        welcome: {
            label: 'Welcome to the team', hint: 'A new face and their role',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Photo', circle: true, shadow: true, wf: g.land ? 0.62 : g.tall ? 0.5 : 0.34 });
                const parts = g.land
                    ? { top: [LABEL({ text: s.wcLabel }), HEAD({ role: 'name', text: s.wcName, size: big(g) }), SUB({ name: 'Role', role: 'role', text: s.wcRole, color: 'k.ink', weight: 700 }), SUB({ text: s.wcText, size: 30 })], body: [photo] }
                    : { top: [LABEL({ text: s.wcLabel }), photo, HEAD({ role: 'name', text: s.wcName, size: g.tall ? 90 : 78, gap: 36 }), SUB({ name: 'Role', role: 'role', text: s.wcRole, color: 'k.ink', weight: 700 }), SUB({ text: s.wcText, size: 32, gap: 18 })] };
                const out = stack(W, H, parts, { align: 'center', centerBody: true, deco: 'none' });
                photo.h = g.sq(photo.w);
                out.layers.unshift(DECO({ name: 'Confetti', deco: 'confetti', x: 0.62, y: 0, w: 0.38, h: 0.14 }), DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 0.3, h: 0.1 }));
                return out;
            },
        },
        anniversary: {
            label: 'Anniversary', hint: 'Years together, fireworks',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [
                        LABEL({ text: s.annLabel }),
                        T({ name: 'Number', role: 'number', text: '*' + s.annNum + '*', size: g.land ? 190 : g.tall ? 300 : 250, weight: 900, lh: 0.95, gap: 10 }),
                        T({ name: 'Unit', text: s.annUnit, size: g.land ? 38 : 46, weight: 800, upper: true, ls: 0.2, hl: '', gap: 4 }),
                        HEAD({ text: s.annHead, size: g.land ? 54 : 62, gap: 36 }),
                        SUB({ text: s.annSub }),
                    ],
                }, { align: 'center', deco: 'none', vc: g.land ? [0.1, 0.84] : [0.12, 0.85] });
                out.layers.unshift(DECO({ name: 'Fireworks', deco: 'fireworks', x: 0, y: 0, w: 1, h: g.land ? 0.4 : 0.3 }));
                return out;
            },
        },
        community: {
            label: 'Our community', hint: 'Four photos and a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const gx = 0.02, gy = g.sq(0.02);
                const area = g.land ? { x: 0.05, y: 0.08, w: 0.46, h: 0.84 } : { x: g.M, y: 0.06, w: g.CW, h: g.tall ? 0.46 : 0.5 };
                const cw = (area.w - gx) / 2, ch = (area.h - gy) / 2;
                const photos = [0, 1, 2, 3].map((i) => P({ name: 'Photo ' + (i + 1), role: i ? 'photo' + (i + 1) : 'photo', frame: 'kit', x: area.x + (i % 2) * (cw + gx), y: area.y + Math.floor(i / 2) * (ch + gy), w: cw, h: ch }));
                const words = [LABEL({ text: s.comLabel }), HEAD({ text: s.comHead, size: g.land ? 56 : 64 }), SUB({ text: s.comSub, size: 32 })];
                if (g.land) column(words, 0.56, 0.39, g.VC, { g });
                else column(words, g.M, g.CW, [area.y + area.h + 0.04, 0.88], { g });
                return { bg: PAGE, layers: [...photos, ...words, LOGO(g.land ? { x: 0.56, y: 0.07, w: 0.3, size: 34 } : { x: g.M + g.CW - 0.36, y: g.tall ? 0.92 : 0.915, w: 0.36, size: 34, align: 'right' })] };
            },
        },
    });

    D.addTemplates('photo', {
        framed: {
            label: 'Framed photo', hint: 'A big photo in the brand frame, words under it',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.frLabel }), HEAD({ text: s.frHead, size: g.land ? 60 : 68 })];
                if (g.land) {
                    column(words, 0.6, 0.35, g.VC, { g });
                    return { bg: PAGE, layers: [P({ name: 'Photo', frame: 'kit', x: 0.05, y: 0.08, w: 0.5, h: 0.84 }), ...words, LOGO({ x: 0.6, y: 0.07, w: 0.34, size: 34 })] };
                }
                const photo = P({ name: 'Photo', frame: 'kit', x: g.M, y: 0.06, w: g.CW, h: g.tall ? 0.56 : 0.56 });
                words[0].gap = 46;
                column(words, g.M, g.CW, null, { g, after: photo });
                return { bg: PAGE, layers: [photo, ...words, LOGO({ x: 1 - g.M - 0.36, y: g.tall ? 0.92 : 0.915, w: 0.36, size: 34, align: 'right' })] };
            },
        },
        polaroid: {
            label: 'Polaroid', hint: 'A tilted print with a hand-written caption',
            make(W, H, s) {
                const g = geo(W, H);
                const pw = g.land ? 0.36 : g.tall ? 0.76 : 0.56;
                const ph = Math.min(g.land ? 0.86 : 0.66, g.sq(pw) * 1.16);
                const pol = P({ name: 'Polaroid', frame: 'polaroid', caption: s.polCaption, rot: 3, x: g.land ? 0.1 : (1 - pw) / 2, y: g.land ? 0.5 - ph / 2 : g.tall ? 0.12 : 0.06, w: pw, h: ph });
                const head = HEAD({ text: s.polHead, size: g.land ? 58 : 64 });
                const layers = [DECO({ x: pol.x - 0.06, y: Math.max(0, pol.y - 0.03), w: pw + 0.12, h: ph + 0.06 }), pol];
                if (g.land) {
                    const label = LABEL({ text: s.polLabel });
                    column([label, head], 0.54, 0.41, g.VC, { g });
                    layers.push(label, head, LOGO({ x: 0.54, y: 0.07, w: 0.3, size: 34 }));
                } else {
                    head.gap = 56;
                    column([head], g.M, g.CW, null, { g, center: true, after: pol });
                    layers.push(head, LOGOC(g, { y: g.tall ? 0.92 : 0.915, size: 36 }));
                }
                return { bg: PAGE, layers };
            },
        },
        collage2: {
            label: 'Two photos', hint: 'Two photos and a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.c2Label }), head = HEAD({ text: s.c2Head, size: g.land ? 54 : 64 });
                column([label, head], g.M, g.CW, [0.06, 0.4], { g });
                delete label.vcenter;
                const gap = 0.025, up = g.tall;
                const top = g.land ? 0.36 : g.tall ? 0.27 : 0.33, bottom = g.tall ? 0.885 : 0.875;
                const pw = up ? g.CW : (g.CW - gap) / 2, ph = up ? (bottom - top - g.sq(gap)) / 2 : bottom - top;
                const photos = [0, 1].map((i) => P({ name: 'Photo ' + (i + 1), role: i ? 'photo2' : 'photo', frame: 'kit', x: up ? g.M : g.M + i * (pw + gap), y: up ? top + i * (ph + g.sq(gap)) : top, w: pw, h: ph }));
                return { bg: PAGE, layers: [label, head, ...photos, LOGO({ x: g.M, y: g.tall ? 0.925 : 0.91, size: 32 })] };
            },
        },
        collage3: {
            label: 'Three photos', hint: 'One big photo, two small, a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const gap = 0.02;
                const area = g.land ? { x: 0.05, y: 0.08, w: 0.52, h: 0.84 } : { x: g.M, y: 0.06, w: g.CW, h: g.tall ? 0.56 : 0.6 };
                const bigW = g.tall ? area.w : area.w * 0.62;
                const bigH = g.tall ? area.h * 0.6 : area.h;
                const smallW = g.tall ? (area.w - gap) / 2 : area.w - bigW - gap;
                const smallH = g.tall ? area.h - bigH - g.sq(gap) : (area.h - g.sq(gap)) / 2;
                const photos = [
                    P({ name: 'Big photo', role: 'photo', frame: 'kit', x: area.x, y: area.y, w: bigW, h: bigH }),
                    P({ name: 'Photo 2', role: 'photo2', frame: 'kit', x: g.tall ? area.x : area.x + bigW + gap, y: g.tall ? area.y + bigH + g.sq(gap) : area.y, w: smallW, h: smallH }),
                    P({ name: 'Photo 3', role: 'photo3', frame: 'kit', x: g.tall ? area.x + smallW + gap : area.x + bigW + gap, y: g.tall ? area.y + bigH + g.sq(gap) : area.y + smallH + g.sq(gap), w: smallW, h: smallH }),
                ];
                const words = [LABEL({ text: s.c3Label }), HEAD({ text: s.c3Head, size: g.land ? 54 : 62 })];
                if (g.land) column(words, 0.62, 0.33, g.VC, { g });
                else column(words, g.M, g.CW, [area.y + area.h + 0.035, 0.9], { g });
                return { bg: PAGE, layers: [...photos, ...words, LOGO(g.land ? { x: 0.62, y: 0.07, w: 0.3, size: 32 } : { x: g.M + g.CW - 0.34, y: g.tall ? 0.925 : 0.92, w: 0.34, size: 32, align: 'right' })] };
            },
        },
        collage4: {
            label: 'Photo grid (4)', hint: 'Four photos, a label in the middle',
            make(W, H, s) {
                const g = geo(W, H);
                const gap = 0.012;
                const cw = (1 - gap) / 2, ch = (1 - g.sq(gap)) / 2;
                const photos = [0, 1, 2, 3].map((i) => P({ name: 'Photo ' + (i + 1), role: i ? 'photo' + (i + 1) : 'photo', x: (i % 2) * (cw + gap), y: Math.floor(i / 2) * (ch + g.sq(gap)), w: cw, h: ch }));
                const label = T({ name: 'Label', role: 'headline', text: s.c4Label, x: 0.2, w: 0.6, y: 0.46, size: g.land ? 50 : 58, weight: 900, color: 'k.btnInk', hl: '', bg: 'k.btn', pill: true, fitW: true, align: 'center', padX: 0.9, padY: 0.45, vcenter: [0.3, 0.7] });
                return { bg: { fill: 'k.page' }, layers: [...photos, label, LOGOC(g, { y: g.tall ? 0.93 : 0.92, size: 30, white: 'light' })] };
            },
        },
        phone: {
            label: 'Phone screen', hint: 'Your screenshot in a phone',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.phLabel }), HEAD({ text: s.phHead, size: g.land ? 58 : g.tall ? 80 : 66 }), SUB({ text: s.phSub, size: 32 })];
                if (g.land) {
                    column(words, g.M, 0.5, g.VC, { g });
                    const pw = 0.2, ph = Math.min(0.86, g.sq(pw) * 2.05);
                    return { bg: PAGE, layers: [DECO({ x: 0.58, y: 0, w: 0.4, h: 1 }), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 34 }), ...words, P({ name: 'Phone screen', frame: 'phone', x: 0.68, y: 0.5 - ph / 2, w: pw, h: ph })] };
                }
                column(words, g.M, g.CW, [0.06, 0.4], { g, center: true });
                delete words[0].vcenter;
                const pw = g.tall ? 0.56 : 0.36;
                const top = g.tall ? 0.3 : 0.36;
                const ph = Math.min(0.95 - top, g.sq(pw) * 2.05);
                return { bg: PAGE, layers: [DECO({ x: 0.1, y: top - 0.04, w: 0.8, h: ph + 0.08 }), ...words, P({ name: 'Phone screen', frame: 'phone', x: (1 - pw) / 2, y: top, w: pw, h: ph })] };
            },
        },
        browser: {
            label: 'Website screen', hint: 'Your screenshot in a browser',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.brLabel }), HEAD({ text: s.brHead, size: g.land ? 56 : 66 })],
                    body: [P({ name: 'Screenshot', frame: 'browser', fill: true, minH: 0.3, maxH: g.land ? 0.82 : 0.6 })],
                }, { split: 0.36, deco: 'none', align: g.land ? 'left' : 'center', logo: 'bottom' });
            },
        },
        captionbar: {
            label: 'Photo + caption bar', hint: 'A full photo with a card along the bottom',
            make(W, H, s) {
                const g = geo(W, H);
                const head = HEAD({ text: s.cbHead, size: g.land ? 48 : 56, color: 'k.panelInk' }), sub = SUB({ text: s.cbSub, size: 30, color: 'k.panelMuted' });
                const x = g.M + 0.04, w = g.CW - 0.08;
                column([head, sub], x, w, null, { g });
                head.y = g.land ? 0.62 : g.tall ? 0.72 : 0.68;
                const card = PANEL({ name: 'Caption card', x: g.M, w: g.CW, wrap: [head.id, sub.id], pad: 44 });
                return { bg: { fill: 'black' }, layers: [P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }), card, head, sub, LOGO({ x: g.M, y: 0.06, white: 'light', size: 40 })] };
            },
        },
        cornerlabel: {
            label: 'Photo + label', hint: 'A full photo, a label and the logo',
            make(W, H, s) {
                const g = geo(W, H);
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Shade', x: 0, y: 0.7, w: 1, h: 0.3, fill: 'black@0', fill2: 'black@0.5', angle: 90 }),
                        LABEL({ text: s.clLabel, x: g.M, y: g.tall ? 0.9 : 0.88, size: 34 }),
                        LOGO({ x: 1 - g.M - 0.3, y: g.tall ? 0.895 : 0.875, w: 0.3, size: 36, white: 'light', align: 'right' }),
                    ],
                };
            },
        },
        circlephoto: {
            label: 'Round photo', hint: 'A big round photo and a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Photo', circle: true, shadow: true, wf: g.land ? 0.8 : g.tall ? 0.7 : 0.56 });
                const words = [LABEL({ text: s.cpLabel }), HEAD({ text: s.cpHead, size: g.land ? 60 : 72 }), SUB({ text: s.cpSub })];
                const out = stack(W, H, g.land ? { top: words, body: [photo] } : { top: [photo, ...words] }, { align: g.land ? 'left' : 'center', centerBody: true, deco: 'none', logo: g.land ? 'top' : 'bottom' });
                if (!g.land) words[0].gap = 46;
                photo.h = g.sq(photo.w);
                out.layers.unshift(DECO({ x: 0, y: 0, w: 1, h: g.land ? 1 : 0.5 }));
                return out;
            },
        },
        gallery6: {
            label: 'Gallery (6)', hint: 'Six photos and a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const cols = g.land ? 3 : 2, rows = g.land ? 2 : 3;
                const gap = 0.018;
                const head = HEAD({ text: s.g6Head, size: g.land ? 46 : 58, x: g.M, w: g.CW, y: g.tall ? 0.08 : 0.06 });
                const top = g.land ? 0.24 : g.tall ? 0.2 : 0.2, bottom = g.tall ? 0.9 : 0.89;
                const cw = (g.CW - gap * (cols - 1)) / cols, ch = (bottom - top - g.sq(gap) * (rows - 1)) / rows;
                const photos = [];
                for (let i = 0; i < 6; i++) photos.push(P({ name: 'Photo ' + (i + 1), role: i ? 'photo' + (i + 1) : 'photo', frame: 'kit', x: g.M + (i % cols) * (cw + gap), y: top + Math.floor(i / cols) * (ch + g.sq(gap)), w: cw, h: ch }));
                return { bg: PAGE, layers: [head, ...photos, LOGO({ x: g.M, y: g.tall ? 0.925 : 0.915, size: 30 })] };
            },
        },
        fullcta: {
            label: 'Photo + button', hint: 'A full photo, a headline and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [HEAD({ text: s.fcHead, size: g.land ? 66 : g.tall ? 92 : 80, color: 'k.onDark', shadow: true }), BUTTON({ text: s.fcCta })];
                column(words, g.M, g.land ? 0.6 : g.CW, g.land ? [0.42, 0.9] : g.tall ? [0.6, 0.9] : [0.56, 0.9], { g });
                return { bg: { fill: 'black' }, layers: [...photoPage(g.land ? 0.2 : 0.35), ...words, LOGO({ x: g.M, y: 0.06, white: 'light' })] };
            },
        },
        quotephoto: {
            label: 'Quote on a photo', hint: 'A darkened photo and a quote',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [
                    T({ name: 'Quote mark', text: '“', size: g.land ? 140 : 180, weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.8 }),
                    HEAD({ role: 'quote', text: s.quote, size: g.land ? 56 : g.tall ? 76 : 68, color: 'k.onDark', shadow: true, gap: 0 }),
                    T({ name: 'Name', role: 'name', text: '— ' + s.name, size: 34, weight: 700, font: 'body', color: 'white@0.85', hl: '', gap: 30 }),
                ];
                column(words, g.M, g.CW, [0.14, 0.86], { g, center: true });
                return { bg: { fill: 'black' }, layers: [P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }), S({ name: 'Darken', x: 0, y: 0, w: 1, h: 1, fill: 'black@0.6' }), ...words, LOGOC(g, { y: g.tall ? 0.92 : 0.9, white: 'light', size: 36 })] };
            },
        },
    });

    D.addTemplates('plan', {
        calendar: {
            label: 'Month calendar', hint: 'Dates circled, what happens',
            make(W, H, s) {
                const g = geo(W, H);
                const now = new Date();
                const cal = CAL({ name: 'Calendar', year: now.getFullYear(), month: now.getMonth() + 1, marks: s.calMarks, size: g.land ? 22 : g.tall ? 30 : 24 });
                const list = LIST({ name: 'What happens', items: s.calEvents, marker: 'bullet', size: g.land ? 29 : g.tall ? 37 : 31, gap: g.land ? 14 : 20 });
                const label = LABEL({ text: s.calLabel }), head = HEAD({ text: s.calHead, size: g.land ? 54 : 64 });
                if (g.land) {
                    column([label, head, list], g.M, 0.38, g.VC, { g });
                    Object.assign(cal, { x: 0.5, w: 0.45, y: 0.1, vcenter: [0.06, 0.94] });
                    return { bg: PAGE, layers: [label, head, list, cal, LOGO({ x: g.M, y: 0.07, w: 0.3, size: 32 })] };
                }
                if (g.tall) {
                    column([label, head, cal, list], g.M, g.CW, [0.12, 0.88], { g });
                    return { bg: PAGE, layers: [label, head, cal, list, LOGO({ x: g.M, y: 0.92, size: 34 })] };
                }
                column([label, head], g.M, g.CW, [0.1, 0.88], { g });
                Object.assign(cal, { x: g.M, w: 0.5, after: head.id, gap: 44 });
                Object.assign(list, { x: g.M + 0.54, w: g.CW - 0.54, after: head.id, gap: 64 });
                return { bg: PAGE, layers: [label, head, cal, list, LOGO({ x: g.M, y: 0.915, size: 32 })] };
            },
        },
        schedule: {
            label: 'Weekly schedule', hint: 'Days, times and what is on',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.schLabel }), HEAD({ text: s.schHead, size: mid(g) })],
                    body: [TABLE({ name: 'Schedule', rows: s.schRows, size: g.land ? 28 : 34, aligns: ['left', 'left', 'left'] })],
                }, { split: 0.38, web: !g.land });
            },
        },
        hours: {
            label: 'Opening hours', hint: 'When you are open',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.hrsLabel }), HEAD({ text: s.hrsHead, size: mid(g) })],
                    body: [TABLE({ name: 'Hours', rows: s.hrsRows, header: false, size: g.land ? 30 : 36, aligns: ['left', 'right'] })],
                    end: [SUB({ text: s.hrsSub, size: 30, gap: 30 })],
                }, { split: 0.4 });
            },
        },
        agenda: {
            label: 'Event agenda', hint: 'Times down a timeline',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.agLabel }), HEAD({ text: s.agHead, size: mid(g) })],
                    body: [LIST({ name: 'Agenda', items: s.agenda, marker: 'dot', style: 'timeline', size: g.land ? 31 : 37, gap: g.land ? 16 : 24 })],
                }, { split: 0.4 });
            },
        },
        savedate: {
            label: 'Save the date', hint: 'A big date, the event, the place',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.sdLabel }), T({ name: 'Date', role: 'number', text: '*' + s.sdDate + '*', size: g.land ? 150 : g.tall ? 210 : 190, weight: 900, lh: 0.95, gap: 20 }), HEAD({ text: s.sdTitle, size: g.land ? 56 : 66, gap: 34 }), SUB({ name: 'Place', role: 'details', text: s.sdPlace, size: 34, weight: 700, color: 'k.ink' })],
                }, { align: 'center', deco: 'none' });
            },
        },
        deadline: {
            label: 'Last day!', hint: 'Urgent: it ends soon',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [T({ name: 'Big words', role: 'number', text: '*' + s.dlBig + '*', size: g.land ? 120 : g.tall ? 170 : 150, weight: 900, lh: 0.95 }), HEAD({ text: s.dlHead, size: g.land ? 54 : 64, gap: 34 })],
                    end: [BUTTON({ text: s.dlCta })],
                }, { align: 'center', deco: 'none' });
                out.layers.unshift(DECO({ name: 'Stars', deco: 'stars', x: 0.02, y: 0.02, w: 0.96, h: 0.14 }));
                return out;
            },
        },
        reminder: {
            label: 'Reminder', hint: 'A bell, what to remember, when',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [BADGE({ name: 'Icon', text: '⏰', size: 50 }), LABEL({ text: s.remLabel, gap: 34 }), HEAD({ text: s.remHead, size: big(g) }), LIST({ name: 'When', items: s.remChips, style: 'chips', size: 35, gap: 40 })],
                }, { align: 'center', deco: 'none', web: true });
            },
        },
        ticket: {
            label: 'Event ticket', hint: 'A ticket with the details',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.tkLabel }), head = HEAD({ text: s.tkHead, size: g.land ? 54 : 64 });
                const tTitle = T({ name: 'Ticket title', role: 'name', text: s.tkTitle, size: g.land ? 52 : 64, weight: 900, color: 'k.btnInk', hl: '', lh: 1.05 });
                const tDet = T({ name: 'Ticket details', role: 'details', text: s.tkDetails, size: 30, weight: 700, font: 'body', color: 'k.btnInk', hl: '', lh: 1.35, gap: 16 });
                const tAdmit = T({ name: 'Admit', text: 'ADMIT ONE', size: 24, weight: 800, font: 'body', color: 'k.btnInk', hl: '', ls: 0.3, gap: 22, opacity: 0.7 });
                const tk = S({ name: 'Ticket', shape: 'ticket', fill: 'k.btn', kitOutline: true, shadow: true, wrap: [tTitle.id, tDet.id, tAdmit.id], pad: 60 });
                const cta = BUTTON({ text: s.tkCta, gap: 50 });
                if (g.land) {
                    column([label, head, cta], g.M, 0.4, g.VC, { g });
                    column([tTitle, tDet, tAdmit], 0.56, 0.36, g.VC, { g });
                    Object.assign(tk, { x: 0.52, w: 0.44 });
                    return { bg: PAGE, layers: [DECO_TR(g), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 34 }), label, head, cta, tk, tTitle, tDet, tAdmit] };
                }
                const last = column([label, head], g.M, g.CW, [0.12, 0.86], { g });
                tTitle.gap = 50 + 60;
                column([tTitle, tDet, tAdmit], g.M + 0.06, g.CW - 0.12, null, { g, after: last });
                Object.assign(tk, { x: g.M, w: g.CW });
                cta.gap = 46;
                column([cta], g.M, g.CW, null, { g, after: tk });
                return { bg: PAGE, layers: [DECO_TR(g), label, head, tk, tTitle, tDet, tAdmit, cta, LOGO({ x: g.M, y: g.tall ? 0.92 : 0.915, size: 34 })] };
            },
        },
        roadmap: {
            label: 'Roadmap', hint: 'What comes next, step by step',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.rmLabel }), HEAD({ text: s.rmHead, size: mid(g) })],
                    body: [LIST({ name: 'Roadmap', items: s.roadmap, marker: 'number', style: 'timeline', size: g.land ? 31 : 37, gap: g.land ? 16 : 24 })],
                }, { split: 0.4 });
            },
        },
        monthplan: {
            label: 'Plan by month', hint: 'A table of months and tasks',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.mpLabel }), HEAD({ text: s.mpHead, size: mid(g) })],
                    body: [TABLE({ name: 'Plan', rows: s.mpRows, size: g.land ? 28 : 34, aligns: ['left', 'left'] })],
                }, { split: 0.38 });
            },
        },
    });

    // ------------------------------------------------------------------
    // Sample words
    // ------------------------------------------------------------------

    D.addSamples({
        generic: {
            rv3Label: 'REVIEWS', rv3Head: 'What our customers *say*', reviews3: ['“Fast, friendly and fair.” — ★★★★★  Maria S.', '“Exactly what I needed.” — ★★★★★  Paolo R.', '“I tell all my friends.” — ★★★★★  Bea C.'],
            csLabel: 'CASE STUDY', csHead: 'How we helped *a local shop* grow', csStats: ['*2x* — more orders', '*-40%* — less waiting', '*4.9★* — rating'], csQuote: 'They made it simple. We saw results in the first month.',
            teamLabel: 'MEET THE TEAM', teamName: '*Ana* Cruz', teamRole: 'Customer care lead', teamFacts: ['☕ Coffee first', '🎤 Karaoke queen', '🐶 Dog mom'],
            tgLabel: 'OUR TEAM', tgHead: 'The people *behind* the work', tgPeople: [['Ana', 'Customer care'], ['Ben', 'Operations'], ['Cris', 'Design']],
            fnLabel: 'A NOTE FROM OUR FOUNDER', fnHead: 'Why we *started*', fnText: 'We started this because we wanted something better for people like us. Thank you for being part of the story.', fnName: 'The founder',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'A day in *our* work', btsCaption: 'Monday mornings ☕',
            awLabel: 'WE WON', awHead: 'Best in *service* 2026', awSub: 'Thank you to everyone who voted for us.',
            tyHead: '*Salamat!*', tyText: 'To every customer, partner and friend: thank you for a wonderful year.',
            wcLabel: 'WELCOME TO THE TEAM', wcName: 'Hello, *Ben*!', wcRole: 'Operations lead', wcText: 'Say hi in the comments 👋',
            annLabel: 'HAPPY ANNIVERSARY', annNum: '5', annUnit: 'years', annHead: 'Five years of *serving* you', annSub: 'Thank you for growing with us.',
            comLabel: 'OUR COMMUNITY', comHead: 'Better *together*', comSub: 'Thank you for being part of it.',
            frLabel: 'LATELY', frHead: 'A moment we *love*',
            polLabel: 'MEMORIES', polCaption: 'Best day ever ✨', polHead: 'A moment worth *keeping*',
            c2Label: 'THIS WEEK', c2Head: 'Two *favourites* this week',
            c3Label: 'HIGHLIGHTS', c3Head: 'This month\'s *highlights*',
            c4Label: 'Thank you!',
            phLabel: 'ON YOUR PHONE', phHead: 'Everything, *one tap* away', phSub: 'Simple, fast and free.',
            brLabel: 'NEW WEBSITE', brHead: 'Our *new* website is live',
            cbHead: 'A headline about *this* photo', cbSub: 'One more line about it.',
            clLabel: 'NEW',
            cpLabel: 'SPOTLIGHT', cpHead: 'A face worth *knowing*', cpSub: 'One line about who this is.',
            g6Head: 'Our week in *photos*',
            fcHead: 'Your next *adventure* starts here', fcCta: 'Learn more →',
            calLabel: 'THIS MONTH', calHead: 'Mark your *calendar*', calMarks: '12, 19, 25', calEvents: ['12th — Free workshop', '19th — Live Q&A', '25th — Holiday, closed'],
            schLabel: 'THIS WEEK', schHead: 'Our weekly *schedule*', schRows: [['Day', 'Time', 'What'], ['Mon', '7 PM', 'Live Q&A'], ['Wed', '6 PM', 'Workshop'], ['Fri', '8 PM', 'Game night'], ['Sat', '10 AM', 'Open house']],
            hrsLabel: 'OPENING HOURS', hrsHead: 'When to *visit* us', hrsRows: [['Monday – Friday', '9 AM – 6 PM'], ['Saturday', '9 AM – 3 PM'], ['Sunday', 'Closed']], hrsSub: 'Message us any time. We reply fast.',
            agLabel: 'THE PROGRAM', agHead: 'Event *agenda*', agenda: ['6:00 PM — Doors open', '6:30 PM — Welcome talk', '7:00 PM — Workshop', '8:00 PM — Q&A and raffle'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 12', sdTitle: 'Our *year-end* party', sdPlace: '6:00 PM · Our office',
            dlBig: 'LAST DAY', dlHead: 'The offer ends *tonight*', dlCta: 'Get it now',
            remLabel: 'REMINDER', remHead: 'Don\'t *forget*!', remChips: ['📅 Tomorrow', '🕖 7:00 PM'],
            tkLabel: 'TICKETS ARE OUT', tkHead: 'Join us for a *night to remember*', tkTitle: 'Year-end Party', tkDetails: 'Dec 12 · 6:00 PM\nOur office', tkCta: 'Get your ticket',
            rmLabel: 'ROADMAP', rmHead: 'What\'s *next* for us', roadmap: ['Q1 — A new look', 'Q2 — The mobile app', 'Q3 — More cities', 'Q4 — Something big'],
            mpLabel: 'THE PLAN', mpHead: 'Our plan, *month by month*', mpRows: [['Month', 'Focus'], ['January', 'Plan the year'], ['February', 'New products'], ['March', 'Big launch'], ['April', 'Summer sale']],
        },
        anee: {
            rv3Label: 'FARMER REVIEWS', rv3Head: 'What farmers *say* about Anee', reviews3: ['“My harvest was the best in years.” — ★★★★★  Mang Ramon', '“I caught the pests early this time.” — ★★★★★  Aling Nena', '“Simple, even for my Lolo.” — ★★★★★  Kuya Jun'],
            csLabel: 'FARM STORY', csHead: 'How Mang Ramon grew a *bigger harvest*', csStats: ['*+37%* — palay per hectare', '*-25%* — fertilizer spend', '*0* — missed tasks'], csQuote: 'Anee told us what to do and when. Our harvest was the best in years.',
            teamLabel: 'MEET THE TEAM', teamName: '*Ana* Cruz', teamRole: 'Agronomist, Anee', teamFacts: ['🌾 Grew up on a farm', '🧪 Soil nerd', '🍚 Rice lover'],
            tgLabel: 'OUR TEAM', tgHead: 'The people *behind* Anee', tgPeople: [['Ana', 'Agronomist'], ['Ben', 'Field agent'], ['Cris', 'App builder']],
            fnLabel: 'A NOTE FROM OUR FOUNDER', fnHead: 'Why we built *Anee*', fnText: 'My family farmed palay for three generations. Anee is the farm technician we always wished we had, now in every farmer\'s pocket.', fnName: 'The Anee team',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Testing Anee in the *field*', btsCaption: 'Field day in Nueva Ecija 🌾',
            awLabel: 'AWARD', awHead: 'Best *agri-tech* app 2026', awSub: 'Salamat to every farmer who believed in Anee.',
            tyHead: '*Salamat*, farmers!', tyText: 'To every farmer who plans with Anee: thank you for growing with us this year.',
            wcLabel: 'WELCOME TO THE TEAM', wcName: 'Welcome, *Ben*!', wcRole: 'Field agent, Nueva Ecija', wcText: 'Say hi when you see him in the field 👋',
            annLabel: 'HAPPY ANNIVERSARY', annNum: '3', annUnit: 'years', annHead: 'Three years of *growing* with farmers', annSub: 'Salamat sa inyong tiwala.',
            comLabel: 'OUR FARMERS', comHead: 'The faces of *Anee*', comSub: 'Farmers from 31 provinces and counting.',
            frLabel: 'FROM THE FIELD', frHead: 'A *healthy* field, week 6',
            polLabel: 'FIELD MEMORIES', polCaption: 'Harvest day 🌾', polHead: 'A harvest worth *remembering*',
            c2Label: 'BEFORE & AFTER', c2Head: 'Same field, *two* seasons',
            c3Label: 'FIELD DAY', c3Head: 'Our *field day* in pictures',
            c4Label: 'Salamat, farmers!',
            phLabel: 'IN THE APP', phHead: 'Your whole season, *one tap* away', phSub: 'Free for every farmer.',
            brLabel: 'NEW WEBSITE', brHead: 'Plan your farm on *anee.io*',
            cbHead: 'Golden *palay*, ready for harvest', cbSub: 'Week 16 on Mang Ramon\'s farm.',
            clLabel: 'HARVEST SEASON',
            cpLabel: 'FARMER SPOTLIGHT', cpHead: 'Meet *Aling Nena*', cpSub: 'Corn and palay farmer, Isabela.',
            g6Head: 'Our farmers this *week*',
            fcHead: 'Grow a *bigger* harvest this season', fcCta: 'Get started →',
            calLabel: 'FARM CALENDAR', calHead: 'Your farm tasks this *month*', calMarks: '5, 12, 20', calEvents: ['5th — Apply basal fertilizer', '12th — Free farm class', '20th — Check for pests'],
            schLabel: 'THIS WEEK', schHead: 'Anee\'s *weekly* lives', schRows: [['Day', 'Time', 'What'], ['Mon', '7 PM', 'Ask an agronomist'], ['Wed', '6 PM', 'Farm class'], ['Fri', '7 PM', 'Pest watch'], ['Sat', '8 AM', 'Field visit']],
            hrsLabel: 'HELP DESK', hrsHead: 'When to *reach* us', hrsRows: [['Monday – Friday', '7 AM – 7 PM'], ['Saturday', '7 AM – 12 NN'], ['Sunday', 'Ask Anee in the app']], hrsSub: 'Anee answers in the app any time, day or night.',
            agLabel: 'FARM CLASS', agHead: 'Farm planning *workshop*', agenda: ['6:00 PM — Welcome', '6:15 PM — Know your soil', '6:45 PM — Plan your season', '7:30 PM — Ask an agronomist'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 12', sdTitle: 'Free farm planning *workshop*', sdPlace: '6:00 PM · Online · Free',
            dlBig: 'LAST DAY', dlHead: 'Sign up for the *farm class* today', dlCta: 'Sign up free',
            remLabel: 'FARM REMINDER', remHead: 'Time to apply *urea*!', remChips: ['🌾 Tillering stage', '📅 Day 20 to 25'],
            tkLabel: 'FREE SEATS', tkHead: 'Join our *farm field day*', tkTitle: 'Anee Field Day', tkDetails: 'Dec 12 · 8:00 AM\nNueva Ecija', tkCta: 'Reserve a seat',
            rmLabel: 'ROADMAP', rmHead: 'What\'s *next* for Anee', roadmap: ['Q1 — Market prices', 'Q2 — SMS alerts', 'Q3 — More crops', 'Q4 — Co-op tools'],
            mpLabel: 'PLANTING CALENDAR', mpHead: 'Palay, *month by month*', mpRows: [['Month', 'Task'], ['June', 'Prepare the land'], ['July', 'Plant'], ['August', 'Fertilize, weed'], ['October', 'Harvest']],
        },
        dragonscale: {
            rv3Label: 'PLAYER REVIEWS', rv3Head: 'What players *say*', reviews3: ['“The most fun board game in years!” — ★★★★★  Bea S.', '“My barkada plays every Friday.” — ★★★★★  Migs T.', '“Easy to learn, hard to put down.” — ★★★★★  Kat L.'],
            csLabel: 'GAME STORY', csHead: 'How a classic became *Tactics!*', csStats: ['*50k* — battles', '*16k* — players', '*4.8★* — rating'], csQuote: 'We wanted the game our parents played, made for today.',
            teamLabel: 'MEET THE TEAM', teamName: '*Cris* Lim', teamRole: '3D artist', teamFacts: ['🎨 Draws every piece', '🎮 Retro gamer', '🍜 Ramen fan'],
            tgLabel: 'OUR TEAM', tgHead: 'The *makers* behind the games', tgPeople: [['Cris', '3D artist'], ['Dan', 'Game design'], ['Eli', 'Code']],
            fnLabel: 'A NOTE FROM THE STUDIO', fnHead: 'Why we make *games*', fnText: 'We grew up playing Salpakan on paper boards. We make games that bring people to one table, even when they are far apart.', fnName: 'Dragon Scale Games',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Building the *Volcano* board', btsCaption: 'Late night play-test 🌋',
            awLabel: 'AWARD', awHead: 'Best *indie* game 2026', awSub: 'Thank you to every player!',
            tyHead: '*Thank you*, players!', tyText: 'Every battle, every bluff, every game night: thank you for playing with us.',
            wcLabel: 'NEW TEAM MEMBER', wcName: 'Welcome, *Eli*!', wcRole: 'Game developer', wcText: 'Say hi in the comments 👋',
            annLabel: 'HAPPY BIRTHDAY', annNum: '1', annUnit: 'year', annHead: 'One year of *Salpakan Tactics!*', annSub: 'Thank you for every battle.',
            comLabel: 'GAME NIGHTS', comHead: 'Our players, *everywhere*', comSub: 'Send us your game night photos!',
            frLabel: 'SNEAK PEEK', frHead: 'A *new* board is coming',
            polLabel: 'GAME NIGHT', polCaption: 'GG, barkada! 🎮', polHead: 'Game night *memories*',
            c2Label: 'THEN & NOW', c2Head: 'The classic, *reborn*',
            c3Label: 'HIGHLIGHTS', c3Head: 'Tournament *highlights*',
            c4Label: 'GG, everyone!',
            phLabel: 'ON YOUR PHONE', phHead: 'Battle *anywhere*', phSub: 'Free in your browser, no download.',
            brLabel: 'NEW WEBSITE', brHead: 'Play free at *dragonscalegames.digital*',
            cbHead: 'The *Volcano* board is here', cbSub: 'Lava, smoke and a whole new battle.',
            clLabel: 'NEW BOARD',
            cpLabel: 'PLAYER SPOTLIGHT', cpHead: 'Meet *Bea S.*', cpSub: 'Top player, 148 wins this week.',
            g6Head: 'Your *game nights*',
            fcHead: 'Your next *game night* starts here', fcCta: 'Play free',
            calLabel: 'THIS MONTH', calHead: 'Game *events* this month', calMarks: '6, 13, 20', calEvents: ['6th — Double XP weekend', '13th — Tournament night', '20th — New board drops'],
            schLabel: 'THIS WEEK', schHead: 'Our weekly *game nights*', schRows: [['Day', 'Time', 'What'], ['Mon', '8 PM', 'Dev stream'], ['Wed', '8 PM', 'Classic night'], ['Fri', '9 PM', 'Power-up chaos'], ['Sat', '8 PM', 'Tournament']],
            hrsLabel: 'SUPPORT', hrsHead: 'Need *help*?', hrsRows: [['Monday – Friday', '10 AM – 7 PM'], ['Saturday', '10 AM – 3 PM'], ['Sunday', 'Rest day 🎮']], hrsSub: 'Message us on Facebook any time.',
            agLabel: 'TOURNAMENT', agHead: 'Tournament night *program*', agenda: ['7:30 PM — Check-in', '8:00 PM — Round 1', '9:00 PM — Semi-finals', '10:00 PM — Grand final'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 20', sdTitle: 'Salpakan *tournament* night', sdPlace: '8:00 PM · Online · Free entry',
            dlBig: 'LAST DAY', dlHead: 'The holiday sale ends *tonight*', dlCta: 'Shop now',
            remLabel: 'REMINDER', remHead: 'Tournament *tonight*!', remChips: ['🕗 8:00 PM', '🏆 Prizes'],
            tkLabel: 'REGISTER NOW', tkHead: 'Join the *tournament*', tkTitle: 'Tournament Night', tkDetails: 'Dec 20 · 8:00 PM\nOnline', tkCta: 'Join free',
            rmLabel: 'ROADMAP', rmHead: 'What\'s *next* for us', roadmap: ['Q1 — Android app', 'Q2 — Clans', 'Q3 — New game', 'Q4 — World cup'],
            mpLabel: 'EVENTS', mpHead: 'Our events, *month by month*', mpRows: [['Month', 'Event'], ['January', 'Season 2 starts'], ['February', 'Valentine boards'], ['March', 'School league'], ['April', 'Summer cup']],
        },
        johntugare: {
            rv3Label: 'CLIENT REVIEWS', rv3Head: 'What clients *say*', reviews3: ['“Put a real client\'s words here.” — ★★★★★  Client name', '“Only post reviews people gave you.” — ★★★★★  Client name', '“Ask first before you quote anyone.” — ★★★★★  Client name'],
            csLabel: 'CASE STUDY', csHead: 'anee.io: AI for *Filipino farmers*', csStats: ['*60+* — farm tools', '*229* — pests and diseases', '*Free* — Libre plan'], csQuote: 'If it doesn\'t work in a rice field at noon, it doesn\'t ship.',
            teamLabel: 'ABOUT ME', teamName: '*John* Tugare', teamRole: 'AI solutions architect', teamFacts: ['💻 13+ years building', '🤖 Custom AI, SEO and GEO', '📍 Pangasinan, PH'],
            tgLabel: 'HOW I WORK', tgHead: 'Three *hats*, one job', tgPeople: [['Build', 'AI that does one job well'], ['Grow', 'SEO, GEO and marketing'], ['Teach', 'Your team runs it']],
            fnLabel: 'A NOTE FROM JOHN', fnHead: 'Why I build *AI*', fnText: 'I have built for the web since 2013. AI is the biggest shift I have seen, and small businesses should get it first, not last.', fnName: 'John Tugare',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Building an *AI agent*', btsCaption: 'Day 3 of a client build 💻',
            awLabel: 'MILESTONE', awHead: '*11* certifications, and counting', awSub: 'In AI, the learning never stops.',
            tyHead: '*Thank you*!', tyText: 'To everyone who built, learned and grew with me: thank you for a great year.',
            wcLabel: 'WELCOME', wcName: 'Welcome, *new followers*!', wcRole: 'Builders, marketers and owners', wcText: 'Here you get AI, SEO and GEO, explained plainly 🚀',
            annLabel: 'MILESTONE', annNum: '13', annUnit: 'years', annHead: '13 years of building for the *web*', annSub: 'And the best part is just starting.',
            comLabel: 'WHO I HELP', comHead: 'Businesses that want to be *found*', comSub: 'On Google, and in AI answers.',
            frLabel: 'LATELY', frHead: 'Workshop day with *business owners*',
            polLabel: 'MEMORIES', polCaption: 'HackTheNorth.PH TCON4 🎤', polHead: 'Speaking about *tech* up north',
            c2Label: 'BEFORE & AFTER', c2Head: 'The same inbox, *handled two ways*',
            c3Label: 'HIGHLIGHTS', c3Head: 'This month\'s *builds*',
            c4Label: 'Thank you for building with me!',
            phLabel: 'AI BUILD', phHead: 'An AI agent on *every* phone', phSub: 'Answers leads in seconds.',
            brLabel: 'NEW BUILD', brHead: 'A website that *answers* back',
            cbHead: 'An AI that *books* while you sleep', cbSub: 'Grounded in your own data.',
            clLabel: 'NEW BUILD',
            cpLabel: 'SPOTLIGHT', cpHead: 'Meet *John Tugare*', cpSub: 'AI solutions architect, Pangasinan.',
            g6Head: 'Builds from *this year*',
            fcHead: 'Custom *AI* for your business', fcCta: "Let's talk →",
            calLabel: 'THIS MONTH', calHead: 'Talks and *live sessions*', calMarks: '4, 12, 18', calEvents: ['4th — AI for shops (live)', '12th — SEO and GEO Q&A', '18th — Office hours'],
            schLabel: 'THIS WEEK', schHead: 'My weekly *office hours*', schRows: [['Day', 'Time', 'What'], ['Mon', '9 AM', 'Client builds'], ['Tue', '2 PM', 'SEO and GEO Q&A'], ['Thu', '8 PM', 'LinkedIn live'], ['Fri', '3 PM', 'Q&A']],
            hrsLabel: 'OFFICE HOURS', hrsHead: 'When to *book* a call', hrsRows: [['Monday – Friday', '9 AM – 6 PM'], ['Saturday', 'By appointment'], ['Sunday', 'Closed']], hrsSub: 'The AI on my site answers any time.',
            agLabel: 'WORKSHOP', agHead: 'AI for small business: *agenda*', agenda: ['2:00 PM — Welcome', '2:15 PM — What AI can do', '3:00 PM — Live build', '3:45 PM — Q&A'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 12', sdTitle: 'AI for *small business*', sdPlace: '2:00 PM · Online · Free',
            dlBig: 'LAST DAY', dlHead: 'Free AI audits end *today*', dlCta: 'Book a call',
            remLabel: 'REMINDER', remHead: 'The workshop is *tomorrow*!', remChips: ['📅 Dec 12', '🕑 2:00 PM'],
            tkLabel: 'FREE SEATS', tkHead: 'Join the *AI workshop*', tkTitle: 'AI for Small Business', tkDetails: 'Dec 12 · 2:00 PM\nOnline', tkCta: 'Save my seat',
            rmLabel: 'ROADMAP', rmHead: 'Your AI journey, *step by step*', roadmap: ['Week 1 — Discovery call', 'Week 2 — First pilot', 'Week 3 — Team training', 'Month 2 — Scale up'],
            mpLabel: 'THE PLAN', mpHead: 'Your AI plan, *month by month*', mpRows: [['Month', 'Focus'], ['Month 1', 'Answer leads with AI'], ['Month 2', 'Fix the SEO basics'], ['Month 3', 'Get cited by AI answers'], ['Month 4', 'Scale what works']],
        },
        fridaytech: {
            rv3Label: 'LISTENER REVIEWS', rv3Head: 'What the tambayan *says*', reviews3: ['“Tech explained like a barkada would.” — ★★★★★  Bea S.', '“My Friday kape is not complete without it.” — ★★★★★  Paolo R.', '“Finally, AI in plain Taglish.” — ★★★★★  Migs T.'],
            csLabel: 'EPISODE RECAP', csHead: 'The *AI at work* episode', csStats: ['*5* — tools we tried', '*30 min* — of kape talk', '*20+* — of your questions'], csQuote: 'Let AI write the first draft. Your own brain writes the final one.',
            teamLabel: 'MEET THE HOST', teamName: '*John* Tugare', teamRole: 'Host, Friday Tech Tambayan', teamFacts: ['💻 AI and web developer', '🎙️ Talks tech every Friday', '☕ Kapeng barako'],
            tgLabel: 'THE TAMBAYAN', tgHead: 'The people *behind* the mic', tgPeople: [['John', 'Host'], ['Ana', 'Co-host'], ['Ben', 'Producer']],
            fnLabel: 'A NOTE FROM THE HOST', fnHead: 'Why we talk tech on *Fridays*', fnText: 'Tech moves fast, and most of it is explained in jargon. Every Friday, we slow down, grab a kape and talk about it like friends.', fnName: 'John Tugare',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Setting up for *Friday*', btsCaption: 'Mic check, kape check ☕',
            awLabel: 'MILESTONE', awHead: '*50* Fridays of tech talk', awSub: 'Salamat to everyone who hangs out with us.',
            tyHead: '*Salamat*, tambayan!', tyText: 'To everyone who listens, asks and shares: thank you for making our Fridays fun.',
            wcLabel: 'THIS FRIDAY\'S GUEST', wcName: 'Welcome, *Ana*!', wcRole: 'Web developer, Manila', wcText: 'Catch her live on the tambayan this Friday 🎙️',
            annLabel: 'HAPPY ANNIVERSARY', annNum: '1', annUnit: 'year', annHead: 'One year of *Friday* tech talk', annSub: 'And many more cups of kape to come.',
            comLabel: 'OUR TAMBAYAN', comHead: 'The *Friday* crowd', comSub: 'Students, devs, creators and the curious.',
            frLabel: 'LATELY', frHead: 'Recording day at the *tambayan*',
            polLabel: 'MEMORIES', polCaption: 'Episode 1 🎙️', polHead: 'Where the *tambayan* started',
            c2Label: 'BEFORE & AFTER', c2Head: 'The same phone, *cleaned up*',
            c3Label: 'HIGHLIGHTS', c3Head: 'This month\'s *episodes*',
            c4Label: 'Salamat, tambayan!',
            phLabel: 'ON YOUR PHONE', phHead: 'Tech talk in your *pocket*', phSub: 'Watch every Friday on our page.',
            brLabel: 'NEW EPISODE', brHead: 'Tech talk, *every Friday*',
            cbHead: 'The *AI special* is live', cbSub: 'Tools you can try tonight.',
            clLabel: 'NEW EPISODE',
            cpLabel: 'GUEST SPOTLIGHT', cpHead: 'Meet *Ana Cruz*', cpSub: 'Web developer and this week\'s guest.',
            g6Head: 'Episodes from *this month*',
            fcHead: 'Tech talk over *kape*', fcCta: 'Join the tambayan →',
            calLabel: 'THIS MONTH', calHead: 'Fridays at the *tambayan*', calMarks: '5, 12, 19, 26', calEvents: ['5th — AI tools for work', '12th — Phone care 101', '19th — Spot the scam', '26th — Ask us anything'],
            schLabel: 'THIS FRIDAY', schHead: 'The tambayan *run-down*', schRows: [['Time', 'Segment', 'What'], ['8:00', 'Kape talk', 'This week in tech'], ['8:20', 'Tool of the week', 'One app to try'], ['8:40', 'Ask the Tambayan', 'Your questions'], ['9:00', 'Hot take', 'Agree or not?']],
            hrsLabel: 'WHEN WE\'RE LIVE', hrsHead: 'Catch us *live*', hrsRows: [['Friday', '8 PM – 9 PM'], ['Replays', 'Any time'], ['Your questions', 'Open all week']], hrsSub: 'Drop your questions on the page any time.',
            agLabel: 'TONIGHT', agHead: 'Friday tambayan: *agenda*', agenda: ['8:00 PM — Kape and catch-up', '8:15 PM — This week in tech', '8:40 PM — Tool of the week', '9:00 PM — Your questions'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 12', sdTitle: 'The *year-end* tech special', sdPlace: '8:00 PM · Live on our page',
            dlBig: 'LAST CALL', dlHead: 'Send your questions *tonight*', dlCta: 'Ask now',
            remLabel: 'REMINDER', remHead: 'The tambayan is *tonight*!', remChips: ['☕ 8:00 PM', '🎙️ Live'],
            tkLabel: 'FREE SEAT', tkHead: 'Join the *live* tambayan', tkTitle: 'Friday Tech Tambayan', tkDetails: 'Friday · 8:00 PM\nOnline', tkCta: 'Remind me',
            rmLabel: 'COMING UP', rmHead: 'What\'s *next* on the tambayan', roadmap: ['Next — AI tools for work', 'Then — Phone care 101', 'Soon — Coding for beginners', 'Later — Guests from PH tech'],
            mpLabel: 'THE PLAN', mpHead: 'Our topics, *month by month*', mpRows: [['Month', 'Topic'], ['January', 'AI for beginners'], ['February', 'Online safety'], ['March', 'Gadgets, honestly'], ['April', 'Your first website']],
        },
        touristguide: {
            rv3Label: 'TRAVELLER REVIEWS', rv3Head: 'What travellers *say*', reviews3: ['“Clear, honest and easy to follow.” — ★★★★★  Mira, Germany', '“Our ferry plan worked out perfectly.” — ★★★★★  Tom, Australia', '“The food guide was our favourite part.” — ★★★★★  Aiko, Japan'],
            csLabel: 'TRIP RECAP', csHead: 'Two weeks across *the Visayas*', csStats: ['*4* — islands', '*3* — ferry rides', '*14* — days'], csQuote: 'Plan the big hops, then leave room to wander.',
            teamLabel: 'MEET THE TEAM', teamName: '*Ana* Cruz', teamRole: 'Travel writer, TouristGuide.ph', teamFacts: ['🏝️ Grew up near the sea', '🍲 Loves sinigang, a sour soup', '📸 Shoots at sunrise'],
            tgLabel: 'OUR TEAM', tgHead: 'The people *behind* the guides', tgPeople: [['Ana', 'Writer'], ['Ben', 'Photographer'], ['Cris', 'Editor']],
            fnLabel: 'A NOTE FROM THE EDITOR', fnHead: 'Why we write about *the Philippines*', fnText: 'More than 7,000 islands can feel like a lot to plan. We write the guides we wished we had on our first trip: clear, honest and local.', fnName: 'The editor',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Checking every *ferry* route', btsCaption: 'Port day, notebook out 📓',
            awLabel: 'MILESTONE', awHead: 'Our guides now cover *all three* island groups', awSub: 'Thank you to everyone who reads and shares them.',
            tyHead: '*Thank you*, travellers!', tyText: 'To everyone who reads, asks and shares: thank you for exploring the Philippines with us.',
            wcLabel: 'NEW ON THE TEAM', wcName: 'Welcome, *Ben*!', wcRole: 'Photographer, Cebu', wcText: 'Look out for his photos in our Visayas guides 📸',
            annLabel: 'HAPPY ANNIVERSARY', annNum: '1', annUnit: 'year', annHead: 'One year of *travel guides*', annSub: 'And many more islands to go.',
            comLabel: 'OUR COMMUNITY', comHead: 'Travellers from *everywhere*', comSub: 'First-timers, divers, food lovers and the curious.',
            frLabel: 'LATELY', frHead: 'A quiet morning in *Vigan*',
            polLabel: 'MEMORIES', polCaption: 'First sunset in El Nido 🌅', polHead: 'Where the *journey* started',
            c2Label: 'THIS WEEK', c2Head: 'Two islands, *one week*',
            c3Label: 'HIGHLIGHTS', c3Head: 'This month\'s *island guides*',
            c4Label: 'Thank you, travellers!',
            phLabel: 'ON YOUR PHONE', phHead: 'Your travel guide in your *pocket*', phSub: 'Open it on your phone, wherever you are.',
            brLabel: 'NEW GUIDE', brHead: 'Travel guides, *island by island*',
            cbHead: 'The *Siargao* guide is live', cbSub: 'Surf spots, stays and how to get there.',
            clLabel: 'NEW GUIDE',
            cpLabel: 'LOCAL SPOTLIGHT', cpHead: 'Meet *Ana Cruz*', cpSub: 'Travel writer and this week\'s guide to Cebu.',
            g6Head: 'Guides from *this month*',
            fcHead: 'Your next *island* starts here', fcCta: 'Start planning →',
            calLabel: 'THIS MONTH', calHead: 'New guides *this month*', calMarks: '5, 12, 19, 26', calEvents: ['5th — Siargao', '12th — Bohol', '19th — Vigan', '26th — Palawan'],
            schLabel: 'THIS WEEK', schHead: 'Our guide *schedule*', schRows: [['Day', 'Time', 'What'], ['Mon', '9 AM', 'An island guide'], ['Wed', '9 AM', 'A food guide'], ['Fri', '8 PM', 'Live Q&A'], ['Sun', '9 AM', 'Festival news']],
            hrsLabel: 'WHEN TO FIND US', hrsHead: 'Ask us *anything*', hrsRows: [['Guides', 'Online any time'], ['Messages', 'Open all week'], ['Live Q&A', 'Fridays, 8 PM']], hrsSub: 'All times are Philippine time (UTC+8).',
            agLabel: 'TONIGHT', agHead: 'Live Q&A: *agenda*', agenda: ['8:00 PM — Hello and travel news', '8:15 PM — This week\'s island', '8:40 PM — The food corner', '9:00 PM — Your questions'],
            sdLabel: 'SAVE THE DATE', sdDate: 'MAY 15', sdTitle: 'Pahiyas in *Lucban*', sdPlace: 'Every May 15 · Lucban, Quezon',
            dlBig: 'LAST CALL', dlHead: 'Send your questions *tonight*', dlCta: 'Ask now',
            remLabel: 'REMINDER', remHead: 'Sinulog is *this Sunday*!', remChips: ['📍 Cebu City', '🎉 Third Sunday of January'],
            tkLabel: 'FREE SEAT', tkHead: 'Join our *live* travel Q&A', tkTitle: 'TouristGuide.ph Live', tkDetails: 'Friday · 8:00 PM PHT\nOnline', tkCta: 'Remind me',
            rmLabel: 'COMING UP', rmHead: 'Guides *coming next*', roadmap: ['Next — Siargao', 'Then — Bohol', 'Soon — Batanes', 'Later — Camiguin'],
            mpLabel: 'THE PLAN', mpHead: 'Where to go, *month by month*', mpRows: [['Month', 'Go for'], ['January', 'Sinulog in Cebu'], ['February', 'Panagbenga in Baguio'], ['May', 'Pahiyas in Lucban'], ['October', 'MassKara in Bacolod']],
        },
        salpakan: {
            rv3Label: 'PLAYER REVIEWS', rv3Head: 'What Generals *say*', reviews3: ['“The Salpakan I grew up with, but better.” — ★★★★★  Paolo R.', '“My Spy finally gets respect.” — ★★★★★  Bea S.', '“Ranked mode is addictive!” — ★★★★★  Migs T.'],
            csLabel: 'SEASON STORY', csHead: 'Season 1, by the *numbers*', csStats: ['*100k* — flags', '*18k* — Generals', '*2.4M* — clashes'], csQuote: 'It is the Salpakan I grew up with, but way more fun.',
            teamLabel: 'MEET THE TEAM', teamName: '*Dan* Reyes', teamRole: 'Game designer', teamFacts: ['🎖️ Ex-chess club', '🃏 Power-up maker', '🍔 Burger fan'],
            tgLabel: 'OUR TEAM', tgHead: 'The *Generals* behind the game', tgPeople: [['Dan', 'Game design'], ['Cris', '3D art'], ['Eli', 'Code']],
            fnLabel: 'A NOTE FROM THE STUDIO', fnHead: 'Why we rebuilt *Salpakan*', fnText: 'We played Salpakan on paper boards growing up. Tactics! keeps the bluffs and the hidden ranks, and adds the fun of today.', fnName: 'Dragon Scale Games',
            btsLabel: 'BEHIND THE SCENES', btsHead: 'Building the *Fortress* board', btsCaption: 'Play-test night 🏰',
            awLabel: 'AWARD', awHead: 'Best *strategy* game 2026', awSub: 'Salute to every General!',
            tyHead: '*Salamat*, Generals!', tyText: 'Every bluff, every Spy, every captured Flag: thank you for battling with us.',
            wcLabel: 'NEW RECRUIT', wcName: 'Welcome, *Eli*!', wcRole: 'Game developer', wcText: 'Say hi in the comments 👋',
            annLabel: 'HAPPY BIRTHDAY', annNum: '1', annUnit: 'year', annHead: 'One year of *battles*', annSub: 'Thank you, Generals.',
            comLabel: 'OUR GENERALS', comHead: 'Battles *everywhere*', comSub: 'Send us your best battle photos!',
            frLabel: 'SNEAK PEEK', frHead: 'The *Fortress* board',
            polLabel: 'BATTLE NIGHT', polCaption: 'Flag captured! 🚩', polHead: 'Battle night *memories*',
            c2Label: 'THEN & NOW', c2Head: 'The paper board, *reborn*',
            c3Label: 'HIGHLIGHTS', c3Head: 'Season finals *highlights*',
            c4Label: 'Salute, Generals!',
            phLabel: 'ON YOUR PHONE', phHead: 'Battle *anywhere*', phSub: 'Free in your browser.',
            brLabel: 'PLAY NOW', brHead: 'Battle free on the *web*',
            cbHead: 'The *Fortress* board is here', cbSub: 'Walls, towers and a whole new battle.',
            clLabel: 'SEASON 2',
            cpLabel: 'GENERAL SPOTLIGHT', cpHead: 'Meet *Paolo R.*', cpSub: 'Season 1 champion.',
            g6Head: 'Your *battles* this week',
            fcHead: 'Your next *battle* starts here', fcCta: 'Play free',
            calLabel: 'THIS MONTH', calHead: 'Battle *events* this month', calMarks: '6, 13, 20', calEvents: ['6th — Double XP weekend', '13th — Clan battles', '20th — Season finals'],
            schLabel: 'THIS WEEK', schHead: 'Weekly *battle* nights', schRows: [['Day', 'Time', 'What'], ['Mon', '8 PM', 'Classic night'], ['Wed', '8 PM', 'Power-up chaos'], ['Fri', '9 PM', 'Ranked rush'], ['Sat', '8 PM', 'Tournament']],
            hrsLabel: 'SUPPORT', hrsHead: 'Need *help*, General?', hrsRows: [['Monday – Friday', '10 AM – 7 PM'], ['Saturday', '10 AM – 3 PM'], ['Sunday', 'Battle day ⚔️']], hrsSub: 'Message us on Facebook any time.',
            agLabel: 'SEASON FINALS', agHead: 'Finals night *program*', agenda: ['7:30 PM — Check-in', '8:00 PM — Quarter-finals', '9:00 PM — Semi-finals', '10:00 PM — Grand final'],
            sdLabel: 'SAVE THE DATE', sdDate: 'DEC 20', sdTitle: 'Season *finals* night', sdPlace: '8:00 PM · Live on the board',
            dlBig: 'LAST DAY', dlHead: 'Double XP ends *tonight*', dlCta: 'Play now',
            remLabel: 'REMINDER', remHead: 'Finals *tonight*, Generals!', remChips: ['🕗 8:00 PM', '🏆 Gold skin prize'],
            tkLabel: 'REGISTER NOW', tkHead: 'Battle in the *finals*', tkTitle: 'Season Finals', tkDetails: 'Dec 20 · 8:00 PM\nOnline', tkCta: 'Join free',
            rmLabel: 'ROADMAP', rmHead: 'What\'s *next* on the board', roadmap: ['Q1 — Season 2', 'Q2 — Clan wars', 'Q3 — School league', 'Q4 — World cup'],
            mpLabel: 'SEASON PLAN', mpHead: 'Season 2, *month by month*', mpRows: [['Month', 'What'], ['January', 'Season 2 starts'], ['February', 'Fortress board'], ['March', 'Clan wars'], ['April', 'Finals']],
        },
    });
})();
