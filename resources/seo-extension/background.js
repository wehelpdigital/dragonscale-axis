/*
 * DS AXIS SEO Helper - the worker (2026-12-18).
 *
 * Ubersuggest has no API DS AXIS can use. While you use Ubersuggest (app.neilpatel.com) in
 * this Chrome, inject.js copies the JSON its pages load and content.js hands it here; this
 * worker sends it to DS AXIS > SEO Manager (POST {server}/api/seo-ext/v1/capture,
 * "Authorization: Bearer seo_...": the key made on SEO Manager > Settings).
 *
 * It also runs the look-ups queued in SEO Manager: about once a minute it asks DS AXIS for
 * the next one (GET /next; DS AXIS hands out one at a time, with a calm gap between them),
 * opens it in a background tab, lets the page load its data (each answer is sent with the
 * look-up's id), then closes the tab and says how it went (POST /done). Nothing is clicked
 * or typed on Ubersuggest: it is the same as you opening the page.
 *
 * It only talks to the DS AXIS address in its settings.
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const API = '/api/seo-ext/v1';
const POLL = 'axis-seo-poll';
const FINISH = 'axis-seo-finish';
const JOB_SECONDS = 50;          // how long a look-up's tab stays open after it loads
const JOB_MAX_SECONDS = 180;     // and at most, if it never finishes loading
const RECENT = 15;

// ---------------------------------------------------------------------------
// Settings and the DS AXIS API
// ---------------------------------------------------------------------------

async function settings() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'jobsPaused']);
  return {
    serverUrl: String(s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '').replace(/\/+$/, ''),
    token: s.token || '',
    jobsPaused: !!s.jobsPaused,
  };
}

async function axis(method, path, body) {
  const st = await settings();
  if (!st.serverUrl || !st.token) {
    const err = new Error('Not connected yet: click the extension icon, paste your key from DS AXIS > SEO Manager > Settings and press Connect.');
    err.code = 'not_connected';
    throw err;
  }
  const headers = { 'Authorization': 'Bearer ' + st.token, 'Accept': 'application/json', 'X-Agent-Version': VERSION };
  let payload;
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch(st.serverUrl + API + path, { method, headers, body: payload, cache: 'no-store' });
  } catch (e) {
    const err = new Error('DS AXIS could not be reached (' + st.serverUrl + ').');
    err.code = 'offline';
    throw err;
  }
  let json = null;
  try { json = await res.json(); } catch (e) { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error && json.error.message) || (json && json.message) || ('DS AXIS answered ' + res.status + '.'));
    err.status = res.status;
    err.code = (json && json.error && json.error.code) || (res.status === 429 ? 'busy' : 'error');
    throw err;
  }
  return json.data;
}

async function remember(entry) {
  const s = await chrome.storage.local.get(['recent', 'sent']);
  const list = Array.isArray(s.recent) ? s.recent : [];
  list.unshift(entry);
  await chrome.storage.local.set({ recent: list.slice(0, RECENT), sent: (s.sent || 0) + 1, lastError: null, lastSentAt: Date.now() });
}

// ---------------------------------------------------------------------------
// Captures from Ubersuggest's pages
// ---------------------------------------------------------------------------

/** The same answer twice within a minute (Ubersuggest re-asks) is sent once. */
const seen = new Map();
function fingerprint(apiUrl, body) {
  let h = 0;
  const step = Math.max(1, Math.floor(body.length / 2000));
  for (let i = 0; i < body.length; i += step) { h = (h * 31 + body.charCodeAt(i)) | 0; }
  return apiUrl + '|' + body.length + '|' + h;
}

async function capture(msg, sender) {
  const now = Date.now();
  for (const [k, t] of seen) { if (now - t > 60000) seen.delete(k); }
  const fp = fingerprint(msg.apiUrl, msg.body);
  if (seen.has(fp)) return { ok: true, kept: null };
  seen.set(fp, now);

  const { job } = await chrome.storage.local.get(['job']);
  const jobId = job && sender && sender.tab && sender.tab.id === job.tabId ? job.id : null;
  try {
    const data = await axis('POST', '/capture', { pageUrl: msg.pageUrl, apiUrl: msg.apiUrl, body: msg.body, jobId });
    if (!data) return { ok: true, kept: null };   // not SEO data
    if (jobId) {
      await chrome.storage.local.set({ job: Object.assign({}, job, { captured: (job.captured || 0) + (data.rows || 0), any: true }) });
    }
    const kept = data.label + (data.query ? ': ' + data.query : '') + ' (' + (data.rows || 0) + ' rows' + (data.site ? ', ' + data.site : '') + ')';
    await remember({ at: now, label: data.label, query: data.query || '', rows: data.rows || 0, site: data.site || '' });
    return { ok: true, kept };
  } catch (e) {
    await chrome.storage.local.set({ lastError: e.message });
    return { ok: false, error: e.message, loud: e.code === 'unauthorized' || e.code === 'not_connected' };
  }
}

// ---------------------------------------------------------------------------
// Queued look-ups
// ---------------------------------------------------------------------------

async function finishJob(reason) {
  const { job } = await chrome.storage.local.get(['job']);
  if (!job) return;
  await chrome.storage.local.remove('job');
  chrome.alarms.clear(FINISH);
  try { if (job.tabId) await chrome.tabs.remove(job.tabId); } catch (e) { /* already closed */ }
  try {
    await axis('POST', '/done', { jobId: job.id, ok: !!job.any, error: job.any ? null : (reason || 'Ubersuggest showed nothing to read (signed out, or out of searches for today?).') });
  } catch (e) { /* DS AXIS gives it up by itself after a while */ }
}

async function poll() {
  const st = await settings();
  if (!st.token || !st.serverUrl) return;
  const { job } = await chrome.storage.local.get(['job']);
  if (job) {
    if (Date.now() - job.startedAt > JOB_MAX_SECONDS * 1000) await finishJob('The page took too long.');
    return;
  }
  if (st.jobsPaused) return;
  let next;
  try {
    next = await axis('GET', '/next');
  } catch (e) {
    await chrome.storage.local.set({ lastError: e.message });
    return;
  }
  await chrome.storage.local.set({ lastError: null, lastPollAt: Date.now() });
  if (!next || !next.job || !next.job.url) return;
  const tab = await chrome.tabs.create({ url: next.job.url, active: false });
  await chrome.storage.local.set({ job: { id: next.job.id, kind: next.job.kind, query: next.job.query, tabId: tab.id, startedAt: Date.now(), captured: 0, any: false } });
  chrome.alarms.create(FINISH, { delayInMinutes: JOB_MAX_SECONDS / 60 });
}

chrome.tabs.onUpdated.addListener(async (tabId, info) => {
  if (info.status !== 'complete') return;
  const { job } = await chrome.storage.local.get(['job']);
  if (job && job.tabId === tabId && !job.loaded) {
    await chrome.storage.local.set({ job: Object.assign({}, job, { loaded: true }) });
    // give the page time to load its numbers, then close it
    chrome.alarms.create(FINISH, { delayInMinutes: JOB_SECONDS / 60 });
  }
});

chrome.tabs.onRemoved.addListener(async (tabId) => {
  const { job } = await chrome.storage.local.get(['job']);
  if (job && job.tabId === tabId) {
    await chrome.storage.local.set({ job: Object.assign({}, job, { tabId: null }) });
    await finishJob('The tab was closed before Ubersuggest answered.');
  }
});

chrome.alarms.onAlarm.addListener((a) => {
  if (a.name === POLL) poll();
  if (a.name === FINISH) finishJob();
});

function start() {
  chrome.alarms.create(POLL, { periodInMinutes: 1 });
  poll();
}
chrome.runtime.onInstalled.addListener(start);
chrome.runtime.onStartup.addListener(start);

// ---------------------------------------------------------------------------
// Messages from the page bridge and the popup
// ---------------------------------------------------------------------------

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  (async () => {
    if (!msg || !msg.cmd) return { ok: false, error: 'Unknown message.' };
    if (msg.cmd === 'capture') return capture(msg, sender);
    if (msg.cmd === 'ping') {
      try {
        const data = await axis('GET', '/ping');
        await chrome.storage.local.set({ lastError: null, latest: data.latest, jobsOnServer: data.jobsOn, ubBase: data.ubBase });
        start();
        return { ok: true, latest: data.latest, jobsOn: data.jobsOn };
      } catch (e) {
        return { ok: false, error: e.message };
      }
    }
    if (msg.cmd === 'pollNow') { await poll(); return { ok: true }; }
    if (msg.cmd === 'openAxis') {
      const st = await settings();
      if (st.serverUrl) chrome.tabs.create({ url: st.serverUrl + '/seo-research' });
      return { ok: true };
    }
    return { ok: false, error: 'Unknown message.' };
  })().then(reply, (e) => reply({ ok: false, error: e.message }));
  return true;
});
