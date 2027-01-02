/*
 * DS AXIS Studio: Post designer templates, pack 1: announce & sell, tips & how-to.
 * Each template lays itself out for square, portrait, story and wide sizes in
 * the company's kit and starts in the company's own words (samples below; the
 * AI or you replace them). Builders: Studio.D.B (studio-design.js).
 */
(function () {
    'use strict';

    const D = window.Studio.D;
    const { T, HEAD, SUB, LABEL, BUTTON, BADGE, S, PANEL, P, LOGO, LOGOC, DECO, DECO_TR, WEB, PAGE, geo, stack, column, TABLE, LIST } = D.B;

    // headline sizes on a 1080 short side (fromTemplate grows wide and story canvases)
    const big = (g) => (g.land ? 84 : g.tall ? 100 : 90);
    const mid = (g) => (g.land ? 66 : g.tall ? 80 : 72);
    const sm = (g) => (g.land ? 58 : g.tall ? 70 : 62);

    /** Two lists side by side (one under the other on a story): do & don't, pros & cons. */
    function twoLists(W, H, label, head, a, b) {
        const g = geo(W, H);
        const side = !g.tall;
        const gx = 0.03, cw = side ? (g.CW - gx) / 2 : g.CW;
        const L1 = LABEL({ text: label }), H1 = HEAD({ text: head, size: g.land ? 54 : 68 });
        column([L1, H1], g.M, g.CW, g.land ? [0.1, 0.84] : [0.11, 0.85], { g });
        const size = g.land ? 28 : side ? 33 : 39;
        const make = (spec, x, after, gap) => {
            const t = LABEL({ name: spec.title, role: undefined, text: spec.title, x, w: cw, after, gap });
            const l = LIST({ name: spec.title + ' list', role: spec.role, items: spec.items, marker: spec.marker, style: 'card', size, x, w: cw, after: t.id, gap: 20 });
            return [t, l];
        };
        const A = make(a, g.M, H1.id, 44);
        const B = make(b, side ? g.M + cw + gx : g.M, side ? H1.id : A[1].id, side ? 44 : 34);
        return { bg: PAGE, layers: [LOGO({ x: g.M, y: g.tall ? 0.91 : 0.895, size: 44 }), L1, H1, ...A, ...B] };
    }

    D.addTemplates('announce', {
        launch: {
            label: 'App launch', hint: 'Your app on a phone, and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.launchLabel }), HEAD({ text: s.launchHead, size: g.tall ? 88 : g.land ? 58 : 64 }), SUB({ text: s.launchSub, size: g.land ? 30 : 34 }), BUTTON({ text: s.launchCta })];
                if (g.tall) {
                    return stack(W, H, { top: words, body: [P({ name: 'Phone screen', frame: 'phone', wf: 0.56, fill: true, minH: 0.3, maxH: 0.56, gap: 60 })] }, { align: 'center', deco: 'none' });
                }
                const pw = g.land ? 0.21 : 0.33;
                const ph = Math.min(0.84, g.sq(pw) * 2.05);
                const px = 1 - g.M - pw - (g.land ? 0.05 : 0.02);
                column(words, g.M, px - g.M - 0.05, g.land ? [0.2, 0.86] : [0.17, 0.88], { g });
                return {
                    bg: PAGE,
                    layers: [
                        DECO({ x: px - 0.14, y: 0.5 - ph / 2 - 0.08, w: pw + 0.28, h: ph + 0.16 }),
                        LOGO({ x: g.M, y: 0.07, w: g.land ? 0.3 : 0.4 }),
                        ...words,
                        P({ name: 'Phone screen', frame: 'phone', x: px, y: 0.5 - ph / 2 + (g.land ? 0.03 : 0.035), w: pw, h: ph }),
                    ],
                };
            },
        },
        feature: {
            label: 'New feature', hint: 'Your website or app in a browser',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.featLabel }), HEAD({ text: s.featHead, size: mid(g) }), SUB({ text: s.featSub })],
                    body: [P({ name: 'Screenshot', frame: 'browser', fill: true, minH: 0.25, maxH: g.land ? 0.78 : 0.5 })],
                }, { split: 0.4, deco: 'none' });
            },
        },
        sale: {
            label: 'Big sale', hint: 'A huge offer, confetti and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [LABEL({ text: s.saleLabel }), T({ name: 'Big offer', role: 'number', text: '*' + s.saleBig + '*', size: g.land ? 124 : g.tall ? 180 : 160, weight: 900, lh: 0.98, gap: 24 }), HEAD({ text: s.saleHead, size: sm(g), gap: 30 }), SUB({ text: s.saleSub, size: 34 })],
                    end: [BUTTON({ text: s.saleCta })],
                }, { align: 'center', deco: 'none', vc: g.land ? [0.17, 0.8] : [0.17, 0.85] });
                out.layers.unshift(DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 1, h: g.land ? 0.15 : 0.13 }));
                return out;
            },
        },
        voucher: {
            label: 'Voucher / promo code', hint: 'A ticket with the amount and the code',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.vLabel }), head = HEAD({ text: s.vHead, size: g.land ? 56 : 66 }), terms = SUB({ name: 'Terms', text: s.vTerms, size: 30 });
                const amount = T({ name: 'Amount', role: 'number', text: s.vAmount, size: g.land ? 88 : 116, weight: 900, color: 'k.btnInk', hl: '', lh: 1 });
                const code = T({ name: 'Code', text: s.vCode, size: 32, weight: 800, font: 'body', color: 'k.btnInk', hl: '', ls: 0.12, gap: 14 });
                const tk = S({ name: 'Voucher', shape: 'ticket', fill: 'k.btn', kitOutline: true, shadow: true, wrap: [amount.id, code.id], pad: 60, padTop: 66, padBottom: 62 });
                if (g.land) {
                    column([label, head, terms], g.M, 0.4, g.VC, { g });
                    column([amount, code], 0.54, 0.41, g.VC, { g, center: true });
                    Object.assign(tk, { x: 0.52, w: 0.45 });
                    return { bg: PAGE, layers: [LOGO({ x: g.M, y: 0.07, w: 0.3 }), label, head, terms, tk, amount, code] };
                }
                const last = column([label, head], g.M, g.CW, [0.13, 0.85], { g, center: true });
                amount.gap = 50 + 66;
                column([amount, code], g.M + 0.06, g.CW - 0.12, null, { g, center: true, after: last });
                Object.assign(tk, { x: g.M, w: g.CW });
                terms.gap = 40;
                column([terms], g.M, g.CW, null, { g, center: true, after: tk });
                return { bg: PAGE, layers: [DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 1, h: 0.1 }), label, head, tk, amount, code, terms, LOGOC(g, { y: g.tall ? 0.91 : 0.895 })] };
            },
        },
        product: {
            label: 'Product spotlight', hint: 'A photo, a price and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const grow = g.land ? 1.2 : g.tall ? 1.08 : 1;
                const name = HEAD({ text: s.prodName, size: g.land ? 58 : 66 }), sub = SUB({ text: s.prodSub, size: 34 }), cta = BUTTON({ text: s.prodCta });
                const bw = g.land ? 0.16 : 0.26;
                const layers = [];
                let bx, by;
                if (g.land) {
                    const words = [LABEL({ text: s.prodLabel }), name, sub, cta];
                    column(words, 0.53, 0.42, g.VC, { g });
                    layers.push(P({ name: 'Product photo', frame: 'kit', x: 0.05, y: 0.1, w: 0.42, h: 0.8 }), LOGO({ x: 0.53, y: 0.07, w: 0.3, size: 38 }), ...words);
                    bx = 0.05 + 0.42 - bw * 0.62;
                    by = 0.04;
                } else {
                    const ph = g.tall ? 0.4 : H > W * 1.2 ? 0.4 : 0.36;
                    const photo = P({ name: 'Product photo', frame: 'kit', x: g.M, y: g.tall ? 0.08 : 0.06, w: g.CW, h: ph });
                    column([name, sub, cta], g.M, g.CW * 0.9, null, { g, after: photo });
                    name.gap = 50;
                    layers.push(photo, name, sub, cta, LOGO({ x: g.M, y: g.tall ? 0.91 : 0.9, size: 42 }));
                    bx = 1 - g.M - bw * 0.86;
                    by = photo.y + ph - g.sq(bw) * 0.62;
                }
                const size = g.land ? 46 : 58;
                layers.push(
                    S({ name: 'Price burst', shape: 'burst', fill: 'k.btn', kitOutline: true, shadow: true, x: bx, y: by, w: bw, h: g.sq(bw), rot: -10 }),
                    T({ name: 'Price', role: 'number', text: s.prodPrice, x: bx, w: bw, y: by + g.sq(bw) / 2 - g.fy(size * grow * 0.52), size, weight: 900, color: 'k.btnInk', hl: '', align: 'center', lh: 1, rot: -10 }),
                );
                return { bg: PAGE, layers };
            },
        },
        bundle: {
            label: 'What you get', hint: 'A checklist of what is inside, and a button',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.bundleLabel }), HEAD({ text: s.bundleHead, size: mid(g) })],
                    body: [LIST({ items: s.bundleItems, marker: 'check', style: 'card', size: g.land ? 30 : 36 })],
                    end: [BUTTON({ text: s.bundleCta })],
                });
            },
        },
        preorder: {
            label: 'Pre-register', hint: 'Sign up early, get rewards',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.preLabel }), HEAD({ text: s.preHead, size: mid(g) })],
                    body: [LIST({ items: s.preItems, marker: 'emoji', style: 'cards', size: g.land ? 30 : 34 })],
                    end: [BUTTON({ text: s.preCta })],
                }, { deco: 'tr' });
            },
        },
        hiring: {
            label: "We're hiring", hint: 'The role, what you offer, apply',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.hireLabel }), HEAD({ text: s.hireRole, size: mid(g) }), SUB({ text: s.hireSub, size: 34 })],
                    body: [LIST({ items: s.hireItems, marker: 'check', style: 'plain', size: g.land ? 30 : 36 })],
                    end: [BUTTON({ text: s.hireCta })],
                }, { web: !g.land });
            },
        },
        giveaway: {
            label: 'Giveaway', hint: 'The prize and how to join',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [LABEL({ text: s.gaLabel }), HEAD({ text: s.gaPrize, size: mid(g) })],
                    body: [LIST({ items: s.gaSteps, marker: 'number', style: 'cards', size: g.land ? 28 : 34 })],
                    end: [SUB({ name: 'Deadline', text: s.gaEnds, size: 30, gap: 30 })],
                }, { deco: 'none' });
                out.layers.unshift(DECO({ name: 'Confetti', deco: 'confetti', x: g.land ? 0.45 : 0.5, y: 0, w: g.land ? 0.55 : 0.5, h: g.land ? 0.18 : 0.13 }));
                return out;
            },
        },
        winner: {
            label: 'Winner announcement', hint: 'A round photo, a name, confetti',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Winner photo', circle: true, frame: undefined, shadow: true, wf: g.land ? 0.62 : g.tall ? 0.5 : 0.36 });
                const parts = g.land
                    ? { top: [LABEL({ text: s.winLabel }), HEAD({ text: s.winName, size: big(g) }), SUB({ text: s.winSub })], body: [photo] }
                    : { top: [LABEL({ text: s.winLabel }), photo, HEAD({ text: s.winName, size: g.tall ? 96 : 84, gap: 36 }), SUB({ text: s.winSub })] };
                const out = stack(W, H, parts, { align: 'center', deco: 'none', centerBody: true, vc: g.land ? [0.15, 0.85] : [0.14, 0.85] });
                photo.h = g.sq(photo.w);
                out.layers.unshift(DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 1, h: g.land ? 0.16 : 0.12 }), DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: g.land ? 0.84 : g.tall ? 0.7 : 0.78, w: g.land ? 0.4 : 0.3, h: g.tall ? 0.12 : 0.14 }));
                return out;
            },
        },
        live: {
            label: 'Live now', hint: 'A LIVE badge, the show and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const pill = T({ name: 'Live badge', text: '●  LIVE', size: 30, weight: 800, font: 'body', color: 'white', hl: '', bg: '#e5383b', pill: true, fitW: true, padX: 0.8, padY: 0.36, ls: 0.08 });
                return stack(W, H, {
                    top: [pill, HEAD({ text: s.liveTitle, size: mid(g), gap: 30 }), SUB({ name: 'When', role: 'details', text: s.liveWhen, size: 34, weight: 700, color: 'k.ink' })],
                    body: [P({ name: 'Photo', frame: 'kit', fill: true, minH: 0.2, maxH: g.land ? 0.8 : 0.42 })],
                    end: [BUTTON({ text: s.liveCta })],
                }, { deco: 'none', split: 0.44 });
            },
        },
        webinar: {
            label: 'Webinar / talk', hint: 'The talk, the speaker, date chips',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Speaker photo', circle: true, shadow: true });
                const who = T({ name: 'Speaker', role: 'name', text: s.webSpeaker, size: 30, weight: 800, align: 'center', hl: '' });
                if (g.land) {
                    const out = stack(W, H, {
                        top: [LABEL({ text: s.webLabel }), HEAD({ text: s.webTitle, size: mid(g) }), LIST({ name: 'Details', items: s.webChips, style: 'chips', size: 26 })],
                        end: [BUTTON({ text: s.webCta })],
                        body: [Object.assign(photo, { wf: 0.62 }), Object.assign(who, { gap: 24 })],
                    }, { split: 0.5, centerBody: true, deco: 'none' });
                    photo.h = g.sq(photo.w);
                    return out;
                }
                const pw = g.tall ? 0.3 : 0.24;
                const out = stack(W, H, {
                    top: [Object.assign(photo, { wf: (pw / g.CW) }), Object.assign(who, { gap: 20 }), LABEL({ text: s.webLabel, gap: 40 }), HEAD({ text: s.webTitle, size: mid(g) }), LIST({ name: 'Details', items: s.webChips, style: 'chips', size: 28 })],
                    end: [BUTTON({ text: s.webCta })],
                }, { align: 'center', deco: 'none' });
                photo.h = g.sq(photo.w);
                return out;
            },
        },
        partner: {
            label: 'Partnership', hint: 'Your logo × theirs',
            make(W, H, s) {
                const g = geo(W, H);
                const logo = LOGO({ size: g.land ? 56 : 66, align: 'center' });
                const x = T({ name: 'Times', text: '×', size: g.land ? 70 : 90, weight: 400, font: 'body', color: 'k.hl', hl: '', lh: 1, gap: 16 });
                const them = T({ name: 'Partner', role: 'name', text: s.partName, size: g.land ? 70 : 86, weight: 900, hl: '', gap: 10 });
                const out = stack(W, H, { top: [LABEL({ text: s.partLabel }), logo, x, them, SUB({ text: s.partSub, gap: 40 })] }, { align: 'center', logo: 'none', deco: 'tr', web: true, vc: [0.12, 0.88] });
                logo.align = 'center';
                logo.gap = 44;
                return out;
            },
        },
        featuredin: {
            label: 'As featured in', hint: 'Where people saw you, as tags',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.featInLabel }), HEAD({ text: s.featInHead, size: mid(g) })],
                    body: [LIST({ name: 'Names', items: s.featIn, style: 'chips', size: g.land ? 33 : 40, gap: 0 })],
                }, { align: 'center', web: true });
            },
        },
        update: {
            label: "What's new", hint: 'An update with what changed',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.updLabel }), HEAD({ text: s.updHead, size: mid(g) })],
                    body: [LIST({ items: s.updItems, marker: 'emoji', style: 'cards', size: g.land ? 28 : 34 })],
                });
            },
        },
        teaser: {
            label: 'Coming soon teaser', hint: 'A dark photo, a big line and a date',
            make(W, H, s) {
                const g = geo(W, H);
                const words = [LABEL({ text: s.teaseLabel }), HEAD({ text: s.teaseHead, size: big(g), color: 'k.onDark', shadow: true }), SUB({ name: 'Date', role: 'details', text: s.teaseDate, size: 36, weight: 700, color: 'white@0.85', hl: '' })];
                column(words, g.M, g.CW, [0.25, 0.82], { g, center: true });
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Darken', x: 0, y: 0, w: 1, h: 1, fill: 'black@0.62' }),
                        ...words,
                        LOGOC(g, { y: g.tall ? 0.08 : 0.07, white: 'light' }),
                    ],
                };
            },
        },
        freebie: {
            label: 'Free download', hint: 'A guide cover, what is inside, a button',
            make(W, H, s) {
                const g = geo(W, H);
                const cw = g.land ? 0.27 : g.tall ? 0.46 : 0.34, ch = g.sq(cw) * 1.32;
                const cx = g.land ? 0.07 : g.tall ? (1 - cw) / 2 : g.M + 0.01, cy = g.land ? 0.5 - ch / 2 : g.tall ? 0.1 : 0.5 - ch / 2 + 0.02;
                const cover = PANEL({ name: 'Guide cover', tone: 'hl', x: cx, y: cy, w: cw, h: ch, rot: -5 });
                const title = T({ name: 'Cover title', text: s.freeTitle, x: cx + cw * 0.1, w: cw * 0.8, y: cy + ch * 0.16, size: g.land ? 40 : 48, weight: 900, color: 'k.panelInk', lh: 1.08, rot: -5 });
                const by = T({ name: 'Cover brand', text: '{brand}', x: cx + cw * 0.1, w: cw * 0.8, y: cy + ch * 0.82, size: 24, weight: 700, font: 'body', color: 'k.panelMuted', hl: '', rot: -5 });
                const words = [LABEL({ text: s.freeLabel }), HEAD({ text: s.freeHead, size: g.land ? 54 : g.tall ? 72 : 58 }), LIST({ items: s.freeItems, marker: 'check', size: g.land ? 29 : 35, gap: 16 }), BUTTON({ text: s.freeCta })];
                if (g.tall) column(words, g.M, g.CW, [cy + g.sq(cw) * 1.32 + 0.06, 0.9], { g });
                else column(words, cx + cw + 0.07, 1 - g.M - (cx + cw + 0.07), g.land ? [0.12, 0.88] : [0.1, 0.9], { g });
                return { bg: PAGE, layers: [DECO({ x: cx - 0.06, y: cy - 0.05, w: cw + 0.12, h: ch + 0.1 }), cover, title, by, ...words, LOGO(g.tall ? { x: g.M, y: 0.92, size: 40 } : { x: 1 - g.M - 0.3, y: 0.92, w: 0.3, size: 36, align: 'right' })] };
            },
        },
        service: {
            label: 'Service offer', hint: 'What you do, three wins, book now',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.servLabel }), HEAD({ text: s.servHead, size: mid(g) })],
                    body: [LIST({ items: s.servItems, marker: 'check', style: 'cards', size: g.land ? 28 : 34 })],
                    end: [BUTTON({ text: s.servCta })],
                }, { web: !g.land });
            },
        },
    });

    D.addTemplates('teach', {
        dodont: {
            label: "Do & don't", hint: 'Two lists, ticks and crosses',
            make(W, H, s) {
                return twoLists(W, H, s.ddLabel, s.ddHead, { title: s.doTitle || 'DO', items: s.dos, marker: 'check', role: 'points' }, { title: s.dontTitle || "DON'T", items: s.donts, marker: 'cross', role: 'points2' });
            },
        },
        proscons: {
            label: 'Pros & cons', hint: 'The good and the not-so-good',
            make(W, H, s) {
                return twoLists(W, H, s.pcLabel, s.pcHead, { title: 'PROS', items: s.pros, marker: 'check', role: 'points' }, { title: 'CONS', items: s.cons, marker: 'cross', role: 'points2' });
            },
        },
        mistakes: {
            label: 'Mistakes to avoid', hint: 'Three slip-ups, crossed out',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.mistLabel }), HEAD({ text: s.mistHead, size: mid(g) })],
                    body: [LIST({ items: s.mistakes, marker: 'cross', style: 'cards', size: g.land ? 28 : 34 })],
                });
            },
        },
        wordday: {
            label: 'Word of the day', hint: 'A word, how to say it, what it means',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.wordLabel }), T({ name: 'Word', role: 'headline', text: '*' + s.word + '*', size: g.land ? 104 : g.tall ? 150 : 132, weight: 900, lh: 1, gap: 26 }), T({ name: 'Say it', text: s.wordSay, size: 34, weight: 600, font: 'body', italic: true, color: 'k.muted', hl: '', gap: 16 })],
                    body: [LIST({ name: 'Meaning', role: 'body', items: [s.wordMeaning], marker: 'none', style: 'card', size: g.land ? 32 : 38 })],
                });
            },
        },
        glossary: {
            label: 'Terms to know', hint: 'Three words and what they mean',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.glossLabel }), HEAD({ text: s.glossHead, size: mid(g) })],
                    body: [LIST({ items: s.glossary, marker: 'none', style: 'cards', size: g.land ? 28 : 34 })],
                });
            },
        },
        howto: {
            label: 'How-to with photo', hint: 'A photo and numbered steps',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.howLabel }), head = HEAD({ text: s.howHead, size: g.land ? 54 : 66 });
                const list = LIST({ items: s.howSteps, marker: 'number', style: 'timeline', size: g.land ? 31 : 35, gap: 22 });
                if (g.land || g.tall) {
                    const photo = g.land ? P({ name: 'Photo', frame: 'kit', x: 0.05, y: 0.08, w: 0.4, h: 0.84 }) : P({ name: 'Photo', frame: 'kit', x: g.M, y: 0.06, w: g.CW, h: 0.32 });
                    column([label, head, list], g.land ? 0.5 : g.M, g.land ? 0.45 : g.CW, g.land ? [0.1, 0.9] : [0.42, 0.88], { g });
                    return { bg: PAGE, layers: [photo, label, head, list, LOGO(g.land ? { x: 0.5, y: 0.04, w: 0.3, size: 32 } : { x: g.M, y: 0.915, size: 42 })] };
                }
                column([label, head], g.M, g.CW, [0.08, 0.86], { g });
                const pw = 0.36;
                const photo = P({ name: 'Photo', frame: 'kit', x: g.M, w: pw, h: g.sq(pw) * 1.25, after: head.id, gap: 44 });
                Object.assign(list, { x: g.M + pw + 0.04, w: g.CW - pw - 0.04, after: head.id, gap: 50 });
                return { bg: PAGE, layers: [label, head, photo, list, LOGO({ x: g.M, y: 0.91, size: 42 })] };
            },
        },
        faq: {
            label: 'FAQ', hint: 'A question and its answer',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.faqLabel }), HEAD({ text: s.faqHead, size: mid(g) })],
                    body: [LIST({ name: 'Question and answer', role: 'qa', items: ['Q ' + s.faqQ, 'A ' + s.faqA], marker: 'emoji', style: 'cards', hiItem: 1, size: g.land ? 30 : 36 })],
                });
            },
        },
        explained: {
            label: 'Explained simply', hint: 'Three ideas with icons',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.explLabel }), HEAD({ text: s.explHead, size: mid(g) })],
                    body: [LIST({ items: s.expl, marker: 'emoji', style: 'cards', size: g.land ? 28 : 33 })],
                });
            },
        },
        cheatsheet: {
            label: 'Cheat sheet', hint: 'A small table to save',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.cheatLabel }), HEAD({ text: s.cheatHead, size: mid(g) })],
                    body: [TABLE({ rows: s.cheatRows, size: g.land ? 26 : 30 })],
                }, { web: !g.land });
            },
        },
        timeline: {
            label: 'Our story', hint: 'Years on a timeline',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.tlLabel }), HEAD({ text: s.tlHead, size: mid(g) })],
                    body: [LIST({ items: s.timeline, marker: 'dot', style: 'timeline', size: g.land ? 31 : 37, gap: g.land ? 18 : 26 })],
                });
            },
        },
        lesson: {
            label: 'Lesson / module', hint: 'A big number, the lesson, key points',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [T({ name: 'Lesson number', text: s.lessonNo, size: g.land ? 110 : 150, weight: 900, color: 'k.hl', hl: '', lh: 0.95 }), LABEL({ text: s.lessonLabel, gap: 26 }), HEAD({ text: s.lessonTitle, size: mid(g) })],
                    body: [LIST({ items: s.lessonPoints, marker: 'bullet', size: g.land ? 31 : 37, gap: 14 })],
                    end: [BUTTON({ text: s.lessonCta })],
                });
            },
        },
        quickfacts: {
            label: '5 quick facts', hint: 'A numbered list of five',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.factsLabel }), HEAD({ text: s.factsHead, size: mid(g) })],
                    body: [LIST({ items: s.facts, marker: 'number', size: g.land ? 29 : g.tall ? 40 : 34, gap: g.land ? 12 : 20, markerScale: 0.66 })],
                });
            },
        },
        rule: {
            label: 'Golden rule', hint: 'One rule, big, in the middle',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [BADGE({ name: 'Icon', text: s.ruleEmoji, size: 44 }), LABEL({ text: s.ruleLabel, gap: 30 }), HEAD({ role: 'headline', text: s.rule, size: big(g) })],
                }, { align: 'center', deco: 'none', web: true });
                out.layers.unshift(DECO({ x: 0.02, y: 0.02, w: 0.3, h: g.sq(0.3) * 0.8 }), DECO({ x: 0.68, y: g.land ? 0.62 : 0.66, w: 0.3, h: g.sq(0.3) * 0.8 }));
                return out;
            },
        },
        toolkit: {
            label: 'Our toolkit', hint: 'Four tools or resources, in cards',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.toolLabel }), HEAD({ text: s.toolHead, size: mid(g) })],
                    body: [LIST({ items: s.tools, marker: 'emoji', style: 'cards', cols: g.tall ? 1 : 2, size: g.land ? 24 : g.tall ? 34 : 28 })],
                });
            },
        },
        slide: {
            label: 'Carousel slide', hint: 'A middle slide: a point and some words',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ name: 'Slide number', text: s.slideNo }), HEAD({ text: s.slideHead, size: big(g) }), T({ name: 'Body', role: 'body', text: s.slideBody, size: g.land ? 34 : 40, weight: 500, font: 'body', color: 'k.muted', lh: 1.4, hl: 'k.hl' })],
                    end: [BUTTON({ name: 'Swipe', text: s.swipe })],
                });
            },
        },
        endslide: {
            label: 'Last slide: follow', hint: 'Follow, save and share',
            make(W, H, s) {
                const g = geo(W, H);
                const logo = LOGO({ size: g.land ? 56 : 70, align: 'center' });
                const out = stack(W, H, {
                    top: [logo, HEAD({ text: s.endHead, size: mid(g), gap: 50 }), LIST({ name: 'Ways to help', items: s.endChips, style: 'chips', size: 33, gap: 0 })],
                    end: [BUTTON({ text: s.endCta })],
                }, { align: 'center', logo: 'none', deco: 'none', web: true, vc: [0.1, 0.86] });
                logo.align = 'center';
                out.layers.unshift(DECO({ x: 0, y: 0, w: 1, h: g.sq(1) * 0.5 }));
                return out;
            },
        },
    });

    // ------------------------------------------------------------------
    // Sample words
    // ------------------------------------------------------------------

    D.addSamples({
        generic: {
            launchLabel: 'NOW AVAILABLE', launchHead: 'Our *new app* is here', launchSub: 'Everything you need, right on your phone.', launchCta: 'Download free',
            featLabel: 'NEW FEATURE', featHead: 'Now you can do *more* in less time', featSub: 'A short line about what changed and why it helps.',
            saleLabel: 'THIS WEEK ONLY', saleBig: '50% OFF', saleHead: 'Our *biggest* sale of the year', saleSub: 'On everything, while stocks last.', saleCta: 'Shop now',
            vLabel: 'A GIFT FOR YOU', vHead: 'Save on your *next* order', vAmount: '₱100 OFF', vCode: 'CODE: THANKYOU', vTerms: 'Valid until Dec 31. One use per customer.',
            prodLabel: 'NEW', prodName: 'Your *product* name', prodPrice: '₱499', prodSub: 'One line on why people love it.', prodCta: 'Order now',
            bundleLabel: 'WHAT YOU GET', bundleHead: 'Everything in *one* package', bundleItems: ['The main thing people buy', 'A helpful extra', 'Free support', 'Free delivery'], bundleCta: 'Get it now',
            preLabel: 'PRE-REGISTER', preHead: 'Sign up early, get *rewards*', preItems: ['🎁 A welcome gift', '⭐ Early access', '🏷️ A launch discount'], preCta: 'Pre-register now',
            hireLabel: "WE'RE HIRING", hireRole: 'Join us as our next *team member*', hireSub: 'Full time · Remote or on site', hireItems: ['A kind, hard-working team', 'Room to learn and grow', 'Fair pay and benefits'], hireCta: 'Apply now',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win a *special* prize!', gaSteps: ['Follow our page', 'Like and share this post', 'Tag 2 friends in the comments'], gaEnds: 'Winner announced Friday, 8 PM.',
            winLabel: 'CONGRATULATIONS', winName: 'Our *winner*!', winSub: 'Thank you to everyone who joined.',
            liveTitle: 'Join us *live* tonight', liveWhen: 'Tonight · 8:00 PM', liveCta: 'Watch live',
            webLabel: 'FREE WEBINAR', webTitle: 'A talk worth your *time*', webSpeaker: 'Speaker name', webChips: ['📅 Dec 12', '🕖 7:00 PM', '💻 Online'], webCta: 'Save my seat',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Co.', partSub: 'Together, we can do more for you.',
            featInLabel: 'AS FEATURED IN', featInHead: 'People are *talking* about us', featIn: ['Local News', 'Business Daily', 'Tech Weekly', 'City Radio'],
            updLabel: 'UPDATE 2.0', updHead: "What's *new* this month", updItems: ['⚡ Faster than before', '🎨 A fresh new look', '🛠️ Fixes you asked for'],
            teaseLabel: 'COMING SOON', teaseHead: 'Something *big* is coming', teaseDate: 'December 12',
            freeLabel: 'FREE DOWNLOAD', freeTitle: 'The starter guide', freeHead: 'Get our *free* guide', freeItems: ['Simple steps to start', 'Mistakes to avoid', 'A checklist to keep'], freeCta: 'Download free',
            servLabel: 'OUR SERVICE', servHead: 'We do the *hard part* for you', servItems: ['Done right the first time', 'Clear prices, no surprises', 'Help when you need it'], servCta: 'Book a call',
            ddLabel: 'QUICK GUIDE', ddHead: "Do this, *not* that", dos: ['Plan before you start', 'Ask when unsure'], donts: ['Rush the basics', 'Skip the checklist'],
            pcLabel: 'WEIGH IT UP', pcHead: 'Is it *right* for you?', pros: ['Saves time', 'Easy to start', 'Low cost'], cons: ['Takes practice', 'Needs a plan', 'Not for everyone'],
            mistLabel: 'AVOID THESE', mistHead: '3 *mistakes* beginners make', mistakes: ['Starting without a plan', 'Doing everything at once', 'Giving up too early'],
            wordLabel: 'WORD OF THE DAY', word: 'Bayanihan', wordSay: 'ba·ya·NEE·han · noun', wordMeaning: 'A community coming together to help one of its own.',
            glossLabel: 'TERMS TO KNOW', glossHead: '3 words you will *hear* a lot', glossary: ['Term one — what it means, in one line', 'Term two — what it means, in one line', 'Term three — what it means, in one line'],
            howLabel: 'HOW TO', howHead: 'How to *get started*', howSteps: ['Do the first thing', 'Then the second thing', 'Finish with the third'],
            faqLabel: 'FAQ', faqHead: 'You *asked*, we answer', faqQ: 'How long does it take?', faqA: 'Most people see results in their first week.',
            explLabel: 'EXPLAINED', explHead: 'How it *works*, simply', expl: ['1️⃣ You tell us — what you need', '2️⃣ We do the work — fast and right', '3️⃣ You enjoy — the results'],
            cheatLabel: 'CHEAT SHEET', cheatHead: 'Save this *cheat sheet*', cheatRows: [['If you want...', 'Do this'], ['Speed', 'Start small'], ['Savings', 'Plan ahead'], ['Quality', 'Check twice']],
            tlLabel: 'OUR STORY', tlHead: 'How we *got here*', timeline: ['2019 — The idea', '2021 — Our first customers', '2023 — A bigger team', '2025 — Still growing'],
            lessonNo: '01', lessonLabel: 'LESSON 1', lessonTitle: 'The *basics*, made simple', lessonPoints: ['What it is and why it matters', 'The one thing to get right', 'A quick exercise'], lessonCta: 'Start the lesson',
            factsLabel: 'QUICK FACTS', factsHead: '5 things you may *not* know', facts: ['The first fact, short and clear', 'The second fact', 'The third fact', 'The fourth fact', 'The fifth fact'],
            ruleEmoji: '💡', ruleLabel: 'GOLDEN RULE', rule: 'Done is *better* than perfect.',
            toolLabel: 'OUR TOOLKIT', toolHead: 'The tools we *use* every day', tools: ['📒 Notebook — for ideas', '📅 Calendar — for planning', '💬 Chat — for quick help', '📊 Sheets — for numbers'],
            slideNo: '2 / 5', slideHead: 'Start with *why*', slideBody: 'One or two short sentences that explain this point. Keep it easy to read on a phone.',
            endHead: 'Found this *useful*?', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Follow for more',
        },
        anee: {
            launchLabel: 'NOW ON ANDROID', launchHead: 'Your farm plan, in your *pocket*', launchSub: 'Plan, track and ask Anee, even offline in the field.', launchCta: 'Download free',
            featLabel: 'NEW IN ANEE', featHead: 'Snap a leaf, get a *diagnosis*', featSub: 'Take a photo of a sick plant and Anee tells you what to do.',
            saleLabel: 'NO CATCH', saleBig: '100% FREE', saleHead: 'Every farm tool, *free* for every farmer', saleSub: 'Plan, track and ask Anee at no cost.', saleCta: 'Get started →',
            vLabel: 'FOR ANEE FARMERS', vHead: 'Save on your *next* fertilizer', vAmount: '₱200 OFF', vCode: 'CODE: ANEE200', vTerms: 'At partner agri stores until Dec 31.',
            prodLabel: 'FARM TOOL', prodName: 'Soil test *kit*', prodPrice: '₱350', prodSub: 'Know what your soil needs before you plant.', prodCta: 'Order now',
            bundleLabel: 'WHAT YOU GET', bundleHead: 'Everything your farm needs, in *one* app', bundleItems: ['A day-by-day crop plan', 'Pest and disease alerts', 'Weather for your lot', 'Ask Anee, any time'], bundleCta: 'Get started →',
            preLabel: 'PRE-REGISTER', preHead: 'Be first to try the *season planner*', preItems: ['🌱 Early access before launch', '📘 A free planting guide', '🏅 A founding farmer badge'], preCta: 'Pre-register free',
            hireLabel: "WE'RE HIRING", hireRole: 'Farm *field agent*, Nueva Ecija', hireSub: 'Full time · In the field', hireItems: ['Help farmers use Anee', 'Training and a motorbike allowance', 'Grow with a farm-tech team'], hireCta: 'Apply now',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win a *soil test kit* for your farm!', gaSteps: ['Follow anee.io', 'Share this post', 'Tag 2 farmer friends'], gaEnds: 'Winners drawn Friday, 6 PM.',
            winLabel: 'CONGRATULATIONS', winName: 'Mang *Ramon*!', winSub: 'Winner of our soil test kit giveaway.',
            liveTitle: 'Ask Anee *live*: pests this season', liveWhen: 'Tonight · 7:00 PM · Facebook', liveCta: 'Join the live',
            webLabel: 'FREE FARM CLASS', webTitle: 'Plan a *bigger harvest* this season', webSpeaker: 'Agri. Ana Cruz', webChips: ['📅 Dec 12', '🕖 6:00 PM', '💻 Online'], webCta: 'Save my seat',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Co-op', partSub: 'Together, better plans and fair prices for farmers.',
            featInLabel: 'AS FEATURED IN', featInHead: 'Farmers are *talking* about Anee', featIn: ['Agri News', 'Farm Radio', 'Tech Weekly', 'Local TV'],
            updLabel: 'ANEE UPDATE', updHead: "What's *new* in Anee", updItems: ['🌦️ Weather for your lot', '🐛 Faster pest alerts', '📴 Works offline in the field'],
            teaseLabel: 'COMING SOON', teaseHead: 'The *season planner* is almost here', teaseDate: 'December 12',
            freeLabel: 'FREE DOWNLOAD', freeTitle: 'The palay planting guide', freeHead: 'Get our *free* planting guide', freeItems: ['When to plant in your area', 'The right fertilizer, at the right stage', 'A checklist for harvest'], freeCta: 'Download free',
            servLabel: 'ANEE FOR CO-OPS', servHead: 'Plan every member\'s farm in *one place*', servItems: ['A plan for every lot', 'Alerts before pests spread', 'Reports for the whole co-op'], servCta: 'Talk to us',
            ddLabel: 'FARM GUIDE', ddHead: 'Fertilizer: *do* and don\'t', dos: ['Test your soil first', 'Split it by crop stage'], donts: ['Apply it all at once', 'Guess the amount'],
            pcLabel: 'WEIGH IT UP', pcHead: 'Direct seeding: *worth* it?', pros: ['Less labour', 'Earlier harvest', 'Lower cost'], cons: ['More weeds early', 'Needs level fields', 'Birds and snails'],
            mistLabel: 'AVOID THESE', mistHead: '3 *mistakes* that cost a harvest', mistakes: ['Planting late for the season', 'Too much fertilizer too early', 'Spotting pests too late'],
            wordLabel: 'SALITA NG ARAW', word: 'Palay', wordSay: 'PA·lay · noun', wordMeaning: 'Rice still in its husk, fresh from the field, before milling.',
            glossLabel: 'FARM TERMS', glossHead: '3 words every *farmer* hears', glossary: ['Tillering — when rice grows new shoots', 'Panicle — the rice head that holds the grains', 'Basal — fertilizer given at planting'],
            howLabel: 'HOW TO', howHead: 'How to *soak* seeds right', howSteps: ['Soak the seeds for 24 hours', 'Drain, then keep them covered', 'Sow when tiny roots show'],
            faqLabel: 'ASK ANEE', faqHead: 'Farmers *asked*, Anee answers', faqQ: 'When should I add urea to my palay?', faqA: 'In two splits: at tillering and before the panicle forms.',
            explLabel: 'EXPLAINED', explHead: 'How Anee *plans* your season', expl: ['📍 Your lot — crop, size and planting date', '📋 Your plan — every task, day by day', '📸 Your questions — snap a photo, ask Anee'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Palay fertilizer *cheat sheet*', cheatRows: [['Stage', 'When', 'What'], ['Planting', 'Day 0', 'Basal'], ['Tillering', 'Day 20', 'Urea'], ['Panicle', 'Day 45', 'Urea + potash']],
            tlLabel: 'OUR STORY', tlHead: 'From one farm to *thousands*', timeline: ['2023 — Built with farmers in Nueva Ecija', '2024 — Our first 1,000 farmers', '2025 — Pest alerts and photos', '2026 — The season planner'],
            lessonNo: '01', lessonLabel: 'FARM CLASS 1', lessonTitle: 'Know your *soil*', lessonPoints: ['Why soil testing pays', 'Reading pH and nutrients', 'What to do with the results'], lessonCta: 'Start the lesson',
            factsLabel: 'DID YOU KNOW?', factsHead: '5 facts about *palay*', facts: ['Rice is a type of grass', 'One plant can grow 30 tillers', 'It needs most water at flowering', 'Most rice is planted by hand here', 'Rice feeds half the world'],
            ruleEmoji: '🌾', ruleLabel: 'FARM RULE', rule: 'Test your soil *before* you spend on fertilizer.',
            toolLabel: 'FARM TOOLKIT', toolHead: 'Tools every *farmer* should have', tools: ['🧪 Soil test kit — know your soil', '📒 Farm log — track every task', '🌦️ Weather app — plan your days', '📱 Anee — ask any time'],
            slideNo: '2 / 5', slideHead: 'Check your *seeds*', slideBody: 'Good seeds give a strong start. Soak a handful: the ones that float are empty, so set them aside.',
            endHead: 'Helpful for your *farm*?', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Follow anee.io',
        },
        dragonscale: {
            launchLabel: 'OUT NOW', launchHead: 'Salpakan Tactics! is *out now*', launchSub: 'The Filipino battlefield classic, free in your browser.', launchCta: 'Play free',
            featLabel: 'NEW FEATURE', featHead: 'Play your friends with a *room code*', featSub: 'Make a room, share the code, battle in seconds.',
            saleLabel: 'HOLIDAY SALE', saleBig: '50% OFF', saleHead: 'Every board and *power-up* pack', saleSub: 'This week only, in the game store.', saleCta: 'Shop now',
            vLabel: 'A GIFT FOR YOU', vHead: 'Free gems for *new* players', vAmount: '500 GEMS', vCode: 'CODE: DRAGON500', vTerms: 'Redeem in the game store until Dec 31.',
            prodLabel: 'NEW BOARD', prodName: 'The *Volcano* board', prodPrice: '₱99', prodSub: 'Lava, smoke and a brand-new battlefield.', prodCta: 'Get it now',
            bundleLabel: 'STARTER PACK', bundleHead: 'Everything to *rule* the board', bundleItems: ['3 exclusive boards', '50 power-up cards', 'A gold General skin', '500 bonus gems'], bundleCta: 'Get the pack',
            preLabel: 'PRE-REGISTER', preHead: 'Salpakan on *Android*', preItems: ['🎁 An exclusive board', '💎 300 free gems', '🏅 A founder badge'], preCta: 'Pre-register now',
            hireLabel: "WE'RE HIRING", hireRole: '3D game *artist*', hireSub: 'Full time · Remote', hireItems: ['Make boards and pieces people love', 'A small, playful team', 'Ship games played every day'], hireCta: 'Apply now',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win the *gold General* skin!', gaSteps: ['Follow Dragon Scale Games', 'Share this post', 'Tag your game night crew'], gaEnds: 'Winners drawn Saturday, 8 PM.',
            winLabel: 'GG, WINNER!', winName: '*Bea S.* takes it!', winSub: 'Winner of our tournament night.',
            liveTitle: 'Dev stream: building a *new board*', liveWhen: 'Tonight · 8:00 PM · Facebook', liveCta: 'Watch live',
            webLabel: 'DEV TALK', webTitle: 'How we turned a classic into *3D*', webSpeaker: 'The Dragon Scale team', webChips: ['📅 Dec 12', '🕗 8:00 PM', '💻 Online'], webCta: 'Join free',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Esports', partSub: 'Bringing Salpakan to tournaments near you.',
            featInLabel: 'AS FEATURED IN', featInHead: 'Players are *talking* about us', featIn: ['Game News PH', 'Indie Weekly', 'Pinoy Gamers', 'Tech Radio'],
            updLabel: 'PATCH 1.4', updHead: "What's *new* this patch", updItems: ['🗺️ A new Volcano board', '⚡ Faster matchmaking', '🛠️ Fixes you asked for'],
            teaseLabel: 'COMING SOON', teaseHead: 'A new game is *coming*', teaseDate: 'Early 2027',
            freeLabel: 'FREE GUIDE', freeTitle: 'The Salpakan playbook', freeHead: 'Win more with our *free* playbook', freeItems: ['Every rank, explained', 'Openings that work', 'How to spot the Spy'], freeCta: 'Download free',
            servLabel: 'GAME NIGHTS', servHead: 'Host a *Salpakan* night', servItems: ['Private rooms for your group', 'Tournament brackets', 'Prizes for the champs'], servCta: 'Book a night',
            ddLabel: 'PRO GUIDE', ddHead: 'Your opening: *do* and don\'t', dos: ['Hide your Flag in the back', 'Put Privates up front'], donts: ['Show your General early', 'Leave the Flag alone'],
            pcLabel: 'POWER-UPS', pcHead: 'Power-ups or *classic*?', pros: ['Wild comebacks', 'New tricks every game', 'Fun for new players'], cons: ['Less pure strategy', 'More luck', 'Purists prefer classic'],
            mistLabel: 'AVOID THESE', mistHead: '3 *mistakes* new players make', mistakes: ['Attacking with the General first', 'Leaving the Flag unguarded', 'Forgetting where the Spy went'],
            wordLabel: 'GAME WORD', word: 'Salpakan', wordSay: 'sal·PA·kan · noun', wordMeaning: 'A clash: two hidden pieces meet and the higher rank wins.',
            glossLabel: 'GAME TERMS', glossHead: '3 words every *player* knows', glossary: ['Clash — two pieces meet, higher rank wins', 'Spy — beats every rank above Private', 'Flag — capture it and you win'],
            howLabel: 'HOW TO PLAY', howHead: 'Your *first* match', howSteps: ['Hide your ranks on your side', 'Move one piece a turn', 'Capture the enemy Flag'],
            faqLabel: 'FAQ', faqHead: 'Players *asked*, we answer', faqQ: 'Can I play with friends far away?', faqA: 'Yes! Make a room and send the code: play from anywhere.',
            explLabel: 'EXPLAINED', explHead: 'How a *clash* works', expl: ['👀 Hidden — nobody sees your ranks', '⚔️ Clash — two pieces meet', '🏆 Win — the higher rank stays'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Who *beats* who', cheatRows: [['Piece', 'Beats', 'Loses to'], ['General', 'All ranks', 'Spy'], ['Spy', 'All officers', 'Private'], ['Private', 'Spy', 'All officers']],
            tlLabel: 'OUR STORY', tlHead: 'From a classic to *3D*', timeline: ['2024 — The first sketch', '2025 — The first playable board', '2026 — Salpakan Tactics! launches', '2027 — Android and more'],
            lessonNo: '01', lessonLabel: 'ACADEMY 1', lessonTitle: 'The *ranks*, made simple', lessonPoints: ['Who beats who', 'Why the Spy matters', 'Where to hide the Flag'], lessonCta: 'Start the lesson',
            factsLabel: 'GAME FACTS', factsHead: '5 facts about *Salpakan*', facts: ['Each side has 21 pieces', 'The Spy can take the General', 'Privates can take the Spy', 'The Flag can capture a Flag', 'A match takes 10 minutes'],
            ruleEmoji: '🎖️', ruleLabel: 'GOLDEN RULE', rule: 'Never show your *General* first.',
            toolLabel: 'GAME NIGHT KIT', toolHead: 'Your *game night* toolkit', tools: ['🎮 Salpakan — free in the browser', '🍿 Snacks — the more the better', '🏆 A trophy — for the champ', '📣 A group chat — for trash talk'],
            slideNo: '2 / 5', slideHead: 'Guard your *Flag*', slideBody: 'Put it in the back row with strong pieces close by. A lonely Flag is an easy win for them.',
            endHead: 'Ready to *play*?', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Play free',
        },
        johntugare: {
            launchLabel: 'NOW LIVE', launchHead: 'Your *AI assistant*, on every phone', launchSub: 'Answers customers and books calls, day and night.', launchCta: "Let's talk →",
            featLabel: 'NEW SERVICE', featHead: 'AI that answers your *website* chats', featSub: 'Trained on your own business, with a person checking it.',
            saleLabel: 'THIS MONTH', saleBig: 'FREE', saleHead: '*GEO check* for small businesses', saleSub: 'See what AI answers say about you.', saleCta: 'Book a call',
            vLabel: 'FOR NEW CLIENTS', vHead: 'Your first *AI build*, for less', vAmount: '20% OFF', vCode: 'CODE: AIREADY', vTerms: 'For new projects booked before Dec 31.',
            prodLabel: 'PACKAGE', prodName: 'The *SEO + GEO* starter', prodPrice: '$999', prodSub: 'Your pages ready for Google and for AI answers.', prodCta: "Let's talk →",
            bundleLabel: 'WHAT YOU GET', bundleHead: 'Your *AI agent*, done for you', bundleItems: ['Trained on your own data', 'Connected to your website', 'Your team trained to use it', 'A person checks what matters'], bundleCta: 'Book a call',
            preLabel: 'WAITLIST', preHead: 'The *GEO playbook* for PH businesses', preItems: ['📘 Free when it launches', '🎟️ A live Q&A seat', '💡 Bonus prompt templates'], preCta: 'Join the waitlist',
            hireLabel: "I'M HIRING", hireRole: 'AI *automation* developer', hireSub: 'Contract · Remote', hireItems: ['Build AI agents for real clients', 'Python, APIs and good taste', 'Work that ships every week'], hireCta: 'Apply now',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win a *free AI build* for your business', gaSteps: ['Follow John Tugare', 'Comment the task you hate most', 'Tag a business owner'], gaEnds: 'Winner picked Dec 15.',
            winLabel: 'CONGRATULATIONS', winName: 'Congrats to *our winner*!', winSub: 'Your free AI build starts next week.',
            liveTitle: 'Live: build an *AI agent* with me', liveWhen: 'Tonight · 8:00 PM · LinkedIn', liveCta: 'Watch live',
            webLabel: 'FREE WORKSHOP', webTitle: 'SEO and *GEO*, step by step', webSpeaker: 'John Tugare', webChips: ['📅 Dec 12', '🕑 2:00 PM', '💻 Online'], webCta: 'Save my seat',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Name', partSub: 'Custom AI for more businesses across the Philippines.',
            featInLabel: 'WHAT I BUILD', featInHead: 'Things I *build* and run', featIn: ['anee.io', 'Dragon Scale Games', 'johntugare.com', 'HackTheNorth.PH talk'],
            updLabel: 'WHAT CHANGED', updHead: "What's *new* in search", updItems: ['🧠 AI answers sit above the links', '🔗 They cite the pages they read', '📊 Track mentions, not just ranks'],
            teaseLabel: 'COMING SOON', teaseHead: 'The *GEO playbook* is almost here', teaseDate: 'December 12',
            freeLabel: 'FREE DOWNLOAD', freeTitle: 'The GEO checklist', freeHead: 'Get the *free* GEO checklist', freeItems: ['Pages AI answers can quote', 'Facts with clear sources', 'Schema that names your business'], freeCta: 'Download free',
            servLabel: 'CUSTOM AI', servHead: 'AI built for *your* business', servItems: ['Answers leads in seconds', 'Grounded in your own data', 'A person checks what matters'], servCta: "Let's talk →",
            ddLabel: 'AI GUIDE', ddHead: 'Using AI at work: *do* and don\'t', dos: ['Start with one boring task', 'Check its answers at first'], donts: ['Automate everything at once', 'Paste in private data blindly'],
            pcLabel: 'WEIGH IT UP', pcHead: 'Custom AI or *off the shelf*?', pros: ['Knows your business', 'Fits your tools', 'Yours to keep'], cons: ['Takes a few weeks', 'Costs more up front', 'Needs your data'],
            mistLabel: 'AVOID THESE', mistHead: '3 *SEO mistakes* in the AI era', mistakes: ['Writing for bots, not people', 'No author or sources on pages', 'Never asking AI about yourself'],
            wordLabel: 'SEARCH WORD', word: 'GEO', wordSay: 'jee·ee·oh · noun', wordMeaning: 'Generative engine optimization: making your pages easy for AI answers to find, trust and cite.',
            glossLabel: 'SEARCH TERMS', glossHead: '3 search words, *in plain English*', glossary: ['SEO — ranking in search results', 'GEO — being cited in AI answers', 'Schema — labels that explain your page'],
            howLabel: 'HOW TO', howHead: 'How to *start* with AI', howSteps: ['List the tasks you repeat', 'Pick the one that eats most time', 'Test an AI on it for a week'],
            faqLabel: 'FAQ', faqHead: 'Clients *ask*, I answer', faqQ: 'Will AI replace my team?', faqA: 'No. It takes the repeat work so your team can do the human part.',
            explLabel: 'EXPLAINED', explHead: 'How an AI *agent* works', expl: ['📥 It reads — your messages and docs', '🧠 It decides — the best next step', '⚡ It acts — replies, books, updates'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Which AI for *which job*?', cheatRows: [['Job', 'Use'], ['Customer chats', 'An AI agent'], ['Long documents', 'AI summaries'], ['Data entry', 'Automation']],
            tlLabel: 'MY STORY', tlHead: '13 years building for the *web*', timeline: ['2013 — I start building for the web', '2018 — A talk at HackTheNorth.PH', 'Today — Custom AI, SEO and GEO', 'Next — AI that works in the field'],
            lessonNo: '01', lessonLabel: 'AI 101 · PART 1', lessonTitle: 'What AI *can* do for you', lessonPoints: ['The tasks it does well', 'The tasks to keep human', 'Your first AI win'], lessonCta: 'Start the lesson',
            factsLabel: 'QUICK FACTS', factsHead: '5 facts about *AI search*', facts: ['AI answers link to the pages they read', 'Clear, direct answers are easier to quote', 'Schema helps machines read your page', 'Reviews and mentions build trust', 'Good SEO still feeds AI answers'],
            ruleEmoji: '💡', ruleLabel: 'MY RULE', rule: "No AI for AI's *sake*.",
            toolLabel: 'MY STACK', toolHead: 'Tools I *build* with', tools: ['🧠 Claude — reasoning and writing', '🔗 APIs — connect your tools', '🐍 Python — the glue', '📊 Dashboards — track the results'],
            slideNo: '2 / 5', slideHead: 'Start with the *boring* task', slideBody: 'The task your team hates is usually the one AI does best. Start there and measure the hours saved.',
            endHead: 'Want this for your *business*?', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: "Let's talk →",
        },
        fridaytech: {
            launchLabel: 'NEW EPISODE', launchHead: 'The *AI tools* episode is out', launchSub: 'Tools you can actually use, explained over kape.', launchCta: 'Watch now →',
            featLabel: 'NEW SEGMENT', featHead: '*Ask the Tambayan*, every Friday', featSub: 'Send your tech questions. We answer them live.',
            saleLabel: 'THIS FRIDAY', saleBig: 'FREE', saleHead: '*Live Q&A* on AI tools', saleSub: 'Bring your questions and your kape.', saleCta: 'Join live',
            vLabel: 'LISTENER PERK', vHead: 'A *free* guide for the tambayan', vAmount: 'FREE', vCode: 'CODE: KAPE', vTerms: 'Claim it live this Friday.',
            prodLabel: 'MERCH', prodName: 'The *tambayan* mug', prodPrice: '₱349', prodSub: 'For your Friday kape.', prodCta: 'Order now',
            bundleLabel: 'WHAT YOU GET', bundleHead: 'Every Friday at the *tambayan*', bundleItems: ['Tech news in plain words', 'One useful app or tool', 'Your questions, answered', 'Good kape, good company'], bundleCta: 'Follow the page',
            preLabel: 'COMING SOON', preHead: 'Our *AI starter* guide', preItems: ['📘 Free for listeners', '🎟️ A seat at the live Q&A', '💡 Prompts you can copy'], preCta: 'Join the waitlist',
            hireLabel: 'BE OUR GUEST', hireRole: 'Talk tech with us on *Friday*', hireSub: 'Online · Every Friday', hireItems: ['You build or love tech', 'You explain it simply', 'You like kape'], hireCta: 'Message us',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win a *tambayan* mug!', gaSteps: ['Follow Friday Tech Tambayan', 'Comment your favourite app', 'Tag a techie friend'], gaEnds: 'Winner picked live on Friday.',
            winLabel: 'CONGRATULATIONS', winName: '*Migs T.* wins!', winSub: 'Enjoy your kape in the new mug ☕',
            liveTitle: 'Live: the *Friday* tech tambayan', liveWhen: 'Friday · 8:00 PM · Facebook', liveCta: 'Watch live',
            webLabel: 'LIVE THIS FRIDAY', webTitle: 'AI for *beginners*, step by step', webSpeaker: 'John Tugare', webChips: ['📅 Friday', '🕗 8:00 PM', '💻 Online'], webCta: 'Remind me',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Tech PH', partSub: 'More tech talk for more Filipinos.',
            featInLabel: 'WATCH US ON', featInHead: 'Find the tambayan *everywhere*', featIn: ['Facebook', 'YouTube', 'TikTok', 'Instagram'],
            updLabel: 'THIS WEEK', updHead: "What's *new* in tech this week", updItems: ['🧠 An AI feature to try', '📱 An app update worth it', '🔐 One safety tip'],
            teaseLabel: 'COMING SOON', teaseHead: 'A *special* episode is coming', teaseDate: 'This Friday',
            freeLabel: 'FREE DOWNLOAD', freeTitle: 'The AI starter guide', freeHead: 'Get the *free* AI starter guide', freeItems: ['10 prompts to try today', 'What AI gets wrong', 'Free tools to start with'], freeCta: 'Download free',
            servLabel: 'EVERY FRIDAY', servHead: 'What we *talk* about', servItems: ['AI and apps that help', 'Gadgets, honestly', 'Building things online'], servCta: 'Join the tambayan →',
            ddLabel: 'AI GUIDE', ddHead: 'Using AI: *do* and don\'t', dos: ['Check what it says', 'Give it clear context'], donts: ['Paste in passwords or IDs', 'Trust every number it gives'],
            pcLabel: 'WEIGH IT UP', pcHead: 'Buying a *second-hand* phone?', pros: ['Much cheaper', 'Less e-waste', 'Old flagships still fly'], cons: ['The battery may be worn', 'Fewer updates left', 'Check it is not locked'],
            mistLabel: 'AVOID THESE', mistHead: '3 *password* mistakes', mistakes: ['One password everywhere', 'Your birthday as your PIN', 'Sharing your OTP'],
            wordLabel: 'TECH WORD', word: 'Prompt', wordSay: 'PROMPT · noun', wordMeaning: 'What you type to tell an AI what you want.',
            glossLabel: 'TECH TERMS', glossHead: '3 tech words, *in plain English*', glossary: ['Cloud — computers online that keep your files', 'OTP — a one-time code: never share it', 'Browser — the app you open websites in'],
            howLabel: 'HOW TO', howHead: 'How to *back up* your phone', howSteps: ['Turn on cloud backup', 'Include your photos', 'Check it once a month'],
            faqLabel: 'FAQ', faqHead: 'You *ask*, we answer', faqQ: 'Is free Wi-Fi safe?', faqA: 'For browsing, mostly. For banking, use your mobile data instead.',
            explLabel: 'EXPLAINED', explHead: 'How a *chatbot* answers you', expl: ['📥 It reads — your question', '🧠 It predicts — the likely next words', '💬 It writes — one piece at a time'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Which app for *which job*?', cheatRows: [['Job', 'Use'], ['Notes', 'A notes app'], ['Passwords', 'A password manager'], ['Photos', 'Cloud backup']],
            tlLabel: 'TECH HISTORY', tlHead: 'From *texting* to AI', timeline: ['1994 — The Philippines goes online', '2000s — The texting years', '2010s — A smartphone for everyone', '2020s — AI in every app'],
            lessonNo: '01', lessonLabel: 'AI 101 · PART 1', lessonTitle: 'What a *chatbot* really is', lessonPoints: ['How it learns from text', 'Why it can be wrong', 'How to ask it better'], lessonCta: 'Watch the episode',
            factsLabel: 'TECH FACTS', factsHead: '5 facts about *your phone*', facts: ['It out-computes the Apollo 11 computer', 'Heat ages its battery the most', 'Its GPS listens to satellites', 'Its screen feels your skin\'s charge', 'A restart clears its short-term memory'],
            ruleEmoji: '☕', ruleLabel: 'TAMBAYAN RULE', rule: 'No *tanong* is too basic here.',
            toolLabel: 'OUR SETUP', toolHead: 'What we *record* with', tools: ['🎙️ A USB mic — for a clear voice', '🎧 Headphones — no echo', '💻 A laptop — that\'s it', '☕ Kape — always'],
            slideNo: '2 / 5', slideHead: 'Turn on *two-factor* login', slideBody: 'Even if someone gets your password, they still need the code on your phone. Start with your email.',
            endHead: 'See you this *Friday*!', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Join the tambayan →',
        },
        touristguide: {
            launchLabel: 'NEW GUIDE', launchHead: 'Our *Palawan* guide is out', launchSub: 'El Nido, Coron and Puerto Princesa, explained for first-timers.', launchCta: 'Read the guide →',
            featLabel: 'NEW SECTION', featHead: '*Festival guides*, month by month', featSub: 'When each fiesta happens, and how visitors can join in.',
            saleLabel: 'TRY IT', saleBig: 'FREE', saleHead: 'Plan your days with the *trip builder*', saleSub: 'Pick the places you like and build your days.', saleCta: 'Build my trip',
            vLabel: 'TRAVELLER PERK', vHead: 'A *free* packing list for your trip', vAmount: 'FREE', vCode: 'CODE: MABUHAY', vTerms: 'Claim it on our page this week.',
            prodLabel: 'PASALUBONG PICK', prodName: 'Dried *mangoes* from Cebu', prodPrice: '₱250', prodSub: 'Pasalubong: a gift you bring home from a trip.', prodCta: 'See the shop',
            bundleLabel: 'WHAT YOU GET', bundleHead: 'Inside every *island guide*', bundleItems: ['How to get there and around', 'Where to stay and eat', 'What to see, season by season', 'Local words worth knowing'], bundleCta: 'Read a guide',
            preLabel: 'COMING SOON', preHead: 'Our *first-timer* guide to the Philippines', preItems: ['📘 Free to download', '🗺️ Routes for 7 to 14 days', '💬 Local phrases to use'], preCta: 'Join the waitlist',
            hireLabel: 'WRITE WITH US', hireRole: 'Share your *home island* with travellers', hireSub: 'Online · Writers and photographers', hireItems: ['You know a place well', 'You write or shoot clearly', 'You care about getting facts right'], hireCta: 'Message us',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win a box of *Filipino treats*!', gaSteps: ['Follow TouristGuide.ph', 'Comment the island you want to see', 'Tag your travel buddy'], gaEnds: 'Winner picked at random on Friday.',
            winLabel: 'CONGRATULATIONS', winName: '*Lena K.* wins!', winSub: 'Enjoy your box of Filipino treats 🎁',
            liveTitle: 'Live: your *first trip* to the Philippines', liveWhen: 'Friday · 8:00 PM PHT · Facebook', liveCta: 'Watch live',
            webLabel: 'FREE WEBINAR', webTitle: 'Plan *two weeks* in the Philippines', webSpeaker: 'The TouristGuide.ph team', webChips: ['📅 Friday', '🕗 8:00 PM PHT', '💻 Online'], webCta: 'Save my seat',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Resort PH', partSub: 'More local places for travellers to find.',
            featInLabel: 'FIND US ON', featInHead: 'Follow the guide *everywhere*', featIn: ['Facebook', 'Instagram', 'TikTok', 'YouTube'],
            updLabel: 'THIS WEEK', updHead: "What's *new* on the guide", updItems: ['🏝️ A new Siargao guide', '🎉 The festival calendar, updated', '🍲 Five dishes to try in Cebu'],
            teaseLabel: 'COMING SOON', teaseHead: 'A *new island* guide is coming', teaseDate: 'This Friday',
            freeLabel: 'FREE DOWNLOAD', freeTitle: 'The first-timer\'s guide', freeHead: 'Get the *free* first-timer\'s guide', freeItems: ['How to get around the islands', 'What to pack for each season', 'Words that help you connect'], freeCta: 'Download free',
            servLabel: 'WHAT WE COVER', servHead: 'What our *guides* cover', servItems: ['Islands, beaches and dives', 'Food, fiestas and culture', 'Getting around, step by step'], servCta: 'Start planning →',
            ddLabel: 'REEF GUIDE', ddHead: 'Island hopping: *do* and don\'t', dos: ['Wear reef-safe sunscreen', 'Bring your trash back'], donts: ['Touch or stand on coral', 'Feed the fish'],
            pcLabel: 'WEIGH IT UP', pcHead: 'Travel in the *rainy season*?', pros: ['Fewer crowds', 'Lush, green landscapes', 'Rooms are easier to find'], cons: ['Storms can cancel boats', 'Some roads flood', 'Plans must stay flexible'],
            mistLabel: 'AVOID THESE', mistHead: '3 *first-trip* mistakes', mistakes: ['Too many islands in one week', 'No spare day for weather', 'Only big bills in your wallet'],
            wordLabel: 'WORD OF THE DAY', word: 'Pasalubong', wordSay: 'pa·sa·LOO·bong · noun', wordMeaning: 'A gift you bring home from a trip for family and friends.',
            glossLabel: 'TRAVEL WORDS', glossHead: '3 Filipino words, *in plain English*', glossary: ['Salamat — thank you', 'Para po — stop, please (on a jeepney)', 'Magkano? — how much?'],
            howLabel: 'HOW TO', howHead: 'How to *ride* a jeepney', howSteps: ['Check the route painted on its side', 'Pass your fare up to the driver', 'Say "para po" to get off'],
            faqLabel: 'FAQ', faqHead: 'You *ask*, we answer', faqQ: 'When is the dry season?', faqA: 'Roughly December to May. June to November is the rainy season.',
            explLabel: 'EXPLAINED', explHead: 'How *island hopping* works', expl: ['⛵ You book — a boat and a route', '🏝️ You hop — from beach to beach', '🍽️ You eat — lunch on an island'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Which ride for *which trip*?', cheatRows: [['Trip', 'Ride'], ['Across town', 'Jeepney or tricycle'], ['To a nearby island', 'Ferry or outrigger boat'], ['To a far island', 'A domestic flight']],
            tlLabel: 'TRAVEL HISTORY', tlHead: 'The Philippines on the *UNESCO* list', timeline: ['1993 — Baroque Churches and Tubbataha Reefs', '1995 — Rice Terraces of the Cordilleras', '1999 — Vigan and the Underground River', '2014 — Mount Hamiguitan'],
            lessonNo: '01', lessonLabel: 'PHILIPPINES 101 · PART 1', lessonTitle: 'Luzon, the *Visayas* and Mindanao', lessonPoints: ['The three island groups', 'How to fly between them', 'What each one is known for'], lessonCta: 'Read the guide',
            factsLabel: 'TRAVEL FACTS', factsHead: '5 facts about *the Philippines*', facts: ['It has 7,641 islands', 'Filipino and English are its official languages', 'It runs on one time zone, UTC+8', 'Its money is the peso (₱)', 'It is named after King Philip II of Spain'],
            ruleEmoji: '🌊', ruleLabel: 'TRAVEL RULE', rule: 'Take only *photos*, leave only footprints.',
            toolLabel: 'IN OUR BAG', toolHead: 'What we *pack* for island trips', tools: ['🎒 A dry bag — for boat rides', '🩴 Sandals — for wet landings', '🧴 Reef-safe sunscreen — for the coral', '💵 Small bills — for rides and snacks'],
            slideNo: '2 / 5', slideHead: 'Book *island flights* early', slideBody: 'Seats go fast around holidays like Holy Week and Christmas. Book as soon as your dates are set.',
            endHead: 'Plan your *next* island!', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Start planning →',
        },
        salpakan: {
            launchLabel: 'OUT NOW', launchHead: 'Battle *anywhere* on your phone', launchSub: 'Hidden ranks, bold bluffs, in your pocket.', launchCta: 'Play free',
            featLabel: 'NEW FEATURE', featHead: 'Ranked *seasons* are here', featSub: 'Climb from Private to Five-Star General.',
            saleLabel: 'HOLIDAY SALE', saleBig: '50% OFF', saleHead: 'All boards and *power-up* packs', saleSub: 'This week only, in the store.', saleCta: 'Shop now',
            vLabel: 'A GIFT FOR YOU', vHead: 'Free gems for *Generals*', vAmount: '500 GEMS', vCode: 'CODE: GENERAL500', vTerms: 'Redeem in the store until Dec 31.',
            prodLabel: 'NEW BOARD', prodName: 'The *Fortress* board', prodPrice: '₱99', prodSub: 'Walls, towers and a whole new battle.', prodCta: 'Get it now',
            bundleLabel: 'GENERAL PACK', bundleHead: 'Everything to *rule* the board', bundleItems: ['3 exclusive boards', '50 power-up cards', 'A gold General skin', '500 bonus gems'], bundleCta: 'Get the pack',
            preLabel: 'PRE-REGISTER', preHead: 'Season 2 is *coming*', preItems: ['🎁 An exclusive board', '💎 300 free gems', '🎖️ A Season 2 badge'], preCta: 'Pre-register now',
            hireLabel: 'JOIN THE TEAM', hireRole: 'Game *designer*', hireSub: 'Full time · Remote', hireItems: ['Design power-ups and boards', 'Play-test every week', 'Make a classic even better'], hireCta: 'Apply now',
            gaLabel: 'GIVEAWAY', gaPrize: 'Win the *gold General* skin!', gaSteps: ['Follow Salpakan Tactics!', 'Share this post', 'Tag your rival'], gaEnds: 'Winners drawn Saturday, 8 PM.',
            winLabel: 'SEASON CHAMPION', winName: '*Paolo R.* wins!', winSub: 'Five-Star General of Season 1.',
            liveTitle: 'Season finals, *live*!', liveWhen: 'Saturday · 8:00 PM · Facebook', liveCta: 'Watch live',
            webLabel: 'STRATEGY CLASS', webTitle: 'Bluff like a *Five-Star General*', webSpeaker: 'Paolo R., Season 1 champ', webChips: ['📅 Dec 12', '🕗 8:00 PM', '💻 Online'], webCta: 'Join free',
            partLabel: 'NEW PARTNERSHIP', partName: 'Partner Esports', partSub: 'Salpakan tournaments in schools near you.',
            featInLabel: 'AS FEATURED IN', featInHead: 'Generals are *talking*', featIn: ['Game News PH', 'Pinoy Gamers', 'Indie Weekly', 'School Esports'],
            updLabel: 'PATCH 1.4', updHead: "What's *new* on the board", updItems: ['🏰 The Fortress board', '🃏 12 new power-ups', '⚡ Faster matchmaking'],
            teaseLabel: 'COMING SOON', teaseHead: 'Season 2 is *almost* here', teaseDate: 'January 2027',
            freeLabel: 'FREE GUIDE', freeTitle: 'The General\'s playbook', freeHead: 'Win more with the *free* playbook', freeItems: ['Every rank, explained', 'Openings that work', 'How to catch the Spy'], freeCta: 'Download free',
            servLabel: 'SCHOOL LEAGUE', servHead: 'Bring *Salpakan* to your school', servItems: ['Private tournament rooms', 'Brackets and scoreboards', 'Trophies for the champs'], servCta: 'Sign up',
            ddLabel: 'PRO GUIDE', ddHead: 'Your setup: *do* and don\'t', dos: ['Flag in the back row', 'Privates in front as scouts'], donts: ['General on the front line', 'Both Spies side by side'],
            pcLabel: 'POWER-UPS', pcHead: 'Power-ups or *classic*?', pros: ['Wild comebacks', 'New tricks every game', 'Great for new players'], cons: ['More luck', 'Less pure strategy', 'Purists prefer classic'],
            mistLabel: 'AVOID THESE', mistHead: '3 *mistakes* that lose the Flag', mistakes: ['Charging with the General', 'Leaving the Flag unguarded', 'Losing track of the Spy'],
            wordLabel: 'GAME WORD', word: 'Salpakan', wordSay: 'sal·PA·kan · noun', wordMeaning: 'A clash: two hidden pieces meet and the higher rank wins.',
            glossLabel: 'GAME TERMS', glossHead: '3 words every *General* knows', glossary: ['Clash — two pieces meet, higher rank wins', 'Spy — beats every rank above Private', 'Flag — capture it and you win'],
            howLabel: 'HOW TO PLAY', howHead: 'Win your *first* battle', howSteps: ['Hide your ranks in secret', 'Clash: the higher rank wins', 'Capture the enemy Flag'],
            faqLabel: 'FAQ', faqHead: 'Generals *asked*, we answer', faqQ: 'Who beats the Five-Star General?', faqA: 'Only the Spy. Keep yours hidden until the time is right.',
            explLabel: 'EXPLAINED', explHead: 'How a *clash* works', expl: ['👀 Hidden — nobody sees your ranks', '⚔️ Clash — two pieces meet', '🏆 Win — the higher rank stays'],
            cheatLabel: 'SAVE THIS', cheatHead: 'Who *beats* who', cheatRows: [['Piece', 'Beats', 'Loses to'], ['General', 'All ranks', 'Spy'], ['Spy', 'All officers', 'Private'], ['Private', 'Spy', 'All officers']],
            tlLabel: 'OUR STORY', tlHead: 'A classic, *reborn*', timeline: ['1970s — Played on paper boards', '2024 — The first 3D sketch', '2026 — Salpakan Tactics! launches', '2027 — Season 2'],
            lessonNo: '01', lessonLabel: 'ACADEMY 1', lessonTitle: 'The *ranks*, made simple', lessonPoints: ['Who beats who', 'Why the Spy matters', 'Where to hide the Flag'], lessonCta: 'Start the lesson',
            factsLabel: 'TACTICAL TRIVIA', factsHead: '5 facts every *General* knows', facts: ['Each side has 21 pieces', 'There are 2 Spies a side', 'Privates take down Spies', 'A Flag can take a Flag', 'The Flag wins by reaching the end'],
            ruleEmoji: '🎖️', ruleLabel: 'GOLDEN RULE', rule: 'Never charge with your *General*.',
            toolLabel: 'GENERAL\'S KIT', toolHead: 'Your *battle* toolkit', tools: ['🕵️ Spies — for the General', '🪖 Privates — for scouting', '🃏 Power-ups — for comebacks', '🧠 A poker face — for bluffs'],
            slideNo: '2 / 5', slideHead: 'Guard your *Flag*', slideBody: 'Keep it in the back row with strong pieces near. A lonely Flag is an easy win for your rival.',
            endHead: 'Ready for *battle*?', endChips: ['💾 Save', '🔁 Share', '➕ Follow'], endCta: 'Play free',
        },
    });
})();
