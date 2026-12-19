/*
 * DS AXIS SEO Helper - the worker (2026-12-18; 1.1.0, 2026-12-20).
 *
 * While you use Ubersuggest (ubersuggest.com) in this Chrome, inject.js copies the SEO data its
 * pages load and content.js hands it here; this worker sends it to DS AXIS > SEO Manager
 * (POST {server}/api/seo-ext/v1/capture, "Authorization: Bearer seo_...": the key made on SEO
 * Manager > Settings). It opens nothing by itself: the research SEO Manager runs does not need
 * this extension (it asks Ubersuggest over its official connection).
 *
 * It only talks to the DS AXIS address in its settings.
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const API = '/api/seo-ext/v1';
const RECENT = 15;

// ---------------------------------------------------------------------------
// Settings and the DS AXIS API
// ---------------------------------------------------------------------------

async function settings() {
  const s = await chrome.storage.local.get(['serverUrl', 'token']);
  return {
    serverUrl: String(s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '').replace(/\/+$/, ''),
    token: s.token || '',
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

async function capture(msg) {
  const now = Date.now();
  for (const [k, t] of seen) { if (now - t > 60000) seen.delete(k); }
  const fp = fingerprint(msg.apiUrl, msg.body);
  if (seen.has(fp)) return { ok: true, kept: null };
  seen.set(fp, now);

  try {
    const data = await axis('POST', '/capture', { pageUrl: msg.pageUrl, apiUrl: msg.apiUrl, body: msg.body, request: msg.request || null });
    if (!data) return { ok: true, kept: null };   // not SEO data
    const kept = data.label + (data.query ? ': ' + data.query : '') + ' (' + (data.rows || 0) + ' rows' + (data.site ? ', ' + data.site : '') + ')';
    await remember({ at: now, label: data.label, query: data.query || '', rows: data.rows || 0, site: data.site || '' });
    return { ok: true, kept };
  } catch (e) {
    await chrome.storage.local.set({ lastError: e.message });
    return { ok: false, error: e.message, loud: e.code === 'unauthorized' || e.code === 'not_connected' };
  }
}

// what 1.0.0 kept for the look-ups it used to open
chrome.runtime.onInstalled.addListener(() => chrome.storage.local.remove(['job', 'jobsPaused', 'jobsOnServer', 'lastPollAt']));

// ---------------------------------------------------------------------------
// Messages from the page bridge and the popup
// ---------------------------------------------------------------------------

chrome.runtime.onMessage.addListener((msg, _sender, reply) => {
  (async () => {
    if (!msg || !msg.cmd) return { ok: false, error: 'Unknown message.' };
    if (msg.cmd === 'capture') return capture(msg);
    if (msg.cmd === 'ping') {
      try {
        const data = await axis('GET', '/ping');
        await chrome.storage.local.set({ lastError: null, latest: data.latest, ubBase: data.ubBase });
        return { ok: true, latest: data.latest };
      } catch (e) {
        return { ok: false, error: e.message };
      }
    }
    if (msg.cmd === 'openAxis') {
      const st = await settings();
      if (st.serverUrl) chrome.tabs.create({ url: st.serverUrl + '/seo-research' });
      return { ok: true };
    }
    return { ok: false, error: 'Unknown message.' };
  })().then(reply, (e) => reply({ ok: false, error: e.message }));
  return true;
});
