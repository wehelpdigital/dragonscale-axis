/* The popup: connect to DS AXIS, pause or resume, check now, see what happened. */
const $ = (id) => document.getElementById(id);
const send = (msg) => new Promise((resolve) => chrome.runtime.sendMessage(msg, resolve));
const time = (ms) => new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

function note(el, text, kind) {
  el.hidden = !text;
  el.textContent = text || '';
  el.className = 'note' + (kind ? ' ' + kind : '');
}

async function render() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'enabled', 'log', 'last']);
  $('version').textContent = 'Version ' + chrome.runtime.getManifest().version;
  if (!$('serverUrl').value) $('serverUrl').value = s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '';
  const connected = !!s.token;
  const enabled = connected && s.enabled !== false;
  const last = s.last;
  const failed = last && last.kind === 'error';

  $('dot').className = 'dot' + (!connected ? '' : !enabled ? ' warn' : failed ? ' bad' : ' on');
  $('statusText').textContent = !connected ? 'Not connected' : !enabled ? 'Paused' : 'Running';
  $('lastText').textContent = last ? time(last.at) + ' · ' + last.text : (connected ? 'Waiting for the first check (within a minute).' : 'Paste your key below and press Connect.');
  $('toggle').textContent = enabled ? 'Pause' : 'Resume';
  $('toggle').disabled = !connected;
  $('runNow').disabled = !enabled;
  $('token').placeholder = connected ? 'Connected — paste a new key to replace it' : 'fbs_…';

  const log = Array.isArray(s.log) ? s.log : [];
  $('log').innerHTML = '';
  if (!log.length) {
    const li = document.createElement('li');
    li.innerHTML = '<time></time><span class="sub">Nothing yet.</span>';
    $('log').appendChild(li);
  }
  for (const entry of log.slice(0, 25)) {
    const li = document.createElement('li');
    const t = document.createElement('time');
    t.textContent = time(entry.at);
    const span = document.createElement('span');
    span.className = entry.kind;
    span.textContent = entry.text;
    li.append(t, span);
    $('log').appendChild(li);
  }
}

$('connect').addEventListener('click', async () => {
  const btn = $('connect');
  const serverUrl = $('serverUrl').value.trim().replace(/\/+$/, '');
  const token = $('token').value.trim();
  const saved = await chrome.storage.local.get(['token']);
  if (!/^https?:\/\/[^/]+/i.test(serverUrl)) return note($('connectOut'), 'Type the DS AXIS address, e.g. https://axis.example.com', 'bad');
  if (!token && !saved.token) return note($('connectOut'), 'Paste the extension key from DS AXIS > Studio > Settings.', 'bad');
  if (token && !/^fbs_[A-Za-z0-9]{20,}$/.test(token)) return note($('connectOut'), 'That is not a Facebook Sharer key (it starts with fbs_). Make one in DS AXIS > Studio > Settings > Share to my Facebook profile.', 'bad');

  btn.disabled = true;
  try {
    // Lets the worker reach DS AXIS whatever its CORS settings (asked once per address).
    const origin = new URL(serverUrl).origin + '/*';
    try { await chrome.permissions.request({ origins: [origin] }); } catch (e) { /* CORS on /api is open anyway */ }
    await chrome.storage.local.set({ serverUrl, token: token || saved.token, enabled: true });
    const answer = await send({ cmd: 'ping' });
    if (answer && answer.ok) {
      $('token').value = '';
      const d = answer.data || {};
      note($('connectOut'), 'Connected to DS AXIS as ' + (d.account || 'your account') + '.\nSharing: ' + (d.enabled ? 'on' : 'off')
        + (d.reviewFirst ? ' (you approve the words first)' : '') + ' · Hours ' + (d.hours || '') + ' · Up to ' + (d.dailyMax || 0) + ' a day', 'ok');
    } else {
      await chrome.storage.local.set({ enabled: false });
      note($('connectOut'), 'DS AXIS said: ' + ((answer && answer.error) || 'no answer'), 'bad');
    }
  } finally {
    btn.disabled = false;
    render();
  }
});

$('toggle').addEventListener('click', async () => {
  const s = await chrome.storage.local.get(['enabled']);
  await chrome.storage.local.set({ enabled: s.enabled === false });
  render();
});

$('runNow').addEventListener('click', async () => {
  const btn = $('runNow');
  btn.disabled = true;
  btn.textContent = 'Checking…';
  const answer = await send({ cmd: 'tick' });
  btn.textContent = 'Check now';
  btn.disabled = false;
  if (answer && answer.skipped === 'busy') note($('runOut'), 'A step is already running (a share or a check). It finishes on its own.', '');
  else if (answer && answer.waited !== undefined) note($('runOut'), 'Nothing to do right now.', '');
  else note($('runOut'), '', '');
  render();
});

chrome.storage.onChanged.addListener(render);
render();
