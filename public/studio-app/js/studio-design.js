/*
 * DS AXIS Studio: the Post designer (Studio.D) — branded still images for
 * social media, from templates that take the company's colours, fonts and logo.
 *
 * A design (studio_projects.timeline when kind = design):
 *   { version, width, height, sizeKey, brandId, themeId, template,
 *     bg: { fill, fill2, angle, mediaId, tint, blur },
 *     layers: [ { id, type: text|shape|image|logo|card, name, x, y, w, h, rot, opacity, hidden, locked, ... } ] }
 * x, y, w, h are fractions of the canvas (x, y = top-left); sizes are pixels on
 * a 1080 short side. Colours are brand TOKENS (primary, accent, text, card,
 * cardText, label, labelText, stroke, white, black), optionally "@alpha"
 * (e.g. "stroke@0.7"), or plain hex: switching the company re-colours,
 * re-fonts and re-logos the whole design. Texts may hold {brand}, {website}
 * and {hashtags}.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const esc = Studio.esc;
    const clamp = Studio.clamp;
    const C = window.STUDIO_DESIGN;
    Studio.routes = C.routes;
    const D = Studio.D = {};

    const themes = new Map(C.themes.map((t) => [Number(t.id), t]));
    const brands = new Map(C.brands.map((b) => [Number(b.id), b]));
    const photos = new Map((C.photos || []).map((m) => [Number(m.id), m]));
    const TOKENS = ['primary', 'accent', 'text', 'card', 'cardText', 'label', 'labelText', 'stroke'];
    const NAMED = { white: '#ffffff', black: '#000000', transparent: 'rgba(0,0,0,0)' };

    // ------------------------------------------------------------------
    // Brand tokens
    // ------------------------------------------------------------------

    function brandOf(doc) {
        return brands.get(Number(doc.brandId)) || null;
    }
    function themeOf(doc) {
        const b = brandOf(doc);
        return themes.get(Number(doc.themeId)) || (b && themes.get(Number(b.themeId))) || C.themes[0];
    }
    D.themeOf = themeOf;

    function color(doc, value) {
        if (!value) return 'rgba(0,0,0,0)';
        let key = String(value);
        let alpha = null;
        const at = key.lastIndexOf('@');
        if (at > 0) {
            alpha = Number(key.slice(at + 1));
            key = key.slice(0, at);
        }
        const t = themeOf(doc);
        let c = (t.colors && t.colors[key]) || NAMED[key] || key;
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
    // Pictures (photos from the library, the company logo)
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
     * The company's logo. Without one, the theme's (made for the dark trivia
     * cards, so often white) only where the layer draws it white anyway;
     * elsewhere the name is written as a wordmark.
     */
    function logoUrl(doc, L) {
        const b = brandOf(doc);
        if (b && b.logoUrl) return b.logoUrl;
        return (L && L.white && themeOf(doc).logoUrl) || null;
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
        for (const L of doc.layers) {
            if (L.type === 'image' && L.mediaId) urls.push(photoUrl(L.mediaId));
            if (L.type === 'logo') urls.push(logoUrl(doc, L));
            if (L.type === 'card' && themeOf(doc).style && themeOf(doc).style.showLogo) urls.push(themeOf(doc).logoUrl);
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
        fams.forEach((f) => [400, 600, 700, 800, 900].forEach((w) => list.push(w + ' 40px "' + f + '"')));
        list.push('italic 600 40px "' + t.bodyFont + '"');
        return Promise.all(list.map((f) => document.fonts.load(f).catch(() => null)));
    };

    // ------------------------------------------------------------------
    // Drawing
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

    function cover(ctx, im, x, y, w, h, fit) {
        const s = fit === 'contain' ? Math.min(w / im.naturalWidth, h / im.naturalHeight) : Math.max(w / im.naturalWidth, h / im.naturalHeight);
        const dw = im.naturalWidth * s, dh = im.naturalHeight * s;
        ctx.drawImage(im, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh);
    }

    function rotateAbout(ctx, L, x, y, w, h) {
        if (L.rot) {
            ctx.translate(x + w / 2, y + h / 2);
            ctx.rotate(L.rot * Math.PI / 180);
            ctx.translate(-(x + w / 2), -(y + h / 2));
        }
    }

    function softShadow(ctx, u, strength) {
        ctx.shadowColor = 'rgba(0,0,0,' + (0.35 * (strength || 1)) + ')';
        ctx.shadowBlur = 30 * u;
        ctx.shadowOffsetY = 10 * u;
    }

    function fontString(doc, L, px) {
        return (L.italic ? 'italic ' : '') + (L.weight || 700) + ' ' + Math.max(1, Math.round(px)) + 'px "' + family(doc, L.font) + '", "Poppins", sans-serif';
    }

    /** Lines, size and box of a text layer. */
    function layoutText(ctx, doc, L, W, H, u) {
        const size = (Number(L.size) || 60) * u;
        ctx.font = fontString(doc, L, size);
        ctx.letterSpacing = ((Number(L.ls) || 0) * size).toFixed(2) + 'px';
        const hasBg = !!L.bg;
        const padX = hasBg ? (L.padX === undefined ? 0.7 : Number(L.padX)) * size : 0;
        const padY = hasBg ? (L.padY === undefined ? 0.4 : Number(L.padY)) * size : 0;
        let text = fillIn(doc, L.text);
        if (L.upper) text = text.toUpperCase();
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
        const lh = size * (Number(L.lh) || 1.2);
        const h = lines.length * lh + padY * 2 - (lh - size) * 0.35;
        return { size, lines, lh, padX, padY, x, y: L.y * H, w: boxW, h };
    }

    function drawText(ctx, doc, L, W, H, u, bounds) {
        const t = layoutText(ctx, doc, L, W, H, u);
        if (bounds) bounds.set(L.id, { x: t.x, y: t.y, w: t.w, h: t.h, rot: L.rot || 0 });
        rotateAbout(ctx, L, t.x, t.y, t.w, t.h);
        if (L.bg) {
            ctx.save();
            if (L.bgShadow) softShadow(ctx, u, 0.7);
            ctx.fillStyle = paint(ctx, doc, { fill: L.bg, fill2: L.bg2, angle: 0 }, t.x, t.y, t.w, t.h);
            R.roundRect(ctx, t.x, t.y, t.w, t.h, L.pill ? t.h / 2 : (Number(L.radius) || 0) * u);
            ctx.fill();
            ctx.restore();
        }
        ctx.textBaseline = 'top';
        const space = ctx.measureText(' ').width;
        if (L.shadow) {
            ctx.shadowColor = 'rgba(0,0,0,.5)';
            ctx.shadowBlur = 18 * u;
            ctx.shadowOffsetY = 5 * u;
        }
        const stroke = L.stroke && Number(L.stroke.w) > 0;
        if (stroke) {
            ctx.lineJoin = 'round';
            ctx.lineWidth = Number(L.stroke.w) * u;
            ctx.strokeStyle = color(doc, L.stroke.color || 'stroke');
        }
        const inner = t.w - t.padX * 2;
        const base = color(doc, L.color || 'white');
        const hl = color(doc, L.hl || 'accent');
        t.lines.forEach((line, i) => {
            let lx = t.x + t.padX + (L.align === 'center' ? (inner - line.width) / 2 : L.align === 'right' ? inner - line.width : 0);
            const ly = t.y + t.padY + i * t.lh;
            line.words.forEach((word, wi) => {
                if (wi > 0 && !word.glue) lx += space; // "*grass*," keeps its comma close
                if (stroke) ctx.strokeText(word.w, lx, ly);
                ctx.fillStyle = word.hl ? hl : base;
                ctx.fillText(word.w, lx, ly);
                lx += word.width;
            });
        });
        ctx.letterSpacing = '0px';
    }

    function shapePath(ctx, L, x, y, w, h, u) {
        ctx.beginPath();
        const s = L.shape || 'rect';
        if (s === 'ellipse' || s === 'ring') {
            ctx.ellipse(x + w / 2, y + h / 2, Math.abs(w / 2), Math.abs(h / 2), 0, 0, Math.PI * 2);
        } else if (s === 'pill') {
            R.roundRect(ctx, x, y, w, h, Math.min(w, h) / 2);
        } else if (s === 'triangle') {
            ctx.moveTo(x + w / 2, y);
            ctx.lineTo(x + w, y + h);
            ctx.lineTo(x, y + h);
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
            R.roundRect(ctx, x, y, w, h, (Number(L.radius) || 0) * u);
        }
    }

    function drawShape(ctx, doc, L, W, H, u, bounds) {
        const x = L.x * W, y = L.y * H, w = L.w * W, h = L.h * H;
        if (bounds) bounds.set(L.id, { x, y, w, h, rot: L.rot || 0 });
        rotateAbout(ctx, L, x, y, w, h);
        if (L.shape === 'line') {
            ctx.strokeStyle = color(doc, L.fill);
            ctx.lineWidth = Math.max(1, h);
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo(x + h / 2, y + h / 2);
            ctx.lineTo(x + w - h / 2, y + h / 2);
            ctx.stroke();
            return;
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
        if (L.stroke && Number(L.stroke.w) > 0) {
            ctx.lineWidth = Number(L.stroke.w) * u;
            ctx.strokeStyle = color(doc, L.stroke.color || 'white');
            ctx.stroke();
        }
    }

    function drawImage(ctx, doc, L, W, H, u, bounds, editing) {
        const x = L.x * W, y = L.y * H, w = L.w * W, h = L.h * H;
        if (bounds) bounds.set(L.id, { x, y, w, h, rot: L.rot || 0 });
        rotateAbout(ctx, L, x, y, w, h);
        const im = picture(photoUrl(L.mediaId));
        const radius = L.circle ? Math.min(w, h) / 2 : (Number(L.radius) || 0) * u;
        const clipPath = () => {
            ctx.beginPath();
            if (L.circle) ctx.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2);
            else R.roundRect(ctx, x, y, w, h, radius);
        };
        if (!im) {
            if (!editing) return;
            ctx.save();
            clipPath();
            ctx.fillStyle = 'rgba(140,150,170,.35)';
            ctx.fill();
            ctx.fillStyle = 'rgba(255,255,255,.85)';
            ctx.font = '600 ' + Math.round(Math.max(14, Math.min(w, h) * 0.07)) + 'px Poppins, sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(L.mediaId ? 'Loading…' : '＋ Photo', x + w / 2, y + h / 2);
            ctx.restore();
            return;
        }
        if (L.shadow) {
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
        cover(ctx, im, x, y, w, h, L.fit);
        ctx.restore();
        if (L.border && Number(L.border.w) > 0) {
            clipPath();
            ctx.lineWidth = Number(L.border.w) * u;
            ctx.strokeStyle = color(doc, L.border.color || 'white');
            ctx.stroke();
        }
    }

    function drawLogo(ctx, doc, L, W, H, u, bounds) {
        const x = L.x * W, y = L.y * H, w = L.w * W;
        const im = picture(logoUrl(doc, L));
        if (im) {
            const h = w * im.naturalHeight / im.naturalWidth;
            if (bounds) bounds.set(L.id, { x, y, w, h, rot: L.rot || 0 });
            rotateAbout(ctx, L, x, y, w, h);
            if (L.white) ctx.filter = 'brightness(0) invert(1)';
            ctx.drawImage(im, x, y, w, h);
            ctx.filter = 'none';
            return;
        }
        // No logo uploaded: the company's name as a wordmark.
        const b = brandOf(doc);
        const name = b ? b.name : 'Brand';
        const t = themeOf(doc);
        let px = 80 * u;
        ctx.font = '800 ' + px + 'px "' + t.headingFont + '", Poppins, sans-serif';
        const tw = ctx.measureText(name).width;
        px = Math.max(8, px * Math.min(1, w / Math.max(1, tw)));
        ctx.font = '800 ' + px + 'px "' + t.headingFont + '", Poppins, sans-serif';
        const h = px * 1.2;
        if (bounds) bounds.set(L.id, { x, y, w, h, rot: L.rot || 0 });
        rotateAbout(ctx, L, x, y, w, h);
        ctx.textBaseline = 'top';
        ctx.fillStyle = L.white ? '#ffffff' : color(doc, 'primary');
        ctx.fillText(name, x, y + px * 0.1);
    }

    /** The editor's theme cards (trivia, title, lower third, bubble, caption) at a top-left position. */
    function drawCard(ctx, doc, L, W, H, u, bounds) {
        const project = { width: W, height: H, themeId: themeOf(doc).id };
        const env = { theme: () => themeOf(doc), logo: () => cardLogo(doc), bounds: new Map() };
        const item = {
            id: L.id, type: 'text', start: 0, in: 0, out: 1000, speed: 1, opacity: 0,
            box: { x: L.x + L.w / 2, y: L.y, w: L.w, rot: L.rot || 0 },
            text: { variant: L.variant || 'trivia', label: fillIn(doc, L.label), body: fillIn(doc, L.body), answer: L.answer || '', revealAt: 0, size: Number(L.size) || 1, align: L.align, themeId: themeOf(doc).id, bar: false },
        };
        R.drawText(ctx, item, 100, project, env); // measures only (opacity 0)
        const b = env.bounds.get(L.id);
        const h = b ? b.h : 0;
        item.box.y = (L.y * H + h / 2) / H;
        item.opacity = L.opacity === undefined ? 1 : L.opacity;
        if (bounds && b) bounds.set(L.id, { x: L.x * W, y: L.y * H, w: b.w, h, rot: L.rot || 0 });
        ctx.globalAlpha = 1;
        R.drawText(ctx, item, 100, project, { theme: env.theme, logo: () => cardLogo(doc), bounds: null });
    }

    /** Draws the whole design. opts: { bounds: Map | null, editing: bool } */
    D.render = function (ctx, doc, opts) {
        opts = opts || {};
        const W = doc.width, H = doc.height, u = Math.min(W, H) / 1080;
        if (opts.bounds) opts.bounds.clear();
        ctx.save();
        ctx.setTransform(opts.scale || 1, 0, 0, opts.scale || 1, 0, 0);
        ctx.globalAlpha = 1;
        ctx.filter = 'none';
        const bg = doc.bg || { fill: 'primary' };
        ctx.fillStyle = paint(ctx, doc, bg, 0, 0, W, H);
        ctx.fillRect(0, 0, W, H);
        const bgImg = bg.mediaId ? picture(photoUrl(bg.mediaId)) : null;
        if (bgImg) {
            ctx.save();
            if (bg.blur) ctx.filter = 'blur(' + Math.round(bg.blur * u) + 'px)';
            cover(ctx, bgImg, 0, 0, W, H, 'cover');
            ctx.restore();
        }
        if (bg.tint && Number(bg.tintAlpha) > 0) {
            ctx.fillStyle = color(doc, bg.tint + '@' + bg.tintAlpha);
            ctx.fillRect(0, 0, W, H);
        }
        for (const L of doc.layers) {
            if (L.hidden) continue;
            ctx.save();
            ctx.globalAlpha = L.opacity === undefined ? 1 : clamp(Number(L.opacity), 0, 1);
            try {
                if (L.type === 'text') drawText(ctx, doc, L, W, H, u, opts.bounds);
                else if (L.type === 'shape') drawShape(ctx, doc, L, W, H, u, opts.bounds);
                else if (L.type === 'image') drawImage(ctx, doc, L, W, H, u, opts.bounds, opts.editing);
                else if (L.type === 'logo') drawLogo(ctx, doc, L, W, H, u, opts.bounds);
                else if (L.type === 'card') drawCard(ctx, doc, L, W, H, u, opts.bounds);
            } catch (e) {
                if (window.console) console.warn('Design: could not draw', L, e);
            }
            ctx.restore();
        }
        ctx.restore();
    };

    // ------------------------------------------------------------------
    // Templates (every one takes the company's colours, fonts and logo)
    // ------------------------------------------------------------------

    const uid = () => Studio.uid('l');
    const T = (p) => Object.assign({ id: uid(), type: 'text', name: 'Text', x: 0.08, y: 0.1, w: 0.84, size: 60, weight: 800, font: 'heading', color: 'white', align: 'left', lh: 1.15 }, p);
    const S = (p) => Object.assign({ id: uid(), type: 'shape', name: 'Shape', shape: 'rect', x: 0, y: 0, w: 1, h: 0.1, fill: 'primary' }, p);
    const P = (p) => Object.assign({ id: uid(), type: 'image', name: 'Photo', role: 'photo', mediaId: null, x: 0, y: 0, w: 1, h: 0.5, fit: 'cover' }, p);
    const LOGO = (p) => Object.assign({ id: uid(), type: 'logo', name: 'Logo', x: 0.08, y: 0.86, w: 0.2 }, p);
    const circleH = (w, W, H) => w * W / H; // a circle's height as a fraction of H

    D.TEMPLATES = {
        statement: {
            label: 'Big statement', hint: 'A bold line on the brand colours',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                return {
                    bg: { fill: 'primary', fill2: 'stroke', angle: 135 },
                    layers: [
                        S({ name: 'Circle', shape: 'ellipse', x: land ? 0.68 : 0.55, y: -0.15, w: land ? 0.42 : 0.65, h: circleH(land ? 0.42 : 0.65, W, H), fill: 'accent@0.16' }),
                        S({ name: 'Ring', shape: 'ring', x: -0.12, y: land ? 0.62 : 0.74, w: 0.34, h: circleH(0.34, W, H), fill: 'white@0.18', stroke: { w: 16 } }),
                        T({ role: 'label', name: 'Label', text: 'DID YOU KNOW?', x: 0.08, y: tall ? 0.16 : 0.12, w: 0.6, size: 30, color: 'stroke', bg: 'accent', pill: true, fitW: true, upper: true, ls: 0.06 }),
                        T({ role: 'headline', name: 'Headline', text: 'Big harvests start with *small* seeds.', x: 0.08, y: tall ? 0.27 : 0.25, w: land ? 0.62 : 0.84, size: land ? 92 : tall ? 108 : 96, weight: 900, hl: 'accent', lh: 1.06 }),
                        T({ role: 'sub', name: 'Sub-line', text: 'One short line that tells people more.', x: 0.08, y: tall ? 0.6 : land ? 0.66 : 0.64, w: land ? 0.6 : 0.8, size: 38, weight: 500, font: 'body', color: 'white@0.88', lh: 1.3 }),
                        LOGO({ x: 0.08, y: tall ? 0.88 : 0.84, w: land ? 0.14 : 0.22, white: true }),
                        T({ role: 'website', name: 'Website', text: '{website}', x: 0.5, y: tall ? 0.9 : 0.87, w: 0.42, size: 28, weight: 600, font: 'body', color: 'white@0.85', align: 'right' }),
                    ],
                };
            },
        },
        trivia: {
            label: 'Did you know?', hint: 'The trivia card of the brand',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                return {
                    bg: { fill: 'primary', fill2: 'stroke', angle: 160 },
                    layers: [
                        S({ name: 'Dot', shape: 'ellipse', x: 0.72, y: 0.04, w: 0.4, h: circleH(0.4, W, H), fill: 'white@0.08' }),
                        LOGO({ x: land ? 0.08 : 0.39, y: land ? 0.1 : (tall ? 0.08 : 0.07), w: land ? 0.14 : 0.22, white: true }),
                        { id: uid(), type: 'card', name: 'Trivia card', role: 'trivia', variant: 'trivia', x: land ? 0.3 : 0.07, y: land ? 0.16 : (tall ? 0.3 : 0.24), w: land ? 0.62 : 0.86, size: land ? 0.95 : 1.15, label: '', body: 'Rice is actually a type of *grass*, like wheat and corn.', answer: '' },
                        T({ role: 'website', name: 'Website', text: '{website}', x: 0.08, y: tall ? 0.9 : 0.88, w: 0.84, size: 30, weight: 600, font: 'body', color: 'white@0.8', align: 'center' }),
                    ],
                };
            },
        },
        announce: {
            label: 'Announcement', hint: 'New, label, words and a button',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                const band = land ? 1 : (tall ? 0.46 : 0.5);
                return {
                    bg: { fill: 'card' },
                    layers: [
                        S({ name: 'Colour block', x: 0, y: 0, w: land ? 0.55 : 1, h: band, fill: 'primary', fill2: 'stroke', angle: 120 }),
                        S({ name: 'Accent bar', x: land ? 0.55 : 0, y: land ? 0 : band, w: land ? 0.012 : 1, h: land ? 1 : 0.012, fill: 'accent' }),
                        T({ role: 'label', name: 'Label', text: 'NEW', x: 0.07, y: tall ? 0.12 : 0.1, w: 0.4, size: 30, color: 'stroke', bg: 'accent', pill: true, fitW: true, upper: true, ls: 0.08 }),
                        T({ role: 'headline', name: 'Headline', text: 'Introducing the *new* season planner', x: 0.07, y: tall ? 0.19 : 0.2, w: land ? 0.44 : 0.86, size: land ? 70 : 84, weight: 900, hl: 'accent', lh: 1.08 }),
                        T({ role: 'body', name: 'Body', text: 'Plan every task from planting to harvest in one place, made for Filipino farms.', x: land ? 0.6 : 0.07, y: land ? 0.2 : band + 0.06, w: land ? 0.34 : 0.86, size: 40, weight: 500, font: 'body', color: 'cardText', lh: 1.35 }),
                        T({ role: 'cta', name: 'Button', text: 'Learn more →', x: land ? 0.6 : 0.07, y: land ? 0.62 : (tall ? 0.72 : 0.78), w: 0.6, size: 36, weight: 700, font: 'body', color: 'white', bg: 'primary', pill: true, fitW: true, bgShadow: true }),
                        LOGO({ x: land ? 0.78 : 0.7, y: land ? 0.84 : (tall ? 0.9 : 0.86), w: land ? 0.16 : 0.22 }),
                    ],
                };
            },
        },
        photo: {
            label: 'Photo + headline', hint: 'Your photo, words on top',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                return {
                    bg: { fill: 'stroke', mediaId: null },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: 1, h: 1 }),
                        S({ name: 'Shade', x: 0, y: land ? 0.3 : 0.4, w: 1, h: land ? 0.7 : 0.6, fill: 'black@0', fill2: 'black@0.82', angle: 90 }),
                        LOGO({ x: 0.06, y: 0.06, w: land ? 0.14 : 0.2, white: true }),
                        T({ role: 'label', name: 'Label', text: 'FIELD NOTES', x: 0.07, y: land ? 0.5 : (tall ? 0.6 : 0.56), w: 0.5, size: 28, color: 'stroke', bg: 'accent', pill: true, fitW: true, upper: true, ls: 0.08 }),
                        T({ role: 'headline', name: 'Headline', text: 'What a *good* harvest looks like', x: 0.07, y: land ? 0.6 : (tall ? 0.66 : 0.63), w: land ? 0.7 : 0.86, size: land ? 76 : 88, weight: 900, hl: 'accent', lh: 1.06, shadow: true }),
                        T({ role: 'sub', name: 'Sub-line', text: '{website}', x: 0.07, y: land ? 0.86 : (tall ? 0.9 : 0.88), w: 0.86, size: 30, weight: 600, font: 'body', color: 'white@0.85' }),
                    ],
                };
            },
        },
        tips: {
            label: 'Tips list', hint: 'A title and three numbered tips',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                const top = tall ? 0.3 : land ? 0.34 : 0.32;
                const step = tall ? 0.16 : land ? 0.17 : 0.16;
                const dot = land ? 0.07 : 0.1;
                const layers = [
                    S({ name: 'Top bar', x: 0, y: 0, w: 1, h: 0.018, fill: 'accent' }),
                    T({ role: 'headline', name: 'Title', text: '3 tips for *better* harvests', x: 0.08, y: tall ? 0.1 : 0.09, w: land ? 0.6 : 0.84, size: land ? 68 : 80, weight: 900, color: 'cardText', hl: 'primary', lh: 1.08 }),
                ];
                ['Test your soil before planting.', 'Plant at the right time for your area.', 'Keep a simple record of every task.'].forEach((tip, i) => {
                    const y = top + i * step;
                    layers.push(S({ name: 'Number ' + (i + 1), shape: 'ellipse', x: 0.08, y, w: dot, h: circleH(dot, W, H), fill: 'primary' }));
                    layers.push(T({ name: 'Digit ' + (i + 1), text: String(i + 1), x: 0.08, y: y + circleH(dot, W, H) * 0.18, w: dot, size: land ? 40 : 52, weight: 900, color: 'white', align: 'center' }));
                    layers.push(T({ role: 'point' + (i + 1), name: 'Tip ' + (i + 1), text: tip, x: 0.08 + dot + 0.04, y: y + circleH(dot, W, H) * 0.12, w: 0.84 - dot - 0.04, size: land ? 36 : 42, weight: 600, font: 'body', color: 'cardText', lh: 1.25 }));
                });
                layers.push(S({ name: 'Footer', x: 0, y: tall ? 0.9 : 0.87, w: 1, h: tall ? 0.1 : 0.13, fill: 'primary' }));
                layers.push(LOGO({ x: 0.08, y: tall ? 0.925 : 0.905, w: land ? 0.12 : 0.18, white: true }));
                layers.push(T({ role: 'website', name: 'Website', text: '{website}', x: 0.45, y: tall ? 0.93 : 0.915, w: 0.47, size: 28, weight: 600, font: 'body', color: 'white', align: 'right' }));
                return { bg: { fill: 'card' }, layers };
            },
        },
        promo: {
            label: 'Promo / offer', hint: 'A big number, a button',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                const bw = land ? 0.42 : 0.7;
                return {
                    bg: { fill: 'primary', fill2: 'stroke', angle: 45 },
                    layers: [
                        S({ name: 'Burst', shape: 'burst', x: land ? 0.52 : 0.15, y: land ? 0.1 : (tall ? 0.18 : 0.12), w: bw, h: circleH(bw, W, H), fill: 'accent', rot: -8 }),
                        T({ role: 'number', name: 'Big number', text: '50% OFF', x: land ? 0.52 : 0.15, y: land ? 0.36 : (tall ? 0.3 : 0.32), w: bw, size: land ? 110 : 140, weight: 900, color: 'stroke', align: 'center', lh: 0.95, rot: -8 }),
                        T({ role: 'headline', name: 'Headline', text: 'This week *only*', x: 0.08, y: land ? 0.24 : (tall ? 0.6 : 0.66), w: land ? 0.42 : 0.84, size: land ? 76 : 72, weight: 900, align: land ? 'left' : 'center', hl: 'accent' }),
                        T({ role: 'sub', name: 'Sub-line', text: 'On every plan, for new members.', x: 0.08, y: land ? 0.5 : (tall ? 0.68 : 0.76), w: land ? 0.42 : 0.84, size: 36, weight: 500, font: 'body', color: 'white@0.9', align: land ? 'left' : 'center' }),
                        T({ role: 'cta', name: 'Button', text: 'Get it now', x: 0.08, y: land ? 0.68 : (tall ? 0.76 : 0.85), w: land ? 0.42 : 0.84, size: 36, weight: 800, font: 'body', color: 'primary', bg: 'white', pill: true, fitW: true, align: land ? 'left' : 'center', bgShadow: true }),
                        LOGO({ x: land ? 0.08 : 0.4, y: land ? 0.08 : (tall ? 0.06 : 0.04), w: land ? 0.14 : 0.2, white: true }),
                    ],
                };
            },
        },
        event: {
            label: 'Event', hint: 'Date, title, time and place',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                const dw = land ? 0.14 : 0.22;
                const dh = circleH(dw, W, H) * 1.05;
                return {
                    bg: { fill: 'stroke', fill2: 'primary', angle: 120 },
                    layers: [
                        S({ name: 'Stripe', x: land ? 0.62 : -0.2, y: land ? -0.2 : 0.62, w: land ? 0.6 : 1.4, h: land ? 1.4 : 0.6, fill: 'accent@0.14', rot: 18 }),
                        S({ name: 'Date box', x: 0.08, y: tall ? 0.12 : 0.1, w: dw, h: dh, fill: 'accent', radius: 26 }),
                        T({ role: 'month', name: 'Month', text: 'DEC', x: 0.08, y: (tall ? 0.12 : 0.1) + dh * 0.12, w: dw, size: land ? 32 : 40, weight: 800, color: 'stroke', align: 'center', upper: true }),
                        T({ role: 'day', name: 'Day', text: '12', x: 0.08, y: (tall ? 0.12 : 0.1) + dh * 0.36, w: dw, size: land ? 70 : 96, weight: 900, color: 'stroke', align: 'center', lh: 1 }),
                        T({ role: 'headline', name: 'Title', text: 'Free farm planning *workshop*', x: 0.08, y: tall ? 0.34 : (land ? 0.42 : 0.38), w: land ? 0.6 : 0.84, size: land ? 72 : 88, weight: 900, hl: 'accent', lh: 1.06 }),
                        T({ role: 'details', name: 'Details', text: '6:00 PM · Online · Free', x: 0.08, y: tall ? 0.62 : (land ? 0.72 : 0.68), w: 0.84, size: 38, weight: 600, font: 'body', color: 'white@0.9' }),
                        T({ role: 'cta', name: 'Button', text: 'Register now', x: 0.08, y: tall ? 0.7 : (land ? 0.82 : 0.78), w: 0.6, size: 34, weight: 800, font: 'body', color: 'stroke', bg: 'accent', pill: true, fitW: true }),
                        LOGO({ x: land ? 0.8 : 0.7, y: tall ? 0.9 : 0.86, w: land ? 0.13 : 0.22, white: true }),
                    ],
                };
            },
        },
        quote: {
            label: 'Testimonial', hint: 'A quote, a name, five stars',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                return {
                    bg: { fill: 'card' },
                    layers: [
                        S({ name: 'Side', x: 0, y: 0, w: land ? 0.02 : 1, h: land ? 1 : 0.02, fill: 'primary' }),
                        T({ name: 'Quote mark', text: '“', x: 0.07, y: tall ? 0.1 : 0.03, w: 0.3, size: land ? 220 : 300, weight: 900, color: 'accent', lh: 1 }),
                        T({ role: 'quote', name: 'Quote', text: 'It changed how we plan our whole farm. We finally know what comes next.', x: 0.08, y: tall ? 0.3 : 0.3, w: land ? 0.8 : 0.84, size: land ? 52 : 58, weight: 600, font: 'body', italic: true, color: 'cardText', lh: 1.3 }),
                        T({ name: 'Stars', text: '★★★★★', x: 0.08, y: tall ? 0.64 : (land ? 0.68 : 0.7), w: 0.5, size: 40, color: 'accent', ls: 0.1 }),
                        T({ role: 'name', name: 'Name', text: 'Juan Dela Cruz', x: 0.08, y: tall ? 0.69 : (land ? 0.78 : 0.77), w: 0.6, size: 40, weight: 800, color: 'primary' }),
                        T({ role: 'role', name: 'Role', text: 'Rice farmer, Nueva Ecija', x: 0.08, y: tall ? 0.73 : (land ? 0.86 : 0.83), w: 0.6, size: 30, weight: 500, font: 'body', color: 'cardText@0.7' }),
                        LOGO({ x: land ? 0.78 : 0.7, y: tall ? 0.9 : (land ? 0.82 : 0.86), w: land ? 0.14 : 0.22 }),
                    ],
                };
            },
        },
        stat: {
            label: 'Big number', hint: 'One figure everyone remembers',
            make(W, H) {
                const land = W / H > 1.3, tall = H / W > 1.5;
                return {
                    bg: { fill: 'primary', fill2: 'stroke', angle: 90 },
                    layers: [
                        S({ name: 'Ring', shape: 'ring', x: land ? 0.04 : 0.16, y: land ? 0.1 : (tall ? 0.2 : 0.1), w: land ? 0.4 : 0.68, h: circleH(land ? 0.4 : 0.68, W, H), fill: 'accent@0.35', stroke: { w: 18 } }),
                        T({ role: 'number', name: 'Number', text: '87%', x: land ? 0.04 : 0.08, y: land ? 0.3 : (tall ? 0.31 : 0.25), w: land ? 0.4 : 0.84, size: land ? 170 : 230, weight: 900, color: 'white', align: 'center', lh: 1 }),
                        T({ role: 'headline', name: 'Label', text: 'of farmers plan their season *on paper*', x: land ? 0.5 : 0.1, y: land ? 0.32 : (tall ? 0.6 : 0.68), w: land ? 0.44 : 0.8, size: land ? 56 : 56, weight: 800, align: land ? 'left' : 'center', hl: 'accent', lh: 1.15 }),
                        T({ role: 'sub', name: 'Source', text: 'Source: your survey', x: land ? 0.5 : 0.1, y: land ? 0.66 : (tall ? 0.75 : 0.84), w: land ? 0.44 : 0.8, size: 26, weight: 500, font: 'body', color: 'white@0.7', align: land ? 'left' : 'center' }),
                        LOGO({ x: land ? 0.5 : 0.4, y: land ? 0.82 : (tall ? 0.9 : 0.9), w: land ? 0.14 : 0.2, white: true }),
                    ],
                };
            },
        },
        split: {
            label: 'Split photo', hint: 'Half photo, half brand colour',
            make(W, H) {
                const land = W / H > 1.3;
                const half = land ? 0.5 : 0.52;
                return {
                    bg: { fill: 'primary' },
                    layers: [
                        P({ name: 'Photo', x: 0, y: 0, w: land ? half : 1, h: land ? 1 : half }),
                        S({ name: 'Accent line', x: land ? half : 0, y: land ? 0 : half, w: land ? 0.01 : 1, h: land ? 1 : 0.012, fill: 'accent' }),
                        T({ role: 'headline', name: 'Headline', text: 'From our farm to *your* table', x: land ? half + 0.05 : 0.08, y: land ? 0.2 : half + 0.06, w: land ? 0.42 : 0.84, size: land ? 68 : 80, weight: 900, hl: 'accent', lh: 1.06 }),
                        T({ role: 'sub', name: 'Sub-line', text: 'Fresh, local and planned with care.', x: land ? half + 0.05 : 0.08, y: land ? 0.56 : half + 0.27, w: land ? 0.42 : 0.84, size: 36, weight: 500, font: 'body', color: 'white@0.9' }),
                        T({ role: 'cta', name: 'Button', text: 'Order now', x: land ? half + 0.05 : 0.08, y: land ? 0.72 : half + 0.36, w: 0.5, size: 32, weight: 800, font: 'body', color: 'stroke', bg: 'accent', pill: true, fitW: true }),
                        LOGO({ x: land ? 0.82 : 0.7, y: land ? 0.86 : 0.9, w: land ? 0.13 : 0.22, white: true }),
                    ],
                };
            },
        },
        blank: {
            label: 'Blank', hint: 'Brand colour and logo only',
            make() {
                return { bg: { fill: 'primary', fill2: 'stroke', angle: 135 }, layers: [LOGO({ x: 0.4, y: 0.44, w: 0.2, white: true })] };
            },
        },
    };

    /** A new design document from a template. Keeps old texts and photos by role. */
    D.fromTemplate = function (key, W, H, old) {
        const tpl = D.TEMPLATES[key] || D.TEMPLATES.statement;
        const made = tpl.make(W, H);
        const doc = Object.assign({ version: 1 }, old ? { brandId: old.brandId, themeId: old.themeId, sizeKey: old.sizeKey } : {}, { width: W, height: H, template: key, bg: made.bg, layers: made.layers });
        const newest = Array.from(photos.values()).sort((a, b) => b.id - a.id)[0];
        if (old) {
            const byRole = {};
            for (const L of old.layers || []) if (L.role) byRole[L.role] = L;
            for (const L of doc.layers) {
                const was = L.role && byRole[L.role];
                if (!was) continue;
                if (L.type === 'text' && was.type === 'text') L.text = was.text;
                if (L.type === 'card' && was.type === 'card') {
                    L.body = was.body;
                    L.label = was.label;
                    L.answer = was.answer;
                }
                if (L.type === 'image' && was.mediaId) L.mediaId = was.mediaId;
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
            if (L.type === 'text' && L.role && map[L.role]) L.text = map[L.role];
            if (L.type === 'card' && (w.headline || w.body)) L.body = w.headline || w.body;
        }
    };
})();
