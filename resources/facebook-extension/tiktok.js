/*
 * DS AXIS Facebook Sharer — the steps inside a TikTok tab (1.18.0, 2026-12-26), injected by
 * background.js into the page's isolated world like reddit.js, one step per background tab.
 *
 *  tiktok_post  a scheduled Studio video on TikTok, on TikTok Studio's upload page
 *    (www.tiktok.com/tiktokstudio/upload), as the TikTok account DS AXIS names (task.username):
 *    1. Chrome must be signed in to TikTok: TikTok's sign-in page or box means logged_out, and
 *       nothing is typed. The account is asked of TikTok's own account endpoint and the page; a
 *       clearly different account stops it (wrong_account). An earlier upload TikTok kept half-way
 *       ("continue editing?") is never thrown away: the admin decides (needs_you).
 *    2. the video (downloaded by the worker from DS AXIS, handed over in pieces: cmd "file") through
 *       the page's own file input, then the wait while TikTok uploads it (its Post button stays off).
 *    3. the caption: TikTok fills in the file's name, which is taken out first; the words are
 *       pasted (TikTok's caption box is a Draft.js editor), else typed with the browser's commands.
 *    4. who can watch it (Everyone, Friends, Only you), and Comment / Duet / Stitch and TikTok's
 *       "AI-generated content" label, under "Show more" when they are hidden there. A choice that
 *       is not TikTok's own default and cannot be set stops it before Post (needs_you: the tab is
 *       left filled in), so a video never goes out to more people than asked.
 *    5. Post (and TikTok's "Post now" when it asks again), then TikTok's answer: its content page
 *       or "uploaded" message means posted; its words told apart (refusal()): too many posts
 *       (rate_limited), the video refused (tiktok_refused).
 *  phase "link"  on TikTok Studio's content page after a post: the new video's own address, the
 *    newest row whose words match the caption (null when TikTok has not listed it yet).
 *
 * The names used (data-e2e post_video_button, Draft.js's public-DraftEditor-content, the upload
 * input's accept="video/*") are what TikTok Studio's upload page used in 2025-2026; everything is
 * also found by what it is (a role, a type, its words), never by one class name. Checked on
 * stand-in pages only: TikTok's own pages show only to a signed-in account.
 *
 * It acts like a person: small pauses, the mouse over a button before pressing it. Only "unsure"
 * means Post may have gone through.
 */
(() => {
  const V = 1;
  if (globalThis.__axisTiktok && globalThis.__axisTiktok.v >= V) return;

  // ---- time (as in reddit.js: a background tab's own timers are slowed, the worker's are not) ----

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
  const pause = (a, b) => sleep(rand(a, b));

  async function waitFor(fn, ms, every = 400) {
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
  /** Lower-case letters and digits only: for comparing words as TikTok shows them. */
  const key = (s) => String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^\p{L}\p{N}]+/gu, '');

  class TtError extends Error {
    constructor(code, message, extra) { super(message); this.code = code; this.extra = extra || null; }
  }

  const visible = (el) => {
    if (!el || !el.isConnected) return false;
    const r = el.getBoundingClientRect();
    if (r.width < 1 || r.height < 1) return false;
    const st = getComputedStyle(el);
    return st.visibility !== 'hidden' && st.display !== 'none';
  };
  const textOf = (el) => norm(el && (el.innerText || el.textContent));
  const userOf = (task) => String(task.username || '').replace(/^@/, '');
  const isOn = (el) => !!el && !el.disabled && el.getAttribute('aria-disabled') !== 'true' && el.getAttribute('data-disabled') !== 'true';

  /** The page and its same-origin frames (TikTok's older uploader sat in a frame). */
  function docs() {
    const out = [document];
    for (const f of document.querySelectorAll('iframe')) {
      try { if (f.contentDocument && f.contentDocument.body) out.push(f.contentDocument); } catch (e) { /* another site's frame */ }
    }
    return out;
  }
  const all = (selector) => docs().flatMap((d) => Array.from(d.querySelectorAll(selector)));

  /** What a button or field says: its text, else its label. */
  function label(el) {
    if (!el) return '';
    return textOf(el) || norm(el.getAttribute && (el.getAttribute('aria-label') || el.getAttribute('title') || el.value));
  }

  function press(el) {
    el.scrollIntoView({ block: 'center', inline: 'center' });
    const r = el.getBoundingClientRect();
    const win = el.ownerDocument.defaultView || window;
    const at = { bubbles: true, cancelable: true, composed: true, view: win, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2, button: 0 };
    el.dispatchEvent(new PointerEvent('pointerdown', Object.assign({ pointerType: 'mouse', isPrimary: true }, at)));
    el.dispatchEvent(new MouseEvent('mousedown', at));
    el.dispatchEvent(new PointerEvent('pointerup', Object.assign({ pointerType: 'mouse', isPrimary: true }, at)));
    el.dispatchEvent(new MouseEvent('mouseup', at));
    el.click();
  }

  async function humanPress(el) {
    await pause(500, 1400);
    el.scrollIntoView({ block: 'center', inline: 'nearest' });
    await pause(200, 500);
    const r = el.getBoundingClientRect();
    const win = el.ownerDocument.defaultView || window;
    const at = { bubbles: true, cancelable: true, composed: true, view: win, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 };
    el.dispatchEvent(new MouseEvent('mouseover', at));
    el.dispatchEvent(new MouseEvent('mousemove', at));
    await pause(150, 400);
    press(el);
  }

  /** A visible button (or something pressed like one) whose words match. */
  function buttonSaying(re, scope) {
    const list = scope ? Array.from(scope.querySelectorAll('button, [role="button"], [role="menuitem"]')) : all('button, [role="button"], [role="menuitem"]');
    return list.find((b) => visible(b) && re.test(label(b))) || null;
  }

  /** Visible boxes (dialogs and TikTok's own modals) and the words in them. */
  function dialogs() {
    // (a page-wide wrapper whose name says modal is not a box: only short ones count)
    return all('[role="dialog"], [role="alertdialog"], [aria-modal="true"], [class*="modal" i], [class*="Modal"]').filter((d) => visible(d) && label(d).length < 1500);
  }

  /** TikTok's short messages (toasts, notices, errors): their words. */
  function notices() {
    return all('[role="alert"], [role="status"], [class*="toast" i], [class*="Toast"], [class*="notice" i], [class*="error" i], [class*="Error"]')
      .filter(visible).map(label).filter((t) => t && t.length < 400);
  }

  /** Where it is and what it shows, for an error. */
  function diag() {
    const h = all('h1, h2, [role="alert"], [role="dialog"] h2, [class*="toast" i]').filter(visible).map(label).filter(Boolean)[0] || '';
    return 'page ' + location.host + location.pathname.slice(0, 50) + ', tab ' + document.visibilityState + (h ? ', it says "' + h.slice(0, 70) + '"' : '');
  }

  // ---- TikTok's answers ----

  const WRONG = /(couldn.?t|could not|can.?t|cannot|unable|failed|fail to|try again|too many|limit|not supported|unsupported|too (long|short|large|big)|violat|guidelines|restricted|banned|not eligible|something went wrong|error)/i;

  /** What TikTok said, as the code DS AXIS acts on. */
  function refusal(text) {
    const t = norm(text);
    const said = ' (TikTok says: "' + t.slice(0, 180) + '")';
    if (/too many|too frequent|frequently|limit|slow down|try again later|later/i.test(t)) {
      return new TtError('rate_limited', 'TikTok is not taking more posts from this account right now' + said + '. DS AXIS tries again later.');
    }
    if (/not supported|unsupported|format|resolution|too (long|short)|duration|too (large|big)|file size/i.test(t)) {
      return new TtError('tiktok_refused', 'TikTok did not take this video file' + said + '. Export it again in Studio (MP4, H.264, under 10 minutes works best), then press Retry.');
    }
    if (/violat|guidelines|restricted|banned|not eligible|suspend/i.test(t)) {
      return new TtError('tiktok_refused', 'TikTok refused the video for this account' + said + '. Nothing was posted.');
    }
    if (/log ?in|sign ?in|session/i.test(t)) {
      return new TtError('logged_out', 'TikTok asks to sign in again' + said + '. Sign in on tiktok.com in this Chrome, then press Retry.');
    }
    return new TtError('tiktok_refused', 'TikTok did not take the post' + said + '.');
  }

  // ---- signed in, and as whom ----

  function signedOut() {
    if (/^\/(login|signup)/i.test(location.pathname)) return true;
    const box = all('[data-e2e="login-modal"], [data-e2e*="login" i][role="dialog"], #login-modal').some(visible);
    if (box) return true;
    // TikTok's sign-in box opened over the page
    return dialogs().some((d) => /log in to tiktok|sign in to tiktok|use phone \/ email/i.test(label(d)));
  }

  /** The handle TikTok's own account endpoint names (same site, its cookies), or null when it does not say. */
  async function accountHandle() {
    try {
      const r = await fetch('/passport/web/account/info/?aid=1988&app_language=en', { credentials: 'include', cache: 'no-store' });
      if (!r.ok) return null;
      const j = await r.json();
      const d = j && j.data;
      const h = d && (d.username || d.unique_id || d.uniqueId);
      return h ? String(h).replace(/^@/, '') : null;
    } catch (e) {
      return null;
    }
  }

  async function checkAccount(task, step) {
    const want = userOf(task);
    if (signedOut()) {
      throw new TtError('logged_out', 'Chrome is not signed in to TikTok (it should be @' + want + '). Sign in to that account on tiktok.com in this Chrome, then press Retry on the post.');
    }
    if (!want) return;
    const html = document.documentElement ? document.documentElement.innerHTML : '';
    const onPage = new RegExp('(@|"uniqueId"\\s*:\\s*"|"unique_id"\\s*:\\s*")' + want.replace(/[.]/g, '\\.') + '(?![A-Za-z0-9._])', 'i').test(html);
    const handle = await accountHandle();
    if (handle && handle.toLowerCase() === want.toLowerCase()) {
      step('Signed in to TikTok as @' + handle);
      return;
    }
    // a different handle from TikTok's own endpoint, and the page never names the wanted one: another account
    if (handle && !onPage) {
      throw new TtError('wrong_account', 'Chrome is signed in to TikTok as @' + handle + ', not @' + want + ': switch accounts on tiktok.com, then press Retry.');
    }
    step(onPage ? 'The page names @' + want : 'Could not read which TikTok account is signed in; going on (the upload page opened)');
  }

  // ---- the file from the worker ----

  /** The video from the worker, a piece at a time (as in reddit.js). */
  async function fileFromWorker(task, index = 0) {
    if (typeof globalThis.__axisTestFile === 'function') return globalThis.__axisTestFile(task, index);
    if (!extension()) throw new TtError('no_media', 'The video could not be handed to the tab (the extension is not running).');
    const pieces = [];
    let info = null;
    for (let part = 0; part < 1000; part++) {
      let a = null;
      try { a = await chrome.runtime.sendMessage({ cmd: 'file', taskId: task.id, part, index }); } catch (e) { a = null; }
      if (!a || !a.ok || typeof a.data !== 'string') throw new TtError('no_media', 'The video did not reach the TikTok tab' + (a && a.error ? ' (' + a.error + ')' : '') + '.');
      const bin = atob(a.data);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      pieces.push(bytes);
      info = a;
      if (part + 1 >= a.parts) break;
    }
    const m = (Array.isArray(task.media) && task.media[index]) || task;
    return new File(pieces, info.name || m.fileName || 'video.mp4', { type: info.mime || m.mime || 'video/mp4' });
  }

  // ---- the upload page ----

  /** The page's own file input for a video. */
  function fileInput() {
    const list = all('input[type="file"]');
    return list.find((i) => /video|mp4|mov|webm/i.test(String(i.getAttribute('accept') || ''))) || list[0] || null;
  }

  /** The caption box (Draft.js), once TikTok shows the post's details. */
  function captionBox() {
    const draft = all('.public-DraftEditor-content[contenteditable="true"], [data-e2e="caption"] [contenteditable="true"], [class*="caption" i] [contenteditable="true"]').filter(visible);
    if (draft.length) return draft[0];
    return all('[contenteditable="true"][role="textbox"], [contenteditable="true"]').filter((el) => visible(el) && el.getBoundingClientRect().height < 400)[0] || null;
  }

  function postButton() {
    const own = all('button[data-e2e="post_video_button"], [data-e2e="post_video_button"] button').filter(visible)[0];
    const el = own || buttonSaying(/^post$/i);
    return el ? { el, on: isOn(el) && !/disabled/i.test(String(el.className || '')) } : null;
  }

  /** TikTok is still uploading or checking: its progress words or a percent. */
  function uploading() {
    const words = all('[class*="progress" i], [class*="upload" i] [class*="status" i], [data-e2e*="upload" i]').filter(visible).map(label).join(' ');
    return /uploading|processing|\b\d{1,2}(\.\d)?\s?%/i.test(words) && !/\b100\s?%|uploaded/i.test(words);
  }

  /** An upload TikTok kept from before ("Continue editing?", a draft in progress). */
  function earlierUpload() {
    return dialogs().map(label).find((t) => /continue editing|unsaved (video|post|changes)|discard (this|your|the) (video|post|draft|upload)|you have an? (unfinished|earlier) (video|upload)/i.test(t)) || null;
  }

  function captchaShown() {
    return all('#captcha_container, #captcha-verify-container, [class*="captcha" i], [id*="captcha" i]').some(visible);
  }

  // ---- typing the caption ----

  function selectAllIn(el) {
    el.focus();
    const doc = el.ownerDocument;
    const sel = doc.getSelection();
    const range = doc.createRange();
    range.selectNodeContents(el);
    sel.removeAllRanges();
    sel.addRange(range);
  }

  function clearBox(el) {
    selectAllIn(el);
    if (norm(el.innerText)) el.ownerDocument.execCommand('delete', false);
  }

  /** Whether the box shows the words (Draft.js keeps hashtags as they are typed). */
  function shows(el, text) {
    const now = key(el.innerText || el.textContent);
    const want = key(text);
    if (!want) return now === '';
    return now.startsWith(want.slice(0, 40)) && now.includes(want.slice(-20));
  }

  async function typeCaption(el, text, step) {
    clearBox(el);
    await pause(300, 700);
    if (!String(text).trim()) {
      clearBox(el);
      step('Took the file\'s name out of the caption (the post has no words)');
      return norm(el.innerText) === '';
    }
    const dt = new DataTransfer();
    dt.setData('text/plain', String(text));
    el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true, composed: true }));
    await sleep(900);
    if (shows(el, text)) return true;
    clearBox(el);
    const doc = el.ownerDocument;
    String(text).split('\n').forEach((line, i) => {
      if (i > 0) doc.execCommand('insertParagraph', false);
      if (line) doc.execCommand('insertText', false, line);
    });
    await sleep(700);
    return shows(el, text);
  }

  // ---- who can watch, comments / Duet / Stitch, the AI label ----

  const WHO = {
    everyone: { re: /^(everyone|public)$/i, word: 'Everyone' },
    friends: { re: /^(friends|followers|mutual friends|friends only)$/i, word: 'Friends' },
    self: { re: /^(only (you|me)|private|only me)$/i, word: 'Only you' },
  };
  const WHO_ANY = /^(everyone|public|friends|followers|mutual friends|friends only|only (you|me)|private)$/i;

  /** An element near words matching `re` (its own small container), climbing a few levels. */
  function near(re, selector, levels = 5) {
    const heads = all('div, span, label, p, h3, h4').filter((el) => el.children.length < 6 && visible(el) && re.test(textOf(el)) && textOf(el).length < 80);
    for (const h of heads) {
      let n = h;
      for (let i = 0; i < levels && n; i++) {
        const found = Array.from(n.querySelectorAll(selector)).filter(visible);
        if (found.length) return found;
        n = n.parentElement;
      }
    }
    return [];
  }

  /** "Show more" (TikTok hides Comment / Duet / Stitch and the AI label there). */
  async function showMore(step) {
    const more = buttonSaying(/^(show more|more options|advanced settings)$/i) || all('div, span').filter((el) => visible(el) && el.children.length < 3 && /^(show more|more options|advanced settings)$/i.test(textOf(el)))[0];
    if (more) {
      await humanPress(more);
      await pause(600, 1200);
      step('Opened "Show more"');
    }
  }

  async function setWho(want, step) {
    const goal = WHO[want] || WHO.everyone;
    const boxes = near(/who can (watch|view)/i, 'select, [role="combobox"], [role="button"], button, [class*="select" i]');
    const box = boxes.find((b) => WHO_ANY.test(label(b))) || boxes.find((b) => b.tagName === 'SELECT')
      || boxes.find((b) => /select|combobox/i.test(String(b.getAttribute('role') || '') + ' ' + String(b.className || ''))) || null;
    if (!box) return { ok: want === 'everyone', unknown: true };
    if (box.tagName === 'SELECT') {
      const opt = Array.from(box.options).find((o) => goal.re.test(norm(o.textContent)));
      if (!opt) return { ok: false };
      box.value = opt.value;
      box.dispatchEvent(new Event('change', { bubbles: true }));
      return { ok: true };
    }
    if (goal.re.test(label(box))) return { ok: true, already: true };
    await humanPress(box);
    const option = await waitFor(() => all('[role="option"], [role="menuitem"], li, [class*="option" i]').find((o) => visible(o) && goal.re.test(label(o))), 5000, 300);
    if (!option) return { ok: false };
    await humanPress(option);
    await pause(400, 900);
    const after = near(/who can (watch|view)/i, 'select, [role="combobox"], [role="button"], button, [class*="select" i]').find((b) => WHO_ANY.test(label(b)));
    return { ok: !after || goal.re.test(label(after)) };
  }

  /** A checkbox or switch named by `re` (its label or the words beside it): {el, on}, or null. */
  function toggle(re) {
    for (const el of all('input[type="checkbox"], [role="checkbox"], [role="switch"]')) {
      const lab = el.closest('label') || (el.id && el.ownerDocument.querySelector('label[for="' + CSS.escape(el.id) + '"]'));
      let words = lab ? textOf(lab) : '';
      let n = el.parentElement;
      for (let i = 0; i < 3 && !words && n; i++) { words = textOf(n); n = n.parentElement; }
      if (!re.test(words) || words.length > 120) continue;
      // the words of a whole group ("Allow users to: Comment Duet Stitch") name none of them
      if (/\bduet\b/i.test(words) + /\bstitch\b/i.test(words) + /\bcomments?\b/i.test(words) > 1) continue;
      const shown = visible(el) ? el : (lab && visible(lab) ? lab : (el.parentElement && visible(el.parentElement) ? el.parentElement : null));
      if (!shown) continue;
      const on = el.tagName === 'INPUT' ? el.checked : el.getAttribute('aria-checked') === 'true';
      return { el, press: el.tagName === 'INPUT' && !visible(el) ? shown : el, on };
    }
    return null;
  }

  async function setToggle(re, want, what, step) {
    const t = toggle(re);
    if (!t) return { ok: null };
    if (t.on === want) return { ok: true };
    await humanPress(t.press);
    await pause(400, 900);
    // TikTok asks before it labels a video AI-generated
    if (want) {
      const sure = buttonSaying(/^(turn on|confirm|ok|got it)$/i, dialogs()[0] || null);
      if (sure) { await humanPress(sure); await pause(400, 900); }
    }
    const again = toggle(re);
    const ok = !!again && again.on === want;
    if (ok) step((want ? 'Turned on ' : 'Turned off ') + what);
    return { ok };
  }

  // ---- the post ----

  async function newPost(task, steps) {
    const step = (s) => steps.push(s);
    // TikTok's page draws itself after "load": its file input, its sign-in box, or an earlier upload's question
    await waitFor(() => fileInput() || signedOut() || earlierUpload() || captchaShown(), 30000, 500);
    await checkAccount(task, step);
    if (captchaShown()) {
      throw new TtError('needs_you', 'TikTok asks you to prove you are a person (a puzzle) before the upload page opens. Solve it in the TikTok tab, then press Retry on the post.');
    }
    const kept = earlierUpload();
    if (kept) {
      throw new TtError('needs_you', 'TikTok Studio has an earlier upload waiting ("' + kept.slice(0, 120) + '"). Open tiktok.com/tiktokstudio/upload in this Chrome, finish or discard it there, then press Retry. Nothing was posted.');
    }
    const input = fileInput();
    if (!input) throw new TtError('no_file_input', 'TikTok Studio\'s upload page showed no place for the video (' + diag() + '). Open tiktok.com/tiktokstudio/upload in this Chrome: if TikTok shows a message there, do what it says, then press Retry.');
    step('TikTok Studio\'s upload page is open');

    const file = await fileFromWorker(task, 0);
    step('Got the video (' + Math.max(1, Math.round(file.size / 1048576)) + ' MB)');
    const noticesBefore = new Set(notices());
    const dt = new DataTransfer();
    dt.items.add(file);
    input.files = dt.files;
    input.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
    input.dispatchEvent(new Event('change', { bubbles: true, composed: true }));
    step('Added the video');

    // the post's details show once TikTok has the file
    const opened = await waitFor(() => {
      const fresh = notices().filter((t) => !noticesBefore.has(t) && WRONG.test(t));
      if (fresh.length) return { err: fresh.join(' ') };
      return captionBox() ? { ok: true } : null;
    }, 120000, 800);
    if (!opened || !opened.ok) {
      if (opened && opened.err) {
        const r = refusal(opened.err);
        if (r.code !== 'tiktok_refused' || /file|format|long|short|large|big/i.test(opened.err)) throw r;
      }
      throw new TtError('upload_not_shown', 'TikTok did not open the video\'s details within two minutes' + (opened && opened.err ? ' (TikTok says: "' + opened.err.slice(0, 160) + '")' : '') + '. Nothing was posted.');
    }
    step('TikTok shows the video\'s details');

    // the words (TikTok put the file's name there)
    await pause(800, 1600);
    const box = captionBox();
    const typed = await typeCaption(box, String(task.caption || ''), step);
    if (!typed) {
      throw new TtError('needs_you', 'TikTok\'s caption box did not take the words (' + diag() + '). The video is in the TikTok tab: type the caption there and press Post, then mark the post as posted in Studio.');
    }
    if (String(task.caption || '').trim()) step('Typed the caption');
    try { box.blur(); } catch (e) { /* fine */ }
    await pause(500, 1100);

    // who can watch, then the rest (behind "Show more" when hidden)
    const want = String(task.who || 'everyone');
    const who = await setWho(want, step);
    if (!who.ok) {
      throw new TtError('needs_you', 'The extension could not set "Who can watch this video" to ' + (WHO[want] || WHO.everyone).word + ' on TikTok (' + diag() + '). Everything else is filled in, in the TikTok tab: pick it there and press Post, then mark the post as posted in Studio.');
    }
    step(who.unknown ? 'Left "Who can watch" as TikTok has it (Everyone)' : 'Who can watch: ' + (WHO[want] || WHO.everyone).word);

    const wants = [[/^comments?$|allow comments?|^comment\b/i, task.comments !== false, 'comments'], [/^duet$|allow duet/i, task.duet !== false, 'Duet'], [/^stitch$|allow stitch/i, task.stitch !== false, 'Stitch'],
      [/ai.?generated/i, !!task.aiGenerated, 'the AI-generated label']];
    if (wants.some(([re]) => !toggle(re))) await showMore(step);
    for (const [re, on, what] of wants) {
      const r = await setToggle(re, on, what, step);
      // a choice that is not TikTok's own (comments, Duet, Stitch off; the AI label on) must be set
      const notDefault = what === 'the AI-generated label' ? on : !on;
      if (r.ok === false || (r.ok === null && notDefault)) {
        throw new TtError('needs_you', 'The extension could not turn ' + (on ? 'on ' : 'off ') + what + ' on TikTok (' + diag() + '). Everything else is filled in, in the TikTok tab: set it there and press Post, then mark the post as posted in Studio.');
      }
    }

    // Post stays off while TikTok uploads and checks the video
    const ready = await waitFor(() => {
      const b = postButton();
      if (b && b.on && !uploading()) return { b };
      const fresh = notices().filter((t) => !noticesBefore.has(t) && WRONG.test(t));
      if (fresh.length && (!b || !b.on)) return { err: fresh.join(' ') };
      return null;
    }, 10 * 60000, 1000);
    if (ready && ready.err) throw refusal(ready.err);
    if (!ready || !ready.b) {
      throw new TtError('needs_you', 'TikTok\'s Post button did not turn on within 10 minutes (' + diag() + '). The video is in the TikTok tab: once it has uploaded, press Post there, then mark the post as posted in Studio.');
    }
    if (captchaShown()) {
      throw new TtError('needs_you', 'TikTok asks you to prove you are a person (a puzzle) before it takes the video. Everything is filled in, in the TikTok tab: solve it and press Post, then mark the post as posted in Studio.');
    }
    if (task.dryRun) {
      step('Test run: stopped before pressing Post (nothing was posted)');
      return { ok: true, result: { posted: false, dryRun: true, steps } };
    }

    const before = new Set(notices());
    const from = location.pathname;
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    await humanPress(ready.b.el);
    step('Pressed Post');

    // TikTok may ask once more ("Continue to post?" while its checks run: Post now), then answers
    let again = false;
    const answer = await waitFor(() => {
      if (location.pathname !== from && /\/tiktokstudio\/content|\/content\b|\/@/i.test(location.pathname)) return { posted: true };
      const said = dialogs().map(label).concat(notices().filter((t) => !before.has(t))).join(' ');
      if (/(video|post) (has been|was|is being) (uploaded|posted|published)|uploaded to tiktok|manage your posts|upload another video|view (your )?profile/i.test(said)) return { posted: true };
      if (!again) {
        const now = buttonSaying(/^(post now|continue|post anyway)$/i, dialogs()[0] || null);
        if (now) return { confirm: now };
      }
      if (captchaShown()) return { captcha: true };
      const fresh = notices().filter((t) => !before.has(t) && WRONG.test(t));
      if (fresh.length) return { error: fresh.join(' ') };
      return null;
    }, 45000, 500);
    let out = answer;
    if (out && out.confirm) {
      again = true;
      await humanPress(out.confirm);
      step('Pressed "' + label(out.confirm).slice(0, 30) + '"');
      out = await waitFor(() => {
        if (location.pathname !== from) return { posted: true };
        const said = dialogs().map(label).concat(notices().filter((t) => !before.has(t))).join(' ');
        if (/(video|post) (has been|was|is being) (uploaded|posted|published)|uploaded to tiktok|manage your posts|upload another video|view (your )?profile/i.test(said)) return { posted: true };
        const fresh = notices().filter((t) => !before.has(t) && WRONG.test(t));
        if (fresh.length) return { error: fresh.join(' ') };
        return null;
      }, 60000, 500);
    }
    if (out && out.posted) {
      step('TikTok took the video');
      return { ok: true, result: { posted: true, permalink: null, steps } };
    }
    if (out && out.error) throw refusal(out.error);
    if (out && out.captcha) {
      throw new TtError('unsure', 'Post was pressed, then TikTok asked you to prove you are a person (a puzzle). Solve it in the TikTok tab; look at your TikTok profile before pressing Retry.');
    }
    // the upload page came back empty (its file input again, no caption box): TikTok took it
    if (fileInput() && !captionBox()) {
      step('The upload page is empty again: TikTok took the video');
      return { ok: true, result: { posted: true, permalink: null, steps } };
    }
    throw new TtError('unsure', 'Post was pressed but TikTok neither said it took the video nor why not. Look at your TikTok profile (@' + userOf(task) + ') before pressing Retry; the tab is left open in Chrome.');
  }

  /** phase "link": the newest video on TikTok Studio's content page whose words match the caption. */
  async function newLink(task, steps) {
    const want = key(task.caption).slice(0, 30);
    const user = userOf(task);
    const rows = await waitFor(() => {
      const links = all('a[href*="/video/"]').filter((a) => /\/video\/\d{6,}/.test(String(a.getAttribute('href') || '')));
      return links.length ? links : null;
    }, 30000, 1000);
    if (!rows) {
      steps.push('TikTok Studio\'s content page listed no video yet');
      return { ok: true, result: { permalink: null, steps } };
    }
    const rowOf = (a) => {
      let n = a;
      for (let i = 0; i < 6 && n.parentElement; i++) {
        n = n.parentElement;
        if (n.getBoundingClientRect().height > 40 && textOf(n).length > 10) break;
      }
      return n;
    };
    const pick = rows.find((a) => !want || key(textOf(rowOf(a))).includes(want.slice(0, 20))) || (!want ? rows[0] : null);
    if (!pick) {
      steps.push('The newest videos on TikTok Studio\'s content page did not match the caption yet');
      return { ok: true, result: { permalink: null, steps } };
    }
    const id = String(pick.getAttribute('href')).match(/\/video\/(\d{6,})/)[1];
    const owner = (String(pick.getAttribute('href')).match(/\/@([A-Za-z0-9._]+)\//) || [])[1] || user;
    steps.push('Found the new video on TikTok Studio\'s content page');
    return { ok: true, result: { permalink: 'https://www.tiktok.com/@' + owner + '/video/' + id, steps } };
  }

  /** The run going on in this page, so a second call (the worker after the page moved on, same page) waits for it. */
  let current = null;

  function run(task) {
    if (current && current.id === String(task && task.id)) return current.promise;
    const promise = runOnce(task);
    current = { id: String(task && task.id), promise };
    promise.finally(() => { if (current && current.promise === promise) current = null; });
    return promise;
  }

  async function runOnce(task) {
    const steps = [];
    try {
      if (!task || task.type !== 'tiktok_post') throw new TtError('bad_task', 'Unknown step.');
      if (task.again && task.phase !== 'link') {
        throw new TtError('needs_you', 'An earlier try may have posted this video. Look at your TikTok profile (@' + userOf(task) + '): if it is there, press "It went out" in Studio; if not, press Retry.');
      }
      return await (task.phase === 'link' ? newLink(task, steps) : newPost(task, steps));
    } catch (e) {
      const code = e instanceof TtError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: Object.assign({ steps }, (e && e.extra) || {}) };
    }
  }

  globalThis.__axisTiktok = {
    v: V,
    run,
    refusal: (t) => { const e = refusal(t); return { code: e.code, message: e.message }; },
  };
})();
