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
async function openInWorker(state, url) {
  const tab = await linkedinTab(state, true);
  await chrome.storage.local.set({ workerTabId: tab.id });
  const want = url.split(/[?#]/)[0];
  for (let attempt = 0; attempt < 2; attempt++) {
    await chrome.tabs.update(tab.id, { url });
    for (let i = 0; i < 60; i++) {
      await new Promise((r) => setTimeout(r, 500));
      const t = await chrome.tabs.get(tab.id).catch(() => null);
      if (t && t.status === 'complete' && String(t.url || '').split(/[?#]/)[0].startsWith(want)) {
        // LinkedIn draws its pages after "load"; give it a moment, like a person would.
        await new Promise((r) => setTimeout(r, 2500 + Math.random() * 2500));
        return tab;
      }
    }
  }
  await waitForLoad(tab.id);
  await new Promise((r) => setTimeout(r, 2500));
  return tab;
}

async function runInTab(tabId, task) {
  await chrome.scripting.executeScript({ target: { tabId }, files: ['linkedin.js'] });
  const [injection] = await chrome.scripting.executeScript({
    target: { tabId },
    func: (t) => globalThis.__axisLinkedin.run(t),
    args: [task],
  });
  return injection ? injection.result : null;
}

/**
 * Closes the extension's own LinkedIn tab (never one of the admin's): after a
 * comment, the post's page it opened goes away. A moment first, so LinkedIn's
 * page finishes what it was sending. The next step that needs it opens it again.
 */
async function closeWorkerTab(tabId) {
  if (!tabId) return;
  await new Promise((r) => setTimeout(r, 2000));
  const { workerTabId } = await getState();
  if (workerTabId !== tabId) return;
  try { await chrome.tabs.remove(tabId); } catch (e) { /* already closed */ }
  await chrome.storage.local.remove('workerTabId');
}

/** Runs one step from DS AXIS; always answers {ok, result, error}. */
async function runTask(state, task) {
  const timeout = new Promise((resolve) => setTimeout(() => resolve({ ok: false, error: { code: 'timeout', message: 'The step took too long.' } }), TASK_TIMEOUT_MS));
  // The tab a comment step opened, closed once the step is over (done, refused or timed out).
  let closeAfter = null;
  let over = false;
  const work = (async () => {
    try {
      let tab;
      if (task.type === 'search') {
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
