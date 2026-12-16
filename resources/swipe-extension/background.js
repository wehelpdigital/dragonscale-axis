/*
 * DS AXIS Swipe File — the worker (2026-12-16).
 *
 * content.js puts a Save button on each post on Facebook, Instagram, LinkedIn,
 * X, TikTok, YouTube, Reddit, Pinterest and Threads. When it is pressed, this
 * worker takes a picture of the post (chrome.tabs.captureVisibleTab, cut to
 * the post) and sends the post with its picture to DS AXIS
 * (POST {server}/api/studio-swipe/v1/save, "Authorization: Bearer sws_...":
 * the key made on Studio > Swipe file). It also:
 *
 *   - adds "Save to swipe file" to the right-click menu on every site (a post
 *     on the sites above, else the page, link, picture or the words picked);
 *   - answers Alt+Shift+S (the post under the mouse);
 *   - keeps the categories, the last one used and the latest saves for the
 *     panel and the popup, and asks DS AXIS which posts are saved already
 *     (POST /check) so their button shows a tick.
 *
 * It only ever talks to the DS AXIS address in its settings, and only when
 * you press Save (or a post's button is shown: the tick).
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const MENU = 'axis-swipe-save';
const RECENT = 15;
/** The longest each field may be when sent (the server keeps less of some). */
const LIMITS = { platform: 20, url: 3000, pageUrl: 3000, authorName: 500, authorUrl: 3000, title: 1000, text: 20000, mediaType: 20, mediaUrl: 4000, postedAt: 40 };
/** The tick's answers, by address, for 5 minutes (lost when Chrome rests the worker: they are only a hint). */
const checked = new Map();
const CHECK_TTL = 5 * 60 * 1000;

// ---------------------------------------------------------------------------
// Settings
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
    const err = new Error('The extension is not connected yet. Click the puzzle icon > DS AXIS Swipe File, paste your key from DS AXIS > Studio > Swipe file and press Connect.');
    err.code = 'not_connected';
    throw err;
  }
  const headers = { 'Authorization': 'Bearer ' + st.token, 'Accept': 'application/json', 'X-Agent-Version': VERSION };
  let payload;
  if (body instanceof FormData) {
    payload = body;
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch(st.serverUrl + '/api/studio-swipe/v1' + path, { method, headers, body: payload, cache: 'no-store' });
  } catch (e) {
    const err = new Error('DS AXIS could not be reached (' + st.serverUrl + '). Check your internet, or the address in the extension.');
    err.code = 'offline';
    throw err;
  }
  let json = null;
  try { json = await res.json(); } catch (e) { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error && json.error.message) || (json && json.message) || ('DS AXIS answered ' + res.status + '.'));
    err.status = res.status;
    err.code = (json && json.error && json.error.code) || (res.status === 429 ? 'busy' : 'error');
    if (res.status === 429) err.message = 'Too many saves in a minute. Wait a moment and try again.';
    throw err;
  }
  return json.data;
}

async function keepCategories(list) {
  if (Array.isArray(list)) await chrome.storage.local.set({ categories: list, categoriesAt: Date.now() });
}

// ---------------------------------------------------------------------------
// The picture of the post
// ---------------------------------------------------------------------------

async function dataUrlOf(blob) {
  const bytes = new Uint8Array(await blob.arrayBuffer());
  let s = '';
  for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
  return 'data:' + (blob.type || 'image/jpeg') + ';base64,' + btoa(s);
}

/**
 * What the tab shows now, cut to `rect` (CSS pixels of a vw × vh window),
 * at most 1080 pixels wide, as a JPEG data URL.
 */
async function capture(tab, rect, vw) {
  const shot = await chrome.tabs.captureVisibleTab(tab.windowId, { format: 'jpeg', quality: 92 });
  const bmp = await createImageBitmap(await (await fetch(shot)).blob());
  // the screen's pixels per CSS pixel (the screen's scale and the page's zoom)
  const k = bmp.width / Math.max(1, Number(vw) || bmp.width);
  let sx = Math.max(0, Math.round((rect.x || 0) * k));
  let sy = Math.max(0, Math.round((rect.y || 0) * k));
  let sw = Math.min(bmp.width - sx, Math.round((rect.w || 0) * k));
  let sh = Math.min(bmp.height - sy, Math.round((rect.h || 0) * k));
  if (!(sw >= 24 && sh >= 24)) {
    sx = 0; sy = 0; sw = bmp.width; sh = bmp.height;
  }
  const scale = Math.min(1, 1080 / sw);
  const canvas = new OffscreenCanvas(Math.max(1, Math.round(sw * scale)), Math.max(1, Math.round(sh * scale)));
  const ctx = canvas.getContext('2d');
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(bmp, sx, sy, sw, sh, 0, 0, canvas.width, canvas.height);
  bmp.close();
  return dataUrlOf(await canvas.convertToBlob({ type: 'image/jpeg', quality: 0.86 }));
}

// ---------------------------------------------------------------------------
// Saving
// ---------------------------------------------------------------------------

async function save(msg) {
  const p = msg.post || {};
  const fd = new FormData();
  for (const k of Object.keys(LIMITS)) {
    if (p[k] !== undefined && p[k] !== null && String(p[k]).trim() !== '') fd.append(k, String(p[k]).slice(0, LIMITS[k]));
  }
  if (p.stats && typeof p.stats === 'object' && Object.keys(p.stats).length) fd.append('stats', JSON.stringify(p.stats));
  if (msg.categoryId) fd.append('categoryId', String(msg.categoryId));
  if (msg.newCategory) fd.append('newCategory', String(msg.newCategory).slice(0, 60));
  // no note sent: the one kept stays (a quick save of a post saved before)
  if (typeof msg.note === 'string') fd.append('note', msg.note.slice(0, 5000));
  fd.append('savedFrom', ['button', 'menu', 'popup', 'shortcut'].includes(msg.from) ? msg.from : 'button');
  if (typeof msg.shot === 'string' && msg.shot.startsWith('data:image/')) {
    fd.append('shot', await (await fetch(msg.shot)).blob(), 'post.jpg');
  }

  const data = await axis('POST', '/save', fd);
  await keepCategories(data.categories);
  const category = data.category || null;
  await chrome.storage.local.set({ lastCategoryId: category ? category.id : null });

  const s = await chrome.storage.local.get(['recent', 'count']);
  const recent = (Array.isArray(s.recent) ? s.recent : []).filter((r) => r.id !== data.id);
  recent.unshift({
    id: data.id, at: Date.now(), platform: p.platform || 'web', title: String(p.title || p.authorName || p.text || p.url || '').replace(/\s+/g, ' ').slice(0, 90),
    category: category ? category.name : null, color: category ? category.color : null, openUrl: data.openUrl, url: data.url || p.url || null,
  });
  await chrome.storage.local.set({ recent: recent.slice(0, RECENT), count: data.updated ? (s.count || 0) : (s.count || 0) + 1 });

  const mark = { id: data.id, categoryId: category ? category.id : null, category: category ? category.name : null, note: typeof msg.note === 'string' ? msg.note : undefined };
  for (const u of [p.url, data.url].filter(Boolean)) checked.set(u, { at: Date.now(), saved: mark });
  return data;
}

async function check(urls) {
  const now = Date.now();
  const list = Array.from(new Set((urls || []).filter((u) => typeof u === 'string' && /^https?:\/\//.test(u)))).slice(0, 60);
  const need = list.filter((u) => !checked.has(u) || now - checked.get(u).at > CHECK_TTL);
  if (need.length) {
    const data = await axis('POST', '/check', { urls: need });
    for (const u of need) checked.set(u, { at: now, saved: (data.saved && data.saved[u]) || null });
  }
  const out = {};
  for (const u of list) out[u] = checked.has(u) ? checked.get(u).saved : null;
  return out;
}

async function categories() {
  const data = await axis('GET', '/categories');
  await keepCategories(data.categories);
  return data.categories;
}

// ---------------------------------------------------------------------------
// The page's script, put in a tab that does not have it yet (any site)
// ---------------------------------------------------------------------------

async function ensureContent(tabId) {
  try {
    const answer = await chrome.tabs.sendMessage(tabId, { cmd: 'hello' });
    if (answer && answer.ok) return true;
  } catch (e) { /* not there yet */ }
  try {
    await chrome.scripting.executeScript({ target: { tabId }, files: ['content.js'] });
    return true;
  } catch (e) {
    return false;
  }
}

async function openInTab(tab, message) {
  if (!tab || tab.id === undefined) return { ok: false, error: 'No tab to save from.' };
  if (!/^https?:\/\//.test(tab.url || '')) return { ok: false, error: 'Chrome does not let extensions save from this kind of page (only web pages).' };
  if (!(await ensureContent(tab.id))) return { ok: false, error: 'This page does not let extensions in.' };
  try {
    return (await chrome.tabs.sendMessage(tab.id, message)) || { ok: true };
  } catch (e) {
    return { ok: false, error: 'The page did not answer. Reload it and try again.' };
  }
}

// ---------------------------------------------------------------------------
// Events
// ---------------------------------------------------------------------------

chrome.runtime.onInstalled.addListener(() => {
  chrome.contextMenus.removeAll(() => {
    chrome.contextMenus.create({ id: MENU, title: 'Save to swipe file', contexts: ['page', 'link', 'image', 'video', 'selection'] });
  });
});

chrome.contextMenus.onClicked.addListener((info, tab) => {
  if (info.menuItemId !== MENU) return;
  openInTab(tab, {
    cmd: 'menu',
    info: { linkUrl: info.linkUrl || null, srcUrl: info.srcUrl || null, selectionText: info.selectionText || null, mediaType: info.mediaType || null, pageUrl: info.pageUrl || null },
  });
});

chrome.commands.onCommand.addListener(async (command, tab) => {
  if (command !== 'save-post') return;
  if (!tab) [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  openInTab(tab, { cmd: 'shortcut' });
});

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  const run = async () => {
    switch (msg && msg.cmd) {
      case 'capture':
        if (!sender.tab) throw new Error('No tab.');
        return { shot: await capture(sender.tab, msg.rect || {}, msg.vw) };
      case 'save':
        return await save(msg);
      case 'check':
        return { saved: await check(msg.urls) };
      case 'categories':
        return { categories: await categories() };
      case 'addCategory': {
        const data = await axis('POST', '/categories', { name: String(msg.name || '').slice(0, 60) });
        await keepCategories(data.categories);
        return data;
      }
      case 'ping': {
        const data = await axis('GET', '/ping');
        await keepCategories(data.categories);
        await chrome.storage.local.set({ account: data.account, count: data.count, pageUrl: data.pageUrl });
        return data;
      }
      case 'savePage': {
        const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
        return await openInTab(tab, { cmd: 'shortcut', from: 'popup' });
      }
      case 'openPage': {
        const s = await chrome.storage.local.get(['pageUrl']);
        const st = await settings();
        const url = msg.url || s.pageUrl || (st.serverUrl ? st.serverUrl + '/studio-swipes' : null);
        if (url && /^https?:\/\//.test(url)) await chrome.tabs.create({ url });
        return { opened: !!url };
      }
      default:
        throw new Error('Unknown request.');
    }
  };
  run().then((data) => reply(Object.assign({ ok: true }, data || {})), (e) => reply({ ok: false, error: e.message || String(e), code: e.code || null }));
  return true;
});
