/**
 * Studio: styled letters and emoji for captions (2026-12-18, the user: "we wanna have the option
 * to format the texts similar to how yaytext formats it since texts cannot be normally formatted
 * in social media. also the ability to do a post that is 'text only' as well as a post with emojis").
 *
 * Social sites take no bold or italics, so the styles swap letters for Unicode's look-alike
 * letters (𝗯𝗼𝗹𝗱, 𝘪𝘵𝘢𝘭𝘪𝘤, 𝓈𝒸𝓇𝒾𝓅𝓉, 𝚖𝚘𝚗𝚘…) or add combining marks (u̲n̲d̲e̲r̲l̲i̲n̲e̲, s̶t̶r̶i̶k̶e̶). Every
 * textarea with data-textstyle gets a small bar above it (added when it appears on the page):
 * Bold / Italic / Underline / Strike, "More styles" (each shown on the words picked), "Plain"
 * (back to ordinary letters) and an emoji picker. Hashtags, @names and links in the words picked
 * stay plain, so they still work. Undo (Ctrl+Z) takes a change back.
 *
 * Studio.TextStyle.apply(text, key) / .plain(text) are the conversions (tests and other pages).
 */
(function () {
    'use strict';
    const Studio = window.Studio = window.Studio || {};
    const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // ---------------------------------------------------------------- the letters

    const A = 65, a = 97, ZERO = 48;
    /** A style from Unicode's Mathematical Alphanumeric Symbols: first code point of A, a, 0 (0 = none) and the letters Unicode keeps elsewhere. */
    const math = (upper, lower, digit, holes) => ({ upper, lower, digit, holes: holes || {} });
    const STYLES = {
        bold: { label: 'Bold', ...math(0x1D5D4, 0x1D5EE, 0x1D7EC) },
        italic: { label: 'Italic', ...math(0x1D608, 0x1D622, 0) },
        bolditalic: { label: 'Bold italic', ...math(0x1D63C, 0x1D656, 0x1D7EC) },
        serifbold: { label: 'Bold (serif)', ...math(0x1D400, 0x1D41A, 0x1D7CE) },
        serifitalic: { label: 'Italic (serif)', ...math(0x1D434, 0x1D44E, 0, { h: 0x210E }) },
        serifbolditalic: { label: 'Bold italic (serif)', ...math(0x1D468, 0x1D482, 0x1D7CE) },
        script: { label: 'Script', ...math(0x1D49C, 0x1D4B6, 0, { B: 0x212C, E: 0x2130, F: 0x2131, H: 0x210B, I: 0x2110, L: 0x2112, M: 0x2133, R: 0x211B, e: 0x212F, g: 0x210A, o: 0x2134 }) },
        boldscript: { label: 'Bold script', ...math(0x1D4D0, 0x1D4EA, 0) },
        fraktur: { label: 'Gothic', ...math(0x1D504, 0x1D51E, 0, { C: 0x212D, H: 0x210C, I: 0x2111, R: 0x211C, Z: 0x2128 }) },
        double: { label: 'Outline', ...math(0x1D538, 0x1D552, 0x1D7D8, { C: 0x2102, H: 0x210D, N: 0x2115, P: 0x2119, Q: 0x211A, R: 0x211D, Z: 0x2124 }) },
        mono: { label: 'Typewriter', ...math(0x1D670, 0x1D68A, 0x1D7F6) },
        circled: { label: 'Bubbles', circled: true },
        smallcaps: { label: 'Small caps', table: 'ᴀʙᴄᴅᴇꜰɢʜɪᴊᴋʟᴍɴᴏᴘǫʀꜱᴛᴜᴠᴡxʏᴢ' },
        underline: { label: 'Underline', mark: '̲' },
        strike: { label: 'Strikethrough', mark: '̶' },
    };
    const ORDER = ['bold', 'italic', 'bolditalic', 'serifbold', 'serifitalic', 'serifbolditalic', 'script', 'boldscript', 'fraktur', 'double', 'mono', 'circled', 'smallcaps', 'underline', 'strike'];
    const MARKS = /[̶̲]/g;

    /** Styled letter → plain letter, for every style (so a style can be swapped for another, or taken off). */
    const BACK = new Map();
    (function () {
        const put = (cp, ch) => { if (cp) BACK.set(String.fromCodePoint(cp), ch); };
        Object.keys(STYLES).forEach((k) => {
            const s = STYLES[k];
            for (let i = 0; i < 26; i++) {
                const U = String.fromCharCode(A + i), L = String.fromCharCode(a + i);
                if (s.upper) put(s.holes[U] || s.upper + i, U);
                if (s.lower) put(s.holes[L] || s.lower + i, L);
                if (s.circled) { put(0x24B6 + i, U); put(0x24D0 + i, L); }
                if (s.table) BACK.set(s.table[i], L);
            }
            for (let i = 0; i < 10; i++) {
                if (s.digit) put(s.digit + i, String(i));
            }
        });
        BACK.set('⓪', '0');
        for (let i = 1; i <= 9; i++) BACK.set(String.fromCodePoint(0x2460 + i - 1), String(i));
        BACK.delete('x'); // small caps keep a plain x
    })();

    /** Ordinary letters again (styles and underline / strike marks taken off). */
    function plain(text) {
        return Array.from(String(text).replace(MARKS, '')).map((ch) => BACK.get(ch) || ch).join('');
    }

    function styleChar(ch, s) {
        const c = ch.codePointAt(0);
        if (s.circled) {
            if (c >= A && c < A + 26) return String.fromCodePoint(0x24B6 + c - A);
            if (c >= a && c < a + 26) return String.fromCodePoint(0x24D0 + c - a);
            if (c === ZERO) return '⓪';
            if (c > ZERO && c <= ZERO + 9) return String.fromCodePoint(0x2460 + c - ZERO - 1);
            return ch;
        }
        if (s.table) {
            if (c >= A && c < A + 26) return s.table[c - A];
            if (c >= a && c < a + 26) return s.table[c - a];
            return ch;
        }
        if (c >= A && c < A + 26 && s.upper) return String.fromCodePoint(s.holes[ch] || s.upper + c - A);
        if (c >= a && c < a + 26 && s.lower) return String.fromCodePoint(s.holes[ch] || s.lower + c - a);
        if (c >= ZERO && c <= ZERO + 9 && s.digit) return String.fromCodePoint(s.digit + c - ZERO);
        return ch;
    }

    /** Hashtags, @names and links stay as they are, so they still work on the platforms. */
    const KEEP = /(https?:\/\/\S+|www\.\S+|[#@][\p{L}\p{N}_]+)/gu;
    const isEmoji = (ch) => /\p{Extended_Pictographic}|[\u{1F1E6}-\u{1F1FF}️‍]/u.test(ch);

    function styleRun(text, s) {
        if (s.mark) {
            // the mark after each letter, space and sign (not after a line break or an emoji)
            return Array.from(text).map((ch) => (ch === '\n' || ch === '\r' || isEmoji(ch) ? ch : ch + s.mark)).join('');
        }
        return Array.from(text).map((ch) => styleChar(ch, s)).join('');
    }

    /** The text in a style: what it was styled before is taken off first (underline and strike go on top of a letter style). */
    function apply(text, key) {
        const s = STYLES[key];
        if (!s) return String(text);
        const source = s.mark ? String(text).replace(MARKS, '') : plain(text);
        return source.split(KEEP).map((part, i) => (i % 2 ? part : styleRun(part, s))).join('');
    }

    // ---------------------------------------------------------------- the emoji

    const EMOJI = [
        ['Smileys', '😀 😃 😄 😁 😆 😅 🤣 😂 🙂 😉 😊 😇 🥰 😍 🤩 😘 😋 😜 🤪 🤗 🤭 🤫 🤔 🫡 😐 😏 😌 😴 😎 🤓 🧐 😮 😲 🥺 😢 😭 😤 😡 🤯 😱 🥳 😬 🙄 🫠 😅'],
        ['Hands', '👍 👎 👏 🙌 🙏 🤝 💪 👉 👈 👆 👇 ☝️ ✌️ 🤞 👌 🤙 👋 ✍️ 🫶 👀 🧠 🗣️ 👨‍🌾 👩‍🌾 🧑‍💻 👨‍👩‍👧 🧑‍🏫 🙋 🙋‍♂️ 🙋‍♀️'],
        ['Marks', '✅ ✔️ ❌ ⚠️ ❗ ❓ 💡 📌 📍 🔥 ⭐ 🌟 ✨ ⚡ 🎯 🚀 🏆 🥇 🎉 🎊 🎁 🔔 📣 📢 💬 💭 🔗 ➡️ ⬇️ ⬆️ 🔝 🆕 🆓 💯 ❤️ 🧡 💛 💚 💙 💜 🖤 🤍 ❤️‍🔥 1️⃣ 2️⃣ 3️⃣ 4️⃣ 5️⃣'],
        ['Farm', '🌱 🌿 🍃 🌾 🌽 🍅 🥬 🥕 🌶️ 🥒 🍆 🥭 🍌 🍍 🥥 🍚 🐔 🐓 🐄 🐖 🐐 🐟 🐝 🌻 🌸 🌳 🌴 ☀️ 🌧️ ⛈️ 🌈 💧 🪴 🚜 🧺 🪱'],
        ['Food', '☕ 🍵 🍜 🍲 🍳 🥚 🍞 🍰 🍫 🍦 🍉 🍓 🍎 🍊 🥑 🧄 🧅 🍗 🍖 🥤 🧋'],
        ['Work & tech', '💻 📱 ⌨️ 🖥️ 📊 📈 📉 🗓️ 📅 ⏰ ⌛ 📝 📚 🎓 💼 💰 💵 💸 🛒 🏪 🧾 📦 🚚 🔧 🛠️ ⚙️ 🧩 🤖 🎮 🕹️ 🎲 🎬 🎥 📸 🎙️ 🎧 🎵 🎶'],
        ['Places', '🇵🇭 🏝️ 🏖️ 🌊 ⛰️ 🏞️ 🏙️ 🚌 🛺 🛵 ✈️ 🏠 ⛪ 🎄 🎆 🎇 🏮 🗺️ 🧭'],
    ].map(([name, list]) => [name, list.split(' ').filter(Boolean)]);
    const RECENT_KEY = 'studio.emoji.recent';
    function recent() {
        try { return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]').filter((x) => typeof x === 'string').slice(0, 24); } catch (e) { return []; }
    }
    function remember(e) {
        try { localStorage.setItem(RECENT_KEY, JSON.stringify([e].concat(recent().filter((x) => x !== e)).slice(0, 24))); } catch (x) { /* private mode */ }
    }

    // ---------------------------------------------------------------- the bar

    /** Puts text in place of the words picked, keeping Ctrl+Z, then picks the new words. */
    function replace(ta, start, end, text, pick) {
        ta.focus();
        ta.setSelectionRange(start, end);
        let done = false;
        try { done = document.execCommand('insertText', false, text); } catch (e) { done = false; }
        if (!done || ta.value.slice(start, start + text.length) !== text) {
            ta.setRangeText(text, start, end, 'end');
            ta.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (pick) ta.setSelectionRange(start, start + text.length);
        else ta.setSelectionRange(start + text.length, start + text.length);
        ta.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /** The words picked, else the word at the caret (so a style lands without a careful drag). */
    function picked(ta) {
        let s = ta.selectionStart, e = ta.selectionEnd;
        if (s === e) {
            const v = ta.value;
            while (s > 0 && /\S/.test(v[s - 1])) s--;
            while (e < v.length && /\S/.test(v[e])) e++;
        }
        return { start: s, end: e, text: ta.value.slice(s, e) };
    }

    function restyle(ta, key) {
        const p = picked(ta);
        if (!p.text.trim()) {
            if (Studio.toast) Studio.toast('info', 'Pick the words to style first (drag over them), then press a style.');
            ta.focus();
            return;
        }
        replace(ta, p.start, p.end, key === 'plain' ? plain(p.text) : apply(p.text, key), true);
    }

    let openPop = null;
    function closePop() {
        if (openPop) {
            openPop.hidden = true;
            const btn = openPop._btn;
            if (btn) btn.setAttribute('aria-expanded', 'false');
            openPop = null;
        }
    }
    document.addEventListener('mousedown', (e) => { if (openPop && !openPop.contains(e.target) && e.target !== openPop._btn && !(openPop._btn && openPop._btn.contains(e.target))) closePop(); });
    // Escape closes the open picker only: caught first (capture), so a Bootstrap modal around it stays open
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape' || !openPop) return;
        e.stopPropagation();
        e.preventDefault();
        const b = openPop._btn;
        closePop();
        if (b) b.focus();
    }, true);

    function togglePop(pop, btn, fill) {
        if (openPop === pop) return closePop();
        closePop();
        if (fill) fill();
        pop.hidden = false;
        pop._btn = btn;
        btn.setAttribute('aria-expanded', 'true');
        openPop = pop;
    }

    function stylesHtml(sample) {
        const s = sample && sample.trim() ? Array.from(sample.trim()).slice(0, 22).join('') : 'Your words';
        return ORDER.map((k) => '<button type="button" class="ts-opt" data-ts="' + k + '" role="menuitem"><span class="ts-name">' + esc(STYLES[k].label) + '</span><span class="ts-show">' + esc(apply(s, k)) + '</span></button>').join('')
            + '<button type="button" class="ts-opt" data-ts="plain" role="menuitem"><span class="ts-name">Plain</span><span class="ts-show">' + esc(plain(s)) + '</span></button>'
            + '<div class="ts-note">Styled letters are look-alike characters: screen readers may read them oddly and search may not find them. Best on a few words, like a hook or a heading.</div>';
    }

    function emojiHtml() {
        const r = recent();
        const groups = (r.length ? [['Recent', r]] : []).concat(EMOJI);
        return groups.map(([name, list]) => '<div class="ts-eg"><div class="ts-eh">' + esc(name) + '</div><div class="ts-el">'
            + list.map((e) => '<button type="button" class="ts-e" data-emoji="' + esc(e) + '" aria-label="' + esc(e) + '">' + esc(e) + '</button>').join('') + '</div></div>').join('');
    }

    function attach(ta) {
        if (!ta || ta.dataset.tsOn) return;
        ta.dataset.tsOn = '1';
        const bar = document.createElement('div');
        bar.className = 'ts-bar' + (ta.dataset.textstyle === 'dark' ? ' is-dark' : '');
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Text style');
        bar.innerHTML = '<button type="button" class="ts-b" data-ts="bold" title="Bold (styled letters)" aria-label="Bold"><b>𝗕</b></button>'
            + '<button type="button" class="ts-b" data-ts="italic" title="Italic (styled letters)" aria-label="Italic"><i>𝘐</i></button>'
            + '<button type="button" class="ts-b" data-ts="underline" title="Underline" aria-label="Underline"><u>U</u></button>'
            + '<button type="button" class="ts-b" data-ts="strike" title="Strikethrough" aria-label="Strikethrough"><s>S</s></button>'
            + '<span class="ts-wrap"><button type="button" class="ts-b ts-more" data-pop="styles" aria-haspopup="menu" aria-expanded="false" title="More styles: script, gothic, typewriter, bubbles…">Aa <i class="bx bx-chevron-down"></i></button>'
            + '<div class="ts-pop ts-styles" role="menu" hidden></div></span>'
            + '<button type="button" class="ts-b" data-ts="plain" title="Back to plain letters" aria-label="Plain letters"><i class="bx bx-eraser"></i></button>'
            + '<span class="ts-sep" aria-hidden="true"></span>'
            + '<span class="ts-wrap"><button type="button" class="ts-b" data-pop="emoji" aria-haspopup="dialog" aria-expanded="false" title="Add an emoji" aria-label="Add an emoji">😊</button>'
            + '<div class="ts-pop ts-emoji" role="dialog" aria-label="Emoji" hidden></div></span>';
        ta.parentNode.insertBefore(bar, ta);

        // the caret where it was when a button took the focus
        let mark = { start: 0, end: 0 };
        const keep = () => { if (document.activeElement === ta) mark = { start: ta.selectionStart, end: ta.selectionEnd }; };
        ['keyup', 'mouseup', 'select', 'input', 'blur'].forEach((ev) => ta.addEventListener(ev, keep));
        bar.addEventListener('mousedown', (e) => { if (e.target.closest('.ts-b, .ts-opt, .ts-e')) e.preventDefault(); }); // keep the words picked

        const stylesPop = bar.querySelector('.ts-styles');
        const emojiPop = bar.querySelector('.ts-emoji');
        bar.addEventListener('click', (e) => {
            const btn = e.target.closest('button');
            if (!btn || !bar.contains(btn)) return;
            if (btn.dataset.pop === 'styles') {
                return togglePop(stylesPop, btn, () => {
                    const sel = ta.value.slice(ta.selectionStart, ta.selectionEnd) || picked(ta).text;
                    stylesPop.innerHTML = stylesHtml(sel);
                });
            }
            if (btn.dataset.pop === 'emoji') return togglePop(emojiPop, btn, () => { emojiPop.innerHTML = emojiHtml(); });
            if (btn.dataset.emoji) {
                const at = document.activeElement === ta ? { start: ta.selectionStart, end: ta.selectionEnd } : mark;
                replace(ta, at.start, at.end, btn.dataset.emoji, false);
                mark = { start: ta.selectionStart, end: ta.selectionEnd };
                remember(btn.dataset.emoji);
                return; // the picker stays open for more
            }
            if (btn.dataset.ts) {
                if (document.activeElement !== ta) ta.setSelectionRange(mark.start, mark.end);
                restyle(ta, btn.dataset.ts);
                closePop();
            }
        });
    }

    function scan(root) {
        (root || document).querySelectorAll('textarea[data-textstyle]').forEach(attach);
    }

    Studio.TextStyle = { apply, plain, attach, scan, styles: () => ORDER.slice() };

    // textareas drawn later (the composer's steps, the post page's files) get their bar when they appear
    const start = () => {
        scan(document);
        new MutationObserver((list) => {
            for (const m of list) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches && n.matches('textarea[data-textstyle]')) attach(n);
                    else if (n.querySelector && n.querySelector('textarea[data-textstyle]')) scan(n);
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
