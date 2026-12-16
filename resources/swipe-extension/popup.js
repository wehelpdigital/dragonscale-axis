/* The popup: connect to DS AXIS, turn the Save button on or off, save this page, see the latest saves. */
const $ = (id) => document.getElementById(id);
const send = (msg) => new Promise((resolve) => chrome.runtime.sendMessage(msg, (answer) => resolve(answer || { ok: false, error: 'No answer from the extension.' })));
const ago = (ms) => {
  const s = Math.max(0, Math.round((Date.now() - ms) / 1000));
  if (s < 60) return 'just now';
  if (s < 3600) return Math.round(s / 60) + ' min ago';
  if (s < 86400) return Math.round(s / 3600) + ' h ago';
  return new Date(ms).toLocaleDateString([], { month: 'short', day: 'numeric' });
};
const NAMES = { facebook: 'Facebook', instagram: 'Instagram', linkedin: 'LinkedIn', x: 'X', tiktok: 'TikTok', youtube: 'YouTube', reddit: 'Reddit', pinterest: 'Pinterest', threads: 'Threads', web: 'Web' };

function note(el, text, kind) {
  el.hidden = !text;
  el.textContent = text || '';
  el.className = 'note' + (kind ? ' ' + kind : '');
}

async function render() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'account', 'count', 'recent', 'buttonOn', 'lastError']);
  $('version').textContent = 'Version ' + chrome.runtime.getManifest().version;
  if (!$('serverUrl').value) $('serverUrl').value = s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '';
  const connected = !!s.token;
  $('dot').className = 'dot' + (connected ? (s.lastError ? ' bad' : ' on') : '');
  $('statusText').textContent = connected ? 'Connected' + (s.account ? ' as ' + s.account : '') : 'Not connected';
  $('statusMore').textContent = connected
    ? (typeof s.count === 'number' ? s.count + ' save' + (s.count === 1 ? '' : 's') + ' in your swipe file' : 'Ready')
    : 'Paste your key below and press Connect.';
  $('buttonOn').checked = s.buttonOn !== false;
  $('savePage').disabled = !connected;
  $('openPage').disabled = !connected && !s.serverUrl;
  $('token').placeholder = connected ? 'Connected — paste a new key to replace it' : 'sws_…';

  const list = Array.isArray(s.recent) ? s.recent : [];
  const ol = $('recent');
  ol.innerHTML = '';
  if (!list.length) {
    const li = document.createElement('li');
    const span = document.createElement('span');
    span.className = 'sub';
    span.textContent = 'Nothing saved from this Chrome yet.';
    li.appendChild(span);
    ol.appendChild(li);
  }
  for (const r of list.slice(0, 10)) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = r.openUrl || '#';
    a.textContent = (NAMES[r.platform] || 'Web') + ' · ' + (r.title || 'A post');
    a.title = r.title || '';
    a.addEventListener('click', (e) => {
      e.preventDefault();
      send({ cmd: 'openPage', url: r.openUrl });
    });
    const t = document.createElement('time');
    t.textContent = ago(r.at);
    const cat = document.createElement('span');
    cat.className = 'cat';
    if (r.category) {
      const dot = document.createElement('i');
      dot.style.background = /^#[0-9a-f]{6}$/i.test(r.color || '') ? r.color : '#5b6275';
      cat.append(dot, document.createTextNode(r.category));
    } else {
      cat.textContent = 'No category';
    }
    li.append(a, t, cat);
    ol.appendChild(li);
  }

  chrome.commands.getAll((cmds) => {
    const c = (cmds || []).find((x) => x.name === 'save-post');
    const keys = c && c.shortcut ? c.shortcut : 'a shortcut (chrome://extensions/shortcuts)';
    $('foot').textContent = 'Point at a post on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit, Pinterest or Threads and press its round Save button (Shift + click: straight into the last category). On any site: right-click > Save to swipe file, or ' + keys + ' for the post under the mouse.';
  });
}

$('connect').addEventListener('click', async () => {
  const btn = $('connect');
  const serverUrl = $('serverUrl').value.trim().replace(/\/+$/, '');
  const token = $('token').value.trim();
  const saved = await chrome.storage.local.get(['token']);
  if (!/^https?:\/\/[^/]+/i.test(serverUrl)) return note($('connectOut'), 'Type the DS AXIS address, e.g. https://axis.example.com', 'bad');
  if (!token && !saved.token) return note($('connectOut'), 'Paste the extension key from DS AXIS > Studio > Swipe file.', 'bad');
  if (token && !/^sws_[A-Za-z0-9]{20,}$/.test(token)) return note($('connectOut'), 'That is not a Swipe File key (it starts with sws_). Make one in DS AXIS > Studio > Swipe file > Make extension key.', 'bad');

  btn.disabled = true;
  const before = { serverUrl: (await chrome.storage.local.get(['serverUrl'])).serverUrl, token: saved.token };
  try {
    await chrome.storage.local.set({ serverUrl, token: token || saved.token });
    const answer = await send({ cmd: 'ping' });
    if (answer.ok) {
      $('token').value = '';
      await chrome.storage.local.set({ lastError: null });
      note($('connectOut'), 'Connected to DS AXIS as ' + (answer.account || 'your account') + '. ' + (answer.categories || []).length + ' categories, ' + (answer.count || 0) + ' saves.', 'ok');
    } else {
      // a wrong key is not kept: the one before goes on working
      await chrome.storage.local.set({ serverUrl: before.serverUrl || serverUrl, token: before.token || null });
      if (!before.token) await chrome.storage.local.remove('token');
      note($('connectOut'), 'DS AXIS said: ' + (answer.error || 'no answer'), 'bad');
    }
  } finally {
    btn.disabled = false;
    render();
  }
});

$('buttonOn').addEventListener('change', async (e) => {
  await chrome.storage.local.set({ buttonOn: e.target.checked });
});

$('savePage').addEventListener('click', async () => {
  const answer = await send({ cmd: 'savePage' });
  if (answer.ok) window.close();
  else note($('statusOut'), answer.error || 'This page cannot be saved.', 'bad');
});

$('openPage').addEventListener('click', async () => {
  await send({ cmd: 'openPage' });
  window.close();
});

// who the key belongs to and the counts, fresh each time the popup opens
chrome.storage.local.get(['token']).then((s) => {
  if (!s.token) return;
  send({ cmd: 'ping' }).then(async (answer) => {
    await chrome.storage.local.set({ lastError: answer.ok ? null : answer.error || 'error' });
    if (!answer.ok) note($('statusOut'), 'DS AXIS said: ' + (answer.error || 'no answer'), 'bad');
  });
});

chrome.storage.onChanged.addListener(render);
render();
