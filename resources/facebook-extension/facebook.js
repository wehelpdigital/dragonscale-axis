/*
 * DS AXIS Facebook Sharer — the steps inside the Facebook tab (injected into
 * the page's isolated world by background.js, one step per background tab).
 *
 *  share         a company Page post → your own profile: the post's Share button (when
 *                Facebook's buttons say whose post they share, the one naming the Page: task.owner),
 *                "Share to Feed" / "Write post" when Facebook shows a menu (never the
 *                instant "Share now" that adds no words), the words, Post / Share now.
 *                (1.9.1, 2026-12-18) The box is found when Facebook fades it in (a background tab
 *                keeps it at opacity 0), draws it without role="dialog" (a reel's share sheet) or
 *                shows only "Say something about this..." until pressed; menu items of any role;
 *                Share pressed once more when nothing opened; Messenger's "Send" is never taken
 *                for Share. When no box opens, the error says what was pressed and what opened.
 *  group_verify  a group's page: its name, whether you joined (or asked to), public or
 *                private, members, "admins review posts", whether you can post.
 *  group_share   (mode "share", 1.3.0) Facebook's own Share on the Page post > "Group" > the
 *                group picked by its name > the words > Post, so the post keeps its photo;
 *                (mode "compose") the group's "Write something..." box: the words, a blank
 *                line, then the Page post's address at the bottom (for its preview), then
 *                Post. Tells a post that waits for the group's admins from one that went up.
 *  group_check   your post in the group's "your content" lists (published / pending /
 *                declined), found by its first words or by the Page post it links to.
 *  post_metrics  a post's reactions, comments, shares and views (1.2K, 3M, "1,234").
 *                (1.11.0, 2026-12-23) Then who is behind them: the comments under the post
 *                (who, the words, when, the comment's own link), the kinds of reactions, and
 *                the names in Facebook's "who reacted" / "who shared" lists. To see them it
 *                presses "View more comments", a long comment's "See more", and the post's
 *                own reaction and share counts (each list is closed again).
 *                (1.11.1, 2026-12-23) Only the post itself is read: found by the words that
 *                were shared (task.match) or a link to its own address, else the first post on
 *                its own page. Facebook shows no numbers under a post nobody reacted to or
 *                commented on: with its Like / Comment buttons seen that is 0, never the
 *                numbers of another post on the page. Not found: nothing is read.
 *                (1.20.0, 2026-12-31) A post with no address of its own (task.find): the page
 *                opened is your profile or the group's "your posts" list, and the post is looked
 *                for down it by its words (task.depth screens at most), read where it is, and
 *                its own link sent back (result.permalink) when it shows; never a link to the
 *                Page post it shares (task.postUrl). Not found there: "not_found_here".
 *  group_search  Facebook's group search results: each group's address, name, public or
 *                private, members, posts a week, joined / asked already (scrolls for more).
 *  group_join    a group's page: the requirements read again, "Join group", a rules
 *                dialog agreed to, the group's questions answered with the words DS
 *                AXIS's AI writes (asked through the worker: cmd "answers"), Submit;
 *                tells joined from "asked to join" (it waits for the group's admins).
 *  profile_post  (1.4.0) a scheduled Studio post on your own profile: "What's on your mind?",
 *                the photo or video (handed over by the worker, which downloaded it from DS
 *                AXIS: cmd "file") through the box's own file input, the caption, Post; then
 *                the new post's address when it shows. A post handed out again after a try
 *                that never reported (task.again) is first looked for on the profile: never twice.
 *                (1.5.0) A video: Facebook shares every video as a reel, so it may open its reel
 *                editor over the post box (or turn the box into it); the steps follow it there
 *                (the file again into the editor's own input when it opened empty, Next, the
 *                caption where there is a place for it, Post / Share once the upload is done)
 *                and leave the tab open (needs_you) instead of closing it when Facebook stalls.
 *                (1.5.1) A Page post that is a reel (/reel/<id>): its Share button says only
 *                "Share, 0 shares" and the next reels are drawn below it; the one of the reel
 *                on screen (or whose block links to it) is pressed, never the next reel's.
 *                (1.6.0, 2026-12-14) A post with words only (task.textOnly: no file, the words
 *                and Post), or several photos in one post (task.media: all of them through the
 *                box's file input at once, then the caption and Post).
 *                (1.7.1, 2026-12-17) Facebook's newer post box (/post/create) shows an added
 *                video as a still picture with "Edit video" / "Remove video" (no <video>, no
 *                blob: preview), so 1.7.0 waited 2 minutes and gave up: those buttons now say
 *                the video (or photo) is in.
 *                (1.9.0, 2026-12-18) A link post (task.link, no file): the words, then the address
 *                pasted at the bottom after a blank line (unless the words have it), and a wait
 *                for Facebook's link card; it posts with the address in the words even when the
 *                card did not show, and says so (result.linkCard).
 *                (1.9.1, 2026-12-18) A video: after Post, waits up to 5 minutes while Facebook
 *                says it is posting (before: 40 seconds), and keeps the tab while it uploads.
 *                (1.17.0, 2026-12-24) Photos and videos together in one post (task.media of both
 *                kinds): all of them through the box's file input at once, as several photos are;
 *                longer waits while Facebook draws and uploads the videos (Post may stay off for
 *                up to 4 minutes), and the tab kept while it goes on uploading after Post.
 *
 * It acts like a person: looks around (scrolls down with pauses, sometimes back up),
 * waits a little before every press, types the words a few letters at a time
 * (40–140 ms per letter). A test run (dryRun) stops before the last press and
 * leaves the box open. It only ever presses the post's Share button / the group's
 * post box / the group's Join button, and buttons inside the box that opened from it.
 *
 * Facebook's page code is scrambled, so things are found by what they say (their
 * aria-label or text), in English and common Filipino wording. Each failure says
 * how far it got; only "unsure" means Post may have been pressed.
 *
 * Timers: a background tab's own timers wake at most once a second, so every wait
 * asks the extension's worker to answer after that long (cmd "sleep"), falling back
 * to the page's own timer when the worker cannot answer.
 */
(() => {
  const V = 18;
  if (globalThis.__axisFacebook && globalThis.__axisFacebook.v >= V) return;

  // ---- time ----

  /** Tests only (stand-in pages): speeds every wait up. The page itself cannot reach this isolated world. */
  const scale = () => (typeof globalThis.__axisTimeScale === 'number' && globalThis.__axisTimeScale > 0 ? globalThis.__axisTimeScale : 1);
  const extension = () => {
    try { return !!(globalThis.chrome && chrome.runtime && chrome.runtime.id); } catch (e) { return false; }
  };
  const localSleep = (ms) => new Promise((r) => setTimeout(r, ms));
  async function sleep(ms) {
    const wait = Math.max(0, Math.round(ms * scale()));
    if (wait > 0 && document.visibilityState !== 'visible' && extension()) {
      try {
        if (await chrome.runtime.sendMessage({ cmd: 'sleep', ms: wait }) === true) return;
      } catch (e) { /* the worker is restarting: the page's own timer */ }
    }
    await localSleep(wait);
  }
  const rand = (a, b) => a + Math.random() * (b - a);
  const randInt = (a, b) => Math.floor(rand(a, b + 1));
  const pause = (a, b) => sleep(rand(a, b));

  async function waitFor(fn, ms, every = 400) {
    // (tests shorten waits for Facebook less than pauses: the stand-in pages answer in real time)
    const until = Date.now() + ms * Math.max(scale(), 0.5);
    while (Date.now() < until) {
      const found = fn();
      if (found) return found;
      await sleep(every);
    }
    return fn();
  }

  // ---- reading the page ----

  const norm = (s) => String(s || '').replace(/\s+/g, ' ').trim();
  /** Lower-case letters and digits only, single spaces: for comparing words as Facebook shows them. */
  const key = (s) => String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
  const letters = (s) => key(s).replace(/ /g, '');
  const safeDecode = (s) => { try { return decodeURIComponent(s); } catch (e) { return s; } };

  class FbError extends Error {
    constructor(code, message) { super(message); this.code = code; }
  }

  const visible = (el) => {
    if (!el || !el.isConnected) return false;
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none' && Number(st.opacity) > 0.05;
  };
  /**
   * On the page with a size, opacity left out: a background tab draws no frames, so a
   * button Facebook fades in can stay at opacity 0 there although it works.
   */
  const shown = (el) => {
    if (!el || !el.isConnected) return false;
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none';
  };
  const ariaOf = (el) => norm(el.getAttribute('aria-label'));
  const textOf = (el) => norm(el.innerText || el.textContent);
  const said = (el) => ariaOf(el) || textOf(el);
  const says = (el, re) => re.test(ariaOf(el)) || re.test(textOf(el));
  const disabled = (el) => el.getAttribute('aria-disabled') === 'true' || el.disabled === true;
  const clickables = (scope) => Array.from((scope || document).querySelectorAll('[role="button"], button, [role="menuitem"], [role="link"], a[href="#"]')).filter(visible);
  const outsideChrome = (el) => !el.closest('[role="banner"], [role="navigation"]');
  const mainEl = () => document.querySelector('[role="main"]') || document.body;
  const dialogs = () => Array.from(document.querySelectorAll('[role="dialog"]')).filter(visible);
  /** The deepest of several matching elements (a button inside a bigger button-like block wins). */
  const deepest = (els) => els.filter((el) => !els.some((o) => o !== el && el.contains(o)));

  /** Presses an element the way a mouse does: pointer and mouse events at its middle, then click. */
  function press(el) {
    el.scrollIntoView({ block: 'center', inline: 'center' });
    const r = el.getBoundingClientRect();
    const at = { bubbles: true, cancelable: true, composed: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2, button: 0 };
    el.dispatchEvent(new PointerEvent('pointerover', at));
    el.dispatchEvent(new PointerEvent('pointerdown', Object.assign({ pointerType: 'mouse', isPrimary: true }, at)));
    el.dispatchEvent(new MouseEvent('mousedown', at));
    el.dispatchEvent(new PointerEvent('pointerup', Object.assign({ pointerType: 'mouse', isPrimary: true }, at)));
    el.dispatchEvent(new MouseEvent('mouseup', at));
    el.click();
  }

  /** The mouse coming over an element (Facebook writes a post's address into its time link then). */
  function hover(el) {
    const r = el.getBoundingClientRect();
    const at = { bubbles: true, cancelable: true, composed: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 };
    el.dispatchEvent(new PointerEvent('pointerover', Object.assign({ pointerType: 'mouse' }, at)));
    el.dispatchEvent(new PointerEvent('pointerenter', Object.assign({ pointerType: 'mouse' }, at, { bubbles: false })));
    el.dispatchEvent(new MouseEvent('mouseover', at));
    el.dispatchEvent(new MouseEvent('mouseenter', Object.assign({}, at, { bubbles: false })));
    el.dispatchEvent(new MouseEvent('mousemove', at));
  }

  /** A small random wait, the mouse over it, then the press. */
  async function humanPress(el) {
    await pause(500, 1500);
    el.scrollIntoView({ block: 'center', inline: 'nearest' });
    await pause(200, 600);
    hover(el);
    await pause(150, 450);
    press(el);
  }

  // ---- looking around like a person ----

  async function glide(dy) {
    const steps = randInt(6, 12);
    for (let i = 0; i < steps; i++) {
      window.scrollBy(0, dy / steps);
      await sleep(rand(16, 40));
    }
  }

  /** Scrolls down min–max times by 300–900 px with 0.8–2.5 s pauses, sometimes back up a bit; `each` may end it early. */
  async function lookAround(min, max, each) {
    const times = randInt(min, max);
    let wentBack = false;
    for (let i = 0; i < times; i++) {
      await glide(randInt(300, 900));
      const hit = each && each();
      if (hit) return hit;
      await pause(800, 2500);
      if (i > 0 && !wentBack && Math.random() < 0.35) {
        wentBack = true;
        await glide(-randInt(150, 450));
        await pause(800, 2000);
      }
    }
    return each ? each() : null;
  }

  async function backToTop() {
    const y = window.scrollY || (document.scrollingElement && document.scrollingElement.scrollTop) || 0;
    if (y > 0) {
      await glide(-y);
      await pause(600, 1400);
    }
  }

  // ---- typing ----

  function graphemes(s) {
    try {
      if (typeof Intl !== 'undefined' && Intl.Segmenter) return Array.from(new Intl.Segmenter(undefined, { granularity: 'grapheme' }).segment(s), (x) => x.segment);
    } catch (e) { /* older Chrome */ }
    return Array.from(s);
  }

  /** The caret after everything in the box (after line breaks too; Chrome moves it to the last line). */
  function caretAtEnd(box) {
    box.focus();
    const sel = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(box);
    range.collapse(false);
    sel.removeAllRanges();
    sel.addRange(range);
  }

  const selectionIn = (box) => {
    const sel = window.getSelection();
    return sel && sel.rangeCount > 0 && box.contains(sel.anchorNode);
  };
  const savedRange = (box) => (selectionIn(box) ? window.getSelection().getRangeAt(0).cloneRange() : null);

  /** Before each chunk: the caret is still in the box (Facebook may move focus); put it back where typing stopped. */
  function keepCaret(box, saved) {
    const active = document.activeElement;
    if (selectionIn(box) && active && (active === box || box.contains(active))) return;
    if (saved && saved.startContainer.isConnected && box.contains(saved.startContainer)) {
      box.focus();
      const sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(saved);
      return;
    }
    caretAtEnd(box);
  }

  /**
   * A line break the way Facebook's editor takes one: Shift+Enter, which the editor handles
   * itself (it calls preventDefault); else the beforeinput an editor may listen for; else the
   * browser's own command. (1.4.1, 2026-12-09: Facebook's editor, Lexical, drops the browser's
   * insertLineBreak, so a post's lines ran together and "paghahanda.Ngayon" turned into a link.)
   */
  function lineBreak(box) {
    const target = document.activeElement && box.contains(document.activeElement) ? document.activeElement : box;
    const key = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, shiftKey: true, bubbles: true, cancelable: true, composed: true };
    if (!target.dispatchEvent(new KeyboardEvent('keydown', key))) return;
    if (!target.dispatchEvent(new InputEvent('beforeinput', { inputType: 'insertLineBreak', bubbles: true, cancelable: true, composed: true }))) return;
    if (!document.execCommand('insertLineBreak', false)) document.execCommand('insertParagraph', false);
  }

  /**
   * Types like a person: chunks of 1–5 letters (execCommand insertText each, so Facebook's
   * editor sees ordinary typing), 40–140 ms per letter, a little longer after punctuation,
   * a short think every 25–70 letters. Line breaks as Shift+Enter (lineBreak).
   */
  async function typeHuman(box, text) {
    let saved = null;
    let since = 0;
    let thinkAt = randInt(25, 70);
    const lines = String(text).split(/\r?\n/);
    for (let li = 0; li < lines.length; li++) {
      if (li > 0) {
        keepCaret(box, saved);
        await pause(60, 160);
        lineBreak(box);
        await pause(150, 450);
        saved = savedRange(box);
      }
      const g = graphemes(lines[li]);
      for (let i = 0; i < g.length;) {
        const n = Math.min(g.length - i, randInt(1, 5));
        const chunk = g.slice(i, i + n).join('');
        i += n;
        keepCaret(box, saved);
        document.execCommand('insertText', false, chunk);
        saved = savedRange(box);
        let wait = 0;
        for (let k = 0; k < n; k++) wait += rand(40, 140);
        if (/[.,!?;:]$/.test(chunk)) wait += rand(120, 400);
        since += n;
        if (since >= thinkAt) {
          since = 0;
          thinkAt = randInt(25, 70);
          wait += rand(300, 900);
        }
        await sleep(wait);
      }
    }
  }

  /** Everything in the box selected and deleted. */
  function clearBox(box) {
    box.focus();
    const sel = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(box);
    sel.removeAllRanges();
    sel.addRange(range);
    document.execCommand('delete', false);
    if (norm(box.innerText)) {
      document.execCommand('selectAll', false);
      document.execCommand('delete', false);
    }
  }

  /** The words in at once (the fallback when the letter-by-letter typing did not take). */
  function typeInto(box, text) {
    box.focus();
    const sel = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(box);
    sel.removeAllRanges();
    sel.addRange(range);
    if (norm(box.innerText)) document.execCommand('delete', false);
    String(text).split(/\r?\n/).forEach((line, i) => {
      if (i > 0) lineBreak(box);
      if (line) document.execCommand('insertText', false, line);
    });
  }

  /** Words given to the editor as a paste, at the caret. */
  function pasteInto(box, text) {
    box.focus();
    const dt = new DataTransfer();
    dt.setData('text/plain', String(text));
    box.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
  }

  /** The lines that have words, as letters (blank and emoji-only lines left out). */
  const wordLines = (s) => String(s || '').split(/\r?\n/).map(letters).filter(Boolean);

  /**
   * All the words are in the box, each line still a line of its own (letters and digits
   * compared: Facebook may draw emoji and links its own way). Lines run together fail.
   */
  const typedFully = (box, text) => {
    if (!letters(box.innerText).includes(letters(text))) return false;
    const have = wordLines(box.innerText);
    let at = 0;
    for (const line of wordLines(text)) {
      const i = have.indexOf(line, at);
      if (i === -1) return false;
      at = i + 1;
    }
    return true;
  };

  /** Types the words; when that did not take, pastes them (the editor keeps the lines), then puts them in at once. False when none worked. */
  async function putWords(box, text, typed) {
    await typeHuman(box, typed);
    await pause(500, 1000);
    if (typedFully(box, text)) return true;
    clearBox(box);
    await pause(300, 700);
    pasteInto(box, typed);
    await pause(600, 1200);
    if (typedFully(box, text)) return true;
    clearBox(box);
    await pause(300, 700);
    typeInto(box, typed);
    await pause(500, 1000);
    return typedFully(box, text);
  }

  // ---- what Facebook shows ----

  const CHALLENGE_TEXT = /(confirm (it.s|that it.s) you|security check|your account (has been|is) (locked|suspended|disabled)|we suspended your account|enter the characters you see|i-?verify na ikaw (ito|iyan))/i;

  function signedOut() {
    return /^\/(login|recover)/.test(location.pathname)
      || !!document.querySelector('input[name="pass"], form[action*="/login"] input[type="password"], #login_form');
  }

  function challenged() {
    if (/^\/(checkpoint|two_step_verification|auth_platform)/.test(location.pathname)) return true;
    return !document.querySelector('[role="main"]') && CHALLENGE_TEXT.test(norm(document.body && document.body.innerText).slice(0, 3000));
  }

  /** Signed out or asked for a security check: nothing else can be done. */
  function gate() {
    if (challenged()) throw new FbError('challenge', 'Facebook is asking for a security check. Open Facebook in Chrome and finish it.');
    if (signedOut()) throw new FbError('logged_out', 'Chrome is not signed in to Facebook. Sign in to Facebook in this Chrome, then it tries again.');
  }

  const MISSING = /this content isn.t available|this page isn.t available|content not found|hindi available ang content|hindi available ang page/i;

  function postMissing() {
    return MISSING.test(textOf(mainEl()).slice(0, 2000));
  }

  /** Facebook's "not available" page instead of the group (the words above the feed only: a post in the feed may share something that is gone). */
  const groupMissing = () => MISSING.test(headerText().slice(0, 2000));

  /** Facebook's "not available" page instead of the post (no post drawn at all). */
  const postGone = () => !document.querySelector('[role="main"] [role="article"], [role="dialog"] [role="article"]') && postMissing();

  /** Facebook has drawn something to read (it draws after "load"). */
  async function pageReady() {
    const ready = await waitFor(() => {
      gate();
      const main = document.querySelector('[role="main"]');
      if (!main) return false;
      return main.querySelector('h1, [role="article"], [role="feed"]') || norm(main.innerText).length > 200 || postMissing();
    }, 15000, 500);
    if (!ready) {
      gate();
      throw new FbError('page_not_loaded', 'The Facebook page did not show anything to read.');
    }
  }

  // ---- the profile share (Page post → your profile) ----

  // 2026-12-08: Facebook's newer action bar shows only icons and counts; the Share button
  // says whose post it is: "Share Anee.io's post, 2 shares" ("Ibahagi ang post ni ...")
  // (1.5.1) a reel's page says only the count: "Share, 0 shares" (never "Shared with Public", the audience icon)
  const SHARE_ARIA = /^(share|ibahagi|i-share)$|^send this to friends|^ipadala ito sa mga kaibigan|^(share|ibahagi|i-share)\b.{0,160}\bpost\b|^(share|ibahagi|i-share)\s*,\s*[\d.,]+\s*[KkMm]?(\s+\S+)?$/i;
  // (a reel's button shows its count under the word: "Share 12")
  const SHARE_TEXT = /^(share|ibahagi|i-share)(\s+[\d.,]+\s*[KkMm]?)?$/i;
  const SHARE_CANDIDATES = '[role="button"], button, [role="link"], a[href="#"]';

  /** A reel's or a video's own page: Facebook keeps the next reels drawn below the one asked for. */
  const viewingReel = () => /^\/(reels?\/\d|watch\b|[^/]+\/videos\/(\d|[^/]+\/\d))/i.test(location.pathname);

  /** How much of an element is inside the window, 0–1 (a background tab keeps the window's size; none known: 1). */
  function inWindow(el) {
    const r = el.getBoundingClientRect();
    const h = window.innerHeight || document.documentElement.clientHeight;
    const w = window.innerWidth || document.documentElement.clientWidth;
    if (!h || !w) return 1;
    const area = r.width * r.height;
    if (!area) return 0;
    const y = Math.max(0, Math.min(r.bottom, h) - Math.max(r.top, 0));
    const x = Math.max(0, Math.min(r.right, w) - Math.max(r.left, 0));
    return (x * y) / area;
  }

  /** The block one button sits in among others: its biggest ancestor holding none of the others. */
  function unitOf(el, others) {
    let unit = el;
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      if (others.some((o) => o !== el && p.contains(o))) break;
      unit = p;
    }
    return unit;
  }

  /**
   * (1.5.1, 2026-12-10) On a reel's page, the Share button of the reel asked for: its buttons name
   * no owner ("Share, 0 shares") and the next reels are drawn below it ("Share, 66 shares"). The
   * one whose block links to the reel, else the one on screen (a block naming the Page breaks a
   * tie); null when none links to it and none is on screen, so never another reel's.
   */
  function reelShareButton(list, task) {
    const ids = postKeys(location.href);
    const owners = ownerKeys(task);
    const scored = list.map((el, i) => {
      const unit = unitOf(el, list);
      const links = ids.length > 0 && Array.from(unit.querySelectorAll('a[href]')).some((a) => postKeys(a.getAttribute('href')).some((k) => ids.includes(k)));
      const view = inWindow(el);
      const text = letters(textOf(unit).slice(0, 3000));
      const named = owners.some((o) => text.includes(o));
      return { el, i, view, score: (links ? 4 : 0) + (view > 0.5 ? 2 : 0) + (named ? 1 : 0) };
    });
    scored.sort((a, b) => b.score - a.score || b.view - a.view || a.i - b.i);
    return scored[0] && scored[0].score >= 2 ? scored[0].el : null;
  }

  /** Who posted it, as letters: the names DS AXIS sent (the Page's name) and the tab's title ("Anee.io - ... | Facebook"). */
  function ownerKeys(task) {
    const names = [].concat((task && task.owner) || []);
    const title = norm(document.title).replace(/^\(\d+\+?\)\s*/, '').split(/\s+[|·–-]\s+/)[0];
    if (title && !/^(facebook|log in|mag-log in)/i.test(title)) names.push(title);
    return names.map((n) => letters(n)).filter((k) => k.length >= 3);
  }

  /** A "Send this to friends" button that does not also say Share (the old layout's Share says both). */
  const sendOnly = (el) => /^(send this to friends|ipadala ito sa mga kaibigan)/i.test(ariaOf(el)) && !SHARE_TEXT.test(textOf(el));

  /** The owner a Share button names ("Share X's post", "Ibahagi ang post ni X"), as letters; '' when it names no one. */
  const namedOwner = (el) => {
    const a = norm(ariaOf(el));
    const m = a.match(/^(?:share|ibahagi|i-share)\s+ang\s+post\s+ni\s+(.{1,120}?)(?:,|$)/i)
      || a.match(/^(?:share|ibahagi|i-share)\s+(.{1,120}?)['’]s?\s+post\b/i);
    return m ? letters(m[1]) : '';
  };

  /**
   * The post's own Share button: in the main area (or the photo/video viewer), not the top bar.
   * When buttons say whose post they share, the one naming the post's owner: never another
   * person's post on the same page (one shared in the comments, a suggested post).
   */
  function shareButton(task) {
    const all = Array.from(document.querySelectorAll(SHARE_CANDIDATES)).filter(shown).filter(outsideChrome)
      .filter((el) => SHARE_ARIA.test(ariaOf(el)) || SHARE_TEXT.test(textOf(el)));
    if (!all.length) return null;
    let pool = all;
    if (all.some((el) => namedOwner(el))) {
      const owners = ownerKeys(task);
      const mine = all.filter((el) => { const n = namedOwner(el); return n && owners.some((o) => n.includes(o) || o.includes(n)); });
      // (1.9.1) where Share buttons name the post's owner, "Send this to friends" is Messenger's Send: never the share
      const plain = all.filter((el) => !namedOwner(el) && !sendOnly(el));
      // with no owner to go by, a lone named button is the post's own
      pool = mine.length ? mine : plain.length ? plain : (!owners.length && all.length === 1 ? all : []);
    } else if (all.some((el) => !sendOnly(el))) {
      // (1.9.1) a plain "Share" before a "Send this to friends" (the old layout's Share says both and stays)
      pool = all.filter((el) => !sendOnly(el));
    }
    // several on a reel's page: the reel asked for, never the next one below it
    const pick = (list) => (list.length > 1 && viewingReel() ? reelShareButton(deepest(list), task) : list[0] || null);
    const zones = ['[role="dialog"]', '[role="main"]', '[role="complementary"]'];
    for (const z of zones) {
      const inZone = pool.filter((el) => el.closest(z));
      if (inZone.length) return pick(inZone);
    }
    return pick(pool);
  }

  /** What the page showed instead, for the error: where it was, and anything that mentions sharing. */
  function shareDiag(task) {
    const like = Array.from(document.querySelectorAll('[aria-label], ' + SHARE_CANDIDATES))
      .filter((el) => /share|ibahagi|send this to friends/i.test(ariaOf(el) || (el.matches(SHARE_CANDIDATES) ? textOf(el).slice(0, 40) : '')));
    const seen = like.slice(0, 5).map((el) => '"' + (ariaOf(el) || textOf(el)).slice(0, 40) + '"' + (shown(el) ? (outsideChrome(el) ? (inWindow(el) > 0 ? '' : ' (off screen)') : ' (top bar)') : ' (not drawn)'));
    const owner = [].concat((task && task.owner) || [])[0];
    return 'page ' + location.pathname.slice(0, 40) + ', tab ' + document.visibilityState + (owner ? ', looked for the post of "' + String(owner).slice(0, 60) + '"' : '')
      + ', ' + (seen.length ? 'saw ' + seen.join(', ') : 'nothing that says Share');
  }

  const COMMENT_BOX = /comment|reply|magkomento|komento|tumugon/i;

  /**
   * What the Share button was pressed into. (1.9.1, 2026-12-18: a Page post's share kept failing
   * with "the share box did not open". The box and its menu are now looked for with opacity left
   * out (`shown`: a box Facebook fades in can stay at opacity 0 in a background tab), also where
   * Facebook draws them without role="dialog" (a reel's share sheet), among menu items of any role,
   * behind a "Say something about this..." line that opens the place to type, and with Share
   * pressed once more when nothing at all opened. The error says what did open.)
   */
  // places to type already on the page before Share was pressed (comment boxes): never the box
  let before = new Set();
  // dialogs and menus already open then, and the Share button pressed
  let beforeScopes = new Set();
  let pressedShare = null;
  const editors = () => Array.from(document.querySelectorAll('[contenteditable="true"], [contenteditable="plaintext-only"]'));
  const SCOPES = '[role="dialog"], [role="menu"], [role="listbox"]';
  const CHOICES = SHARE_CANDIDATES + ', [role="menuitem"], [role="option"], [role="listitem"], [role="radio"]';

  /** Dialogs, menus and lists Facebook opened since Share was pressed (opacity left out). */
  const openedScopes = () => Array.from(document.querySelectorAll(SCOPES)).filter(shown).filter((d) => !beforeScopes.has(d));

  /** A new place to type in scope, not a comment box. */
  const newBox = (scope) => Array.from(scope.querySelectorAll('[contenteditable="true"], [contenteditable="plaintext-only"]')).filter(shown)
    .find((el) => !before.has(el) && !COMMENT_BOX.test(ariaOf(el) + ' ' + norm(el.getAttribute('aria-placeholder'))));

  /** The block a share box drawn without role="dialog" lives in: up to the one holding its button, never the post's own Share. */
  function holderOf(box) {
    let best = box.parentElement || box;
    for (let p = box.parentElement; p && p !== document.body; p = p.parentElement) {
      if (pressedShare && p.contains(pressedShare)) break;
      best = p;
      if (postButton(p)) return p;
    }
    return best;
  }

  /**
   * The topmost dialog with a NEW place to type (not a comment box): Facebook's share / post box.
   * `anywhere` (the profile share): else a new place to type anywhere on the page, in its block.
   */
  function composer(anywhere) {
    const list = Array.from(document.querySelectorAll('[role="dialog"]')).filter(shown);
    for (let i = list.length - 1; i >= 0; i--) {
      const box = newBox(list[i]);
      if (box) return { dialog: list[i], box };
    }
    const box = anywhere ? newBox(document) : null;
    return box ? { dialog: holderOf(box), box } : null;
  }

  const SHARED_NOTE = /(shared to (your )?(profile|feed|timeline)|shared on your (profile|timeline)|naibahagi( na)? sa|ibinahagi sa iyong)/i;
  const FEED_ITEM = /^(share to feed|share to your feed|share to news feed|share to (your )?profile|share on (your )?(profile|feed|timeline)|post to (your )?(profile|feed)|write post|share with a post|ibahagi sa feed|ibahagi sa iyong (feed|profile)|ibahagi sa profile|sumulat ng post)\b/i;
  const INSTANT = /^(share now|ibahagi ngayon)/i;
  // (1.9.1) a share box may show only this line until it is pressed, then the place to type
  const SAY = /^(say something about this|say something|write something|sabihin ang tungkol dito|magsabi ng (kahit )?ano|sumulat ng kahit ano)/i;

  /** An item's first line ("Share to Feed" above its small print), or its first piece of text when the lines run together. */
  function firstLine(el) {
    const line = norm(String(el.innerText || '').split('\n').find((l) => l.trim()) || '');
    const walk = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, { acceptNode: (n) => (norm(n.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP) });
    const first = walk.nextNode();
    return first && line.startsWith(norm(first.nodeValue)) ? norm(first.nodeValue) : line;
  }

  /** An item that says `re`: in what opened since Share was pressed (topmost first, items of any role), else a button anywhere outside the top bar. */
  function choiceSaying(re) {
    const hit = (scope, sel) => deepest(Array.from(scope.querySelectorAll(sel)).filter(shown).filter(outsideChrome)
      .filter((el) => el !== pressedShare && (re.test(ariaOf(el)) || re.test(textOf(el)) || re.test(firstLine(el)))))[0] || null;
    for (const sc of openedScopes().reverse()) {
      const found = hit(sc, CHOICES);
      if (found) return found;
    }
    return hit(document, SHARE_CANDIDATES + ', [role="menuitem"]');
  }

  /** In Facebook's share menu: the choice that opens a box with room for words. */
  const feedChoice = () => choiceSaying(FEED_ITEM);

  /** Facebook's instant "Share now" (adds no words). */
  const instantChoice = () => choiceSaying(INSTANT);

  /** A "Say something about this..." line in what opened, that is not yet a place to type. */
  function sayPrompt() {
    for (const sc of openedScopes().reverse()) {
      const hit = deepest(Array.from(sc.querySelectorAll('[role="button"], [role="textbox"], [aria-placeholder], div, span')).filter(shown)
        .filter((el) => !el.isContentEditable && (SAY.test(ariaOf(el)) || SAY.test(norm(el.getAttribute('aria-placeholder'))) || SAY.test(textOf(el)))))[0];
      if (hit) return hit;
    }
    return null;
  }

  /** What pressing Share opened, for the error: the button, then each new box or menu with what it offers. */
  function openedDiag(button) {
    const parts = ['pressed "' + said(button).slice(0, 40) + '"'];
    const scopes = openedScopes();
    if (!scopes.length) parts.push('no box or menu opened');
    for (const sc of scopes.slice(-2)) {
      const head = sc.querySelector('h1, h2, h3, [role="heading"]');
      const name = ariaOf(sc) || (head ? textOf(head) : '');
      const items = [];
      for (const el of sc.querySelectorAll(CHOICES + ', [contenteditable="true"], [contenteditable="plaintext-only"], input, textarea')) {
        if (!shown(el)) continue;
        const typing = el.matches('[contenteditable="true"], [contenteditable="plaintext-only"], input, textarea');
        const label = (ariaOf(el) || norm(el.getAttribute('placeholder')) || norm(el.getAttribute('aria-placeholder')) || (typing ? '' : textOf(el))).slice(0, 25);
        const t = typing ? 'a place to type' + (label ? ' "' + label + '"' : '') : label ? '"' + label + '"' : '';
        if (t && !items.includes(t)) items.push(t);
        if (items.length >= 8) break;
      }
      parts.push('a ' + (sc.getAttribute('role') === 'dialog' ? 'box' : 'menu') + (name ? ' "' + name.slice(0, 30) + '"' : '') + ' with ' + (items.length ? items.join(', ') : 'nothing to press'));
    }
    parts.push('page ' + location.pathname.slice(0, 40) + ', tab ' + document.visibilityState);
    return parts.join('; ').slice(0, 330);
  }

  /** The share box's own Post / Share now button, once Facebook turns it on. */
  function postButton(dialog) {
    const all = Array.from(dialog.querySelectorAll(CHOICES)).filter(shown).filter((el) => el !== pressedShare && !disabled(el));
    return all.find((el) => /^(share now|ibahagi ngayon)$/i.test(said(el)))
      || all.find((el) => /^(post|i-post|mag-post)$/i.test(said(el)))
      || all.find((el) => /^(share|ibahagi)$/i.test(said(el)))
      || null;
  }

  function errorIn(dialog) {
    const alert = dialog && Array.from(dialog.querySelectorAll('[role="alert"]')).filter(shown).map(textOf).find(Boolean);
    return alert || '';
  }

  /** A profile post's clean address (www.facebook.com/{name}/posts/{id} or permalink.php), or null. */
  function profilePostLink(href) {
    let u;
    try { u = new URL(href, location.href); } catch (e) { return null; }
    if (/^\/groups\//.test(u.pathname) || u.searchParams.has('comment_id')) return null;
    const m = u.pathname.match(/^\/([^/]+)\/posts\/([^/?#]+)/);
    if (m) return 'https://www.facebook.com/' + m[1] + '/posts/' + m[2];
    const story = u.searchParams.get('story_fbid');
    if (/^\/(permalink|story)\.php$/.test(u.pathname) && story) {
      const id = u.searchParams.get('id');
      return 'https://www.facebook.com/permalink.php?story_fbid=' + encodeURIComponent(story) + (id ? '&id=' + encodeURIComponent(id) : '');
    }
    return null;
  }

  /** After a profile share: the new post's address when Facebook's note ("Shared to your profile · View") links to it. */
  function sharedPermalink(pageUrl) {
    const page = postKeys(pageUrl);
    let pageName = '';
    try { pageName = new URL(pageUrl).pathname.split('/')[1].toLowerCase(); } catch (e) { /* none */ }
    // toasts only: a dialog may be the photo viewer holding the Page post itself
    const regions = Array.from(document.querySelectorAll('[role="alert"], [role="status"], [aria-live]')).filter(visible);
    for (const r of regions) {
      for (const a of r.querySelectorAll('a[href]')) {
        const u = profilePostLink(a.getAttribute('href'));
        if (!u || postKeys(u).some((k) => page.includes(k))) continue;
        if (pageName && pageName !== 'permalink.php' && u.toLowerCase().startsWith('https://www.facebook.com/' + pageName + '/')) continue;
        return u;
      }
    }
    return null;
  }

  async function share(task, steps) {
    const step = (t) => steps.push(t);
    const text = String(task.text || '');

    gate();
    step('Signed in to Facebook');

    let button = await waitFor(() => shareButton(task), 10000, 500);
    if (!button) {
      // Facebook draws some of a post's buttons once it has been looked at (not on a reel's page:
      // scrolling there moves on to the next reel)
      if (!viewingReel()) {
        await lookAround(1, 2, () => shareButton(task));
        await backToTop();
      }
      button = await waitFor(() => shareButton(task), 12000, 500);
    }
    if (!button) {
      if (postMissing()) throw new FbError('post_missing', 'Facebook says this post is not available (deleted, or not public yet).');
      if (signedOut()) throw new FbError('logged_out', 'Chrome is not signed in to Facebook.');
      throw new FbError('no_share_button', 'The post’s Share button was not found (' + shareDiag(task) + '). Is Facebook set to English? (Facebook > Settings > Language)');
    }
    step('Found the Share button');
    await pause(900, 2200);
    before = new Set(editors());
    beforeScopes = new Set(document.querySelectorAll(SCOPES));
    pressedShare = button;
    hover(button);
    await pause(150, 450);
    press(button);

    // Facebook's share box (with room for words), its share menu, or a box showing only "Say something about this..."
    const opened = () => composer(true) || (feedChoice() ? 'menu' : null) || (sayPrompt() ? 'prompt' : null);
    let box = await waitFor(opened, 12000);
    if (!box && !openedScopes().length) {
      // nothing at all: Facebook may still have been loading its share box's code; Share once more
      const again = shareButton(task) || (button.isConnected ? button : null);
      if (again) {
        step('Nothing opened yet: pressed Share again');
        pressedShare = again;
        hover(again);
        await pause(300, 700);
        press(again);
        box = await waitFor(opened, 15000);
      }
    }
    for (let hop = 0; hop < 3 && (box === 'menu' || box === 'prompt'); hop++) {
      if (box === 'menu') {
        const choice = feedChoice();
        step('Facebook showed its share menu: picking "' + said(choice).slice(0, 40) + '"');
        await pause(700, 1600);
        press(choice);
        box = await waitFor(() => composer(true) || (sayPrompt() ? 'prompt' : null), 10000);
      } else {
        const line = sayPrompt();
        step('Pressed "' + said(line).slice(0, 40) + '" to open the place to type');
        await pause(400, 900);
        press(line);
        box = await waitFor(() => composer(true), 8000);
      }
    }
    if (!box || typeof box === 'string') {
      const diag = openedDiag(pressedShare || button);
      throw new FbError('no_composer', instantChoice()
        ? 'Facebook only offered "Share now" (it adds no words), so nothing was shared (' + diag + ').'
        : 'Facebook’s share box did not open after pressing Share (' + diag + ').');
    }
    step('The share box opened');

    await pause(800, 1800);
    if (norm(box.box.innerText)) clearBox(box.box);
    caretAtEnd(box.box);
    if (!await putWords(box.box, text, text)) throw new FbError('needs_you', 'The words could not be typed into Facebook’s share box. The box is left open in Chrome: type or paste them and press Post.');
    step('Typed the words');

    const post = await waitFor(() => postButton(box.dialog), 8000);
    if (!post) throw new FbError('needs_you', 'Facebook’s Post button did not turn on. The share box is left open in Chrome with the words in it: press Post there.');
    step('Found the "' + said(post).slice(0, 30) + '" button');

    if (task.dryRun) {
      step('Test run: stopped before pressing it (nothing was posted)');
      return { ok: true, result: { steps, dryRun: true }, summary: 'test passed' };
    }

    const hadWords = letters(box.box.innerText).length > 0;
    // (1.9.1) a box that was never drawn at full opacity (background tab) does not count as gone for being faint
    const wasDrawn = visible(box.dialog);
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    press(post);
    step('Pressed it');

    // Done when the box goes away (or, in a background tab where Facebook's box may never
    // finish closing, when the words left it or Facebook's note says it was shared); its own error stays in it.
    const sharedNote = () => Array.from(document.querySelectorAll('[role="alert"], [role="status"], [aria-live]')).filter(shown).some((el) => SHARED_NOTE.test(textOf(el)));
    const gone = await waitFor(() => !box.dialog.isConnected || !shown(box.dialog) || (wasDrawn && !visible(box.dialog)) || !box.box.isConnected
      || (hadWords && !letters(box.box.innerText)) || sharedNote(), 30000, 500);
    if (!gone) {
      const err = errorIn(box.dialog);
      throw new FbError(err ? 'fb_refused' : 'unsure', err
        ? 'Facebook did not share it: ' + err.slice(0, 200)
        : 'Post was pressed but Facebook’s share box is still open. Look at your profile; the box is left open in Chrome.');
    }
    step('Facebook closed the share box');
    const permalink = await waitFor(() => sharedPermalink(task.url), 4000, 500);
    if (permalink) step('Saw the new post’s link');
    return { ok: true, result: { steps, permalink: permalink || null }, summary: 'shared' };
  }

  // ---- groups: what the group's page says ----

  const JOIN = /^(join group|join this group|join|sumali sa grupo|sumali sa group|sumali sa grupong ito|sumali)$/i;
  const JOINED = /^(joined|sumali na|sumali ka na|kasali ka na|kasali na|kasapi ka na)\b/i;
  const REQUESTED = /^(cancel request|cancel join request|cancel your request|request sent|kanselahin ang (request|kahilingan)|ikansela ang (request|kahilingan)|naipadala na ang (request|kahilingan))\b/i;
  const INVITE = /^(\+\s*)?(invite|mag-imbita|imbitahan|anyayahan)$/i;
  const COMPOSE = /^(write something|create a public post|create a post|write a post|start a discussion|what.?s on your mind|sumulat ng kahit ano|magsulat ng kahit ano|sumulat ng isang bagay|magsulat ng isang bagay|gumawa ng pampublikong post|gumawa ng post|sumulat ng post|magsulat ng post|ano.{0,4}nasa isip mo)/i;
  const ONLY_ADMINS = /(only admins( and moderators)? can post|admins? (have )?turned off posting|posting (is|has been) turned off|you can.t post in this group|hindi ka (maaaring|puwedeng) mag-?post|(mga )?admin lang ang (maaaring|puwedeng) mag-?post)/i;
  const APPROVAL = /(admins?( and moderators)? (will )?review(s)? (all |new |member )?posts|posts? (are|will be|must be|need to be|needs to be) (reviewed|approved)|post approval|reviewed by (an |the )?admins?|approval (by|from) (an |the )?admins?|susuriin ng (mga )?admin|kailangang aprubahan)/i;
  const PENDING = /(pending (admin |an admin.s )?approval|post is pending|is pending|awaiting (admin )?approval|submitted (it )?for (admin )?(review|approval)|admins? (will|must|need to) (review|approve)|will be reviewed|reviewed by (an |the )?admins?|waiting for (an )?(admin )?approval|naghihintay ng pag-?apruba|hinihintay ang pag-?apruba|nakabinbin|susuriin ng (mga )?admin|isinumite para sa pagsusuri|ipinasa para sa pagsusuri)/i;
  const REFUSED = /(temporarily blocked|you can.t post (right now|this|that)|can.t post right now|couldn.t post|unable to post|we limit how often|goes? against our community standards|looks like spam|marked as spam|this link (is|has been) blocked|link is blocked|pansamantalang na-?block|hindi (ma|mai)-?post|labag sa (aming )?community standards|mukhang spam)/i;

  /** Buttons in the group's header: in the main area, not in a post, the feed, a side column or a dialog. */
  function headerClickables() {
    return clickables(mainEl()).filter(outsideChrome).filter((el) => !el.closest('[role="feed"], [role="article"], [role="complementary"], [role="dialog"]'));
  }

  function membership() {
    const els = headerClickables();
    const has = (re) => els.find((el) => says(el, re));
    if (has(JOINED)) return 'member';
    if (has(REQUESTED)) return 'requested';
    if (has(JOIN)) return 'not_member';
    if (has(INVITE)) return 'member';
    return 'unknown';
  }

  /** The group's "Write something..." box (the button that opens Facebook's post box). */
  function composerTrigger() {
    const found = clickables(mainEl()).filter(outsideChrome)
      .filter((el) => !el.closest('[role="article"], [role="dialog"]'))
      .filter((el) => says(el, COMPOSE) || COMPOSE.test(norm(el.getAttribute('aria-placeholder'))));
    return deepest(found)[0] || null;
  }

  function onlyAdmins() {
    return ONLY_ADMINS.test(textOf(mainEl()).slice(0, 6000));
  }

  function groupName() {
    const skip = /^(facebook|groups|mga grupo|notifications|mga notification|chats|menu|feed|discussion|about)$/i;
    const h = Array.from(mainEl().querySelectorAll('h1')).filter(visible).map(textOf).find((t) => t && !skip.test(t));
    if (h) return h.slice(0, 190);
    const t = norm(document.title).replace(/^\(\d+\+?\)\s*/, '').replace(/\s*[|·–-]\s*Facebook\s*$/i, '');
    return t && !skip.test(t) ? t.slice(0, 190) : null;
  }

  /** The main area's words above the feed (the group's name, privacy, members, buttons). */
  function headerText() {
    const main = mainEl();
    const all = norm(main.innerText);
    const feed = main.querySelector('[role="feed"]');
    const first = feed ? norm(feed.innerText).slice(0, 60) : '';
    const at = first ? all.indexOf(first) : -1;
    return at > 0 ? all.slice(0, at) : all.slice(0, 4000);
  }

  const sideText = () => Array.from(document.querySelectorAll('[role="complementary"]')).map(textOf).join(' ').slice(0, 4000);

  function privacyOf(text) {
    const pub = text.search(/(public group|pampublikong grupo|pampublikong group|(^|[\s·])(public|pampubliko)\s*·)/i);
    const priv = text.search(/(private group|pribadong grupo|pribadong group|(^|[\s·])(private|pribado)\s*·)/i);
    if (pub < 0 && priv < 0) return null;
    if (pub < 0) return 'private';
    if (priv < 0) return 'public';
    return pub < priv ? 'public' : 'private';
  }

  const NUM = '(\\d[\\d.,]*\\s*(?:[KkMmBb](?![A-Za-z])|libo|milyon)?)';
  const MEMBERS = new RegExp(NUM + '\\s+(?:na\\s+|mga\\s+)?(?:members?|miyembro)\\b', 'i');

  function memberCountOf(text) {
    const m = text.match(MEMBERS);
    return m ? parseCount(m[1]) : null;
  }

  // ---- counts ----

  /** "1.2K" → 1200, "3M" → 3000000, "1,234" → 1234, "12" → 12; null when it is no number. */
  function parseCount(s) {
    const m = String(s == null ? '' : s).replace(/ /g, ' ').trim().match(/^(\d[\d.,]*)\s*([KkMmBb](?![A-Za-z])|libo|milyon)?/);
    if (!m) return null;
    let n = m[1].replace(/[.,]$/, '');
    const mult = { k: 1e3, libo: 1e3, m: 1e6, milyon: 1e6, b: 1e9 }[(m[2] || '').toLowerCase()] || 1;
    if (mult > 1) n = n.replace(/,/g, '.');
    else if (/^\d{1,3}([.,]\d{3})+$/.test(n)) n = n.replace(/[.,]/g, '');
    else n = n.replace(/,/g, '');
    const v = parseFloat(n);
    return Number.isFinite(v) ? Math.round(v * mult) : null;
  }

  const COUNTS = {
    reactions: [
      new RegExp('^(?:all reactions|lahat ng (?:mga )?(?:reaksyon|reaksiyon|reaction))\\s*:?\\s*' + NUM + '$', 'i'),
      new RegExp('^' + NUM + '\\s+(?:reactions?|(?:na |mga )?(?:reaksyon|reaksiyon))$', 'i'),
    ],
    // (also at the end of a button's label: "Leave a comment, 3 comments", "Share Anee.io's post, 2 shares")
    comments: [new RegExp('(?:^|,\\s*)' + NUM + '\\s+(?:comments?|(?:na |mga )?(?:komento|puna))$', 'i')],
    shares: [new RegExp('(?:^|,\\s*)' + NUM + '\\s+(?:shares?|(?:na |mga )?(?:pagbabahagi|share|beses na ibinahagi|ibinahagi))$', 'i')],
    views: [
      new RegExp('^' + NUM + '\\s+(?:views?|plays?|(?:na |mga )?(?:panonood|view|pagtingin|play))$', 'i'),
      new RegExp('^(?:seen by|nakita ng|nakita ni|views?:)\\s*' + NUM + '$', 'i'),
    ],
  };
  const REACTION_KIND = new RegExp('^(?:like|love|care|haha|wow|sad|angry|gusto|puso|alaga|nakakatawa|nakakamangha|malungkot|galit)\\s*:\\s*' + NUM + '(?:\\s+(?:people|person|tao|katao))?$', 'i');
  const AND_OTHERS = new RegExp('^(.{2,80}?)\\s+(?:and|at)\\s+' + NUM + '\\s+(?:others?|other people|(?:pang |na )?iba pa)$', 'i');
  const WHO_REACTED = /^(see who reacted to this|tingnan kung sino ang nag-?react( dito)?)$/i;

  const isCommentArticle = (a) => /^(comment|reply|komento|tugon|sagot)\b/i.test(ariaOf(a));
  /** Inside a comment (or any post nested in the one being read). */
  const nestedIn = (el, scope) => {
    const art = el.closest('[role="article"]');
    return !!art && art !== scope && scope.contains(art);
  };

  function readCounts(scope) {
    const out = { reactions: null, comments: null, shares: null, views: null };
    const tryAll = (s) => {
      if (!s || !/\d/.test(s)) return;
      for (const name of Object.keys(COUNTS)) {
        if (out[name] !== null) continue;
        for (const re of COUNTS[name]) {
          const m = s.match(re);
          if (m) { out[name] = parseCount(m[1]); break; }
        }
      }
    };
    let kinds = null;
    let others = null;
    let nearWho = null;
    for (const el of scope.querySelectorAll('*')) {
      if (nestedIn(el, scope) || !el.getClientRects().length) continue;
      const label = el.getAttribute('aria-label');
      if (label) {
        const l = norm(label);
        tryAll(l);
        const k = l.match(REACTION_KIND);
        if (k) kinds = (kinds || 0) + (parseCount(k[1]) || 0);
        if (WHO_REACTED.test(l) && nearWho === null) {
          for (let p = el.parentElement, i = 0; p && i < 3 && nearWho === null; p = p.parentElement, i++) {
            const m = norm(p.innerText).match(new RegExp('^(?:all reactions:?\\s*)?' + NUM + '$', 'i'));
            if (m) nearWho = parseCount(m[1]);
          }
        }
      }
      const tc = el.textContent;
      if (tc && tc.length <= 90 && /\d/.test(tc) && el.children.length <= 8) {
        const t = norm(el.innerText || tc);
        tryAll(t);
        if (others === null) {
          const o = t.match(AND_OTHERS);
          if (o) others = (parseCount(o[2]) || 0) + o[1].split(/\s*,\s*/).length;
        }
      }
      if (out.reactions !== null && out.comments !== null && out.shares !== null && out.views !== null) break;
    }
    if (out.reactions === null) out.reactions = kinds !== null ? kinds : others !== null ? others : nearWho;
    return out;
  }

  // ---- posts in lists and feeds ----

  /** A post's id parts (pfbid… or the numeric id) from its address, to spot links to it. */
  function postKeys(url) {
    const s = safeDecode(String(url || ''));
    const keys = new Set();
    (s.match(/pfbid0?[0-9A-Za-z]{12,}/g) || []).forEach((k) => keys.add(k));
    const re = /(?:\/posts\/|\/permalink\/|\/videos\/|\/reel\/|story_fbid=|[?&]fbid=|\/photos\/[^/]+\/)(\d{6,})/g;
    let m;
    while ((m = re.exec(s))) keys.add(m[1]);
    return Array.from(keys);
  }

  /** The words to look for: the longest stretch of `text` between links, as letters, at most 48 long. */
  function matchKeyOf(text) {
    const parts = String(text || '').split(/https?:\/\/\S+|www\.\S+/i).map(key).filter(Boolean);
    const longest = parts.sort((a, b) => b.length - a.length)[0] || '';
    return longest.slice(0, 48).trim();
  }

  /** The posts on the page: top-level articles in the main area (comments are articles inside them). */
  function postContainers() {
    const main = mainEl();
    let list = Array.from(main.querySelectorAll('[role="article"]')).filter((a) => !a.parentElement.closest('[role="article"]') && !isCommentArticle(a));
    if (!list.length) list = Array.from(main.querySelectorAll('[aria-posinset], [role="feed"] > *'));
    return list.filter((el) => el.getClientRects().length);
  }

  function linksTo(el, keys) {
    if (!keys.length) return false;
    return Array.from(el.querySelectorAll('a[href]')).some((a) => {
      const h = safeDecode(a.getAttribute('href') || '');
      return keys.some((k) => h.includes(k));
    });
  }

  /** The deepest element whose words include `want`. */
  function deepestWith(root, want) {
    if (!key(root.textContent).includes(want)) return null;
    let cur = root;
    for (;;) {
      const next = Array.from(cur.children).find((c) => key(c.textContent).includes(want));
      if (!next) return cur;
      cur = next;
    }
  }

  const GROUP_POST_HREF = /\/groups\/[^/?#]+\/(posts|permalink)\/[^/?#]+/;

  /** Up from a hit to the block that holds the whole post (it has the post's own link), at most 12 levels. */
  function containerOf(el) {
    const main = mainEl();
    let cur = el;
    for (let i = 0; i < 12 && cur && cur !== main; i++) {
      if (cur.querySelector && Array.from(cur.querySelectorAll('a[href]')).some((a) => GROUP_POST_HREF.test(a.getAttribute('href') || '') && !/comment_id=/.test(a.getAttribute('href')))) return cur;
      cur = cur.parentElement;
    }
    return el.closest('[role="article"], [aria-posinset]') || el;
  }

  function findPost(want, keys) {
    const strong = want && want.length >= 8;
    for (const el of postContainers()) {
      if ((strong && key(el.innerText || el.textContent).includes(want)) || linksTo(el, keys)) return el;
    }
    if (strong) {
      const hit = deepestWith(mainEl(), want);
      if (hit && !hit.closest('[contenteditable="true"]')) return containerOf(hit);
    }
    return null;
  }

  /** A group post's clean address (…/groups/{id}/posts/{post}/), or null (comment links never). */
  function groupPermalink(href) {
    let u;
    try { u = new URL(href, location.href); } catch (e) { return null; }
    if (u.searchParams.has('comment_id') || u.searchParams.has('reply_comment_id')) return null;
    const m = u.pathname.match(/^\/groups\/([^/]+)\/(posts|permalink)\/([^/?#]+)/);
    return m ? 'https://www.facebook.com/groups/' + m[1] + '/' + m[2] + '/' + m[3] + '/' : null;
  }

  function permalinkNow(container) {
    for (const a of container.querySelectorAll('a[href]')) {
      if (nestedIn(a, container)) continue;
      const u = groupPermalink(a.getAttribute('href'));
      if (u) return u;
    }
    return null;
  }

  const TIME_TEXT = /^(\d+\s*[smhdwy]|\d+\s*(min|mins|hr|hrs|minutes?|hours?|days?|araw|oras|minuto)( ago)?|just now|ngayon lang|yesterday|kahapon|.*\bat \d{1,2}:\d{2}.*|.*\d{1,2}:\d{2}\s*(am|pm|n\.?u\.?|n\.?h\.?).*|(january|february|march|april|may|june|july|august|september|october|november|december|enero|pebrero|marso|abril|mayo|hunyo|hulyo|agosto|setyembre|oktubre|nobyembre|disyembre) \d{1,2}.*)$/i;

  /** The post's own address from its time link; Facebook fills that link in when the mouse comes over it. */
  async function permalinkIn(container) {
    const now = permalinkNow(container);
    if (now) return now;
    const anchors = Array.from(container.querySelectorAll('a')).filter((a) => !nestedIn(a, container));
    const timeish = anchors.filter((a) => {
      const h = a.getAttribute('href');
      return !h || h === '#' || TIME_TEXT.test(ariaOf(a)) || TIME_TEXT.test(textOf(a));
    });
    for (const a of (timeish.length ? timeish : anchors).slice(0, 10)) {
      hover(a);
      a.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
      await sleep(rand(150, 350));
    }
    await pause(500, 900);
    return permalinkNow(container);
  }

  // ---- group_verify ----

  async function groupVerify(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await pageReady();
    if (groupMissing()) throw new FbError('group_missing', 'Facebook says this group is not available (deleted, or the address is wrong).');
    await lookAround(2, 4);
    await backToTop();
    step('Looked through the group');

    const state = membership();
    const trigger = state === 'not_member' || state === 'requested' ? null : composerTrigger();
    if (state === 'unknown' && !trigger) {
      throw new FbError('page_not_loaded', 'Could not tell whether you are a member: Facebook’s group page did not show "Joined" or "Join group". Is Facebook set to English?');
    }
    const top = headerText();
    const side = sideText();
    const member = state === 'member' || (state === 'unknown' && !!trigger);
    const privacy = privacyOf(top) || privacyOf(side);
    const memberCount = memberCountOf(top);
    const result = {
      member,
      requested: state === 'requested',
      name: groupName(),
      privacy,
      memberCount: memberCount !== null ? memberCount : memberCountOf(side),
      needsApproval: APPROVAL.test(top + ' ' + side) ? true : null,
      canPost: !member ? false : trigger ? true : onlyAdmins() ? false : null,
    };
    step(member ? 'You are a member' : result.requested ? 'Your request to join is waiting' : 'Not a member (Facebook shows "Join group")');
    return { ok: true, result: Object.assign(result, { steps }) };
  }

  // ---- group_share ----

  const REMOVE_PREVIEW = /(remove (the )?(link )?preview|remove (this )?attachment|remove link|alisin ang (link )?preview|alisin ang attachment|alisin ang link)/i;
  const POST_WORD = /^(post|i-post|mag-post|ipost)$/i;
  const NEXT_WORD = /^(next|susunod)$/i;

  const buttonIn = (dialog, re) => clickables(dialog).filter((el) => !disabled(el)).find((el) => says(el, re)) || null;
  const outsideBox = (el, box) => !box.contains(el);

  function previewState(c) {
    const imgs = Array.from(c.dialog.querySelectorAll('img, image, [role="img"]')).filter((el) => outsideBox(el, c.box) && visible(el))
      .filter((el) => { const r = el.getBoundingClientRect(); return r.width >= 60 && r.height >= 40; }).length;
    const links = Array.from(c.dialog.querySelectorAll('a[href]')).filter((a) => outsideBox(a, c.box) && visible(a))
      .filter((a) => !/^(#|javascript:)/i.test(a.getAttribute('href') || '#')).length;
    const remove = clickables(c.dialog).some((el) => REMOVE_PREVIEW.test(ariaOf(el)));
    return { imgs, links, remove };
  }

  function previewShown(c, base) {
    if (!c.dialog.isConnected) return false;
    const now = previewState(c);
    return now.remove || now.imgs > base.imgs || now.links > base.links;
  }

  /** All the words are in the box and the address comes after them (letters and digits compared). */
  function linkAtBottom(box, words, url) {
    const t = letters(box.innerText);
    const w = letters(words);
    const at = t.indexOf(w);
    return at >= 0 && t.indexOf(letters(url).slice(0, 30), at + w.length) >= 0;
  }

  /** Pastes the address at the end (an ordinary insert when the paste was ignored). */
  async function putLink(box, url) {
    caretAtEnd(box);
    pasteInto(box, url);
    await pause(400, 900);
    if (!letters(box.innerText).includes(letters(url).slice(0, 30))) {
      caretAtEnd(box);
      document.execCommand('insertText', false, url);
      await pause(200, 500);
      document.execCommand('insertText', false, ' ');
    }
  }

  /** Toasts, notes and dialogs on the page now. */
  const NOTICE = '[role="alert"], [role="alertdialog"], [role="status"], [aria-live="polite"], [aria-live="assertive"], [role="dialog"]';
  const notices = () => Array.from(document.querySelectorAll(NOTICE)).filter(visible);
  /** A notice's words, the open box's own words left out (they are ours, not Facebook's). */
  const noticeText = (el, c) => {
    const t = norm(el.innerText);
    return c && c.box.isConnected && el.contains(c.box) ? t.replace(norm(c.box.innerText), ' ') : t;
  };
  const noticesText = (c) => notices().map((el) => noticeText(el, c)).join(' \n ');

  /** The page's words outside the post box's dialog (for a toast Facebook drew without a role). */
  function outsideDialog(dialog) {
    const t = norm(document.body.innerText);
    return dialog && dialog.isConnected ? t.replace(norm(dialog.innerText), ' ') : t;
  }

  const countOf = (re, s) => (s.match(new RegExp(re.source, 'gi')) || []).length;

  /**
   * Presses Post in a group post box and waits for Facebook's answer: refused (thrown),
   * waiting for the admins, or taken (the box closed, the words left it, or the post shows).
   * Throws "unsure" when it cannot tell. `where` is for the message ("the group").
   */
  async function postAndWatch(task, c, dialog, post, words, step, where, patience = 0) {
    // What Facebook already said before Post (a note in the box about admins reviewing
    // posts) is not its answer: only new words count.
    // (notices with no opacity check: in a background tab Facebook's notes may never finish fading in)
    const noticesNow = () => Array.from(document.querySelectorAll(NOTICE)).filter(shown);
    const oldNotes = new Set(noticesNow().filter((el) => PENDING.test(noticeText(el, c)) || REFUSED.test(noticeText(el, c))));
    const pendingBefore = countOf(PENDING, outsideDialog(dialog));
    const want = matchKeyOf(words);
    const inFeedBefore = want.length >= 8 && !!findPost(want, []);
    const hadWords = letters(c.box.innerText).length > 0;
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    hover(post);
    await pause(150, 400);
    press(post);
    step('Pressed Post');

    const seen = () => {
      // (the box's own dialog counts again once Facebook swapped the box for its answer)
      const fresh = noticesNow().filter((el) => !oldNotes.has(el) || (el === dialog && !c.box.isConnected)).map((el) => noticeText(el, c));
      // the smallest notice saying so (the alert, not the whole dialog around it)
      const refusal = fresh.filter((t) => REFUSED.test(t)).sort((a, b) => a.length - b.length)[0];
      if (refusal) return { refused: refusal };
      if (fresh.some((t) => PENDING.test(t)) || countOf(PENDING, outsideDialog(dialog)) > pendingBefore) return { pending: true };
      return null;
    };
    // Signs that need no animation: a background tab draws no frames, so Facebook's box can
    // stay on the page after it took the post.
    const took = () => {
      if (!c.box.isConnected) return 'it cleared the post box away';
      if (hadWords && !letters(c.box.innerText)) return 'the words left the post box';
      if (!inFeedBefore && want.length >= 8 && findPost(want, [])) return 'the post shows in the group';
      return null;
    };
    const posting = () => !post.isConnected || disabled(post) || /posting|nagpo-?post|ipinopost/i.test(said(post))
      || !!dialog.querySelector('[role="progressbar"], [aria-busy="true"]') || c.box.getAttribute('contenteditable') === 'false';
    const settled = () => {
      const s = seen();
      if (s) return s;
      if (!dialog.isConnected || !visible(dialog)) return { closed: true };
      const t = took();
      return t ? { took: t } : null;
    };
    let outcome = await waitFor(settled, 8000, 500);
    if (!outcome && !posting()) {
      // Facebook did nothing at all (Post still on, the words still in the box): Post once more, from the keyboard
      step('Facebook did not react to Post: pressed it again with Enter');
      const enter = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true, composed: true };
      post.focus();
      post.dispatchEvent(new KeyboardEvent('keydown', enter));
      post.dispatchEvent(new KeyboardEvent('keyup', enter));
    }
    if (!outcome) outcome = await waitFor(settled, 30000, 500);
    if (!outcome && patience && posting()) {
      // (1.9.1) a video: Facebook keeps its box open with "Posting" until the upload is done
      step('Facebook is still uploading the video: waiting for it');
      const until = Date.now() + patience * Math.max(scale(), 0.5);
      while (!outcome && Date.now() < until && posting()) outcome = await waitFor(settled, 5000, 500);
      if (!outcome) outcome = await waitFor(settled, 10000, 500);
    }
    if (outcome && (outcome.closed || outcome.took)) outcome = (await waitFor(seen, 6000, 500)) || outcome;

    if (!outcome) {
      const err = errorIn(dialog);
      if (err) throw new FbError('fb_refused', 'Facebook did not post it: ' + err.slice(0, 200));
      throw new FbError('unsure', posting()
        ? 'Post was pressed and Facebook was still posting after ' + (patience ? Math.round(patience / 60000) + ' minutes' : '40 seconds') + ' (its box did not close). Look at ' + where + '; the box is left open in Chrome.'
        : 'Post was pressed but Facebook did not react (the Post button stayed on and the words stayed in the box). Look at ' + where + '; the box is left open in Chrome.');
    }
    if (outcome.refused) {
      throw new FbError('fb_refused', 'Facebook did not post it: ' + norm(outcome.refused).slice(0, 200));
    }
    return outcome;
  }

  async function groupShare(task, steps) {
    if (task.mode === 'share') return groupShareNative(task, steps);
    const step = (t) => steps.push(t);
    const words = String(task.text || '').trim();
    const postUrl = /^https:\/\/(www\.|web\.|m\.)?facebook\.com\/\S+$/i.test(String(task.postUrl || '').trim()) ? String(task.postUrl).trim() : '';

    gate();
    step('Signed in to Facebook');
    await pageReady();
    if (groupMissing()) throw new FbError('cannot_post', 'Facebook says this group is not available (deleted, or the address is wrong).');
    await lookAround(2, 5);
    await backToTop();
    step('Looked through the group');

    const state = membership();
    if (state === 'not_member') throw new FbError('not_member', 'Your Facebook account is not a member of this group (Facebook shows "Join group"). Join it first.');
    if (state === 'requested') throw new FbError('not_member', 'Your request to join this group is still waiting for its admins.');

    const trigger = await waitFor(() => composerTrigger(), 10000, 500);
    if (!trigger) {
      gate();
      if (onlyAdmins()) throw new FbError('cannot_post', 'Only the group’s admins can post in this group.');
      throw new FbError('no_composer', 'The group’s "Write something..." box was not found. Is Facebook set to English? (Facebook > Settings > Language)');
    }
    step('Found the "' + said(trigger).slice(0, 40) + '" box');
    before = new Set(editors());
    await humanPress(trigger);
    const c = await waitFor(() => composer(), 12000);
    if (!c) throw new FbError('no_composer', 'Facebook’s post box did not open after pressing "' + said(trigger).slice(0, 40) + '".');
    step('The post box opened');
    const expectPending = PENDING.test(noticesText(c)) || APPROVAL.test(noticesText(c));
    await pause(800, 1800);

    // The words first, then a blank line, then the Page post's address at the bottom
    // (Facebook draws the post's preview from it). Never the address first: a box that
    // would not clear glued the words onto it.
    if (norm(c.box.innerText)) {
      clearBox(c.box);
      await pause(400, 900);
      if (norm(c.box.innerText)) throw new FbError('needs_you', 'The group’s post box already had words in it that could not be cleared. It is left open in Chrome: clear it, type the words and press Post.');
    }

    await pause(500, 1200);
    caretAtEnd(c.box);
    let ok = await putWords(c.box, words, postUrl ? words + '\n\n' : words);
    if (ok && postUrl) {
      const base = previewState(c);
      await putLink(c.box, postUrl);
      if (!linkAtBottom(c.box, words, postUrl)) {
        // The address landed somewhere else: everything again, in one go, in order.
        clearBox(c.box);
        await pause(400, 900);
        caretAtEnd(c.box);
        ok = await putWords(c.box, words, words + '\n\n' + postUrl);
      }
      if (ok && await waitFor(() => previewShown(c, base), 10000, 500)) step('Facebook drew the post’s preview');
      ok = ok && linkAtBottom(c.box, words, postUrl);
      if (ok) step('The Page post’s address is at the bottom, after a blank line');
    }
    if (!ok) throw new FbError('needs_you', 'The words could not be typed into the group’s post box. It is left open in Chrome: type or paste them and press Post.');
    step('Typed the words');

    // Post (some boxes ask "Next" first); only ever inside the box.
    let dialog = c.dialog;
    let post = await waitFor(() => buttonIn(dialog, POST_WORD), 8000);
    if (!post) {
      const next = buttonIn(dialog, NEXT_WORD);
      if (next) {
        step('Pressed "' + said(next).slice(0, 20) + '"');
        await humanPress(next);
        // the box's next page (the same dialog, or the one Facebook put on top of it)
        post = await waitFor(() => {
          dialog = dialogs().pop() || dialog;
          return buttonIn(dialog, POST_WORD);
        }, 10000);
      }
    }
    if (!post) throw new FbError('needs_you', 'Facebook’s Post button did not turn on. The group’s post box is left open in Chrome with the words in it: press Post there.');
    step('Found the "' + said(post).slice(0, 30) + '" button');

    if (task.dryRun) {
      step('Test run: stopped before pressing it (nothing was posted)');
      return { ok: true, result: { posted: false, pending: false, permalink: null, dryRun: true, steps } };
    }

    const outcome = await postAndWatch(task, c, dialog, post, words, step, 'the group');
    if (outcome.pending) {
      step('Facebook says the post waits for the group’s admins');
      return { ok: true, result: { posted: true, pending: true, permalink: null, steps } };
    }
    step(outcome.took ? 'Facebook took the post: ' + outcome.took : 'Facebook closed the post box');
    const mine = await waitFor(() => findPost(matchKeyOf(words), []), 8000, 700);
    const permalink = mine ? await permalinkIn(mine) : null;
    if (permalink) step('Found the new post’s link');
    else if (!mine) step('The new post did not show in the group yet');
    return { ok: true, result: { posted: true, pending: !mine && expectPending, permalink, steps } };
  }

  // ---- group_share with Facebook's own Share (the Page post > Share > Group > the group) ----

  const GROUP_CHOICE = /^(share to a group|share in a group|share to group|post in a group|group|groups|ibahagi sa (isang )?(grupo|group)|grupo|mga grupo)$/i;
  const DESTINATION = /^(feed|news feed|your feed|share to feed|ibahagi sa feed)$/i;
  const GROUP_SEARCH = /(search (for )?groups|search groups|find a group|hanapin ang (mga )?grupo|maghanap ng (mga )?grupo|search|hanapin|maghanap)/i;
  const CHOICE_ITEMS = SHARE_CANDIDATES + ', [role="menuitem"], [role="option"], [role="listitem"]';
  const PICK_ITEMS = '[role="button"], [role="option"], [role="listitem"], [role="radio"], [role="link"], [role="menuitem"], [role="row"], [role="gridcell"]';
  /** Dialogs on the page (opacity left out, see `shown`). */
  const dialogsNow = () => Array.from(document.querySelectorAll('[role="dialog"]')).filter(shown);
  const freshScopes = (before) => dialogsNow().filter((d) => !before.has(d))
    .concat(Array.from(document.querySelectorAll('[role="menu"], [role="listbox"]')).filter(shown));
  const pressEscape = () => (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true, cancelable: true }));

  /** "Group" in the share box or menu Facebook opened after `before`. */
  function groupChoice(before) {
    for (const sc of freshScopes(before).reverse()) {
      const hit = deepest(Array.from(sc.querySelectorAll(CHOICE_ITEMS)).filter(shown).filter((el) => GROUP_CHOICE.test(said(el))))[0];
      if (hit) return hit;
    }
    return null;
  }

  /** A newer share box hides "Group" behind its "Feed" picker. */
  function destinationPicker(before) {
    for (const sc of freshScopes(before).reverse()) {
      const hit = deepest(Array.from(sc.querySelectorAll(CHOICE_ITEMS)).filter(shown).filter((el) => DESTINATION.test(said(el))))[0];
      if (hit) return hit;
    }
    return null;
  }

  /** What the share box offered instead, for the error. */
  function choicesDiag(before) {
    const seen = [];
    for (const sc of freshScopes(before)) {
      for (const el of sc.querySelectorAll(CHOICE_ITEMS)) {
        const t = shown(el) ? said(el).slice(0, 25) : '';
        if (t && !seen.includes(t)) seen.push(t);
        if (seen.length >= 10) break;
      }
    }
    return seen.length ? 'it showed ' + seen.map((t) => '"' + t + '"').join(', ') : 'no share box or menu opened';
  }

  /** A line that is the group's name (Facebook may cut a long one with "…"). */
  function sameName(line, want) {
    const raw = norm(line);
    const cut = /(…|\.\.\.)$/.test(raw);
    const k = key(raw.replace(/(…|\.\.\.)$/, ''));
    return !!k && (k === want || (cut && k.length >= 12 && want.startsWith(k)));
  }

  /** The group in Facebook's list of groups: the smallest item with a line that is its name. */
  function groupOption(scope, want) {
    const hits = Array.from(scope.querySelectorAll(PICK_ITEMS)).filter(shown)
      .filter((el) => String(el.innerText || '').split('\n').some((l) => sameName(l, want)));
    return deepest(hits)[0] || null;
  }

  function pickerSearch(scope) {
    const inputs = Array.from(scope.querySelectorAll('input[type="search"], input[type="text"], input:not([type]), [role="combobox"], [role="searchbox"]')).filter(shown);
    let el = inputs.find((x) => GROUP_SEARCH.test(ariaOf(x) + ' ' + norm(x.getAttribute('placeholder')))) || inputs[0] || null;
    if (el && el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA') el = el.querySelector('input, textarea') || el;
    return el;
  }

  /** The topmost post box, and whether its dialog names the group (never the share box for your own feed). */
  function groupComposer(want) {
    const probe = want.length > 20 ? want.slice(0, 16) : want;
    const list = dialogsNow();
    for (let i = list.length - 1; i >= 0; i--) {
      const d = list[i];
      const box = Array.from(d.querySelectorAll('[contenteditable="true"]')).filter(shown)
        .find((el) => !COMMENT_BOX.test(ariaOf(el) + ' ' + norm(el.getAttribute('aria-placeholder'))));
      if (box) return { dialog: d, box, named: key(d.innerText).includes(probe) };
    }
    return null;
  }

  async function groupShareNative(task, steps) {
    const step = (t) => steps.push(t);
    const words = String(task.text || '').trim();
    const name = norm(task.groupName);
    const want = key(name);
    if (!want) throw new FbError('bad_task', 'The group has no name to look for in Facebook’s list.');
    gate();
    step('Signed in to Facebook');

    let button = await waitFor(() => shareButton(task), 10000, 500);
    if (!button) {
      if (!viewingReel()) {
        await lookAround(1, 2, () => shareButton(task));
        await backToTop();
      }
      button = await waitFor(() => shareButton(task), 12000, 500);
    }
    if (!button) {
      if (postMissing()) throw new FbError('post_missing', 'Facebook says the Page post is not available (deleted, or not public yet).');
      throw new FbError('no_share_button', 'The Page post’s Share button was not found (' + shareDiag(task) + '). Is Facebook set to English? (Facebook > Settings > Language)');
    }
    step('Found the Page post’s Share button');
    await pause(900, 2200);
    const before = new Set(dialogsNow());
    await humanPress(button);

    // the share box or menu: its "Group" choice (in a newer box, behind its "Feed" picker)
    let choice = await waitFor(() => groupChoice(before), 10000, 500);
    if (!choice) {
      const dest = destinationPicker(before);
      if (dest) {
        step('Opened the "' + said(dest).slice(0, 20) + '" picker');
        await humanPress(dest);
        choice = await waitFor(() => groupChoice(before), 6000, 500);
      }
    }
    if (!choice) {
      const diag = choicesDiag(before);
      pressEscape();
      throw new FbError('no_group_choice', 'Facebook’s share box showed no "Group" choice (' + diag + '). Nothing was shared.');
    }
    step('Picked "' + said(choice).slice(0, 30) + '"');
    const beforePicker = new Set(dialogsNow());
    await humanPress(choice);

    // the list of your groups: the group by its name, searched for when it is not shown
    const scope = () => {
      const fresh = dialogsNow().filter((d) => !beforePicker.has(d));
      return fresh[fresh.length - 1] || dialogsNow().pop() || document.body;
    };
    await waitFor(() => groupOption(scope(), want) || pickerSearch(scope()), 10000, 500);
    let option = groupOption(scope(), want);
    if (!option) {
      const input = pickerSearch(scope());
      if (input) {
        await fillText(input, name.slice(0, 40));
        step('Searched the list for "' + name.slice(0, 40) + '"');
        option = await waitFor(() => groupOption(scope(), want), 10000, 500);
      }
    }
    if (!option) {
      pressEscape();
      throw new FbError('group_not_found', '"' + name.slice(0, 80) + '" was not in Facebook’s list of your groups to share to. Nothing was shared.');
    }
    step('Picked the group');
    await humanPress(option);

    // the post box for that group, the Page post in it; never a box that does not name the group
    const c = await waitFor(() => {
      const g = groupComposer(want);
      return g && g.named ? g : null;
    }, 12000, 500);
    if (!c) {
      pressEscape();
      throw new FbError('no_composer', 'Facebook’s post box for "' + name.slice(0, 80) + '" did not open (the open box does not name the group), so nothing was shared.');
    }
    step('The post box for the group opened');
    const expectPending = PENDING.test(noticesText(c)) || APPROVAL.test(noticesText(c));
    await pause(800, 1800);
    if (norm(c.box.innerText)) clearBox(c.box);
    caretAtEnd(c.box);
    if (!await putWords(c.box, words, words)) throw new FbError('needs_you', 'The words could not be typed into Facebook’s post box. It is left open in Chrome: type or paste them and press Post.');
    step('Typed the words');

    const post = await waitFor(() => buttonIn(c.dialog, POST_WORD) || buttonIn(c.dialog, /^(share|ibahagi)$/i), 8000);
    if (!post) throw new FbError('needs_you', 'Facebook’s Post button did not turn on. The post box is left open in Chrome with the words in it: press Post there.');
    step('Found the "' + said(post).slice(0, 30) + '" button');
    if (task.dryRun) {
      step('Test run: stopped before pressing it (nothing was posted)');
      return { ok: true, result: { posted: false, pending: false, permalink: null, dryRun: true, steps } };
    }

    const outcome = await postAndWatch(task, c, c.dialog, post, words, step, 'the group');
    if (outcome.pending) {
      step('Facebook says the post waits for the group’s admins');
      return { ok: true, result: { posted: true, pending: true, permalink: null, steps } };
    }
    step(outcome.took ? 'Facebook took the post: ' + outcome.took : 'Facebook closed the post box');
    // the group's lists are read later (group_check): published, waiting for the admins, or declined
    return { ok: true, result: { posted: true, pending: expectPending, permalink: null, steps } };
  }

  // ---- group_check ----

  async function groupCheck(task, steps) {
    const step = (t) => steps.push(t);
    const phase = task.phase || 'posted';
    const list = { posted: 'published', pending: 'pending', declined: 'declined' }[phase] || 'published';
    const want = matchKeyOf(task.match);
    const keys = postKeys(task.postUrl);
    if (want.length < 8 && !keys.length) throw new FbError('bad_task', 'Nothing to look for: no words and no Page post address.');

    gate();
    if (phase === 'posted') step('Signed in to Facebook');
    await pageReady();
    let found = findPost(want, keys);
    if (!found) found = await lookAround(task.first === false ? 1 : 2, task.first === false ? 3 : 5, () => findPost(want, keys));
    if (!found) {
      await pause(800, 1600);
      found = findPost(want, keys);
    }
    if (!found) {
      const state = membership();
      if (state === 'not_member' || state === 'requested') throw new FbError('not_member', 'Your Facebook account is no longer a member of this group.');
      step('Not in the ' + list + ' list');
      return { ok: true, result: { state: 'not_found', permalink: null, steps } };
    }
    step('Found the post in the ' + list + ' list');
    let permalink = null;
    if (list === 'published') {
      permalink = await permalinkIn(found);
      if (permalink) step('Found its link');
    }
    return { ok: true, result: { state: list, permalink, steps } };
  }

  // ---- (1.11.0, 2026-12-23) who is behind the numbers ----
  // The user: "it says 2 comments but no way to see those comments (of course we need to see
  // those as well) and so on". After the numbers, post_metrics reads the comments under the
  // post (who, the words, when Facebook says, the comment's own link; "View more comments"
  // and a comment's "See more" are pressed, a few times at most), the kinds of reactions
  // ("Like: 3 people"), and the names in Facebook's own "who reacted" and "who shared" lists
  // (opened from the post's numbers, scrolled a little, closed again). Each part is read on
  // its own: one that fails is said in the steps and the numbers stay as they were read.

  const KIND_OF = { like: 'like', gusto: 'like', love: 'love', puso: 'love', care: 'care', alaga: 'care', haha: 'haha', nakakatawa: 'haha',
    wow: 'wow', nakakamangha: 'wow', sad: 'sad', malungkot: 'sad', angry: 'angry', galit: 'angry' };
  const KIND_COUNT = new RegExp('^(like|love|care|haha|wow|sad|angry|gusto|puso|alaga|nakakatawa|nakakamangha|malungkot|galit)\\s*:\\s*' + NUM + '(?:\\s+(?:people|person|tao|katao))?$', 'i');
  /** "View more comments", "View 3 more comments", "See all 5 replies", "2 replies", "Ana replied · 2 replies", and the Filipino ones. */
  const MORE_COMMENTS = /^((view|see|show) (\d+ )?(more|previous|all|other|earlier)( \d+)? (comments?|replies|reply)|(view|see) (\d+ )?(comments?|replies|reply)|\d+ (more )?(replies|reply)|.{1,60} replied( · \d+ repl(y|ies))?|(tingnan|ipakita|makita) (ang )?(\d+ )?(pa(ng)? )?(iba pang|lahat ng|higit pang|nakaraang|na )?(mga )?(komento|sagot|tugon)|\d+ (na )?(sagot|tugon))$/i;
  const SEE_MORE = /^(see more|tingnan pa|higit pa)$/i;
  const SHARES_LABEL = new RegExp('^' + NUM + '\\s+(?:shares?|(?:na |mga )?(?:pagbabahagi|share|beses na ibinahagi|ibinahagi))$', 'i');
  const REACTIONS_OF_COMMENT = new RegExp('^' + NUM + '\\s+(?:reactions?|(?:na |mga )?(?:reaksyon|reaksiyon))\\b', 'i');
  const SHUT = /^(close|isara)$/i;
  const COMMENTS_MAX = 100;
  const PEOPLE_MAX = 60;
  const NOT_PEOPLE = new Set(['groups', 'pages', 'page', 'pg', 'events', 'watch', 'reel', 'reels', 'photo', 'photos', 'photo.php', 'hashtag', 'stories',
    'story.php', 'marketplace', 'gaming', 'help', 'settings', 'notifications', 'messages', 'friends', 'bookmarks', 'search', 'login', 'policies',
    'privacy', 'ads', 'business', 'me', 'sharer', 'sharer.php', 'share', 'permalink.php', 'l.php', 'home.php', 'video', 'videos', 'live',
    'fundraisers', 'saved', 'memories', 'plugins', 'dialog', 'about', 'careers', 'legal', 'terms', 'recover', 'checkpoint', 'composer', 'media',
    'public', 'places', 'offers', 'jobs', 'games', 'lite', 'mobile', 'latest', 'feeds', 'story', 'notes', 'apps', 'developers', 'campaign',
    'watchparty', 'commerce', 'shops', 'instantgames', 'messenger', 'onthisday', 'privacy_center', 'reg', 'r.php', 'ufi']);

  /** A person's own address from a link (as the friend finder reads them): {key, url}, or null. */
  function personOf(href) {
    let u;
    try { u = new URL(String(href || ''), location.origin); } catch (e) { return null; }
    if (!/(^|\.)facebook\.com$/i.test(u.hostname)) return null;
    const path = u.pathname.replace(/^\/+|\/+$/g, '');
    let k = null;
    let m = path.match(/^groups\/[^/]+\/user\/(\d{5,20})/);
    if (m) k = m[1];
    else if (/^profile\.php$/i.test(path)) k = /^\d{5,20}$/.test(u.searchParams.get('id') || '') ? u.searchParams.get('id') : null;
    else if ((m = path.match(/^people\/[^/]+\/(\d{5,20})/))) k = m[1];
    else {
      const parts = path.split('/');
      const first = (parts[0] || '').toLowerCase();
      if (parts.length === 1 && first && !NOT_PEOPLE.has(first) && /^[a-z0-9.]{5,50}$/.test(first) && /[a-z]/.test(first)) k = first;
    }
    return k ? { key: k, url: /^\d+$/.test(k) ? 'https://www.facebook.com/profile.php?id=' + k : 'https://www.facebook.com/' + k } : null;
  }

  /** In this comment itself, not in a reply nested inside it. */
  const ownIn = (el, art) => el.closest('[role="article"]') === art;

  function readComment(art) {
    const label = ariaOf(art);
    const links = Array.from(art.querySelectorAll('a[href]')).filter((l) => ownIn(l, art));
    let who = null;
    let name = '';
    for (const l of links) {
      const p = personOf(l.href);
      const t = norm(l.innerText || ariaOf(l));
      if (p && t && t.length <= 80 && !TIME_TEXT.test(t)) { who = p; name = t; break; }
    }
    if (!name) {
      const m = label.match(/^(?:comment|reply|komento|tugon|sagot) (?:by|ni|mula kay|mula sa) (.{2,80}?)(?: to | sa | \d| (?:a|an|one) [a-z]+ ago| [a-z]+ ago|$)/i);
      name = m ? m[1] : '';
    }
    if (!name) return null;
    let id = null;
    let link = null;
    let when = '';
    const timeLink = links.find((l) => /[?&](comment_id|reply_comment_id)=/.test(l.href));
    if (timeLink) {
      try {
        const u = new URL(timeLink.href, location.origin);
        id = u.searchParams.get('reply_comment_id') || u.searchParams.get('comment_id');
        const keep = new URL(u.origin + u.pathname);
        ['comment_id', 'reply_comment_id'].forEach((k) => { if (u.searchParams.get(k)) keep.searchParams.set(k, u.searchParams.get(k)); });
        link = keep.href;
      } catch (e) { /* no link */ }
      when = norm(timeLink.innerText || ariaOf(timeLink));
    }
    if (!when) {
      const m = label.match(/(\d+ \w+ ago|(?:a|an|one) \w+ ago|\d+ \w+ ang nakalipas)$/i);
      when = m ? m[1] : '';
    }
    const blocks = Array.from(art.querySelectorAll('div[dir="auto"]')).filter((el) => ownIn(el, art));
    const lines = [];
    for (const el of blocks.filter((el) => !blocks.some((o) => o !== el && el.contains(o)))) {
      const a = el.closest('a[href]');
      if (a && personOf(a.href)) continue; // the name
      const t = String(el.innerText || '').trim();
      if (!t || t === name || lines.includes(t) || SEE_MORE.test(t)) continue;
      lines.push(t);
    }
    const media = Array.from(art.querySelectorAll('img')).some((i) => ownIn(i, art) && i.getBoundingClientRect().width > 48);
    let likes = null;
    for (const el of art.querySelectorAll('[aria-label]')) {
      if (!ownIn(el, art)) continue;
      const m = ariaOf(el).match(REACTIONS_OF_COMMENT);
      if (m) { likes = parseCount(m[1]); break; }
    }
    return {
      id, name: name.slice(0, 190), key: who ? who.key : null, url: who ? who.url : null, text: lines.join('\n').slice(0, 3000),
      when: when.slice(0, 40), link, reply: /^(reply|tugon|sagot)\b/i.test(label), media, likes,
    };
  }

  /** "View more comments" and a long comment's "See more", a few times at most. */
  async function openComments(where, step) {
    const done = new Set();
    let pressed = 0;
    for (let round = 0; round < 8; round++) {
      const more = clickables(where).filter((el) => !done.has(el) && !disabled(el) && MORE_COMMENTS.test(said(el)));
      const longOnes = Array.from(where.querySelectorAll('[role="article"] [role="button"]'))
        .filter((el) => !done.has(el) && isCommentArticle(el.closest('[role="article"]')) && visible(el) && SEE_MORE.test(textOf(el)));
      const next = more[0] || longOnes[0];
      if (!next) break;
      done.add(next);
      await humanPress(next);
      pressed++;
      await pause(1200, 2400);
    }
    if (pressed) step('Opened more comments (' + pressed + ' press' + (pressed === 1 ? '' : 'es') + ')');
  }

  function readComments(where) {
    const out = [];
    const seen = new Set();
    for (const a of where.querySelectorAll('[role="article"]')) {
      if (out.length >= COMMENTS_MAX) break;
      if (!isCommentArticle(a) || !a.getClientRects().length) continue;
      const c = readComment(a);
      if (!c || (!c.text && !c.media)) continue;
      const k = c.id || (c.name + '|' + c.text);
      if (seen.has(k)) continue;
      seen.add(k);
      out.push(c);
    }
    return out;
  }

  /** {like: 3, love: 1}: the kinds Facebook shows by the post's reactions ("Like: 3 people"). */
  function readKinds(scope) {
    const kinds = {};
    for (const el of scope.querySelectorAll('[aria-label]')) {
      if (nestedIn(el, scope)) continue;
      const m = ariaOf(el).match(KIND_COUNT);
      if (!m) continue;
      const k = KIND_OF[m[1].toLowerCase()];
      const n = parseCount(m[2]);
      if (k && n !== null) kinds[k] = Math.max(kinds[k] || 0, n);
    }
    return Object.keys(kinds).length ? kinds : null;
  }

  /** What opens Facebook's list of who reacted: the count by the reaction icons ("12", "Ana and 11 others"), else an icon. */
  function reactionsOpener(scope) {
    const own = clickables(scope).filter((el) => !nestedIn(el, scope) && !disabled(el));
    const near = [];
    for (const t of scope.querySelectorAll('[aria-label]')) {
      if (nestedIn(t, scope) || !WHO_REACTED.test(ariaOf(t))) continue;
      for (let p = t.parentElement, i = 0; p && i < 4; p = p.parentElement, i++) {
        near.push(...own.filter((el) => p.contains(el) && !t.contains(el)));
        if (near.length) break;
      }
    }
    const count = (el) => {
      const t = textOf(el);
      return /^(all reactions:?\s*)?\d[\d.,]*\s*[KkM]?$/i.test(t) || AND_OTHERS.test(t);
    };
    return near.find(count) || own.find(count) || own.find((el) => KIND_COUNT.test(ariaOf(el))) || null;
  }

  function sharesOpener(scope) {
    return clickables(scope).find((el) => !nestedIn(el, scope) && !disabled(el) && (SHARES_LABEL.test(textOf(el)) || SHARES_LABEL.test(ariaOf(el)))) || null;
  }

  function scrollerIn(box) {
    return Array.from(box.querySelectorAll('div')).find((el) => el.scrollHeight > el.clientHeight + 40 && /(auto|scroll)/.test(getComputedStyle(el).overflowY)) || null;
  }

  /** Facebook's own list of people (who reacted / who shared): opened from `opener`, read, closed. */
  async function peopleFrom(opener, what, step) {
    const before = new Set(dialogs());
    await humanPress(opener);
    const box = await waitFor(() => dialogs().filter((d) => !before.has(d)).reverse().find((d) => d.querySelector('a[href]')), 8000);
    if (!box) {
      step('The list of ' + what + ' did not open');
      return null;
    }
    await pause(900, 1800);
    const people = new Map();
    const take = () => {
      for (const a of box.querySelectorAll('a[href]')) {
        if (people.size >= PEOPLE_MAX) return;
        const p = personOf(a.href);
        const name = norm(a.innerText || ariaOf(a));
        if (!p || !name || name.length > 80 || people.has(p.key)) continue;
        people.set(p.key, { key: p.key, url: p.url, name: name.slice(0, 190) });
      }
    };
    take();
    for (let i = 0; i < 4 && people.size < PEOPLE_MAX; i++) {
      const sc = scrollerIn(box);
      if (!sc) break;
      const was = people.size;
      sc.scrollTop = sc.scrollHeight;
      await pause(1200, 2200);
      take();
      if (people.size === was) break;
    }
    const shut = clickables(box).find((el) => SHUT.test(ariaOf(el))) || clickables(box).find((el) => SHUT.test(textOf(el)));
    if (shut) press(shut);
    else pressEscape();
    await pause(600, 1200);
    if (box.isConnected && visible(box)) pressEscape();
    step('Read the list of ' + what + ': ' + people.size);
    return Array.from(people.values());
  }

  /**
   * The comments, the kinds of reactions and who reacted / shared, each on its own. (1.11.1) Only
   * in the post (`scope`) and its comments (`where`): 1.11.0 read the whole page when the post
   * had no comments open, and kept other posts' comments.
   */
  async function readWho(scope, where, counts, step) {
    const out = { commentList: [] };
    try {
      const kinds = readKinds(scope);
      if (kinds) out.reactionKinds = kinds;
    } catch (e) { /* the numbers are enough */ }
    if (counts.comments === null || counts.comments > 0) {
      try {
        await openComments(where, step);
        out.commentList = readComments(where);
        step('Read the comments: ' + out.commentList.length);
      } catch (e) {
        step('Could not read the comments: ' + String((e && e.message) || e).slice(0, 120));
      }
    }
    if (counts.reactions > 0) {
      try {
        const opener = reactionsOpener(scope);
        if (opener) {
          const list = await peopleFrom(opener, 'who reacted', step);
          if (list) out.reactorList = list;
        } else {
          step('No list of who reacted to open');
        }
      } catch (e) {
        step('Could not read who reacted: ' + String((e && e.message) || e).slice(0, 120));
      }
    }
    if (counts.shares > 0) {
      try {
        const opener = sharesOpener(scope);
        if (opener) {
          const list = await peopleFrom(opener, 'who shared', step);
          if (list) out.sharerList = list;
        }
      } catch (e) {
        step('Could not read who shared: ' + String((e && e.message) || e).slice(0, 120));
      }
    }
    return out;
  }

  // ---- post_metrics ----

  // (1.11.1, 2026-12-23) The user: "it says i have 102 commments and 154 reactions but i don't have
  // it when i checked in the group it shared". Facebook shows no numbers at all under a post nobody
  // reacted to or commented on; 1.11.0 then read the rest of the page (the group's other posts, the
  // side column) and took the first numbers there, and their comments. Now only the post is read.
  const LIKE_BUTTON = /^(like|remove like|change like reaction|react|gusto|i-like|alisin ang gusto|mag-react)(\s*,.*)?$/i;
  const COMMENT_BUTTON = /^(comment|leave a comment|write a comment|magkomento|mag-komento|komento|mag-iwan ng komento)(\s*,.*)?$/i;
  const isPostButton = (el) => LIKE_BUTTON.test(ariaOf(el)) || LIKE_BUTTON.test(textOf(el)) || COMMENT_BUTTON.test(ariaOf(el)) || COMMENT_BUTTON.test(textOf(el));
  /** A post's own Like / Comment buttons in a scope (a comment's are inside the comment). */
  const ownButtons = (scope) => clickables(scope).filter((el) => !nestedIn(el, scope) && isPostButton(el));
  /** Every post's Like / Comment buttons in a scope (not a comment's). */
  const postButtonsIn = (scope) => clickables(scope).filter((el) => {
    const art = el.closest('[role="article"]');
    return !(art && isCommentArticle(art)) && isPostButton(el);
  });

  /** Up from the post's words to the first block that has its own Like / Comment buttons. */
  function blockWithButtons(el, root) {
    for (let cur = el, i = 0; cur && i < 30; cur = cur.parentElement, i++) {
      if (ownButtons(cur).length) return cur;
      if (cur === root) break;
    }
    return null;
  }

  /** The post's whole block, its comments too: up from `block` while no other post's buttons come in. */
  function wholePost(block, root) {
    if (block.matches('[role="article"]')) return block;
    const mine = new Set(postButtonsIn(block));
    const all = postButtonsIn(root);
    let cur = block;
    while (cur !== root && cur.parentElement && cur.parentElement !== root && root.contains(cur.parentElement)) {
      const p = cur.parentElement;
      if (all.some((b) => !mine.has(b) && p.contains(b))) break;
      cur = p;
    }
    return cur;
  }

  /** The address asked for is the page open now (its post id is in it). */
  const onItsPage = (keys) => keys.some((k) => safeDecode(location.href).includes(k));

  /**
   * The post whose numbers are asked for: {post, root, how}, or null. In a dialog showing it, else
   * on the page: the post with the words that were shared or a link to its own address; else, on
   * its own page, the first post there.
   */
  function metricsPost(task) {
    const want = matchKeyOf(task.match);
    const strong = want.length >= 8;
    const keys = postKeys(task.url);
    const main = mainEl();
    for (const r of dialogs().reverse().concat([main])) {
      let tops = Array.from(r.querySelectorAll('[role="article"]')).filter((a) => visible(a) && !a.parentElement.closest('[role="article"]') && !isCommentArticle(a));
      if (!tops.length) tops = Array.from(r.querySelectorAll('[aria-posinset]')).filter((a) => visible(a) && !a.parentElement.closest('[aria-posinset]'));
      const hit = tops.find((a) => (strong && key(a.innerText || a.textContent).includes(want)) || linksTo(a, keys));
      if (hit) return { post: hit, root: r, how: strong && key(hit.innerText || hit.textContent).includes(want) ? 'words' : 'address' };
      if (strong) {
        const words = deepestWith(r, want);
        const inComment = words && words.closest('[role="article"]') && isCommentArticle(words.closest('[role="article"]'));
        if (words && !words.closest('[contenteditable="true"]') && !inComment) {
          const block = blockWithButtons(words, r);
          if (block) return { post: block, root: r, how: 'words' };
        }
      }
      if (r === main && onItsPage(keys)) {
        if (tops.length) return { post: tops[0], root: r, how: 'first' };
        const likes = postButtonsIn(r).filter((b) => LIKE_BUTTON.test(ariaOf(b)) || LIKE_BUTTON.test(textOf(b)));
        if (likes.length) {
          let unit = likes[0];
          while (unit.parentElement && unit.parentElement !== r && !likes.some((o) => o !== likes[0] && unit.parentElement.contains(o))) unit = unit.parentElement;
          return { post: unit, root: r, how: 'first' };
        }
      }
    }
    return null;
  }

  /**
   * (1.20.0) On your own profile (facebook.com/me opens it): a link of a post that is not yours (the
   * Page post a share shows inside it) names another page or person; a photo or a video names nobody.
   */
  function yoursOnProfile() {
    const name = (location.pathname.split('/')[1] || '').toLowerCase();
    const id = new URLSearchParams(location.search).get('id') || '';
    const me = name && name !== 'profile.php' && name !== 'me' ? name : '';
    if (!me && !id) return null;
    return (u) => {
      let x;
      try { x = new URL(u); } catch (e) { return false; }
      const m = x.pathname.match(/^\/([^/]+)\/(posts|videos)\//);
      if (m) return m[1].toLowerCase() === me || m[1] === id;
      if (/^\/(permalink|story)\.php$/.test(x.pathname)) return !x.searchParams.get('id') || !id || x.searchParams.get('id') === id;
      return true;
    };
  }

  /**
   * (1.20.0) Down the page a screen at a time until the post with the words shows: at most
   * `most` screens, or until nothing more comes (the end of the list).
   */
  async function lookDown(task, most, step) {
    let still = 0;
    let lastY = -1;
    let lastH = -1;
    for (let i = 0; i < most; i++) {
      await glide(randInt(500, 1000));
      await pause(900, 2200);
      const hit = metricsPost(task);
      if (hit) {
        step('Found it ' + (i + 1) + ' screen' + (i ? 's' : '') + ' down');
        return hit;
      }
      const y = Math.round(window.scrollY || (document.scrollingElement && document.scrollingElement.scrollTop) || 0);
      const h = (document.scrollingElement || document.documentElement).scrollHeight;
      still = y === lastY && h === lastH ? still + 1 : 0;
      if (still >= 3) {
        step('The list ended after ' + (i + 1) + ' screens');
        break;
      }
      lastY = y;
      lastH = h;
      if (i > 2 && Math.random() < 0.15) {
        await glide(-randInt(150, 400));
        await pause(700, 1500);
      }
    }
    return null;
  }

  async function postMetrics(task, steps) {
    const step = (t) => steps.push(t);
    // (1.20.0) no address of its own: looked for down the profile or the group's "your posts" by its words
    const find = !!task.find;
    const where = task.kind === 'group' ? 'your posts in the group' : 'your profile';
    if (find && matchKeyOf(task.match).length < 8) throw new FbError('bad_task', 'Nothing to look for: the post has too few words.');
    gate();
    step('Signed in to Facebook');
    await pageReady();
    if (!find && postGone()) throw new FbError('post_missing', 'Facebook says this post is not available (deleted, declined, or not visible to you).');
    await lookAround(find ? 1 : 2, find ? 2 : 4);
    await backToTop();

    const none = (c) => Object.values(c).every((v) => v === null);
    let found = metricsPost(task);
    if (!found && find) found = await lookDown(task, Math.max(4, Math.min(40, Number(task.depth) || 12)), step);
    let counts = found ? readCounts(found.post) : null;
    if (!found || none(counts)) {
      // Facebook may still be drawing the post or its numbers
      await pause(1500, 3000);
      found = metricsPost(task) || found;
      counts = found && found.post.isConnected ? readCounts(found.post) : null;
    }
    if (!found || !found.post.isConnected) {
      if (find) {
        if (task.kind === 'group') {
          const state = membership();
          if (state === 'not_member' || state === 'requested') throw new FbError('not_member', 'Your Facebook account is no longer a member of this group.');
        }
        throw new FbError('not_found_here', 'The post was not found on ' + where + ' by its words, so its numbers were not read.');
      }
      throw new FbError('not_on_page', onItsPage(postKeys(task.url))
        ? 'The post was not found on its page, so its numbers were not read (nothing from other posts is taken).'
        : 'Facebook did not open the post (the address shows something else), so its numbers were not read.');
    }
    const post = found.post;
    step(found.how === 'words' ? 'Found the post by its words' : found.how === 'address' ? 'Found the post by its address' : 'Took the first post on its page');
    // (1.20.0) its own link, so the next reads open the post itself
    let permalink = null;
    if (find) {
      try {
        permalink = task.kind === 'group' ? await permalinkIn(post) : await ownPostLinkIn(post, postKeys(task.postUrl), yoursOnProfile());
      } catch (e) { /* read without it */ }
      step(permalink ? 'Found its link' : 'Its own link did not show');
    }
    // no number by the post's own buttons: Facebook shows none when it is 0
    if (ownButtons(post).length) {
      ['reactions', 'comments', 'shares'].forEach((k) => { if (counts[k] === null) counts[k] = 0; });
    } else if (none(counts)) {
      // (1.20.0) its link is enough for DS AXIS to read it on its own page next
      if (permalink) return { ok: true, result: Object.assign(counts, { permalink, steps }) };
      throw new FbError('not_on_page', 'The post’s Like and Comment buttons did not show, so its numbers were not read.');
    }
    step('Read: ' + Object.entries(counts).map(([k, v]) => k + ' ' + (v === null ? '—' : v)).join(', '));
    // (1.11.0) who is behind them; the numbers above stay whatever happens here
    let who = {};
    if (task.who !== false) {
      try {
        who = await readWho(post, wholePost(post, found.root), counts, step);
      } catch (e) {
        step('Could not read who: ' + String((e && e.message) || e).slice(0, 120));
      }
    }
    return { ok: true, result: Object.assign(counts, who, find ? { permalink } : {}, { steps }) };
  }

  // ---- posts a week (search results, a group's About) ----

  const POSTS_PER = new RegExp(NUM + '\\+?\\s+(?:na\\s+|mga\\s+|new\\s+|bagong\\s+)?posts?\\s+(?:a|per|each|every|sa\\s+isang|kada|bawat|isang)\\s+(day|week|month|year|araw|linggo|buwan|taon)\\b', 'i');
  const POSTS_TODAY = new RegExp(NUM + '\\+?\\s+(?:new\\s+|bagong\\s+)?posts?\\s+(?:today|ngayong araw|ngayon)\\b', 'i');
  const POSTS_MONTH = new RegExp(NUM + '\\+?\\s+(?:new\\s+)?posts?\\s+(?:in the (?:last|past) (?:month|30 days)|last month|nitong nakaraang buwan|noong nakaraang buwan)', 'i');
  const PER_WEEK = { day: 7, araw: 7, week: 1, linggo: 1, month: 7 / 30, buwan: 7 / 30, year: 7 / 365, taon: 7 / 365 };
  const tenths = (n) => Math.round(n * 10) / 10;

  /** "10+ posts a day" → 70, "5 posts a week" → 5, "3 new posts today" → 21, "120 posts in the last month" → 28; null when not shown. */
  function postsWeekOf(text) {
    let m = String(text || '').match(POSTS_PER);
    if (m) {
      const n = parseCount(m[1]);
      return n === null ? null : tenths(n * PER_WEEK[m[2].toLowerCase()]);
    }
    m = String(text || '').match(POSTS_TODAY);
    if (m) {
      const n = parseCount(m[1]);
      return n === null ? null : n * 7;
    }
    m = String(text || '').match(POSTS_MONTH);
    if (m) {
      const n = parseCount(m[1]);
      return n === null ? null : tenths((n * 7) / 30);
    }
    return null;
  }

  // ---- group_search ----

  const VISIT = /^(visit|visit group|view group|go to group|bisitahin|bisitahin ang grupo|tingnan ang grupo|pumunta sa grupo)$/i;
  const NO_RESULTS = /(no results found|we didn.t find any results|didn.t find anything|walang nakitang resulta|walang resulta)/i;
  const NOT_GROUP = /^(feed|discover|joins|create|search|notifications|your_groups|categories|browse|invites|suggested|explore|settings|requests)$/i;

  /** The group's id or vanity name from a link to it (/groups/<key>/...), null for Facebook's own group pages. */
  function groupKeyOf(href) {
    const m = String(href || '').match(/^(?:https?:\/\/(?:www\.|web\.|m\.)?facebook\.com)?\/groups\/([^/?#]+)/i);
    const k = m ? safeDecode(m[1]).trim() : '';
    return k && !NOT_GROUP.test(k) ? k : null;
  }

  const groupLinks = (scope) => Array.from(scope.querySelectorAll('a[href*="/groups/"]')).filter(outsideChrome);
  const resultButton = (el) => clickables(el).some((b) => says(b, JOIN) || says(b, JOINED) || says(b, VISIT) || says(b, REQUESTED));

  /** One search result around a link: the biggest block that holds no other group, or the first that tells members or privacy and has its button. */
  function resultBlock(a) {
    let el = a;
    let best = null;
    for (let i = 0; i < 14 && el.parentElement && el.parentElement !== document.body; i++) {
      el = el.parentElement;
      const keys = new Set(groupLinks(el).map((x) => (groupKeyOf(x.href) || '').toLowerCase()).filter(Boolean));
      if (keys.size > 1) break;
      best = el;
      const t = textOf(el);
      if ((MEMBERS.test(t) || privacyOf(t)) && resultButton(el)) break;
    }
    return best;
  }

  /** The result's title: the longest words of a link to the group that are not a button's. */
  function resultName(block, k) {
    const names = groupLinks(block).filter((a) => (groupKeyOf(a.href) || '').toLowerCase() === k)
      .map((a) => textOf(a) || ariaOf(a)).filter((t) => t && !VISIT.test(t) && !JOIN.test(t) && !MEMBERS.test(t) && t.length <= 190);
    return names.sort((x, y) => y.length - x.length)[0] || null;
  }

  /** A block's words, its buttons' and its title left out. */
  function wordsOutside(block, skip) {
    const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
    const parts = [];
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      const t = norm(n.textContent);
      if (!t || t === skip || (n.parentElement && n.parentElement.closest('[role="button"], button'))) continue;
      parts.push(t);
    }
    return parts.join(' ');
  }

  /** Reads the results on the page now into `found` (key → result). */
  function searchResults(found) {
    for (const a of groupLinks(mainEl())) {
      const raw = groupKeyOf(a.href);
      const k = raw ? raw.toLowerCase() : null;
      if (!k || found.has(k)) continue;
      const block = resultBlock(a);
      if (!block) continue;
      const t = textOf(block);
      if (!MEMBERS.test(t) && !privacyOf(t)) continue;
      const buttons = clickables(block);
      const name = resultName(block, k);
      const about = wordsOutside(block, name);
      found.set(k, {
        url: 'https://www.facebook.com/groups/' + encodeURIComponent(raw) + '/',
        name,
        privacy: privacyOf(t),
        memberCount: memberCountOf(t),
        postsWeek: postsWeekOf(t),
        joined: buttons.some((b) => says(b, JOINED) || says(b, VISIT)),
        requested: buttons.some((b) => says(b, REQUESTED)),
        about: norm(about).slice(0, 400),
      });
    }
  }

  async function groupSearch(task, steps) {
    const step = (t) => steps.push(t);
    const max = Math.max(5, Math.min(60, Number(task.max) || 40));
    gate();
    step('Signed in to Facebook');
    await pageReady();
    const found = new Map();
    await waitFor(() => {
      searchResults(found);
      return found.size > 0 || NO_RESULTS.test(textOf(mainEl()).slice(0, 3000));
    }, 12000, 600);
    step('Searched for "' + String(task.term || '').slice(0, 60) + '"');
    // more results load while scrolling, like a person reading down the list
    let still = 0;
    for (let i = 0; i < 14 && found.size < max && still < 3 && found.size > 0; i++) {
      const before = found.size;
      await glide(randInt(500, 1100));
      await pause(1200, 3000);
      searchResults(found);
      still = found.size > before ? 0 : still + 1;
      if (i > 1 && Math.random() < 0.2) {
        await glide(-randInt(150, 400));
        await pause(700, 1600);
      }
    }
    step('Read ' + found.size + ' group' + (found.size === 1 ? '' : 's') + ' in the results');
    return { ok: true, result: { groups: Array.from(found.values()).slice(0, max), steps } };
  }

  // ---- group_join ----

  const JOIN_REFUSED = /(you can.t join (this group|groups|more groups|any more groups)|can.t join (groups|this group|more groups) right now|join limit|you.ve (reached|hit) (the|your) (limit|maximum)|reached the limit|temporarily blocked|we limit how often|hindi ka (maaaring|puwedeng|makakasali|makasali)|pansamantalang na-?block)/i;
  const AGREE = /(i agree|agree to (the )?(group.s |group |these |our )?rules|accept (the )?(group.s |group )?rules|sumasang-?ayon ako|sang-?ayon ako|tinatanggap ko|pumapayag ako)/i;
  const AGREE_BUTTON = /^(i agree|agree|agree to rules|accept|sumasang-?ayon( ako)?|sang-?ayon( ako)?|tanggapin)$/i;
  const SUBMIT = /^(submit|send|send request|submit answers|join group|isumite|ipadala|ipasa|sumali)$/i;
  const CLOSE = /^(close|cancel|isara|kanselahin)$/i;
  const HINT = /^(write an answer\.*|write your answer\.*|answer\.*|sumulat ng sagot\.*|isulat ang (iyong )?sagot\.*|required|kailangan|\*|\d+\s*\/\s*\d+|optional|opsyonal)$/i;
  const CONTROL = 'textarea, input[type="text"], input:not([type]), [role="textbox"], [contenteditable="true"], input[type="radio"], [role="radio"], input[type="checkbox"], [role="checkbox"]';

  /** Facebook draws its round and square boxes over hidden inputs: here "on the page" is enough (no opacity check). */
  const present = (el) => {
    if (!el || !el.isConnected || el.closest('[aria-hidden="true"]')) return false;
    const r = el.getBoundingClientRect();
    const p = el.parentElement ? el.parentElement.getBoundingClientRect() : r;
    return (r.width > 0 && r.height > 0) || (p.width > 0 && p.height > 0);
  };
  const controlsIn = (d) => {
    const all = Array.from(d.querySelectorAll(CONTROL)).filter(present);
    return all.filter((c) => !all.some((o) => o !== c && o.contains(c)));
  };
  const kindOf = (c) => {
    const role = (c.getAttribute('role') || '').toLowerCase();
    const type = (c.getAttribute('type') || '').toLowerCase();
    if (role === 'radio' || type === 'radio') return 'radio';
    if (role === 'checkbox' || type === 'checkbox') return 'checkbox';
    return 'text';
  };
  const isChecked = (c) => c.checked === true || c.getAttribute('aria-checked') === 'true';

  /** A control's own block: the biggest one around it that holds no other control (an option's row). */
  function ownBlock(c, all) {
    let el = c;
    while (el.parentElement && el.parentElement !== document.body) {
      const p = el.parentElement;
      if (all.some((o) => o !== c && p.contains(o))) break;
      el = p;
    }
    return el;
  }

  const optionLabel = (c, all) => ariaOf(c) || (c.labels && c.labels[0] ? textOf(c.labels[0]) : '') || textOf(ownBlock(c, all));

  /** The controls as questions: a text box each; the round or square boxes of one list together. */
  function groupControls(all) {
    const groups = [];
    let last = null;
    for (const c of all) {
      const kind = kindOf(c);
      if (kind === 'text') {
        groups.push(last = { kind, controls: [c] });
        continue;
      }
      const name = c.getAttribute('name');
      const list = c.closest('[role="radiogroup"], [role="group"], fieldset');
      const prev = last && last.kind === kind ? last.controls[last.controls.length - 1] : null;
      const together = prev && (
        (name && prev.getAttribute('name') === name)
        || (list && prev.closest('[role="radiogroup"], [role="group"], fieldset') === list)
        || ownBlock(c, all).previousElementSibling === ownBlock(prev, all)
      );
      if (together) last.controls.push(c);
      else groups.push(last = { kind, controls: [c] });
    }
    return groups;
  }

  /** The words just before a question's first box (after the previous question): its question. */
  function questionText(dialog, from, to) {
    const walker = document.createTreeWalker(dialog, NodeFilter.SHOW_TEXT);
    const parts = [];
    for (let n = walker.nextNode(); n; n = walker.nextNode()) {
      if (from && !(from.compareDocumentPosition(n) & Node.DOCUMENT_POSITION_FOLLOWING)) continue;
      if (from && from.contains(n)) continue;
      if (!(to.compareDocumentPosition(n) & Node.DOCUMENT_POSITION_PRECEDING) || to.contains(n)) break;
      const el = n.parentElement;
      if (!el || el.closest('[role="button"], button, [aria-hidden="true"], [role="heading"] [role="link"]') || !visible(el)) continue;
      const t = norm(n.textContent);
      if (t && !HINT.test(t)) parts.push(t);
    }
    // the nearest words, not the dialog's title above them
    const kept = [];
    let len = 0;
    for (let i = parts.length - 1; i >= 0 && kept.length < 3 && len < 12; i--) {
      kept.unshift(parts[i]);
      len += parts[i].length;
    }
    return kept.join(' ').slice(0, 500);
  }

  /** What the dialog asks: [{i, type, q, options, controls, kind, rules}]. */
  function readQuestions(dialog) {
    const all = controlsIn(dialog);
    const groups = groupControls(all);
    let from = null;
    return groups.map((g, i) => {
      const first = g.kind === 'text' ? g.controls[0] : ownBlock(g.controls[0], all);
      const q = questionText(dialog, from, first);
      from = g.kind === 'text' ? g.controls[0] : ownBlock(g.controls[g.controls.length - 1], all);
      const options = g.kind === 'text' ? [] : g.controls.map((c) => optionLabel(c, all).slice(0, 200));
      const rules = g.kind === 'checkbox' && g.controls.length === 1 && (AGREE.test(options[0]) || AGREE.test(q));
      return { i, type: g.kind === 'text' ? 'text' : g.kind === 'radio' ? 'choice' : 'multi', q, options, controls: g.controls, kind: g.kind, rules };
    });
  }

  function setValue(el, v) {
    const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, v);
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }

  /** Types an answer into a question's box, a few letters at a time. */
  async function fillText(el, text) {
    const limit = Number(el.getAttribute('maxlength')) || 0;
    const words = limit > 0 ? String(text).slice(0, limit) : String(text);
    await humanPress(el);
    await pause(200, 500);
    el.focus();
    if (el.tagName !== 'TEXTAREA' && el.tagName !== 'INPUT') return putWords(el, words, words);
    const g = graphemes(words);
    for (let i = 0; i < g.length;) {
      const n = Math.min(g.length - i, randInt(2, 6));
      const chunk = g.slice(i, i + n).join('');
      i += n;
      if (document.activeElement !== el) el.focus();
      const was = el.value;
      if (!document.execCommand('insertText', false, chunk) || el.value === was) setValue(el, was + chunk);
      let wait = 0;
      for (let k = 0; k < n; k++) wait += rand(35, 110);
      await sleep(wait);
    }
    await pause(300, 700);
    if (letters(el.value).includes(letters(words))) return true;
    setValue(el, words);
    await pause(300, 600);
    return letters(el.value).includes(letters(words));
  }

  /** Ticks (or picks) a box like a person, and checks that it took. */
  async function setBox(c, all, want) {
    if (isChecked(c) === want) return true;
    await humanPress(c);
    await pause(250, 600);
    if (isChecked(c) !== want) {
      press(ownBlock(c, all));
      await pause(250, 600);
    }
    return isChecked(c) === want;
  }

  /** The worker asks DS AXIS's AI for the answers: {answers: [...] | null, message}. */
  async function askAnswers(task, questions) {
    try {
      const res = await chrome.runtime.sendMessage({ cmd: 'answers', taskId: task.id, questions });
      if (res && res.ok && res.data) return res.data;
      return { answers: null, message: (res && res.error) || 'DS AXIS did not answer.' };
    } catch (e) {
      return { answers: null, message: 'The extension could not ask DS AXIS: ' + String((e && e.message) || e) };
    }
  }

  const freshDialogs = (before) => dialogs().filter((d) => !before.has(d));
  const refusalIn = (els) => {
    const t = els.map(textOf).join(' \n ') + ' \n ' + notices().map(textOf).join(' \n ');
    const m = t.match(JOIN_REFUSED);
    if (!m) return null;
    const at = Math.max(0, m.index - 80);
    return norm(t.slice(at, m.index + m[0].length + 120));
  };
  const closeButton = (d) => clickables(d).find((el) => CLOSE.test(ariaOf(el))) || clickables(d).find((el) => CLOSE.test(textOf(el))) || null;

  function groupInfo() {
    const top = headerText();
    const side = sideText();
    const m = memberCountOf(top);
    return {
      name: groupName(),
      privacy: privacyOf(top) || privacyOf(side),
      memberCount: m !== null ? m : memberCountOf(side),
      postsWeek: postsWeekOf(top + ' ' + side),
    };
  }

  /** Why the group does not fit the admin's requirements (read again on its own page), or null. */
  function joinMisfit(task, info) {
    const fmt = (n) => Number(n).toLocaleString('en-US');
    const min = Number(task.minMembers) || 0;
    const max = Number(task.maxMembers) || 0;
    if (info.memberCount !== null && info.memberCount < min) return fmt(info.memberCount) + ' members (fewer than ' + fmt(min) + ').';
    if (max > 0 && info.memberCount !== null && info.memberCount > max) return fmt(info.memberCount) + ' members (more than ' + fmt(max) + ').';
    if ((task.privacy === 'public' || task.privacy === 'private') && info.privacy && info.privacy !== task.privacy) return 'It is a ' + info.privacy + ' group (only ' + task.privacy + ' ones are joined).';
    const posts = Number(task.minPostsWeek) || 0;
    if (posts > 0 && info.postsWeek !== null && info.postsWeek < posts) return 'About ' + info.postsWeek + ' posts a week (fewer than ' + posts + ').';
    return null;
  }

  function joinButton() {
    return deepest(headerClickables().filter((el) => !disabled(el) && says(el, JOIN)))[0] || null;
  }

  /** After a press: the questions, a refusal, the new membership, or a rules dialog to agree to (15 s at most). */
  function afterPress(before) {
    return waitFor(() => {
      const fresh = freshDialogs(before);
      const asks = fresh.find((d) => controlsIn(d).length > 0);
      if (asks) return { dialog: asks };
      const refused = refusalIn(fresh);
      if (refused) return { refused };
      const m = membership();
      if (m === 'member' || m === 'requested') return { state: m };
      const agree = fresh.map((d) => buttonIn(d, AGREE_BUTTON)).find(Boolean);
      if (agree) return { agree };
      return null;
    }, 15000, 500);
  }

  /** Fills the group's questions in (the rules box ticked, the rest as the AI answered) and presses Submit. */
  async function answerQuestions(task, dialog, step) {
    const qs = readQuestions(dialog);
    const all = controlsIn(dialog);
    const ask = qs.filter((q) => !q.rules);
    step('The group asks ' + ask.length + ' question' + (ask.length === 1 ? '' : 's') + (qs.length > ask.length ? ' and to agree to its rules' : ''));
    let answers = [];
    if (ask.length) {
      if (!task.answer) return { skipped: 'AI answers to join questions are off, or no AI key is set up.' };
      const got = await askAnswers(task, ask.map((q) => ({ i: q.i, type: q.type, q: q.q, options: q.options })));
      if (!Array.isArray(got.answers)) return { skipped: got.message || 'The questions were not answered.' };
      answers = got.answers;
      step('DS AXIS’s AI answered ' + answers.length + ' of them');
    }
    await lookAround(1, 2);
    let filled = 0;
    for (const q of qs) {
      if (!dialog.isConnected) break;
      if (q.rules) {
        if (await setBox(q.controls[0], all, true)) step('Agreed to the group’s rules');
        continue;
      }
      const a = answers.find((x) => Number(x.i) === q.i);
      if (!a) continue;
      if (q.kind === 'text' && typeof a.text === 'string') {
        if (await fillText(q.controls[0], a.text)) filled++;
      } else if (Array.isArray(a.choose)) {
        let ok = true;
        for (const k of a.choose) {
          const c = q.controls[Number(k)];
          if (c) ok = (await setBox(c, all, true)) && ok;
        }
        if (ok) filled++;
      }
      await pause(500, 1400);
    }
    step('Filled in ' + filled + ' answer' + (filled === 1 ? '' : 's'));
    return { filled, asked: ask.length };
  }

  async function groupJoin(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await pageReady();
    if (groupMissing()) throw new FbError('group_missing', 'Facebook says this group is not available (deleted, or the address is wrong).');
    await lookAround(1, 3);
    await backToTop();
    step('Looked through the group');

    const info = groupInfo();
    const state = membership();
    if (state === 'member' || (state === 'unknown' && composerTrigger())) {
      step('You are already a member');
      return { ok: true, result: Object.assign(info, { joined: true, requested: false, steps }) };
    }
    if (state === 'requested') {
      step('Your request to join is already waiting');
      return { ok: true, result: Object.assign(info, { joined: false, requested: true, steps }) };
    }
    const misfit = joinMisfit(task, info);
    if (misfit) throw new FbError('requirements', misfit);
    const btn = joinButton();
    if (!btn) throw new FbError('no_join_button', 'The group’s "Join group" button was not found. Is Facebook set to English? (Facebook > Settings > Language)');

    // from here on the step is never retried: Facebook may have taken the request
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    let before = new Set(dialogs());
    await humanPress(btn);
    step('Pressed "' + said(btn).slice(0, 30) + '"');

    let answered = 0;
    for (let round = 0; round < 3; round++) {
      const seen = await afterPress(before);
      if (!seen) break;
      if (seen.refused) throw new FbError('fb_refused', seen.refused.slice(0, 200));
      if (seen.state) break;
      before = new Set(dialogs());
      if (seen.agree) {
        await humanPress(seen.agree);
        step('Agreed to the group’s rules');
        continue;
      }
      const dialog = seen.dialog;
      const done = await answerQuestions(task, dialog, step);
      if (done.skipped) {
        const close = closeButton(dialog);
        if (close) await humanPress(close);
        else document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', bubbles: true }));
        await pause(1500, 3000);
        if (membership() === 'requested') {
          step('Closed the questions; Facebook sent the request anyway');
          return { ok: true, result: Object.assign(info, { joined: false, requested: true, answered: 0, steps }) };
        }
        throw new FbError('questions', done.skipped);
      }
      answered = done.filled;
      const submit = await waitFor(() => {
        const b = deepest(clickables(dialog).filter((el) => says(el, SUBMIT)))[0];
        return b && !disabled(b) ? b : null;
      }, 6000, 400);
      if (!submit) {
        throw new FbError('needs_you', 'The group’s questions are filled in as far as possible, but its Submit button did not turn on. The questions are left open in Chrome: finish them and press Submit.');
      }
      await humanPress(submit);
      step('Pressed "' + said(submit).slice(0, 30) + '"');
      const gone = await waitFor(() => !dialog.isConnected || !visible(dialog) || ['member', 'requested'].includes(membership()) || refusalIn([dialog]), 15000, 500);
      const refused = refusalIn(freshDialogs(new Set()));
      if (refused) throw new FbError('fb_refused', refused.slice(0, 200));
      if (!gone && dialog.isConnected && visible(dialog)) {
        const note = norm(dialog.innerText).match(/(please (answer|complete)[^.]{0,80}|required[^.]{0,60}|kailangan[^.]{0,60})/i);
        throw new FbError('needs_you', 'Submit was pressed but the questions are still open' + (note ? ' (' + note[0] + ')' : '') + '. Finish them in Chrome.');
      }
      break;
    }

    await pause(1500, 3000);
    const now = membership();
    if (now === 'member' || now === 'requested') {
      step(now === 'member' ? 'Joined' : 'Asked to join; it waits for the group’s admins');
      return { ok: true, result: Object.assign(info, { joined: now === 'member', requested: now === 'requested', answered, steps }) };
    }
    const refused = refusalIn(dialogs());
    if (refused) throw new FbError('fb_refused', refused.slice(0, 200));
    throw new FbError('unsure', 'Join was pressed but Facebook did not show "Joined" or "Cancel request". The group is checked soon.');
  }

  // ---- profile_post (1.4.0): a scheduled Studio post on your own profile ----

  const PHOTO_BUTTON = /^(photo\/video|photos?\/videos?|photo|photos|add photos\/videos|add photos or videos|larawan\/video|mga larawan\/video|larawan|magdagdag ng (mga )?larawan(\/video)?)$/i;
  const MEDIA_ACCEPT = /image|video/i;

  /**
   * The post's photo or video from the extension's worker, a piece at a time (the worker
   * downloaded it from DS AXIS; this tab's own requests would count as facebook.com ones).
   */
  async function fileFromWorker(task, index = 0) {
    // stand-in pages only (the page cannot reach this isolated world)
    if (typeof globalThis.__axisTestFile === 'function') return globalThis.__axisTestFile(task, index);
    if (!extension()) throw new FbError('no_media', 'The photo or video could not be handed to the tab (the extension is not running).');
    const pieces = [];
    let info = null;
    for (let part = 0; part < 1000; part++) {
      let a = null;
      try { a = await chrome.runtime.sendMessage({ cmd: 'file', taskId: task.id, part, index }); } catch (e) { a = null; }
      if (!a || !a.ok || typeof a.data !== 'string') throw new FbError('no_media', 'The photo or video did not reach the Facebook tab' + (a && a.error ? ' (' + a.error + ')' : '') + '.');
      const bin = atob(a.data);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      pieces.push(bytes);
      info = a;
      if (part + 1 >= a.parts) break;
    }
    return new File(pieces, info.name || task.fileName || 'post', { type: info.mime || task.mime || '' });
  }

  /** How many files the post has (1.6.0: task.media; before, one: task.mediaUrl). */
  const mediaCount = (task) => (Array.isArray(task.media) && task.media.length ? task.media.length : (task.mediaUrl ? 1 : 0));

  /** Every file of the post, in order (1.6.0). */
  async function filesFromWorker(task) {
    const out = [];
    for (let i = 0; i < Math.max(1, mediaCount(task)); i++) out.push(await fileFromWorker(task, i));
    return out;
  }

  /** The post box's file input for photos and videos (hidden ones too: they are what its button opens). */
  function fileInput(scope) {
    const all = Array.from((scope || document).querySelectorAll('input[type="file"]')).filter((el) => !el.disabled);
    return all.find((el) => MEDIA_ACCEPT.test(el.getAttribute('accept') || '')) || all.find((el) => !el.getAttribute('accept')) || null;
  }

  /** The file(s) "chosen" in the input, the way a file picker would (DataTransfer → files, then input/change). */
  function setFiles(input, file) {
    const dt = new DataTransfer();
    for (const f of Array.isArray(file) ? file : [file]) dt.items.add(f);
    input.files = dt.files;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  /**
   * The buttons Facebook puts on a photo or video once it is in the box ("Edit video", "Remove
   * video", "Edit photo"...). 1.7.1: the newer post box (/post/create) shows a video as a still
   * with these and no <video> or blob: preview.
   */
  const MEDIA_CONTROL = /^(edit|remove|delete)( the)? (video|reel|photo|picture)s?$|^(i-edit|alisin|tanggalin|burahin) ang (video|larawan|reel)$/i;
  const mediaControls = (scope) => (scope ? clickables(scope).filter((el) => MEDIA_CONTROL.test(said(el))).length : 0);

  /** Pictures in the box: the file's own preview (blob:/data: images, a video, a blob background), big images and the file's own buttons. */
  function mediaState(dialog) {
    const blobs = dialog.querySelectorAll('img[src^="blob:"], img[src^="data:image"], video, [style*="blob:"]').length;
    const imgs = Array.from(dialog.querySelectorAll('img, [role="img"]'))
      .filter((el) => { const r = el.getBoundingClientRect(); return r.width >= 60 && r.height >= 40; }).length;
    return { blobs, imgs, ctl: mediaControls(dialog) };
  }
  const mediaShown = (dialog, base) => { const n = mediaState(dialog); return n.blobs > base.blobs || n.imgs > base.imgs || n.ctl > (base.ctl || 0); };

  /** The place to type in this dialog (Facebook may draw a new one once the picture is in). */
  function composerIn(dialog) {
    if (!dialog || !dialog.isConnected) return null;
    const box = Array.from(dialog.querySelectorAll('[contenteditable="true"]')).filter(visible)
      .find((el) => !before.has(el) && !COMMENT_BOX.test(ariaOf(el) + ' ' + norm(el.getAttribute('aria-placeholder'))));
    return box ? { dialog, box } : null;
  }

  /** What a box or the page showed, for an error: its buttons' words. */
  function labelsIn(scope, n = 8) {
    const seen = [];
    for (const el of clickables(scope)) {
      const t = said(el).slice(0, 25);
      if (t && !seen.includes(t)) seen.push(t);
      if (seen.length >= n) break;
    }
    return seen.length ? 'saw ' + seen.map((t) => '"' + t + '"').join(', ') : 'no buttons';
  }
  const pageDiag = () => 'page ' + location.pathname.slice(0, 40) + ', tab ' + document.visibilityState + ', ' + labelsIn(mainEl());

  /** A post of yours: /posts/, permalink.php, a photo (/photo/?fbid=), a video or a reel; never a comment. */
  function ownPostLink(href) {
    const plain = profilePostLink(href);
    if (plain) return plain;
    let u;
    try { u = new URL(href, location.href); } catch (e) { return null; }
    if (!/(^|\.)facebook\.com$/i.test(u.hostname) || u.searchParams.has('comment_id')) return null;
    const fbid = u.searchParams.get('fbid');
    if (/^\/photo(\.php)?\/?$/.test(u.pathname) && fbid) return 'https://www.facebook.com/photo/?fbid=' + encodeURIComponent(fbid);
    const v = u.pathname.match(/^\/([^/]+\/videos|reel)\/(\d+)/);
    if (v) return 'https://www.facebook.com/' + v[1] + '/' + v[2];
    if (/^\/watch\/?$/.test(u.pathname) && u.searchParams.get('v')) return 'https://www.facebook.com/watch/?v=' + encodeURIComponent(u.searchParams.get('v'));
    return null;
  }

  /**
   * A post's own address: its /posts/ (or permalink) link first, else its photo or video; the time link is hovered for it.
   * (1.20.0) Never one with a key in `skip` (the Page post a share shows inside it), nor one `keep` says is not yours.
   */
  async function ownPostLinkIn(container, skip = [], keep = null) {
    const other = (u) => (skip.length > 0 && postKeys(u).some((k) => skip.includes(k))) || (keep && !keep(u));
    const now = () => {
      const anchors = Array.from(container.querySelectorAll('a[href]')).filter((a) => !nestedIn(a, container));
      for (const a of anchors) { const u = profilePostLink(a.getAttribute('href')); if (u && !other(u)) return u; }
      for (const a of anchors) { const u = ownPostLink(a.getAttribute('href')); if (u && !other(u)) return u; }
      return null;
    };
    if (now()) return now();
    const anchors = Array.from(container.querySelectorAll('a')).filter((a) => !nestedIn(a, container));
    const timeish = anchors.filter((a) => { const h = a.getAttribute('href'); return !h || h === '#' || TIME_TEXT.test(ariaOf(a)) || TIME_TEXT.test(textOf(a)); });
    for (const a of (timeish.length ? timeish : anchors).slice(0, 10)) {
      hover(a);
      a.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
      await sleep(rand(150, 350));
    }
    await pause(500, 900);
    return now();
  }

  /** Facebook's "Your post is published · View" note, when it links to the post. */
  function toastLink() {
    for (const r of Array.from(document.querySelectorAll('[role="alert"], [role="status"], [aria-live]')).filter(shown)) {
      for (const a of r.querySelectorAll('a[href]')) {
        const u = ownPostLink(a.getAttribute('href'));
        if (u) return u;
      }
    }
    return null;
  }

  // ---- a video becomes a reel (1.5.0, 2026-12-09) ----
  // Facebook shares every video as a reel: adding one to the post box can open its reel
  // editor over the post box (or in its place), with the video, Next, a place for the
  // words and Post / Share. The user: "it opens the reel window of FB but just loads there
  // and it closes on its own" (1.4 waited for the video in the post box itself, then gave up
  // and closed the tab).

  const FINAL_WORD = /^(post|i-post|mag-post|ipost|share|share now|publish|i-publish|ibahagi|ibahagi ngayon|ibahagi na)$/i;
  const REEL_WORD = /\breels?\b/i;

  /** Shows the video: a <video>, the file's own preview, or (1.7.1) its "Edit video" / "Remove video" buttons. */
  const hasVideo = (scope) => !!scope && (!!scope.querySelector('video, img[src^="blob:"], [style*="blob:"]') || mediaControls(scope) > 0);

  /** The newest visible dialog opened after `since` (a Set of the dialogs before), else null. */
  function newestDialog(since) {
    const list = dialogs().filter((d) => !since.has(d));
    return list.length ? list[list.length - 1] : null;
  }

  /** Facebook's reel page (facebook.com/reels/create), when it went there instead of a dialog. */
  const onReelPage = () => /^\/reels?\/(create|composer)/i.test(location.pathname);

  /**
   * Where the video shows after it was added: the post box itself, or the reel editor Facebook
   * opened ({ box, reel }). The editor's own "add a video" input gets the file once when it
   * opened without it. Null while nothing shows yet.
   */
  function videoShownIn(dialog, base, since, file, fed, step) {
    const editor = newestDialog(since) || (onReelPage() ? mainEl() : null);
    if (editor && hasVideo(editor)) return { box: editor, reel: true };
    // (a box Facebook opened over the post box takes over in videoScreens once it has its buttons)
    if (dialog.isConnected && mediaShown(dialog, base)) return { box: dialog, reel: !!editor };
    const input = editor && !fed.done ? fileInput(editor) : null;
    if (input) {
      fed.done = true;
      setFiles(input, file);
      step('Facebook opened its reel editor without the video: added it there');
    }
    return null;
  }

  /** The place for the words on this screen ("Describe your reel…", the post box's own): a new place to type, not a comment box. */
  function wordsBoxIn(box) {
    return Array.from(box.querySelectorAll('[contenteditable="true"]')).filter(visible)
      .find((el) => !before.has(el) && !COMMENT_BOX.test(ariaOf(el) + ' ' + norm(el.getAttribute('aria-placeholder')))) || null;
  }

  /** What the reel editor shows, for a message: where, its heading and its buttons. */
  function reelDiag(box) {
    const head = box && box.querySelector('h1, h2, h3, [role="heading"]');
    return 'page ' + location.pathname.slice(0, 40) + (head ? ', "' + norm(head.innerText).slice(0, 40) + '"' : '') + ', ' + labelsIn(box || mainEl(), 10);
  }

  /**
   * A video's screens, in the post box or the reel editor Facebook opens for it: the caption
   * where there is a place for it (again on a new screen that lost it), Next while Facebook
   * asks for it, then Post / Share once it turns on (it stays off while the video uploads).
   * Returns { box, post, c } for postAndWatch; leaves the tab open (needs_you) when it cannot go on.
   */
  async function videoScreens(task, start, since, caption, step) {
    let box = start;
    let ed = null; // the place the words are in on this screen
    let typed = false; // typed once (Facebook may carry them to its next screen without a place to type)
    const head = letters(caption).slice(0, 20);
    const holds = (el) => !!el && el.isConnected && visible(el) && (!head || letters(el.innerText).includes(head));
    // a box Facebook opened later takes over once it is one to work in (not a menu or a note)
    const usable = (d) => hasVideo(d) || !!wordsBoxIn(d) || !!buttonIn(d, FINAL_WORD) || !!buttonIn(d, NEXT_WORD);
    const current = () => {
      const list = dialogs().filter((d) => !since.has(d) && usable(d));
      if (list.length) box = list[list.length - 1];
      else if (!box.isConnected && onReelPage()) box = mainEl();
      return box;
    };
    const stuck = (why) => new FbError('needs_you', why + ' (' + reelDiag(current()) + '). It is left open in Chrome with the video'
      + (caption && !holds(ed) ? ': paste the caption' : '') + ' and press Post / Share there, or close it. Nothing was posted.');
    // 6 minutes for all of it (the step's own limit is 12): never cut off by it, which closes the tab
    const end = Date.now() + 360000 * Math.max(scale(), 0.5);
    for (let screen = 0; screen < 7; screen++) {
      await pause(900, 1800);
      current();
      if (ed && !holds(ed)) ed = null;
      if (caption && !ed) {
        const here = wordsBoxIn(box);
        if (here && holds(here)) {
          ed = here;
        } else if (here) {
          if (norm(here.innerText)) clearBox(here);
          caretAtEnd(here);
          if (!await putWords(here, caption, caption)) throw stuck('The caption could not be typed into Facebook’s box');
          ed = here;
          step(typed ? 'Typed the caption again on Facebook’s next screen' : 'Typed the caption');
          typed = true;
          await pause(600, 1200);
        }
      }
      // Next while Facebook asks for it (before the words are in), else Post / Share once it is on
      const btn = await waitFor(() => {
        current();
        const fin = buttonIn(box, FINAL_WORD);
        const next = buttonIn(box, NEXT_WORD);
        if (fin && (ed || typed || !caption || !next)) return fin;
        return next || null;
      }, Math.max(1000, Math.min(240000, (end - Date.now()) / Math.max(scale(), 0.5))), 1000);
      if (!btn) throw stuck('Facebook’s Post / Share button did not turn on' + (Date.now() >= end ? ' in 6 minutes' : ' in 4 minutes') + ' (the video may still be uploading)');
      if (NEXT_WORD.test(said(btn)) && !FINAL_WORD.test(said(btn))) {
        step('Pressed "' + said(btn).slice(0, 20) + '"' + (box === start ? '' : ' in the reel editor'));
        await humanPress(btn);
        continue;
      }
      if (caption && !ed && !typed) {
        if (wordsBoxIn(box)) continue; // a place for the words came with it: typed on the next round
        throw stuck('Facebook showed "' + said(btn).slice(0, 20) + '" but no place for the caption');
      }
      step('Found the "' + said(btn).slice(0, 30) + '" button' + (box === start ? '' : ' in the reel editor'));
      return { box, post: btn, c: { dialog: box, box: ed || box } };
    }
    throw stuck('Facebook kept asking for more steps');
  }

  // (1.9.1) Facebook may close its box and go on uploading, with a note saying so
  const UPLOADING = /\b(uploading|posting|publishing)\b(?!.{0,20}\b(failed|error)\b)|ina-?upload|nag-?a-?upload|ipino-?post/i;

  /** The tab stays until Facebook's "Uploading…" note is gone (5 minutes at most): closing it sooner would stop the video. */
  async function uploadDone(step) {
    const going = () => Array.from(document.querySelectorAll('[role="alert"], [role="status"], [aria-live], [role="progressbar"]')).filter(shown)
      .some((el) => UPLOADING.test(ariaOf(el) + ' ' + textOf(el).slice(0, 200)));
    await pause(8000, 12000);
    if (!going()) return;
    step('Facebook goes on uploading the video: the tab stays open for it');
    await waitFor(() => !going(), 300000, 1000);
  }

  /**
   * 1.22.0 (2027-01-02): a scheduled post written in a Facebook group's own "Write something..." box
   * (the Group Poster): the same post box as the profile's, so the same steps, with the group's own
   * checks first (the group is there, the profile is a member, members may post) and its answer
   * after (a group that holds new posts for its admins: posted, pending). Never looked for again
   * when an earlier try was lost: a post waiting for the admins is not in the group.
   */
  async function groupPost(task, steps) {
    return profilePost(task, steps, true);
  }

  async function profilePost(task, steps, inGroup = false) {
    const step = (t) => steps.push(t);
    const where = inGroup ? 'the group' : 'your profile';
    const caption = String(task.caption || '').trim();
    const want = matchKeyOf(caption);
    // 1.6.0: words only, or several photos in one post
    const wordsOnly = !!task.textOnly || mediaCount(task) === 0;
    const many = !wordsOnly && mediaCount(task) > 1;
    // 1.17.0 (2026-12-24): several files may be photos and videos together (task.media of both kinds)
    const kinds = Array.isArray(task.media) && task.media.length ? task.media.map((m) => (m && m.mediaKind === 'video' ? 'video' : 'image')) : [task.mediaKind === 'video' ? 'video' : 'image'];
    const nVideos = many ? kinds.filter((k) => k === 'video').length : 0;
    const mixed = nVideos > 0;
    const video = !wordsOnly && !many && task.mediaKind === 'video';
    const count = (n, one) => n + ' ' + one + (n === 1 ? '' : 's');
    const what = video ? 'video' : mixed ? (mediaCount(task) > nVideos ? count(mediaCount(task) - nVideos, 'photo') + ' and ' : '') + count(nVideos, 'video')
      : many ? mediaCount(task) + ' photos' : 'photo';
    // 1.9.0: a link post may have no words (the link's card is the post)
    if (wordsOnly && !caption && !String(task.link || '').trim()) throw new FbError('bad_task', 'The post has no words and no photo.');
    gate();
    step('Signed in to Facebook');
    await pageReady();

    if (inGroup) {
      if (task.again) {
        throw new FbError('unsure', 'An earlier try may have posted this in the group (the extension stopped half-way). Look at the group (and its posts waiting for the admins); press Retry only if it is not there.');
      }
      if (groupMissing()) throw new FbError('cannot_post', 'Facebook says this group is not available (deleted, or the address is wrong).');
      await lookAround(1, 2);
      await backToTop();
      step('Looked through the group');
      const state = membership();
      if (state === 'not_member') throw new FbError('not_member', 'The Facebook account signed in to Chrome is not a member of this group (Facebook shows "Join group"). Join it first, then press Retry.');
      if (state === 'requested') throw new FbError('not_member', 'Your request to join this group is still waiting for its admins. Press Retry once they let you in.');
    } else if (task.again) {
      // an earlier try never said how it went: it may have posted it, so look first (never twice)
      if (want.length < 8) {
        throw new FbError('unsure', 'An earlier try may have posted this (the extension stopped half-way), and it has too few words to look for on your profile. Look at your profile; press Retry only if it is not there.');
      }
      const found = findPost(want, []) || await lookAround(1, 3, () => findPost(want, []));
      if (found) {
        const permalink = await ownPostLinkIn(found);
        step('It is already on your profile (an earlier try posted it)');
        return { ok: true, result: { posted: true, already: true, permalink, steps } };
      }
      await backToTop();
      step('Not on your profile yet: posting it');
    } else {
      await lookAround(1, 2);
      await backToTop();
      step('Looked through your profile');
    }

    let file = null;
    if (!wordsOnly) {
      file = many ? await filesFromWorker(task) : await fileFromWorker(task);
      const bytes = (Array.isArray(file) ? file : [file]).reduce((n, f) => n + f.size, 0);
      step('Got the ' + what + ' (' + Math.max(1, Math.round(bytes / 1024)) + ' KB)');
    }

    const trigger = await waitFor(() => composerTrigger(), 10000, 500);
    if (!trigger) {
      gate();
      if (inGroup && onlyAdmins()) throw new FbError('cannot_post', 'Only the group’s admins can post in this group.');
      throw new FbError('no_composer', (inGroup ? 'The group’s "Write something..." box' : 'The "What’s on your mind?" box') + ' was not found (' + pageDiag() + '). Is Facebook set to English? (Facebook > Settings > Language)');
    }
    step('Found the "' + said(trigger).slice(0, 40) + '" box');
    before = new Set(editors());
    await humanPress(trigger);
    let c = await waitFor(() => composer(), 12000);
    if (!c) throw new FbError('no_composer', 'Facebook’s post box did not open after pressing "' + said(trigger).slice(0, 40) + '".');
    const dialog = c.dialog;
    step('The post box opened');
    // 1.22.0: the group's box may say its admins review new posts first
    const g = inGroup ? { where, expectPending: PENDING.test(noticesText(c)) || APPROVAL.test(noticesText(c)) } : null;
    if (g && g.expectPending) step('The group says its admins review new posts');
    await pause(700, 1500);

    if (wordsOnly) return await wordsOnlyPost(task, c, caption, want, step, steps, g);

    // the file, through the box's own input (behind its "Photo/video" button when it is not there yet)
    let input = fileInput(dialog);
    if (!input) {
      const photo = deepest(clickables(dialog).filter((el) => PHOTO_BUTTON.test(ariaOf(el)) || PHOTO_BUTTON.test(textOf(el))))[0];
      if (photo) {
        step('Pressed "' + said(photo).slice(0, 30) + '"');
        await humanPress(photo);
        input = await waitFor(() => fileInput(dialog), 8000, 400);
      }
    }
    if (!input) throw new FbError('no_file_input', 'Facebook’s post box had no place to add a photo or video (' + labelsIn(dialog) + '). Nothing was posted.');
    const base = mediaState(dialog);
    const since = new Set(dialogs());
    setFiles(input, file);
    step('Added the ' + what);
    if (many) {
      // every photo in one go; Facebook draws them one after another (a grid, "+N" past a few)
      // 1.17.0: with videos among them it keeps the post box (no reel editor) and needs longer to draw them
      await waitFor(() => !dialog.isConnected || mediaShown(dialog, base), mixed ? 120000 : 45000, 500);
      await pause(1500 + 400 * mediaCount(task) + 3000 * nVideos, 2500 + 600 * mediaCount(task) + 5000 * nVideos);
    }
    if (video) {
      // the post box, or the reel editor Facebook opens for a video (a big one takes a while to show)
      const fed = { done: false };
      const shownIn = await waitFor(() => videoShownIn(dialog, base, since, file, fed, step), 120000, 700);
      if (!shownIn) {
        const err = dialog.isConnected ? errorIn(dialog) : '';
        throw new FbError('needs_you', 'Facebook did not show the video after adding it' + (err ? ': ' + err.slice(0, 160) : ' (' + reelDiag(newestDialog(since) || dialog) + ')')
          + '. The tab is left open in Chrome: add the video and the caption there and post it, or close it. Nothing was posted.');
      }
      step(shownIn.reel ? 'Facebook opened its reel editor with the video' : 'Facebook shows the video');
      const r = await videoScreens(task, shownIn.box, since, caption, step);
      if (task.dryRun) {
        step('Test run: stopped before pressing it (nothing was posted)');
        return { ok: true, result: { posted: false, dryRun: true, reel: shownIn.reel || r.box !== shownIn.box, permalink: null, steps } };
      }
      const outcome = await postAndWatch(task, r.c, r.box, r.post, caption, step, where, 300000);
      if (g && outcome.pending) return pendingAnswer(step, steps, { reel: true });
      step(outcome.took ? 'Facebook took the video: ' + outcome.took : 'Facebook closed its box');
      await uploadDone(step);
      const mine = want.length >= 8 ? await waitFor(() => findPost(want, []), 10000, 700) : null;
      if (g && g.expectPending && !mine) return pendingAnswer(step, steps, { reel: true });
      let permalink = mine ? await postLinkIn(mine, g) : null;
      if (!permalink) permalink = await waitFor(() => toastLink(), 3000, 500);
      step(permalink ? 'Saw the new post’s link' : 'The new post’s link did not show yet (Facebook may still be making the reel)');
      return { ok: true, result: { posted: true, reel: true, permalink: permalink || null, steps } };
    }
    await waitFor(() => !dialog.isConnected || mediaShown(dialog, base), 30000, 500);
    if (!dialog.isConnected || !mediaShown(dialog, base)) {
      const err = dialog.isConnected ? errorIn(dialog) : '';
      throw new FbError('upload_not_shown', 'Facebook did not show the ' + what + ' in the post box after adding it'
        + (err ? ': ' + err.slice(0, 160) : ' (' + (dialog.isConnected ? labelsIn(dialog) : 'the box closed') + ')') + '. Nothing was posted.');
    }
    step('Facebook shows the ' + what);
    await pause(800, 1600);

    // the caption (in the place to type Facebook shows now)
    c = composerIn(dialog) || c;
    if (caption) {
      if (norm(c.box.innerText)) clearBox(c.box);
      caretAtEnd(c.box);
      if (!await putWords(c.box, caption, caption)) {
        throw new FbError('needs_you', 'The caption could not be typed into Facebook’s post box. It is left open in Chrome with the ' + what + ': type or paste the caption and press Post.');
      }
      step('Typed the caption');
    }

    // Post (some boxes ask "Next" first); a video can keep it off while it uploads (1.17.0: videos among photos too)
    let box = dialog;
    let post = await waitFor(() => buttonIn(box, POST_WORD) || buttonIn(box, NEXT_WORD), mixed ? 240000 : 45000, 1000);
    if (post && NEXT_WORD.test(said(post))) {
      step('Pressed "' + said(post).slice(0, 20) + '"');
      await humanPress(post);
      post = await waitFor(() => {
        box = dialogs().pop() || box;
        return buttonIn(box, POST_WORD);
      }, mixed ? 120000 : 15000, 1000);
    }
    if (!post) {
      throw new FbError('needs_you', 'Facebook’s Post button did not turn on' + (mixed ? ' (the ' + (nVideos === 1 ? 'video' : 'videos') + ' may still be uploading)' : '') + '. The post box is left open in Chrome: press Post there once it turns on.');
    }
    step('Found the "' + said(post).slice(0, 30) + '" button');
    if (task.dryRun) {
      step('Test run: stopped before pressing it (nothing was posted)');
      return { ok: true, result: { posted: false, dryRun: true, permalink: null, steps } };
    }

    const outcome = await postAndWatch(task, c, box, post, caption, step, where, mixed ? 300000 : 0);
    if (g && outcome.pending) return pendingAnswer(step, steps);
    step(outcome.took ? 'Facebook took the post: ' + outcome.took : 'Facebook closed the post box');
    // 1.17.0: the tab stays while Facebook goes on uploading the videos (closing it would stop them)
    if (mixed) await uploadDone(step);

    // the new post's own address, when it shows on the profile or in the group (or in Facebook's note)
    const mine = want.length >= 8 ? await waitFor(() => findPost(want, []), 10000, 700) : null;
    if (g && g.expectPending && !mine) return pendingAnswer(step, steps);
    let permalink = mine ? await postLinkIn(mine, g) : null;
    if (!permalink) permalink = await waitFor(() => toastLink(), 3000, 500);
    step(permalink ? 'Saw the new post’s link' : 'The new post’s link did not show yet');
    return { ok: true, result: { posted: true, permalink: permalink || null, steps } };
  }

  /**
   * 1.9.0: a link post's words and its card. The words first; the address after them, at the
   * bottom after a blank line, pasted (a paste is what makes Facebook look the link up), unless
   * the words have it already. Then Facebook's card (its picture, title, "Remove link preview").
   * True when the card showed; the post goes either way (the address is in the words).
   */
  async function linkWords(c, caption, link, step) {
    const base = previewState(c);
    const inWords = !!caption && letters(caption).includes(letters(link).slice(0, 30));
    if (caption) {
      if (!await putWords(c.box, caption, inWords ? caption : caption + '\n\n')) {
        throw new FbError('needs_you', 'The words could not be typed into Facebook’s post box. It is left open in Chrome: type or paste them with the link and press Post.');
      }
      step('Typed the words');
    }
    let shown = inWords && await waitFor(() => previewShown(c, base), 12000, 500);
    if (!shown) {
      if (inWords) {
        // the address in the words drew no card: once more, pasted at the bottom
        caretAtEnd(c.box);
        lineBreak(c.box);
        lineBreak(c.box);
      }
      await putLink(c.box, link);
      if (!letters(c.box.innerText).includes(letters(link).slice(0, 30))) {
        throw new FbError('needs_you', 'The link could not be put into Facebook’s post box. It is left open in Chrome: paste the link at the bottom and press Post.');
      }
      step(caption ? 'Put the link at the bottom, after a blank line' : 'Put the link in the post box');
      shown = await waitFor(() => previewShown(c, base), 12000, 500);
    }
    step(shown ? 'Facebook drew the link’s preview' : 'Facebook did not draw the link’s preview (it goes with the address in the words)');
    return !!shown;
  }

  /** 1.22.0: a group post Facebook holds for the group's admins: posted, waiting for them (no link yet). */
  function pendingAnswer(step, steps, extra = {}) {
    step('Facebook says the post waits for the group’s admins');
    return { ok: true, result: Object.assign({ posted: true, pending: true, permalink: null, steps }, extra) };
  }

  /** The new post's own address: on the profile its own post's link, in a group the group post's (1.22.0). */
  async function postLinkIn(container, g) {
    return g ? permalinkIn(container) : ownPostLinkIn(container);
  }

  /** 1.6.0: a post with words only: the caption in the box, then Post (some boxes ask Next first). 1.9.0: a link post too. 1.22.0: in a group (g). */
  async function wordsOnlyPost(task, c, caption, want, step, steps, g = null) {
    const dialog = c.dialog;
    c = composerIn(dialog) || c;
    if (norm(c.box.innerText)) clearBox(c.box);
    caretAtEnd(c.box);
    const link = String(task.link || '').trim();
    let card = null;
    if (link) {
      card = await linkWords(c, caption, link, step);
    } else {
      if (!await putWords(c.box, caption, caption)) {
        throw new FbError('needs_you', 'The words could not be typed into Facebook’s post box. It is left open in Chrome: type or paste them and press Post.');
      }
      step('Typed the words');
    }
    await pause(800, 1600);
    let box = dialog;
    let post = await waitFor(() => buttonIn(box, POST_WORD) || buttonIn(box, NEXT_WORD), 30000, 1000);
    if (post && NEXT_WORD.test(said(post))) {
      step('Pressed "' + said(post).slice(0, 20) + '"');
      await humanPress(post);
      post = await waitFor(() => {
        box = dialogs().pop() || box;
        return buttonIn(box, POST_WORD);
      }, 15000, 1000);
    }
    if (!post) throw new FbError('needs_you', 'Facebook’s Post button did not turn on. The post box is left open in Chrome with the words: press Post there.');
    step('Found the "' + said(post).slice(0, 30) + '" button');
    if (task.dryRun) {
      step('Test run: stopped before pressing it (nothing was posted)');
      return { ok: true, result: Object.assign({ posted: false, dryRun: true, permalink: null, steps }, link ? { linkCard: card } : {}) };
    }
    const outcome = await postAndWatch(task, c, box, post, caption || link, step, g ? g.where : 'your profile');
    const cardNote = link ? { linkCard: card } : {};
    if (g && outcome.pending) return pendingAnswer(step, steps, cardNote);
    step(outcome.took ? 'Facebook took the post: ' + outcome.took : 'Facebook closed the post box');
    const mine = want.length >= 8 ? await waitFor(() => findPost(want, []), 10000, 700) : null;
    if (g && g.expectPending && !mine) return pendingAnswer(step, steps, cardNote);
    let permalink = mine ? await postLinkIn(mine, g) : null;
    if (!permalink) permalink = await waitFor(() => toastLink(), 3000, 500);
    step(permalink ? 'Saw the new post’s link' : 'The new post’s link did not show yet');
    return { ok: true, result: Object.assign({ posted: true, permalink: permalink || null, steps }, link ? { linkCard: card } : {}) };
  }

  // ---- the step ----

  const STEPS = { share, group_verify: groupVerify, group_share: groupShare, group_check: groupCheck, post_metrics: postMetrics, group_search: groupSearch, group_join: groupJoin,
    profile_post: profilePost, group_post: groupPost };

  async function run(task) {
    const steps = [];
    try {
      const fn = task && STEPS[task.type];
      if (!fn) throw new FbError('bad_task', 'Unknown step.');
      return await fn(task, steps);
    } catch (e) {
      const code = e instanceof FbError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: { steps } };
    }
  }

  // (1.8.0) the helpers friends.js (the friend finder's steps) reads and presses with
  // (1.12.0) and marketplace.js (the Marketplace manager's): typing, the form's boxes, the listing's photos
  // (1.19.0) and comments.js (the Comments manager's and Invite people's): the comment readers
  const kit = {
    FbError, sleep, pause, rand, randInt, waitFor, norm, key, visible, shown, ariaOf, textOf, said, says, disabled, clickables,
    outsideChrome, mainEl, dialogs, deepest, press, hover, humanPress, glide, lookAround, backToTop, gate, pageReady, postMissing,
    parseCount, readCounts, isCommentArticle, notices, NUM, safeDecode,
    letters, graphemes, caretAtEnd, lineBreak, typeHuman, clearBox, typeInto, pasteInto, typedFully, putWords, setValue, fillText,
    fileFromWorker, filesFromWorker, fileInput, setFiles, signedOut, challenged,
    personOf, readComment, readComments, openComments, TIME_TEXT, MORE_COMMENTS, SEE_MORE, deepestWith,
  };

  globalThis.__axisFacebook = { v: V, run, parseCount, postKeys, matchKeyOf, postsWeekOf, groupKeyOf, ownPostLink, kit };
})();
