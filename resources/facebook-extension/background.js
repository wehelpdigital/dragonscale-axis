/*
 * DS AXIS Facebook Sharer — the worker.
 *
 * Every minute (chrome.alarms) it asks DS AXIS for the next step
 * (POST {server}/api/studio-share/v1/next). DS AXIS decides everything: which
 * company Page post to share, the words, and when (your hours and daily cap
 * are kept there). A step opens the Page post in a background tab of your own
 * signed-in Chrome, presses Share, types the words and presses Post the way you
 * would (facebook.js), closes the tab, and reports how it went (POST /report).
 *
 * A share is never done twice: a report that cannot be delivered waits in an
 * outbox and goes first next time, and once Post has been pressed a step that
 * runs out of time is reported as "unsure" (check your profile), not retried.
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const TICK = 'axis-share-tick';
const SOON = 'axis-share-soon';
const TASK_TIMEOUT_MS = 3 * 60 * 1000;
const LOG_SIZE = 40;
const FACEBOOK = /^https:\/\/(www|web|m)\.facebook\.com\//;

// ---------------------------------------------------------------------------
// Settings and log (chrome.storage.local)
// ---------------------------------------------------------------------------

async function getState() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'enabled', 'log', 'outbox', 'running', 'last']);
  return {
    serverUrl: (s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '').replace(/\/+$/, ''),
    token: s.token || '',
    enabled: s.enabled !== false && !!s.token,
    log: Array.isArray(s.log) ? s.log : [],
    outbox: Array.isArray(s.outbox) ? s.outbox : [],
    running: s.running || 0,
    last: s.last || null,
  };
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
  const res = await fetch(state.serverUrl + '/api/studio-share/v1' + path, {
    method,
    headers: { 'Authorization': 'Bearer ' + state.token, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Agent-Version': VERSION },
    body: body ? JSON.stringify(body) : undefined,
    cache: 'no-store',
  });
  let json = null;
  try { json = await res.json(); } catch (e) { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error && json.error.message) || ('DS AXIS answered ' + res.status));
    err.status = res.status;
    err.code = json && json.error && json.error.code;
    throw err;
  }
  return json.data;
}

async function flushOutbox(state) {
  const left = [];
  let wait = null;
  for (const report of state.outbox.slice()) {
    try {
      const data = await axis(state, 'POST', '/report', report);
      wait = data && typeof data.wait === 'number' ? data.wait : wait;
    } catch (e) {
      // 404: DS AXIS no longer has the share; anything else is kept for later.
      if (e.status !== 404 && (report.tries || 0) < 50) left.push(Object.assign({}, report, { tries: (report.tries || 0) + 1 }));
    }
  }
  await chrome.storage.local.set({ outbox: left });
  return { wait, left: left.length };
}

// ---------------------------------------------------------------------------
// The Facebook tab
// ---------------------------------------------------------------------------

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** The post opened in a new background tab, once Facebook has drawn it (it may redirect, e.g. to /photo/ or /reel/). */
async function openPost(url, onTab) {
  const tab = await chrome.tabs.create({ url, active: false });
  onTab(tab.id);
  for (let i = 0; i < 90; i++) {
    await sleep(500);
    const t = await chrome.tabs.get(tab.id).catch(() => null);
    if (!t) throw Object.assign(new Error('The Facebook tab was closed.'), { code: 'no_tab' });
    if (t.status === 'complete' && FACEBOOK.test(String(t.url || ''))) {
      // Facebook draws its pages after "load": a moment, like a person reading.
      await sleep(3000 + Math.random() * 3000);
      return t;
    }
  }
  throw Object.assign(new Error('The Facebook post did not finish loading.'), { code: 'page_not_loaded', tabId: tab.id });
}

async function runInTab(tabId, task) {
  await chrome.scripting.executeScript({ target: { tabId }, files: ['facebook.js'] });
  const [injection] = await chrome.scripting.executeScript({
    target: { tabId },
    func: (t) => globalThis.__axisFacebook.run(t),
    args: [task],
  });
  return injection ? injection.result : null;
}

async function closeTab(tabId, now) {
  if (!tabId) return;
  // a moment first, so Facebook's page finishes what it was sending
  if (!now) await sleep(2500);
  try { await chrome.tabs.remove(tabId); } catch (e) { /* already closed */ }
}

/** A notification that brings the left-open tab forward when clicked. */
async function notify(tabId, title, message) {
  const id = 'axis-share-' + Date.now();
  const { notes } = await chrome.storage.local.get('notes');
  await chrome.storage.local.set({ notes: Object.assign({}, notes || {}, { [id]: tabId }) });
  try {
    chrome.notifications.create(id, { type: 'basic', iconUrl: 'icons/icon128.png', title, message: String(message).slice(0, 300), priority: 1 });
  } catch (e) { /* notifications off */ }
}

chrome.notifications.onClicked.addListener(async (id) => {
  const { notes } = await chrome.storage.local.get('notes');
  const tabId = notes && notes[id];
  if (tabId) {
    try {
      const tab = await chrome.tabs.update(tabId, { active: true });
      await chrome.windows.update(tab.windowId, { focused: true });
    } catch (e) { /* the tab was closed */ }
  }
  chrome.notifications.clear(id);
});

// The step's "Post was pressed" signal (facebook.js), so a time-out after it is never retried.
let pressed = {};
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (msg && msg.cmd === 'pressed' && sender && sender.id === chrome.runtime.id) {
    pressed[String(msg.taskId)] = true;
    reply(true);
    return false;
  }
  return undefined;
});

/** Runs one share; always answers {ok, result, error}. Leaves the tab open for a test and when the admin has to finish. */
async function runTask(task) {
  pressed[String(task.id)] = false;
  let tabId = null;
  let keepOpen = !!task.dryRun;
  const work = (async () => {
    try {
      if (!/^https:\/\/(www\.|web\.|m\.)?facebook\.com\//.test(String(task.url || ''))) {
        return { ok: false, error: { code: 'post_missing', message: 'The Page post address is not a Facebook one.' } };
      }
      await openPost(task.url, (id) => { tabId = id; });
      let answer = null;
      for (let attempt = 0; attempt < 2 && !answer; attempt++) {
        try {
          answer = await runInTab(tabId, task);
        } catch (e) {
          // Facebook's page moved on while the step ran (a redirect): once more, there
          if (pressed[String(task.id)]) throw e;
          await sleep(3000);
        }
      }
      return answer && typeof answer === 'object' ? answer : { ok: false, error: { code: 'page_not_loaded', message: 'The Facebook tab did not answer.' } };
    } catch (e) {
      const message = String((e && e.message) || e);
      if (e && e.tabId) tabId = e.tabId;
      const code = (e && e.code) || (/Cannot access|cannot be scripted|No tab/i.test(message) ? 'no_tab' : 'extension_error');
      return { ok: false, error: { code, message } };
    }
  })();
  const timeout = new Promise((resolve) => setTimeout(() => resolve(null), TASK_TIMEOUT_MS));
  let outcome = await Promise.race([work, timeout]);
  const timedOut = !outcome;
  if (!outcome) {
    outcome = pressed[String(task.id)]
      ? { ok: false, error: { code: 'unsure', message: 'Post was pressed, then the step ran out of time. Look at your Facebook profile.' } }
      : { ok: false, error: { code: 'timeout_before_post', message: 'The step took too long (nothing was posted).' } };
  }
  const code = outcome.error && outcome.error.code;
  // the admin finishes (or checks) it in the tab: the share box is left open there
  if (['needs_you', 'unsure', 'fb_refused'].includes(code)) keepOpen = true;
  if (keepOpen && tabId) {
    if (task.dryRun) {
      await notify(tabId, outcome.ok ? 'Test done: nothing was posted' : 'Test stopped', outcome.ok
        ? 'The share box is filled in, in the Facebook tab. Close it, or press Post yourself if you want it shared.'
        : (outcome.error && outcome.error.message) || 'See DS AXIS.');
    } else {
      await notify(tabId, code === 'unsure' ? 'Check your Facebook profile' : 'Facebook share needs you', (outcome.error && outcome.error.message) || 'Finish the share in the Facebook tab.');
    }
  } else if (tabId) {
    // after a time-out the tab goes at once, so the step cannot carry on and press Post later
    await closeTab(tabId, timedOut);
  }
  delete pressed[String(task.id)];
  return outcome;
}

// ---------------------------------------------------------------------------
// The loop
// ---------------------------------------------------------------------------

async function tick(reason) {
  let state = await getState();
  if (!state.enabled) return { skipped: 'paused' };
  // One run at a time (a run older than 5 minutes is treated as dead).
  if (state.running && Date.now() - state.running < 5 * 60 * 1000) return { skipped: 'busy' };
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
    await addLog('run', next.message || 'Sharing');
    const outcome = await runTask(task);
    const report = { taskId: task.id, ok: !!outcome.ok, result: outcome.result || {}, error: outcome.ok ? undefined : (outcome.error || { code: 'error', message: 'Failed.' }) };
    await chrome.storage.local.set({ outbox: (await getState()).outbox.concat([report]) });
    await flushOutbox(await getState());

    if (outcome.ok) {
      await addLog('ok', task.dryRun ? 'Test: every step worked; nothing was posted (the tab is left open).' : (next.message || 'Shared') + ' — done');
    } else {
      await addLog('error', (task.dryRun ? 'Test' : (next.message || 'Share')) + ': ' + ((outcome.error && outcome.error.message) || 'failed'));
      if (outcome.error && ['logged_out', 'challenge'].includes(outcome.error.code)) {
        try { await axis(await getState(), 'POST', '/state', { state: outcome.error.code, message: outcome.error.message }); } catch (e) { /* reported with the step anyway */ }
      }
    }
    return { ran: true, ok: outcome.ok };
  } catch (e) {
    await addLog('error', (e && e.message) || String(e));
    if (e && e.status === 401) {
      await chrome.storage.local.set({ enabled: false });
      await addLog('error', 'The key was refused. Make a new key in DS AXIS > Studio > Settings and paste it here.');
    }
    return { error: (e && e.message) || String(e) };
  } finally {
    await chrome.storage.local.set({ running: 0 });
  }
}

/** A short wait gets its own alarm (Chrome allows 30 seconds and up); longer ones ride the every-minute tick. */
function scheduleSoon(wait) {
  if (typeof wait === 'number' && wait >= 30 && wait < 60) chrome.alarms.create(SOON, { when: Date.now() + wait * 1000 });
}

function ensureAlarm() {
  chrome.alarms.get(TICK, (alarm) => {
    if (!alarm) chrome.alarms.create(TICK, { periodInMinutes: 1, delayInMinutes: 0.5 });
  });
}

chrome.runtime.onInstalled.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); });
chrome.runtime.onStartup.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); });
chrome.alarms.onAlarm.addListener((alarm) => { if (alarm.name === TICK || alarm.name === SOON) tick('alarm'); });

// The popup's buttons.
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (!msg || (msg.cmd !== 'tick' && msg.cmd !== 'ping')) return undefined;
  (async () => {
    if (msg.cmd === 'tick') {
      await chrome.storage.local.set({ running: 0 });
      reply(await tick('button'));
    } else {
      const state = await getState();
      try { reply({ ok: true, data: await axis(state, 'GET', '/ping') }); } catch (e) { reply({ ok: false, error: e.message }); }
    }
  })();
  return true;
});

ensureAlarm();
