/*
 * DS AXIS Studio: the Post designer (Studio.D) — branded still images for
 * social media, from templates that take the company's whole look.
 *
 * A design (studio_projects.timeline when kind = design):
 *   { version, width, height, sizeKey, brandId, themeId, template,
 *     bg: { kit, fill, fill2, angle, mediaId, tint, tintAlpha, blur },
 *     layers: [ { id, type: text|shape|image|logo|card|deco, name, x, y, w, h, rot, opacity, hidden, locked, ... } ] }
 * x, y, w, h are fractions of the canvas (x, y = top-left); sizes are pixels on
 * a 1080 short side.
 *
 * Colours are brand TOKENS (primary, accent, text, card, cardText, label,
 * labelText, stroke, white, black), KIT tokens ("k.ink", "k.page", ...: the
 * company's own look, see kitOf), optionally "@alpha" (e.g. "stroke@0.7"), or
 * plain hex: switching the company re-colours, re-fonts and re-styles the
 * whole design. Texts may hold {brand}, {website} and {hashtags}.
 *
 * The brand KIT follows the theme's trivia card look (style.card), which is
 * the look of the company's own website: glass (anee.io; Friday Tech
 * Tambayan in navy and orange), pop (dragonscalegames.digital), pro (John
 * Tugare's old look), facets (John Tugare since 2026-12-24: a navy page with
 * bright faceted triangles), arcade (Salpakan Tactics!) or classic. It decides the page background (bg.kit), text and highlight
 * colours (hl "k.hl": a swoosh, a gradient or outlined gold), label, button
 * and badge chips (text kind), card panels (shape "panel"), decorations
 * (type "deco") and the logo lockup.
 *
 * Layout flows: a layer with `after: id` sits `gap` px below that layer, so a
 * longer headline pushes what follows down; a shape with `wrap: [ids]` is a
 * panel around those layers (padded by `pad`, `padTop`, `padBottom`). Moving
 * a layer by hand pins it where it is (D.pin).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const clamp = Studio.clamp;
    const C = window.STUDIO_DESIGN;
    Studio.routes = C.routes;
    const D = Studio.D = {};
    const mix = R.mix, shade = R.shade;
    /** More layer types (chart, table, list, calendar: { measure, draw }) and decoration kinds, from studio-design-blocks.js. */
    D.blocks = {};
    D.motifs = {};

    const themes = new Map(C.themes.map((t) => [Number(t.id), t]));
    const brands = new Map(C.brands.map((b) => [Number(b.id), b]));
    const photos = new Map((C.photos || []).map((m) => [Number(m.id), m]));
    const NAMED = { white: '#ffffff', black: '#000000', transparent: 'rgba(0,0,0,0)' };

    // ------------------------------------------------------------------
    // Company, theme, kit
    // ------------------------------------------------------------------

    function brandOf(doc) {
        return brands.get(Number(doc.brandId)) || null;
    }
    function themeOf(doc) {
        const b = brandOf(doc);
        return themes.get(Number(doc.themeId)) || (b && themes.get(Number(b.themeId))) || C.themes[0];
    }
    D.themeOf = themeOf;

    function luminance(hex) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return 0.5;
        const n = parseInt(m[1], 16);
        return (0.299 * ((n >> 16) & 255) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255)) / 255;
    }

    /** The company's look for whole posts, from its theme (see the header). */
    function makeKit(t) {
        const c = t.colors || {};
        const look = (t.style && t.style.card) || 'classic';
        if (look === 'glass') {
            const tint = c.stroke || '#1a2812', acc = c.accent || '#f5c518';
            return {
                look, dark: true, radius: 36, page: shade(tint, 0.85), page2: shade(tint, 0.3), angle: 160,
                ink: '#ffffff', muted: mix('#ffffff', tint, 0.3), onDark: '#ffffff', hl: acc, hlStyle: 'swoosh',
                panel: tint, panelInk: '#ffffff', panelMuted: mix('#ffffff', tint, 0.3), line: mix(tint, '#ffffff', 0.16),
                btn: acc, btnInk: '#1a1a1a', labelBg: mix(tint, '#ffffff', 0.1), labelInk: acc, labelLine: mix(tint, '#ffffff', 0.24),
                ok: '#34d399', no: '#f87171', deco: [acc, mix(c.primary || '#4a7c2a', '#ffffff', 0.25), '#ffffff'],
                series: [acc, mix(c.primary || '#4a7c2a', '#ffffff', 0.35), '#e8efe4', mix(acc, '#ff7a3d', 0.6), mix(c.primary || '#4a7c2a', '#7fd6ff', 0.6)],
                bar: mix(tint, '#ffffff', 0.34), track: mix(tint, '#ffffff', 0.12),
            };
        }
        if (look === 'pop') {
            const inkC = c.cardText || '#1d1640', pink = c.accent || '#ff4f86', violet = c.primary || '#6f4dff';
            return {
                look, dark: false, radius: 40, page: '#ffffff', page2: mix(violet, '#ffffff', 0.93), angle: 90,
                ink: inkC, muted: mix(inkC, '#ffffff', 0.2), onDark: '#ffffff', hl: pink, hlStyle: 'gradient', hlStops: [pink, violet, '#ff8a1f'],
                panel: c.card || '#ffffff', panelInk: inkC, panelMuted: mix(inkC, '#ffffff', 0.2), line: mix(violet, '#ffffff', 0.86), ledge: mix(violet, '#ffffff', 0.8),
                btn: pink, btnInk: '#ffffff', btnLedge: shade(pink, 0.84), labelBg: mix(pink, '#ffffff', 0.92), labelInk: shade(pink, 0.84), labelLine: mix(pink, '#ffffff', 0.78),
                ok: '#16c9a8', no: '#ff6b6b', deco: [pink, violet, '#ffbf2f', '#16c9a8'], dots: mix(violet, '#ffffff', 0.84), violet,
                series: [pink, violet, '#ffbf2f', '#16c9a8', '#ff8a1f'], bar: mix(violet, '#ffffff', 0.62), track: mix(violet, '#ffffff', 0.9),
            };
        }
        if (look === 'pro') {
            const inkC = c.cardText || '#141629', sun = c.primary || '#f1c40f', orange = c.accent || '#f7871d';
            return {
                look, dark: false, radius: 28, page: '#ffffff', page2: '#f3f4f9', angle: 90,
                ink: inkC, muted: mix(inkC, '#ffffff', 0.36), onDark: '#ffffff', hl: orange, hlStyle: 'gradient', hlStops: [mix(sun, orange, 0.45), orange, mix(orange, '#d9381e', 0.5)],
                panel: '#ffffff', panelInk: inkC, panelMuted: mix(inkC, '#ffffff', 0.36), line: mix(inkC, '#ffffff', 0.88),
                btn: sun, btnInk: inkC, labelBg: mix(sun, '#ffffff', 0.85), labelInk: shade(sun, 0.56), labelLine: mix(sun, '#ffffff', 0.55),
                ok: '#6b9f3d', no: '#d9480f', deco: [sun, orange, mix(sun, '#7cc04a', 0.55)], sun,
                series: [orange, sun, inkC, mix(inkC, '#ffffff', 0.55), '#6b9f3d'], bar: mix(inkC, '#ffffff', 0.84), track: '#eef0f5',
            };
        }
        if (look === 'arcade') {
            const navy = c.stroke || '#1c1832', blue = c.primary || '#3c77e5', gold = c.accent || '#ffbe1a', pink = c.label || '#fe5a94';
            return {
                look, dark: true, radius: 34, page: mix(blue, '#ffffff', 0.2), page2: shade(blue, 0.78), angle: 90,
                ink: '#ffffff', muted: '#ffffff', onDark: '#ffffff', inkStroke: navy, hl: gold, hlStyle: 'outline', hlStops: [mix(gold, '#fff3a0', 0.45), gold, mix(gold, '#f08c00', 0.5)],
                panel: c.card || '#ffffff', panelInk: c.cardText || navy, panelMuted: mix(navy, '#ffffff', 0.3), line: navy,
                btn: gold, btnInk: navy, labelBg: pink, labelInk: c.labelText || '#ffffff', labelLine: navy,
                ok: '#27c890', no: '#ff5d5d', deco: [gold, '#27c890', pink, '#ffffff'], navy, cream: mix(gold, '#ffffff', 0.86), rays: mix(blue, '#ffffff', 0.3),
                series: [gold, pink, '#27c890', blue, navy], bar: mix(blue, '#ffffff', 0.2), track: mix(navy, '#ffffff', 0.88), blue,
            };
        }
        if (look === 'facets') {
            // 2026-12-24 (John Tugare): a deep navy page with bright faceted triangles in its corners
            const sun = c.primary || '#ffd84d', pink = c.accent || '#ff7aa5', night = c.stroke || '#0e1023';
            const page = mix(night, '#2a3068', 0.5), card = c.card || '#171a37';
            const orange = mix(sun, '#e0601a', 0.55), violet = '#a597ff', green = '#a6d86e';
            return {
                look, dark: true, radius: 26, page, page2: night, angle: 135,
                ink: '#ffffff', muted: mix('#ffffff', page, 0.28), onDark: '#ffffff', hl: sun, hlStyle: 'gradient', hlStops: [sun, orange, pink],
                panel: card, panelInk: c.cardText || '#ffffff', panelMuted: mix(c.cardText || '#ffffff', card, 0.3), line: mix(card, '#ffffff', 0.14),
                btn: sun, btnInk: c.labelText || '#141629', labelBg: mix(page, '#ffffff', 0.08), labelInk: c.label || sun, labelLine: mix(page, '#ffffff', 0.2),
                ok: green, no: pink, deco: [sun, pink, violet, orange, green], sun, pink, orange, violet, green, night,
                series: [sun, pink, violet, orange, green], bar: mix(page, '#ffffff', 0.3), track: mix(page, '#ffffff', 0.1),
            };
        }
        const prim = c.primary || '#556ee6';
        const dark = luminance(prim) < 0.6;
        const txt = c.text || '#ffffff';
        return {
            look: 'classic', dark, radius: Math.round((t.radius || 24) * 1.4), page: prim, page2: c.stroke || shade(prim, 0.5), angle: 135,
            ink: dark ? txt : (c.cardText || '#111111'), muted: dark ? mix(txt, prim, 0.18) : mix(c.cardText || '#111111', '#ffffff', 0.3), onDark: '#ffffff',
            hl: c.accent || '#f1b44c', hlStyle: 'solid', panel: c.card || '#ffffff', panelInk: c.cardText || '#1f2937', panelMuted: mix(c.cardText || '#1f2937', c.card || '#ffffff', 0.32),
            line: mix(c.card || '#ffffff', c.cardText || '#1f2937', 0.14), btn: c.accent || '#f1b44c', btnInk: c.stroke || '#111111',
            labelBg: c.accent || '#f1b44c', labelInk: c.stroke || '#111111', labelLine: c.accent || '#f1b44c',
            ok: '#16a34a', no: '#dc2626', deco: [c.accent || '#f1b44c', '#ffffff'],
            series: [c.accent || '#f1b44c', prim, c.stroke || shade(prim, 0.5), mix(prim, '#ffffff', 0.5), '#16a34a'],
            bar: mix(prim, c.card || '#ffffff', 0.55), track: mix(c.cardText || '#1f2937', c.card || '#ffffff', 0.9),
        };
    }
    const kits = new Map();
    function kitOf(doc) {
        const t = themeOf(doc);
        const key = t.id + '|' + JSON.stringify(t.colors) + '|' + ((t.style && t.style.card) || '');
        if (!kits.has(key)) kits.set(key, makeKit(t));
        return kits.get(key);
    }
    D.kitOf = kitOf;
    /** The kit tokens the colour pickers offer (key, label). */
    D.KIT_TOKENS = [['k.ink', 'Brand text'], ['k.muted', 'Brand soft text'], ['k.hl', 'Brand highlight'], ['k.page', 'Brand page'], ['k.panel', 'Brand card'], ['k.btn', 'Brand button']];

    function color(doc, value) {
        if (!value) return 'rgba(0,0,0,0)';
        let key = String(value);
        let alpha = null;
        const at = key.lastIndexOf('@');
        if (at > 0) {
            alpha = Number(key.slice(at + 1));
            key = key.slice(0, at);
        }
        let c;
        if (key.indexOf('k.') === 0) {
            const k = kitOf(doc);
            c = k[key.slice(2)];
            if (Array.isArray(c)) c = c[0];
            c = c || '#ffffff';
        } else {
            const t = themeOf(doc);
            c = (t.colors && t.colors[key]) || NAMED[key] || key;
        }
        if (alpha !== null && !isNaN(alpha)) c = R.hexA(c, clamp(alpha, 0, 1));
        return c;
    }
    D.color = color;

    function family(doc, f) {
        const t = themeOf(doc);
        if (!f || f === 'body') return t.bodyFont;
        if (f === 'heading') return t.headingFont;
        return f;
    }

    function fillIn(doc, text) {
        const b = brandOf(doc);
        return String(text || '')
            .replace(/\{brand\}/g, b ? b.name : '')
            .replace(/\{website\}/g, b ? (b.website || '') : '')
            .replace(/\{hashtags\}/g, b ? (b.hashtags || '') : '');
    }

    // ------------------------------------------------------------------
    // Pictures (photos from the library, the company logo, the theme's mark)
    // ------------------------------------------------------------------

    const images = new Map();
    D.onImage = () => {};
    function picture(url) {
        if (!url) return null;
        let im = images.get(url);
        if (!im) {
            im = new Image();
            im.onload = () => D.onImage();
            im.src = url;
            images.set(url, im);
        }
        return im.complete && im.naturalWidth ? im : null;
    }
    function photoUrl(id) {
        const m = photos.get(Number(id));
        return m ? m.url : null;
    }
    /**
     * The company's logo. Without one, the theme's (made for the trivia cards)
     * only where the layer draws it white anyway; elsewhere a lockup (the
     * theme's mark and the name) or the name as a wordmark.
     */
    function logoUrl(doc, L) {
        const b = brandOf(doc);
        if (b && b.logoUrl) return b.logoUrl;
        return (L && L.white === true && themeOf(doc).logoUrl) || null;
    }
    /** The theme's logo for its trivia cards, when the theme shows one. */
    function cardLogo(doc) {
        const t = themeOf(doc);
        return t.logoUrl && t.style && t.style.showLogo ? picture(t.logoUrl) : null;
    }
    D.addPhoto = (m) => photos.set(Number(m.id), m);
    D.photos = photos;

    /** Every picture a design uses, loaded (the export waits for them). */
    D.loadAll = function (doc) {
        const urls = [];
        if (doc.bg && doc.bg.mediaId) urls.push(photoUrl(doc.bg.mediaId));
        const t = themeOf(doc);
        for (const L of doc.layers) {
            if (L.type === 'image' && L.mediaId) urls.push(photoUrl(L.mediaId));
            if (L.type === 'logo') urls.push(longLogoUrl(doc, L) || logoUrl(doc, L) || t.logoUrl);
            if (L.type === 'card' && t.style && t.style.showLogo) urls.push(t.logoUrl);
            if (L.type === 'deco') urls.push(t.logoUrl);
        }
        return Promise.all(urls.filter(Boolean).map((url) => {
            picture(url);
            const im = images.get(url);
            return im.decode ? im.decode().catch(() => null) : Promise.resolve();
        }));
    };

    D.fontsFor = function (doc) {
        const t = themeOf(doc);
        const fams = new Set([t.headingFont, t.bodyFont]);
        for (const L of doc.layers) if ((L.type === 'text') && L.font && L.font !== 'heading' && L.font !== 'body') fams.add(L.font);
        const list = [];
        fams.forEach((f) => [400, 500, 600, 700, 800, 900].forEach((w) => list.push(w + ' 40px "' + f + '"')));
        list.push('italic 600 40px "' + t.bodyFont + '"');
        return Promise.all(list.map((f) => document.fonts.load(f).catch(() => null)));
    };

    // ------------------------------------------------------------------
    // Drawing helpers
    // ------------------------------------------------------------------

    function paint(ctx, doc, spec, x, y, w, h) {
        if (spec.fill2) {
            const a = ((spec.angle === undefined ? 135 : Number(spec.angle)) * Math.PI) / 180;
            const cx = x + w / 2, cy = y + h / 2;
            const dx = Math.cos(a) * w / 2, dy = Math.sin(a) * h / 2;
            const g = ctx.createLinearGradient(cx - dx, cy - dy, cx + dx, cy + dy);
            g.addColorStop(0, color(doc, spec.fill));
            g.addColorStop(1, color(doc, spec.fill2));
            return g;
        }
        return color(doc, spec.fill);
    }

    /**
     * Where a photo goes in its box (x, y, w, h): fit 'cover' fills the box,
     * 'contain' shows the whole photo. zoom (more than 1) makes it bigger: the
     * crop (and the reel's slow push-in). panX / panY (0 to 1; the middle when
     * unset) pick which part shows: 0 the left / top edge, 1 the right / bottom
     * (the photo moved in its frame, 2026-12-09; as the video editor's clips).
     */
    function place(im, x, y, w, h, fit, zoom, panX, panY) {
        const s = (fit === 'contain' ? Math.min(w / im.naturalWidth, h / im.naturalHeight) : Math.max(w / im.naturalWidth, h / im.naturalHeight)) * (zoom > 1 ? Number(zoom) : 1);
        const dw = im.naturalWidth * s, dh = im.naturalHeight * s;
        return { x: x + (w - dw) * share(panX), y: y + (h - dh) * share(panY), w: dw, h: dh };
    }
    function share(v) {
        const n = Number(v);
        return v === undefined || v === null || v === '' || !isFinite(n) ? 0.5 : clamp(n, 0, 1);
    }
    // D.render's opts.placed while it draws: where each photo went (the designer's crop mode)
    let placed = null;
    /** S: the layer (or the background) with fit, zoom, panX, panY; id: its key in opts.placed. */
    function cover(ctx, im, x, y, w, h, S, id) {
        const p = place(im, x, y, w, h, S.fit, S.zoom, S.panX, S.panY);
        ctx.drawImage(im, p.x, p.y, p.w, p.h);
        if (placed && id) placed.set(id, { box: { x, y, w, h }, img: p, fit: S.fit, src: im, m: ctx.getTransform() });
    }
    D.place = place;
    D.share = share;

    function rotateAbout(ctx, L, x, y, w, h) {
        if (L.rot) {
            ctx.translate(x + w / 2, y + h / 2);
            ctx.rotate(L.rot * Math.PI / 180);
            ctx.translate(-(x + w / 2), -(y + h / 2));
        }
    }

    function softShadow(ctx, u, strength, col) {
        ctx.shadowColor = col || 'rgba(0,0,0,' + (0.35 * (strength || 1)) + ')';
        ctx.shadowBlur = 30 * u;
        ctx.shadowOffsetY = 10 * u;
    }

    function rr(ctx, x, y, w, h, r) {
        R.roundRect(ctx, x, y, w, h, r);
    }

    /** A faceted triangle ([[x, y] x 3]) with its light-to-deep gradient (the facets look). */
    function facet(ctx, pts, c1, c2, alpha) {
        R.facet(ctx, [pts[0][0], pts[0][1], pts[1][0], pts[1][1], pts[2][0], pts[2][1]], c1, c2, alpha);
    }

    function sparklePath(ctx, cx, cy, r) {
        ctx.beginPath();
        ctx.moveTo(cx, cy - r);
        ctx.quadraticCurveTo(cx + r * 0.16, cy - r * 0.16, cx + r, cy);
        ctx.quadraticCurveTo(cx + r * 0.16, cy + r * 0.16, cx, cy + r);
        ctx.quadraticCurveTo(cx - r * 0.16, cy + r * 0.16, cx - r, cy);
        ctx.quadraticCurveTo(cx - r * 0.16, cy - r * 0.16, cx, cy - r);
        ctx.closePath();
    }

    /** A sparkle in the kit's way (the game's have a navy outline). */
    function sparkle(ctx, k, cx, cy, r, col, u) {
        if (k.look === 'facets') {
            // the facets look's sparkle is a small bright triangle
            facet(ctx, [[cx - r * 0.9, cy + r * 0.75], [cx + r * 0.2, cy - r], [cx + r, cy + r * 0.55]], col, shade(col, 0.72), 1);
            return;
        }
        if (k.look === 'arcade') {
            ctx.fillStyle = k.navy;
            sparklePath(ctx, cx, cy, r + 4.5 * u);
            ctx.fill();
        }
        ctx.fillStyle = col;
        sparklePath(ctx, cx, cy, r);
        ctx.fill();
    }

    function fontString(doc, L, px, weight, fam) {
        const f = fam || family(doc, L.font);
        return (L.italic ? 'italic ' : '') + R.weightFor(f, weight || L.weight || 700) + ' ' + Math.max(1, Math.round(px)) + 'px "' + f + '", "Poppins", sans-serif';
    }

    // ------------------------------------------------------------------
    // Text (plain words, and the kit's chips: label, button, badge)
    // ------------------------------------------------------------------

    /** How a chip of the kit looks: font, padding, height. */
    function chipSpec(doc, L, k, size) {
        const t = themeOf(doc);
        if (L.kind === 'badge') {
            return { fam: t.headingFont, weight: 800, ls: 0, h: size * 2, lead: 0, trail: 0 };
        }
        if (L.kind === 'button') {
            const arcade = k.look === 'arcade';
            return { fam: arcade ? t.headingFont : t.bodyFont, weight: arcade ? 400 : (k.look === 'classic' ? 800 : 700), ls: 0.01, h: size * 2.4, lead: size * 1.15, trail: size * 1.15, drop: k.look === 'pop' ? size * 0.32 : arcade ? size * 0.3 : 0 };
        }
        // label
        const map = {
            glass: { fam: t.bodyFont, weight: 700, ls: 0.08, h: 2.0, lead: 0.85 + 0.42 + 0.5, trail: 0.9 },
            pop: { fam: t.bodyFont, weight: 700, ls: 0.1, h: 2.05, lead: 0.7 + 0.84 + 0.45, trail: 0.85 },
            pro: { fam: t.bodyFont, weight: 800, ls: 0.16, h: 1.4, lead: 1.1 + 0.6, trail: 0 },
            facets: { fam: t.bodyFont, weight: 700, ls: 0.2, h: 1.5, lead: 0.95 + 0.62, trail: 0 },
            arcade: { fam: t.headingFont, weight: 400, ls: 0.03, h: 2.2, lead: 0.8 + 0.85, trail: 0.85 + 0.8 },
            classic: { fam: t.headingFont, weight: 800, ls: 0.06, h: 1.9, lead: 0.8, trail: 0.8 },
        };
        const m = map[k.look] || map.classic;
        return { fam: m.fam, weight: m.weight, ls: m.ls, h: size * m.h, lead: size * m.lead, trail: size * m.trail };
    }

    /** Lines, size and box of a text layer (y: where it starts, after any flow). */
    function layoutText(ctx, doc, L, W, H, u, y) {
        const k = kitOf(doc);
        const size = (Number(L.size) || 60) * u;
        let text = fillIn(doc, L.text);
        if (L.upper || L.kind === 'label') text = text.toUpperCase();
        if (L.kind) {
            const sp = chipSpec(doc, L, k, size);
            ctx.font = fontString(doc, L, size, sp.weight, sp.fam);
            ctx.letterSpacing = (sp.ls * size).toFixed(2) + 'px';
            const tw = ctx.measureText(text.replace(/\*/g, '')).width;
            ctx.letterSpacing = '0px';
            const w = L.kind === 'badge' ? sp.h : sp.lead + tw + sp.trail;
            let x = L.x * W;
            const boxW = Math.max(w, L.w * W);
            if (L.align === 'center') x += (boxW - w) / 2;
            else if (L.align === 'right') x += boxW - w;
            return { chip: true, sp, size, text: text.replace(/\*/g, ''), tw, x, y, w, h: sp.h + (sp.drop || 0) };
        }
        ctx.font = fontString(doc, L, size);
        ctx.letterSpacing = ((Number(L.ls) || 0) * size).toFixed(2) + 'px';
        const hasBg = !!L.bg;
        const padX = hasBg ? (L.padX === undefined ? 0.7 : Number(L.padX)) * size : 0;
        const padY = hasBg ? (L.padY === undefined ? 0.4 : Number(L.padY)) * size : 0;
        let boxW = Math.max(20, L.w * W);
        let lines = R.wrap(ctx, text, Math.max(10, boxW - padX * 2));
        let x = L.x * W;
        if (L.fitW) {
            // a pill / button / label: as wide as its words (never wider than its box)
            const widest = Math.max(...lines.map((l) => l.width), 10);
            const w = Math.min(boxW, widest + padX * 2 + 2);
            if (L.align === 'center') x += (boxW - w) / 2;
            else if (L.align === 'right') x += boxW - w;
            boxW = w;
            lines = R.wrap(ctx, text, Math.max(10, boxW - padX * 2));
        }
        ctx.letterSpacing = '0px';
        const lh = size * (Number(L.lh) || 1.2);
        let h = lines.length * lh + padY * 2 - (lh - size) * 0.35;
        // anee's swoosh hangs under highlighted words: room for it under the last line
        if (String(L.hl || '') === 'k.hl' && k.hlStyle === 'swoosh' && lines.length && lines[lines.length - 1].words.some((wd) => wd.hl)) h += size * 0.16;
        return { size, lines, lh, padX, padY, x, y, w: boxW, h };
    }

    const PAGE_INK = { 'k.ink': 1, 'k.muted': 1, 'k.onDark': 1 };

    function drawText(ctx, doc, L, t, u) {
        const k = kitOf(doc);
        rotateAbout(ctx, L, t.x, t.y, t.w, t.h);
        if (t.chip) {
            drawChip(ctx, doc, L, t, k, u);
            return;
        }
        if (L.bg) {
            ctx.save();
            if (L.bgShadow) softShadow(ctx, u, 0.7);
            ctx.fillStyle = paint(ctx, doc, { fill: L.bg, fill2: L.bg2, angle: 0 }, t.x, t.y, t.w, t.h);
            rr(ctx, t.x, t.y, t.w, t.h, L.pill ? t.h / 2 : (Number(L.radius) || 0) * u);
            ctx.fill();
            ctx.restore();
        }
        ctx.font = fontString(doc, L, t.size);
        ctx.letterSpacing = ((Number(L.ls) || 0) * t.size).toFixed(2) + 'px';
        ctx.textBaseline = 'top';
        ctx.lineJoin = 'round';
        const space = ctx.measureText(' ').width;
        const colorKey = String(L.color || 'white').split('@')[0];
        // the game's words on its page: white with a thick navy outline and a drop
        const gameInk = !!k.inkStroke && PAGE_INK[colorKey] && !L.bg;
        const kitHl = String(L.hl || '') === 'k.hl';
        const hlStyle = kitHl ? k.hlStyle : 'solid';
        const stroke = L.stroke && Number(L.stroke.w) > 0;
        const base = color(doc, L.color || 'white');
        const hlSolid = color(doc, L.hl || 'accent');
        const inner = t.w - t.padX * 2;
        if (L.shadow && !gameInk) {
            ctx.shadowColor = 'rgba(0,0,0,.5)';
            ctx.shadowBlur = 18 * u;
            ctx.shadowOffsetY = 5 * u;
        }
        t.lines.forEach((line, i) => {
            let lx = t.x + t.padX + (L.align === 'center' ? (inner - line.width) / 2 : L.align === 'right' ? inner - line.width : 0);
            const ly = t.y + t.padY + i * t.lh;
            const runs = [];
            let run = null, runFill = null;
            line.words.forEach((word, wi) => {
                if (wi > 0 && !word.glue) lx += space; // "*grass*," keeps its comma close
                let fill = base;
                if (word.hl) {
                    if (!run) {
                        let end = lx + word.width;
                        for (let q = wi + 1; q < line.words.length && line.words[q].hl; q++) end += (line.words[q].glue ? 0 : space) + line.words[q].width;
                        run = { from: lx, to: end };
                        runs.push(run);
                        if (hlStyle === 'gradient') {
                            const g = ctx.createLinearGradient(lx, 0, Math.max(lx + 1, end), 0);
                            k.hlStops.forEach((s, n) => g.addColorStop(n / (k.hlStops.length - 1), s));
                            runFill = g;
                        } else if (hlStyle === 'outline') {
                            const g = ctx.createLinearGradient(0, ly + t.size * 0.1, 0, ly + t.size * 0.95);
                            k.hlStops.forEach((s, n) => g.addColorStop(n / (k.hlStops.length - 1), s));
                            runFill = g;
                        } else {
                            runFill = kitHl ? k.hl : hlSolid;
                        }
                    }
                    fill = runFill;
                } else {
                    run = null;
                }
                const outlined = gameInk || (word.hl && hlStyle === 'outline');
                if (outlined) {
                    const navy = k.navy || k.inkStroke || '#1c1832';
                    ctx.save();
                    ctx.shadowColor = 'transparent';
                    ctx.strokeStyle = navy;
                    ctx.fillStyle = navy;
                    const thin = colorKey === 'k.muted' || (L.weight || 700) < 700;
                    ctx.lineWidth = t.size * (gameInk ? (thin ? 0.11 : 0.17) : 0.13);
                    const drop = t.size * (thin ? 0.045 : 0.065);
                    ctx.strokeText(word.w, lx, ly + drop);
                    ctx.fillText(word.w, lx, ly + drop);
                    ctx.strokeText(word.w, lx, ly);
                    ctx.restore();
                } else if (stroke) {
                    ctx.lineWidth = Number(L.stroke.w) * u;
                    ctx.strokeStyle = color(doc, L.stroke.color || 'stroke');
                    ctx.strokeText(word.w, lx, ly);
                }
                ctx.fillStyle = fill;
                ctx.fillText(word.w, lx, ly);
                lx += word.width;
            });
            // anee's headline swoosh: a soft curve under the highlighted words
            if (hlStyle === 'swoosh') {
                runs.forEach((r) => {
                    const y0 = ly + t.size * 1.0;
                    ctx.save();
                    ctx.shadowColor = 'transparent';
                    ctx.strokeStyle = k.hl;
                    ctx.lineWidth = t.size * 0.075;
                    ctx.lineCap = 'round';
                    ctx.beginPath();
                    ctx.moveTo(r.from + t.size * 0.04, y0);
                    ctx.quadraticCurveTo((r.from + r.to) / 2, y0 + t.size * 0.1, r.to - t.size * 0.02, y0 - t.size * 0.05);
                    ctx.stroke();
                    ctx.restore();
                });
            }
        });
        ctx.letterSpacing = '0px';
    }

    /** The kit's label, button or badge. */
    function drawChip(ctx, doc, L, t, k, u) {
        const sp = t.sp, s = t.size, x = t.x, y = t.y, w = t.w, h = sp.h;
        const cy = y + h / 2;
        const tone = L.tone;
        ctx.save();
        ctx.textBaseline = 'middle';
        ctx.lineJoin = 'round';
        const text = (tx, ty, col, outline) => {
            ctx.font = fontString(doc, L, s, sp.weight, sp.fam);
            ctx.letterSpacing = (sp.ls * s).toFixed(2) + 'px';
            if (outline) {
                ctx.lineWidth = s * 0.2;
                ctx.strokeStyle = outline;
                ctx.strokeText(t.text, tx, ty);
            }
            ctx.fillStyle = col;
            ctx.fillText(t.text, tx, ty);
            ctx.letterSpacing = '0px';
        };
        if (L.kind === 'badge') {
            const col = tone === 'ok' ? k.ok : tone === 'no' ? k.no : null;
            ctx.textAlign = 'center';
            if (k.look === 'glass') {
                ctx.fillStyle = col ? R.hexA(col, 0.18) : mix(k.panel, '#ffffff', 0.1);
                ctx.beginPath();
                ctx.arc(x + h / 2, cy, h / 2, 0, Math.PI * 2);
                ctx.fill();
                ctx.lineWidth = 3 * u;
                ctx.strokeStyle = col || k.hl;
                ctx.stroke();
                text(x + h / 2, cy + s * 0.04, col || k.hl);
            } else if (k.look === 'pop') {
                const a = col || k.hl, b = col ? shade(col, 0.8) : k.violet;
                ctx.fillStyle = shade(b, 0.7);
                rr(ctx, x, y + h * 0.08, h, h, h * 0.3);
                ctx.fill();
                const g = ctx.createLinearGradient(x, y, x + h, y + h);
                g.addColorStop(0, a);
                g.addColorStop(1, b);
                ctx.fillStyle = g;
                rr(ctx, x, y, h, h, h * 0.3);
                ctx.fill();
                text(x + h / 2, cy + s * 0.04, '#ffffff');
            } else if (k.look === 'facets') {
                // a square cut in two facets, light over deep
                const c1 = col || k.sun, c2 = shade(c1, 0.78);
                ctx.save();
                rr(ctx, x, y, h, h, h * 0.24);
                ctx.clip();
                ctx.fillStyle = c2;
                ctx.fillRect(x, y, h, h);
                facet(ctx, [[x, y], [x + h, y], [x, y + h]], mix(c1, '#ffffff', 0.12), c1);
                ctx.restore();
                text(x + h / 2, cy + s * 0.04, k.btnInk);
            } else if (k.look === 'pro') {
                const col2 = col || k.sun;
                ctx.fillStyle = mix(col2, '#ffffff', 0.85);
                rr(ctx, x, y, h, h, h * 0.26);
                ctx.fill();
                ctx.lineWidth = 2.5 * u;
                ctx.strokeStyle = mix(col2, '#ffffff', 0.45);
                ctx.stroke();
                text(x + h / 2, cy + s * 0.04, col ? shade(col, 0.75) : k.labelInk);
            } else if (k.look === 'arcade') {
                ctx.fillStyle = k.navy;
                ctx.beginPath();
                ctx.arc(x + h / 2, cy + h * 0.07, h / 2, 0, Math.PI * 2);
                ctx.fill();
                ctx.fillStyle = col || k.btn;
                ctx.beginPath();
                ctx.arc(x + h / 2, cy, h / 2 - 1.5 * u, 0, Math.PI * 2);
                ctx.fill();
                ctx.lineWidth = 4.5 * u;
                ctx.strokeStyle = k.navy;
                ctx.stroke();
                text(x + h / 2, cy + s * 0.04, col ? '#ffffff' : k.navy, col ? k.navy : null);
            } else {
                ctx.fillStyle = col || k.btn;
                ctx.beginPath();
                ctx.arc(x + h / 2, cy, h / 2, 0, Math.PI * 2);
                ctx.fill();
                text(x + h / 2, cy + s * 0.04, col ? '#ffffff' : k.btnInk);
            }
            ctx.restore();
            return;
        }
        if (L.kind === 'button') {
            ctx.textAlign = 'center';
            const tx = x + w / 2, ty = cy + s * 0.04;
            if (k.look === 'pop') {
                ctx.fillStyle = k.btnLedge;
                rr(ctx, x, y + sp.drop, w, h, h / 2);
                ctx.fill();
                ctx.save();
                ctx.shadowColor = R.hexA(k.btn, 0.45);
                ctx.shadowBlur = 26 * u;
                ctx.shadowOffsetY = 14 * u;
                ctx.fillStyle = k.btn;
                rr(ctx, x, y, w, h, h / 2);
                ctx.fill();
                ctx.restore();
                text(tx, ty, k.btnInk);
            } else if (k.look === 'arcade') {
                ctx.fillStyle = k.navy;
                rr(ctx, x, y + sp.drop, w, h, h * 0.32);
                ctx.fill();
                const g = ctx.createLinearGradient(0, y, 0, y + h);
                g.addColorStop(0, mix(k.btn, '#fff3a0', 0.45));
                g.addColorStop(1, mix(k.btn, '#f5a000', 0.35));
                ctx.fillStyle = g;
                rr(ctx, x, y, w, h, h * 0.32);
                ctx.fill();
                ctx.lineWidth = 5 * u;
                ctx.strokeStyle = k.navy;
                ctx.stroke();
                ctx.fillStyle = 'rgba(255,255,255,.45)';
                rr(ctx, x + h * 0.3, y + h * 0.14, w - h * 0.6, h * 0.1, h * 0.05);
                ctx.fill();
                text(tx, ty, k.btnInk);
            } else if (k.look === 'facets') {
                ctx.save();
                softShadow(ctx, u, 0.7);
                const g = ctx.createLinearGradient(x, y, x + w, y + h);
                g.addColorStop(0, k.sun);
                g.addColorStop(1, k.orange);
                ctx.fillStyle = g;
                rr(ctx, x, y, w, h, h * 0.2);
                ctx.fill();
                ctx.restore();
                ctx.save();
                rr(ctx, x, y, w, h, h * 0.2);
                ctx.clip();
                facet(ctx, [[x, y], [x + Math.min(w * 0.4, h * 1.6), y], [x, y + h]], 'rgba(255,255,255,0.28)', 'rgba(255,255,255,0)');
                ctx.restore();
                text(tx, ty, k.btnInk);
            } else {
                ctx.save();
                if (k.look !== 'pro') softShadow(ctx, u, 0.6, k.look === 'glass' ? R.hexA(k.btn, 0.35) : null);
                ctx.fillStyle = k.btn;
                rr(ctx, x, y, w, h, k.look === 'glass' ? h * 0.3 : k.look === 'pro' ? h * 0.22 : h / 2);
                ctx.fill();
                ctx.restore();
                text(tx, ty, k.btnInk);
            }
            ctx.restore();
            return;
        }
        // label
        ctx.textAlign = 'left';
        if (k.look === 'glass') {
            ctx.fillStyle = R.hexA(k.labelBg, 0.92);
            rr(ctx, x, y, w, h, h / 2);
            ctx.fill();
            ctx.lineWidth = 2 * u;
            ctx.strokeStyle = k.labelLine;
            ctx.stroke();
            ctx.fillStyle = k.labelInk;
            ctx.beginPath();
            ctx.arc(x + s * 0.85 + s * 0.21, cy, s * 0.21, 0, Math.PI * 2);
            ctx.fill();
            text(x + sp.lead, cy + s * 0.04, k.labelInk);
        } else if (k.look === 'pop') {
            ctx.fillStyle = k.labelBg;
            rr(ctx, x, y, w, h, h / 2);
            ctx.fill();
            ctx.lineWidth = 3 * u;
            ctx.strokeStyle = k.labelLine;
            rr(ctx, x + 1.5 * u, y + 1.5 * u, w - 3 * u, h - 3 * u, h / 2);
            ctx.stroke();
            ctx.fillStyle = k.labelInk;
            sparklePath(ctx, x + s * 0.7 + s * 0.42, cy, s * 0.42);
            ctx.fill();
            text(x + sp.lead, cy + s * 0.04, k.labelInk);
        } else if (k.look === 'pro') {
            // L.ink: a label on a dark photo (the Post library's photo templates) takes a lighter colour
            const ink = L.ink ? color(doc, L.ink) : k.labelInk;
            ctx.fillStyle = ink;
            rr(ctx, x, cy - s * 0.07, s * 1.1, s * 0.14, s * 0.07);
            ctx.fill();
            text(x + sp.lead, cy + s * 0.04, ink);
        } else if (k.look === 'facets') {
            // a small bright triangle, then the words in the highlight colour
            const ink = L.ink ? color(doc, L.ink) : k.labelInk, m = s * 0.95;
            facet(ctx, [[x, cy - m * 0.5], [x + m * 0.92, cy], [x, cy + m * 0.5]], k.sun, k.pink);
            facet(ctx, [[x, cy - m * 0.5], [x + m * 0.92, cy], [x + m * 0.3, cy]], 'rgba(255,255,255,0.35)', 'rgba(255,255,255,0)');
            text(x + sp.lead, cy + s * 0.04, ink);
        } else if (k.look === 'arcade') {
            const tail = s * 0.8, bx = x + tail * 0.7, bw = w - tail * 1.4;
            ctx.lineWidth = 5 * u;
            ctx.strokeStyle = k.navy;
            const tailY = y + h * 0.22, tailH = h * 0.78;
            [[x, 1], [x + w, -1]].forEach(([ox, dir]) => {
                ctx.beginPath();
                ctx.moveTo(ox, tailY);
                ctx.lineTo(ox + dir * tail * 1.6, tailY);
                ctx.lineTo(ox + dir * tail * 1.6, tailY + tailH);
                ctx.lineTo(ox, tailY + tailH);
                ctx.lineTo(ox + dir * tail * 0.5, tailY + tailH / 2);
                ctx.closePath();
                ctx.fillStyle = shade(k.labelBg, 0.72);
                ctx.fill();
                ctx.stroke();
            });
            const g = ctx.createLinearGradient(0, y, 0, y + h);
            g.addColorStop(0, mix(k.labelBg, '#ffffff', 0.18));
            g.addColorStop(1, shade(k.labelBg, 0.9));
            ctx.fillStyle = g;
            rr(ctx, bx, y, bw, h, h * 0.16);
            ctx.fill();
            ctx.stroke();
            ctx.fillStyle = 'rgba(255,255,255,.35)';
            rr(ctx, bx + h * 0.2, y + h * 0.13, bw - h * 0.4, h * 0.08, h * 0.04);
            ctx.fill();
            text(x + sp.lead, cy + s * 0.04, k.labelInk, k.navy);
        } else {
            ctx.fillStyle = k.labelBg;
            rr(ctx, x, y, w, h, h / 2);
            ctx.fill();
            text(x + sp.lead, cy + s * 0.04, k.labelInk);
        }
        ctx.restore();
    }

    // ------------------------------------------------------------------
    // Shapes, panels, photos, logo, decorations, theme cards
    // ------------------------------------------------------------------

    /**
     * A speech bubble (2026-12-09): a rounded box with a tail, one path drawn
     * clockwise (so a fill, an outline and a shadow are one shape). tail: the
     * side and the place on it: bl, bc, br (bottom), tl, tc, tr (top), lt, lc,
     * lb (left), rt, rc, rb (right), or 'none'; the tail points out of the box,
     * leaning toward its corner. tailLen and radius: px on 1080.
     */
    const BUBBLE_TAILS = [['bl', 'Bottom left'], ['bc', 'Bottom middle'], ['br', 'Bottom right'], ['tl', 'Top left'], ['tc', 'Top middle'], ['tr', 'Top right'], ['lt', 'Left, high'], ['lc', 'Left, middle'], ['lb', 'Left, low'], ['rt', 'Right, high'], ['rc', 'Right, middle'], ['rb', 'Right, low'], ['none', 'No tail']];
    D.BUBBLE_TAILS = BUBBLE_TAILS;
    function bubblePath(ctx, L, x, y, w, h, u) {
        const r = Math.max(0, Math.min((L.radius === undefined ? 40 : Number(L.radius)) * u, w / 2, h / 2));
        const t = String(L.tail === undefined || L.tail === '' ? 'bl' : L.tail);
        const len = Math.max(0, (L.tailLen === undefined ? 44 : Number(L.tailLen)) * u);
        const side = t === 'none' || len <= 0 ? '' : t.charAt(0);
        const at = t.charAt(1) || 'c';
        const across = side === 'b' || side === 't';
        const edge = across ? w : h;
        const bw = Math.max(0, Math.min(Math.max(30 * u, len * 0.85), (edge - 2 * r) * 0.7));
        const frac = { l: 0.24, t: 0.3, c: 0.5, r: 0.76, b: 0.7 }[at] || 0.5;
        const lean = (at === 'l' || at === 't' ? -1 : at === 'r' || at === 'b' ? 1 : 0) * bw * 0.55;
        const mid = (across ? x : y) + clamp(edge * frac, r + bw / 2, edge - r - bw / 2);
        ctx.moveTo(x + r, y);
        if (side === 't') {
            ctx.lineTo(mid - bw / 2, y);
            ctx.lineTo(mid + lean, y - len);
            ctx.lineTo(mid + bw / 2, y);
        }
        ctx.lineTo(x + w - r, y);
        ctx.arcTo(x + w, y, x + w, y + r, r);
        if (side === 'r') {
            ctx.lineTo(x + w, mid - bw / 2);
            ctx.lineTo(x + w + len, mid + lean);
            ctx.lineTo(x + w, mid + bw / 2);
        }
        ctx.lineTo(x + w, y + h - r);
        ctx.arcTo(x + w, y + h, x + w - r, y + h, r);
        if (side === 'b') {
            ctx.lineTo(mid + bw / 2, y + h);
            ctx.lineTo(mid + lean, y + h + len);
            ctx.lineTo(mid - bw / 2, y + h);
        }
        ctx.lineTo(x + r, y + h);
        ctx.arcTo(x, y + h, x, y + h - r, r);
        if (side === 'l') {
            ctx.lineTo(x, mid + bw / 2);
            ctx.lineTo(x - len, mid + lean);
            ctx.lineTo(x, mid - bw / 2);
        }
        ctx.lineTo(x, y + r);
        ctx.arcTo(x, y, x + r, y, r);
        ctx.closePath();
    }

    function shapePath(ctx, L, x, y, w, h, u) {
        ctx.beginPath();
        const s = L.shape || 'rect';
        if (s === 'bubble') {
            bubblePath(ctx, L, x, y, w, h, u);
        } else if (s === 'ellipse' || s === 'ring') {
            ctx.ellipse(x + w / 2, y + h / 2, Math.abs(w / 2), Math.abs(h / 2), 0, 0, Math.PI * 2);
        } else if (s === 'pill') {
            rr(ctx, x, y, w, h, Math.min(w, h) / 2);
        } else if (s === 'triangle') {
            ctx.moveTo(x + w / 2, y);
            ctx.lineTo(x + w, y + h);
            ctx.lineTo(x, y + h);
            ctx.closePath();
        } else if (s === 'sparkle') {
            sparklePath(ctx, x + w / 2, y + h / 2, Math.min(w, h) / 2);
        } else if (s === 'arrow') {
            const sh = h * 0.42, head = Math.min(w * 0.45, h * 0.95);
            ctx.moveTo(x, y + (h - sh) / 2);
            ctx.lineTo(x + w - head, y + (h - sh) / 2);
            ctx.lineTo(x + w - head, y);
            ctx.lineTo(x + w, y + h / 2);
            ctx.lineTo(x + w - head, y + h);
            ctx.lineTo(x + w - head, y + (h + sh) / 2);
            ctx.lineTo(x, y + (h + sh) / 2);
            ctx.closePath();
        } else if (s === 'heart') {
            ctx.moveTo(x + w / 2, y + h * 0.28);
            ctx.bezierCurveTo(x + w * 0.5, y, x, y, x, y + h * 0.32);
            ctx.bezierCurveTo(x, y + h * 0.6, x + w * 0.3, y + h * 0.78, x + w / 2, y + h);
            ctx.bezierCurveTo(x + w * 0.7, y + h * 0.78, x + w, y + h * 0.6, x + w, y + h * 0.32);
            ctx.bezierCurveTo(x + w, y, x + w * 0.5, y, x + w / 2, y + h * 0.28);
            ctx.closePath();
        } else if (s === 'ticket') {
            // a ticket or voucher: round corners, a notch in each side
            const r = Math.min(Number(L.radius) * u || h * 0.12, h / 2), n = h * 0.13;
            ctx.moveTo(x + r, y);
            ctx.lineTo(x + w - r, y);
            ctx.arcTo(x + w, y, x + w, y + r, r);
            ctx.lineTo(x + w, y + h / 2 - n);
            ctx.arc(x + w, y + h / 2, n, -Math.PI / 2, Math.PI / 2, true);
            ctx.lineTo(x + w, y + h - r);
            ctx.arcTo(x + w, y + h, x + w - r, y + h, r);
            ctx.lineTo(x + r, y + h);
            ctx.arcTo(x, y + h, x, y + h - r, r);
            ctx.lineTo(x, y + h / 2 + n);
            ctx.arc(x, y + h / 2, n, Math.PI / 2, -Math.PI / 2, true);
            ctx.lineTo(x, y + r);
            ctx.arcTo(x, y, x + r, y, r);
            ctx.closePath();
        } else if (s === 'blob') {
            // a soft, hand-made blob (the same one every time for this layer)
            let seed = 0;
            for (const ch of String(L.id || 'blob')) seed = (seed * 31 + ch.charCodeAt(0)) >>> 0;
            const pts = [];
            for (let i = 0; i < 8; i++) {
                seed = (seed * 1664525 + 1013904223) >>> 0;
                const r = 0.82 + (seed / 4294967296) * 0.18, a = (i / 8) * Math.PI * 2;
                pts.push([x + w / 2 + Math.cos(a) * w / 2 * r, y + h / 2 + Math.sin(a) * h / 2 * r]);
            }
            const mid = (p, q) => [(p[0] + q[0]) / 2, (p[1] + q[1]) / 2];
            const m0 = mid(pts[7], pts[0]);
            ctx.moveTo(m0[0], m0[1]);
            pts.forEach((p, i) => {
                const m = mid(p, pts[(i + 1) % 8]);
                ctx.quadraticCurveTo(p[0], p[1], m[0], m[1]);
            });
            ctx.closePath();
        } else if (s === 'star' || s === 'burst') {
            const n = s === 'star' ? 5 : 14;
            const inner = s === 'star' ? 0.45 : 0.78;
            for (let i = 0; i < n * 2; i++) {
                const r = i % 2 === 0 ? 1 : inner;
                const a = -Math.PI / 2 + (i * Math.PI) / n;
                const px = x + w / 2 + Math.cos(a) * (w / 2) * r;
                const py = y + h / 2 + Math.sin(a) * (h / 2) * r;
                if (i === 0) ctx.moveTo(px, py);
                else ctx.lineTo(px, py);
            }
            ctx.closePath();
        } else {
            rr(ctx, x, y, w, h, (Number(L.radius) || 0) * u);
        }
    }

    /** A card panel in the kit's way: glass, a card on a ledge, a clean card, a sticker. */
    function drawPanel(ctx, doc, L, b, u) {
        const k = kitOf(doc);
        const { x, y, w, h } = b;
        const r = Math.min((L.radius !== undefined ? Number(L.radius) : k.radius) * u, Math.min(w, h) / 2);
        const accentTone = L.tone === 'hl';
        ctx.save();
        if (k.look === 'glass') {
            ctx.save();
            ctx.shadowColor = 'rgba(0,0,0,.5)';
            ctx.shadowBlur = 50 * u;
            ctx.shadowOffsetY = 22 * u;
            const g = ctx.createLinearGradient(x, y, x + w, y + h);
            g.addColorStop(0, R.hexA(accentTone ? mix(k.panel, k.hl, 0.14) : k.panel, 0.95));
            g.addColorStop(1, R.hexA(shade(k.panel, 0.4), 0.95));
            ctx.fillStyle = g;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.restore();
            ctx.save();
            rr(ctx, x, y, w, h, r);
            ctx.clip();
            const gr = ctx.createRadialGradient(x + 60 * u, y + 60 * u, 0, x + 60 * u, y + 60 * u, 300 * u);
            gr.addColorStop(0, R.hexA(k.hl, accentTone ? 0.3 : 0.18));
            gr.addColorStop(1, R.hexA(k.hl, 0));
            ctx.fillStyle = gr;
            ctx.fillRect(x, y, w, h);
            const tl = ctx.createLinearGradient(x, 0, x + w, 0);
            tl.addColorStop(0, R.hexA(k.hl, 0));
            tl.addColorStop(0.5, k.hl);
            tl.addColorStop(1, R.hexA(k.hl, 0));
            ctx.fillStyle = tl;
            ctx.fillRect(x, y, w, 4 * u);
            ctx.restore();
            ctx.lineWidth = 2 * u;
            ctx.strokeStyle = 'rgba(255,255,255,.11)';
            rr(ctx, x + u, y + u, w - 2 * u, h - 2 * u, Math.max(0, r - u));
            ctx.stroke();
        } else if (k.look === 'pop') {
            const ledge = 10 * u;
            ctx.save();
            ctx.shadowColor = 'rgba(43,26,110,.22)';
            ctx.shadowBlur = 44 * u;
            ctx.shadowOffsetY = 22 * u;
            ctx.fillStyle = accentTone ? mix(k.hl, '#ffffff', 0.7) : k.ledge;
            rr(ctx, x, y + ledge, w, h, r);
            ctx.fill();
            ctx.restore();
            ctx.fillStyle = accentTone ? mix(k.hl, '#ffffff', 0.94) : k.panel;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.lineWidth = 4 * u;
            ctx.strokeStyle = accentTone ? mix(k.hl, '#ffffff', 0.72) : k.line;
            rr(ctx, x + 2 * u, y + 2 * u, w - 4 * u, h - 4 * u, Math.max(0, r - 2 * u));
            ctx.stroke();
        } else if (k.look === 'pro') {
            ctx.save();
            ctx.shadowColor = 'rgba(20,22,41,.14)';
            ctx.shadowBlur = 50 * u;
            ctx.shadowOffsetY = 20 * u;
            ctx.fillStyle = accentTone ? mix(k.sun, '#ffffff', 0.9) : k.panel;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.restore();
            ctx.lineWidth = 2.5 * u;
            ctx.strokeStyle = accentTone ? mix(k.sun, '#ffffff', 0.5) : k.line;
            rr(ctx, x + 1.25 * u, y + 1.25 * u, w - 2.5 * u, h - 2.5 * u, Math.max(0, r - 1.25 * u));
            ctx.stroke();
        } else if (k.look === 'facets') {
            // a deep card with a thin light edge and a bright facet in its top corner
            ctx.save();
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = 48 * u;
            ctx.shadowOffsetY = 20 * u;
            const g = ctx.createLinearGradient(x, y, x + w, y + h);
            g.addColorStop(0, R.hexA(mix(k.panel, accentTone ? k.sun : '#3a4290', accentTone ? 0.14 : 0.22), 0.96));
            g.addColorStop(1, R.hexA(shade(k.panel, 0.82), 0.96));
            ctx.fillStyle = g;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.restore();
            ctx.save();
            rr(ctx, x, y, w, h, r);
            ctx.clip();
            // (a big card only: a row of a list stays plain)
            const m = h >= 220 * u && w >= 300 * u ? Math.min(110 * u, w * 0.3, h * 0.6) : 0;
            if (m) {
                facet(ctx, [[x + w, y], [x + w - m, y], [x + w, y + m]], k.sun, k.orange, 0.95);
                facet(ctx, [[x + w - m, y], [x + w - m * 0.35, y + m * 0.62], [x + w, y + m]], k.pink, shade(k.pink, 0.8), 0.9);
            } else {
                ctx.fillStyle = R.hexA(accentTone ? k.sun : k.pink, 0.9);
                ctx.fillRect(x, y, 5 * u, h);
            }
            ctx.restore();
            ctx.lineWidth = 2 * u;
            ctx.strokeStyle = accentTone ? R.hexA(k.sun, 0.55) : 'rgba(255,255,255,.12)';
            rr(ctx, x + u, y + u, w - 2 * u, h - 2 * u, Math.max(0, r - u));
            ctx.stroke();
        } else if (k.look === 'arcade') {
            const edge = 8 * u, drop = 10 * u;
            ctx.fillStyle = k.cream;
            rr(ctx, x - edge, y - edge, w + edge * 2, h + drop + edge * 2, r + edge);
            ctx.fill();
            ctx.fillStyle = k.navy;
            rr(ctx, x, y + drop, w, h, r);
            ctx.fill();
            ctx.fillStyle = accentTone ? mix(k.btn, '#ffffff', 0.78) : k.panel;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.lineWidth = 6 * u;
            ctx.strokeStyle = k.navy;
            rr(ctx, x + 3 * u, y + 3 * u, w - 6 * u, h - 6 * u, Math.max(0, r - 3 * u));
            ctx.stroke();
        } else {
            ctx.save();
            softShadow(ctx, u, 0.6);
            ctx.fillStyle = accentTone ? mix(k.hl, '#ffffff', 0.85) : k.panel;
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.restore();
        }
        ctx.restore();
    }

    function drawShape(ctx, doc, L, b, u) {
        const { x, y, w, h } = b;
        rotateAbout(ctx, L, x, y, w, h);
        if (L.shape === 'panel') {
            drawPanel(ctx, doc, L, b, u);
            return;
        }
        if (L.shape === 'line') {
            ctx.strokeStyle = color(doc, L.fill);
            ctx.lineWidth = Math.max(1, h);
            ctx.lineCap = 'round';
            if (L.dash) ctx.setLineDash([h * 1.4, h * 2.2]);
            ctx.beginPath();
            ctx.moveTo(x + h / 2, y + h / 2);
            ctx.lineTo(x + w - h / 2, y + h / 2);
            ctx.stroke();
            ctx.setLineDash([]);
            return;
        }
        const k = kitOf(doc);
        if (L.kitOutline && k.look === 'arcade') {
            // the game's outlined shapes sit on a navy block
            ctx.save();
            ctx.translate(0, 9 * u);
            shapePath(ctx, L, x, y, w, h, u);
            ctx.fillStyle = k.navy;
            ctx.fill();
            ctx.lineWidth = 6 * u;
            ctx.strokeStyle = k.navy;
            ctx.stroke();
            ctx.restore();
        }
        shapePath(ctx, L, x, y, w, h, u);
        if (L.shape === 'ring') {
            ctx.lineWidth = Math.max(2, (Number(L.stroke && L.stroke.w) || 14) * u);
            ctx.strokeStyle = color(doc, L.fill);
            ctx.stroke();
            return;
        }
        ctx.save();
        if (L.shadow) softShadow(ctx, u);
        ctx.fillStyle = paint(ctx, doc, L, x, y, w, h);
        ctx.fill();
        ctx.restore();
        if (L.kitOutline && k.look === 'arcade') {
            ctx.lineWidth = 6 * u;
            ctx.strokeStyle = k.navy;
            ctx.stroke();
        } else if (L.stroke && Number(L.stroke.w) > 0) {
            ctx.lineWidth = Number(L.stroke.w) * u;
            ctx.strokeStyle = color(doc, L.stroke.color || 'white');
            ctx.stroke();
        }
    }

    /** The photo (or its empty place) inside a rounded box. */
    function photoIn(ctx, doc, L, im, x, y, w, h, r, editing, k, path) {
        ctx.save();
        ctx.beginPath();
        if (path) path();
        else rr(ctx, x, y, w, h, r);
        ctx.clip();
        if (im) cover(ctx, im, x, y, w, h, L, L.id);
        else {
            ctx.fillStyle = k.dark ? mix(k.page, '#ffffff', 0.1) : mix(k.page, '#000000', 0.07);
            ctx.fillRect(x, y, w, h);
            if (editing) {
                ctx.fillStyle = k.dark ? 'rgba(255,255,255,.85)' : R.hexA(k.ink, 0.5);
                ctx.font = '600 ' + Math.round(Math.max(14, Math.min(w, h) * 0.07)) + 'px Poppins, sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(L.mediaId ? 'Loading…' : '＋ Photo', x + w / 2, y + h / 2);
            }
        }
        ctx.restore();
    }

    /** A photo in a phone, a browser window or a polaroid (the box is the whole frame). */
    function drawDevice(ctx, doc, L, b, u, editing, im, k) {
        const { x, y, w, h } = b;
        const arcade = k.look === 'arcade';
        const lift = () => {
            if (arcade) return;
            ctx.shadowColor = k.dark ? 'rgba(0,0,0,.55)' : 'rgba(20,22,41,.22)';
            ctx.shadowBlur = 50 * u;
            ctx.shadowOffsetY = 22 * u;
        };
        ctx.save();
        if (L.frame === 'phone') {
            const t = Math.max(8 * u, Math.min(w, h) * 0.045), r0 = Math.min(w * 0.17, h * 0.09);
            ctx.save();
            if (arcade) {
                ctx.fillStyle = k.navy;
                rr(ctx, x, y + 12 * u, w, h, r0);
                ctx.fill();
            }
            lift();
            ctx.fillStyle = '#101216';
            rr(ctx, x, y, w, h, r0);
            ctx.fill();
            ctx.restore();
            ctx.lineWidth = (arcade ? 6 : 3) * u;
            ctx.strokeStyle = arcade ? k.navy : 'rgba(255,255,255,.18)';
            rr(ctx, x + ctx.lineWidth / 2, y + ctx.lineWidth / 2, w - ctx.lineWidth, h - ctx.lineWidth, r0);
            ctx.stroke();
            photoIn(ctx, doc, L, im, x + t, y + t, w - t * 2, h - t * 2, Math.max(0, r0 - t), editing, k);
            ctx.fillStyle = '#101216';
            rr(ctx, x + w / 2 - w * 0.13, y + t * 1.45, w * 0.26, t * 1.15, t * 0.58);
            ctx.fill();
        } else if (L.frame === 'browser') {
            const bar = Math.max(40 * u, Math.min(w, h) * 0.085), r = Math.min(k.radius * u, 26 * u);
            ctx.save();
            if (arcade) {
                ctx.fillStyle = k.navy;
                rr(ctx, x, y + 12 * u, w, h, r);
                ctx.fill();
            }
            lift();
            ctx.fillStyle = k.dark ? mix(k.panel, '#ffffff', 0.1) : '#f2f3f7';
            rr(ctx, x, y, w, h, r);
            ctx.fill();
            ctx.restore();
            ['#ff5f57', '#febc2e', '#28c840'].forEach((c, i) => {
                ctx.fillStyle = c;
                ctx.beginPath();
                ctx.arc(x + bar * 0.55 + i * bar * 0.42, y + bar / 2, bar * 0.12, 0, Math.PI * 2);
                ctx.fill();
            });
            const px = x + bar * 1.85, pw = w - bar * 1.85 - bar * 0.45, ph = bar * 0.54, py = y + (bar - ph) / 2;
            ctx.fillStyle = k.dark ? shade(k.panel, 0.55) : '#ffffff';
            rr(ctx, px, py, pw, ph, ph / 2);
            ctx.fill();
            ctx.fillStyle = k.dark ? 'rgba(255,255,255,.7)' : mix(k.panelInk, '#ffffff', 0.4);
            ctx.font = '600 ' + Math.round(bar * 0.3) + 'px "' + family(doc, 'body') + '", Poppins, sans-serif';
            ctx.textBaseline = 'middle';
            ctx.textAlign = 'left';
            ctx.fillText(fillIn(doc, L.url || '{website}') || 'www', px + ph * 0.6, py + ph / 2 + bar * 0.01);
            photoIn(ctx, doc, L, im, x, y + bar, w, h - bar, 0, editing, k, () => {
                ctx.moveTo(x, y + bar);
                ctx.lineTo(x + w, y + bar);
                ctx.lineTo(x + w, y + h - r);
                ctx.arcTo(x + w, y + h, x + w - r, y + h, r);
                ctx.lineTo(x + r, y + h);
                ctx.arcTo(x, y + h, x, y + h - r, r);
                ctx.closePath();
            });
            ctx.lineWidth = (arcade ? 6 : 2) * u;
            ctx.strokeStyle = arcade ? k.navy : k.dark ? 'rgba(255,255,255,.14)' : k.line;
            rr(ctx, x + ctx.lineWidth / 2, y + ctx.lineWidth / 2, w - ctx.lineWidth, h - ctx.lineWidth, r);
            ctx.stroke();
        } else {
            // polaroid: a white print with a wide bottom and a hand-written caption
            const p = Math.min(w, h) * 0.055, pb = p * 3.6;
            ctx.save();
            if (arcade) {
                ctx.fillStyle = k.navy;
                rr(ctx, x, y + 10 * u, w, h, 6 * u);
                ctx.fill();
            }
            lift();
            ctx.fillStyle = '#fdfcf8';
            rr(ctx, x, y, w, h, 6 * u);
            ctx.fill();
            ctx.restore();
            if (arcade) {
                ctx.lineWidth = 5 * u;
                ctx.strokeStyle = k.navy;
                rr(ctx, x, y, w, h, 6 * u);
                ctx.stroke();
            }
            photoIn(ctx, doc, L, im, x + p, y + p, w - p * 2, h - p - pb, 2 * u, editing, k);
            const cap = fillIn(doc, L.caption || '');
            if (cap) {
                ctx.fillStyle = '#2b2b33';
                ctx.font = 'italic 600 ' + Math.round(pb * 0.3) + 'px "' + family(doc, 'body') + '", Poppins, sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(cap, x + w / 2, y + h - pb / 2, w - p * 2);
            }
        }
        ctx.restore();
    }

    function drawImage(ctx, doc, L, b, u, editing) {
        const { x, y, w, h } = b;
        const k = kitOf(doc);
        rotateAbout(ctx, L, x, y, w, h);
        const im = picture(photoUrl(L.mediaId));
        if (L.frame === 'phone' || L.frame === 'browser' || L.frame === 'polaroid') {
            drawDevice(ctx, doc, L, b, u, editing, im, k);
            return;
        }
        const kitFrame = L.frame === 'kit';
        const radius = L.circle ? Math.min(w, h) / 2 : kitFrame ? Math.min(k.radius * u, Math.min(w, h) / 2) : (Number(L.radius) || 0) * u;
        const clipPath = () => {
            ctx.beginPath();
            if (L.circle) ctx.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2);
            else rr(ctx, x, y, w, h, radius);
        };
        if (kitFrame) {
            // the photo in the kit's frame: a sticker, a card on a ledge, a clean card
            ctx.save();
            if (k.look === 'arcade') {
                ctx.fillStyle = k.cream;
                rr(ctx, x - 8 * u, y - 8 * u, w + 16 * u, h + 26 * u, radius + 8 * u);
                ctx.fill();
                ctx.fillStyle = k.navy;
                rr(ctx, x, y + 10 * u, w, h, radius);
                ctx.fill();
            } else if (k.look === 'pop') {
                ctx.fillStyle = k.ledge;
                rr(ctx, x, y + 10 * u, w, h, radius);
                ctx.fill();
            } else {
                ctx.shadowColor = k.dark ? 'rgba(0,0,0,.5)' : 'rgba(20,22,41,.18)';
                ctx.shadowBlur = 44 * u;
                ctx.shadowOffsetY = 18 * u;
                clipPath();
                ctx.fillStyle = k.dark ? '#000000' : '#ffffff';
                ctx.fill();
            }
            ctx.restore();
        }
        if (!im) {
            if (!editing && !kitFrame) return;
            ctx.save();
            clipPath();
            ctx.fillStyle = kitFrame ? mix(k.page, k.dark ? '#ffffff' : '#000000', 0.08) : 'rgba(140,150,170,.35)';
            ctx.fill();
            if (editing) {
                ctx.fillStyle = k.dark || !kitFrame ? 'rgba(255,255,255,.85)' : R.hexA(k.ink, 0.5);
                ctx.font = '600 ' + Math.round(Math.max(14, Math.min(w, h) * 0.07)) + 'px Poppins, sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(L.mediaId ? 'Loading…' : '＋ Photo', x + w / 2, y + h / 2);
            }
            ctx.restore();
        } else {
            if (L.shadow && !kitFrame) {
                ctx.save();
                softShadow(ctx, u);
                clipPath();
                ctx.fillStyle = '#000';
                ctx.fill();
                ctx.restore();
            }
            ctx.save();
            clipPath();
            ctx.clip();
            cover(ctx, im, x, y, w, h, L, L.id);
            ctx.restore();
        }
        if (kitFrame) {
            ctx.save();
            clipPath();
            if (k.look === 'arcade') {
                ctx.lineWidth = 6 * u;
                ctx.strokeStyle = k.navy;
            } else if (k.look === 'pop') {
                ctx.lineWidth = 6 * u;
                ctx.strokeStyle = '#ffffff';
            } else {
                ctx.lineWidth = 2 * u;
                ctx.strokeStyle = k.dark ? 'rgba(255,255,255,.16)' : k.line;
            }
            ctx.stroke();
            ctx.restore();
        } else if (L.border && Number(L.border.w) > 0) {
            clipPath();
            ctx.lineWidth = Number(L.border.w) * u;
            ctx.strokeStyle = color(doc, L.border.color || 'white');
            ctx.stroke();
        }
    }

    /**
     * The theme's long logo (its mark and name as one picture, e.g. anee.io's),
     * when it has one: the white one on dark pages and photos, the colour one
     * on light pages. It is drawn as it is: never turned white.
     */
    function longLogoUrl(doc, L) {
        if (!L.lockup) return null;
        const t = themeOf(doc);
        const white = L.white === 'auto' ? kitOf(doc).dark : !!L.white;
        return (white ? t.longLogoUrl : t.longLogoOnLightUrl) || null;
    }

    /** The logo's box: the theme's long logo, the company logo, a lockup (the theme's mark and the name) or the name alone. */
    function logoMeasure(ctx, doc, L, W, H, u, y) {
        const x = L.x * W, w = L.w * W;
        const long = picture(longLogoUrl(doc, L));
        const im = long || picture(logoUrl(doc, L));
        if (im && L.lockup) {
            // a logo picture in a template: as tall as a lockup, narrower when it must be
            const ar = im.naturalWidth / im.naturalHeight;
            let h = (Number(L.size) || 50) * u * (long ? 1.24 : 1.3), lw = h * ar;
            if (lw > w) {
                lw = w;
                h = lw / ar;
            }
            const lx = L.align === 'center' ? x + (w - lw) / 2 : L.align === 'right' ? x + w - lw : x;
            return { x: lx, y, w: lw, h, im, long: !!long };
        }
        if (im) return { x, y, w, h: w * im.naturalHeight / im.naturalWidth, im };
        const b = brandOf(doc);
        const t = themeOf(doc);
        const k = kitOf(doc);
        const name = (b ? b.name : 'Brand');
        const words = k.look === 'pop' ? name.split(/\s+/).filter(Boolean) : [name];
        const label = words.join('');
        const mark = L.lockup ? picture(t.logoUrl) : null;
        const fam = t.headingFont;
        // a lockup is as tall as asked (size), narrower only when it would not fit;
        // the plain name fills its width (older designs)
        let px = L.lockup ? (Number(L.size) || 50) * u : 80 * u;
        ctx.font = R.weightFor(fam, 800) + ' ' + px + 'px "' + fam + '", Poppins, sans-serif';
        const tw = ctx.measureText(label).width;
        const markH = px * 1.3, markW = mark ? markH * mark.naturalWidth / mark.naturalHeight : 0;
        const gap = mark ? px * 0.32 : 0;
        const natural = tw + markW + gap;
        const f = L.lockup ? Math.min(1, w / Math.max(1, natural)) : Math.min(1.6, w / Math.max(1, natural));
        px *= f;
        const width = L.lockup ? natural * f : w;
        let x0 = x;
        if (L.lockup && L.align === 'center') x0 = x + (w - width) / 2;
        else if (L.lockup && L.align === 'right') x0 = x + w - width;
        return { x: x0, y, w: width, h: Math.max(px * 1.2, mark ? markH * f : 0), lockup: true, px, mark, markW: markW * f, markH: markH * f, gap: gap * f, words, fam };
    }

    function drawLogo(ctx, doc, L, b, u) {
        const k = kitOf(doc);
        const white = L.white === 'auto' ? k.dark : !!L.white;
        rotateAbout(ctx, L, b.x, b.y, b.w, b.h);
        if (b.im) {
            if (white && !b.long) ctx.filter = 'brightness(0) invert(1)';
            ctx.drawImage(b.im, b.x, b.y, b.w, b.h);
            ctx.filter = 'none';
            return;
        }
        let x = b.x;
        if (b.mark) {
            ctx.drawImage(b.mark, x, b.y + (b.h - b.markH) / 2, b.markW, b.markH);
            x += b.markW + b.gap;
        }
        ctx.font = R.weightFor(b.fam, 800) + ' ' + Math.round(b.px) + 'px "' + b.fam + '", Poppins, sans-serif';
        ctx.textBaseline = 'middle';
        const ty = b.y + b.h / 2 + b.px * 0.04;
        if (k.look === 'pop' && !white && b.words.length > 1) {
            // the studio's wordmark: each word its own colour
            const cols = [shade('#ffbf2f', 0.92), k.hl, shade('#16c9a8', 0.85)];
            b.words.forEach((wd, i) => {
                ctx.fillStyle = cols[i % cols.length];
                ctx.fillText(wd, x, ty);
                x += ctx.measureText(wd).width;
            });
            return;
        }
        const ink = white ? '#ffffff' : (L.lockup ? k.ink : color(doc, 'primary'));
        if (k.inkStroke && white) {
            ctx.lineJoin = 'round';
            ctx.lineWidth = b.px * 0.16;
            ctx.strokeStyle = k.navy;
            ctx.strokeText(b.words.join(''), x, ty);
        }
        ctx.fillStyle = ink;
        ctx.fillText(b.words.join(''), x, ty);
    }

    /** A decoration in the kit's way: glows, sparkles, a dashed trail with the mark, rings. */
    function drawDeco(ctx, doc, L, b, u) {
        const k = kitOf(doc);
        const { x, y, w, h } = b;
        const kind = L.deco && L.deco !== 'auto' ? L.deco : ({ glass: 'glow', pop: 'sparkles', pro: 'trail', arcade: 'sparkles', facets: 'shards' })[k.look] || 'rings';
        const cx = x + w / 2, cy = y + h / 2, m = Math.min(w, h);
        ctx.save();
        if (D.motifs[kind]) {
            // celebration art (studio-design-blocks.js)
            rotateAbout(ctx, L, x, y, w, h);
            D.motifs[kind](ctx, doc, L, b, u);
            ctx.restore();
            return;
        }
        if (kind === 'glow') {
            [[0.62, 0.38, 0.5, k.deco[0], 0.34], [0.3, 0.7, 0.42, k.deco[1], 0.32]].forEach(([fx, fy, fr, col, a]) => {
                const gx = x + w * fx, gy = y + h * fy, r = m * fr;
                const g = ctx.createRadialGradient(gx, gy, 0, gx, gy, r);
                g.addColorStop(0, R.hexA(col, a));
                g.addColorStop(1, R.hexA(col, 0));
                ctx.fillStyle = g;
                ctx.fillRect(gx - r, gy - r, r * 2, r * 2);
            });
            ctx.lineWidth = 2 * u;
            ctx.strokeStyle = R.hexA(k.deco[0], 0.28);
            ctx.beginPath();
            ctx.arc(x + w * 0.62, y + h * 0.42, m * 0.3, 0, Math.PI * 2);
            ctx.stroke();
            ctx.setLineDash([6 * u, 12 * u]);
            ctx.strokeStyle = R.hexA('#ffffff', 0.18);
            ctx.beginPath();
            ctx.arc(x + w * 0.62, y + h * 0.42, m * 0.42, 0, Math.PI * 2);
            ctx.stroke();
        } else if (kind === 'shards') {
            // the facets page already has its corner art: a few small bright triangles floating
            const spots = [[0.8, 0.2, 0.11], [0.5, 0.06, 0.06], [0.92, 0.62, 0.07], [0.2, 0.48, 0.045]];
            spots.forEach(([fx, fy, fr], i) => sparkle(ctx, k, x + w * fx, y + h * fy, m * fr, k.deco[i % k.deco.length], u));
        } else if (kind === 'facets') {
            // a cluster of the site's faceted triangles, with two small ones beside it
            R.facetCluster(ctx, x + w * 0.18, y, w * 0.82, h * 0.82, { colors: themeOf(doc).colors, which: L.flip ? 'bl' : 'tr' });
            sparkle(ctx, k, x + w * 0.1, y + h * 0.78, m * 0.07, k.orange || k.deco[0], u);
            sparkle(ctx, k, x + w * 0.42, y + h * 0.95, m * 0.045, k.green || k.deco[1], u);
        } else if (kind === 'sparkles') {
            const spots = [[0.78, 0.22, 0.13], [0.46, 0.08, 0.07], [0.9, 0.62, 0.075], [0.22, 0.5, 0.05], [0.6, 0.78, 0.045]];
            spots.forEach(([fx, fy, fr], i) => sparkle(ctx, k, x + w * fx, y + h * fy, m * fr, k.deco[i % k.deco.length], u));
        } else if (kind === 'trail') {
            // the site's paper plane on its dashed trail
            const t = themeOf(doc);
            const mark = picture(t.logoUrl);
            ctx.strokeStyle = k.deco[2] || k.hl;
            ctx.lineWidth = 4 * u;
            ctx.lineCap = 'round';
            ctx.setLineDash([12 * u, 14 * u]);
            ctx.beginPath();
            ctx.moveTo(x + w * 0.05, y + h * 0.92);
            ctx.bezierCurveTo(x + w * 0.3, y + h * 0.9, x + w * 0.4, y + h * 0.5, x + w * 0.66, y + h * 0.38);
            ctx.stroke();
            ctx.setLineDash([]);
            if (mark) {
                const mh = m * 0.3, mw = mh * mark.naturalWidth / mark.naturalHeight;
                ctx.drawImage(mark, x + w * 0.66, y + h * 0.38 - mh * 0.85, mw, mh);
            }
        } else if (kind === 'dots') {
            ctx.fillStyle = k.dots || R.hexA(k.ink, 0.15);
            const step = 34 * u;
            for (let px = x + step / 2; px < x + w; px += step) {
                for (let py = y + step / 2; py < y + h; py += step) {
                    ctx.beginPath();
                    ctx.arc(px, py, 2.4 * u, 0, Math.PI * 2);
                    ctx.fill();
                }
            }
        } else {
            ctx.fillStyle = R.hexA(k.deco[0], 0.18);
            ctx.beginPath();
            ctx.ellipse(cx + w * 0.12, cy - h * 0.1, w * 0.36, h * 0.36, 0, 0, Math.PI * 2);
            ctx.fill();
            ctx.lineWidth = 16 * u;
            ctx.strokeStyle = 'rgba(255,255,255,.16)';
            ctx.beginPath();
            ctx.ellipse(x + w * 0.2, y + h * 0.8, w * 0.17, h * 0.17, 0, 0, Math.PI * 2);
            ctx.stroke();
        }
        ctx.restore();
    }

    /** The page in the kit's way (bg.kit): gradient, glows, dots, the progress line, rays. */
    function drawPage(ctx, doc, W, H, u, boxes) {
        const k = kitOf(doc);
        const a = (k.angle * Math.PI) / 180;
        const dx = Math.cos(a) * W / 2, dy = Math.sin(a) * H / 2;
        const g = ctx.createLinearGradient(W / 2 - dx, H / 2 - dy, W / 2 + dx, H / 2 + dy);
        g.addColorStop(0, k.page);
        g.addColorStop(1, k.page2);
        ctx.fillStyle = g;
        ctx.fillRect(0, 0, W, H);
        const M = Math.max(W, H);
        const glow = (fx, fy, fr, col, alpha) => {
            const r = M * fr, gx = W * fx, gy = H * fy;
            const gr = ctx.createRadialGradient(gx, gy, 0, gx, gy, r);
            gr.addColorStop(0, R.hexA(col, alpha));
            gr.addColorStop(1, R.hexA(col, 0));
            ctx.fillStyle = gr;
            ctx.fillRect(0, 0, W, H);
        };
        if (k.look === 'glass') {
            glow(0.88, 0.1, 0.55, k.deco[0], 0.16);
            glow(0.08, 0.95, 0.6, k.deco[1], 0.2);
        } else if (k.look === 'pop') {
            glow(1, 0, 0.45, k.deco[0], 0.12);
            glow(0, 1, 0.5, k.deco[3], 0.1);
            glow(0.2, 0.15, 0.35, k.deco[1], 0.07);
            ctx.fillStyle = k.dots;
            const step = 34 * u;
            for (let px = step / 2; px < W; px += step) {
                for (let py = step / 2; py < H; py += step) {
                    ctx.beginPath();
                    ctx.arc(px, py, 2.3 * u, 0, Math.PI * 2);
                    ctx.fill();
                }
            }
        } else if (k.look === 'pro') {
            glow(1, 0, 0.5, k.sun, 0.07);
            // the site's progress line along the top
            ctx.fillStyle = k.sun;
            ctx.fillRect(0, 0, W * 0.42, 9 * u);
        } else if (k.look === 'arcade') {
            const ox = W / 2, oy = H * 0.32, rays = 20, R2 = M * 1.2;
            ctx.save();
            ctx.globalAlpha = 0.32;
            ctx.fillStyle = k.rays;
            for (let i = 0; i < rays; i += 2) {
                const a0 = (i / rays) * Math.PI * 2, a1 = ((i + 1) / rays) * Math.PI * 2;
                ctx.beginPath();
                ctx.moveTo(ox, oy);
                ctx.lineTo(ox + Math.cos(a0) * R2, oy + Math.sin(a0) * R2);
                ctx.lineTo(ox + Math.cos(a1) * R2, oy + Math.sin(a1) * R2);
                ctx.closePath();
                ctx.fill();
            }
            ctx.restore();
            glow(0.5, 0.32, 0.5, '#ffffff', 0.28);
            glow(0.5, 1.05, 0.6, k.navy, 0.35);
        } else if (k.look === 'facets') {
            // the site's triangles in two corners; one under the words is drawn as a faint ghost
            glow(0.5, 0.45, 0.55, k.violet, 0.06);
            const bg = doc.bg || {};
            R.facets(ctx, W, H, {
                colors: themeOf(doc).colors,
                scale: Number(bg.facetScale) || facetScale(W, H),
                flip: Number(bg.flip) || 0,
                avoid: boxes ? facetAvoid(doc, boxes, W, H) : [],
            });
        }
    }

    /** How big the corner triangles are on a canvas (smaller on a wide one, bigger on a story). */
    function facetScale(W, H) {
        const ar = W / H;
        return ar > 1.3 ? 0.7 : ar < 0.7 ? 0.88 : ar > 0.9 ? 0.76 : 0.8;
    }

    /** The boxes the facets art keeps clear: words, lists, charts, cards, panels and the logo (not photos or decorations). */
    function facetAvoid(doc, boxes, W, H) {
        const out = [];
        for (const L of doc.layers) {
            const b = boxes.get(L.id);
            if (!b || L.hidden || b.w * b.h > W * H * 0.6) continue;
            if (L.type === 'text' || L.type === 'logo' || L.type === 'card' || D.blocks[L.type] || (L.type === 'shape' && L.shape === 'panel')) {
                out.push({ x: b.x, y: b.y, w: b.w, h: b.h });
            }
        }
        return out;
    }

    /** The editor's theme cards (trivia, title, lower third, bubble, caption) at a top-left position. */
    function cardMeasure(ctx, doc, L, W, H, u, y) {
        const project = { width: W, height: H, themeId: themeOf(doc).id };
        const env = { theme: () => themeOf(doc), logo: () => cardLogo(doc), bounds: new Map() };
        const item = {
            id: L.id, type: 'text', start: 0, in: 0, out: 1000, speed: 1, opacity: 0,
            box: { x: L.x + L.w / 2, y: y / H, w: L.w, rot: L.rot || 0 },
            text: { variant: L.variant || 'trivia', label: fillIn(doc, L.label), body: fillIn(doc, L.body), answer: L.answer || '', revealAt: 0, size: Number(L.size) || 1, align: L.align, themeId: themeOf(doc).id, bar: false },
        };
        // line height (2026-12-14): unset keeps the card style's own spacing (studio-render.js text.lineHeight)
        if (Number(L.lh) > 0) item.text.lineHeight = Number(L.lh);
        ctx.save();
        R.drawText(ctx, item, 100, project, env); // measures only (opacity 0)
        ctx.restore();
        const b = env.bounds.get(L.id);
        return { x: L.x * W, y, w: b ? b.w : L.w * W, h: b ? b.h : 0, item, project, env };
    }
    function drawCard(ctx, doc, L, b) {
        b.item.box.y = (b.y + b.h / 2) / b.project.height;
        b.item.opacity = 1;
        ctx.globalAlpha = L.opacity === undefined ? 1 : clamp(Number(L.opacity), 0, 1);
        R.drawText(ctx, b.item, 100, b.project, { theme: b.env.theme, logo: () => cardLogo(doc), bounds: null });
    }

    // ------------------------------------------------------------------
    // Layout (flows) and the whole design
    // ------------------------------------------------------------------

    /** A centred group: its first layer, what flows after it, rides with it, or wraps it. */
    function groupOf(doc, A) {
        const group = new Set([A.id]);
        for (let grew = true; grew;) {
            grew = false;
            for (const L of doc.layers) {
                if (group.has(L.id)) continue;
                if ((L.after && group.has(L.after)) || (L.with && group.has(L.with)) || (Array.isArray(L.wrap) && L.wrap.some((id) => group.has(id)))) {
                    group.add(L.id);
                    grew = true;
                }
            }
        }
        return group;
    }

    /** Every layer's box, with `after` flows and `wrap` panels resolved. */
    /**
     * The website line says again what a long logo already says (anee.io's
     * logo reads "anee.io"): while the design shows that logo, the line made
     * from {website} is left out. Written over with other words, it shows.
     */
    function websiteTwice(doc, L) {
        return L.type === 'text' && L.role === 'website' && /\{website\}/.test(String(L.text || ''))
            && !!themeOf(doc).longLogoUrl && doc.layers.some((o) => o.type === 'logo' && o.lockup && !o.hidden);
    }
    D.websiteTwice = websiteTwice;

    function resolve(ctx, doc, W, H, u) {
        const boxes = new Map();
        const skip = new Set(doc.layers.filter((L) => websiteTwice(doc, L)).map((L) => L.id));
        const ids = new Set(doc.layers.filter((L) => !skip.has(L.id)).map((L) => L.id));
        const ready = (id) => !ids.has(id) || boxes.has(id);
        const measure = (L, free) => {
            let y = L.y * H;
            if (!free && L.after && boxes.has(L.after)) {
                const ref = boxes.get(L.after);
                y = ref.y + ref.h + (L.gap === undefined ? 30 : Number(L.gap)) * u;
            }
            if (L.type === 'text') {
                const t = layoutText(ctx, doc, L, W, H, u, y);
                return t;
            }
            if (L.type === 'logo') return logoMeasure(ctx, doc, L, W, H, u, y);
            if (L.type === 'card') return cardMeasure(ctx, doc, L, W, H, u, y);
            const block = D.blocks[L.type];
            if (block && block.measure) {
                const bb = block.measure(ctx, doc, L, W, H, u, y);
                bb.x0 = bb.x;
                bb.y0 = bb.y;
                return grow(L, bb, free);
            }
            if (L.type === 'shape' && !free && Array.isArray(L.wrap) && L.wrap.length) {
                const inner = L.wrap.map((id) => boxes.get(id)).filter(Boolean);
                if (inner.length) {
                    const pad = (L.pad === undefined ? 44 : Number(L.pad)) * u;
                    const top = Math.min(...inner.map((b) => b.y)), bot = Math.max(...inner.map((b) => b.y + b.h));
                    const pt = L.padTop === undefined ? pad : Number(L.padTop) * u, pb = L.padBottom === undefined ? pad : Number(L.padBottom) * u;
                    return { x: L.x * W, y: top - pt, w: L.w * W, h: bot - top + pt + pb };
                }
            }
            return grow(L, { x: L.x * W, y, w: L.w * W, h: (L.h || 0) * H }, free);
        };
        // fillTo: a chart or photo takes the room left down to that line (then the
        // words above it can be long or short and the design still fits)
        const grow = (L, bb, free) => {
            if (L.fillTo !== undefined && !free) {
                const lo = (L.minH === undefined ? 0.14 : Number(L.minH)) * H, hi = (L.maxH === undefined ? 1 : Number(L.maxH)) * H;
                bb.h = clamp(Number(L.fillTo) * H - bb.y, lo, hi);
                if (bb.natural) bb.h = Math.max(Math.min(bb.h, bb.natural), Math.min(lo, bb.natural)); // no taller than it needs
            }
            return bb;
        };
        const todo = doc.layers.filter((L) => !skip.has(L.id));
        for (let pass = 0; pass < 8 && todo.length; pass++) {
            for (let i = 0; i < todo.length; i++) {
                const L = todo[i];
                if (L.after && !ready(L.after)) continue;
                if (Array.isArray(L.wrap) && !L.wrap.every(ready)) continue;
                boxes.set(L.id, measure(L, false));
                todo.splice(i, 1);
                i--;
            }
        }
        for (const L of todo) boxes.set(L.id, measure(L, true)); // a loop of flows: drawn where it is
        // A group (a first layer with vcenter [top, bottom], what flows after it,
        // what rides `with` it and the cards around it) sits in the middle of its
        // range, so short or long words always look balanced; a block taller than
        // its range starts at the top of it.
        for (const A of doc.layers) {
            if (!Array.isArray(A.vcenter) || !boxes.has(A.id)) continue;
            const group = groupOf(doc, A);
            const bs = Array.from(group).map((id) => boxes.get(id)).filter(Boolean);
            const top = Math.min(...bs.map((b) => b.y)), bot = Math.max(...bs.map((b) => b.y + b.h));
            const lo = A.vcenter[0] * H, hi = A.vcenter[1] * H;
            let dy = (lo + hi) / 2 - (top + bot) / 2;
            if (top + dy < lo) dy = lo - top;
            if (Math.abs(dy) > 0.5) bs.forEach((b) => (b.y += dy));
        }
        return boxes;
    }

    /**
     * Draws the whole design. opts: { bounds: Map | null, editing: bool, scale }.
     * For the reel (2026-12-09, studio-reel.js): `only` (a Set of layer ids: draw
     * just those, laid out as in the whole design), `noBg` (no background) and
     * `dx`/`dy` (the drawing shifted up/left by that many canvas pixels).
     * For the designer's crop mode: `placed` (a Map, filled with where each
     * photo went: its box, the whole photo's rect and the canvas transform).
     */
    D.render = function (ctx, doc, opts) {
        opts = opts || {};
        const W = doc.width, H = doc.height, u = Math.min(W, H) / 1080;
        if (opts.bounds) opts.bounds.clear();
        placed = opts.placed || null;
        if (placed) placed.clear();
        ctx.save();
        ctx.setTransform(opts.scale || 1, 0, 0, opts.scale || 1, -(opts.dx || 0), -(opts.dy || 0));
        ctx.globalAlpha = 1;
        ctx.filter = 'none';
        const bg = doc.bg || { fill: 'primary' };
        // the boxes first (they only measure): the facets page keeps its triangles out from under the words
        const boxes = resolve(ctx, doc, W, H, u);
        if (opts.noBg) { /* the reel draws it on its own */ } else if (bg.kit) drawPage(ctx, doc, W, H, u, boxes);
        else {
            ctx.fillStyle = paint(ctx, doc, bg, 0, 0, W, H);
            ctx.fillRect(0, 0, W, H);
        }
        const bgImg = bg.mediaId && !opts.noBg ? picture(photoUrl(bg.mediaId)) : null;
        if (bgImg) {
            ctx.save();
            if (bg.blur) ctx.filter = 'blur(' + Math.round(bg.blur * u) + 'px)';
            cover(ctx, bgImg, 0, 0, W, H, { fit: 'cover', zoom: bg.zoom, panX: bg.panX, panY: bg.panY }, 'bg');
            ctx.restore();
        }
        if (bg.tint && Number(bg.tintAlpha) > 0 && !opts.noBg) {
            ctx.fillStyle = color(doc, bg.tint + '@' + bg.tintAlpha);
            ctx.fillRect(0, 0, W, H);
        }
        for (const L of doc.layers) {
            const b = boxes.get(L.id);
            if (opts.bounds && b) opts.bounds.set(L.id, { x: b.x, y: b.y, w: b.w, h: b.h, rot: L.rot || 0 });
            if (L.hidden || !b || (opts.only && !opts.only.has(L.id))) continue;
            ctx.save();
            ctx.globalAlpha = L.opacity === undefined ? 1 : clamp(Number(L.opacity), 0, 1);
            try {
                if (L.type === 'text') drawText(ctx, doc, L, b, u);
                else if (L.type === 'shape') drawShape(ctx, doc, L, b, u);
                else if (L.type === 'image') drawImage(ctx, doc, L, b, u, opts.editing);
                else if (L.type === 'logo') drawLogo(ctx, doc, L, b, u);
                else if (L.type === 'card') drawCard(ctx, doc, L, b);
                else if (L.type === 'deco') drawDeco(ctx, doc, L, b, u);
                else if (D.blocks[L.type]) {
                    // blocks lay out their parts when measured: shift them with the box
                    ctx.translate(b.x - (b.x0 === undefined ? b.x : b.x0), b.y - (b.y0 === undefined ? b.y : b.y0));
                    D.blocks[L.type].draw(ctx, doc, L, b.x0 === undefined ? b : Object.assign({}, b, { x: b.x0, y: b.y0 }), u, opts.editing);
                }
            } catch (e) {
                if (window.console) console.warn('Design: could not draw', L, e);
            }
            ctx.restore();
        }
        ctx.restore();
        placed = null;
    };

    /**
     * A layer moved or resized by hand stops flowing: it is pinned where it
     * is drawn now (b: its box from the last render). With `all` (every box of
     * the last render), the centred group it was in stays where it is too, so
     * nothing else jumps.
     */
    D.pin = function (doc, L, b, all) {
        if (!L || !b) return;
        if (all) {
            for (const A of doc.layers) {
                if (A === L || !Array.isArray(A.vcenter) || !groupOf(doc, A).has(L.id)) continue;
                const ab = all.get(A.id);
                if (ab) {
                    A.y = ab.y / doc.height;
                    delete A.vcenter;
                }
            }
        }
        if (!L.after && !L.wrap && !L.vcenter && !L.with && L.fillTo === undefined) return;
        L.y = b.y / doc.height;
        if ((L.wrap || L.fillTo !== undefined) && b.h) L.h = b.h / doc.height;
        delete L.fillTo;
        delete L.after;
        delete L.gap;
        delete L.wrap;
        delete L.vcenter;
        delete L.with;
    };

    // ------------------------------------------------------------------
    // Sample words, in each company's voice (the AI or you replace them)
    // ------------------------------------------------------------------

    const SAMPLES = {
        anee: {
            label: 'DID YOU KNOW?', headline: 'Grow a *bigger* harvest this season', sub: 'Anee, your smart farm technician, tells you what to do and when.',
            cta: 'Get started →', newLabel: 'NEW IN ANEE', announce: 'Plan your whole *season* in one tap', body: 'Pick your crop and lot: Anee builds every task from planting to harvest.',
            photoLabel: 'FIELD NOTES', photoHead: 'What a *healthy* palay field looks like',
            tipsLabel: 'FARM TIPS', tipsHead: '3 tips for a *bigger* harvest', tips: ['Test your soil before you plant.', 'Plant on time for your area and season.', 'Log every task so nothing is missed.'],
            statLabel: 'BY THE NUMBERS', number: '40%', numberLabel: 'of a harvest can be lost to pests caught *too late*', source: 'Spot them early with Anee',
            quote: 'Anee told us what to do and when. Our harvest was the best in years.', name: 'Mang Ramon', role: 'Palay farmer, Nueva Ecija',
            mythLabel: 'MYTH VS FACT', mythHead: 'Farm myth, *busted*', myth: 'More fertilizer always means a bigger harvest.', fact: 'The *right* nutrient at the right stage does.',
            stepsLabel: 'HOW IT WORKS', stepsHead: 'Your farm plan in *3 steps*', steps: [['Add your lot', 'Crop, size and planting date.'], ['Get your plan', 'Every task, day by day.'], ['Ask Anee', 'Snap a photo when in doubt.']],
            checkLabel: 'BEFORE YOU PLANT', checkHead: 'Your *planting* checklist', checks: ['Soil tested and limed', 'Seeds sorted and soaked', 'Field levelled and flooded', 'Fertilizer plan ready'],
            pollLabel: 'QUICK POLL', question: 'When do you plant your *palay*?', optA: 'Wet season', optB: 'Dry season', pollFoot: 'Tell us in the comments 👇',
            promoNumber: 'FREE', promoHead: 'Libre *forever*', promoSub: 'Every farm tool you need, at no cost.',
            month: 'DEC', day: '12', eventLabel: 'FREE WORKSHOP', eventTitle: 'Farm planning *workshop*', eventDetails: '6:00 PM · Online · Free',
            cdLabel: 'COMING SOON', countdown: '3', cdUnit: 'DAYS TO GO', launchTitle: 'The new *season planner*', launchDetails: 'December 12, free for every farmer',
            msLabel: 'THANK YOU', milestone: '10,000', milestoneText: 'farmers plan with *Anee*', thanks: 'Salamat for growing with us.',
            carLabel: 'SAVE THIS POST', carousel: '5 signs your crop needs *help*', swipe: 'Swipe →',
            tipEmoji: '💡', tipLabel: 'TIP OF THE DAY', tip: 'Water early so leaves are *dry* by noon.',
            compareHead: 'Same field, *two* seasons', before: 'BEFORE', after: 'AFTER', splitHead: 'From our farm to *your* table', splitSub: 'Fresh, local and planned with care.',
            trivia: 'Rice is actually a type of *grass*, like wheat and corn.',
        },
        dragonscale: {
            label: 'GAME FACT', headline: 'Games made to be *played together*', sub: 'Bright, friendly games you can pick up in a minute and play for years.',
            cta: 'Play free', newLabel: 'NEW', announce: 'Salpakan Tactics! is *out now*', body: 'The Filipino battlefield classic, rebuilt as a bright 3D board game.',
            photoLabel: 'BEHIND THE SCENES', photoHead: 'How a *board game* gets its 3D look',
            tipsLabel: 'PRO TIPS', tipsHead: '3 tips to win your *first* match', tips: ['Hide your Flag where nobody looks.', 'Bluff with your weakest pieces.', 'Save the Spy for the General.'],
            statLabel: 'BY THE NUMBERS', number: '222', numberLabel: 'power-up cards of *fog, decoys* and traps', source: 'Or play the classic, no power-ups',
            quote: 'The most fun we have had with a board game in years!', name: 'Bea S.', role: 'Player since launch',
            mythLabel: 'MYTH VS FACT', mythHead: 'Strategy games are *hard*?', myth: 'Strategy games take hours to learn.', fact: 'Salpakan takes *five minutes* to learn.',
            stepsLabel: 'HOW TO PLAY', stepsHead: 'Learn it in *3 steps*', steps: [['Set up', 'Hide your ranks on your side.'], ['Clash', 'Higher rank wins the fight.'], ['Capture', 'Take their Flag to win.']],
            checkLabel: 'GAME NIGHT', checkHead: 'Your game night *checklist*', checks: ['Friends invited', 'Snacks on the table', 'Salpakan open in the browser', 'Bluffing face ready'],
            pollLabel: 'QUICK POLL', question: 'Which piece do you *protect* first?', optA: 'The Flag', optB: 'The Spy', pollFoot: 'Vote in the comments 👇',
            promoNumber: 'FREE', promoHead: 'Play *free* in your browser', promoSub: 'No download. Phone, tablet and PC.',
            month: 'SAT', day: '20', eventLabel: 'TOURNAMENT', eventTitle: 'Salpakan *tournament* night', eventDetails: '8:00 PM · Online · Free entry',
            cdLabel: 'COMING SOON', countdown: '7', cdUnit: 'DAYS TO GO', launchTitle: 'Salpakan on *Android*', launchDetails: 'Pre-register now',
            msLabel: 'THANK YOU', milestone: '50,000', milestoneText: 'battles *played*', thanks: 'Thank you for playing with us.',
            carLabel: 'SAVE THIS POST', carousel: '5 moves every *General* should know', swipe: 'Swipe →',
            tipEmoji: '🎮', tipLabel: 'TIP OF THE DAY', tip: 'A quiet piece might be the *Spy*. Test it first.',
            compareHead: 'The classic, *reborn*', before: 'THEN', after: 'NOW', splitHead: 'Hidden ranks. *Bold* bluffs.', splitSub: 'One flag to capture.',
            trivia: 'In Salpakan, the *Spy* beats every rank above Private.',
        },
        johntugare: {
            label: 'AI INSIGHT', headline: 'AI that *answers* your customers, day and night', sub: 'Built on your own business data, with a person checking what matters.',
            cta: "Let's talk →", newLabel: 'AI SEARCH', announce: 'Buyers now *ask AI* before they search', body: 'SEO gets you ranked. GEO gets you quoted in AI answers. You need both.',
            photoLabel: 'BUILD NOTES', photoHead: 'AI built in the *field*, not in a deck',
            tipsLabel: 'AI TIPS', tipsHead: '3 ways AI saves your team *hours*', tips: ['Start with one narrow, high-volume task.', 'Ground the AI in your own data.', 'Keep a person in the loop.'],
            statLabel: 'TRACK RECORD', number: '13+', numberLabel: 'years building *for the web*', source: 'Since 2013 · Pangasinan, Philippines',
            quote: 'If it doesn\'t work in a rice field at noon, it doesn\'t *ship*.', name: 'John Tugare', role: 'AI solutions architect',
            mythLabel: 'MYTH VS FACT', mythHead: 'Did AI *kill* SEO?', myth: 'AI answers made SEO useless.', fact: 'AI answers still lean on *well-built pages*.',
            stepsLabel: 'HOW I WORK', stepsHead: 'Build, grow, *teach*', steps: [['Build', 'One narrow task, done well.'], ['Grow', 'Measure it, then widen it.'], ['Teach', 'Your team runs it without me.']],
            checkLabel: 'READY FOR AI?', checkHead: 'Is your business *ready* for AI?', checks: ['You answer the same questions daily', 'Leads wait hours for a reply', 'Your data sits in spreadsheets', 'Your team re-types the same things'],
            pollLabel: 'QUICK POLL', question: 'Where do your buyers *find* you?', optA: 'Google search', optB: 'AI answers', pollFoot: 'Answer in the comments 👇',
            promoNumber: 'FREE', promoHead: 'The *Libre* plan on anee.io', promoSub: '60+ farm tools, free to start.',
            month: 'DEC', day: '12', eventLabel: 'LIVE SESSION', eventTitle: 'SEO and *GEO* for small business', eventDetails: '8:00 PM · Online · Free',
            cdLabel: 'COMING SOON', countdown: '5', cdUnit: 'DAYS TO GO', launchTitle: 'The *GEO checklist* for PH businesses', launchDetails: 'Free download, Dec 12',
            msLabel: 'THANK YOU', milestone: '13+', milestoneText: 'years building *for the web*', thanks: 'Thank you to everyone who builds, learns and grows with me.',
            carLabel: 'SAVE THIS POST', carousel: '5 ways to get *quoted* by AI answers', swipe: 'Swipe →',
            tipEmoji: '💡', tipLabel: 'TIP OF THE DAY', tip: 'Automate the reply, keep the *person* for the close.',
            compareHead: 'The same question, *answered two ways*', before: 'SEARCH RESULTS', after: 'AI ANSWER', splitHead: 'I build *custom AI* for your business', splitSub: 'One narrow task, your own data, a person in the loop.',
            trivia: 'Google began showing AI Overviews in US search in *May 2024*.',
        },
        fridaytech: {
            label: 'TECH TRIVIA', headline: 'We talk *tech* every Friday', sub: 'Kape-break talk about AI, apps, gadgets and building things online.',
            cta: 'Join the tambayan →', newLabel: 'NEW EPISODE', announce: 'The *AI tools* episode is out', body: 'Tara, kape muna. This week: AI tools you can actually use at work.',
            photoLabel: 'TAMBAYAN NOTES', photoHead: 'The *setup* behind every episode',
            tipsLabel: 'TECH TIPS', tipsHead: '3 tips for a *faster* phone', tips: ['Update your phone and your apps.', 'Delete the apps you never open.', 'Restart it once a week.'],
            statLabel: 'BY THE NUMBERS', number: '52', numberLabel: 'Fridays a year of *tech talk*', source: 'One kape-break at a time',
            quote: 'Every Friday I learn one tech thing I can use on Monday.', name: 'Bea S.', role: 'Listener since episode 1',
            mythLabel: 'MYTH VS FACT', mythHead: 'Charging overnight *kills* your battery?', myth: 'Charging overnight ruins your phone battery.', fact: 'Phones *manage the charge*. Heat is the real enemy.',
            stepsLabel: 'HOW TO JOIN', stepsHead: 'Join the tambayan in *3 steps*', steps: [['Follow the page', 'So you never miss a Friday.'], ['Grab a kape', 'We go live every Friday.'], ['Ask anything', 'No tech question is too basic.']],
            checkLabel: 'FRIDAY CHECKLIST', checkHead: 'Your *Friday* tech checklist', checks: ['Phone and apps updated', 'Photos backed up', 'No password used twice', 'Kape ready for the tambayan'],
            pollLabel: 'QUICK POLL', question: 'Android or *iPhone*?', optA: 'Android', optB: 'iPhone', pollFoot: 'Sagot sa comments 👇',
            promoNumber: 'FREE', promoHead: 'Tech talk, *libre* every Friday', promoSub: 'No jargon. Just kape and good conversation.',
            month: 'FRI', day: '12', eventLabel: 'LIVE TAMBAYAN', eventTitle: 'AI tools for *work*', eventDetails: '8:00 PM · Live · Free',
            cdLabel: 'THIS FRIDAY', countdown: '3', cdUnit: 'DAYS TO GO', launchTitle: 'The *AI special* episode', launchDetails: 'This Friday, live on our page',
            msLabel: 'THANK YOU', milestone: '1,000', milestoneText: 'friends in the *tambayan*', thanks: 'Salamat sa lahat ng nakikinig!',
            carLabel: 'SAVE THIS POST', carousel: '5 apps that save you *hours*', swipe: 'Swipe →',
            tipEmoji: '☕', tipLabel: 'TECH TIP', tip: 'Turn on *two-factor* login for your email today.',
            compareHead: 'Same task, *two* ways', before: 'BY HAND', after: 'WITH AI', splitHead: 'Tech talk over *kape*', splitSub: 'Every Friday, in easy Taglish.',
            trivia: 'The first computer *bug* was a real moth, found in 1947.',
        },
        touristguide: {
            label: 'PH TRAVEL TRIVIA', headline: 'Your guide to the *Philippines*, island by island', sub: 'Where to go, what to eat and how to get around, for first-time visitors.',
            cta: 'Start planning →', newLabel: 'NEW GUIDE', announce: 'Our *Siargao* guide is live', body: 'Where to surf, where to stay and how to fly in from Manila or Cebu.',
            photoLabel: 'TRAVEL NOTES', photoHead: 'Sunrise over the *Chocolate Hills*',
            tipsLabel: 'TRAVEL TIPS', tipsHead: '3 tips for your *first* trip', tips: ['Carry small bills for jeepneys and tricycles.', 'Leave a spare day for boats and weather.', 'Pack a dry bag for island hopping.'],
            statLabel: 'BY THE NUMBERS', number: '7,641', numberLabel: 'islands make up the *Philippines*', source: 'Official count by NAMRIA, 2016',
            quote: 'The guide told us which boat to take and when. We never felt lost.', name: 'Mira, Germany', role: 'First trip to the Philippines',
            mythLabel: 'MYTH VS FACT', mythHead: 'Skip the *rainy season*?', myth: 'A trip from June to November is a washout.', fact: 'Rain often comes in bursts. Keep *a spare day* for storms.',
            stepsLabel: 'HOW TO PLAN', stepsHead: 'Your trip in *3 steps*', steps: [['Pick your islands', 'Beaches, mountains or cities.'], ['Plan the hops', 'Flights, ferries and vans.'], ['Read our guides', 'What to see and eat there.']],
            checkLabel: 'BEFORE YOU FLY', checkHead: 'Your *packing* checklist', checks: ['Passport valid for 6+ months', 'eTravel form filled in online', 'Dry bag and reef-safe sunscreen', 'Small peso bills for rides'],
            pollLabel: 'QUICK POLL', question: 'Beach days or *mountain* air?', optA: 'Island beaches', optB: 'Mountain towns', pollFoot: 'Tell us in the comments 👇',
            promoNumber: 'FREE', promoHead: 'Travel guides, *free* to read', promoSub: 'Luzon, the Visayas and Mindanao, one island at a time.',
            month: 'MAY', day: '15', eventLabel: 'FESTIVAL DAY', eventTitle: 'Pahiyas in *Lucban*', eventDetails: 'Every May 15 · Lucban, Quezon',
            cdLabel: 'COMING SOON', countdown: '3', cdUnit: 'DAYS TO GO', launchTitle: 'Our *Bohol* travel guide', launchDetails: 'Chocolate Hills, tarsiers and beaches',
            msLabel: 'THANK YOU', milestone: '7,641', milestoneText: 'islands to *explore*', thanks: 'Thank you for exploring the Philippines with us.',
            carLabel: 'SAVE THIS POST', carousel: '5 dishes to try on your *first* day', swipe: 'Swipe →',
            tipEmoji: '🧳', tipLabel: 'TRAVEL TIP', tip: 'Say *para po* (stop, please) to get off a jeepney.',
            compareHead: 'Same spot, *two* times of day', before: 'SUNRISE', after: 'SUNSET', splitHead: 'Island hopping, *planned* well', splitSub: 'Routes, boats and what to bring, island by island.',
            trivia: 'Jeepneys began as *US Army jeeps* left behind after World War II.',
        },
        salpakan: {
            label: 'TACTICAL TRIVIA', headline: 'Hidden ranks. *Bold* bluffs.', sub: 'The Filipino battlefield classic, rebuilt as a bright 3D board game.',
            cta: 'Play free', newLabel: 'NEW SEASON', announce: 'Season 2 is *live*', body: 'New boards, new power-ups and a ranked ladder to climb.',
            photoLabel: 'ON THE BOARD', photoHead: 'The *Spy* strikes again',
            tipsLabel: 'PRO TIPS', tipsHead: '3 moves to *win* more', tips: ['Guard your Flag with strong pieces.', 'Use Privates to find the Spy.', 'Bluff with your weakest pieces.'],
            statLabel: 'BY THE NUMBERS', number: '21', numberLabel: 'pieces, *one* flag to capture', source: 'Every match, a new battle',
            quote: 'It is the Salpakan I grew up with, but way more fun.', name: 'Paolo R.', role: 'Rank: Five-Star General',
            mythLabel: 'MYTH VS FACT', mythHead: 'Is the General *unbeatable*?', myth: 'The Five-Star General always wins.', fact: 'The *Spy* takes the General down.',
            stepsLabel: 'HOW TO PLAY', stepsHead: 'Win in *3 steps*', steps: [['Hide', 'Set your ranks in secret.'], ['Clash', 'Higher rank wins.'], ['Capture', 'Take the enemy Flag.']],
            checkLabel: 'BEFORE YOU PLAY', checkHead: 'Your *battle* checklist', checks: ['Flag hidden in the back row', 'Spy ready for the General', 'Privates in front as scouts', 'One sneaky bluff planned'],
            pollLabel: 'QUICK POLL', question: 'Which piece is your *favourite*?', optA: 'The Spy', optB: 'The General', pollFoot: 'Vote in the comments 👇',
            promoNumber: '2X', promoHead: 'Double *XP* weekend', promoSub: 'Climb the ranks twice as fast.',
            month: 'SAT', day: '20', eventLabel: 'TOURNAMENT', eventTitle: 'Season *finals* night', eventDetails: '8:00 PM · Live on the board',
            cdLabel: 'COMING SOON', countdown: '3', cdUnit: 'DAYS TO GO', launchTitle: 'Ranked *season 2*', launchDetails: 'New boards and power-ups',
            msLabel: 'THANK YOU', milestone: '100,000', milestoneText: 'flags *captured*', thanks: 'Thank you, Generals!',
            carLabel: 'SAVE THIS POST', carousel: '5 moves every *General* should know', swipe: 'Swipe →',
            tipEmoji: '⭐', tipLabel: 'TACTICAL TIP', tip: 'A quiet piece might be the *Spy*. Test it first.',
            compareHead: 'The classic, *reborn*', before: 'THEN', after: 'NOW', splitHead: 'One flag to *capture*', splitSub: 'Play the AI or anyone online.',
            trivia: 'The *Spy* beats every rank above Private, even the General.',
        },
    };
    const GENERIC = Object.assign({}, SAMPLES.johntugare, {
        label: 'DID YOU KNOW?', headline: 'Your *big* idea in one line', sub: 'One short line that tells people more.', announce: 'Introducing something *new*',
        body: 'Two short sentences about it. Keep it easy to read at a glance.', cta: 'Learn more →', quote: 'A short, honest line from a happy customer.', name: 'Happy customer', role: 'Customer since 2024',
        trivia: 'Your *fun fact* goes here.', photoHead: 'A headline on your *photo*', splitHead: 'A headline next to your *photo*', splitSub: 'One more line about it.',
        statLabel: 'BY THE NUMBERS', number: '10+', numberLabel: 'years of *doing this well*', source: 'Where this number comes from',
        promoHead: 'A *special* offer this month', promoSub: 'One short line about what they get.', eventTitle: 'Your *event* name', launchTitle: 'Something *new* is coming',
    });
    function samplesFor(themeKey) {
        return Object.assign({}, GENERIC, SAMPLES[themeKey] || {}, { themeKey: SAMPLES[themeKey] ? themeKey : '' });
    }

    // ------------------------------------------------------------------
    // Templates (every one takes the company's whole look)
    // ------------------------------------------------------------------

    const uid = () => Studio.uid('l');
    const T = (p) => Object.assign({ id: uid(), type: 'text', name: 'Text', x: 0.08, y: 0.1, w: 0.84, size: 60, weight: 800, font: 'heading', color: 'k.ink', align: 'left', lh: 1.15, hl: 'k.hl' }, p);
    const HEAD = (p) => T(Object.assign({ name: 'Headline', role: 'headline', weight: 900, lh: 1.06 }, p));
    const SUB = (p) => T(Object.assign({ name: 'Sub-line', role: 'sub', size: 38, weight: 500, font: 'body', color: 'k.muted', lh: 1.32 }, p));
    const LABEL = (p) => T(Object.assign({ name: 'Label', kind: 'label', role: 'label', size: 30 }, p));
    const BUTTON = (p) => T(Object.assign({ name: 'Button', kind: 'button', role: 'cta', size: 34 }, p));
    const BADGE = (p) => T(Object.assign({ name: 'Badge', kind: 'badge', size: 30, w: 0.1 }, p));
    const S = (p) => Object.assign({ id: uid(), type: 'shape', name: 'Shape', shape: 'rect', x: 0, y: 0, w: 1, h: 0.1, fill: 'k.hl' }, p);
    const PANEL = (p) => S(Object.assign({ name: 'Card', shape: 'panel', h: 0.2 }, p));
    const P = (p) => Object.assign({ id: uid(), type: 'image', name: 'Photo', role: 'photo', mediaId: null, x: 0, y: 0, w: 1, h: 0.5, fit: 'cover' }, p);
    const LOGO = (p) => Object.assign({ id: uid(), type: 'logo', name: 'Logo', x: 0.08, y: 0.86, w: 0.44, size: 50, white: 'auto', lockup: true }, p);
    /** The logo centred across the page. */
    const LOGOC = (g, p) => LOGO(Object.assign({ x: g.M, w: g.CW, align: 'center' }, p));
    /** A decoration in the top right corner (clear of the words). */
    const DECO_TR = (g, p) => DECO(Object.assign({ x: g.land ? 0.7 : 0.64, y: 0.015, w: g.land ? 0.28 : 0.34, h: g.sq(g.land ? 0.28 : 0.34) * 0.78 }, p));
    const DECO = (p) => Object.assign({ id: uid(), type: 'deco', name: 'Brand decoration', deco: 'auto', x: 0.6, y: 0, w: 0.4, h: 0.3 }, p);
    const WEB = (p) => T(Object.assign({ role: 'website', name: 'Website', text: '{website}', size: 28, weight: 600, font: 'body', color: 'k.muted', hl: '' }, p));
    const PAGE = { kit: true, fill: 'k.page', fill2: 'k.page2', angle: 90 };

    /** The shape of the canvas: margins, flags, and the range the main block is centred in. */
    function geo(W, H) {
        const land = W / H > 1.3, tall = H / W > 1.5;
        const M = land ? 0.055 : 0.08;
        const u = Math.min(W, H) / 1080;
        const VC = land ? [0.2, 0.84] : tall ? [0.15, 0.86] : [0.17, 0.85];
        return { land, tall, M, CW: 1 - M * 2, u, VC, fx: (px) => px * u / W, fy: (px) => px * u / H, sq: (w) => w * W / H };
    }

    /** A row: a badge beside words, in a card. Returns [card, badge, words] (card first: it is behind). */
    function badgeRow(g, x, w, badgeText, words, after, gap, opts) {
        opts = opts || {};
        const bs = opts.badge || 30;
        const pad = opts.pad === undefined ? 30 : opts.pad;
        const bx = x + g.fx(pad);
        const badge = BADGE({ text: badgeText, x: bx, w: g.fx(bs * 2), size: bs, tone: opts.tone, after, gap: gap + pad, name: opts.badgeName || 'Badge' });
        const tx = bx + g.fx(bs * 2) + g.fx(26);
        const text = T(Object.assign({ name: opts.name || 'Point', role: opts.role, text: words, x: tx, w: x + w - tx - g.fx(pad), size: opts.size || 38, weight: 600, font: 'body', color: 'k.panelInk', lh: 1.28, after, gap: gap + pad + Math.max(0, (bs * 2 - (opts.size || 38) * 1.28) / 2) }, opts.text || {}));
        const card = PANEL({ name: opts.cardName || 'Card', x, w, wrap: [badge.id, text.id], pad, tone: opts.cardTone });
        return [card, badge, text];
    }

    // the blocks (drawn by studio-design-blocks.js)
    const CHART = (p) => Object.assign({ id: uid(), type: 'chart', name: 'Chart', role: 'chart', chart: 'bar', data: [], x: 0.08, y: 0.3, w: 0.84, h: 0.4, size: 30, card: true }, p);
    const TABLE = (p) => Object.assign({ id: uid(), type: 'table', name: 'Table', role: 'table', rows: [], header: true, x: 0.08, y: 0.3, w: 0.84, size: 30, card: true }, p);
    const LIST = (p) => Object.assign({ id: uid(), type: 'list', name: 'List', role: 'points', items: [], marker: 'number', style: 'plain', x: 0.08, y: 0.3, w: 0.84, size: 38 }, p);
    const CAL = (p) => Object.assign({ id: uid(), type: 'calendar', name: 'Calendar', x: 0.08, y: 0.3, w: 0.84, size: 30, card: true }, p);

    /**
     * The common layout, so most templates are a few lines. `top` layers (a
     * label, a headline, a sub-line...) stack down the column; `body` layers
     * (a list, a chart, a photo...) follow below, or fill the right-hand column
     * on a wide canvas; `end` layers (a button...) close the words. The whole
     * block sits in the middle of the room between the logo and the bottom.
     * A layer may carry `gap` (px on 1080 above it), `wf` (its share of the
     * column's width) and `fill: true` (a chart or photo takes the room left).
     * o: { align: 'left'|'center', logo: 'top'|'bottom'|'none', web: bool,
     *      deco: 'tr'|'none'|a decoration kind|a layer, split: left column share (wide) }
     */
    const isChip = (L) => L.type === 'text' && !!L.kind;
    /** The space above L when it follows prev (px on 1080), unless L says. */
    function gapFor(prev, L) {
        if (L.gap !== undefined) return L.gap;
        if (isChip(prev) && prev.kind === 'label') return 30;
        if (L.kind === 'button') return 46;
        if (L.role === 'sub' && prev.role === 'headline') return 24;
        if (L.type !== 'text') return prev.type === 'text' ? 48 : 30;
        if (prev.type !== 'text') return 40;
        return 28;
    }
    /**
     * Lays layers down a column (x, w: fractions): each after the one before;
     * the first starts at range[0] and the whole run is centred in range (or
     * starts `o.after` an existing layer). `fill: true` on a layer: it takes
     * the room left, down to range[1] less o.room px. Returns the last layer.
     */
    function column(list, x, w, range, o) {
        o = o || {};
        let prev = o.after || null;
        const g = o.g;
        list.filter(Boolean).forEach((L) => {
            const share = L.wf || 1;
            delete L.wf;
            if (isChip(L)) {
                L.x = x;
                L.w = w;
                if (o.center) L.align = 'center';
            } else {
                L.w = w * share;
                L.x = x + (o.center ? (w - L.w) / 2 : 0);
                if (o.center && (L.type === 'text' || L.type === 'list')) L.align = 'center';
            }
            if (L.fill) {
                delete L.fill;
                L.fillTo = range[1] - (g ? g.fy(o.room || 0) : 0);
            }
            if (prev) {
                L.after = prev.id;
                L.gap = gapFor(prev, L);
            } else if (range) {
                L.y = range[0];
                L.vcenter = range;
            }
            prev = L;
        });
        return prev;
    }

    function stack(W, H, parts, o) {
        o = o || {};
        const g = geo(W, H);
        const center = o.align === 'center';
        const top = (parts.top || []).filter(Boolean), body = (parts.body || []).filter(Boolean), end = (parts.end || []).filter(Boolean);
        const two = g.land && body.length && !o.oneCol;
        const split = o.split || 0.42;
        const A = { x: g.M, w: two ? split : g.CW };
        const B = two ? { x: g.M + split + 0.045, w: 1 - g.M * 2 - split - 0.045 } : A;
        const logoAt = o.logo || (center ? 'bottom' : 'top');
        const both = logoAt === 'bottom' && center && o.web; // the logo, then the website under it
        const lo = o.vc ? o.vc[0] : logoAt === 'top' ? (g.tall ? 0.15 : g.land ? 0.21 : 0.17) : (g.tall ? 0.12 : 0.1);
        const hi = o.vc ? o.vc[1] : both ? (g.tall ? 0.83 : g.land ? 0.77 : 0.8) : (logoAt === 'bottom' || o.web) ? (g.tall ? 0.86 : g.land ? 0.82 : 0.845) : (g.tall ? 0.9 : 0.89);
        const endRoom = end.reduce((s, L) => s + (L.kind === 'button' ? 46 + (L.size || 34) * 2.4 : 30 + (L.size || 40) * 1.4), 0);
        const range = [lo, hi];
        let last = column(top, A.x, A.w, range, { center, g });
        if (two) {
            column(end, A.x, A.w, range, { center, g, after: last });
            column(body, B.x, B.w, range, { center: center || o.centerBody, g });
        } else {
            last = column(body, A.x, A.w, range, { center, g, after: last, room: endRoom });
            column(end, A.x, A.w, range, { center, g, after: last });
        }
        const layers = [];
        const deco = o.deco === undefined ? 'tr' : o.deco;
        if (deco && typeof deco === 'object') layers.push(deco);
        else if (deco === 'tr') layers.push(DECO_TR(g));
        else if (deco !== 'none') layers.push(DECO_TR(g, { deco }));
        const logoY = logoAt === 'top' ? (g.tall ? 0.065 : 0.07) : both ? (g.tall ? 0.865 : g.land ? 0.81 : 0.845) : (g.tall ? 0.91 : 0.895);
        if (logoAt !== 'none') layers.push(center ? LOGOC(g, { y: logoY }) : LOGO({ x: g.M, y: logoY, w: g.land ? 0.36 : 0.44 }));
        layers.push(...top, ...body, ...end);
        if (o.web) {
            if (both) layers.push(WEB({ x: g.M, y: g.tall ? 0.935 : g.land ? 0.92 : 0.93, w: g.CW, align: 'center' }));
            else if (logoAt === 'bottom') layers.push(WEB({ x: 0.5, y: logoY + g.fy(14), w: 0.5 - g.M, align: 'right' }));
            else layers.push(WEB({ x: g.M, y: g.tall ? 0.925 : 0.905, w: g.CW, align: center ? 'center' : 'left' }));
        }
        return { bg: PAGE, layers };
    }

    D.TEMPLATES = {
        statement: {
            label: 'Big statement', hint: 'A bold line in the brand\'s look',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.label, x: g.M, y: g.tall ? 0.24 : g.land ? 0.27 : 0.25, vcenter: g.VC });
                const head = HEAD({ text: s.headline, x: g.M, w: g.land ? 0.62 : g.CW, size: g.land ? 86 : g.tall ? 108 : 96, after: label.id, gap: 34 });
                const sub = SUB({ text: s.sub, x: g.M, w: g.land ? 0.56 : 0.8, after: head.id, gap: 38 });
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        LOGO({ x: g.M, y: g.tall ? 0.07 : 0.075 }),
                        label, head, sub,
                        WEB({ x: g.M, y: g.tall ? 0.92 : 0.9, w: g.CW }),
                    ],
                };
            },
        },
        trivia: {
            label: 'Did you know?', hint: 'The brand\'s own trivia card',
            make(W, H, s) {
                const g = geo(W, H);
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        LOGO({ x: g.M, y: g.land ? 0.1 : 0.075, w: g.land ? 0.24 : 0.44 }),
                        { id: uid(), type: 'card', name: 'Trivia card', role: 'trivia', variant: 'trivia', x: g.land ? 0.32 : 0.07, y: g.land ? 0.14 : (g.tall ? 0.28 : 0.22), w: g.land ? 0.62 : 0.86, size: g.land ? 0.95 : 1.12, label: '', body: s.trivia, answer: '', vcenter: g.land ? [0.1, 0.9] : g.VC },
                        WEB({ x: g.M, y: g.tall ? 0.92 : 0.9, w: g.CW, align: g.land ? 'left' : 'center' }),
                    ],
                };
            },
        },
        tips: {
            label: 'Tips list', hint: 'A title and three numbered tips',
            make(W, H, s) {
                const g = geo(W, H);
                const colX = g.land ? 0.47 : g.M, colW = g.land ? 0.475 : g.CW;
                const label = LABEL({ text: s.tipsLabel, x: g.M, y: g.land ? 0.2 : (g.tall ? 0.15 : 0.14), vcenter: g.land ? [0.16, 0.82] : [g.tall ? 0.13 : 0.15, 0.87] });
                const head = HEAD({ text: s.tipsHead, x: g.M, w: g.land ? 0.37 : g.CW, size: g.land ? 66 : 76, after: label.id, gap: 30 });
                const layers = [LOGO({ x: g.M, y: g.land ? 0.08 : 0.055, size: 44, w: g.land ? 0.36 : 0.44 }), label, head];
                let prev = g.land ? null : head.id;
                (s.tips || []).slice(0, 3).forEach((tip, i) => {
                    const [card, badge, text] = badgeRow(g, colX, colW, String(i + 1), tip, prev, prev ? (i === 0 ? 46 : 22) : 0, { role: 'point' + (i + 1), name: 'Tip ' + (i + 1), size: g.land ? 34 : 38 });
                    if (!prev) {
                        badge.y = 0.12;
                        text.y = 0.12 + g.fy(30 + Math.max(0, (60 - 34 * 1.28) / 2));
                        delete badge.after;
                        delete text.after;
                        badge.vcenter = [0.08, 0.92];
                        text.with = badge.id;
                    }
                    layers.push(card, badge, text);
                    prev = card.id;
                });
                layers.push(WEB({ x: g.M, y: g.tall ? 0.93 : 0.91, w: g.CW, align: g.land ? 'left' : 'left' }));
                return { bg: PAGE, layers };
            },
        },
        announce: {
            label: 'Big news', hint: 'An announcement: a headline, words and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.newLabel, x: g.M, y: g.land ? 0.18 : (g.tall ? 0.18 : 0.17), vcenter: g.VC });
                const head = HEAD({ text: s.announce, x: g.M, w: g.land ? 0.42 : g.CW, size: g.land ? 76 : (g.tall ? 96 : 86), after: label.id, gap: 30 });
                const px = g.land ? 0.52 : g.M, pw = g.land ? 0.425 : g.CW;
                const body = T({ name: 'Body', role: 'body', text: s.body, x: px + g.fx(48), w: pw - g.fx(96), size: g.land ? 34 : 38, weight: 500, font: 'body', color: 'k.panelInk', lh: 1.38, after: g.land ? null : head.id, gap: 100, y: g.land ? 0.24 : 0 });
                const cta = BUTTON({ text: s.cta, x: px + g.fx(48), w: pw - g.fx(96), after: body.id, gap: 36 });
                const card = PANEL({ x: px, w: pw, wrap: [body.id, cta.id], pad: 48, padBottom: 52 });
                if (g.land) body.vcenter = [0.14, 0.86];
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        LOGO({ x: g.M, y: 0.06, w: g.land ? 0.36 : 0.44 }),
                        label, head, card, body, cta,
                        WEB({ x: g.M, y: g.tall ? 0.93 : 0.91, w: g.CW, align: g.land ? 'left' : 'left' }),
                    ],
                };
            },
        },
        photo: {
            label: 'Photo + headline', hint: 'Your photo, words on top',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.photoLabel, x: g.M, y: g.land ? 0.5 : (g.tall ? 0.58 : 0.56) });
                const head = HEAD({ text: s.photoHead, x: g.M, w: g.land ? 0.66 : g.CW, size: g.land ? 76 : 88, color: 'k.onDark', shadow: true, after: label.id, gap: 26 });
                return {
                    bg: { fill: 'black' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Shade', x: 0, y: g.land ? 0.25 : 0.35, w: 1, h: g.land ? 0.75 : 0.65, fill: 'black@0', fill2: 'black@0.86', angle: 90 }),
                        LOGO({ x: g.M, y: 0.06, white: 'light' }),
                        label, head,
                        WEB({ x: g.M, y: g.tall ? 0.93 : 0.91, w: g.CW, color: 'white@0.85' }),
                    ],
                };
            },
        },
        stat: {
            label: 'Big number', hint: 'One figure everyone remembers',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.statLabel, x: g.M, y: g.land ? 0.2 : (g.tall ? 0.22 : 0.18), vcenter: g.VC });
                const num = T({ name: 'Number', role: 'number', text: '*' + s.number + '*', x: g.M, w: g.land ? 0.5 : g.CW, size: g.land ? 190 : (g.tall ? 270 : 240), weight: 900, lh: 1, after: label.id, gap: 18 });
                const head = HEAD({ text: s.numberLabel, x: g.land ? 0.5 : g.M, w: g.land ? 0.44 : 0.84, size: g.land ? 54 : 60, weight: 800, lh: 1.14, after: g.land ? null : num.id, gap: 26, y: g.land ? 0.36 : 0 });
                const src = SUB({ name: 'Source', text: s.source, x: g.land ? 0.5 : g.M, w: g.land ? 0.44 : 0.8, size: 30, after: head.id, gap: 26 });
                if (g.land) head.vcenter = g.VC;
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        LOGO({ x: g.M, y: 0.07, w: g.land ? 0.36 : 0.44 }),
                        label, num, head, src,
                        WEB({ x: g.M, y: g.tall ? 0.93 : 0.91, w: g.CW }),
                    ],
                };
            },
        },
        quote: {
            label: 'Testimonial', hint: 'A quote, a name, five stars',
            make(W, H, s) {
                const g = geo(W, H);
                const top = g.land ? 0.2 : (g.tall ? 0.28 : 0.24);
                const q = T({ name: 'Quote', role: 'quote', text: s.quote, x: g.M + g.fx(60), w: g.CW - g.fx(120), y: top, size: g.land ? 44 : 50, weight: 600, font: 'body', italic: true, color: 'k.panelInk', lh: 1.34, vcenter: g.land ? [0.22, 0.8] : [g.tall ? 0.22 : 0.24, 0.8] });
                const stars = T({ name: 'Stars', text: '★★★★★', x: g.M + g.fx(60), w: 0.6, size: 38, color: 'k.hl', hl: '', ls: 0.08, after: q.id, gap: 34 });
                const name = T({ name: 'Name', role: 'name', text: s.name, x: g.M + g.fx(60), w: g.CW - g.fx(120), size: 40, weight: 800, color: 'k.panelInk', after: stars.id, gap: 18 });
                const role = T({ name: 'Role', role: 'role', text: s.role, x: g.M + g.fx(60), w: g.CW - g.fx(120), size: 30, weight: 500, font: 'body', color: 'k.panelMuted', after: name.id, gap: 10 });
                const card = PANEL({ x: g.M, w: g.CW, wrap: [q.id, stars.id, name.id, role.id], pad: 60, padTop: 70 });
                return {
                    bg: PAGE,
                    layers: [
                        DECO({ x: g.land ? 0.68 : 0.62, y: g.land ? 0.66 : (g.tall ? 0.8 : 0.74), w: g.land ? 0.28 : 0.34, h: g.sq(g.land ? 0.28 : 0.34) * 0.75 }),
                        card, q, stars, name, role,
                        T({ name: 'Quote mark', text: '“', x: g.M + g.fx(40), y: top - g.fy(70) - g.fy(110), w: 0.3, size: g.land ? 190 : 230, weight: 900, font: 'body', color: 'k.hl', hl: '', lh: 1, with: q.id }),
                        LOGO({ x: g.M, y: g.tall ? 0.9 : 0.88 }),
                    ],
                };
            },
        },
        myth: {
            label: 'Myth vs fact', hint: 'Bust a common belief',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.mythLabel, x: g.M, y: g.land ? 0.12 : (g.tall ? 0.15 : 0.12), vcenter: g.land ? [0.1, 0.9] : [0.1, 0.86] });
                const head = HEAD({ text: s.mythHead, x: g.M, w: g.CW, size: g.land ? 64 : 76, after: label.id, gap: 28 });
                const layers = [LOGO(g.land ? { x: 0.5, y: 0.1, w: 0.445, align: 'right', size: 44 } : { x: g.M, y: g.tall ? 0.91 : 0.9 }), label, head];
                if (g.land) {
                    const colW = (g.CW - 0.03) / 2;
                    const a = badgeRow(g, g.M, colW, '✕', s.myth, head.id, 46, { tone: 'no', role: 'point1', name: 'Myth', size: 34 });
                    const b = badgeRow(g, g.M + colW + 0.03, colW, '✓', s.fact, head.id, 46, { tone: 'ok', role: 'point2', name: 'Fact', size: 36, cardTone: 'hl', text: { font: 'heading', weight: 800 } });
                    layers.push(...a, ...b);
                } else {
                    const a = badgeRow(g, g.M, g.CW, '✕', s.myth, head.id, 50, { tone: 'no', role: 'point1', name: 'Myth', size: 40 });
                    const b = badgeRow(g, g.M, g.CW, '✓', s.fact, a[0].id, 26, { tone: 'ok', role: 'point2', name: 'Fact', size: 44, cardTone: 'hl', text: { font: 'heading', weight: 800 } });
                    layers.push(...a, ...b);
                }
                return { bg: PAGE, layers };
            },
        },
        steps: {
            label: 'How it works', hint: 'Three steps, numbered',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.stepsLabel, x: g.M, y: g.land ? 0.12 : (g.tall ? 0.14 : 0.12), vcenter: g.land ? [0.1, 0.84] : [0.1, 0.86] });
                const head = HEAD({ text: s.stepsHead, x: g.M, w: g.CW, size: g.land ? 64 : 76, after: label.id, gap: 28 });
                const layers = [LOGO({ x: g.M, y: g.tall ? 0.91 : 0.9 }), label, head];
                const steps = (s.steps || []).slice(0, 3);
                if (g.tall) {
                    let prev = head.id;
                    steps.forEach(([title, desc], i) => {
                        const pad = 34;
                        const badge = BADGE({ text: String(i + 1), x: g.M + g.fx(pad), w: g.fx(64), size: 32, after: prev, gap: (i ? 24 : 50) + pad });
                        const tx = g.M + g.fx(pad + 64 + 26);
                        const t1 = T({ name: 'Step ' + (i + 1), role: 'point' + (i + 1), text: title, x: tx, w: g.M + g.CW - tx - g.fx(pad), size: 44, weight: 800, color: 'k.panelInk', after: prev, gap: (i ? 24 : 50) + pad });
                        const t2 = T({ name: 'Step ' + (i + 1) + ' text', text: desc, x: tx, w: g.M + g.CW - tx - g.fx(pad), size: 32, weight: 500, font: 'body', color: 'k.panelMuted', lh: 1.3, after: t1.id, gap: 10 });
                        const card = PANEL({ x: g.M, w: g.CW, wrap: [badge.id, t1.id, t2.id], pad });
                        layers.push(card, badge, t1, t2);
                        prev = card.id;
                    });
                } else {
                    const gapX = 0.025, colW = (g.CW - gapX * 2) / 3, pad = g.land ? 30 : 34;
                    steps.forEach(([title, desc], i) => {
                        const x = g.M + i * (colW + gapX);
                        const badge = BADGE({ text: String(i + 1), x: x + g.fx(pad), w: g.fx(60), size: 30, after: head.id, gap: 54 + pad });
                        const t1 = T({ name: 'Step ' + (i + 1), role: 'point' + (i + 1), text: title, x: x + g.fx(pad), w: colW - g.fx(pad * 2), size: g.land ? 38 : 40, weight: 800, color: 'k.panelInk', after: badge.id, gap: 24 });
                        const t2 = T({ name: 'Step ' + (i + 1) + ' text', text: desc, x: x + g.fx(pad), w: colW - g.fx(pad * 2), size: g.land ? 28 : 30, weight: 500, font: 'body', color: 'k.panelMuted', lh: 1.3, after: t1.id, gap: 12 });
                        const card = PANEL({ x, w: colW, wrap: [badge.id, t1.id, t2.id], pad, padBottom: pad + 6 });
                        layers.push(card, badge, t1, t2);
                    });
                }
                return { bg: PAGE, layers };
            },
        },
        checklist: {
            label: 'Checklist', hint: 'A list people save',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.checkLabel, x: g.M, y: g.land ? 0.14 : (g.tall ? 0.15 : 0.12), vcenter: g.land ? [0.16, 0.82] : [0.1, 0.86] });
                const head = HEAD({ text: s.checkHead, x: g.M, w: g.land ? 0.4 : g.CW, size: g.land ? 66 : 76, after: label.id, gap: 28 });
                const px = g.land ? 0.5 : g.M, pw = g.land ? 0.445 : g.CW, pad = 46;
                const layers = [LOGO({ x: g.M, y: g.tall ? 0.91 : 0.89, w: g.land ? 0.36 : 0.44 }), label, head];
                const items = [];
                let prev = g.land ? null : head.id;
                (s.checks || []).slice(0, 4).forEach((c, i) => {
                    const gap = i === 0 ? (g.land ? 0 : 50 + pad) : 26;
                    const b = BADGE({ text: '✓', tone: 'ok', x: px + g.fx(pad), w: g.fx(48), size: 24, after: prev, gap, y: 0.14 });
                    const t = T({ name: 'Item ' + (i + 1), role: i < 3 ? 'point' + (i + 1) : undefined, text: c, x: px + g.fx(pad + 48 + 22), w: pw - g.fx(pad * 2 + 48 + 22), size: g.land ? 34 : 38, weight: 600, font: 'body', color: 'k.panelInk', lh: 1.25, after: prev, gap: gap + 2, y: 0.14 + g.fy(2) });
                    if (!prev) {
                        delete b.after;
                        delete t.after;
                        b.vcenter = [0.12, 0.88];
                        t.with = b.id;
                    }
                    items.push(b, t);
                    prev = t.id;
                });
                const card = PANEL({ x: px, w: pw, wrap: items.map((L) => L.id), pad });
                layers.push(card, ...items);
                return { bg: PAGE, layers };
            },
        },
        question: {
            label: 'Question / poll', hint: 'Ask, two answers, comments',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.pollLabel, x: g.M, w: g.CW, align: 'center', y: g.land ? 0.1 : (g.tall ? 0.2 : 0.14), vcenter: g.land ? [0.08, 0.84] : [0.1, 0.84] });
                const head = HEAD({ text: s.question, x: g.M, w: g.CW, align: 'center', size: g.land ? 70 : 88, after: label.id, gap: 30 });
                const layers = [DECO({ x: 0.015, y: 0.015, w: g.land ? 0.2 : 0.26, h: g.sq(g.land ? 0.2 : 0.26) * 0.7 }), label, head];
                const bw = g.land ? 0.7 : g.CW, bx = (1 - bw) / 2;
                const a = badgeRow(g, bx, bw, 'A', s.optA, head.id, 54, { role: 'point1', name: 'Answer A', size: 40, text: { font: 'heading', weight: 800 } });
                const b = badgeRow(g, bx, bw, 'B', s.optB, a[0].id, 22, { role: 'point2', name: 'Answer B', size: 40, text: { font: 'heading', weight: 800 } });
                const foot = SUB({ name: 'Ask', text: s.pollFoot, x: g.M, w: g.CW, align: 'center', size: 34, after: b[0].id, gap: 46 });
                layers.push(...a, ...b, foot, LOGOC(g, { y: g.tall ? 0.9 : 0.88 }));
                return { bg: PAGE, layers };
            },
        },
        promo: {
            label: 'Promo / offer', hint: 'A big badge and a button',
            make(W, H, s) {
                const g = geo(W, H);
                const bw = g.land ? 0.36 : (g.tall ? 0.72 : 0.56);
                const bx = g.land ? 0.58 : (1 - bw) / 2, by = g.land ? 0.5 - g.sq(bw) / 2 : (g.tall ? 0.15 : 0.12);
                const size = g.land ? 120 : 150;
                const num = T({ name: 'Big number', role: 'number', text: s.promoNumber, x: bx, w: bw, y: by + g.sq(bw) / 2 - g.fy(size * 0.95) / 2 - g.fy(size * 0.05), size, weight: 900, color: 'k.btnInk', hl: '', align: 'center', lh: 0.95, rot: -8 });
                const burstId = uid();
                const head = HEAD({ text: s.promoHead, x: g.M, w: g.land ? 0.46 : g.CW, align: g.land ? 'left' : 'center', size: g.land ? 76 : 80, y: g.land ? 0.26 : by + g.sq(bw) + 0.05, after: g.land ? null : burstId, gap: 50, vcenter: g.land ? g.VC : null });
                num.with = burstId;
                const sub = SUB({ text: s.promoSub, x: g.M, w: g.land ? 0.46 : g.CW, align: g.land ? 'left' : 'center', after: head.id, gap: 22 });
                const cta = BUTTON({ text: s.cta, x: g.M, w: g.land ? 0.46 : g.CW, align: g.land ? 'left' : 'center', after: sub.id, gap: 40 });
                return {
                    bg: PAGE,
                    layers: [
                        DECO({ x: bx - 0.08, y: by - 0.05, w: bw + 0.16, h: g.sq(bw + 0.16) }),
                        S({ id: burstId, name: 'Burst', shape: 'burst', x: bx, y: by, w: bw, h: g.sq(bw), fill: 'k.btn', rot: -8, kitOutline: true, shadow: true, vcenter: g.land ? [0.1, 0.9] : [0.12, 0.9] }),
                        num, head, sub, cta,
                        LOGO({ x: g.M, y: g.land ? 0.08 : 0.05, size: 44 }),
                    ],
                };
            },
        },
        event: {
            label: 'Event', hint: 'Date, title, time and place',
            make(W, H, s) {
                const g = geo(W, H);
                const dw = g.land ? 0.15 : 0.24, dh = g.sq(dw) * 1.08, dy = g.land ? 0.16 : (g.tall ? 0.16 : 0.12);
                const dateId = uid();
                const head = HEAD({ text: s.eventTitle, x: g.land ? 0.27 : g.M, w: g.land ? 0.66 : g.CW, size: g.land ? 74 : 88, y: g.land ? 0.3 : dy + dh + 0.06, after: g.land ? null : dateId, gap: 60, vcenter: g.land ? [0.26, 0.86] : null });
                const det = SUB({ name: 'Details', role: 'details', text: s.eventDetails, x: g.land ? 0.27 : g.M, w: g.land ? 0.66 : g.CW, size: 38, weight: 600, color: 'k.ink', after: head.id, gap: 26 });
                const cta = BUTTON({ text: s.eventCta || (s.cta && s.cta.indexOf('Play') === 0 ? 'Join free' : 'Register now'), x: g.land ? 0.27 : g.M, w: 0.6, after: det.id, gap: 42 });
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        PANEL({ id: dateId, name: 'Date card', x: g.M, y: dy, w: dw, h: dh, vcenter: g.land ? null : [0.1, 0.9] }),
                        T({ name: 'Month', role: 'month', text: s.month, x: g.M, w: dw, y: dy + dh * 0.14, size: g.land ? 30 : 38, weight: 800, color: 'k.hl', hl: '', align: 'center', upper: true, ls: 0.1, with: dateId }),
                        T({ name: 'Day', role: 'day', text: s.day, x: g.M, w: dw, y: dy + dh * 0.36, size: g.land ? 80 : 120, weight: 900, color: 'k.panelInk', hl: '', align: 'center', lh: 1, with: dateId }),
                        LABEL({ text: s.eventLabel, x: g.land ? 0.27 : g.M + dw + 0.05, y: g.land ? 0.18 : dy + dh / 2 - g.fy(30 * 2.05) / 2, with: g.land ? null : dateId }),
                        head, det, cta,
                        LOGO(g.land ? { x: 0.5, y: 0.88, w: 0.445, align: 'right', size: 44 } : { x: g.M, y: g.tall ? 0.91 : 0.89 }),
                    ],
                };
            },
        },
        countdown: {
            label: 'Countdown', hint: 'Coming soon, days to go',
            make(W, H, s, look) {
                const g = geo(W, H);
                const label = LABEL({ text: s.cdLabel, x: g.M, w: g.CW, align: 'center', y: g.land ? 0.08 : (g.tall ? 0.16 : 0.1), vcenter: g.land ? [0.06, 0.84] : [0.08, 0.85] });
                const num = T({ name: 'Number', role: 'number', text: '*' + s.countdown + '*', x: g.M, w: g.CW, align: 'center', size: g.land ? 190 : (g.tall ? 330 : 280), weight: 900, lh: 0.98, after: label.id, gap: 16 });
                const unit = T({ name: 'Unit', text: s.cdUnit, x: g.M, w: g.CW, align: 'center', size: g.land ? 36 : 44, weight: 800, upper: true, ls: 0.18, hl: '', after: num.id, gap: 6 });
                const head = HEAD({ text: s.launchTitle, x: g.M, w: g.CW, align: 'center', size: g.land ? 60 : 72, after: unit.id, gap: 40 });
                const det = SUB({ name: 'Details', role: 'details', text: s.launchDetails, x: g.M, w: g.CW, align: 'center', size: 34, after: head.id, gap: 20 });
                return {
                    bg: PAGE,
                    layers: [
                        look === 'pro' ? DECO_TR(g) : DECO({ x: 0.1, y: g.land ? 0.05 : 0.08, w: 0.8, h: g.sq(0.8) * (g.land ? 0.6 : 0.7) }),
                        label, num, unit, head, det,
                        LOGOC(g, { y: g.tall ? 0.9 : 0.88 }),
                    ],
                };
            },
        },
        milestone: {
            label: 'Milestone / thanks', hint: 'Celebrate a big number',
            make(W, H, s, look) {
                const g = geo(W, H);
                const label = LABEL({ text: s.msLabel, x: g.M, w: g.CW, align: 'center', y: g.land ? 0.1 : (g.tall ? 0.22 : 0.16), vcenter: g.land ? [0.08, 0.84] : [0.1, 0.84] });
                const num = T({ name: 'Number', role: 'number', text: '*' + s.milestone + '*', x: g.M - 0.03, w: g.CW + 0.06, align: 'center', size: g.land ? 170 : (g.tall ? 230 : 210), weight: 900, lh: 1, after: label.id, gap: 16 });
                const head = HEAD({ text: s.milestoneText, x: g.M, w: g.CW, align: 'center', size: g.land ? 64 : 76, after: num.id, gap: 20 });
                const sub = SUB({ text: s.thanks, x: g.M, w: g.CW, align: 'center', size: 36, after: head.id, gap: 26 });
                return {
                    bg: PAGE,
                    layers: [
                        look === 'pro' ? DECO_TR(g) : DECO({ x: 0.04, y: g.land ? 0.02 : 0.06, w: 0.92, h: g.sq(0.92) * (g.land ? 0.55 : 0.62) }),
                        label, num, head, sub,
                        LOGOC(g, { y: g.tall ? 0.9 : 0.88 }),
                    ],
                };
            },
        },
        carousel: {
            label: 'Carousel cover', hint: 'A first slide that says swipe',
            make(W, H, s) {
                const g = geo(W, H);
                const label = LABEL({ text: s.carLabel, x: g.M, y: g.land ? 0.22 : (g.tall ? 0.26 : 0.24), vcenter: g.VC });
                const head = HEAD({ text: s.carousel, x: g.M, w: g.land ? 0.7 : g.CW, size: g.land ? 92 : (g.tall ? 124 : 112), lh: 1.02, after: label.id, gap: 32 });
                const swipe = BUTTON({ name: 'Swipe', text: s.swipe, x: g.M, w: 0.6, after: head.id, gap: 50 });
                const dots = [];
                for (let i = 0; i < 5; i++) {
                    const big = i === 0;
                    const dw = big ? g.fx(56) : g.fx(18);
                    dots.push(S({ name: 'Page dot', shape: 'pill', x: g.M + (i ? g.fx(56 + 14 + (i - 1) * 32) : 0), y: g.tall ? 0.94 : 0.92, w: dw, h: g.fy(18), fill: big ? 'k.btn' : 'k.muted@0.35' }));
                }
                return {
                    bg: PAGE,
                    layers: [
                        DECO({ x: g.land ? 0.68 : 0.52, y: g.land ? 0.5 : 0.62, w: g.land ? 0.3 : 0.46, h: g.sq(g.land ? 0.3 : 0.46) }),
                        LOGO({ x: g.M, y: 0.07 }),
                        label, head, swipe, ...dots,
                    ],
                };
            },
        },
        tipday: {
            label: 'Tip of the day', hint: 'One tip in a card',
            make(W, H, s) {
                const g = geo(W, H);
                const pad = 56;
                const top = g.land ? 0.2 : (g.tall ? 0.26 : 0.18);
                const badge = BADGE({ name: 'Icon', text: s.tipEmoji, x: g.M + g.fx(pad), w: g.fx(84), size: 42, y: top, vcenter: g.land ? [0.12, 0.8] : [0.14, 0.82] });
                const label = LABEL({ text: s.tipLabel, x: g.M + g.fx(pad), after: badge.id, gap: 34 });
                const tip = HEAD({ name: 'Tip', role: 'headline', text: s.tip, x: g.M + g.fx(pad), w: g.CW - g.fx(pad * 2), size: g.land ? 62 : 74, weight: 800, color: 'k.panelInk', lh: 1.12, after: label.id, gap: 30 });
                const card = PANEL({ x: g.M, w: g.CW, wrap: [badge.id, label.id, tip.id], pad, padBottom: pad + 6 });
                return {
                    bg: PAGE,
                    layers: [
                        DECO_TR(g),
                        card, badge, label, tip,
                        LOGO({ x: g.M, y: g.tall ? 0.9 : 0.87, w: 0.42, size: 44 }),
                        WEB({ x: 0.5, y: g.tall ? 0.912 : 0.885, w: 0.5 - g.M, align: 'right' }),
                    ],
                };
            },
        },
        compare: {
            label: 'Before / after', hint: 'Two photos side by side',
            make(W, H, s) {
                const g = geo(W, H);
                const head = HEAD({ text: s.compareHead, x: g.M, w: g.CW, align: 'center', size: g.land ? 60 : 72, y: g.land ? 0.06 : (g.tall ? 0.07 : 0.06), vcenter: [0.05, 0.88] });
                const layers = [head];
                const boxes = g.tall
                    ? [[g.M, g.CW, 0.32], [g.M, g.CW, 0.32]]
                    : [[g.M, (g.CW - 0.03) / 2, g.land ? 0.6 : 0.6], [0.5 + 0.015, (g.CW - 0.03) / 2, g.land ? 0.6 : 0.6]];
                let prev = head.id;
                boxes.forEach(([x, w, h], i) => {
                    const ref = g.tall ? prev : head.id;
                    const gap = g.tall && i ? 34 : 44;
                    const ph = P({ name: i ? 'After photo' : 'Before photo', role: i ? 'photo2' : 'photo', x, w, h, frame: 'kit', after: ref, gap });
                    layers.push(ph);
                    layers.push(LABEL({ name: i ? 'After' : 'Before', role: undefined, text: i ? s.after : s.before, x: x + 0.025, after: ref, gap: gap + 24 }));
                    prev = ph.id;
                });
                layers.push(LOGOC(g, { y: g.tall ? 0.93 : 0.91, size: 44 }));
                return { bg: PAGE, layers };
            },
        },
        split: {
            label: 'Photo + words', hint: 'A framed photo and a headline',
            make(W, H, s) {
                const g = geo(W, H);
                const photo = g.land ? P({ x: 0.04, y: 0.08, w: 0.44, h: 0.84, frame: 'kit' }) : P({ x: g.M, y: g.tall ? 0.06 : 0.06, w: g.CW, h: g.tall ? 0.4 : 0.38, frame: 'kit' });
                const head = HEAD({ text: s.splitHead, x: g.land ? 0.53 : g.M, w: g.land ? 0.42 : g.CW, size: g.land ? 66 : 76, y: g.land ? 0.2 : (g.tall ? 0.51 : 0.5), vcenter: g.land ? [0.12, 0.88] : [g.tall ? 0.5 : 0.48, 0.95] });
                const sub = SUB({ text: s.splitSub, x: g.land ? 0.53 : g.M, w: g.land ? 0.42 : g.CW, size: 36, after: head.id, gap: 22 });
                const cta = BUTTON({ text: s.cta, x: g.land ? 0.53 : g.M, w: 0.6, after: sub.id, gap: 38 });
                return {
                    bg: PAGE,
                    layers: [
                        photo, head, sub, cta,
                        LOGO({ x: g.land ? 0.53 : g.M, after: cta.id, gap: 54, size: 44 }),
                    ],
                };
            },
        },
        blank: {
            label: 'Blank brand page', hint: 'The brand page and logo only',
            make(W, H) {
                const g = geo(W, H);
                return { bg: PAGE, layers: [LOGOC(g, { y: 0.46, size: 66 })] };
            },
        },
    };

    // 2026-12-24 (the user: "when designing a post have an option to start from blank"): an empty page with nothing
    // on it, first in the gallery with the blank brand page (and the start screen's "Start from blank" button)
    D.TEMPLATES = Object.assign({
        empty: {
            label: 'Empty page', hint: 'Nothing on it: a plain white page to build on',
            make() {
                return { bg: { fill: 'white' }, layers: [] };
            },
        },
        blank: null,
    }, D.TEMPLATES);

    /** The gallery's groups (key, label, icon), in order. */
    D.GROUPS = [
        ['announce', 'Announce & sell', 'bx-rocket'], ['teach', 'Tips & how-to', 'bx-bulb'], ['data', 'Charts & numbers', 'bx-bar-chart-alt-2'],
        ['engage', 'Questions & fun', 'bx-conversation'], ['people', 'People & reviews', 'bx-star'], ['talk', 'You + speech bubbles', 'bx-message-rounded-dots'], ['photo', 'Photos', 'bx-image'],
        ['plan', 'Dates & schedules', 'bx-calendar'], ['ph', 'PH celebrations', 'bx-party'],
    ];
    const BASE_GROUPS = { empty: 'announce', statement: 'announce', blank: 'announce', announce: 'announce', promo: 'announce', trivia: 'teach', tips: 'teach', myth: 'teach', steps: 'teach', checklist: 'teach', carousel: 'teach', tipday: 'teach', stat: 'data', question: 'engage', milestone: 'engage', quote: 'people', photo: 'photo', compare: 'photo', split: 'photo', event: 'plan', countdown: 'plan' };
    Object.keys(BASE_GROUPS).forEach((key) => (D.TEMPLATES[key].group = BASE_GROUPS[key]));

    /** Template packs (studio-design-*.js) add theirs: { key: { label, hint, make(W, H, s, look), ai? } }. */
    D.addTemplates = function (group, defs) {
        Object.keys(defs).forEach((key) => {
            defs[key].group = defs[key].group || group;
            D.TEMPLATES[key] = defs[key];
        });
    };
    /** ...and their sample words, by theme key (anee, dragonscale, johntugare, salpakan, fridaytech) or 'generic'. */
    D.addSamples = function (map) {
        Object.keys(map).forEach((key) => {
            if (key === 'generic') Object.assign(GENERIC, map[key]);
            else SAMPLES[key] = Object.assign(SAMPLES[key] || {}, map[key]);
        });
    };
    /** The pieces a template pack builds with. */
    D.B = { uid, T, HEAD, SUB, LABEL, BUTTON, BADGE, S, PANEL, P, LOGO, LOGOC, DECO, DECO_TR, WEB, PAGE, geo, badgeRow, stack, column, CHART, TABLE, LIST, CAL };
    /** The drawing helpers a block pack draws with. */
    D._ = { kitOf, themeOf, brandOf, color, family, fontString, fillIn, layoutText, drawText, drawChip, chipSpec, drawPanel, sparkle, sparklePath, rr, softShadow, paint, mix, shade, luminance, picture };

    /** A new design document from a template. Keeps old texts and photos by role. */
    D.fromTemplate = function (key, W, H, old, brandId) {
        const tpl = D.TEMPLATES[key] || D.TEMPLATES.statement;
        const who = old ? { brandId: old.brandId, themeId: old.themeId } : { brandId, themeId: null };
        const made = tpl.make(W, H, samplesFor(themeOf(who).key), makeKit(themeOf(who)).look);
        // sizes follow the short side: a wide link image needs bigger words, a story a little
        const grow = W / H > 1.3 ? 1.2 : H / W > 1.5 ? 1.08 : 1;
        if (grow !== 1) {
            // (blocks on a story grow 16%: below)
            for (const L of made.layers) {
                if (L.type === 'text') L.size = Math.round((L.size || 60) * grow);
                else if (L.type === 'card') L.size = Math.round((L.size || 1) * (1 + (grow - 1) * 0.8) * 100) / 100;
                else if (L.type === 'logo') L.size = Math.round((L.size || 50) * (1 + (grow - 1) * 0.8));
                else if (D.blocks[L.type]) L.size = Math.round((L.size || 30) * (grow > 1.1 ? 1.3 : 1.16)); // lists and charts need more on wide and story canvases
            }
        }
        // a celebration's words are its own: they never carry over to or from another template
        const oldTpl = old && D.TEMPLATES[old.template];
        const keepWords = !!old && (old.template === key || (tpl.group !== 'ph' && !(oldTpl && oldTpl.group === 'ph')));
        const doc = Object.assign({ version: 2 }, old ? { brandId: old.brandId, themeId: old.themeId, sizeKey: old.sizeKey } : (brandId ? { brandId } : {}), { width: W, height: H, template: key, bg: made.bg, layers: made.layers });
        const newest = Array.from(photos.values()).sort((a, b) => b.id - a.id)[0];
        if (old) {
            const byRole = {};
            for (const L of old.layers || []) if (L.role) byRole[L.role] = L;
            for (const L of doc.layers) {
                const was = L.role && byRole[L.role];
                if (!was) continue;
                if (L.type === 'image' && was.mediaId) L.mediaId = was.mediaId;
                if (!keepWords || L.type !== was.type) continue;
                if (L.type === 'text') L.text = was.text;
                if (L.type === 'list') L.items = (was.items || []).slice();
                if (L.type === 'chart') L.data = JSON.parse(JSON.stringify(was.data || []));
                if (L.type === 'table') L.rows = JSON.parse(JSON.stringify(was.rows || []));
                if (L.type === 'card') {
                    L.body = was.body;
                    L.label = was.label;
                    L.answer = was.answer;
                }
            }
            if (old.bg && old.bg.mediaId && !doc.layers.some((L) => L.type === 'image')) doc.bg.mediaId = old.bg.mediaId;
        }
        for (const L of doc.layers) if (L.type === 'image' && !L.mediaId && newest) L.mediaId = newest.id;
        return doc;
    };

    /** AI words into the template's text roles (only where the AI gave something). */
    D.applyWords = function (doc, w) {
        const date = String(w.date || '').trim().split(/\s+/);
        const map = {
            label: w.label, headline: w.headline, sub: w.sub, body: w.body, cta: w.cta, hashtags: w.hashtags,
            number: w.number, quote: w.quote, name: w.name, role: w.role, details: w.details,
            month: date.length > 1 ? date[0] : '', day: date.length > 1 ? date[1] : '',
            point1: (w.points || [])[0], point2: (w.points || [])[1], point3: (w.points || [])[2],
        };
        for (const L of doc.layers) {
            if (L.type === 'text' && L.role && map[L.role]) {
                // a number shown big keeps its highlight
                L.text = L.role === 'number' && /^\*.*\*$/.test(String(L.text || '')) ? '*' + String(map[L.role]).replace(/\*/g, '') + '*' : map[L.role];
            }
            if (L.type === 'card' && (w.headline || w.body)) L.body = w.headline || w.body;
            // a list of points takes the AI's points (a marker or "Title — words" stays the template's)
            if (L.type === 'list' && L.role === 'points' && Array.isArray(w.points) && w.points.filter(Boolean).length) L.items = w.points.filter(Boolean).slice(0, 6);
        }
    };
})();
