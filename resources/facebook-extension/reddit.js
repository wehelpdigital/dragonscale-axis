/*
 * DS AXIS Facebook Sharer — the steps inside a Reddit tab (1.4.0), injected by background.js
 * into the page's isolated world like facebook.js, one step per background tab.
 *
 *  reddit_post  a scheduled Studio post to a subreddit (or the account's own profile,
 *               r/u_<name>), on old.reddit.com's submit form (plain HTML, steadier than
 *               the new site's web components):
 *                 1. Chrome must be signed in to Reddit as the account DS AXIS names
 *                    (task.username); another account or none: it stops ("switch accounts
 *                    on reddit.com, then press Retry"), nothing is typed
 *                 2. a post handed out again after a try that never reported (task.again)
 *                    is first looked for among the account's own posts: never twice
 *                 3. the "text" or "link" tab, the title, the text (markdown) or the picture
 *                    (old.reddit's "choose a file" upload; the worker downloaded the file
 *                    from DS AXIS and hands it over in pieces: cmd "file"), the flair when
 *                    asked and the form offers it, then submit
 *                 4. Reddit's own answers told apart: "you are doing that too much" (tried
 *                    again after the minutes it says), the subreddit's rules, a missing
 *                    flair, a captcha (the tab is left open for you: needs_you). When Reddit
 *                    takes the post, old.reddit moves to it; the worker reads its address
 *                    from the tab (this script ends with the page).
 *  phase "comment"  on the new post: a picture post's words as its first comment (old.reddit's
 *               picture posts have no text of their own).
 *  kind "gallery" (1.6.0, 2026-12-14)  several pictures in one post. old.reddit has no galleries,
 *               so this runs on www.reddit.com's own submit page (?type=IMAGE, "Images & Video"):
 *               the account check and the "already posted?" look as above, the title, every
 *               picture through the page's file input at once, then Post once it turns on. That
 *               page is built of web components, so its parts are found inside their shadow roots
 *               by what they are (a file input for images, the title box, the "Post" button), not
 *               by Reddit's names. The words go in the first comment, on the post's old.reddit
 *               page (the worker moves the tab there). If the page cannot be used before anything
 *               is pressed (no_form, gallery_off, upload_not_shown), DS AXIS sends the first
 *               picture on old.reddit next time. Checked on stand-in pages only.
 *
 * It acts like a person: small pauses, the mouse over a button before pressing it, typing a few
 * letters at a time. Only "unsure" means submit may have gone through.
 */
(() => {
  const V = 2;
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
    const at = { bubbles: true, cancelable: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 };
    el.dispatchEvent(new MouseEvent('mouseover', at));
    el.dispatchEvent(new MouseEvent('mousemove', at));
    await pause(150, 400);
    press(el);
  }

  // ---- typing (plain textareas and inputs) ----

  function setValue(el, value) {
    const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    const setter = Object.getOwnPropertyDescriptor(proto, 'value').set;
    setter.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }

  /** A few letters at a time (bigger pieces for a long text, so it does not take minutes), then change. */
  async function typeInto(el, text) {
    el.focus();
    el.dispatchEvent(new FocusEvent('focus'));
    setValue(el, '');
    const g = Array.from(String(text));
    const big = g.length > 400;
    let out = '';
    for (let i = 0; i < g.length;) {
      const n = Math.min(g.length - i, big ? randInt(25, 70) : randInt(1, 5));
      out += g.slice(i, i + n).join('');
      i += n;
      setValue(el, out);
      el.dispatchEvent(new KeyboardEvent('keyup', { bubbles: true, key: out.slice(-1) }));
      await sleep(big ? rand(50, 140) : n * rand(40, 120));
    }
    el.dispatchEvent(new Event('change', { bubbles: true }));
    el.dispatchEvent(new FocusEvent('blur'));
    return el.value === String(text);
  }

  // ---- who is signed in ----

  /** The username old.reddit's header shows ("name (karma)"), or null. */
  function headerUser() {
    const a = document.querySelector('#header-bottom-right .user a, #header-bottom-right span.user > a');
    const n = a ? norm(a.textContent).replace(/^\/?u\//i, '') : '';
    return n && !/^(log ?in|sign ?up|login)/i.test(n) ? n : null;
  }

  const signedOutShown = () => /^\/(login|register)/.test(location.pathname)
    || !!document.querySelector('#header-bottom-right .login-required, form#login_login-main, form.login-form, input[name="passwd"], input[name="password"]');

  /** The signed-in username, '' when signed out, null when it cannot be told. */
  async function signedInAs() {
    const h = headerUser();
    if (h) return h;
    if (signedOutShown()) return '';
    try {
      const r = await fetch('/api/me.json', { credentials: 'include', cache: 'no-store' });
      if (r.ok) {
        const j = await r.json();
        const n = j && j.data && j.data.name;
        return n ? String(n) : '';
      }
    } catch (e) { /* not on Reddit's own pages */ }
    return null;
  }

  async function checkAccount(task, step) {
    const want = String(task.username || '').replace(/^\/?u\//i, '');
    const now = await signedInAs();
    if (now === '') {
      throw new RdError('logged_out', 'Chrome is not signed in to Reddit (it should be u/' + want + '). Sign in to that account on reddit.com in this Chrome, then press Retry on the post.');
    }
    if (now === null) {
      throw new RdError('page_not_loaded', 'Could not tell which Reddit account Chrome is signed in to (' + diag() + ').');
    }
    if (now.toLowerCase() !== want.toLowerCase()) {
      throw new RdError('wrong_account', 'Chrome is signed in to Reddit as u/' + now + ', not u/' + want + ': switch accounts on reddit.com, then press Retry.');
    }
    step('Signed in to Reddit as u/' + now);
  }

  /** Where it is and what it shows, for an error. */
  function diag() {
    const h = Array.from(document.querySelectorAll('h1, h2, .infobar, .error, #noresults')).filter(visible).map(textOf).filter(Boolean)[0] || '';
    return 'page ' + location.host + location.pathname.slice(0, 50) + ', tab ' + document.visibilityState
      + (h ? ', it says "' + h.slice(0, 80) + '"' : '') + (document.querySelector('shreddit-app, faceplate-app') ? ', the new Reddit design' : '');
  }

  // ---- the subreddit's page ----

  const PAGE_GONE = /(there doesn.t seem to be anything here|this community (has been )?banned|has been banned|is a private community|this (community|subreddit) is private|you must be invited|page not found|community not found|quarantined)/i;
  const NOT_ALLOWED = /(you aren.t allowed to post there|you are not allowed to post|only approved (users|members)|only moderators can post|posting is restricted)/i;

  /** The account's recent posts: the address of one with this title in this subreddit (3 days), null, or undefined when unknown. */
  async function alreadyPosted(task) {
    const title = key(task.title);
    const where = sub(task).toLowerCase();
    try {
      const r = await fetch('/user/' + encodeURIComponent(String(task.username || '').replace(/^\/?u\//i, '')) + '/submitted.json?limit=25&sort=new&raw_json=1', { credentials: 'include', cache: 'no-store' });
      if (!r.ok) return undefined;
      const j = await r.json();
      const kids = (j && j.data && j.data.children) || [];
      const since = Date.now() / 1000 - 3 * 86400;
      for (const k of kids) {
        const d = k && k.data;
        if (d && String(d.subreddit || '').toLowerCase() === where && key(d.title) === title && Number(d.created_utc) >= since && d.permalink) {
          return 'https://www.reddit.com' + String(d.permalink);
        }
      }
      return null;
    } catch (e) {
      return undefined;
    }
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
    return new File(pieces, info.name || task.fileName || 'post.jpg', { type: info.mime || task.mime || 'image/jpeg' });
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

  async function pickFlair(form, want, step) {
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

  /** Reddit's words → what to do with them. Nothing was posted when Reddit shows an error. */
  function refusal(text, task) {
    const t = norm(text);
    const m = t.match(/try again in (\d+)\s*(minute|min|second|sec)/i);
    if (/doing that too much|ratelimit|rate limit|try again in \d+/i.test(t)) {
      const minutes = m ? (/^sec/i.test(m[2]) ? 1 : Number(m[1])) : 10;
      return new RdError('rate_limited', 'Reddit says: ' + t.slice(0, 200), { retryMinutes: minutes });
    }
    if (/captcha|care to try these again|prove you.re (a )?human/i.test(t)) {
      return new RdError('needs_you', 'Reddit asks you to prove you are a person (a captcha). The post is filled in, in the Reddit tab: solve it and press submit, then mark the post as posted in Studio.');
    }
    if (/flair/i.test(t)) {
      return new RdError('flair_required', whereOf(task) + ' needs a post flair: set one for it in Studio > Settings, then press Retry. (Reddit says: ' + t.slice(0, 160) + ')');
    }
    if (/(doesn.t|does not|don.t) allow (text|self)|only allows? (links?|images?)|no (text|self) posts/i.test(t)) {
      return new RdError('text_off', whereOf(task) + ' does not take text posts: set it to picture posts in Studio > Settings, then press Retry. (Reddit says: ' + t.slice(0, 160) + ')');
    }
    if (/(doesn.t|does not|don.t) allow (links?|images?|media)|only allows? (text|self)|no (link|image) posts/i.test(t)) {
      return new RdError('images_off', whereOf(task) + ' does not take pictures: set it to text posts in Studio > Settings, then press Retry. (Reddit says: ' + t.slice(0, 160) + ')');
    }
    return new RdError('reddit_refused', 'Reddit did not take the post: ' + t.slice(0, 220));
  }

  async function redditPost(task, steps) {
    const step = (t) => steps.push(t);
    const kind = task.kind === 'image' ? 'image' : 'text';
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    await checkAccount(task, step);

    const page = textOf(document.querySelector('#noresults, .interstitial, .content') || document.body).slice(0, 3000);
    if (!theForm()) {
      if (PAGE_GONE.test(page)) throw new RdError('no_subreddit', whereOf(task) + ' cannot be posted to: Reddit says "' + (page.match(PAGE_GONE) || [''])[0] + '". Check the subreddit\'s name in Studio > Settings.');
      if (NOT_ALLOWED.test(page)) throw new RdError('reddit_refused', 'Reddit does not let u/' + task.username + ' post in ' + whereOf(task) + ': "' + (page.match(NOT_ALLOWED) || [''])[0] + '".');
    }

    if (task.again) {
      // an earlier try never said how it went: it may have posted it, so look first (never twice)
      const found = await alreadyPosted(task);
      if (found === undefined) {
        throw new RdError('unsure', 'An earlier try may have posted this (the extension stopped half-way) and Reddit\'s list of your posts could not be read. Look at ' + whereOf(task) + '; press Retry only if it is not there.');
      }
      if (found) {
        step('It is already in ' + whereOf(task) + ' (an earlier try posted it)');
        return { ok: true, result: { posted: true, already: true, permalink: found, steps } };
      }
      step('Not posted yet: posting it');
    }

    const form = await waitFor(() => theForm(), 10000, 500);
    if (!form) throw new RdError('no_form', 'Reddit\'s submit form did not show (' + diag() + ').');
    step('The submit form is open');
    await pause(1200, 2600);

    // the tab: text, or link (with its picture upload)
    const want = tab(kind);
    if (!want && kind === 'text' && !shownIn(form, 'textarea[name="text"]') && tab('image')) {
      throw new RdError('text_off', whereOf(task) + ' takes no text posts (old.reddit offers only links and pictures there): set it to picture posts in Studio > Settings, then press Retry.');
    }
    if (!want && kind === 'image' && tab('text') && !form.querySelector('input[type="file"]')) {
      throw new RdError('images_off', whereOf(task) + ' takes no pictures (old.reddit offers only text posts there): set it to text posts in Studio > Settings, then press Retry.');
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

    if (task.flair) await pickFlair(form, String(task.flair), step);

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

  /** phase "comment": the words as the first comment of the post just made (old.reddit's picture posts have no text). */
  async function addComment(task, steps) {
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

  // ---- a gallery on www.reddit.com's submit page (1.6.0) ----

  /** Every element matching `selector` in the page and inside every open shadow root under it. */
  function deepAll(selector, root = document, out = []) {
    for (const el of root.querySelectorAll(selector)) out.push(el);
    for (const el of root.querySelectorAll('*')) {
      if (el.shadowRoot) deepAll(selector, el.shadowRoot, out);
    }
    return out;
  }

  const galleryCount = (task) => (Array.isArray(task.media) ? task.media.length : 0);

  /** The pictures' previews on the page (the file's own blob: picture, or Reddit's copy once uploaded). */
  const previews = () => deepAll('img[src^="blob:"], img[src^="data:image"], img[src*="preview.redd.it"], img[src*="i.redd.it"]').filter(visible).length;

  /** What Reddit says is wrong (an alert, a field's error), on its own page. */
  function pageErrors() {
    return deepAll('[role="alert"], .error, [slot="error"], faceplate-form-helper-text[aria-invalid="true"], [aria-live="assertive"]')
      .filter(visible).map(textOf).filter((t) => t && t.length < 400 && !/^(submitting|posting|loading|uploading)/i.test(t));
  }

  /** The Post button, once it is on. */
  const postButton = () => deepAll('button, [role="button"]').filter(visible)
    .find((el) => /^post$/i.test(textOf(el)) && !el.disabled && el.getAttribute('aria-disabled') !== 'true') || null;

  async function redditGallery(task, steps) {
    const step = (t) => steps.push(t);
    const n = galleryCount(task);
    await waitFor(() => document.readyState !== 'loading' && document.body, 10000, 300);
    if (n < 2) throw new RdError('bad_task', 'A gallery needs at least two pictures.');
    await checkAccount(task, step);
    const page = textOf(document.body).slice(0, 3000);
    if (PAGE_GONE.test(page)) throw new RdError('no_subreddit', whereOf(task) + ' cannot be posted to: Reddit says "' + (page.match(PAGE_GONE) || [''])[0] + '". Check the subreddit\'s name in Studio > Settings.');

    if (task.again) {
      const found = await alreadyPosted(task);
      if (found === undefined) {
        throw new RdError('unsure', 'An earlier try may have posted this (the extension stopped half-way) and Reddit\'s list of your posts could not be read. Look at ' + whereOf(task) + '; press Retry only if it is not there.');
      }
      if (found) {
        step('It is already in ' + whereOf(task) + ' (an earlier try posted it)');
        return { ok: true, result: { posted: true, already: true, permalink: found, steps } };
      }
      step('Not posted yet: posting it');
    }

    const titleBox = await waitFor(() => deepAll('textarea[name="title"], input[name="title"]').find(visible) || null, 20000, 600);
    if (!titleBox) throw new RdError('no_form', 'Reddit\'s submit page showed no title box (' + diag() + ').');
    step('Reddit\'s submit page is open');
    await pause(1200, 2600);

    // the "Images & Video" tab (?type=IMAGE usually opens on it). Pressed unless it says it is
    // already open: a file input can sit hidden in another tab (the text editor's inline picture).
    const tabEl = deepAll('button, a, [role="tab"]').filter(visible).find((el) => /^images?(\s*(&|and)\s*videos?)?$/i.test(textOf(el)));
    if (tabEl && tabEl.getAttribute('aria-selected') !== 'true') {
      await humanPress(tabEl);
      step('Picked the "' + textOf(tabEl) + '" tab');
    }
    // Only an input that takes several files is the gallery's (the text editor's picture button
    // takes one; pictures put there would land in the body). None: gallery_off, and DS AXIS sends
    // the first picture as a picture post instead.
    const inputs = () => deepAll('input[type="file"]').filter((el) => !el.disabled && el.multiple && /image|^$/i.test(el.getAttribute('accept') || ''));
    // file inputs are hidden themselves, so what counts is whether the place around one shows
    const around = (el) => el.parentElement || (el.getRootNode() && el.getRootNode().host) || null;
    const inputNow = () => inputs().find((el) => visible(around(el))) || null;
    const input = await waitFor(() => inputNow(), 10000, 500) || inputs()[0] || null;
    if (!input) throw new RdError('gallery_off', whereOf(task) + ' shows no place for several pictures on Reddit\'s submit page (' + diag() + ').');

    if (!await typeInto(titleBox, String(task.title))) throw new RdError('no_form', 'The title could not be typed into Reddit\'s submit page.');
    step('Typed the title');

    const files = [];
    for (let i = 0; i < n; i++) files.push(await fileFromWorker(task, i));
    step('Got the ' + n + ' pictures (' + Math.max(1, Math.round(files.reduce((k, f) => k + f.size, 0) / 1024)) + ' KB)');
    const before = previews();
    const dt = new DataTransfer();
    for (const f of files) dt.items.add(f);
    input.files = dt.files;
    input.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
    input.dispatchEvent(new Event('change', { bubbles: true, composed: true }));
    step('Added the pictures');
    const shown = await waitFor(() => {
      const errs = pageErrors();
      if (errs.length) return { err: errs.join(' ') };
      return previews() - before >= n ? { ok: true } : null;
    }, 90000, 800);
    if (!shown || !shown.ok) {
      throw new RdError('upload_not_shown', 'Reddit did not show the ' + n + ' pictures' + (shown && shown.err ? ': ' + shown.err.slice(0, 160) : ' within a minute and a half') + '. Nothing was posted.');
    }
    step('Reddit shows the ' + n + ' pictures');
    if (task.flair) step('The flair "' + task.flair + '" is not picked on Reddit\'s own submit page');

    if (captchaShown(document)) {
      throw new RdError('needs_you', 'Reddit asks you to prove you are a person (a captcha) before it takes the post. Everything is filled in, in the Reddit tab: solve it and press Post, then mark the post as posted in Studio.');
    }
    // Post stays off while the pictures upload
    const submit = await waitFor(() => postButton(), 120000, 1000);
    if (!submit) {
      throw new RdError('needs_you', 'Reddit\'s Post button did not turn on in 2 minutes (' + diag() + '). The post is filled in, in the Reddit tab: press Post there, then mark it as posted in Studio.');
    }
    if (task.dryRun) {
      step('Test run: stopped before pressing Post (nothing was posted)');
      return { ok: true, result: { posted: false, dryRun: true, steps } };
    }
    const errorsBefore = new Set(pageErrors());
    await pause(1200, 2600);
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    await humanPress(submit);
    step('Pressed Post');

    const answer = await waitFor(() => {
      if (/\/comments\/[a-z0-9]+/i.test(location.pathname)) return { posted: location.href };
      const fresh = pageErrors().filter((t) => !errorsBefore.has(t));
      if (fresh.length) return { error: fresh.join(' ') };
      if (captchaShown(document)) return { captcha: true };
      return null;
    }, 45000, 500);
    if (answer && answer.posted) {
      step('Reddit opened the new post');
      return { ok: true, result: { posted: true, permalink: answer.posted.replace(/^https:\/\/(old|new)\./, 'https://www.').split(/[?#]/)[0], steps } };
    }
    if (answer && answer.error) throw refusal(answer.error, task);
    if (answer && answer.captcha) throw refusal('captcha', task);
    throw new RdError('unsure', 'Post was pressed but Reddit neither opened the new post nor said why. Look at ' + whereOf(task) + ' before pressing Retry; the tab is left open in Chrome.');
  }

  async function run(task) {
    const steps = [];
    try {
      if (!task || task.type !== 'reddit_post') throw new RdError('bad_task', 'Unknown step.');
      return await (task.phase === 'comment' ? addComment(task, steps) : task.kind === 'gallery' ? redditGallery(task, steps) : redditPost(task, steps));
    } catch (e) {
      const code = e instanceof RdError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: Object.assign({ steps }, (e && e.extra) || {}) };
    }
  }

  globalThis.__axisReddit = { v: V, run, refusal: (t) => { const e = refusal(t, { subreddit: 'test' }); return { code: e.code, message: e.message, extra: e.extra }; } };
})();
