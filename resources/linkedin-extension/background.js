/*
 * DS AXIS LinkedIn Assistant — the worker.
 *
 * Every minute (chrome.alarms) it asks DS AXIS for the next step
 * (POST {server}/api/linkedin/v1/next). DS AXIS decides everything: what to do,
 * when, and how long to wait between steps (your limits and active hours are
 * kept there). When there is a step, this worker runs it inside a signed-in
 * linkedin.com tab (linkedin.js, injected into the page's isolated world, calls
 * LinkedIn's own web API with your session) and reports how it went
 * (POST /report). A report that cannot be delivered is kept in an outbox and
 * sent again first next time, so a step is never done twice for want of a report.
 *
 * 1.8.0: the LinkedIn flows' steps view_profile and follow (on the person's profile page, in the
 * extension's own tab), like_post, a flow's message (kind "flow"), and read_my_stats (my follower
 * and connection counts, once a day, for Studio > Page growth).
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const TICK = 'axis-tick';
const SOON = 'axis-soon';
const TASK_TIMEOUT_MS = 4 * 60 * 1000;
const LOG_SIZE = 40;

// ---------------------------------------------------------------------------
// Settings and log (chrome.storage.local)
// ---------------------------------------------------------------------------

async function getState() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'enabled', 'log', 'outbox', 'workerTabId', 'running', 'last', 'learnedComment']);
  return {
    serverUrl: (s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '').replace(/\/+$/, ''),
    token: s.token || '',
    enabled: s.enabled !== false && !!s.token,
    log: Array.isArray(s.log) ? s.log : [],
    outbox: Array.isArray(s.outbox) ? s.outbox : [],
    workerTabId: s.workerTabId || null,
    running: s.running || 0,
    last: s.last || null,
    // how LinkedIn's own comment box posts, learned from the admin's own comment (observe.js)
    learnedComment: s.learnedComment || null,
  };
}

/** A sample from observe.js, checked before it is kept: only LinkedIn's own API, a JSON body with the words and post id marked. */
function usableSample(x) {
  if (!x || typeof x !== 'object' || typeof x.path !== 'string' || typeof x.body !== 'string') return null;
  if (!x.path.startsWith('/') || x.path.startsWith('//') || x.path.length > 600 || x.body.length > 20000) return null;
  if (x.body.indexOf('{{TEXT}}') === -1 || x.body.indexOf('{{THREAD}}') === -1) return null;
  // 1.4.1 on: the path is from the site's root (LinkedIn may post comments outside /voyager/api)
  try { JSON.parse(x.body); } catch (e) { return null; }
  const headers = {};
  if (x.headers && typeof x.headers === 'object') {
    for (const [k, v] of Object.entries(x.headers)) {
      if (typeof v === 'string' && /^[a-z0-9-]{1,60}$/.test(k) && !/^(csrf-token|cookie|authorization|content-length|host|origin|referer)$/.test(k) && v.length < 2000) headers[k] = v;
    }
  }
  return { path: x.path, root: true, headers, body: x.body, threadKind: String(x.threadKind || ''), threadKey: String(x.threadKey || ''), at: Date.now() };
}

/** What observe.js saw of a comment posted by hand, as DS AXIS shows it (the words are never in it). */
function usableSeen(x) {
  if (!x || typeof x !== 'object' || typeof x.path !== 'string') return null;
  const str = (v, n) => String(v == null ? '' : v).slice(0, n);
  return { path: str(x.path, 400), method: str(x.method, 8), status: Number(x.status) || 0, contentType: str(x.contentType, 120),
    headerNames: Array.isArray(x.headerNames) ? x.headerNames.slice(0, 30).map((h) => str(h, 60)) : [], body: str(x.body, 4000),
    typed: !!x.typed, copied: !!x.copied, page: str(x.page, 200), at: Number(x.at) || Date.now() };
}

async function addLog(kind, text) {
  const { log } = await getState();
  log.unshift({ at: Date.now(), kind, text: String(text).slice(0, 300) });
  await chrome.storage.local.set({ log: log.slice(0, LOG_SIZE), last: { at: Date.now(), kind, text: String(text).slice(0, 300) } });
}

// ---------------------------------------------------------------------------
// DS AXIS
// ---------------------------------------------------------------------------

async function axis(state, method, path, body) {
  if (!state.serverUrl || !state.token) {
    throw new Error('Not connected to DS AXIS yet. Open the extension and press Connect.');
  }
  const res = await fetch(state.serverUrl + '/api/linkedin/v1' + path, {
    method,
    headers: { 'Authorization': 'Bearer ' + state.token, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Agent-Version': VERSION },
    body: body ? JSON.stringify(body) : undefined,
    cache: 'no-store',
  });
  let json = null;
  try { json = await res.json(); } catch (e) { json = null; }
  if (!res.ok || !json || json.success === false) {
    const message = (json && json.error && json.error.message) || ('DS AXIS answered ' + res.status);
    const err = new Error(message);
    err.status = res.status;
    err.code = json && json.error && json.error.code;
    throw err;
  }
  return json.data;
}

async function flushOutbox(state) {
  const pending = state.outbox.slice();
  const left = [];
  let wait = null;
  for (const report of pending) {
    try {
      const data = await axis(state, 'POST', '/report', report);
      wait = data && typeof data.wait === 'number' ? data.wait : wait;
    } catch (e) {
      // 404: DS AXIS no longer knows the step (deleted); anything else is kept for later.
      if (e.status !== 404 && (report.tries || 0) < 50) {
        left.push(Object.assign({}, report, { tries: (report.tries || 0) + 1 }));
      }
    }
  }
  await chrome.storage.local.set({ outbox: left });
  return { wait, left: left.length };
}

// ---------------------------------------------------------------------------
// The LinkedIn tab
// ---------------------------------------------------------------------------

async function tabAlive(id) {
  if (!id) return null;
  try {
    const tab = await chrome.tabs.get(id);
    return tab && tab.url && tab.url.startsWith('https://www.linkedin.com/') ? tab : null;
  } catch (e) {
    return null;
  }
}

/** A signed-in linkedin.com tab to work in: ours if it is still open, else any LinkedIn tab, else a new pinned one in the background. */
async function linkedinTab(state, needOwnTab) {
  let tab = await tabAlive(state.workerTabId);
  if (!tab && !needOwnTab) {
    const tabs = await chrome.tabs.query({ url: 'https://www.linkedin.com/*' });
    tab = tabs.find((t) => t.status === 'complete' && !t.discarded) || null;
  }
  if (!tab) {
    tab = await chrome.tabs.create({ url: 'https://www.linkedin.com/feed/', active: false, pinned: true });
    await chrome.storage.local.set({ workerTabId: tab.id });
    await waitForLoad(tab.id);
  }
  if (tab.discarded) {
    await chrome.tabs.reload(tab.id);
    await waitForLoad(tab.id);
  }
  return tab;
}

function waitForLoad(tabId, timeoutMs = 45000) {
  return new Promise((resolve) => {
    let done = false;
    const finish = () => { if (!done) { done = true; chrome.tabs.onUpdated.removeListener(listener); resolve(); } };
    const listener = (id, info) => { if (id === tabId && info.status === 'complete') finish(); };
    chrome.tabs.onUpdated.addListener(listener);
    chrome.tabs.get(tabId).then((t) => { if (t && t.status === 'complete') finish(); }).catch(finish);
    setTimeout(finish, timeoutMs);
  });
}

/**
 * Opens an address in our own LinkedIn tab (for steps that read a page) and
 * waits until the tab really shows it: "complete" alone can still be the page
 * it was on before, when the new one has not started loading yet.
 */
async function openInWorker(state, url, accept) {
  const tab = await linkedinTab(state, true);
  await chrome.storage.local.set({ workerTabId: tab.id });
  const want = url.split(/[?#]/)[0];
  const before = String(tab.url || '');
  // accept(address, addressBefore): for pages LinkedIn may redirect (a profile opened by its member id)
  const shows = accept || ((u) => u.split(/[?#]/)[0].startsWith(want));
  for (let attempt = 0; attempt < 2; attempt++) {
    // 1.7.1: "complete" counts only after this navigation has STARTED. When the tab already
    // shows the address (the feed, read again; or a new tab just opened on the feed),
    // "complete" is still the OLD page for a moment. A step injected there was lost when
    // the new page replaced it: "The LinkedIn tab did not answer." (Read my LinkedIn feed).
    let started = false;
    const listener = (id, info) => { if (id === tab.id && info.status === 'loading') started = true; };
    chrome.tabs.onUpdated.addListener(listener);
    try {
      await chrome.tabs.update(tab.id, { url });
      for (let i = 0; i < 60; i++) {
        await new Promise((r) => setTimeout(r, 500));
        const t = await chrome.tabs.get(tab.id).catch(() => null);
        if (t && t.status === 'complete' && (started || !before) && shows(String(t.url || ''), before)) {
          // LinkedIn draws its pages after "load"; give it a moment, like a person would.
          await new Promise((r) => setTimeout(r, 2500 + Math.random() * 2500));
          return tab;
        }
      }
    } finally {
      chrome.tabs.onUpdated.removeListener(listener);
    }
  }
  await waitForLoad(tab.id);
  await new Promise((r) => setTimeout(r, 2500));
  return tab;
}

/**
 * Steps that only READ LinkedIn: when the page is replaced while one runs (LinkedIn reloads
 * itself, Chrome wakes a sleeping tab), it is safe to run it again once in the new page.
 * Steps that write (invite, message, comment, reply, withdraw) are never run twice.
 */
const READ_STEPS = new Set(['whoami', 'search', 'read_feed', 'check_connections', 'read_contacts', 'check_replies', 'sync_posts', 'fetch_comments', 'fetch_profile_posts', 'engage_replies',
  // 1.8.0 (LinkedIn flows)
  'view_profile', 'read_my_stats']);

/**
 * Chrome gives a tab a NEW id when it puts it to sleep (discards it); chrome.tabs.onReplaced names
 * the new one (no onRemoved). Kept here so a step, and the worker tab, follow their tab.
 */
const replacedTabs = new Map();
function currentTabId(id) {
  for (let n = 0; n < 5 && replacedTabs.has(id); n++) id = replacedTabs.get(id);
  return id;
}

/** Where the tab was when a step got no answer, in words, for the message DS AXIS shows. */
async function tabStory(tabId) {
  // The tab may still be on its way to the page that replaced the step's (a security check, the
  // sign-in page): a few seconds to get there, so the message names it and not the page it left.
  await waitForLoad(tabId, 8000);
  const t = await chrome.tabs.get(tabId).catch(() => null);
  if (!t) return ' (the tab was closed while the step ran)';
  const shown = String((t.status !== 'complete' && t.pendingUrl) || t.url || '');
  let path = '';
  try { path = new URL(shown).pathname; } catch (e) { path = shown || '?'; }
  const bits = ['it showed ' + (path || 'nothing')];
  if (/^\/(checkpoint|login|uas|authwall)/.test(path)) bits.push('LinkedIn asked to sign in or for a security check: open LinkedIn in Chrome and finish it');
  if (t.status !== 'complete') bits.push('still loading');
  if (t.discarded) bits.push('Chrome had put the tab to sleep');
  return ' (' + bits.join('; ') + '. The page was probably replaced or reloaded while the step ran)';
}

async function runInTab(tabId, task, retried) {
  let injection = null;
  try {
    await chrome.scripting.executeScript({ target: { tabId }, files: ['linkedin.js'] });
    [injection] = await chrome.scripting.executeScript({
      target: { tabId },
      func: (t) => (globalThis.__axisLinkedin
        ? globalThis.__axisLinkedin.run(t)
        : { ok: false, error: { code: 'not_loaded', message: 'The extension\'s LinkedIn helper was not in the page (the page changed between two steps).' } }),
      args: [task],
    });
  } catch (e) {
    // "Frame with ID 0 was removed", "The frame was removed", "No tab with id": the page went away under the step.
    const message = String((e && e.message) || e);
    if (retried || !READ_STEPS.has(task.type) || !/frame|document|removed|navigat|context/i.test(message)) throw e;
  }
  const answer = injection ? injection.result : null;
  if (answer && typeof answer === 'object' && !(answer.error && answer.error.code === 'not_loaded' && !retried && READ_STEPS.has(task.type))) return answer;
  // the tab itself, under its new id when Chrome put it to sleep meanwhile (onReplaced may come a moment later)
  let now = currentTabId(tabId);
  let t = await chrome.tabs.get(now).catch(() => null);
  if (!t) {
    await new Promise((r) => setTimeout(r, 500));
    now = currentTabId(tabId);
    t = await chrome.tabs.get(now).catch(() => null);
  }
  if (!retried && READ_STEPS.has(task.type) && t && String(t.url || '').startsWith('https://www.linkedin.com/')) {
    // the page was replaced while the step ran: once more, in the page that is there now
    if (t.discarded) await chrome.tabs.reload(now).catch(() => {});
    await waitForLoad(now);
    await new Promise((r) => setTimeout(r, 3000 + Math.random() * 2000));
    return runInTab(now, task, true);
  }
  if (answer && typeof answer === 'object') return answer;
  const story = await tabStory(now);
  if (UNSURE_WRITES.has(task.type)) {
    // The page went away while a message / comment / answer was being sent: its request may already have
    // reached LinkedIn (seen in tests). DS AXIS never sends a write_unknown again, so nobody gets it twice.
    return { ok: false, error: { code: 'write_unknown', message: 'The LinkedIn page changed while this was being sent, so it may or may not have gone out' + story + '. It will not be sent again: check on LinkedIn.' } };
  }
  return { ok: false, error: { code: 'no_answer', message: 'The LinkedIn tab did not answer' + story + '.' } };
}

/** Writes that DS AXIS must never repeat when their answer is lost (LinkedinResults treats write_unknown as "may have gone out"). */
const UNSURE_WRITES = new Set(['message', 'reply_comment', 'comment_post', 'engage_reply', 'follow', 'like_post']);

/**
 * Closes the extension's own LinkedIn tab (never one of the admin's): after a
 * comment, the post's page it opened goes away. A moment first, so LinkedIn's
 * page finishes what it was sending. The next step that needs it opens it again.
 */
async function closeWorkerTab(tabId) {
  if (!tabId) return;
  await new Promise((r) => setTimeout(r, 2000));
  tabId = currentTabId(tabId);
  const { workerTabId } = await getState();
  if (workerTabId !== tabId) return;
  try { await chrome.tabs.remove(tabId); } catch (e) { /* already closed */ }
  await chrome.storage.local.remove('workerTabId');
}

/** After LinkedIn answers "too many requests" to a connect request, the next ones start on the person's profile page for this long. */
const PAGE_INVITES_MS = 12 * 60 * 60 * 1000;

/** A person's profile page: /in/<their public id>/ when known; an /in/<member id>/ address is redirected by LinkedIn. */
function profilePage(p) {
  const fromUrl = (String(p.profileUrl || '').match(/\/in\/([^/?#]+)/) || [])[1];
  let pub = String(p.publicId || '').trim();
  if (!pub && fromUrl) { try { pub = decodeURIComponent(fromUrl); } catch (e) { pub = ''; } }
  const url = 'https://www.linkedin.com/in/' + encodeURIComponent(pub || String(p.profileId || '')) + '/';
  const accept = (u, before) => {
    let path = '';
    try { path = decodeURIComponent(new URL(u).pathname).toLowerCase(); } catch (e) { return false; }
    if (!path.startsWith('/in/')) return false;
    return (pub && path.startsWith('/in/' + pub.toLowerCase())) || u.split(/[?#]/)[0] !== before.split(/[?#]/)[0];
  };
  return { url, accept };
}

/**
 * A connect request, two ways. First LinkedIn's own request (in any LinkedIn tab). When LinkedIn
 * answers that with "too many requests", the second way, as the admin does it by hand: the person's
 * profile is opened in the extension's own tab, LinkedIn's Connect button is pressed there ("Send
 * without a note" when its box asks), and the tab is closed afterwards (runTask closes it).
 * For the next 12 hours connect requests start with the second way; when a profile page cannot be
 * used (its buttons did not show), the first way is tried. Only when both are refused does DS AXIS
 * hear "too many requests", and rest.
 */
async function inviteTask(state, task, onTab, isOver) {
  const { inviteViaPageUntil } = await chrome.storage.local.get('inviteViaPageUntil');
  const pageFirst = inviteViaPageUntil > Date.now();
  const problems = [];
  let limited = false;
  for (const way of pageFirst ? ['page', 'request'] : ['request', 'page']) {
    if (isOver()) break;
    if (way === 'request') {
      const tab = await linkedinTab(state, false);
      const answer = await runInTab(tab.id, task);
      if (answer && !answer.ok && answer.error && answer.error.code === 'rate_limited') {
        limited = true;
        problems.push(answer.error.message);
        await chrome.storage.local.set({ inviteViaPageUntil: Date.now() + PAGE_INVITES_MS });
        await new Promise((r) => setTimeout(r, 3000 + Math.random() * 4000));
        continue;
      }
      // LinkedIn takes its request again: back to it first
      if (answer && answer.ok && pageFirst) await chrome.storage.local.remove('inviteViaPageUntil');
      return answer;
    }
    const page = profilePage(task.payload || {});
    const tab = await openInWorker(state, page.url, page.accept);
    onTab(tab.id);
    if (isOver()) break;
    const pageTask = Object.assign({}, task, { type: 'invite_page' });
    let answer = null;
    for (let attempt = 0; attempt < 2 && !answer; attempt++) {
      try {
        answer = await runInTab(tab.id, pageTask);
        // LinkedIn's page moved on (to its own invite page) while the step ran: Chrome then gives no
        // answer (no error), which runInTab reports as no_answer / not_loaded since 1.7.1. Once more, there.
        if (attempt === 0 && answer && answer.error && ['no_answer', 'not_loaded'].includes(answer.error.code)) {
          answer = null;
          await waitForLoad(tab.id);
          await new Promise((r) => setTimeout(r, 2500));
        }
      } catch (e) {
        // LinkedIn's page moved on (to its own invite page) while the step ran: once more, there
        await waitForLoad(tab.id);
        await new Promise((r) => setTimeout(r, 2500));
      }
    }
    if (answer && !(answer.error && answer.error.code === 'page_unusable')) return answer;
    problems.push('From their profile page: ' + (answer && answer.error ? answer.error.message : 'the page did not answer') + '.');
  }
  return { ok: false, error: { code: limited ? 'rate_limited' : 'page_unusable', message: problems.join(' ') } };
}

/** "urn:li:comment:(activity:1,2)" -> "urn:li:fsd_comment:(2,urn:li:activity:1)" (how LinkedIn's notification links name a comment). */
function dashComment(urn) {
  const m = String(urn || '').match(/comment:\((?:urn:li:)?(activity|ugcPost|share):(\d+),(\d+)\)/);
  return m ? 'urn:li:fsd_comment:(' + m[3] + ',urn:li:' + m[1] + ':' + m[2] + ')' : null;
}

/**
 * A post's own page, opened at my comment (and at one reply under it) the way LinkedIn's
 * notifications link to it: LinkedIn then shows that comment, and that reply, first.
 */
function postPage(p, replyUrn) {
  const q = [];
  const add = (key, urn) => {
    const dash = dashComment(urn);
    if (!dash) return;
    q.push(key + 'Urn=' + encodeURIComponent(String(urn)));
    q.push('dash' + key.charAt(0).toUpperCase() + key.slice(1) + 'Urn=' + encodeURIComponent(dash));
  };
  add('comment', p.myCommentUrn);
  if (q.length) add('reply', replyUrn);
  return 'https://www.linkedin.com/feed/update/' + p.activityUrn + '/' + (q.length ? '?' + q.join('&') : '');
}

/**
 * The replies under my comment on someone's post (Engage). First LinkedIn's comments API, in any
 * LinkedIn tab; when that cannot be read, or does not show my comment, the post's own page is
 * opened in the extension's own tab and read there (runTask closes the tab afterwards).
 */
async function engageRepliesTask(state, task, onTab, isOver) {
  const first = await runInTab((await linkedinTab(state, false)).id, task);
  if (!(first && !first.ok && first.error && first.error.code === 'api_unreadable') || isOver()) return first;
  const tab = await openInWorker(state, postPage(task.payload || {}));
  onTab(tab.id);
  if (isOver()) return { ok: false, error: { code: 'timeout', message: 'The step took too long.' } };
  const answer = await runInTab(tab.id, Object.assign({}, task, { payload: Object.assign({}, task.payload, { fromPage: true }) }));
  if (answer && !answer.ok && answer.error) answer.error.message = 'From the post page: ' + answer.error.message + ' (LinkedIn’s comments API first: ' + first.error.message + ')';
  return answer;
}

/**
 * My own follower and connection counts (1.8.0, once a day, for Studio > Page growth): LinkedIn's
 * API first, in any LinkedIn tab; when that gives no counts, my own profile page is opened in the
 * extension's own tab and read there (runTask closes the tab afterwards).
 */
async function myStatsTask(state, task, onTab, isOver) {
  const first = await runInTab((await linkedinTab(state, false)).id, task);
  if (!(first && !first.ok && first.error && first.error.code === 'api_unreadable') || isOver()) return first;
  const p = task.payload || {};
  if (!p.mePublicId && !p.me) return { ok: false, error: { code: 'stats_unreadable', message: first.error.message + '; your profile address is not known yet.' } };
  const page = profilePage({ publicId: p.mePublicId, profileId: p.me });
  const tab = await openInWorker(state, page.url, page.accept);
  onTab(tab.id);
  if (isOver()) return { ok: false, error: { code: 'timeout', message: 'The step took too long.' } };
  const answer = await runInTab(tab.id, Object.assign({}, task, { payload: Object.assign({}, p, { fromPage: true }) }));
  if (answer && !answer.ok && answer.error) answer.error.message = 'From your profile page: ' + answer.error.message + ' (LinkedIn’s API first: ' + first.error.message + ')';
  return answer;
}

/** Runs one step from DS AXIS; always answers {ok, result, error}. */
async function runTask(state, task) {
  const timeout = new Promise((resolve) => setTimeout(() => resolve({ ok: false, error: { code: 'timeout', message: 'The step took too long.' } }), TASK_TIMEOUT_MS));
  // The tab a comment, an answer to a reply, a post read for its replies or a connect request from a profile page
  // opened, closed once the step is over (done, refused or timed out).
  let closeAfter = null;
  let over = false;
  const work = (async () => {
    try {
      let tab;
      if (task.type === 'invite') {
        const answer = await inviteTask(state, task, (id) => { closeAfter = id; if (over) closeWorkerTab(id); }, () => over);
        return answer && typeof answer === 'object' ? answer : { ok: false, error: { code: 'no_answer', message: 'The LinkedIn tab did not answer.' } };
      }
      if (task.type === 'engage_replies' && /^urn:li:activity:\d+$/.test(String(task.payload && task.payload.activityUrn))) {
        const answer = await engageRepliesTask(state, task, (id) => { closeAfter = id; if (over) closeWorkerTab(id); }, () => over);
        return answer && typeof answer === 'object' ? answer : { ok: false, error: { code: 'no_answer', message: 'The LinkedIn tab did not answer.' } };
      }
      if (task.type === 'read_my_stats') {
        const answer = await myStatsTask(state, task, (id) => { closeAfter = id; if (over) closeWorkerTab(id); }, () => over);
        return answer && typeof answer === 'object' ? answer : { ok: false, error: { code: 'no_answer', message: 'The LinkedIn tab did not answer.' } };
      }
      if (task.type === 'view_profile' || task.type === 'follow') {
        // 1.8.0 (LinkedIn flows): their profile page, in the extension's own tab, closed afterwards.
        const page = profilePage(task.payload || {});
        tab = await openInWorker(state, page.url, page.accept);
        closeAfter = tab.id;
        // the step already timed out while the page was opening: nothing more happens in it
        if (over) { closeWorkerTab(closeAfter); return { ok: false, error: { code: 'timeout', message: 'The step took too long.' } }; }
      } else if (task.type === 'search') {
        // Read the search page itself (LinkedIn's own page, in our pinned tab).
        tab = await openInWorker(state, searchPageUrl(task.payload.url, task.payload.page));
      } else if (task.type === 'read_feed') {
        // My home feed, as LinkedIn draws it.
        tab = await openInWorker(state, 'https://www.linkedin.com/feed/');
      } else if (task.type === 'comment_post' && /^urn:li:activity:\d+$/.test(String(task.payload && task.payload.activityUrn))) {
        // The post's own page: the comment is typed into LinkedIn's own comment box, as a person would.
        tab = await openInWorker(state, 'https://www.linkedin.com/feed/update/' + task.payload.activityUrn + '/');
        closeAfter = tab.id;
        // the step already timed out while the page was opening: nothing more happens in it
        if (over) { closeWorkerTab(closeAfter); return { ok: false, error: { code: 'timeout', message: 'The step took too long.' } }; }
      } else if (task.type === 'engage_reply' && /^urn:li:activity:\d+$/.test(String(task.payload && task.payload.activityUrn))) {
        // The post's own page, opened at their reply under my comment: liked and answered there, as a person would.
        tab = await openInWorker(state, postPage(task.payload, task.payload.replyUrn));
        closeAfter = tab.id;
        // the step already timed out while the page was opening: nothing more happens in it
        if (over) { closeWorkerTab(closeAfter); return { ok: false, error: { code: 'timeout', message: 'The step took too long.' } }; }
      } else {
        tab = await linkedinTab(state, false);
      }
      if (task.type === 'comment_post' && state.learnedComment) task = Object.assign({}, task, { learned: state.learnedComment });
      const answer = await runInTab(tab.id, task);
      if (!answer || typeof answer !== 'object') {
        return { ok: false, error: { code: 'no_answer', message: 'The LinkedIn tab did not answer.' } };
      }
      return answer;
    } catch (e) {
      const message = String((e && e.message) || e);
      const code = /Cannot access|cannot be scripted|No tab/i.test(message) ? 'no_tab' : 'extension_error';
      return { ok: false, error: { code, message } };
    }
  })();
  const outcome = await Promise.race([work, timeout]);
  over = true;
  if (closeAfter) await closeWorkerTab(closeAfter);
  return outcome;
}

function searchPageUrl(url, page) {
  try {
    const u = new URL(url);
    if (page && page > 1) u.searchParams.set('page', String(page)); else u.searchParams.delete('page');
    return u.toString();
  } catch (e) {
    return url;
  }
}

// ---------------------------------------------------------------------------
// The loop
// ---------------------------------------------------------------------------

async function tick(reason) {
  let state = await getState();
  if (!state.enabled) return { skipped: 'paused' };
  // One run at a time (a run older than 6 minutes is treated as dead).
  if (state.running && Date.now() - state.running < 6 * 60 * 1000) return { skipped: 'busy' };
  await chrome.storage.local.set({ running: Date.now() });

  try {
    const flushed = await flushOutbox(state);
    if (flushed.left > 0) {
      await addLog('warn', 'Could not reach DS AXIS; will try again.');
      return { skipped: 'offline' };
    }
    state = await getState();

    const next = await axis(state, 'POST', '/next', { version: VERSION, reason });
    if (!next || !next.task) {
      await chrome.storage.local.set({ last: { at: Date.now(), kind: 'wait', text: (next && next.message) || 'Waiting.' } });
      scheduleSoon(next && next.wait);
      return { waited: next && next.wait };
    }

    const task = next.task;
    await addLog('run', next.message || task.type);
    const outcome = await runTask(state, task);
    const report = { taskId: task.id, ok: !!outcome.ok, result: outcome.result || {}, error: outcome.ok ? undefined : (outcome.error || { code: 'error', message: 'Failed.' }) };
    await chrome.storage.local.set({ outbox: (await getState()).outbox.concat([report]) });
    const sent = await flushOutbox(await getState());

    if (outcome.ok) {
      await addLog('ok', (next.message || task.type) + (outcome.summary ? ' — ' + outcome.summary : ''));
    } else {
      await addLog('error', (next.message || task.type) + ': ' + ((outcome.error && outcome.error.message) || 'failed'));
      if (outcome.error && ['logged_out', 'challenge'].includes(outcome.error.code)) {
        try { await axis(await getState(), 'POST', '/state', { state: outcome.error.code, message: outcome.error.message }); } catch (e) { /* reported with the step anyway */ }
      }
    }
    scheduleSoon(sent.wait);
    return { ran: task.type, ok: outcome.ok };
  } catch (e) {
    await addLog('error', (e && e.message) || String(e));
    if (e && e.status === 401) {
      await chrome.storage.local.set({ enabled: false });
      await addLog('error', 'The key was refused. Make a new key in DS AXIS > LinkedIn > Settings and paste it here.');
    }
    return { error: (e && e.message) || String(e) };
  } finally {
    await chrome.storage.local.set({ running: 0 });
  }
}

/** A short wait gets its own alarm (Chrome allows 30 seconds and up); longer ones ride the every-minute tick. */
function scheduleSoon(wait) {
  if (typeof wait === 'number' && wait >= 30 && wait < 60) {
    chrome.alarms.create(SOON, { when: Date.now() + wait * 1000 });
  }
}

function ensureAlarm() {
  chrome.alarms.get(TICK, (alarm) => {
    if (!alarm) chrome.alarms.create(TICK, { periodInMinutes: 1, delayInMinutes: 0.5 });
  });
}

chrome.runtime.onInstalled.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); });
chrome.runtime.onStartup.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); });
chrome.alarms.onAlarm.addListener((alarm) => { if (alarm.name === TICK || alarm.name === SOON) tick('alarm'); });
chrome.tabs.onRemoved.addListener(async (tabId) => {
  const { workerTabId } = await getState();
  if (workerTabId === tabId) await chrome.storage.local.remove('workerTabId');
});
// A tab Chrome put to sleep comes back under a new id: the worker tab is still ours (else a new one
// would be opened next time, and the sleeping pinned one left behind).
chrome.tabs.onReplaced.addListener(async (addedTabId, removedTabId) => {
  replacedTabs.set(removedTabId, addedTabId);
  const { workerTabId } = await getState();
  if (workerTabId === removedTabId) await chrome.storage.local.set({ workerTabId: addedTabId });
});

// The popup's buttons.
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  (async () => {
    if (msg.cmd === 'learned-comment') {
      // From relay.js in a linkedin.com tab: the admin just posted a comment by hand.
      const fromLinkedin = sender && sender.id === chrome.runtime.id && sender.tab && String(sender.tab.url || '').startsWith('https://www.linkedin.com/');
      const sample = fromLinkedin ? usableSample(msg.sample) : null;
      const seen = fromLinkedin ? usableSeen(msg.seen) : null;
      if (seen) seen.copied = !!sample;
      if (sample) {
        const before = (await getState()).learnedComment;
        await chrome.storage.local.set({ learnedComment: sample });
        if (!before || before.path !== sample.path || before.body !== sample.body) {
          await addLog('ok', 'Learned how LinkedIn posts a comment (from your own comment). Comments from DS AXIS now go out the same way.');
        }
      } else if (seen) {
        await addLog('warn', 'Saw your comment go to ' + seen.path.split('?')[0] + ' (LinkedIn answered ' + seen.status + ') but could not copy it. DS AXIS > LinkedIn > Engage shows what was seen.');
      }
      if (seen) {
        // DS AXIS keeps the last one, so the Engage page can show it (best effort).
        try { await axis(await getState(), 'POST', '/seen', { seen }); } catch (e) { /* shown in this log anyway */ }
      }
      reply(!!sample);
    } else if (msg.cmd === 'tick') {
      await chrome.storage.local.set({ running: 0 });
      reply(await tick('button'));
    } else if (msg.cmd === 'ping') {
      const state = await getState();
      try { reply({ ok: true, data: await axis(state, 'GET', '/ping') }); } catch (e) { reply({ ok: false, error: e.message }); }
    } else if (msg.cmd === 'test-linkedin') {
      // A read-only check that LinkedIn answers in this browser (no DS AXIS step involved).
      const state = await getState();
      try {
        const tab = await linkedinTab(state, false);
        reply(await runInTab(tab.id, { id: 0, type: 'whoami', payload: {} }));
      } catch (e) {
        reply({ ok: false, error: { message: e.message } });
      }
    } else {
      reply(null);
    }
  })();
  return true;
});

ensureAlarm();
