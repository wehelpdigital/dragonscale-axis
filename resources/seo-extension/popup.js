/* The popup: connect to DS AXIS, pause the queued look-ups, see what was sent lately. */
const $ = (id) => document.getElementById(id);
const send = (msg) => new Promise((resolve) => chrome.runtime.sendMessage(msg, (answer) => resolve(answer || { ok: false, error: 'No answer from the extension.' })));
const ago = (ms) => {
  const s = Math.max(0, Math.round((Date.now() - ms) / 1000));
  if (s < 60) return 'just now';
  if (s < 3600) return Math.round(s / 60) + ' min ago';
  if (s < 86400) return Math.round(s / 3600) + ' h ago';
  return new Date(ms).toLocaleDateString([], { month: 'short', day: 'numeric' });
};

function note(el, text, kind) {
  el.hidden = !text;
  el.textContent = text || '';
  el.className = 'note' + (kind ? ' ' + kind : '');
}

async function render() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'recent', 'sent', 'jobsPaused', 'lastError', 'job', 'latest', 'jobsOnServer']);
  const version = chrome.runtime.getManifest().version;
  $('version').textContent = 'Version ' + version + (s.latest && s.latest !== version ? ' · ' + s.latest + ' is out (download it again in SEO Manager > Settings)' : '');
  if (!$('serverUrl').value) $('serverUrl').value = s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '';
  const connected = !!s.token;
  $('dot').className = 'dot' + (connected ? (s.lastError ? ' bad' : ' on') : '');
  $('statusText').textContent = connected ? (s.lastError ? 'Connected, with a problem' : 'Connected') : 'Not connected';
  let more = connected ? (s.lastError ? s.lastError : (typeof s.sent === 'number' ? s.sent + ' answer(s) sent from this Chrome' : 'Ready')) : 'Paste your key below and press Connect.';
  if (s.job) more += ' · Looking up "' + (s.job.query || '') + '" now';
  if (connected && s.jobsOnServer === false) more += ' · Queued look-ups are turned off in SEO Manager > Settings';
  $('statusMore').textContent = more;
  $('jobsOn').checked = !s.jobsPaused;
  $('openAxis').disabled = !s.serverUrl;
  $('token').placeholder = connected ? 'Connected — paste a new key to replace it' : 'seo_…';

  const list = Array.isArray(s.recent) ? s.recent : [];
  const ol = $('recent');
  ol.innerHTML = '';
  if (!list.length) {
    const li = document.createElement('li');
    const span = document.createElement('span');
    span.className = 'sub';
    span.textContent = 'Nothing sent from this Chrome yet. Open a page in Ubersuggest.';
    li.appendChild(span);
    ol.appendChild(li);
  }
  for (const r of list.slice(0, 10)) {
    const li = document.createElement('li');
    const b = document.createElement('span');
    b.textContent = (r.label || 'Data') + (r.query ? ': ' + r.query : '');
    const t = document.createElement('time');
    t.textContent = ago(r.at);
    const cat = document.createElement('span');
    cat.className = 'cat';
    cat.textContent = (r.rows || 0) + ' rows' + (r.site ? ' · ' + r.site : '');
    li.append(b, t, cat);
    ol.appendChild(li);
  }
}

$('connect').addEventListener('click', async () => {
  const btn = $('connect');
  const serverUrl = $('serverUrl').value.trim().replace(/\/+$/, '');
  const token = $('token').value.trim();
  const saved = await chrome.storage.local.get(['token', 'serverUrl']);
  if (!/^https?:\/\/[^/]+/i.test(serverUrl)) return note($('connectOut'), 'Type the DS AXIS address, e.g. https://axis.example.com', 'bad');
  if (!token && !saved.token) return note($('connectOut'), 'Paste the extension key from DS AXIS > SEO Manager > Settings.', 'bad');
  if (token && !/^seo_[A-Za-z0-9]{20,}$/.test(token)) return note($('connectOut'), 'That is not an SEO Helper key (it starts with seo_). Make one in DS AXIS > SEO Manager > Settings > Make a key.', 'bad');

  btn.disabled = true;
  try {
    await chrome.storage.local.set({ serverUrl, token: token || saved.token });
    const answer = await send({ cmd: 'ping' });
    if (answer.ok) {
      $('token').value = '';
      await chrome.storage.local.set({ lastError: null });
      note($('connectOut'), 'Connected to DS AXIS. Open a page in Ubersuggest and its data comes into SEO Manager.', 'ok');
    } else {
      // a wrong key is not kept: the one before goes on working
      await chrome.storage.local.set({ serverUrl: saved.serverUrl || serverUrl });
      if (saved.token) await chrome.storage.local.set({ token: saved.token }); else await chrome.storage.local.remove('token');
      note($('connectOut'), 'DS AXIS said: ' + (answer.error || 'no answer'), 'bad');
    }
  } finally {
    btn.disabled = false;
    render();
  }
});

$('jobsOn').addEventListener('change', async (e) => {
  await chrome.storage.local.set({ jobsPaused: !e.target.checked });
  if (e.target.checked) send({ cmd: 'pollNow' });
});

$('openUb').addEventListener('click', async () => {
  const s = await chrome.storage.local.get(['ubBase']);
  chrome.tabs.create({ url: s.ubBase || 'https://app.neilpatel.com/en/ubersuggest' });
  window.close();
});

$('openAxis').addEventListener('click', async () => {
  await send({ cmd: 'openAxis' });
  window.close();
});

// fresh status each time the popup opens
chrome.storage.local.get(['token']).then((s) => {
  if (!s.token) return;
  send({ cmd: 'ping' }).then(async (answer) => {
    await chrome.storage.local.set({ lastError: answer.ok ? null : answer.error || 'error' });
    if (!answer.ok) note($('statusOut'), 'DS AXIS said: ' + (answer.error || 'no answer'), 'bad');
  });
});

chrome.storage.onChanged.addListener(render);
render();
