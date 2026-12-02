/*
 * DS AXIS Facebook Sharer — the steps inside the Facebook tab (injected into
 * the page's isolated world by background.js, on the company Page post).
 *
 * It does what a person does: presses the post's Share button, picks
 * "Share to Feed" / "Write post" when Facebook shows a menu (never the instant
 * "Share now" that adds no words), types the words into Facebook's own share
 * box, and presses its Post / Share now button. A test run (dryRun) stops
 * before that last press and leaves the box open.
 *
 * Facebook's page code is scrambled, so buttons are found by what they say
 * (their aria-label or text), in English and a few Filipino words. Each failure
 * says how far it got; only "unsure" / "post_pressed" mean Post may have been
 * pressed.
 */
(() => {
  const V = 1;
  if (globalThis.__axisFacebook && globalThis.__axisFacebook.v >= V) return;

  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const pause = (a, b) => sleep(a + Math.random() * (b - a));
  const norm = (s) => String(s || '').replace(/\s+/g, ' ').trim();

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
  const disabled = (el) => el.getAttribute('aria-disabled') === 'true' || el.disabled === true;
  const clickables = (scope) => Array.from((scope || document).querySelectorAll('[role="button"], button, [role="menuitem"], [role="link"], a[href="#"]')).filter(visible);
  const outsideChrome = (el) => !el.closest('[role="banner"], [role="navigation"]');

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

  async function waitFor(fn, ms, every = 400) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
      const found = fn();
      if (found) return found;
      await sleep(every);
    }
    return fn();
  }

  // ---- what Facebook shows ----

  function signedOut() {
    return /^\/(login|recover)/.test(location.pathname)
      || !!document.querySelector('input[name="pass"], form[action*="/login"] input[type="password"], #login_form');
  }

  function challenged() {
    return /^\/checkpoint/.test(location.pathname);
  }

  function postMissing() {
    const main = document.querySelector('[role="main"]') || document.body;
    return /this content isn.t available|this page isn.t available|content not found|hindi available ang content/i.test(textOf(main).slice(0, 2000));
  }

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

  /** Places to type already on the page before Share was pressed (the post's comment box): never the share box. */
  let before = new Set();
  const editors = () => Array.from(document.querySelectorAll('[contenteditable="true"]'));

  /** The topmost visible dialog with a NEW place to type (not a comment box): Facebook's share box. */
  function composer() {
    const dialogs = Array.from(document.querySelectorAll('[role="dialog"]')).filter(visible);
    for (let i = dialogs.length - 1; i >= 0; i--) {
      const d = dialogs[i];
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
    const said = (el) => ariaOf(el) || textOf(el);
    return all.find((el) => /^(share now|ibahagi ngayon)$/i.test(said(el)))
      || all.find((el) => /^(post|i-post|mag-post)$/i.test(said(el)))
      || all.find((el) => /^(share|ibahagi)$/i.test(said(el)))
      || null;
  }

  /** Puts the words in Facebook's editor the way typing does (line breaks as Shift+Enter would). */
  function typeInto(box, text) {
    box.focus();
    const sel = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(box);
    sel.removeAllRanges();
    sel.addRange(range);
    // whatever Facebook put there first is replaced
    if (norm(box.innerText)) document.execCommand('delete', false);
    const lines = String(text).split(/\r?\n/);
    lines.forEach((line, i) => {
      if (i > 0 && !document.execCommand('insertLineBreak', false)) document.execCommand('insertParagraph', false);
      if (line) document.execCommand('insertText', false, line);
    });
  }

  function typedOk(box, text) {
    const want = norm(text).slice(0, 24);
    return want === '' || norm(box.innerText).indexOf(want) !== -1;
  }

  /** Words given to the editor as a paste, for an editor that ignored the typing. */
  function pasteInto(box, text) {
    box.focus();
    const dt = new DataTransfer();
    dt.setData('text/plain', String(text));
    box.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
  }

  function errorIn(dialog) {
    const alert = dialog && Array.from(dialog.querySelectorAll('[role="alert"]')).filter(visible).map(textOf).find(Boolean);
    return alert || '';
  }

  // ---- the share ----

  async function share(task, steps) {
    const step = (t) => steps.push(t);
    const text = String(task.text || '');

    if (challenged()) throw new FbError('challenge', 'Facebook is asking for a security check. Open Facebook in Chrome and finish it.');
    if (signedOut()) throw new FbError('logged_out', 'Chrome is not signed in to Facebook. Sign in to Facebook in this Chrome, then it tries again.');
    step('Signed in to Facebook');

    let button = await waitFor(() => shareButton(), 15000, 500);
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
      step('Facebook showed its share menu: picking "' + (ariaOf(choice) || textOf(choice)).slice(0, 40) + '"');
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
    typeInto(box.box, text);
    await pause(500, 1000);
    if (!typedOk(box.box, text)) {
      pasteInto(box.box, text);
      await pause(500, 1000);
    }
    if (!typedOk(box.box, text)) throw new FbError('needs_you', 'The words could not be typed into Facebook’s share box. The box is left open in Chrome: type or paste them and press Post.');
    step('Typed the words');

    const post = await waitFor(() => postButton(box.dialog), 8000);
    if (!post) throw new FbError('needs_you', 'Facebook’s Post button did not turn on. The share box is left open in Chrome with the words in it: press Post there.');
    step('Found the "' + (ariaOf(post) || textOf(post)).slice(0, 30) + '" button');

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
      const said = errorIn(box.dialog);
      throw new FbError(said ? 'fb_refused' : 'unsure', said
        ? 'Facebook did not share it: ' + said.slice(0, 200)
        : 'Post was pressed but Facebook’s share box is still open. Look at your profile; the box is left open in Chrome.');
    }
    step('Facebook closed the share box');
    return { ok: true, result: { steps }, summary: 'shared' };
  }

  async function run(task) {
    const steps = [];
    try {
      if (!task || task.type !== 'share') throw new FbError('bad_task', 'Unknown step.');
      return await share(task, steps);
    } catch (e) {
      const code = e instanceof FbError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: { steps } };
    }
  }

  globalThis.__axisFacebook = { v: V, run };
})();
