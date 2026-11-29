/*
 * DS AXIS Studio: the compositor (Studio.R). One function draws a frame of a
 * project at time t onto a 2D canvas; the editor's preview and the MP4
 * export both call it, so what is seen is what is exported.
 *
 * Project (JSON saved in studio_projects.timeline):
 *   { version, width, height, fps, background, themeId,
 *     tracks: [{ id, type: 'main'|'overlay'|'audio', name, muted, hidden, locked, items: [...] }] }
 * tracks[0] is drawn on top; the main track (the sequence) is the bottom layer.
 *
 * Item:
 *   { id, type: 'video'|'image'|'text'|'audio'|'sfx', mediaId?, sfx?,
 *     start (timeline s), in, out (source s; image/text: 0..length), speed,
 *     volume, muted, fadeIn, fadeOut,
 *     fit: 'cover'|'contain'|'blur', zoom, panX, panY          (main track)
 *     box: { x, y, w, rot } (centre and width as fractions of the frame) (overlays, texts)
 *     opacity, radius, filters: {brightness, contrast, saturate, grayscale, sepia, hue, blur}, look,
 *     enter: {type, dur}, exit: {type, dur}, sound (effect on enter),
 *     text: { variant, label, body, answer, revealAt, themeId, size, align, color } }
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const R = Studio.R = {};
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    // ------------------------------------------------------------------
    // Easing and the enter / exit effects
    // ------------------------------------------------------------------

    R.ease = {
        out: (t) => 1 - Math.pow(1 - t, 3),
        inOut: (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2),
        back: (t) => {
            const c1 = 1.70158, c3 = c1 + 1;
            return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2);
        },
        bounce: (t) => {
            const n1 = 7.5625, d1 = 2.75;
            if (t < 1 / d1) return n1 * t * t;
            if (t < 2 / d1) return n1 * (t -= 1.5 / d1) * t + 0.75;
            if (t < 2.5 / d1) return n1 * (t -= 2.25 / d1) * t + 0.9375;
            return n1 * (t -= 2.625 / d1) * t + 0.984375;
        },
        elastic: (t) => (t === 0 || t === 1 ? t : Math.pow(2, -10 * t) * Math.sin((t * 10 - 0.75) * ((2 * Math.PI) / 3)) + 1),
    };

    R.ENTER = {
        none: 'None', fade: 'Fade in', pop: 'Pop', zoom: 'Zoom in', 'slide-up': 'Slide up', 'slide-down': 'Slide down',
        'slide-left': 'Slide in from right', 'slide-right': 'Slide in from left', bounce: 'Drop & bounce', spin: 'Spin in',
        blur: 'Blur in', wipe: 'Wipe', typewriter: 'Typewriter (text)', elastic: 'Elastic',
    };
    R.EXIT = {
        none: 'None', fade: 'Fade out', pop: 'Pop out', zoom: 'Zoom out', 'slide-up': 'Slide up', 'slide-down': 'Slide down',
        'slide-left': 'Slide out left', 'slide-right': 'Slide out right', spin: 'Spin out', blur: 'Blur out', wipe: 'Wipe',
    };

    R.LOOKS = {
        none: { label: 'Original' },
        vivid: { label: 'Vivid', f: { saturate: 1.45, contrast: 1.12 } },
        warm: { label: 'Warm', f: { sepia: 0.25, saturate: 1.2, hue: -8 } },
        cool: { label: 'Cool', f: { saturate: 1.05, hue: 12, brightness: 1.03 } },
        bw: { label: 'Black & white', f: { grayscale: 1, contrast: 1.15 } },
        vintage: { label: 'Vintage', f: { sepia: 0.55, contrast: 0.92, brightness: 1.05, saturate: 0.85 } },
        drama: { label: 'Drama', f: { contrast: 1.35, saturate: 0.8, brightness: 0.95 } },
        fade: { label: 'Faded', f: { contrast: 0.82, brightness: 1.1, saturate: 0.8 } },
    };

    R.VARIANTS = {
        trivia: 'Trivia card', title: 'Big title', lower: 'Lower third', bubble: 'Speech bubble', caption: 'Caption', plain: 'Plain text',
    };

    R.len = (item) => Math.max(0.05, ((Number(item.out) || 0) - (Number(item.in) || 0)) / (Number(item.speed) || 1));
    R.end = (item) => (Number(item.start) || 0) + R.len(item);
    R.isActive = (item, t) => t >= item.start - 1e-6 && t < R.end(item) - 1e-6;
    R.isVisual = (item) => item.type === 'video' || item.type === 'image' || item.type === 'text';

    R.duration = function (project) {
        let d = 0;
        for (const track of project.tracks) {
            for (const item of track.items) d = Math.max(d, R.end(item));
        }
        return d;
    };

    /** How an item looks at time t because of its enter/exit effects. */
    R.anim = function (item, t, W, H) {
        const a = { alpha: 1, scale: 1, dx: 0, dy: 0, rot: 0, blur: 0, reveal: 1, wipe: 1 };
        const local = t - item.start;
        const len = R.len(item);
        const enter = item.enter || {};
        const exit = item.exit || {};
        if (enter.type && enter.type !== 'none' && enter.dur > 0) {
            const p = clamp(local / enter.dur, 0, 1);
            if (p < 1) R.applyEffect(a, enter.type, p, W, H, true);
        }
        if (exit.type && exit.type !== 'none' && exit.dur > 0) {
            const p = clamp((len - local) / exit.dur, 0, 1);
            if (p < 1) R.applyEffect(a, exit.type, p, W, H, false);
        }
        return a;
    };

    /** p: 0 (hidden) .. 1 (in place). */
    R.applyEffect = function (a, type, p, W, H, entering) {
        const e = R.ease.out(p);
        switch (type) {
            case 'fade': a.alpha *= p; break;
            case 'pop': a.scale *= entering ? Math.max(0, R.ease.back(p)) : e; a.alpha *= Math.min(1, p * 2.5); break;
            case 'zoom': a.scale *= entering ? 0.55 + 0.45 * e : 1 + 0.4 * (1 - e); a.alpha *= p; break;
            case 'elastic': a.scale *= Math.max(0, R.ease.elastic(p)); a.alpha *= Math.min(1, p * 3); break;
            case 'slide-up': a.dy += (entering ? 1 : -1) * (1 - e) * H * 0.22; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-down': a.dy += (entering ? -1 : 1) * (1 - e) * H * 0.22; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-left': a.dx += (entering ? 1 : -1) * (1 - e) * W * 0.6; a.alpha *= Math.min(1, p * 1.6); break;
            case 'slide-right': a.dx += (entering ? -1 : 1) * (1 - e) * W * 0.6; a.alpha *= Math.min(1, p * 1.6); break;
            case 'bounce': a.dy -= (1 - R.ease.bounce(p)) * H * 0.35; a.alpha *= Math.min(1, p * 4); break;
            case 'spin': a.rot += (1 - e) * (entering ? -200 : 200); a.scale *= e; a.alpha *= p; break;
            case 'blur': a.blur += (1 - p) * 24; a.alpha *= p; break;
            case 'wipe': a.wipe *= e; break;
            case 'typewriter': a.reveal *= p; break;
        }
    };

    R.filterString = function (item, extraBlur) {
        const f = Object.assign({}, (R.LOOKS[item.look] && R.LOOKS[item.look].f) || {}, item.filters || {});
        const parts = [];
        const num = (k, d) => (f[k] === undefined || f[k] === null ? d : Number(f[k]));
        if (num('brightness', 1) !== 1) parts.push('brightness(' + num('brightness', 1) + ')');
        if (num('contrast', 1) !== 1) parts.push('contrast(' + num('contrast', 1) + ')');
        if (num('saturate', 1) !== 1) parts.push('saturate(' + num('saturate', 1) + ')');
        if (num('grayscale', 0)) parts.push('grayscale(' + num('grayscale', 0) + ')');
        if (num('sepia', 0)) parts.push('sepia(' + num('sepia', 0) + ')');
        if (num('hue', 0)) parts.push('hue-rotate(' + num('hue', 0) + 'deg)');
        const blur = num('blur', 0) + (extraBlur || 0);
        if (blur > 0.1) parts.push('blur(' + blur.toFixed(1) + 'px)');
        return parts.length ? parts.join(' ') : 'none';
    };

    // ------------------------------------------------------------------
    // The frame
    // ------------------------------------------------------------------

    /** Visual tracks bottom-first: the main sequence, then overlays from the bottom of the list up. */
    R.drawOrder = function (project) {
        const visual = project.tracks.filter((t) => t.type !== 'audio');
        const main = visual.filter((t) => t.type === 'main');
        const others = visual.filter((t) => t.type !== 'main').reverse();
        return main.concat(others);
    };

    /**
     * env: { getSource(item) -> {el, w, h} | null, theme(id) -> theme, logo(theme) -> img|null,
     *        bounds: Map (filled with each drawn item's box, for picking) }
     */
    R.renderFrame = function (ctx, project, t, env) {
        const W = project.width, H = project.height;
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.globalAlpha = 1;
        ctx.filter = 'none';
        ctx.fillStyle = project.background || '#000000';
        ctx.fillRect(0, 0, W, H);
        if (env.bounds) env.bounds.clear();

        for (const track of R.drawOrder(project)) {
            if (track.hidden) continue;
            for (const item of track.items) {
                if (!R.isActive(item, t)) continue;
                try {
                    if (item.type === 'text') {
                        R.drawText(ctx, item, t, project, env);
                    } else if (item.type === 'video' || item.type === 'image') {
                        const src = env.getSource(item);
                        if (!src || !src.w || !src.h) continue;
                        if (track.type === 'main') R.drawMain(ctx, item, src, t, W, H, env);
                        else R.drawOverlay(ctx, item, src, t, W, H, env);
                    }
                } catch (e) {
                    // One broken item never blanks the whole frame.
                    if (window.console) console.warn('Studio: could not draw', item.id, e);
                }
            }
        }
        ctx.restore();
    };

    function withAnim(ctx, a, cx, cy) {
        ctx.translate(cx + a.dx, cy + a.dy);
        if (a.rot) ctx.rotate(a.rot * Math.PI / 180);
        if (a.scale !== 1) ctx.scale(Math.max(0.0001, a.scale), Math.max(0.0001, a.scale));
    }

    /** A clip of the main sequence: fills the frame (cover / contain / blurred backdrop), reframed by zoom and pan. */
    R.drawMain = function (ctx, item, src, t, W, H, env) {
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        const fit = item.fit || 'cover';
        const zoom = Number(item.zoom) || 1;
        const panX = item.panX === undefined ? 0.5 : Number(item.panX);
        const panY = item.panY === undefined ? 0.5 : Number(item.panY);
        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        withAnim(ctx, a, W / 2, H / 2);
        if (a.wipe < 1) {
            ctx.beginPath();
            ctx.rect(-W / 2, -H / 2, W * a.wipe, H);
            ctx.clip();
        }
        if (fit === 'blur') {
            const s = Math.max(W / src.w, H / src.h) * 1.08;
            ctx.filter = 'blur(' + Math.round(W / 22) + 'px) brightness(0.62)';
            ctx.drawImage(src.el, -src.w * s / 2, -src.h * s / 2, src.w * s, src.h * s);
        }
        const s = (fit === 'cover' ? Math.max(W / src.w, H / src.h) : Math.min(W / src.w, H / src.h)) * zoom;
        const dw = src.w * s, dh = src.h * s;
        const x = -W / 2 + (W - dw) * panX;
        const y = -H / 2 + (H - dh) * panY;
        ctx.filter = R.filterString(item, a.blur);
        ctx.drawImage(src.el, x, y, dw, dh);
        ctx.restore();
        if (env.bounds) env.bounds.set(item.id, { cx: W / 2, cy: H / 2, w: W, h: H, rot: 0, main: true });
    };

    /** A picture or video on top: placed by its box, keeps its own shape. */
    R.drawOverlay = function (ctx, item, src, t, W, H, env) {
        const box = item.box || { x: 0.5, y: 0.5, w: 0.5, rot: 0 };
        const w = box.w * W;
        const h = w * (src.h / src.w);
        const cx = box.x * W, cy = box.y * H;
        if (env.bounds) env.bounds.set(item.id, { cx, cy, w, h, rot: box.rot || 0 });
        const a = R.anim(item, t, W, H);
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;
        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        const radius = Math.min(w, h) / 2 * clamp(Number(item.radius) || 0, 0, 1);
        if (item.shadow) {
            ctx.save();
            ctx.shadowColor = 'rgba(0,0,0,.45)';
            ctx.shadowBlur = W * 0.03;
            ctx.shadowOffsetY = W * 0.01;
            ctx.fillStyle = '#000';
            roundRect(ctx, -w / 2, -h / 2, w, h, radius);
            ctx.fill();
            ctx.restore();
        }
        ctx.beginPath();
        roundRect(ctx, -w / 2, -h / 2, a.wipe < 1 ? w * a.wipe : w, h, radius);
        ctx.clip();
        ctx.filter = R.filterString(item, a.blur);
        ctx.drawImage(src.el, -w / 2, -h / 2, w, h);
        ctx.filter = 'none';
        if (item.border && item.border.w > 0) {
            ctx.lineWidth = item.border.w * (Math.min(W, H) / 1080);
            ctx.strokeStyle = item.border.color || '#ffffff';
            roundRect(ctx, -w / 2, -h / 2, w, h, radius);
            ctx.stroke();
        }
        ctx.restore();
    };

    function roundRect(ctx, x, y, w, h, r) {
        r = Math.max(0, Math.min(r || 0, Math.abs(w) / 2, Math.abs(h) / 2));
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }
    R.roundRect = roundRect;

    // ------------------------------------------------------------------
    // Text (trivia cards, titles, lower thirds...)
    // ------------------------------------------------------------------

    /** "Rice is *grass*" -> words with highlight flags (*...* is drawn in the accent colour). */
    R.words = function (text) {
        const out = [];
        let hl = false;
        String(text || '').split(/(\*)/).forEach((part) => {
            if (part === '*') {
                hl = !hl;
                return;
            }
            part.split(/(\n)/).forEach((seg) => {
                if (seg === '\n') {
                    out.push({ br: true });
                    return;
                }
                seg.split(/ +/).forEach((w) => {
                    if (w !== '') out.push({ w, hl });
                });
            });
        });
        return out;
    };

    /** Greedy wrap into lines no wider than maxW (ctx.font already set). */
    R.wrap = function (ctx, text, maxW) {
        const lines = [];
        let line = [], lineW = 0;
        const space = ctx.measureText(' ').width;
        for (const word of R.words(text)) {
            if (word.br) {
                lines.push({ words: line, width: lineW });
                line = [];
                lineW = 0;
                continue;
            }
            const ww = ctx.measureText(word.w).width;
            if (line.length && lineW + space + ww > maxW) {
                lines.push({ words: line, width: lineW });
                line = [];
                lineW = 0;
            }
            lineW += (line.length ? space : 0) + ww;
            line.push(Object.assign({ width: ww }, word));
        }
        if (line.length || !lines.length) lines.push({ words: line, width: lineW });
        return lines;
    };

    function drawLines(ctx, lines, x, y, maxW, lineH, align, color, hlColor, budget, stroke) {
        const space = ctx.measureText(' ').width;
        let used = 0;
        for (let li = 0; li < lines.length; li++) {
            const line = lines[li];
            let lx = align === 'left' ? x : align === 'right' ? x + maxW - line.width : x + (maxW - line.width) / 2;
            const ly = y + li * lineH;
            for (let wi = 0; wi < line.words.length; wi++) {
                const word = line.words[wi];
                let text = word.w;
                if (budget !== null) {
                    if (used >= budget) return;
                    if (used + text.length > budget) text = Array.from(text).slice(0, budget - used).join('');
                    used += word.w.length + 1;
                }
                if (stroke) {
                    ctx.strokeText(text, lx, ly);
                }
                ctx.fillStyle = word.hl ? hlColor : color;
                ctx.fillText(text, lx, ly);
                lx += word.width + space;
            }
        }
    }

    function charCount(lines) {
        let n = 0;
        for (const l of lines) for (const w of l.words) n += w.w.length + 1;
        return n;
    }

    function font(weight, px, family) {
        return weight + ' ' + Math.max(1, Math.round(px)) + 'px "' + family + '", "Poppins", sans-serif';
    }

    R.fontsFor = function (theme) {
        return [font(800, 40, theme.headingFont), font(700, 40, theme.bodyFont), font(600, 40, theme.bodyFont)];
    };

    function hexA(hex, alpha) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        if (!m) return hex;
        const n = parseInt(m[1], 16);
        return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + alpha + ')';
    }
    R.hexA = hexA;

    R.drawText = function (ctx, item, t, project, env) {
        const W = project.width, H = project.height;
        const tx = item.text || {};
        const theme = env.theme(tx.themeId || project.themeId);
        const c = Object.assign({}, theme.colors);
        if (tx.color) c.cardText = c.text = tx.color;
        if (tx.bg) c.card = tx.bg;
        const style = theme.style || {};
        // Sized by the frame's short side: a text keeps its size when the
        // project goes from 9:16 to 16:9 (the short side is 1080 in both).
        const u = (Math.min(W, H) / 1080) * (Number(tx.size) || 1);
        const box = item.box || { x: 0.5, y: 0.5, w: 0.8, rot: 0 };
        const w = box.w * W;
        const cx = box.x * W, cy = box.y * H;
        const align = tx.align || (tx.variant === 'lower' ? 'left' : 'center');
        const variant = tx.variant || 'trivia';
        const a = R.anim(item, t, W, H);
        const local = t - item.start;

        // Lay out first (needed for the box even when the item is invisible this frame).
        let layout;
        ctx.save();
        if (variant === 'trivia') layout = layoutTrivia(ctx, tx, theme, u, w, local, item);
        else if (variant === 'title') layout = layoutTitle(ctx, tx, theme, u, w);
        else if (variant === 'lower') layout = layoutLower(ctx, tx, theme, u, w);
        else if (variant === 'bubble') layout = layoutBubble(ctx, tx, theme, u, w);
        else if (variant === 'caption') layout = layoutCaption(ctx, tx, theme, u, w);
        else layout = layoutPlain(ctx, tx, theme, u, w);
        ctx.restore();

        if (env.bounds) env.bounds.set(item.id, { cx, cy, w: layout.w, h: layout.h, rot: box.rot || 0 });
        if (a.alpha <= 0.002 || a.scale <= 0.002) return;

        ctx.save();
        ctx.globalAlpha = clamp((item.opacity === undefined ? 1 : item.opacity) * a.alpha, 0, 1);
        withAnim(ctx, a, cx, cy);
        if (box.rot) ctx.rotate(box.rot * Math.PI / 180);
        if (a.blur > 0.1) ctx.filter = 'blur(' + a.blur.toFixed(1) + 'px)';
        if (a.wipe < 1) {
            ctx.beginPath();
            ctx.rect(-layout.w / 2 - 4 * u, -layout.h / 2 - 60 * u, (layout.w + 8 * u) * a.wipe, layout.h + 120 * u);
            ctx.clip();
        }
        ctx.textBaseline = 'top';
        const budget = a.reveal < 1 ? Math.floor(layout.chars * a.reveal) : null;
        layout.draw(ctx, -layout.w / 2, -layout.h / 2, c, style, align, budget, env.logo ? env.logo(theme) : null);
        ctx.restore();
    };

    function shadowOn(ctx, style, u, color) {
        if (style.shadow === false) return;
        ctx.shadowColor = color || 'rgba(0,0,0,.35)';
        ctx.shadowBlur = 34 * u;
        ctx.shadowOffsetY = 12 * u;
    }
    function shadowOff(ctx) {
        ctx.shadowColor = 'transparent';
        ctx.shadowBlur = 0;
        ctx.shadowOffsetY = 0;
    }

    function layoutTrivia(ctx, tx, theme, u, w, local, item) {
        const pad = 46 * u;
        const bodyPx = 54 * u;
        const labelPx = 32 * u;
        const lineH = bodyPx * 1.28;
        ctx.font = font(700, bodyPx, theme.bodyFont);
        const innerW = w - pad * 2 - 14 * u;
        const lines = R.wrap(ctx, tx.body || 'Your trivia here', innerW);
        const answer = String(tx.answer || '').trim();
        const revealAt = Number(tx.revealAt) || 0;
        let answerLines = [];
        const answerPx = 50 * u;
        if (answer) {
            ctx.font = font(800, answerPx, theme.headingFont);
            answerLines = R.wrap(ctx, answer, innerW - 70 * u);
        }
        const showAnswer = answer && (local === undefined || local >= revealAt);
        const answerH = answer ? answerLines.length * answerPx * 1.25 + 30 * u : 0;
        const pillH = 66 * u;
        const label = [theme.style && theme.style.emoji, (tx.label === undefined ? theme.triviaLabel : tx.label)].filter(Boolean).join('  ');
        // the text starts below the label pill (which straddles the card's top edge)
        const textTop = label ? pillH + 20 * u : pillH / 2 + pad * 0.7;
        const h = textTop + lines.length * lineH + answerH + pad * (answer ? 0.6 : 0.85);
        const chars = charCount(lines);
        return {
            w, h, chars,
            draw(ctx, x, y, c, style, align, budget, logo) {
                const r = (theme.radius || 24) * u;
                const top = y + pillH / 2;
                const cardH = h - pillH / 2;
                ctx.save();
                shadowOn(ctx, style, u);
                if (style.glow) {
                    ctx.shadowColor = hexA(c.primary, 0.8);
                    ctx.shadowBlur = 46 * u;
                    ctx.shadowOffsetY = 0;
                }
                ctx.globalAlpha *= style.cardOpacity === undefined ? 0.96 : style.cardOpacity;
                ctx.fillStyle = c.card;
                roundRect(ctx, x, top, w, cardH, r);
                ctx.fill();
                ctx.restore();
                // accent stripe down the left
                ctx.save();
                roundRect(ctx, x, top, w, cardH, r);
                ctx.clip();
                ctx.fillStyle = c.accent;
                ctx.fillRect(x, top, 14 * u, cardH);
                ctx.restore();
                if (style.glow) {
                    ctx.save();
                    ctx.lineWidth = 3 * u;
                    ctx.strokeStyle = c.primary;
                    roundRect(ctx, x, top, w, cardH, r);
                    ctx.stroke();
                    ctx.restore();
                }
                // the label pill across the top edge
                if (label) {
                    ctx.font = font(800, labelPx, theme.headingFont);
                    const pillW = ctx.measureText(label).width + 52 * u;
                    ctx.save();
                    shadowOn(ctx, style, u * 0.5);
                    ctx.fillStyle = c.label;
                    roundRect(ctx, x + pad * 0.8, y, pillW, pillH, pillH / 2);
                    ctx.fill();
                    ctx.restore();
                    ctx.fillStyle = c.labelText;
                    ctx.textBaseline = 'middle';
                    ctx.fillText(label, x + pad * 0.8 + 26 * u, y + pillH / 2 + 2 * u);
                    ctx.textBaseline = 'top';
                }
                if (logo && logo.naturalWidth) {
                    const lh = 52 * u, lw = lh * logo.naturalWidth / logo.naturalHeight;
                    ctx.drawImage(logo, x + w - lw - pad * 0.6, top + pad * 0.45, lw, lh);
                }
                ctx.font = font(700, bodyPx, theme.bodyFont);
                const textY = y + textTop;
                drawLines(ctx, lines, x + pad + 14 * u, textY, innerW, lineH, align, c.cardText, c.primary === c.card ? c.accent : c.primary, budget, false);
                if (showAnswer) {
                    const ay = textY + lines.length * lineH + 18 * u;
                    const since = local === undefined ? 1 : clamp((local - revealAt) / 0.45, 0, 1);
                    const s = Math.max(0.01, R.ease.back(since));
                    const ah = answerLines.length * answerPx * 1.25 + 16 * u;
                    ctx.save();
                    ctx.translate(x + w / 2, ay + ah / 2);
                    ctx.scale(s, s);
                    ctx.translate(-(x + w / 2), -(ay + ah / 2));
                    ctx.fillStyle = hexA(c.accent, 0.22);
                    roundRect(ctx, x + pad, ay - 8 * u, w - pad * 2, ah, 18 * u);
                    ctx.fill();
                    ctx.font = font(900, answerPx, theme.headingFont);
                    ctx.fillStyle = c.primary;
                    ctx.fillText('✓', x + pad + 18 * u, ay + 2 * u);
                    drawLines(ctx, answerLines, x + pad + 70 * u, ay, innerW - 70 * u, answerPx * 1.25, 'left', c.cardText, c.primary, null, false);
                    ctx.restore();
                }
            },
        };
    }

    function layoutTitle(ctx, tx, theme, u, w) {
        const px = 100 * u;
        const lineH = px * 1.08;
        ctx.font = font(900, px, theme.headingFont);
        const lines = R.wrap(ctx, tx.body || 'Big title', w);
        const label = String(tx.label || '').trim();
        const labelPx = 40 * u;
        const labelH = label ? labelPx * 1.6 : 0;
        const h = labelH + lines.length * lineH;
        return {
            w, h, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                if (label) {
                    ctx.font = font(800, labelPx, theme.headingFont);
                    const lw = ctx.measureText(label).width + 36 * u;
                    const lx = align === 'left' ? x : align === 'right' ? x + w - lw : x + (w - lw) / 2;
                    ctx.fillStyle = c.accent;
                    roundRect(ctx, lx, y, lw, labelPx * 1.35, 10 * u);
                    ctx.fill();
                    ctx.fillStyle = c.labelText && c.label === c.accent ? c.labelText : '#111111';
                    ctx.fillText(label, lx + 18 * u, y + labelPx * 0.2);
                }
                ctx.font = font(900, px, theme.headingFont);
                ctx.lineJoin = 'round';
                ctx.lineWidth = 14 * u;
                ctx.strokeStyle = c.stroke;
                shadowOn(ctx, style, u);
                drawLines(ctx, lines, x, y + labelH, w, lineH, align, c.text, c.accent, budget, true);
            },
        };
    }

    function layoutLower(ctx, tx, theme, u, w) {
        const namePx = 50 * u, subPx = 36 * u;
        ctx.font = font(800, namePx, theme.headingFont);
        const nameLines = R.wrap(ctx, tx.label || 'Name Here', w - 80 * u);
        ctx.font = font(600, subPx, theme.bodyFont);
        const subLines = String(tx.body || '').trim() ? R.wrap(ctx, tx.body, w - 80 * u) : [];
        const nameH = nameLines.length * namePx * 1.2 + 34 * u;
        const subH = subLines.length ? subLines.length * subPx * 1.25 + 26 * u : 0;
        return {
            w, h: nameH + subH, chars: charCount(nameLines) + charCount(subLines),
            draw(ctx, x, y, c, style, align, budget) {
                ctx.save();
                shadowOn(ctx, style, u);
                ctx.fillStyle = c.primary;
                roundRect(ctx, x, y, w, nameH, 12 * u);
                ctx.fill();
                ctx.restore();
                ctx.fillStyle = c.accent;
                ctx.fillRect(x, y, 16 * u, nameH + subH);
                ctx.font = font(800, namePx, theme.headingFont);
                drawLines(ctx, nameLines, x + 44 * u, y + 17 * u, w - 80 * u, namePx * 1.2, align, c.text, c.accent, budget, false);
                if (subLines.length) {
                    ctx.save();
                    ctx.globalAlpha *= 0.96;
                    ctx.fillStyle = c.card;
                    roundRect(ctx, x + 16 * u, y + nameH, w - 16 * u, subH, 10 * u);
                    ctx.fill();
                    ctx.restore();
                    ctx.font = font(600, subPx, theme.bodyFont);
                    drawLines(ctx, subLines, x + 44 * u, y + nameH + 13 * u, w - 80 * u, subPx * 1.25, align, c.cardText, c.primary, budget === null ? null : Math.max(0, budget - charCount(nameLines)), false);
                }
            },
        };
    }

    function layoutBubble(ctx, tx, theme, u, w) {
        const px = 52 * u, pad = 40 * u, lineH = px * 1.28, tail = 46 * u;
        ctx.font = font(700, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Hello!', w - pad * 2);
        const bodyH = lines.length * lineH + pad * 2;
        return {
            w, h: bodyH + tail, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                const r = Math.max(30 * u, (theme.radius || 24) * u * 1.4);
                ctx.save();
                shadowOn(ctx, style, u);
                ctx.fillStyle = c.card;
                roundRect(ctx, x, y, w, bodyH, r);
                ctx.fill();
                ctx.beginPath();
                ctx.moveTo(x + w * 0.18, y + bodyH - 2 * u);
                ctx.lineTo(x + w * 0.12, y + bodyH + tail);
                ctx.lineTo(x + w * 0.32, y + bodyH - 2 * u);
                ctx.closePath();
                ctx.fill();
                ctx.restore();
                ctx.font = font(700, px, theme.bodyFont);
                drawLines(ctx, lines, x + pad, y + pad, w - pad * 2, lineH, align, c.cardText, c.primary, budget, false);
            },
        };
    }

    function layoutCaption(ctx, tx, theme, u, w) {
        const px = 58 * u, lineH = px * 1.45;
        ctx.font = font(800, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Caption text', w - 40 * u);
        return {
            w, h: lines.length * lineH, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                ctx.font = font(800, px, theme.bodyFont);
                for (let i = 0; i < lines.length; i++) {
                    const lw = lines[i].width + 40 * u;
                    const lx = align === 'left' ? x : align === 'right' ? x + w - lw : x + (w - lw) / 2;
                    ctx.fillStyle = hexA(c.stroke, 0.72);
                    roundRect(ctx, lx, y + i * lineH, lw, lineH - 8 * u, 14 * u);
                    ctx.fill();
                }
                drawLines(ctx, lines, x + 20 * u, y + (lineH - px) / 2 - 4 * u, w - 40 * u, lineH, align, '#ffffff', c.accent, budget, false);
            },
        };
    }

    function layoutPlain(ctx, tx, theme, u, w) {
        const px = 68 * u, lineH = px * 1.2;
        ctx.font = font(800, px, theme.bodyFont);
        const lines = R.wrap(ctx, tx.body || 'Text', w);
        return {
            w, h: lines.length * lineH, chars: charCount(lines),
            draw(ctx, x, y, c, style, align, budget) {
                ctx.font = font(800, px, theme.bodyFont);
                ctx.shadowColor = 'rgba(0,0,0,.55)';
                ctx.shadowBlur = 18 * u;
                ctx.shadowOffsetY = 4 * u;
                drawLines(ctx, lines, x, y, w, lineH, align, c.text, c.accent, budget, false);
                shadowOff(ctx);
            },
        };
    }

    // ------------------------------------------------------------------
    // Picking (which item is under a point of the frame)
    // ------------------------------------------------------------------

    /** Is frame point (px, py) inside box b (rotated about its centre)? */
    R.inside = function (b, px, py, pad) {
        pad = pad || 0;
        const r = -(b.rot || 0) * Math.PI / 180;
        const dx = px - b.cx, dy = py - b.cy;
        const x = dx * Math.cos(r) - dy * Math.sin(r);
        const y = dx * Math.sin(r) + dy * Math.cos(r);
        return Math.abs(x) <= b.w / 2 + pad && Math.abs(y) <= b.h / 2 + pad;
    };
})();
