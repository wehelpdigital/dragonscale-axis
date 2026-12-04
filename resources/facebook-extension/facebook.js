/*
 * DS AXIS Facebook Sharer — the steps inside the Facebook tab (injected into
 * the page's isolated world by background.js, one step per background tab).
 *
 *  share         a company Page post → your own profile: the post's Share button,
 *                "Share to Feed" / "Write post" when Facebook shows a menu (never the
 *                instant "Share now" that adds no words), the words, Post / Share now.
 *  group_verify  a group's page: its name, whether you joined (or asked to), public or
 *                private, members, "admins review posts", whether you can post.
 *  group_share   a group's "Write something..." box: the Page post's address first (so
 *                Facebook draws the post's preview), then the words, then Post; tells a
 *                post that waits for the group's admins from one that went up.
 *  group_check   your post in the group's "your content" lists (published / pending /
 *                declined), found by its first words or by the Page post it links to.
 *  post_metrics  a post's reactions, comments, shares and views (1.2K, 3M, "1,234").
 *
 * It acts like a person: looks around (scrolls down with pauses, sometimes back up),
 * waits a little before every press, types the words a few letters at a time
 * (40–140 ms per letter). A test run (dryRun) stops before the last press and
 * leaves the box open. It only ever presses the post's Share button / the group's
 * post box, and buttons inside the box that opened from it.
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
  const V = 2;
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
   * Types like a person: chunks of 1–5 letters (execCommand insertText each, so Facebook's
   * editor sees ordinary typing), 40–140 ms per letter, a little longer after punctuation,
   * a short think every 25–70 letters. Line breaks as Shift+Enter would.
   */
  async function typeHuman(box, text) {
    let saved = null;
    let since = 0;
    let thinkAt = randInt(25, 70);
    const lines = String(text).split(/\r?\n/);
    for (let li = 0; li < lines.length; li++) {
      if (li > 0) {
        keepCaret(box, saved);
        if (!document.execCommand('insertLineBreak', false)) document.execCommand('insertParagraph', false);
        saved = savedRange(box);
        await pause(150, 450);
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
      if (i > 0 && !document.execCommand('insertLineBreak', false)) document.execCommand('insertParagraph', false);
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

  /** All the words are in the box (letters and digits compared: Facebook may draw emoji and links its own way). */
  const typedFully = (box, text) => letters(box.innerText).includes(letters(text));

  /** Types the words; when that did not take, puts them in at once, then as a paste. False when none worked. */
  async function putWords(box, text, typed) {
    await typeHuman(box, typed);
    await pause(500, 1000);
    if (typedFully(box, text)) return true;
    clearBox(box);
    await pause(300, 700);
    typeInto(box, typed);
    await pause(500, 1000);
    if (typedFully(box, text)) return true;
    clearBox(box);
    pasteInto(box, typed);
    await pause(600, 1200);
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

  const SHARE_ARIA = /^(share|send this to friends or post it on your profile\.?|ibahagi|i-share)$/i;
  const SHARE_TEXT = /^(share|ibahagi|i-share)$/i;

  /** The post's own Share button: in the main area (or the photo/video viewer), not the top bar. */
  function shareButton() {
    const all = clickables(document).filter(outsideChrome).filter((el) => SHARE_ARIA.test(ariaOf(el)) || SHARE_TEXT.test(textOf(el)));
    const zones = ['[role="dialog"]', '[role="main"]', '[role="complementary"]'];
    for (const z of zones) {
      const inZone = all.filter((el) => el.closest(z));
      if (inZone.length) return inZone[0];
    }
    return all[0] || null;
  }

  const COMMENT_BOX = /comment|reply|magkomento|komento|tumugon/i;

  /** Places to type already on the page before the box was opened (comment boxes): never the box. */
  let before = new Set();
  const editors = () => Array.from(document.querySelectorAll('[contenteditable="true"]'));

  /** The topmost visible dialog with a NEW place to type (not a comment box): Facebook's share / post box. */
  function composer() {
    const list = dialogs();
    for (let i = list.length - 1; i >= 0; i--) {
      const d = list[i];
      const box = Array.from(d.querySelectorAll('[contenteditable="true"]')).filter(visible)
        .find((el) => !before.has(el) && !COMMENT_BOX.test(ariaOf(el) + ' ' + norm(el.getAttribute('aria-placeholder'))));
      if (box) return { dialog: d, box };
    }
    return null;
  }

  const FEED_ITEM = /^(share to feed|share to your feed|share to news feed|write post|share with a post|ibahagi sa feed|ibahagi sa iyong feed|sumulat ng post)\b/i;
  const INSTANT = /^(share now|ibahagi ngayon)/i;

  /** In Facebook's share menu: the choice that opens a box with room for words. */
  function feedChoice() {
    return clickables(document).filter(outsideChrome).find((el) => FEED_ITEM.test(ariaOf(el)) || FEED_ITEM.test(textOf(el))) || null;
  }

  /** The share box's own Post / Share now button, once Facebook turns it on. */
  function postButton(dialog) {
    const all = clickables(dialog).filter((el) => !disabled(el));
    return all.find((el) => /^(share now|ibahagi ngayon)$/i.test(said(el)))
      || all.find((el) => /^(post|i-post|mag-post)$/i.test(said(el)))
      || all.find((el) => /^(share|ibahagi)$/i.test(said(el)))
      || null;
  }

  function errorIn(dialog) {
    const alert = dialog && Array.from(dialog.querySelectorAll('[role="alert"]')).filter(visible).map(textOf).find(Boolean);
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

    const button = await waitFor(() => shareButton(), 15000, 500);
    if (!button) {
      if (postMissing()) throw new FbError('post_missing', 'Facebook says this post is not available (deleted, or not public yet).');
      if (signedOut()) throw new FbError('logged_out', 'Chrome is not signed in to Facebook.');
      throw new FbError('no_share_button', 'The post’s Share button was not found. Is Facebook set to English? (Facebook > Settings > Language)');
    }
    step('Found the Share button');
    await pause(900, 2200);
    before = new Set(editors());
    press(button);

    // Facebook's share box (with room for words) or its share menu.
    let box = await waitFor(() => composer() || (feedChoice() ? 'menu' : null), 10000);
    if (box === 'menu') {
      const choice = feedChoice();
      step('Facebook showed its share menu: picking "' + said(choice).slice(0, 40) + '"');
      await pause(700, 1600);
      press(choice);
      box = await waitFor(() => composer(), 10000);
    }
    if (!box || box === 'menu') {
      const instant = clickables(document).some((el) => INSTANT.test(ariaOf(el)) || INSTANT.test(textOf(el)));
      throw new FbError('no_composer', instant
        ? 'Facebook only offered "Share now" (it adds no words), so nothing was shared.'
        : 'Facebook’s share box did not open after pressing Share.');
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

    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    press(post);
    step('Pressed it');

    // Done when the box goes away; Facebook's own error stays in it.
    const gone = await waitFor(() => !box.dialog.isConnected || !visible(box.dialog) || !box.box.isConnected, 20000, 500);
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
    comments: [new RegExp('^' + NUM + '\\s+(?:comments?|(?:na |mga )?(?:komento|puna))$', 'i')],
    shares: [new RegExp('^' + NUM + '\\s+(?:shares?|(?:na |mga )?(?:pagbabahagi|share|beses na ibinahagi|ibinahagi))$', 'i')],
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

  async function groupShare(task, steps) {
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

    // The Page post's address first, so Facebook draws its preview (a link in the words
    // themselves would otherwise take the preview); then the address itself is removed:
    // the preview stays. If Facebook drew no preview, the address stays after the words.
    let linkLast = false;
    if (postUrl) {
      const base = previewState(c);
      await putLink(c.box, postUrl);
      const shown = await waitFor(() => previewShown(c, base), 12000, 500);
      if (shown) {
        step('Facebook drew the post’s preview');
        await pause(600, 1400);
        clearBox(c.box);
        await pause(900, 1500);
        if (previewShown(c, base)) {
          step('Took the address out of the words (the preview stays)');
        } else {
          linkLast = true;
          clearBox(c.box);
          step('The preview went with the address: the address goes after the words');
        }
      } else {
        linkLast = true;
        clearBox(c.box);
        step('No preview appeared: the address goes after the words');
      }
    } else if (norm(c.box.innerText)) {
      clearBox(c.box);
    }

    await pause(500, 1200);
    caretAtEnd(c.box);
    const typed = linkLast ? words + '\n\n' : words;
    let ok = await putWords(c.box, words, typed);
    if (ok && linkLast) {
      const base = previewState(c);
      await putLink(c.box, postUrl);
      if (await waitFor(() => previewShown(c, base), 8000, 500)) step('Facebook drew the post’s preview');
    }
    if (ok && postUrl && linkLast) ok = typedFully(c.box, words);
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

    // What Facebook already said before Post (a note in the box about admins reviewing
    // posts) is not its answer: only new words count.
    const oldNotes = new Set(notices().filter((el) => PENDING.test(noticeText(el, c)) || REFUSED.test(noticeText(el, c))));
    const pendingBefore = countOf(PENDING, outsideDialog(dialog));
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    hover(post);
    await pause(150, 400);
    press(post);
    step('Pressed Post');

    const seen = () => {
      // (the box's own dialog counts again once Facebook swapped the box for its answer)
      const fresh = notices().filter((el) => !oldNotes.has(el) || (el === dialog && !c.box.isConnected)).map((el) => noticeText(el, c));
      // the smallest notice saying so (the alert, not the whole dialog around it)
      const refusal = fresh.filter((t) => REFUSED.test(t)).sort((a, b) => a.length - b.length)[0];
      if (refusal) return { refused: refusal };
      if (fresh.some((t) => PENDING.test(t)) || countOf(PENDING, outsideDialog(dialog)) > pendingBefore) return { pending: true };
      return null;
    };
    let outcome = await waitFor(() => seen() || ((!dialog.isConnected || !visible(dialog)) ? { closed: true } : null), 25000, 500);
    if (outcome && outcome.closed) outcome = (await waitFor(seen, 6000, 500)) || outcome;

    if (!outcome) {
      const err = errorIn(dialog);
      if (err) throw new FbError('fb_refused', 'Facebook did not post it: ' + err.slice(0, 200));
      throw new FbError('unsure', 'Post was pressed but Facebook’s post box is still open. Look at the group; the box is left open in Chrome.');
    }
    if (outcome.refused) {
      throw new FbError('fb_refused', 'Facebook did not post it: ' + norm(outcome.refused).slice(0, 200));
    }
    if (outcome.pending) {
      step('Facebook says the post waits for the group’s admins');
      return { ok: true, result: { posted: true, pending: true, permalink: null, steps } };
    }
    step('Facebook closed the post box');
    const mine = await waitFor(() => findPost(matchKeyOf(words), []), 8000, 700);
    const permalink = mine ? await permalinkIn(mine) : null;
    if (permalink) step('Found the new post’s link');
    else if (!mine) step('The new post did not show in the group yet');
    return { ok: true, result: { posted: true, pending: !mine && expectPending, permalink, steps } };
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

  // ---- post_metrics ----

  async function postMetrics(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await pageReady();
    if (postGone()) throw new FbError('post_missing', 'Facebook says this post is not available (deleted, declined, or not visible to you).');
    await lookAround(2, 4);
    await backToTop();

    const read = () => {
      const main = mainEl();
      const scopes = [];
      for (const root of dialogs().reverse().concat([main])) {
        const art = Array.from(root.querySelectorAll('[role="article"]')).find((a) => visible(a) && !a.parentElement.closest('[role="article"]') && !isCommentArticle(a));
        if (art) { scopes.push(art); break; }
      }
      scopes.push(main, ...document.querySelectorAll('[role="complementary"]'));
      for (const s of scopes) {
        const counts = readCounts(s);
        if (Object.values(counts).some((v) => v !== null)) return counts;
      }
      return null;
    };
    let counts = read();
    if (!counts) {
      await pause(1500, 3000);
      counts = read();
    }
    counts = counts || { reactions: null, comments: null, shares: null, views: null };
    step('Read: ' + Object.entries(counts).map(([k, v]) => k + ' ' + (v === null ? '—' : v)).join(', '));
    return { ok: true, result: Object.assign(counts, { steps }) };
  }

  // ---- the step ----

  const STEPS = { share, group_verify: groupVerify, group_share: groupShare, group_check: groupCheck, post_metrics: postMetrics };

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

  globalThis.__axisFacebook = { v: V, run, parseCount, postKeys, matchKeyOf };
})();
