/*
 * DS AXIS Studio: Post designer templates, pack 2: charts & numbers, questions & fun.
 * Charts, tables and lists are blocks (studio-design-blocks.js): click one in
 * the designer to edit its numbers, rows or items.
 */
(function () {
    'use strict';

    const D = window.Studio.D;
    const { T, HEAD, SUB, LABEL, BUTTON, S, PANEL, P, LOGO, LOGOC, DECO, PAGE, geo, stack, column, CHART, TABLE, LIST } = D.B;

    const big = (g) => (g.land ? 84 : g.tall ? 100 : 90);
    const mid = (g) => (g.land ? 66 : g.tall ? 80 : 72);
    const sm = (g) => (g.land ? 58 : g.tall ? 70 : 62);

    /** A label, a headline and a chart that takes the room left (source line under it). */
    function chartPost(W, H, s, label, head, chart, source, o) {
        const g = geo(W, H);
        o = o || {};
        return stack(W, H, {
            top: [LABEL({ text: label }), HEAD({ text: head, size: o.size || (g.land ? 56 : 68) })],
            body: [CHART(Object.assign({ fill: true, minH: 0.3, maxH: g.land ? 0.72 : g.tall ? 0.6 : 0.56, size: g.land ? 26 : 30 }, chart))],
            end: source ? [SUB({ name: 'Source', role: 'details', text: source, size: 26, gap: 26 })] : [],
        }, Object.assign({ split: 0.4, deco: 'none' }, o.stack || {}));
    }

    D.addTemplates('data', {
        stats3: {
            label: '3 big numbers', hint: 'Three figures in cards',
            make(W, H, s) {
                const g = geo(W, H);
                const row = !g.tall && !g.land;
                return stack(W, H, {
                    top: [LABEL({ text: s.s3Label }), HEAD({ text: s.s3Head, size: mid(g) })],
                    body: [LIST({ name: 'Numbers', role: 'stats', items: s.stats3, marker: 'none', style: 'cards', cols: row ? 3 : 1, size: row ? 64 : g.land ? 48 : 66, descScale: row ? 0.44 : 0.5, weight: 900, pad: row ? 30 : 34, lh: 1.05 })],
                });
            },
        },
        bars: {
            label: 'Bar chart', hint: 'Compare a few things',
            make(W, H, s) {
                return chartPost(W, H, s, s.barLabel, s.barHead, { name: 'Bar chart', chart: 'bar', data: s.barData, suffix: s.barSuffix || '', prefix: s.barPrefix || '' }, s.barSource);
            },
        },
        columns: {
            label: 'Column chart', hint: 'Months or years side by side',
            make(W, H, s) {
                return chartPost(W, H, s, s.colLabel, s.colHead, { name: 'Column chart', chart: 'column', data: s.colData, suffix: s.colSuffix || '', prefix: s.colPrefix || '' }, s.colSource);
            },
        },
        growth: {
            label: 'Growth line', hint: 'A line that climbs',
            make(W, H, s) {
                return chartPost(W, H, s, s.lineLabel, s.lineHead, { name: 'Line chart', chart: 'line', data: s.lineData, suffix: s.lineSuffix || '', prefix: s.linePrefix || '' }, s.lineSource);
            },
        },
        trend: {
            label: 'Trend (area)', hint: 'A filled line over time',
            make(W, H, s) {
                return chartPost(W, H, s, s.areaLabel, s.areaHead, { name: 'Area chart', chart: 'area', data: s.areaData, suffix: s.areaSuffix || '', prefix: s.areaPrefix || '' }, s.areaSource);
            },
        },
        donut: {
            label: 'Donut chart', hint: 'Shares of a whole, with a legend',
            make(W, H, s) {
                return chartPost(W, H, s, s.donutLabel, s.donutHead, { name: 'Donut chart', chart: 'donut', data: s.donutData, suffix: '%' }, s.donutSource);
            },
        },
        pie: {
            label: 'Pie chart', hint: 'A classic pie, with a legend',
            make(W, H, s) {
                return chartPost(W, H, s, s.pieLabel, s.pieHead, { name: 'Pie chart', chart: 'pie', data: s.pieData, suffix: '%' }, s.pieSource);
            },
        },
        progress: {
            label: 'Progress bars', hint: 'Percentages as bars',
            make(W, H, s) {
                return chartPost(W, H, s, s.progLabel, s.progHead, { name: 'Progress bars', chart: 'progress', data: s.progData, suffix: '%' }, s.progSource);
            },
        },
        gauge: {
            label: 'Percent gauge', hint: 'One percentage on a dial',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.gaugeLabel }), HEAD({ text: s.gaugeHead, size: g.land ? 54 : 66 })],
                    body: [CHART({ name: 'Gauge', chart: 'gauge', data: [[s.gaugeText, s.gaugeValue]], suffix: '%', fill: true, minH: 0.3, maxH: g.land ? 0.7 : 0.46, size: 30 })],
                }, { split: 0.42, align: g.land ? 'left' : 'center', deco: 'none', web: true });
            },
        },
        pictogram: {
            label: '7 in 10 people', hint: 'Little people, some highlighted',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.picLabel }), HEAD({ text: s.picHead, size: g.land ? 58 : 72 })],
                    body: [CHART({ name: 'People chart', chart: 'pictogram', data: [[s.picText, s.picValue]], max: 10, fill: true, minH: 0.2, maxH: g.land ? 0.5 : 0.3, size: 30, card: !g.land })],
                }, { split: 0.46, deco: 'none', web: !g.land });
            },
        },
        funnel: {
            label: 'Funnel', hint: 'From many to a few',
            make(W, H, s) {
                return chartPost(W, H, s, s.funLabel, s.funHead, { name: 'Funnel', chart: 'funnel', data: s.funData, card: false }, s.funSource);
            },
        },
        venn: {
            label: 'Venn diagram', hint: 'Where things overlap',
            make(W, H, s) {
                return chartPost(W, H, s, s.vennLabel, s.vennHead, { name: 'Venn diagram', chart: 'venn', data: s.vennData.map((l) => [l, 1]), centre: s.vennCentre, card: false }, null);
            },
        },
        pollresults: {
            label: 'Poll results', hint: 'How people voted',
            make(W, H, s) {
                return chartPost(W, H, s, s.prLabel, s.prHead, { name: 'Results', chart: 'progress', data: s.prData, suffix: '%' }, s.prVotes);
            },
        },
        versus: {
            label: 'Us vs the rest', hint: 'Two bars, one clear winner',
            make(W, H, s) {
                return chartPost(W, H, s, s.vsLabel, s.vsHead, { name: 'Comparison', chart: 'bar', data: s.vsData, hi: 0, suffix: s.vsSuffix || '', size: 34, maxH: 0.4 }, s.vsSub);
            },
        },
        yearreview: {
            label: 'Year in review', hint: 'Four numbers in a grid',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.yrLabel }), HEAD({ text: s.yrHead, size: mid(g) })],
                    body: [LIST({ name: 'Numbers', role: 'stats', items: s.yrStats, marker: 'none', style: 'cards', cols: 2, size: g.land ? 44 : 58, descScale: 0.48, weight: 900, pad: 30, lh: 1.05 })],
                }, { deco: 'tr' });
            },
        },
        comparetable: {
            label: 'Comparison table', hint: 'Ticks and crosses, side by side',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.cmpLabel }), HEAD({ text: s.cmpHead, size: mid(g) })],
                    body: [TABLE({ name: 'Comparison', rows: s.cmpRows, hiCol: 1, size: g.land ? 26 : 32 })],
                }, { split: 0.4 });
            },
        },
        leaderboard: {
            label: 'Leaderboard', hint: 'Ranks, names and scores',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.lbLabel }), HEAD({ text: s.lbHead, size: mid(g) })],
                    body: [TABLE({ name: 'Leaderboard', rows: s.lbRows, hiRow: 0, size: g.land ? 28 : 34, aligns: ['center', 'left', 'right'] })],
                }, { split: 0.4 });
            },
        },
        kpi: {
            label: 'KPI card', hint: 'A big number, the change and a trend',
            make(W, H, s) {
                const g = geo(W, H);
                const change = T({ name: 'Change', text: s.kpiChange, size: 30, weight: 800, font: 'body', color: 'white', hl: '', bg: '#16a34a', pill: true, fitW: true, padX: 0.7, padY: 0.34, gap: 20 });
                return stack(W, H, {
                    top: [LABEL({ text: s.kpiLabel }), T({ name: 'Number', role: 'number', text: '*' + s.kpiNumber + '*', size: g.land ? 130 : 170, weight: 900, lh: 1, gap: 18 }), change, SUB({ text: s.kpiCaption, size: 32, gap: 22 })],
                    body: [CHART({ name: 'Trend', chart: 'area', data: s.kpiData, prefix: s.kpiPrefix || '', suffix: s.kpiSuffix || '', fill: true, minH: 0.22, maxH: g.land ? 0.7 : 0.36, size: 26, hi: -1 })],
                }, { split: 0.42, deco: 'none' });
            },
        },
        fromto: {
            label: 'From X to Y', hint: 'Before and after, as numbers',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.ftLabel }), head = HEAD({ text: s.ftHead, size: g.land ? 56 : 66 });
                const top = g.land ? 0.14 : 0.14;
                column([label, head], g.M, g.CW, [top, 0.5], { g, center: true });
                const cw = (g.CW - 0.14) / 2, y0 = 0.56;
                const nsize = g.land ? 80 : g.tall ? 112 : 100;
                const a = T({ name: 'From', text: s.ftFrom, x: g.M, w: cw, y: y0, size: nsize, weight: 900, color: 'k.muted', hl: '', align: 'center', lh: 1 });
                const b = T({ name: 'To', role: 'number', text: '*' + s.ftTo + '*', x: 1 - g.M - cw, w: cw, y: y0, size: nsize, weight: 900, align: 'center', lh: 1 });
                const aw = 0.1, ah = g.sq(0.1) * 0.7;
                const arrow = S({ name: 'Arrow', shape: 'arrow', fill: 'k.hl', kitOutline: true, x: 0.5 - aw / 2, y: y0 + g.fy(nsize * 0.5) - ah / 2, w: aw, h: ah });
                const al = T({ name: 'From label', text: s.ftFromLabel, x: g.M, w: cw, size: 30, weight: 700, font: 'body', color: 'k.muted', hl: '', align: 'center', after: a.id, gap: 18 });
                const bl = T({ name: 'To label', text: s.ftToLabel, x: 1 - g.M - cw, w: cw, size: 30, weight: 700, font: 'body', color: 'k.ink', hl: '', align: 'center', after: b.id, gap: 18 });
                return { bg: PAGE, layers: [label, head, a, arrow, b, al, bl, LOGOC(g, { y: g.tall ? 0.91 : 0.885 })] };
            },
        },
    });

    D.addTemplates('engage', {
        thisorthat: {
            label: 'This or that', hint: 'Two picks, VS in the middle',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.totLabel }), head = HEAD({ text: s.totHead, size: g.land ? 56 : 70 });
                column([label, head], g.M, g.CW, g.land ? [0.1, 0.84] : [0.12, 0.84], { g, center: true });
                const gx = 0.06, cw = (g.CW - gx) / 2, pad = 56;
                const side = (pick, x, tone) => {
                    const e = T({ name: 'Emoji', text: pick[0], x, w: cw, size: g.land ? 96 : 130, weight: 400, font: 'body', hl: '', align: 'center', lh: 1.1, after: head.id, gap: 50 + pad });
                    const w = T({ name: 'Pick', role: 'point' + (tone ? 2 : 1), text: pick[1], x: x + 0.02, w: cw - 0.04, size: g.land ? 40 : 48, weight: 900, color: 'k.panelInk', align: 'center', lh: 1.1, after: e.id, gap: 18 });
                    const card = PANEL({ name: 'Card', x, w: cw, wrap: [e.id, w.id], pad, tone: tone ? 'hl' : '' });
                    return [card, e, w];
                };
                const A = side(s.totA, g.M, false), B = side(s.totB, g.M + cw + gx, true);
                const bw = g.land ? 0.1 : 0.16;
                const grow = g.land ? 1.2 : g.tall ? 1.08 : 1;
                const cardH = pad * 2 + (g.land ? 96 : 130) * 1.1 * grow + 18 + (g.land ? 40 : 48) * 1.1 * grow;
                const burstH = bw * W / (Math.min(W, H) / 1080);
                const vsSize = g.land ? 40 : 52;
                const vs = S({ name: 'VS', shape: 'burst', fill: 'k.btn', kitOutline: true, shadow: true, x: 0.5 - bw / 2, w: bw, h: g.sq(bw), after: head.id, gap: 50 + cardH / 2 - burstH / 2 });
                const vst = T({ name: 'VS text', text: 'VS', x: 0.5 - bw / 2, w: bw, size: vsSize, weight: 900, color: 'k.btnInk', hl: '', align: 'center', lh: 1, after: vs.id, gap: -burstH / 2 - vsSize * grow * 0.52 });
                const foot = SUB({ name: 'Ask', text: s.totFoot, x: g.M, w: g.CW, align: 'center', size: 34, after: A[0].id, gap: 44 });
                return { bg: PAGE, layers: [label, head, ...A, ...B, vs, vst, foot, LOGOC(g, { y: g.tall ? 0.91 : 0.895, size: 44 })] };
            },
        },
        wouldyou: {
            label: 'Would you rather', hint: 'Two choices, A or B',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.wyrLabel }), HEAD({ text: s.wyrHead, size: mid(g) })],
                    body: [LIST({ name: 'Choices', items: [s.wyrA, s.wyrB], marker: 'letter', style: 'cards', size: g.land ? 37 : 46, font: 'heading', weight: 800 })],
                    end: [SUB({ name: 'Ask', text: s.wyrFoot, size: 32 })],
                }, { align: 'center', centerBody: false });
            },
        },
        quiz: {
            label: 'Quiz (A to D)', hint: 'A question and four answers',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.quizLabel }), HEAD({ text: s.quizQ, size: g.land ? 54 : 68 })],
                    body: [LIST({ name: 'Answers', items: s.quizOpts, marker: 'letter', style: 'cards', cols: g.tall || g.land ? 1 : 2, size: g.land ? 31 : 37, font: 'heading', weight: 800 })],
                    end: [SUB({ name: 'Ask', text: s.quizFoot, size: 30 })],
                }, { split: 0.4 });
            },
        },
        answer: {
            label: 'Quiz answer', hint: 'The answer and why',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.ansLabel }), HEAD({ text: s.ansHead, size: big(g) })],
                    body: [LIST({ name: 'Why', role: 'body', items: [s.ansWhy], marker: 'check', style: 'card', size: g.land ? 32 : 38 })],
                }, { deco: 'tr' });
            },
        },
        truefalse: {
            label: 'True or false?', hint: 'A statement and two buttons',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.tfLabel })],
                    body: [LIST({ name: 'Statement', role: 'headline', items: [s.tfStatement], marker: 'none', style: 'card', size: g.land ? 46 : 58, font: 'heading', weight: 900, align: 'center', lh: 1.12, pad: 60 }), LIST({ name: 'Answers', items: ['✓ True', '✕ False'], style: 'chips', size: g.land ? 35 : 44, gap: 40 })],
                    end: [SUB({ name: 'Ask', text: s.tfFoot, size: 32, gap: 34 })],
                }, { align: 'center', oneCol: true, vc: g.land ? [0.08, 0.84] : undefined });
            },
        },
        fillblank: {
            label: 'Fill in the blank', hint: 'Finish the sentence in the comments',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [LABEL({ text: s.fbLabel }), HEAD({ text: s.fbText, size: big(g) }), SUB({ name: 'Ask', text: s.fbFoot, size: 34, gap: 40 })],
                }, { align: 'center', deco: 'none', web: true });
                out.layers.unshift(DECO({ x: 0.02, y: 0.02, w: 0.3, h: g.sq(0.3) * 0.8 }));
                return out;
            },
        },
        guess: {
            label: 'Guess the...', hint: 'A photo and a question',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.guessLabel }), HEAD({ text: s.guessHead, size: g.land ? 56 : 66 })],
                    body: [P({ name: 'Photo', frame: 'kit', fill: true, minH: 0.25, maxH: g.land ? 0.8 : 0.5 })],
                    end: [SUB({ name: 'Ask', text: s.guessFoot, size: 32 })],
                }, { split: 0.42, deco: 'none' });
            },
        },
        react: {
            label: 'React to vote', hint: 'Pick with an emoji',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.reactLabel }), HEAD({ text: s.reactHead, size: mid(g) })],
                    body: [LIST({ name: 'Options', items: s.reactOpts, marker: 'emoji', style: 'cards', size: g.land ? 35 : 44, font: 'heading', weight: 800 })],
                }, { split: 0.42 });
            },
        },
        rate: {
            label: 'Rate it 1 to 10', hint: 'A question and a scale',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.rateLabel }), HEAD({ text: s.rateHead, size: big(g) })],
                    body: [LIST({ name: 'Scale', items: ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'], style: 'chips', size: g.land ? 35 : 44, gap: 50 })],
                    end: [SUB({ name: 'Ask', text: s.rateFoot, size: 32, gap: 40 })],
                }, { align: 'center', oneCol: true, web: false });
            },
        },
        hottake: {
            label: 'Hot take', hint: 'A bold opinion: agree or not?',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.htLabel })],
                    body: [LIST({ name: 'Opinion', role: 'headline', items: [s.htText], marker: 'none', style: 'cards', hiItem: 0, size: g.land ? 48 : 60, font: 'heading', weight: 900, lh: 1.1, pad: 64 }), LIST({ name: 'Answers', items: ['👍 Agree', '👎 Disagree'], style: 'chips', size: g.land ? 33 : 40, gap: 40 })],
                    end: [SUB({ name: 'Ask', text: s.htFoot, size: 32, gap: 30 })],
                }, { oneCol: true, vc: g.land ? [0.08, 0.84] : undefined });
            },
        },
        tagfriend: {
            label: 'Tag a friend', hint: 'Big words that ask for tags',
            make(W, H, s) {
                const g = geo(W, H);
                const out = stack(W, H, {
                    top: [HEAD({ text: s.tagHead, size: big(g) }), SUB({ text: s.tagSub, size: 36, gap: 34 })],
                }, { align: 'center', deco: 'none', web: true });
                out.layers.unshift(DECO({ name: 'Hearts', deco: 'hearts', x: 0.03, y: 0.03, w: 0.94, h: g.land ? 0.18 : 0.16 }));
                return out;
            },
        },
        caption: {
            label: 'Caption this!', hint: 'A photo for the comments',
            make(W, H, s) {
                const g = geo(W, H);
                const ph = g.land ? 0.8 : g.tall ? 0.5 : H > W * 1.2 ? 0.5 : 0.46;
                const photo = P({ name: 'Photo', frame: 'kit', x: g.land ? 0.05 : g.M, y: g.land ? 0.1 : 0.08, w: g.land ? 0.5 : g.CW, h: ph });
                const words = [LABEL({ text: s.capLabel }), HEAD({ text: s.capHead, size: g.land ? 64 : 76 }), SUB({ name: 'Ask', text: s.capFoot, size: 32 })];
                if (g.land) column(words, 0.6, 0.35, g.VC, { g });
                else column(words, g.M, g.CW, null, { g, after: photo, center: true });
                words[0].gap = 44;
                return { bg: PAGE, layers: [photo, ...words, LOGO(g.land ? { x: 0.6, y: 0.07, w: 0.34, size: 36 } : { x: g.M, y: g.tall ? 0.92 : 0.915, size: 38 })] };
            },
        },
        ama: {
            label: 'Ask me anything', hint: 'A speech bubble asking for questions',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.amaLabel }), HEAD({ text: s.amaHead, size: mid(g) })],
                    body: [{ id: D.B.uid(), type: 'card', name: 'Speech bubble', role: 'body', variant: 'bubble', size: g.land ? 0.9 : 1.05, label: '', body: s.amaBubble, answer: '' }],
                    end: [SUB({ name: 'Ask', text: s.amaFoot, size: 32 })],
                }, { split: 0.44 });
            },
        },
        shoutout: {
            label: 'Shout-out', hint: 'Thank a customer or a follower',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = P({ name: 'Photo', circle: true, shadow: true, wf: g.land ? 0.62 : g.tall ? 0.5 : 0.36 });
                const out = stack(W, H, g.land
                    ? { top: [LABEL({ text: s.soLabel }), HEAD({ role: 'name', text: s.soName, size: big(g) }), SUB({ text: s.soText })], body: [photo] }
                    : { top: [LABEL({ text: s.soLabel }), photo, HEAD({ role: 'name', text: s.soName, size: g.tall ? 92 : 80, gap: 36 }), SUB({ text: s.soText })] }, { align: 'center', centerBody: true, deco: 'none' });
                photo.h = g.sq(photo.w);
                out.layers.unshift(DECO({ name: 'Hearts', deco: 'hearts', x: g.land ? 0.02 : 0.62, y: 0.02, w: 0.36, h: g.sq(0.36) * 0.6 }));
                return out;
            },
        },
        quoteday: {
            label: 'Quote of the day', hint: 'A big quote in the middle',
            make(W, H, s) {
                const g = geo(W, H);
                const mark = T({ name: 'Quote mark', text: '“', size: g.land ? 150 : 200, weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 0.8 });
                return stack(W, H, {
                    top: [mark, HEAD({ role: 'quote', text: s.qdQuote, size: g.land ? 64 : g.tall ? 84 : 76, gap: 4 }), T({ name: 'Author', role: 'name', text: '— ' + s.qdAuthor, size: 34, weight: 700, font: 'body', color: 'k.muted', hl: '', gap: 36 })],
                }, { align: 'center', deco: 'tr', web: true });
            },
        },
        meme: {
            label: 'Relatable (photo + words)', hint: 'Top and bottom words on a photo',
            make(W, H, s) {
                const g = geo(W, H);
                const words = (text, y, name) => T({ name, text, x: 0.05, w: 0.9, y, size: g.land ? 64 : 78, weight: 900, color: 'white', hl: 'k.hl', align: 'center', upper: true, lh: 1.05, stroke: { w: 12, color: 'black' } });
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        words(s.memeTop, 0.05, 'Top words'),
                        Object.assign(words(s.memeBottom, g.land ? 0.68 : 0.78, 'Bottom words'), { role: 'headline' }),
                        LOGO({ x: 1 - 0.05 - 0.3, y: g.land ? 0.9 : 0.93, w: 0.3, size: 30, white: 'light', align: 'right' }),
                    ],
                };
            },
        },
        challenge: {
            label: 'Challenge', hint: 'The rules and a hashtag',
            make(W, H, s) {
                const g = geo(W, H);
                return stack(W, H, {
                    top: [LABEL({ text: s.chLabel }), HEAD({ text: s.chHead, size: mid(g) })],
                    body: [LIST({ name: 'Rules', items: s.chRules, marker: 'number', style: 'plain', size: g.land ? 30 : 36 }), LIST({ name: 'Hashtag', items: [s.chTag], style: 'chips', size: 35, gap: 36 })],
                }, { split: 0.42 });
            },
        },
    });

    // ------------------------------------------------------------------
    // Sample words
    // ------------------------------------------------------------------

    D.addSamples({
        generic: {
            s3Label: 'BY THE NUMBERS', s3Head: 'A year to *remember*', stats3: ['*500+* — happy customers', '*98%* — would recommend us', '*24h* — average reply time'],
            barLabel: 'BY THE NUMBERS', barHead: 'What our customers *love* most', barData: [['Fast service', 82], ['Fair prices', 74], ['Friendly team', 69], ['Quality', 61]], barSuffix: '%', barSource: 'Survey of 300 customers, 2026',
            colLabel: 'MONTHLY', colHead: 'Orders keep *growing*', colData: [['Jul', 120], ['Aug', 150], ['Sep', 170], ['Oct', 210], ['Nov', 260]], colSource: 'Orders per month',
            lineLabel: 'GROWTH', lineHead: 'Up and to the *right*', lineData: [['2021', 40], ['2022', 65], ['2023', 90], ['2024', 140], ['2025', 210]], lineSource: 'Customers served (hundreds)',
            areaLabel: 'TREND', areaHead: 'A steady *climb*', areaData: [['Q1', 30], ['Q2', 45], ['Q3', 42], ['Q4', 70]], areaSuffix: 'k', areaSource: 'Visits per quarter',
            donutLabel: 'WHERE IT GOES', donutHead: 'Where your money *goes*', donutData: [['Product', 55], ['Delivery', 20], ['Support', 15], ['Other', 10]],
            pieLabel: 'OUR CUSTOMERS', pieHead: 'Who we *serve*', pieData: [['Families', 45], ['Small shops', 35], ['Schools', 20]],
            progLabel: 'OUR GOALS', progHead: 'How far we have *come*', progData: [['New store', 80], ['Online shop', 65], ['Free delivery', 40]],
            gaugeLabel: 'CUSTOMER LOVE', gaugeHead: 'Customers who come *back*', gaugeValue: 87, gaugeText: 'order again within 30 days',
            picLabel: 'DID YOU KNOW?', picHead: '*7 in 10* customers find us through a friend', picValue: 7, picText: '7 in 10 customers',
            funLabel: 'HOW IT GROWS', funHead: 'From first look to *loyal* fan', funData: [['saw a post', 10000], ['visited', 3200], ['bought', 900], ['came back', 420]],
            vennLabel: 'WHAT WE DO', vennHead: 'Where we *shine*', vennData: ['Quality', 'Speed', 'Care'], vennCentre: '{brand}',
            prLabel: 'POLL RESULTS', prHead: 'You *voted*: here are the results', prData: [['Option A', 62], ['Option B', 38]], prVotes: '1,240 votes · Thank you!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'Twice as *fast*', vsData: [['Us', 2], ['The usual way', 4.5]], vsSuffix: ' days', vsSub: 'Average time to deliver',
            yrLabel: 'YEAR IN REVIEW', yrHead: 'Our year in *numbers*', yrStats: ['*1,200* — orders', '*500+* — customers', '*12* — new products', '*4.9★* — average rating'],
            cmpLabel: 'COMPARE', cmpHead: 'Why people *choose* us', cmpRows: [['', 'Us', 'Others'], ['Free delivery', '✓', '✕'], ['Same-day reply', '✓', '✕'], ['Fair prices', '✓', '✓'], ['Real people', '✓', '✕']],
            lbLabel: 'LEADERBOARD', lbHead: 'This month\'s *top* customers', lbRows: [['#', 'Name', 'Points'], ['1', 'Maria S.', '2,400'], ['2', 'Paolo R.', '2,150'], ['3', 'Bea C.', '1,980'], ['4', 'Jun T.', '1,720']],
            kpiLabel: 'THIS MONTH', kpiNumber: '₱1.2M', kpiChange: '▲ 24% vs last month', kpiCaption: 'in sales, our best month yet', kpiData: [['Jul', 0.7], ['Aug', 0.8], ['Sep', 0.85], ['Oct', 0.97], ['Nov', 1.2]],
            ftLabel: 'THE RESULT', ftHead: 'What changed in *one year*', ftFrom: '3 days', ftFromLabel: 'to reply before', ftTo: '3 hours', ftToLabel: 'to reply now',
            totLabel: 'THIS OR THAT', totHead: 'Which one are *you*?', totA: ['☕', 'Coffee'], totB: ['🍵', 'Tea'], totFoot: 'Tell us in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Work from the beach', wyrB: 'Work from the mountains', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'QUICK QUIZ', quizQ: 'Which one is *true*?', quizOpts: ['The first answer', 'The second answer', 'The third answer', 'The fourth answer'], quizFoot: 'Answer in the comments. We reveal it tomorrow!',
            ansLabel: 'THE ANSWER', ansHead: 'The answer is *B*!', ansWhy: 'A short line on why B is right. Did you get it?',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'A surprising statement about your field.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'My favourite thing about weekends is *______*.', fbFoot: 'Finish the sentence in the comments 👇',
            guessLabel: 'GUESS WHAT', guessHead: 'Can you *guess* what this is?', guessFoot: 'First right answer gets a shout-out!',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'Which do you *want* next?', reactOpts: ['❤️ The first idea', '😂 The second idea', '😮 The third idea'],
            rateLabel: 'RATE IT', rateHead: 'How was your *week*?', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'Done is *better* than perfect.', htFoot: 'Agree or disagree? Tell us why 👇',
            tagHead: 'Tag a friend who *needs* to see this', tagSub: 'Share the love 💛',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this*!', capFoot: 'Best caption wins a shout-out 👇',
            amaLabel: 'ASK US ANYTHING', amaHead: 'Your questions, *answered*', amaBubble: 'Ask us anything in the comments. We answer them all on Friday!', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Thank you, *Maria*!', soText: 'For being with us since day one.',
            qdQuote: 'Small steps every day add up to *big* things.', qdAuthor: 'Our team',
            memeTop: 'When the weekend', memeBottom: 'finally *arrives*',
            chLabel: '7-DAY CHALLENGE', chHead: 'Join our *7-day* challenge', chRules: ['Do the task each day', 'Post a photo of your progress', 'Tag us so we can cheer you on'], chTag: '#7DayChallenge',
        },
        anee: {
            s3Label: 'BY THE NUMBERS', s3Head: 'Anee in *numbers*', stats3: ['*10,000* — farmers plan with Anee', '*40%* — less loss to pests caught early', '*24/7* — answers in the field'],
            barLabel: 'FARM SURVEY', barHead: 'What farmers *worry* about most', barData: [['Pests', 78], ['Weather', 71], ['Fertilizer cost', 64], ['Selling price', 52]], barSuffix: '%', barSource: 'Survey of 500 Anee farmers, 2026',
            colLabel: 'HARVEST', colHead: 'Bigger harvests, *season by season*', colData: [['2023 DS', 3.8], ['2023 WS', 4.1], ['2024 DS', 4.6], ['2024 WS', 4.9], ['2025 DS', 5.4]], colSuffix: ' t', colSource: 'Average palay yield per hectare, Anee farms',
            lineLabel: 'GROWTH', lineHead: 'More farmers *plan* with Anee', lineData: [['Jan', 1.2], ['Mar', 2.8], ['May', 4.5], ['Jul', 6.9], ['Sep', 10]], lineSuffix: 'k', lineSource: 'Farmers using Anee, 2026',
            areaLabel: 'RAIN WATCH', areaHead: 'Rain this *wet season*', areaData: [['Jun', 220], ['Jul', 390], ['Aug', 420], ['Sep', 360], ['Oct', 250]], areaSuffix: ' mm', areaSource: 'Monthly rain, Nueva Ecija',
            donutLabel: 'FARM COSTS', donutHead: 'Where a palay farm\'s *money* goes', donutData: [['Fertilizer', 34], ['Labour', 30], ['Seeds', 14], ['Water & fuel', 12], ['Other', 10]],
            pieLabel: 'OUR FARMERS', pieHead: 'What Anee farmers *grow*', pieData: [['Palay', 58], ['Corn', 24], ['Vegetables', 18]],
            progLabel: 'THIS SEASON', progHead: 'Your farm plan, *step by step*', progData: [['Land prep', 100], ['Planting', 85], ['Fertilizer', 60], ['Harvest prep', 20]],
            gaugeLabel: 'FARMER LOVE', gaugeHead: 'Farmers who use Anee *every week*', gaugeValue: 87, gaugeText: 'open Anee every week',
            picLabel: 'DID YOU KNOW?', picHead: '*7 in 10* farmers lose part of a harvest to pests', picValue: 7, picText: '7 in 10 farmers',
            funLabel: 'FROM SEED TO SACK', funHead: 'From seeds to a *full sack*', funData: [['seeds sown', 1000], ['seedlings', 850], ['healthy plants', 780], ['harvested', 720]],
            vennLabel: 'A GOOD HARVEST', vennHead: 'What makes a *great* harvest', vennData: ['Good soil', 'Right timing', 'Pest control'], vennCentre: 'Anee',
            prLabel: 'POLL RESULTS', prHead: 'When do you *plant* your palay?', prData: [['Wet season', 64], ['Dry season', 36]], prVotes: '2,310 farmers voted · Salamat!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'Pests caught *days* earlier', vsData: [['With Anee', 2], ['Without', 9]], vsSuffix: ' days', vsSub: 'Days from first sign to action',
            yrLabel: 'YEAR IN REVIEW', yrHead: 'Anee\'s 2026 in *numbers*', yrStats: ['*10,000* — farmers', '*52,000* — tasks done', '*8,400* — photo diagnoses', '*31* — provinces'],
            cmpLabel: 'COMPARE', cmpHead: 'Anee vs a *paper* notebook', cmpRows: [['', 'Anee', 'Notebook'], ['Task reminders', '✓', '✕'], ['Pest alerts', '✓', '✕'], ['Photo diagnosis', '✓', '✕'], ['Works offline', '✓', '✓']],
            lbLabel: 'TOP FARMERS', lbHead: 'This season\'s *top* harvests', lbRows: [['#', 'Farmer', 't/ha'], ['1', 'Mang Ramon', '6.2'], ['2', 'Aling Nena', '5.9'], ['3', 'Kuya Jun', '5.7'], ['4', 'Mang Lito', '5.5']],
            kpiLabel: 'THIS SEASON', kpiNumber: '5.4 t/ha', kpiChange: '▲ 18% vs last season', kpiCaption: 'average palay yield on Anee farms', kpiData: [['2023', 3.8], ['2024', 4.6], ['2025', 4.9], ['2026', 5.4]],
            ftLabel: 'MANG RAMON\'S FARM', ftHead: 'One season with *Anee*', ftFrom: '4.1 t', ftFromLabel: 'per hectare before', ftTo: '5.6 t', ftToLabel: 'per hectare now',
            totLabel: 'THIS OR THAT', totHead: 'Which do you *grow*?', totA: ['🌾', 'Palay'], totB: ['🌽', 'Mais'], totFoot: 'Tell us in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Plant early and risk the rain', wyrB: 'Plant late and risk the pests', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'FARM QUIZ', quizQ: 'When does palay need the *most* water?', quizOpts: ['At planting', 'At tillering', 'At flowering', 'At harvest'], quizFoot: 'Answer below. Anee reveals it tomorrow!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *C*: at flowering!', ansWhy: 'Dry fields at flowering mean empty grains. Keep 2 to 5 cm of water.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'More fertilizer always means a bigger harvest.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'The hardest part of farming is *______*.', fbFoot: 'Tell us in the comments 👇',
            guessLabel: 'GUESS THE PEST', guessHead: 'Can you *name* this pest?', guessFoot: 'First right answer gets a shout-out!',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'What should Anee add *next*?', reactOpts: ['❤️ Market prices', '😂 A farm diary', '😮 Weather alerts by SMS'],
            rateLabel: 'RATE IT', rateHead: 'How was your *harvest*?', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'Young farmers should use *apps* in the field.', htFoot: 'Agree or disagree? Tell us why 👇',
            tagHead: 'Tag a *farmer* who works the hardest', tagSub: 'Salamat sa lahat ng magsasaka 💛',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this* farm moment!', capFoot: 'Best caption wins a soil test kit 👇',
            amaLabel: 'ASK ANEE', amaHead: 'Your farm questions, *answered*', amaBubble: 'Ask our agronomist anything about your crops. We answer them all on Friday!', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Salamat, *Aling Nena*!', soText: 'For sharing Anee with her whole barangay.',
            qdQuote: 'Ang hindi lumingon sa pinanggalingan ay hindi makararating sa *paroroonan*.', qdAuthor: 'José Rizal',
            memeTop: 'When the rain comes', memeBottom: 'right after you *harvest*',
            chLabel: '7-DAY CHALLENGE', chHead: 'The *farm log* challenge', chRules: ['Log one farm task a day in Anee', 'Snap a photo of your field', 'Tag anee.io to win a prize'], chTag: '#AneeFarmLog',
        },
        dragonscale: {
            s3Label: 'BY THE NUMBERS', s3Head: 'Salpakan Tactics! in *numbers*', stats3: ['*50,000* — battles played', '*222* — power-up cards', '*10 min* — a full match'],
            barLabel: 'PLAYER SURVEY', barHead: 'What players *love* most', barData: [['Bluffing', 84], ['Power-ups', 72], ['Playing friends', 69], ['3D boards', 58]], barSuffix: '%', barSource: 'Survey of 1,000 players, 2026',
            colLabel: 'MONTHLY', colHead: 'Battles keep *growing*', colData: [['Jul', 6], ['Aug', 9], ['Sep', 12], ['Oct', 16], ['Nov', 21]], colSuffix: 'k', colSource: 'Battles played per month',
            lineLabel: 'GROWTH', lineHead: 'More players *every* month', lineData: [['Jul', 2], ['Aug', 4], ['Sep', 7], ['Oct', 11], ['Nov', 16]], lineSuffix: 'k', lineSource: 'Players, 2026',
            areaLabel: 'GAME NIGHTS', areaHead: 'When people *play* most', areaData: [['6 PM', 20], ['8 PM', 55], ['10 PM', 80], ['12 AM', 35]], areaSuffix: '%', areaSource: 'Share of daily battles',
            donutLabel: 'HOW YOU PLAY', donutHead: 'How players *battle*', donutData: [['vs friends', 46], ['vs AI', 32], ['Ranked', 22]],
            pieLabel: 'OUR PLAYERS', pieHead: 'Where players *play*', pieData: [['Phone', 61], ['PC', 28], ['Tablet', 11]],
            progLabel: 'ROADMAP', progHead: 'What we are *building*', progData: [['Android app', 80], ['New boards', 60], ['Clans', 35]],
            gaugeLabel: 'PLAYER LOVE', gaugeHead: 'Players who play *again*', gaugeValue: 91, gaugeText: 'come back the next day',
            picLabel: 'DID YOU KNOW?', picHead: '*8 in 10* players bluff in their first match', picValue: 8, picText: '8 in 10 players',
            funLabel: 'HOW YOU WIN', funHead: 'From setup to *victory*', funData: [['pieces', 21], ['clashes', 14], ['survivors', 8], ['Flag taken', 1]],
            vennLabel: 'OUR GAMES', vennHead: 'What makes a *great* game', vennData: ['Easy to learn', 'Hard to master', 'Fun with friends'], vennCentre: 'Our games',
            prLabel: 'POLL RESULTS', prHead: 'Which piece do you *protect* first?', prData: [['The Flag', 71], ['The Spy', 29]], prVotes: '3,480 votes · GG!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'Learn it in *minutes*', vsData: [['Salpakan Tactics!', 5], ['Most strategy games', 45]], vsSuffix: ' min', vsSub: 'Time to learn the rules',
            yrLabel: 'YEAR IN REVIEW', yrHead: 'Our 2026 in *numbers*', yrStats: ['*50,000* — battles', '*16,000* — players', '*3* — new boards', '*4.8★* — rating'],
            cmpLabel: 'COMPARE', cmpHead: 'Tactics! vs the *paper* board', cmpRows: [['', 'Tactics!', 'Paper'], ['No referee needed', '✓', '✕'], ['Play friends far away', '✓', '✕'], ['Power-ups', '✓', '✕'], ['Free', '✓', '✓']],
            lbLabel: 'LEADERBOARD', lbHead: 'This week\'s *top* players', lbRows: [['#', 'Player', 'Wins'], ['1', 'Bea S.', '148'], ['2', 'Paolo R.', '131'], ['3', 'Migs T.', '117'], ['4', 'Kat L.', '102']],
            kpiLabel: 'THIS MONTH', kpiNumber: '21,000', kpiChange: '▲ 31% vs last month', kpiCaption: 'battles played, our best month yet', kpiData: [['Jul', 6], ['Aug', 9], ['Sep', 12], ['Oct', 16], ['Nov', 21]],
            ftLabel: 'THE RESULT', ftHead: 'A match, *rebuilt*', ftFrom: '45 min', ftFromLabel: 'on a paper board', ftTo: '10 min', ftToLabel: 'in Tactics!',
            totLabel: 'THIS OR THAT', totHead: 'How do you *play*?', totA: ['🛡️', 'Defend'], totB: ['⚔️', 'Attack'], totFoot: 'Tell us in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Lose your General early', wyrB: 'Lose both your Spies', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'GAME QUIZ', quizQ: 'Who can capture the *Spy*?', quizOpts: ['The General', 'The Private', 'The Colonel', 'The Flag'], quizFoot: 'Answer below. We reveal it tomorrow!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *B*: the Private!', ansWhy: 'The Spy beats every officer, but a humble Private takes it down.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'A Flag can capture the enemy Flag.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'My secret Salpakan move is *______*.', fbFoot: 'Spill it in the comments 👇',
            guessLabel: 'GUESS THE BOARD', guessHead: 'Which board is *this*?', guessFoot: 'First right answer gets 100 gems!',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'Which board do we make *next*?', reactOpts: ['❤️ A beach board', '😂 A jungle board', '😮 A space board'],
            rateLabel: 'RATE IT', rateHead: 'Rate the new *Volcano* board', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'Salpakan is *harder* than chess.', htFoot: 'Agree or disagree? Fight in the comments 👇',
            tagHead: 'Tag the friend who *always* bluffs', tagSub: 'Then challenge them to a match 🎮',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this* moment!', capFoot: 'Best caption wins 200 gems 👇',
            amaLabel: 'ASK THE DEVS', amaHead: 'Ask the *devs* anything', amaBubble: 'How we make boards, what is next, anything! We answer them all on Friday.', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'GG, *Migs T.*!', soText: 'For 100 wins without losing his Flag once.',
            qdQuote: 'All warfare is based on *deception*.', qdAuthor: 'Sun Tzu',
            memeTop: 'When your Private', memeBottom: 'takes out their *Spy*',
            chLabel: 'WEEKLY CHALLENGE', chHead: 'The *no-General* challenge', chRules: ['Win a match without your General', 'Screenshot the win', 'Tag us to win gems'], chTag: '#NoGeneralChallenge',
        },
        johntugare: {
            s3Label: 'BY THE NUMBERS', s3Head: 'Built, *not* just talked about', stats3: ['*13+* — years building for the web', '*11* — certifications', '*60+* — farm tools on anee.io'],
            barLabel: 'WHAT AI SAVES', barHead: 'Hours saved *every week*', barData: [['Replying to leads', 12], ['Data entry', 9], ['Reports', 6], ['Scheduling', 4]], barSuffix: ' h', barSource: 'Illustration only',
            colLabel: 'RESULTS', colHead: 'Leads answered *faster*', colData: [['Before', 180], ['Week 1', 45], ['Week 2', 12], ['Week 4', 2]], colSuffix: ' min', colSource: 'Illustration only',
            lineLabel: 'GROWTH', lineHead: 'Visits from *AI answers*', lineData: [['Jan', 40], ['Feb', 44], ['Mar', 62], ['Apr', 79], ['May', 88]], lineSource: 'Illustration only',
            areaLabel: 'TREND', areaHead: 'AI adoption is *climbing*', areaData: [['2022', 12], ['2023', 25], ['2024', 41], ['2025', 58]], areaSuffix: '%', areaSource: 'Small businesses using AI (illustration)',
            donutLabel: 'WHERE TIME GOES', donutHead: 'Where a small team\'s *week* goes', donutData: [['Repeat tasks', 40], ['Customers', 30], ['Growth work', 20], ['Admin', 10]],
            pieLabel: 'MY WEEK', pieHead: 'Where my *week* goes', pieData: [['Building AI', 40], ['SEO and GEO', 35], ['Teaching', 25]],
            progLabel: 'A TYPICAL BUILD', progHead: 'Your AI agent, *week by week*', progData: [['Discovery', 100], ['First pilot', 75], ['Team training', 40], ['Scale up', 15]],
            gaugeLabel: 'A GOOD TARGET', gaugeHead: 'Questions answered *automatically*', gaugeValue: 80, gaugeText: 'of common questions handled by AI',
            picLabel: 'THE GOAL', picHead: 'Answer *8 in 10* questions before they reach you', picValue: 8, picText: '8 in 10 questions',
            funLabel: 'THE SALES FUNNEL', funHead: 'Where leads *slip* away', funData: [['visitors', 5000], ['inquiries', 400], ['calls booked', 90], ['clients', 30]],
            vennLabel: 'MY SWEET SPOT', vennHead: 'Where I *help* most', vennData: ['AI', 'SEO & GEO', 'Web'], vennCentre: 'John',
            prLabel: 'POLL RESULTS', prHead: 'Where do buyers *find* you?', prData: [['Google search', 58], ['AI answers', 42]], prVotes: '860 votes · Thank you!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'Replies in *seconds*, not hours', vsData: [['With an AI agent', 1], ['Without', 180]], vsSuffix: ' min', vsSub: 'Average time to reply to a lead',
            yrLabel: 'YEAR IN REVIEW', yrHead: '2026 in *numbers*', yrStats: ['*60+* — farm tools on anee.io', '*229* — pests and diseases', '*11* — certifications', '*13+* — years on the web'],
            cmpLabel: 'COMPARE', cmpHead: 'Custom AI vs *off-the-shelf*', cmpRows: [['', 'Custom', 'Generic'], ['Knows your business', '✓', '✕'], ['Your own data', '✓', '✕'], ['Fits your tools', '✓', '✕'], ['Quick to try', '✓', '✓']],
            lbLabel: 'WHERE AI HELPS', lbHead: 'Top time savers for *small teams*', lbRows: [['#', 'Task', 'Hours / wk'], ['1', 'Lead replies', '12'], ['2', 'Data entry', '9'], ['3', 'Reports', '6'], ['4', 'Scheduling', '4']],
            kpiLabel: 'EXAMPLE', kpiNumber: '2.2x', kpiChange: '▲ 120% clicks', kpiCaption: 'illustration: clicks after fixing titles and schema', kpiData: [['Jan', 40], ['Feb', 44], ['Mar', 62], ['Apr', 79], ['May', 88]],
            ftLabel: 'THE GOAL', ftHead: 'Lead replies, *before and after*', ftFrom: '3 hrs', ftFromLabel: 'to reply before', ftTo: '30 sec', ftToLabel: 'with the AI agent',
            totLabel: 'THIS OR THAT', totHead: 'How do you *work*?', totA: ['📞', 'Calls'], totB: ['💬', 'Chat'], totFoot: 'Tell me in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Answer every lead yourself', wyrB: 'Let AI answer, you close', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'AI QUIZ', quizQ: 'What makes an AI agent *useful*?', quizOpts: ['A bigger model', 'Your own data', 'More prompts', 'A nicer logo'], quizFoot: 'Answer below. I reveal it tomorrow!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *B*: your own data!', ansWhy: 'An AI that reads your prices, policies and FAQs gives answers your customers can trust.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'AI is only worth it for big companies.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'I would hand *______* to AI tomorrow.', fbFoot: 'Tell me in the comments 👇',
            guessLabel: 'GUESS', guessHead: 'Human or *AI* reply?', guessFoot: 'Guess in the comments 👇',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'What should I *build* next?', reactOpts: ['❤️ An AI for bookings', '😂 An AI for invoices', '😮 An AI for social posts'],
            rateLabel: 'RATE IT', rateHead: 'How *ready* is your business for AI?', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'Most businesses don\'t need *more* content. They need *clearer* answers.', htFoot: 'Agree or disagree? Tell me why 👇',
            tagHead: 'Tag a business owner who *needs* this', tagSub: 'They will thank you later 🤝',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this*!', capFoot: 'Best caption gets a shout-out 👇',
            amaLabel: 'ASK ME ANYTHING', amaHead: 'Ask me anything about *AI search*', amaBubble: 'SEO, GEO, AI agents, where to start. I answer them all on Friday!', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Thank you, *HackTheNorth.PH*!', soText: 'For the stage at TCON4 back in 2018.',
            qdQuote: 'The best way to predict the future is to *invent* it.', qdAuthor: 'Alan Kay',
            memeTop: 'When the AI answers', memeBottom: 'the lead *before you wake up*',
            chLabel: '7-DAY CHALLENGE', chHead: 'The *one task* AI challenge', chRules: ['Pick one task you repeat daily', 'Hand it to an AI for 7 days', 'Count the hours you saved'], chTag: '#OneTaskAI',
        },
        fridaytech: {
            s3Label: 'BY THE NUMBERS', s3Head: 'The tambayan in *numbers*', stats3: ['*52* — Fridays a year', '*1* — kape per episode, at least', '*0* — jargon allowed'],
            barLabel: 'LISTENER POLL', barHead: 'What you want us to *talk* about', barData: [['AI tools', 46], ['Phones & gadgets', 28], ['Online safety', 16], ['Coding', 10]], barSuffix: '%', barSource: 'Sample poll (put in your own)',
            colLabel: 'SCREEN TIME', colHead: 'Hours on the phone, *per day*', colData: [['Mon', 5], ['Tue', 6], ['Wed', 5], ['Thu', 7], ['Fri', 9]], colSuffix: ' h', colSource: 'One listener\'s week (illustration)',
            lineLabel: 'GROWTH', lineHead: 'The tambayan keeps *growing*', lineData: [['Ep 1', 20], ['Ep 10', 85], ['Ep 20', 160], ['Ep 30', 240], ['Ep 40', 410]], lineSource: 'Live viewers per episode (illustration)',
            areaLabel: 'FRIDAY NIGHTS', areaHead: 'When the tambayan is *busiest*', areaData: [['6 PM', 20], ['8 PM', 75], ['10 PM', 60], ['12 AM', 15]], areaSuffix: '%', areaSource: 'Share of Friday listeners (illustration)',
            donutLabel: 'YOUR PHONE', donutHead: 'Where your *storage* goes', donutData: [['Photos & videos', 45], ['Apps', 30], ['Chats', 15], ['Other', 10]],
            pieLabel: 'THE TAMBAYAN', pieHead: 'Who hangs out *here*', pieData: [['Students', 35], ['Working pros', 40], ['Business owners', 25]],
            progLabel: 'THIS SEASON', progHead: 'Episodes *in the works*', progData: [['AI at work', 100], ['Phone care', 70], ['Online safety', 40], ['Coding 101', 15]],
            gaugeLabel: 'PHONE HEALTH', gaugeHead: 'Your battery\'s *health*', gaugeValue: 86, gaugeText: 'of its capacity when new',
            picLabel: 'LISTENER POLL', picHead: '*7 in 10* of you asked about AI this month', picValue: 7, picText: '7 in 10 listeners',
            funLabel: 'FROM SCROLL TO FRIDAY', funHead: 'How people *find* the tambayan', funData: [['saw a clip', 5000], ['watched an episode', 900], ['followed the page', 300], ['join every Friday', 80]],
            vennLabel: 'OUR SWEET SPOT', vennHead: 'What we *talk* about', vennData: ['AI', 'Gadgets', 'Building online'], vennCentre: 'FTT',
            prLabel: 'POLL RESULTS', prHead: 'Android or *iPhone*?', prData: [['Android', 61], ['iPhone', 39]], prVotes: '540 votes · Salamat!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'A long email, *with AI* or by hand', vsData: [['AI draft, then you edit', 5], ['From scratch', 20]], vsSuffix: ' min', vsSub: 'Time to write a long email (illustration)',
            yrLabel: 'YEAR IN REVIEW', yrHead: 'The tambayan *this year*', yrStats: ['*52* — Fridays', '*40+* — tools tried', '*300+* — questions answered', '*Countless* — cups of kape'],
            cmpLabel: 'COMPARE', cmpHead: 'Free vs *paid* AI apps', cmpRows: [['', 'Free', 'Paid'], ['Good for everyday', '✓', '✓'], ['Longer chats', '✕', '✓'], ['Newest features', '✕', '✓'], ['Costs nothing', '✓', '✕']],
            lbLabel: 'TOP ASKED', lbHead: 'Your top *tech questions*', lbRows: [['#', 'Question', 'Asks'], ['1', 'Which AI app?', '48'], ['2', 'Slow phone fix', '36'], ['3', 'Is it a scam?', '29'], ['4', 'Learn to code', '21']],
            kpiLabel: 'THE TAMBAYAN', kpiNumber: '2x', kpiChange: '▲ 100% live viewers', kpiCaption: 'more live viewers since we went weekly', kpiData: [['Jan', 40], ['Feb', 52], ['Mar', 61], ['Apr', 70], ['May', 80]],
            ftLabel: 'PHONE CLEAN-UP', ftHead: 'Phone speed, *before and after*', ftFrom: '8 sec', ftFromLabel: 'to open the camera', ftTo: '2 sec', ftToLabel: 'after a clean-up',
            totLabel: 'THIS OR THAT', totHead: 'Which side *ka*?', totA: ['🎧', 'Podcast'], totB: ['📺', 'Video'], totFoot: 'Sagot sa comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'No Wi-Fi for a week', wyrB: 'No phone for a day', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'TECH QUIZ', quizQ: 'What does *Wi-Fi* stand for?', quizOpts: ['Wireless Fidelity', 'Wide Fiber', 'Nothing at all', 'Wireless File'], quizFoot: 'Answer below. Reveal on Friday!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *C*: nothing at all!', ansWhy: 'Wi-Fi is a brand name made up for the tech. "Wireless Fidelity" came later, as a tagline.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'Incognito mode hides what you do from your internet provider.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'The app I can\'t live without: *______*.', fbFoot: 'Sagot sa comments 👇',
            guessLabel: 'GUESS', guessHead: 'Real photo or *AI*?', guessFoot: 'Guess in the comments 👇',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'Next Friday, we *talk* about...', reactOpts: ['❤️ AI tools for work', '😂 Phone hacks', '😮 Online scams'],
            rateLabel: 'RATE IT', rateHead: 'How *techie* are you, 1 to 10?', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'You don\'t need a *new* phone. You need a *clean-up*.', htFoot: 'Agree or disagree? Tell us why 👇',
            tagHead: 'Tag the friend who *always* asks you to fix their phone', tagSub: 'Invite them to the tambayan ☕',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this*!', capFoot: 'Best caption gets a shout-out on Friday 👇',
            amaLabel: 'ASK US ANYTHING', amaHead: 'Ask us anything about *tech*', amaBubble: 'AI, apps, gadgets, coding. We answer them live on Friday!', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Salamat, *Bea*!', soText: 'For the best question of the week.',
            qdQuote: 'The best way to predict the future is to *invent* it.', qdAuthor: 'Alan Kay',
            memeTop: 'When the tito asks', memeBottom: 'how to take a *screenshot*',
            chLabel: '7-DAY CHALLENGE', chHead: 'The *phone clean-up* challenge', chRules: ['Delete 10 apps you never use', 'Back up your photos', 'Turn on two-factor login'], chTag: '#TambayanChallenge',
        },
        touristguide: {
            s3Label: 'BY THE NUMBERS', s3Head: 'The Philippines in *numbers*', stats3: ['*7,641* — islands', '*3* — main island groups', '*2* — official languages'],
            barLabel: 'READER POLL', barHead: 'What you want to *see* first', barData: [['Beaches', 44], ['Food', 26], ['Festivals', 18], ['Mountains', 12]], barSuffix: '%', barSource: 'Sample poll (put in your own)',
            colLabel: 'TRIP PLAN', colHead: 'Days on each island, *one trip*', colData: [['Manila', 1], ['Cebu', 2], ['Bohol', 3], ['Siargao', 4], ['Palawan', 4]], colSuffix: ' days', colSource: 'A sample two-week route (illustration)',
            lineLabel: 'GROWTH', lineHead: 'Our guides keep *growing*', lineData: [['Jan', 20], ['Mar', 45], ['May', 80], ['Jul', 120], ['Sep', 170]], lineSource: 'Guides on the site (illustration)',
            areaLabel: 'TRAVEL SEASON', areaHead: 'When the *beaches* are busiest', areaData: [['Jan', 60], ['Apr', 85], ['Jul', 35], ['Oct', 40]], areaSuffix: '%', areaSource: 'Share of rooms booked (illustration)',
            donutLabel: 'YOUR BUDGET', donutHead: 'One *sample* trip budget', donutData: [['Rooms', 40], ['Transport', 30], ['Food', 20], ['Tours', 10]],
            pieLabel: 'YOUR TWO WEEKS', pieHead: 'One way to *split* your trip', pieData: [['Islands & beaches', 50], ['Mountains', 30], ['Cities', 20]],
            progLabel: 'COMING UP', progHead: 'Guides *in the works*', progData: [['Siargao', 100], ['Bohol', 70], ['Batanes', 40], ['Camiguin', 15]],
            gaugeLabel: 'TRIP PLANNER', gaugeHead: 'Your trip, *almost* planned', gaugeValue: 80, gaugeText: 'of your days planned',
            picLabel: 'READER POLL', picHead: '*7 in 10* of you picked a beach trip first', picValue: 7, picText: '7 in 10 readers, in a sample poll',
            funLabel: 'FROM IDEA TO TRIP', funHead: 'How a trip *comes together*', funData: [['places saved', 20], ['places shortlisted', 8], ['places booked', 4], ['trip taken', 1]],
            vennLabel: 'OUR SWEET SPOT', vennHead: 'What we *write* about', vennData: ['Islands', 'Food', 'Fiestas'], vennCentre: 'PH',
            prLabel: 'POLL RESULTS', prHead: 'Beach or *mountains*?', prData: [['Beach', 64], ['Mountains', 36]], prVotes: 'Sample results · Thank you for voting!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'Manila to Cebu: *fly* or sail?', vsData: [['By plane', 1.5], ['By ferry', 22]], vsSuffix: ' h', vsSub: 'Rough travel times (illustration: check the schedules)',
            yrLabel: 'YEAR IN REVIEW', yrHead: 'Our year in the *islands*', yrStats: ['*12* — months of fiestas', '*7,641* — islands to choose from', '*3* — island groups', '*Countless* — sunsets'],
            cmpLabel: 'COMPARE', cmpHead: 'Ferry or *plane*?', cmpRows: [['', 'Ferry', 'Plane'], ['Usually cheaper', '✓', '✕'], ['Faster', '✕', '✓'], ['Sea views on the way', '✓', '✕'], ['Reaches small islands', '✓', '✕']],
            lbLabel: 'TOP ASKED', lbHead: 'Your top *travel questions*', lbRows: [['#', 'Question', 'Asks'], ['1', 'When should I go?', '48'], ['2', 'How do I island-hop?', '36'], ['3', 'What should I pack?', '29'], ['4', 'Which island first?', '21']],
            kpiLabel: 'THE GUIDE', kpiNumber: '2x', kpiChange: '▲ 100% island guides', kpiCaption: 'more island guides than last year', kpiData: [['Jan', 10], ['Feb', 12], ['Mar', 15], ['Apr', 17], ['May', 20]],
            ftLabel: 'SLOW TRAVEL', ftHead: 'Island hopping, *with a plan*', ftFrom: '3', ftFromLabel: 'islands crammed into a day', ftTo: '1', ftToLabel: 'island, enjoyed slowly',
            totLabel: 'THIS OR THAT', totHead: 'Which one are *you*?', totA: ['🏖️', 'Beach'], totB: ['⛰️', 'Mountains'], totFoot: 'Tell us in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Surf in Siargao', wyrB: 'Dive in Coron', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'TRAVEL QUIZ', quizQ: 'Where are the *Chocolate Hills*?', quizOpts: ['Palawan', 'Cebu', 'Bohol', 'Siargao'], quizFoot: 'Answer below. We reveal it on Friday!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *C*: Bohol!', ansWhy: 'Their grass turns brown in the dry season, and that is how the hills got their name.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'The Philippines has more than 7,000 islands.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'The Filipino dish I want to try first: *______*.', fbFoot: 'Tell us in the comments 👇',
            guessLabel: 'GUESS', guessHead: 'Which *island* is this?', guessFoot: 'Guess in the comments 👇',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'Our next guide is *about*...', reactOpts: ['❤️ Siargao', '😂 Batanes', '😮 Camiguin'],
            rateLabel: 'RATE IT', rateHead: 'How ready are you for *island life*, 1 to 10?', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'One island, *slowly*, beats five in a rush.', htFoot: 'Agree or disagree? Tell us why 👇',
            tagHead: 'Tag the friend who *always* plans the trip', tagSub: 'Send them our guides 🧳',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this*!', capFoot: 'Best caption gets a shout-out 👇',
            amaLabel: 'ASK US ANYTHING', amaHead: 'Ask us anything about *the Philippines*', amaBubble: 'Islands, food, fiestas, getting around. We answer in the comments!', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Thank you, *Jonas*!', soText: 'For the best travel question of the week.',
            qdQuote: 'Travel is fatal to *prejudice*, bigotry, and narrow-mindedness.', qdAuthor: 'Mark Twain',
            memeTop: 'When the boat captain says', memeBottom: '"*five more minutes*" to the island',
            chLabel: '7-DAY CHALLENGE', chHead: 'The *Filipino food* challenge', chRules: ['Try one new dish a day', 'Post a photo of it', 'Tag us so we can see it'], chTag: '#TouristGuidePH',
        },
        salpakan: {
            s3Label: 'BY THE NUMBERS', s3Head: 'The battlefield in *numbers*', stats3: ['*100,000* — flags captured', '*21* — pieces a side', '*2* — Spies to fear'],
            barLabel: 'WIN RATES', barHead: 'Which opening *wins* most', barData: [['Flag in the back', 64], ['Spy up front', 58], ['Privates wall', 52], ['General rush', 31]], barSuffix: '%', barSource: 'Ranked matches, Season 1',
            colLabel: 'SEASON 1', colHead: 'Generals *promoted* each week', colData: [['W1', 120], ['W2', 260], ['W3', 410], ['W4', 580], ['W5', 790]], colSource: 'New Five-Star Generals per week',
            lineLabel: 'GROWTH', lineHead: 'More Generals *every* week', lineData: [['W1', 3], ['W2', 6], ['W3', 9], ['W4', 13], ['W5', 18]], lineSuffix: 'k', lineSource: 'Ranked players, Season 1',
            areaLabel: 'PRIME TIME', areaHead: 'When the *battles* rage', areaData: [['6 PM', 25], ['8 PM', 60], ['10 PM', 85], ['12 AM', 40]], areaSuffix: '%', areaSource: 'Share of daily battles',
            donutLabel: 'WHO WINS?', donutHead: 'How battles are *won*', donutData: [['Flag captured', 52], ['Flag reached the end', 31], ['Surrender', 17]],
            pieLabel: 'RANKS', pieHead: 'Where players *rank*', pieData: [['Privates to Majors', 55], ['Colonels', 30], ['Generals', 15]],
            progLabel: 'SEASON 2', progHead: 'What is *coming*', progData: [['Fortress board', 90], ['New power-ups', 70], ['Clan wars', 35]],
            gaugeLabel: 'GENERALS', gaugeHead: 'Matches decided by the *Spy*', gaugeValue: 38, gaugeText: 'of matches turn on a Spy',
            picLabel: 'DID YOU KNOW?', picHead: '*6 in 10* Generals fall to a hidden *Spy*', picValue: 6, picText: '6 in 10 Generals',
            funLabel: 'A BATTLE', funHead: 'From 21 pieces to *one Flag*', funData: [['pieces', 21], ['clashes', 14], ['survivors', 8], ['Flag taken', 1]],
            vennLabel: 'A GREAT GENERAL', vennHead: 'What makes a *great* General', vennData: ['Bluffing', 'Patience', 'Memory'], vennCentre: 'Victory',
            prLabel: 'POLL RESULTS', prHead: 'Which piece is your *favourite*?', prData: [['The Spy', 57], ['The General', 43]], prVotes: '4,120 votes · Salute!',
            vsLabel: 'THE DIFFERENCE', vsHead: 'The *Spy* vs the General', vsData: [['Spy wins', 100], ['General wins', 0]], vsSuffix: '%', vsSub: 'When the Spy clashes with the General',
            yrLabel: 'SEASON 1', yrHead: 'Season 1 in *numbers*', yrStats: ['*100,000* — flags captured', '*18,000* — Generals', '*2.4M* — clashes', '*1* — champion'],
            cmpLabel: 'COMPARE', cmpHead: 'Tactics! vs the *paper* board', cmpRows: [['', 'Tactics!', 'Paper'], ['No referee', '✓', '✕'], ['Ranked seasons', '✓', '✕'], ['Power-ups', '✓', '✕'], ['Bluffing', '✓', '✓']],
            lbLabel: 'LEADERBOARD', lbHead: 'Season 1 *top* Generals', lbRows: [['#', 'General', 'Wins'], ['1', 'Paolo R.', '412'], ['2', 'Bea S.', '389'], ['3', 'Migs T.', '355'], ['4', 'Kat L.', '330']],
            kpiLabel: 'THIS SEASON', kpiNumber: '100,000', kpiChange: '▲ 42% vs last month', kpiCaption: 'flags captured and counting', kpiData: [['W1', 12], ['W2', 30], ['W3', 52], ['W4', 75], ['W5', 100]],
            ftLabel: 'YOUR RANK', ftHead: 'From rookie to *General*', ftFrom: 'Private', ftFromLabel: 'where you start', ftTo: 'General', ftToLabel: 'where you can end',
            totLabel: 'THIS OR THAT', totHead: 'Which do you *trust*?', totA: ['🕵️', 'The Spy'], totB: ['🎖️', 'The General'], totFoot: 'Tell us in the comments 👇',
            wyrLabel: 'WOULD YOU RATHER', wyrHead: 'Would you *rather*...', wyrA: 'Lose your General early', wyrB: 'Lose both your Spies', wyrFoot: 'A or B? Comment below 👇',
            quizLabel: 'TACTICAL QUIZ', quizQ: 'Who can capture the *Spy*?', quizOpts: ['The General', 'The Private', 'The Colonel', 'The Flag'], quizFoot: 'Answer below. We reveal it tomorrow!',
            ansLabel: 'THE ANSWER', ansHead: 'It\'s *B*: the Private!', ansWhy: 'The Spy beats every officer, but a humble Private takes it down.',
            tfLabel: 'TRUE OR FALSE?', tfStatement: 'The Flag can capture the enemy Flag.', tfFoot: 'Comment true or false 👇',
            fbLabel: 'FILL IN THE BLANK', fbText: 'My favourite piece is the *______*.', fbFoot: 'Tell us in the comments 👇',
            guessLabel: 'GUESS THE RANK', guessHead: 'Which rank is *hiding* here?', guessFoot: 'First right answer gets 100 gems!',
            reactLabel: 'VOTE WITH A REACT', reactHead: 'Which power-up comes *next*?', reactOpts: ['❤️ Fog of war', '😂 Decoy Flag', '😮 Double move'],
            rateLabel: 'RATE IT', rateHead: 'Rate the *Fortress* board', rateFoot: 'Drop your number in the comments 👇',
            htLabel: 'HOT TAKE', htText: 'The *Spy* is the best piece on the board.', htFoot: 'Agree or disagree? Defend your rank 👇',
            tagHead: 'Tag your *rival* General', tagSub: 'Then challenge them to a battle ⚔️',
            capLabel: 'CAPTION THIS', capHead: 'Caption *this* battle!', capFoot: 'Best caption wins 200 gems 👇',
            amaLabel: 'ASK THE DEVS', amaHead: 'Ask the *devs* anything', amaBubble: 'Season 2, new boards, balance changes: ask away! We answer them all on Friday.', amaFoot: 'Drop your question below 👇',
            soLabel: 'SHOUT-OUT', soName: 'Salute, *Paolo R.*!', soText: 'Season 1 champion and Five-Star General.',
            qdQuote: 'Appear weak when you are *strong*.', qdAuthor: 'Sun Tzu',
            memeTop: 'When your Private', memeBottom: 'takes out their *Spy*',
            chLabel: 'WEEKLY CHALLENGE', chHead: 'The *Privates only* challenge', chRules: ['Win using only Privates to attack', 'Screenshot the win', 'Tag us to win gems'], chTag: '#PrivatesOnly',
        },
    });
})();
