/*
 * DS AXIS Facebook Sharer — the steps inside a Reddit tab, injected by background.js into the
 * page's isolated world like facebook.js, one step per background tab.
 *
 * 1.7.0 (2026-12-15): everything on www.reddit.com. Reddit closed old.reddit.com, where 1.4–1.6
 * posted: sign-in required from about July 2026, and since its Sept 30, 2026 notice only for
 * accounts that used the old site in the six months before (moderators excepted). The posting
 * account got "forbidden (reddit.com)" on old.reddit's submit page. www.reddit.com is built of
 * web components, so its parts are found inside their (open) shadow roots by what they are
 * (deepAll): a role, a type, a label, a placeholder, Reddit's own test ids, with fallbacks, never
 * by one class name. The names used were read from Reddit's own public pages and scripts on
 * 2026-12-15 (comment-composer-host, shreddit-composer, shreddit-markdown-composer, faceplate-toast,
 * human-verification-dialog, data-testid submit-post-button / submit-operation-errors /
 * post-check-modal); the submit page itself shows only to a signed-in account, so it is matched
 * by what it is. Checked on stand-in pages only.
 *
 *  reddit_post  a scheduled Studio post to a subreddit (or the account's own profile, u_<name>):
 *    1. Chrome must be signed in to Reddit as the account DS AXIS names (task.username): asked of
 *       /api/me.json, else /user/me/ (Reddit moves it to /user/<name>/), else the page (a "Log In"
 *       button: signed out). Another account or none: it stops, nothing is typed.
 *    2. a post handed out again after a try that never reported (task.again) is first looked for
 *       among the account's own posts (submitted.json, else /user/<name>/submitted/ read as a
 *       page: its shreddit-post elements): never twice.
 *    3. the "Text" or "Images & Video" tab (?type=TEXT / IMAGE opens on it), the title, the text
 *       (Reddit's "Switch to Markdown", then its plain markdown box; else pasted into the rich
 *       text editor), the picture(s) through the page's own file input (never the text editor's
 *       one-picture button), the flair when asked, then Post once it turns on.
 *    4. Reddit's answers told apart (refusal()): "doing that too much / take a break" (tried again
 *       after the minutes it says), not allowed in that community (approved members, karma or
 *       account age, banned: not retried), flair needed, no text / no pictures there, the
 *       community gone or private, a human check (needs_you: the tab is left filled in).
 *    A picture post's words go in the post's own "Body text" box when the page shows one
 *    (result.bodyInPost, also told to the worker with "pressed"), else in the first comment.
 *  phase "comment"  on the new post's page: Reddit's comment box (comment-body-header
 *    comment-composer-host: "Join the conversation"), Markdown when it can, Comment.
 *  old.reddit.com  only as background.js's fallback, when the new page could not be used before
 *    anything was pressed: first it checks old.reddit lets this account in ("forbidden", or its
 *    sign-in page: old_closed, never tried again for a while); then the 1.4.0 steps.
 *
 * 1.9.0 (2026-12-18): link posts (task.kind "link", opened on ?type=LINK): the "Link" tab (a community
 * with it off: links_off, not retried), the title, the address in the link box (named link / url,
 * inside its shadow root, else a field whose words say URL or link), the words in the post's own
 * text box when the page shows one, else the first comment; Reddit draws the link's preview
 * itself. old.reddit's fallback uses its link form (input[name="url"], no text). Checked on
 * stand-in pages only.
 *
 * It acts like a person: small pauses, the mouse over a button before pressing it, typing a few
 * letters at a time. Only "unsure" means Post may have gone through.
 */
(() => {
  const V = 4;
  if (globalThis.__axisReddit && globalThis.__axisReddit.v >= V) return;

  // ---- time (as in facebook.js: a background tab's own timers are slowed, the worker's are not) ----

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
  /** Lower-case letters and digits only: for comparing titles and words as Reddit shows them. */
  const key = (s) => String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^\p{L}\p{N}]+/gu, '');

  class RdError extends Error {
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
  const sub = (task) => String(task.subreddit || '');
  const whereOf = (task) => (/^u_/i.test(sub(task)) ? 'u/' + sub(task).slice(2) : 'r/' + sub(task));
  const userOf = (task) => String(task.username || '').replace(/^\/?u\//i, '');
  const isOld = () => /(^|\.)old\.reddit\.com$/i.test(location.hostname);
  /** What to do when the page did not show what was needed: look at it in this Chrome. */
  const lookYourself = (task) => ' Open ' + String(task.url || 'www.reddit.com').split('?')[0].replace(/^https:\/\//, '') + ' in this Chrome: if Reddit shows a message there, do what it says; once it shows the post form, press Retry.';

  /** Every element matching `selector` in `root` and inside every open shadow root under it. */
  function deepAll(selector, root = document, out = []) {
    for (const el of root.querySelectorAll(selector)) out.push(el);
    for (const el of root.querySelectorAll('*')) {
      if (el.shadowRoot) deepAll(selector, el.shadowRoot, out);
    }
    return out;
  }
  /** deepAll under an element: its children and its own shadow root too. */
  const deepIn = (el, selector) => (el ? deepAll(selector, el).concat(el.shadowRoot ? deepAll(selector, el.shadowRoot) : []) : []);

  /** The element itself or the nearest one around it matching `selector`, across shadow roots. */
  function around(el, selector) {
    let n = el;
    while (n) {
      if (n.nodeType === 1 && n.matches(selector)) return n;
      if (n.parentElement) n = n.parentElement;
      else {
        const root = n.getRootNode ? n.getRootNode() : null;
        n = root && root.host ? root.host : null;
      }
    }
    return null;
  }

  /** What a button or field says: its text (slotted text too), else its label. */
  function label(el) {
    if (!el) return '';
    let t = textOf(el);
    if (!t && el.querySelectorAll) {
      t = norm(Array.from(el.querySelectorAll('slot')).map((s) => (s.assignedNodes ? s.assignedNodes({ flatten: true }) : []).map((n) => n.textContent).join(' ')).join(' '));
    }
    if (!t && el.shadowRoot) t = textOf(el.shadowRoot.querySelector('button, [role="button"]'));
    return t || norm(el.getAttribute && (el.getAttribute('aria-label') || el.getAttribute('title') || el.value));
  }
  /** A field's own words: name, placeholder, aria label, its host's label. */
  function fieldWords(el) {
    const host = el.getRootNode && el.getRootNode().host;
    const own = ['name', 'placeholder', 'aria-label', 'aria-placeholder', 'label'].map((a) => el.getAttribute(a) || '').join(' ');
    const lab = around(el, 'label');
    return norm(own + ' ' + (host ? ['name', 'label', 'placeholder', 'aria-label'].map((a) => host.getAttribute(a) || '').join(' ') : '') + ' ' + (lab ? textOf(lab) : ''));
  }
  const isOn = (el) => !!el && !el.disabled && el.getAttribute('aria-disabled') !== 'true' && !(el.matches && el.matches(':disabled'));

  function press(el) {
    el.scrollIntoView({ block: 'center', inline: 'center' });
    const r = el.getBoundingClientRect();
    const at = { bubbles: true, cancelable: true, composed: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2, button: 0 };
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
    const at = { bubbles: true, cancelable: true, composed: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 };
    el.dispatchEvent(new MouseEvent('mouseover', at));
    el.dispatchEvent(new MouseEvent('mousemove', at));
    await pause(150, 400);
    press(el);
  }

  // ---- typing ----

  /** A plain textarea or input (old.reddit's, or one inside Reddit's web components), as typing sets it. */
  function setValue(el, value, data) {
    const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    const setter = Object.getOwnPropertyDescriptor(proto, 'value').set;
    setter.call(el, value);
    el.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertText', data: data == null ? null : String(data) }));
  }

  /** A few letters at a time (bigger pieces for a long text, so it does not take minutes), then change. */
  async function typeInto(el, text) {
    el.focus();
    el.dispatchEvent(new FocusEvent('focus'));
    setValue(el, '', null);
    const g = Array.from(String(text));
    const big = g.length > 400;
    let out = '';
    for (let i = 0; i < g.length;) {
      const n = Math.min(g.length - i, big ? randInt(25, 70) : randInt(1, 5));
      const piece = g.slice(i, i + n).join('');
      out += piece;
      i += n;
      setValue(el, out, piece);
      el.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true, composed: true, key: out.slice(-1) }));
      await sleep(big ? rand(50, 140) : n * rand(40, 120));
    }
    el.dispatchEvent(new Event('change', { bubbles: true, composed: true }));
    el.dispatchEvent(new FocusEvent('blur'));
    return el.value === String(text);
  }

  /** Everything in a rich text box selected and deleted. */
  function clearRich(el) {
    el.focus();
    const sel = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(el);
    sel.removeAllRanges();
    sel.addRange(range);
    if (norm(el.innerText)) document.execCommand('delete', false);
  }

  /**
   * Reddit's rich text editor (Lexical, the same as Facebook's): the words as a paste, which it
   * splits into paragraphs; else line by line with the browser's own commands.
   */
  async function typeRich(el, text) {
    const plain = String(text).replace(/ {2}\n/g, '\n');
    const has = () => key(el.innerText || el.textContent).includes(key(plain));
    clearRich(el);
    await pause(200, 500);
    const dt = new DataTransfer();
    dt.setData('text/plain', plain);
    el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true, composed: true }));
    await sleep(700);
    if (has()) return true;
    clearRich(el);
    plain.split('\n').forEach((line, i) => {
      if (i > 0) document.execCommand('insertParagraph', false);
      if (line) document.execCommand('insertText', false, line);
    });
    await sleep(500);
    return has();
  }

  // ---- Reddit's answers ----

  /** Where it is and what it shows, for an error. */
  function diag() {
    const h = deepAll('h1, h2, [role="alert"], faceplate-toast, .infobar, .error, #noresults').filter(visible).map(label).filter(Boolean)[0] || '';
    return 'page ' + location.host + location.pathname.slice(0, 50) + ', tab ' + document.visibilityState + (h ? ', it says "' + h.slice(0, 70) + '"' : '');
  }

  const GONE = /(we couldn.t find that community|there doesn.t seem to be anything here|community (doesn.t|does not) exist|community not found|this community (has been )?banned|r\/\w+ (is|has been) banned|has been banned|is a private community|r\/\w+ is private|this (community|subreddit) is private|you must be invited|is a premium community|quarantined|page not found)/i;
  const NOT_ALLOWED = /(you aren.t allowed to post|you are not allowed to post|not allowed to post (here|there|in)|only approved (users|members|submitters)|approved (users|members) can post|only (trusted|verified) members|trusted members|only moderators can post|posting is restricted|restricted community|you.?ve been banned|you.?re banned|you are banned|banned from (contributing|posting|this community|r\/))/i;
  /** Words that say something is wrong (not "Posting…", not a counter). */
  const WRONG = /(error|can.?t|cannot|couldn.?t|unable|not allowed|aren.t allowed|isn.t allowed|failed|try again|went wrong|must|required|invalid|too (long|short|much|many)|doing that|take a break|banned|removed|restricted|private|karma|approved|flair|captcha|human|doesn.t allow|does not allow|only allows?|not eligible|permission)/i;

  /** What Reddit says is wrong on its own page: toasts, alerts, the form's errors, a field's message. */
  function pageErrors() {
    const out = [];
    for (const el of deepAll('faceplate-toast, [role="alert"], rpl-alert-banner, [data-testid="submit-operation-errors"], [slot="error"], .error, .field-error')) {
      if (!visible(el) && el.localName !== 'faceplate-toast') continue;
      const t = label(el);
      if (t && t.length < 400) out.push(t);
    }
    for (const el of deepAll('faceplate-form-helper-text[message], [data-error-message]')) {
      const t = norm(el.getAttribute('message') || el.getAttribute('data-error-message'));
      if (t && t.length < 400) out.push(t);
    }
    return Array.from(new Set(out)).filter((t) => !/^(submitting|posting|loading|uploading|saving|processing)\b/i.test(t) && !/^\d+\s*\/\s*\d+$/.test(t));
  }

  /** Reddit asks for a human check (its own dialog, or a captcha's challenge). */
  function humanCheckShown() {
    // (never the reCAPTCHA badge or its hidden challenge frame: only what shows)
    if (deepAll('human-verification-dialog, [data-human-verification-contribution-dialog-root], iframe[src*="recaptcha"][src*="bframe"], iframe[src*="hcaptcha"], iframe[title*="challenge" i]').some(visible)) return true;
    return dialogs().some((d) => /prove you.?re (a )?(human|person)|verify (that )?you.?re (a )?(human|person)|human verification|are you a robot|captcha/i.test(label(d)));
  }

  /** Dialogs open on the page. */
  const dialogs = () => deepAll('[role="dialog"], dialog[open], [aria-modal="true"], rpl-dialog-sheet, rpl-modal-card, faceplate-modal, [data-testid="post-check-modal"]')
    .filter((d) => visible(d) || deepIn(d, 'button').some(visible));

  /** Reddit's words → what to do with them. Nothing was posted when Reddit shows an error. */
  function refusal(text, task) {
    const t = norm(text);
    const said = ' (Reddit says: "' + t.slice(0, 180) + '")';
    const where = whereOf(task);
    const user = 'u/' + (userOf(task) || 'the account');
    if (/doing that (too much|a lot)|take a break|ratelimit|rate limit|too many requests|try again in \d+/i.test(t)) {
      const m = t.match(/(?:try again in|take a break for|wait)\s+(\d+)\s*(hours?|hrs?|minutes?|mins?|seconds?|secs?)/i);
      let minutes = 10;
      if (m) minutes = /^h/i.test(m[2]) ? Number(m[1]) * 60 : /^s/i.test(m[2]) ? 1 : Number(m[1]);
      return new RdError('rate_limited', 'Reddit says: ' + t.slice(0, 200), { retryMinutes: minutes });
    }
    if (/captcha|care to try these again|prove you.?re (a )?(human|person)|verify (that )?you.?re (a )?(human|person)|human verification|are you a robot/i.test(t)) {
      return new RdError('needs_you', 'Reddit asks you to prove you are a person (a captcha). The post is filled in, in the Reddit tab: solve it and press Post, then mark the post as posted in Studio.');
    }
    if (/flair/i.test(t)) {
      return new RdError('flair_required', where + ' needs a post flair: set one for it in Studio > Settings (its name as the subreddit shows it), then press Retry.' + said);
    }
    if (task && task.kind === 'link' && /(doesn.t|does not|don.t) allow links?|links? (are|is)n?.?t? ?(not )?allowed|only allows? (text|self|images?|media)|no link posts/i.test(t)) {
      return new RdError('links_off', where + ' does not take link posts: take it off this post in Studio (or post a photo there instead), then press Retry.' + said);
    }
    if (/(doesn.t|does not|don.t) allow (text|self)|text posts? (are|is)n?.?t? ?(not )?allowed|only allows? (links?|images?|media)|no (text|self) posts/i.test(t)) {
      return new RdError('text_off', where + ' does not take text posts: set it to picture posts in Studio > Settings (or give the post a picture), then press Retry.' + said);
    }
    if (/(doesn.t|does not|don.t) allow (links?|images?|media|videos?|pictures?|galler)|(images?|media|galler(y|ies)) (are|is) not allowed|only allows? (text|self)|no (link|image) posts/i.test(t)) {
      return new RdError('images_off', where + ' does not take pictures: set it to text posts in Studio > Settings, then press Retry.' + said);
    }
    if (GONE.test(t)) {
      return new RdError('no_subreddit', where + ' cannot be posted to: it may not exist, be private or be banned.' + said + ' Check its name in Studio > Settings (or remove it there), then press Retry.');
    }
    if (/banned from|you.?ve been banned|you.?re banned|you are banned/i.test(t)) {
      return new RdError('not_allowed', user + ' is banned from ' + where + said + '. Remove ' + where + ' in Studio > Settings, or ask its moderators to lift the ban; press Retry only after that.');
    }
    if (/karma|account (is )?(too )?(new|young)|account age|days old|minimum (account|karma)|(doesn.t|does not) meet|contributor quality|not (yet )?eligible/i.test(t)) {
      return new RdError('not_allowed', where + ' wants more karma or an older account before ' + user + ' may post there' + said
        + '. Use the account on Reddit for a while (comments, upvotes) until it meets the community\'s rules, or post to another subreddit (Studio > Settings). Then press Retry.');
    }
    if (NOT_ALLOWED.test(t) || /only (approved|trusted|verified)|approved (users|members|submitters)|can.t post (here|in this community)|you don.t have permission|restricted/i.test(t)) {
      return new RdError('not_allowed', where + ' lets only approved members post, and ' + user + ' is not one' + said
        + '. Ask its moderators to approve ' + user + ' (message the moderators of ' + where + '), or pick another subreddit in Studio > Settings. Then press Retry.');
    }
    return new RdError('reddit_refused', 'Reddit did not take the post and said: "' + t.slice(0, 220) + '". Fix what it asks for (the post in Studio, or ' + where + ' in Studio > Settings), then press Retry.');
  }

  // ---- who is signed in ----

  /** The username old.reddit's header shows ("name (karma)"), or null. */
  function headerUser() {
    const a = document.querySelector('#header-bottom-right .user a, #header-bottom-right span.user > a');
    const n = a ? norm(a.textContent).replace(/^\/?u\//i, '') : '';
    return n && !/^(log ?in|sign ?up|login)/i.test(n) ? n : null;
  }

  const signedOutShown = () => /^\/(login|register)/.test(location.pathname)
    || !!document.querySelector('#header-bottom-right .login-required, form#login_login-main, form.login-form, input[name="passwd"], input[name="password"]')
    || (!isOld() && deepAll('a#login-button, [data-testid="login-button"]').some(visible));

  /** The signed-in username, '' when signed out, null when it cannot be told. */
  async function signedInAs() {
    if (isOld()) {
      const h = headerUser();
      if (h) return h;
    }
    if (signedOutShown()) return '';
    try {
      const r = await fetch('/api/me.json', { credentials: 'include', cache: 'no-store' });
      if (r.ok) {
        const j = await r.json();
        const n = j && j.data && j.data.name;
        if (n) return String(n);
        if (j && typeof j === 'object' && !j.data) return '';
      }
    } catch (e) { /* not JSON (Reddit's bot check), or not on Reddit's own pages */ }
    try {
      // Reddit moves /user/me/ to the signed-in account's page, or to its sign-in page
      const r = await fetch('/user/me/', { credentials: 'include', cache: 'no-store' });
      const at = new URL(r.url || location.href);
      const m = at.pathname.match(/^\/(?:user|u)\/([A-Za-z0-9_-]{3,20})\/?$/);
      if (m && m[1].toLowerCase() !== 'me') return m[1];
      if (/^\/login/.test(at.pathname)) return '';
    } catch (e) { /* the page answers below */ }
    return null;
  }

  async function checkAccount(task, step) {
    const want = userOf(task);
    const now = await signedInAs();
    if (now === '') {
      throw new RdError('logged_out', 'Chrome is not signed in to Reddit (it should be u/' + want + '). Sign in to that account on www.reddit.com in this Chrome, then press Retry on the post.');
    }
    if (now === null) {
      throw new RdError('page_not_loaded', 'Could not tell which Reddit account Chrome is signed in to (' + diag() + ').');
    }
    if (now.toLowerCase() !== want.toLowerCase()) {
      throw new RdError('wrong_account', 'Chrome is signed in to Reddit as u/' + now + ', not u/' + want + ': switch accounts on www.reddit.com, then press Retry.');
    }
    step('Signed in to Reddit as u/' + now);
  }

  // ---- the account's own posts ----

  const stamp = (s) => {
    const t = Date.parse(String(s || '').replace(/\.(\d{3})\d+/, '.$1').replace(/([+-]\d\d)(\d\d)$/, '$1:$2'));
    return Number.isFinite(t) ? t / 1000 : null;
  };
  const sameWhere = (name, task) => String(name || '').replace(/^\/?r\//i, '').replace(/^\/?u\//i, 'u_').toLowerCase() === sub(task).toLowerCase();

  /**
   * The account's recent posts: the address of one with this title in this subreddit (within
   * `seconds`), null when it is not there, or undefined when the list could not be read.
   * submitted.json first; Reddit refuses it to some (403), so then the account's "Posts" page,
   * read as HTML: each of its posts is a shreddit-post with permalink, post-title,
   * created-timestamp and subreddit-prefixed-name.
   */
  async function alreadyPosted(task, seconds = 3 * 86400) {
    const title = key(task.title);
    const since = Date.now() / 1000 - seconds;
    const user = encodeURIComponent(userOf(task));
    try {
      const r = await fetch('/user/' + user + '/submitted.json?limit=25&sort=new&raw_json=1', { credentials: 'include', cache: 'no-store' });
      if (r.ok) {
        const j = JSON.parse(await r.text());
        const kids = (j && j.data && j.data.children) || null;
        if (Array.isArray(kids)) {
          for (const k of kids) {
            const d = k && k.data;
            if (d && sameWhere(d.subreddit, task) && key(d.title) === title && Number(d.created_utc) >= since && d.permalink) {
              return 'https://www.reddit.com' + String(d.permalink);
            }
          }
          return null;
        }
      }
    } catch (e) { /* the page below */ }
    if (isOld()) return undefined;
    try {
      const r = await fetch('/user/' + user + '/submitted/?sort=new', { credentials: 'include', cache: 'no-store' });
      if (!r.ok) return undefined;
      const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
      const posts = Array.from(doc.querySelectorAll('shreddit-post'));
      for (const p of posts) {
        const at = stamp(p.getAttribute('created-timestamp'));
        const link = p.getAttribute('permalink');
        if (sameWhere(p.getAttribute('subreddit-prefixed-name') || p.getAttribute('subreddit-name'), task) && key(p.getAttribute('post-title')) === title
          && (at === null || at >= since) && link) {
          return 'https://www.reddit.com' + link;
        }
      }
      if (posts.length) return null;
      if (/hasn.t posted|no posts yet|hasn.t (made|shared) any/i.test(doc.body ? doc.body.textContent : '')) return null;
      return undefined;
    } catch (e) {
      return undefined;
    }
  }

  async function lookFirst(task, step) {
    // an earlier try never said how it went: it may have posted it, so look first (never twice)
    const found = await alreadyPosted(task);
    if (found === undefined) {
      throw new RdError('unsure', 'An earlier try may have posted this (the extension stopped half-way) and Reddit\'s list of your posts could not be read. Look at ' + whereOf(task) + '; press Retry only if it is not there.');
    }
    if (found) {
      step('It is already in ' + whereOf(task) + ' (an earlier try posted it)');
      return { ok: true, result: { posted: true, already: true, permalink: found, steps: [] } };
    }
    step('Not posted yet: posting it');
    return null;
  }

  // ---- the file from the worker ----

  /** The post's photo (file number `index` of a gallery) from the worker, a piece at a time (as in facebook.js). */
  async function fileFromWorker(task, index = 0) {
    if (typeof globalThis.__axisTestFile === 'function') return globalThis.__axisTestFile(task, index);
    if (!extension()) throw new RdError('no_media', 'The picture could not be handed to the tab (the extension is not running).');
    const pieces = [];
    let info = null;
    for (let part = 0; part < 1000; part++) {
      let a = null;
      try { a = await chrome.runtime.sendMessage({ cmd: 'file', taskId: task.id, part, index }); } catch (e) { a = null; }
      if (!a || !a.ok || typeof a.data !== 'string') throw new RdError('no_media', 'The picture did not reach the Reddit tab' + (a && a.error ? ' (' + a.error + ')' : '') + '.');
      const bin = atob(a.data);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      pieces.push(bytes);
      info = a;
      if (part + 1 >= a.parts) break;
    }
    const m = (Array.isArray(task.media) && task.media[index]) || task;
    return new File(pieces, info.name || m.fileName || 'post.jpg', { type: info.mime || m.mime || 'image/jpeg' });
  }

  // =====================================================================================
  // www.reddit.com (1.7.0)
  // =====================================================================================

  /** The submit page's title box: its name, else a field labelled Title. */
  function findTitle() {
    const named = deepAll('textarea[name="title"], input[name="title"]').filter(visible);
    if (named.length) return named[0];
    for (const host of deepAll('faceplate-textarea-input[name="title"], faceplate-text-input[name="title"], [data-testid="post-title-input"]')) {
      const inner = host.shadowRoot && host.shadowRoot.querySelector('textarea, input');
      if (inner && visible(inner)) return inner;
    }
    return deepAll('textarea, input[type="text"], input:not([type])').filter(visible)
      .find((el) => /^\W*title\b/i.test(fieldWords(el)) && !around(el, 'comment-composer-host, reddit-search-large, faceplate-search-input')) || null;
  }

  /** The "Text" / "Images & Video" / "Link" tabs of the submit page. */
  function postTabs() {
    const all = deepAll('[role="tab"], button, a, faceplate-tab').filter(visible);
    const find = (re) => all.find((el) => re.test(label(el))) || null;
    return {
      text: find(/^text$/i),
      images: find(/^images?(\s*(&|and)\s*videos?)?$/i),
      link: find(/^link$/i),
    };
  }
  const tabSelected = (el) => !!el && (el.getAttribute('aria-selected') === 'true' || el.hasAttribute('selected') || el.getAttribute('aria-current') === 'page'
    || !!(around(el, '[role="tab"]') && around(el, '[role="tab"]').getAttribute('aria-selected') === 'true'));
  const tabOff = (el) => !!el && (!isOn(el) || !!(around(el, '[aria-disabled="true"], [disabled]')));

  /** A link post's address box: named link / url (inside its shadow root too), else a field whose words say URL or link. */
  function findUrlField() {
    const not = (el) => !around(el, 'comment-composer-host, reddit-search-large, faceplate-search-input');
    const named = deepAll('textarea[name="link"], input[name="link"], textarea[name="url"], input[name="url"], input[type="url"]').filter((el) => visible(el) && not(el));
    if (named.length) return named[0];
    for (const host of deepAll('faceplate-textarea-input[name="link"], faceplate-text-input[name="link"], faceplate-textarea-input[name="url"], faceplate-text-input[name="url"], [data-testid="post-link-input"], [data-testid="link-input"]')) {
      const inner = host.shadowRoot && host.shadowRoot.querySelector('textarea, input');
      if (inner && visible(inner) && not(host)) return inner;
    }
    return deepAll('textarea, input[type="text"], input:not([type])').filter(visible)
      .find((el) => /\b(url|link)\b/i.test(fieldWords(el)) && !/^\W*title\b/i.test(fieldWords(el)) && not(el)) || null;
  }

  /** Reddit's text box on the submit page or in a comment: its markdown textarea, else its rich text box. */
  function composerBox(scope) {
    const pool = scope ? deepIn(scope, 'shreddit-composer, shreddit-simple-composer') : deepAll('shreddit-composer, shreddit-simple-composer');
    const comps = pool.filter((c) => (scope ? true : !around(c, 'comment-composer-host')));
    for (const c of comps) {
      const md = deepIn(c, 'shreddit-markdown-composer').map((m) => (m.shadowRoot && m.shadowRoot.querySelector('textarea')) || m.querySelector('textarea')).find((t) => t && visible(t));
      if (md) return { kind: 'markdown', el: md, composer: c };
      const rich = deepIn(c, '[slot="rte"][contenteditable="true"], [contenteditable="true"][role="textbox"], [contenteditable="true"]').find(visible);
      if (rich) return { kind: 'rich', el: rich, composer: c };
    }
    if (scope) {
      const ta = deepIn(scope, 'textarea').find((t) => visible(t) && !t.disabled);
      return ta ? { kind: 'markdown', el: ta } : null;
    }
    // no composer of Reddit's own: a box that says it is for the body
    const ta = deepAll('textarea').filter(visible).find((t) => !/^\W*title\b/i.test(fieldWords(t)) && /\b(body|text|markdown)\b/i.test(fieldWords(t)) && !around(t, 'comment-composer-host'));
    if (ta) return { kind: 'markdown', el: ta };
    const ce = deepAll('[contenteditable="true"]').filter(visible).find((e) => /\b(body|text)\b/i.test(fieldWords(e)) && !around(e, 'comment-composer-host'));
    return ce ? { kind: 'rich', el: ce } : null;
  }

  /** The words in Reddit's text box: Markdown first ("Switch to Markdown"), else pasted into the rich text box. */
  async function typeWords(text, step, scope) {
    let box = await waitFor(() => composerBox(scope), 8000, 500);
    if (!box) return { ok: false, none: true };
    if (box.kind === 'rich' && box.composer) {
      const sw = deepIn(box.composer, 'button, [role="button"]').filter(visible).find((b) => /switch to markdown/i.test(label(b) + ' ' + (b.getAttribute('aria-label') || '')));
      if (sw) {
        await humanPress(sw);
        const next = await waitFor(() => {
          const md = composerBox(scope);
          if (md && md.kind === 'markdown') return { md };
          // "Switch to markdown?" (Reddit asks when the box has a picture in it)
          const d = dialogs().find((x) => /switch to markdown/i.test(label(x)));
          const ok = d && deepIn(d, 'button').filter(visible).find((b) => /^(switch|continue|yes|ok|confirm)/i.test(label(b)));
          return ok ? { confirm: ok } : null;
        }, 8000, 400);
        if (next && next.confirm) await humanPress(next.confirm);
        const md = next && next.md ? next.md : await waitFor(() => { const b = composerBox(scope); return b && b.kind === 'markdown' ? b : null; }, 6000, 400);
        if (md) {
          box = md;
          step('Switched Reddit\'s text box to Markdown');
        }
      }
    }
    await pause(400, 900);
    if (box.kind === 'markdown') return { ok: await typeInto(box.el, text), how: 'markdown' };
    return { ok: await typeRich(box.el, text), how: 'rich text' };
  }

  /** File inputs for the post's pictures (never the text editor's own one-picture button). */
  const pictureInputs = () => deepAll('input[type="file"]')
    .filter((el) => !el.disabled && /image|^$/i.test(el.getAttribute('accept') || '') && !around(el, 'shreddit-composer, reddit-rte, comment-composer-host'));
  /** File inputs are hidden themselves, so what counts is whether the place around one shows. */
  const placeOf = (el) => el.parentElement || (el.getRootNode() && el.getRootNode().host) || null;

  /** The pictures' previews on the page (the file's own blob: picture, or Reddit's copy once uploaded). */
  const previews = () => new Set(deepAll('img[src^="blob:"], img[src^="data:image"], img[src*="redd.it"], img[src*="reddit-uploaded-media"], img[src*="redditmedia"], faceplate-img[src^="blob:"]')
    .filter((el) => visible(el) && !around(el, 'shreddit-composer, reddit-rte')).map((el) => el.getAttribute('src'))).size;
  const uploading = () => deepAll('[aria-busy="true"], progress, faceplate-progress, [role="progressbar"]').some(visible);

  /** The submit page's Post button (Reddit's own id, else the button that says Post) and whether it is on. */
  function postButton() {
    const not = (el) => !around(el, 'comment-composer-host, shreddit-comment, [role="dialog"]');
    let el = deepAll('#inner-post-submit-button, [data-testid="submit-post-button"]').filter(visible).find(not) || null;
    if (el && el.shadowRoot && !/^(button)$/i.test(el.tagName)) el = el.shadowRoot.querySelector('button') || el;
    if (!el) el = deepAll('button, [role="button"]').filter(visible).find((b) => /^post$/i.test(label(b)) && not(b)) || null;
    return el ? { el, on: isOn(el) } : null;
  }

  /** "Add flair": the flair DS AXIS names, if the subreddit offers it. */
  async function pickFlair(want, step) {
    const w = key(want);
    const opener = deepAll('button, [role="button"]').filter(visible)
      .find((el) => { const t = label(el) + ' ' + (el.getAttribute('aria-label') || ''); return /flair/i.test(t) && !/(remove|clear|edit user)/i.test(t); });
    if (!opener) {
      step('Reddit\'s page offers no flair to pick ("' + want + '" was not set)');
      return false;
    }
    await humanPress(opener);
    const options = () => {
      const open = dialogs();
      const pool = open.length ? open.flatMap((d) => deepIn(d, '[role="radio"], [role="option"], [role="menuitemradio"], faceplate-radio-input, input[type="radio"], label, li'))
        : deepAll('[role="radio"], [role="option"], [role="menuitemradio"], faceplate-radio-input');
      return pool.map((el) => {
        const target = el.matches('input[type="radio"]') ? (around(el, 'faceplate-radio-input, label, li') || el) : el;
        return { el: target, text: label(target) || norm(target.getAttribute('label') || '') };
      }).filter((o) => o.text && visible(o.el));
    };
    const option = await waitFor(() => options().find((o) => key(o.text) === w) || options().find((o) => key(o.text).startsWith(w)) || null, 8000, 400);
    if (!option) {
      const close = dialogs().flatMap((d) => deepIn(d, 'button')).filter(visible).find((b) => /^(cancel|close)$/i.test(label(b) || b.getAttribute('aria-label') || ''));
      if (close) await humanPress(close);
      step('The flair "' + want + '" was not offered');
      return false;
    }
    await humanPress(option.el);
    const save = await waitFor(() => dialogs().flatMap((d) => deepIn(d, 'button')).filter(visible)
      .find((b) => /^(add|apply|save|done|select|confirm)\b/i.test(label(b)) && isOn(b)) || null, 4000, 300);
    if (save) await humanPress(save);
    step('Picked the flair "' + want + '"');
    return true;
  }

  /** Reddit's check before it takes a post (its "post check" box), with its words, or null. */
  function postCheck() {
    const d = deepAll('[data-testid="post-check-modal"]').find((x) => visible(x) || deepIn(x, 'button').some(visible))
      || dialogs().find((x) => /(may be removed|might be removed|break(s)? (the |a )?rule|post (check|requirements|guidance)|before you post)/i.test(label(x)));
    return d ? label(d).slice(0, 220) || 'Reddit wants something changed before it takes the post' : null;
  }

  async function newPost(task, steps) {
    const step = (t) => steps.push(t);
    const kind = task.kind === 'gallery' ? 'gallery' : task.kind === 'image' ? 'image' : task.kind === 'link' ? 'link' : 'text';
    const n = kind === 'gallery' ? (Array.isArray(task.media) ? task.media.length : 0) : kind === 'image' ? 1 : 0;
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    if (kind === 'gallery' && n < 2) throw new RdError('bad_task', 'A gallery needs at least two pictures.');
    if (kind === 'link' && !/^https?:\/\//i.test(String(task.link || ''))) throw new RdError('bad_task', 'The link post has no web address.');
    await checkAccount(task, step);

    if (task.again) {
      const done = await lookFirst(task, step);
      if (done) { done.result.steps = steps; return done; }
    }

    const titleBox = await waitFor(() => findTitle(), 20000, 600);
    if (!titleBox) {
      const page = textOf(document.body).slice(0, 4000);
      if (GONE.test(page)) throw refusal((page.match(GONE) || [''])[0], task);
      if (NOT_ALLOWED.test(page)) throw refusal((page.match(NOT_ALLOWED) || [''])[0], task);
      if (humanCheckShown()) throw refusal('captcha', task);
      throw new RdError('no_form', 'Reddit\'s submit page showed no title box (' + diag() + ').' + lookYourself(task));
    }
    step('Reddit\'s submit page is open');
    const errorsAtStart = new Set(pageErrors());
    await pause(1200, 2600);

    // the tab: "Text" for words, "Images & Video" for pictures, "Link" for a link (?type= usually opens on it)
    const tabs = postTabs();
    if (kind === 'link') {
      if (tabs.link && tabOff(tabs.link)) throw refusal('This community doesn\'t allow links', task);
      if (tabs.link && !tabSelected(tabs.link)) {
        await humanPress(tabs.link);
        await pause(500, 1000);
        step('Picked the "' + label(tabs.link) + '" tab');
      }
    } else if (kind === 'text') {
      if (tabs.text && tabOff(tabs.text)) throw refusal('This community doesn\'t allow text posts', task);
      if (tabs.text && !tabSelected(tabs.text)) {
        await humanPress(tabs.text);
        await pause(500, 1000);
        step('Picked the "' + label(tabs.text) + '" tab');
      }
    } else {
      if (tabs.images && tabOff(tabs.images)) throw refusal('This community doesn\'t allow images', task);
      // Pressed unless it says it is open already: a file input can sit hidden in another tab.
      if (tabs.images && !tabSelected(tabs.images)) {
        await humanPress(tabs.images);
        await pause(500, 1000);
        step('Picked the "' + label(tabs.images) + '" tab');
      }
    }

    const title = findTitle() || titleBox;
    if (!await typeInto(title, String(task.title))) throw new RdError('no_form', 'The title could not be typed into Reddit\'s submit page.');
    step('Typed the title');

    let bodyInPost = false;
    const body = String(task.body || '');
    if (kind === 'text') {
      if (body.trim()) {
        const typed = await typeWords(body, step);
        if (typed.none) {
          if (tabs.images && !tabs.text) throw refusal('This community doesn\'t allow text posts', task);
          throw new RdError('no_form', 'Reddit\'s submit page showed no box for the text (' + diag() + ').' + lookYourself(task));
        }
        if (!typed.ok) throw new RdError('no_form', 'The text could not be typed into Reddit\'s submit page (' + typed.how + ').');
        step('Typed the text');
      }
    } else if (kind === 'link') {
      const field = await waitFor(() => findUrlField(), 10000, 500);
      if (!field) {
        // no "Link" tab next to the others, and nowhere to put an address: the subreddit takes none
        if (!tabs.link && (tabs.text || tabs.images)) throw refusal('This community doesn\'t allow links', task);
        throw new RdError('no_form', 'Reddit\'s submit page showed no box for the link (' + diag() + ').' + lookYourself(task));
      }
      await pause(400, 900);
      const errorsBefore = new Set(pageErrors());
      if (!await typeInto(field, String(task.link))) throw new RdError('no_form', 'The link could not be typed into Reddit\'s submit page.');
      step('Typed the link');
      // Reddit reads the address (its preview, "already posted" or "links not allowed")
      await pause(2500, 4000);
      const said = pageErrors().filter((t) => !errorsBefore.has(t) && WRONG.test(t));
      if (said.length) {
        const r = refusal(said.join(' '), task);
        if (r.code !== 'reddit_refused') throw r;
      }
    } else {
      const multi = kind === 'gallery';
      const usable = () => pictureInputs().filter((el) => (multi ? el.multiple : true));
      // (a hidden one only when the page has an "Images & Video" tab: it may draw its drop zone late)
      const input = await waitFor(() => usable().find((el) => visible(placeOf(el))) || null, 10000, 500) || (tabs.images ? usable()[0] : null) || null;
      if (!input) {
        if (multi && pictureInputs().length) throw new RdError('gallery_off', whereOf(task) + ' takes one picture at a time on Reddit\'s submit page, not several (' + diag() + ').');
        // no "Images & Video" tab next to "Text", and nowhere to put a picture: the subreddit takes none
        if (!tabs.images && tabs.text) throw refusal('This community doesn\'t allow images', task);
        throw new RdError(multi ? 'gallery_off' : 'no_file_input', 'Reddit\'s submit page showed no place for ' + (multi ? 'several pictures' : 'the picture') + ' in ' + whereOf(task) + ' (' + diag() + ').' + (multi ? '' : lookYourself(task)));
      }
      const files = [];
      for (let i = 0; i < n; i++) files.push(await fileFromWorker(task, i));
      step('Got the ' + (n > 1 ? n + ' pictures' : 'picture') + ' (' + Math.max(1, Math.round(files.reduce((k, f) => k + f.size, 0) / 1024)) + ' KB)');
      const before = previews();
      const errorsBefore = new Set(pageErrors());
      const dt = new DataTransfer();
      for (const f of files) dt.items.add(f);
      input.files = dt.files;
      input.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
      input.dispatchEvent(new Event('change', { bubbles: true, composed: true }));
      step('Added the ' + (n > 1 ? 'pictures' : 'picture'));
      const shown = await waitFor(() => {
        const errs = pageErrors().filter((t) => !errorsBefore.has(t) && WRONG.test(t));
        if (errs.length) return { err: errs.join(' ') };
        return previews() - before >= n ? { ok: true } : null;
      }, 90000, 800);
      if (!shown || !shown.ok) {
        // "galleries are not allowed": one picture may still go (the server sends the first picture next)
        if (multi && shown && shown.err && /galler(y|ies)|(one|single) (image|picture)|multiple (images|pictures)/i.test(shown.err)) {
          throw new RdError('gallery_off', whereOf(task) + ' does not take several pictures in one post (Reddit says: "' + shown.err.slice(0, 160) + '").');
        }
        if (shown && shown.err) {
          const r = refusal(shown.err, task);
          if (!['reddit_refused'].includes(r.code)) throw r;
        }
        throw new RdError('upload_not_shown', 'Reddit did not show the ' + (n > 1 ? n + ' pictures' : 'picture') + (shown && shown.err ? ': ' + shown.err.slice(0, 160) : ' within a minute and a half') + '. Nothing was posted.');
      }
      step('Reddit shows the ' + (n > 1 ? n + ' pictures' : 'picture'));
    }
    // a picture or link post's words in its own "Body text" box when this tab shows one; else the first comment
    if (kind !== 'text' && body.trim() && task.bodyAsComment) {
      const box = composerBox();
      if (box) {
        const typed = await typeWords(body, step);
        if (typed.ok) {
          bodyInPost = true;
          step('Typed the words in the post\'s text');
        } else {
          step('The words go in the first comment (the post\'s text box did not take them)');
          const left = composerBox();
          if (left && left.kind === 'markdown') setValue(left.el, '', null);
          else if (left) clearRich(left.el);
        }
      }
    }

    if (task.flair) await pickFlair(String(task.flair), step);

    if (humanCheckShown()) {
      throw new RdError('needs_you', 'Reddit asks you to prove you are a person (a captcha) before it takes the post. Everything is filled in, in the Reddit tab: solve it and press Post, then mark the post as posted in Studio.');
    }
    // Post stays off while pictures upload, or while something is missing
    const ready = await waitFor(() => {
      const b = postButton();
      if (b && b.on && !uploading()) return { b };
      const errs = pageErrors().filter((t) => !errorsAtStart.has(t) && WRONG.test(t));
      if (errs.length && (!b || !b.on)) return { err: errs.join(' ') };
      return null;
    }, kind === 'text' || kind === 'link' ? 30000 : 120000, 800);
    if (ready && ready.err) {
      const r = refusal(ready.err, task);
      if (r.code !== 'reddit_refused') throw r;
    }
    if (!ready || !ready.b) {
      // Post never turned on: what the page said all along (e.g. "requires post flair") may be why
      const standing = pageErrors().filter((t) => WRONG.test(t));
      if (standing.length) {
        const r = refusal(standing.join(' '), task);
        if (r.code !== 'reddit_refused') throw r;
      }
      throw new RdError('needs_you', 'Reddit\'s Post button did not turn on (' + diag() + ').' + (ready && ready.err ? ' Reddit says: "' + ready.err.slice(0, 160) + '".' : '')
        + ' The post is filled in, in the Reddit tab: fix what it asks for and press Post there, then mark it as posted in Studio.');
    }
    const submit = ready.b.el;
    if (task.dryRun) {
      step('Test run: stopped before pressing Post (nothing was posted)');
      return { ok: true, result: { posted: false, dryRun: true, bodyInPost, steps } };
    }

    const errorsBefore = new Set(pageErrors());
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id, bodyInPost }); } catch (e) { /* the step still reports */ }
    await humanPress(submit);
    step('Pressed Post');

    // Reddit opens the new post (this script may end with the page), or shows why not
    const answer = await waitFor(() => {
      if (/\/comments\/[a-z0-9]+/i.test(location.pathname)) return { posted: location.href };
      if (humanCheckShown()) return { captcha: true };
      const check = postCheck();
      if (check) return { check };
      const fresh = pageErrors().filter((t) => !errorsBefore.has(t) && WRONG.test(t));
      if (fresh.length) return { error: fresh.join(' ') };
      return null;
    }, 45000, 500);
    if (answer && answer.posted) {
      step('Reddit opened the new post');
      return { ok: true, result: { posted: true, bodyInPost, permalink: answer.posted.replace(/^https:\/\/(old|new|sh)\./, 'https://www.').split(/[?#]/)[0], steps } };
    }
    if (answer && answer.error) throw refusal(answer.error, task);
    if (answer && answer.captcha) throw refusal('captcha', task);
    if (answer && answer.check) {
      throw new RdError('needs_you', 'Reddit checked the post before taking it and says: "' + answer.check + '". The post is filled in, in the Reddit tab: change it there and press Post, or close the tab, change the post in Studio and press Retry. If you post it there, mark it as posted in Studio.');
    }
    // no new page and no words: the account's own posts say whether it went
    const found = await alreadyPosted(task, 15 * 60);
    if (found) {
      step('Found the new post among your posts');
      return { ok: true, result: { posted: true, bodyInPost, permalink: found, steps } };
    }
    throw new RdError('unsure', 'Post was pressed but Reddit neither opened the new post nor said why. Look at ' + whereOf(task) + ' before pressing Retry; the tab is left open in Chrome.');
  }

  /** phase "comment": the words as the first comment of the post just made. */
  async function newComment(task, steps) {
    const step = (t) => steps.push(t);
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    const text = String(task.body || '');
    // the post's own box (Reddit's code finds it as "comment-body-header comment-composer-host"), not a reply's
    const host = () => deepAll('comment-body-header comment-composer-host').concat(deepAll('comment-composer-host')).find((h) => !around(h, 'shreddit-comment')) || null;
    const trigger = () => deepAll('[data-testid="trigger-button"], faceplate-textarea-input[placeholder*="conversation" i], faceplate-textarea-input[placeholder*="comment" i], [aria-label*="add a comment" i]')
      .filter((el) => visible(el) && !around(el, 'shreddit-comment')).find((el) => !el.disabled && el.getAttribute('aria-disabled') !== 'true') || null;
    const box = () => {
      const h = host();
      const b = h ? composerBox(h) : null;
      return b && visible(b.el) ? b : null;
    };
    const first = await waitFor(() => box() || trigger() || null, 15000, 500);
    if (!first) {
      if (deepAll('faceplate-textarea-input[data-testid="trigger-button"][disabled], [data-testid="trigger-button"][aria-disabled="true"]').length) {
        throw new RdError('reddit_refused', 'Reddit does not let u/' + userOf(task) + ' comment on the new post (its comment box is turned off: the post may be locked, or the account signed out) (' + diag() + ').');
      }
      throw new RdError('no_form', 'The comment box was not found on the new post (' + diag() + ').');
    }
    if (!box()) {
      const t = trigger();
      await humanPress(t);
      try { ((t.shadowRoot && t.shadowRoot.querySelector('textarea')) || t).focus(); } catch (e) { /* pressed is enough */ }
      step('Opened the comment box');
    }
    const open = await waitFor(() => box(), 12000, 500);
    if (!open) throw new RdError('no_form', 'The comment box did not open on the new post (' + diag() + ').');
    const typed = await typeWords(text, step, host());
    if (!typed.ok) throw new RdError('no_form', 'The words could not be typed into the comment box (' + (typed.how || 'none') + ').');
    step('Typed the words as a comment');
    const h = host();
    const submit = await waitFor(() => {
      const b = deepIn(h, 'button[slot="submit-button"]').find(visible) || deepIn(h, 'button, [role="button"]').filter(visible).find((x) => /^comment$/i.test(label(x)));
      return b && isOn(b) ? b : null;
    }, 8000, 400);
    if (!submit) throw new RdError('no_form', 'The comment\'s Comment button did not turn on (' + diag() + ').');
    // the comment as Reddit shows it: markdown rendered (list numbers, links, stars gone), so its first line's letters
    const firstLine = text.split('\n').map((l) => l.replace(/^\s*(?:[-*+]|\d+[.)]|#{1,6}|>)\s+/, '').replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')).find((l) => key(l)) || text;
    const want = key(firstLine).slice(0, 30);
    const me = userOf(task).toLowerCase();
    // the account's own comments on the page (a new one with the words, or one more than before)
    const mineNow = () => deepAll('shreddit-comment').filter((c) => !me || String(c.getAttribute('author') || '').toLowerCase() === me);
    const mineBefore = mineNow().length;
    const errorsBefore = new Set(pageErrors());
    await humanPress(submit);
    const done = await waitFor(() => {
      const mine = mineNow();
      if (mine.length > mineBefore || mine.some((c) => key(textOf(c)).includes(want))) return { ok: true };
      if (humanCheckShown()) return { captcha: true };
      const fresh = pageErrors().filter((t) => !errorsBefore.has(t) && WRONG.test(t));
      return fresh.length ? { err: fresh.join(' ') } : null;
    }, 25000, 500);
    if (done && done.captcha) throw new RdError('needs_you', 'Reddit asked to prove you are a person before taking the comment: the post itself went out. Add the words as a comment on it yourself.');
    if (!done || !done.ok) throw new RdError('reddit_refused', done && done.err ? 'Reddit did not take the comment: ' + done.err.slice(0, 160) : 'The comment did not show on the post.');
    step('The comment shows on the post');
    return { ok: true, result: { commented: true, steps } };
  }

  // =====================================================================================
  // old.reddit.com: background.js's fallback only (1.4.0's steps)
  // =====================================================================================

  /** old.reddit closed to this account: its "forbidden" page, or its sign-in page instead of the one asked for. */
  function oldClosed() {
    const heads = Array.from(document.querySelectorAll('h1, h2, .error, #classy-error')).map(textOf).concat([document.title]).filter(Boolean);
    const hit = heads.find((h) => /\bforbidden\b|\bblocked\b|whoa there,? pardner/i.test(h));
    if (hit) return 'old.reddit.com answered "' + hit.slice(0, 80) + '"';
    if (/^\/login/.test(location.pathname)) {
      const why = new URLSearchParams(location.search).get('reason');
      return 'old.reddit.com sent the tab to its sign-in page' + (why ? ' (reason ' + why.slice(0, 20) + ')' : '');
    }
    return null;
  }

  const theForm = () => document.querySelector('form#newlink') || document.querySelector('form.submit') || document.querySelector('form[action$="/submit"]');

  /** The form's "text" or "link" tab. */
  function tab(kind) {
    const cls = document.querySelector(kind === 'text' ? '.formtab a.text-button' : '.formtab a.link-button');
    if (cls && visible(cls)) return cls;
    const re = kind === 'text' ? /^(text|text post|self ?post)$/i : /^(link|image|image\/video|link\/image)$/i;
    return Array.from(document.querySelectorAll('.formtab a, .tabmenu a')).filter(visible).find((a) => re.test(textOf(a))) || null;
  }

  const tabOn = (a) => !!a && !!(a.closest('li.selected') || a.classList.contains('selected') || a.getAttribute('aria-selected') === 'true');

  /** A field of the form that is shown (old.reddit hides the other tab's fields). */
  const shownIn = (form, selector) => Array.from(form.querySelectorAll(selector)).find(visible) || null;

  function captchaShown(form) {
    return Array.from((form || document).querySelectorAll('.g-recaptcha, iframe[src*="recaptcha"], iframe[src*="hcaptcha"], .h-captcha, #captcha, .c-captcha, input[name="captcha"], img.capimage')).some(visible);
  }

  /** The picture upload: the url field filled with Reddit's own media address, or a preview, and nothing still uploading. */
  function uploadState(form, urlBefore) {
    const field = form.querySelector('#image-field, .image-upload, .media-upload, #url-field') || form;
    const url = form.querySelector('input[name="url"]');
    const v = url ? String(url.value || '').trim() : '';
    const urlSet = !!v && v !== urlBefore && /^https?:\/\//i.test(v);
    const busy = /(uploading|processing)/i.test(textOf(field)) || !!field.querySelector('.uploading, [aria-busy="true"], progress');
    const err = Array.from(field.querySelectorAll('.error, .media-upload-error, .upload-error')).filter(visible).map(textOf).find(Boolean) || '';
    const preview = !!field.querySelector('img[src^="blob:"], img[src*="redd.it"], img[src^="data:image"], .preview img, .media-preview img');
    return { done: (urlSet || preview) && !busy, err };
  }

  async function oldFlair(form, want, step) {
    const w = key(want);
    const opener = Array.from(form.querySelectorAll('.flairselectbtn, button, a, [role="button"]')).filter(visible)
      .find((el) => el.classList.contains('flairselectbtn') || /^(select flair|choose flair|add flair|flair)$/i.test(textOf(el)));
    if (!opener) {
      step('The form offers no flair to pick ("' + want + '" was not set)');
      return false;
    }
    await humanPress(opener);
    const option = await waitFor(() => Array.from(document.querySelectorAll('.flairselector li, .flairoptionpane li, .flairselector .flairoption, .linkflair-option, [role="option"]'))
      .filter(visible).find((el) => key(textOf(el)) === w) || null, 6000, 400);
    if (!option) {
      step('The flair "' + want + '" was not offered');
      return false;
    }
    await humanPress(option);
    const save = await waitFor(() => Array.from(document.querySelectorAll('.flairselector button, .flairselector input[type="submit"], .flairoptionpane button'))
      .filter(visible).find((el) => /^(save|apply|select|ok)$/i.test(norm(el.textContent || el.value))) || null, 3000, 300);
    if (save) await humanPress(save);
    step('Picked the flair "' + want + '"');
    return true;
  }

  /** Reddit's answer shown on the form after submit (old.reddit shows its errors next to the fields). */
  function formErrors(form) {
    return Array.from(form.querySelectorAll('.error, .field-error')).filter(visible).map(textOf)
      .filter((t) => t && !/^(submitting|sending|loading)/i.test(t));
  }

  async function oldPost(task, steps) {
    const step = (t) => steps.push(t);
    const kind = task.kind === 'image' ? 'image' : task.kind === 'link' ? 'link' : 'text';
    if (task.kind === 'gallery') throw new RdError('bad_task', 'old.reddit.com has no galleries.');
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    await checkAccount(task, step);
    step('On old.reddit.com (www.reddit.com\'s submit page could not be used)');

    const page = textOf(document.querySelector('#noresults, .interstitial, .content') || document.body).slice(0, 3000);
    if (!theForm()) {
      if (GONE.test(page)) throw refusal((page.match(GONE) || [''])[0], task);
      if (NOT_ALLOWED.test(page)) throw refusal((page.match(NOT_ALLOWED) || [''])[0], task);
    }

    if (task.again) {
      const done = await lookFirst(task, step);
      if (done) { done.result.steps = steps; return done; }
    }

    const form = await waitFor(() => theForm(), 10000, 500);
    if (!form) throw new RdError('no_form', 'Reddit\'s submit form did not show (' + diag() + ').');
    step('The submit form is open');
    await pause(1200, 2600);

    // the tab: text, or link (with its picture upload; a link post fills its address)
    const want = tab(kind === 'link' ? 'image' : kind);
    if (!want && kind === 'text' && !shownIn(form, 'textarea[name="text"]') && tab('image')) {
      throw new RdError('text_off', whereOf(task) + ' takes no text posts (old.reddit offers only links and pictures there): set it to picture posts in Studio > Settings, then press Retry.');
    }
    if (!want && kind === 'image' && tab('text') && !form.querySelector('input[type="file"]')) {
      throw new RdError('images_off', whereOf(task) + ' takes no pictures (old.reddit offers only text posts there): set it to text posts in Studio > Settings, then press Retry.');
    }
    if (!want && kind === 'link' && tab('text') && !shownIn(form, 'input[name="url"]')) {
      throw refusal('This community doesn\'t allow links', task);
    }
    if (want && !tabOn(want)) {
      await humanPress(want);
      await pause(500, 1000);
      step('Picked the "' + textOf(want) + '" tab');
    }

    const title = shownIn(form, 'textarea[name="title"], input[name="title"]');
    if (!title) throw new RdError('no_form', 'The title box was not found on Reddit\'s submit form (' + diag() + ').');
    if (!await typeInto(title, String(task.title))) throw new RdError('no_form', 'The title could not be typed into Reddit\'s submit form.');
    step('Typed the title');

    if (kind === 'text') {
      const body = String(task.body || '');
      if (body.trim()) {
        const text = shownIn(form, 'textarea[name="text"]');
        if (!text) throw new RdError('text_off', whereOf(task) + ' shows no text box on old.reddit (it may take links only): set it to picture posts in Studio > Settings, then press Retry.');
        await pause(400, 900);
        if (!await typeInto(text, body)) throw new RdError('no_form', 'The text could not be typed into Reddit\'s submit form.');
        step('Typed the text');
      }
    } else if (kind === 'link') {
      const url = await waitFor(() => shownIn(form, 'input[name="url"]'), 6000, 400);
      if (!url) throw new RdError('no_form', 'The link box was not found on Reddit\'s submit form (' + diag() + ').');
      await pause(400, 900);
      if (!await typeInto(url, String(task.link))) throw new RdError('no_form', 'The link could not be typed into Reddit\'s submit form.');
      step('Typed the link');
    } else {
      const input = form.querySelector('#image-field input[type="file"], .link-fields input[type="file"], input[type="file"]');
      if (!input) throw new RdError('images_off', whereOf(task) + ' shows no picture upload on old.reddit (it may take text posts only): set it to text posts in Studio > Settings, then press Retry.');
      const file = await fileFromWorker(task);
      step('Got the picture (' + Math.max(1, Math.round(file.size / 1024)) + ' KB)');
      const url = form.querySelector('input[name="url"]');
      const urlBefore = url ? String(url.value || '').trim() : '';
      const dt = new DataTransfer();
      dt.items.add(file);
      input.files = dt.files;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      step('Added the picture');
      const up = await waitFor(() => { const s = uploadState(form, urlBefore); return s.done || s.err ? s : null; }, 60000, 700);
      if (!up || !up.done) {
        throw new RdError('upload_not_shown', 'Reddit did not finish taking the picture' + (up && up.err ? ': ' + up.err.slice(0, 160) : ' within a minute') + '. Nothing was posted.');
      }
      step('Reddit took the picture');
    }

    if (task.flair) await oldFlair(form, String(task.flair), step);

    if (captchaShown(form)) {
      throw new RdError('needs_you', 'Reddit asks you to prove you are a person (a captcha) before it takes the post. Everything is filled in, in the Reddit tab: solve it and press submit, then mark the post as posted in Studio.');
    }
    const submit = Array.from(form.querySelectorAll('button[name="submit"], button[type="submit"], input[type="submit"]'))
      .filter((el) => visible(el) && !el.disabled && !el.closest('.flairselector'))
      .find((el) => /^(submit|post|send)$/i.test(norm(el.textContent || el.value))) || null;
    if (!submit) throw new RdError('no_form', 'Reddit\'s submit button was not found (' + diag() + ').');
    if (task.dryRun) {
      step('Test run: stopped before pressing submit (nothing was posted)');
      return { ok: true, result: { posted: false, dryRun: true, steps } };
    }

    const errorsBefore = new Set(formErrors(form));
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    await humanPress(submit);
    step('Pressed submit');

    // Reddit moves to the new post (this script ends with the page), or shows why not
    const answer = await waitFor(() => {
      if (/\/comments\/[a-z0-9]+/i.test(location.pathname)) return { posted: location.href };
      const fresh = formErrors(form).filter((t) => !errorsBefore.has(t));
      if (fresh.length) return { error: fresh.join(' ') };
      if (captchaShown(form)) return { captcha: true };
      return null;
    }, 30000, 500);
    if (answer && answer.posted) {
      step('Reddit opened the new post');
      return { ok: true, result: { posted: true, permalink: answer.posted.replace(/^https:\/\/old\./, 'https://www.').split(/[?#]/)[0], steps } };
    }
    if (answer && answer.error) throw refusal(answer.error, task);
    if (answer && answer.captcha) throw refusal('captcha', task);
    throw new RdError('unsure', 'Submit was pressed but Reddit neither opened the new post nor said why. Look at ' + whereOf(task) + ' before pressing Retry; the tab is left open in Chrome.');
  }

  /** phase "comment" on old.reddit: the words as the first comment of the post just made there. */
  async function oldComment(task, steps) {
    const step = (t) => steps.push(t);
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    const box = await waitFor(() => Array.from(document.querySelectorAll('.commentarea form.usertext textarea[name="text"], .commentarea textarea[name="text"]')).find(visible) || null, 10000, 500);
    if (!box) throw new RdError('no_form', 'The comment box was not found on the new post (' + diag() + ').');
    const form = box.closest('form') || document;
    await pause(800, 1600);
    if (!await typeInto(box, String(task.body || ''))) throw new RdError('no_form', 'The words could not be typed into the comment box.');
    step('Typed the words as a comment');
    const save = Array.from(form.querySelectorAll('button[type="submit"], button.save')).filter((el) => visible(el) && !el.disabled)
      .find((el) => /^(save|comment|submit|post)$/i.test(textOf(el))) || null;
    if (!save) throw new RdError('no_form', 'The comment\'s save button was not found.');
    const want = key(String(task.body || '')).slice(0, 40);
    const before = Array.from(document.querySelectorAll('.commentarea .comment .md')).length;
    await humanPress(save);
    const done = await waitFor(() => {
      const mine = Array.from(document.querySelectorAll('.commentarea .comment .md')).some((md) => key(textOf(md)).includes(want));
      if (mine || document.querySelectorAll('.commentarea .comment .md').length > before) return { ok: true };
      const err = Array.from(form.querySelectorAll('.error')).filter(visible).map(textOf).find(Boolean);
      return err ? { err } : null;
    }, 20000, 500);
    if (!done || !done.ok) throw new RdError('reddit_refused', done && done.err ? 'Reddit did not take the comment: ' + done.err.slice(0, 160) : 'The comment did not show on the post.');
    step('The comment shows on the post');
    return { ok: true, result: { commented: true, steps } };
  }

  async function run(task) {
    const steps = [];
    try {
      if (!task || task.type !== 'reddit_post') throw new RdError('bad_task', 'Unknown step.');
      // background.js's fallback sent the tab to old.reddit.com, and Reddit sent it somewhere else (its sign-in)
      if (task.oldReddit && !isOld()) {
        throw new RdError('old_closed', 'old.reddit.com sent the tab to ' + location.host + location.pathname.slice(0, 40) + ': Reddit has closed old.reddit.com to this account.');
      }
      if (isOld()) {
        const closed = oldClosed();
        if (closed) throw new RdError('old_closed', closed + ': Reddit has closed old.reddit.com to this account.');
        return await (task.phase === 'comment' ? oldComment(task, steps) : oldPost(task, steps));
      }
      return await (task.phase === 'comment' ? newComment(task, steps) : newPost(task, steps));
    } catch (e) {
      const code = e instanceof RdError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: Object.assign({ steps }, (e && e.extra) || {}) };
    }
  }

  globalThis.__axisReddit = {
    v: V,
    run,
    refusal: (t, task) => { const e = refusal(t, task || { subreddit: 'test', username: 'tester' }); return { code: e.code, message: e.message, extra: e.extra }; },
  };
})();
