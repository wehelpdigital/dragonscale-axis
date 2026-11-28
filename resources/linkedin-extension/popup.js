/* The popup: connect to DS AXIS, pause or resume, run a step, test LinkedIn, see what happened. */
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
  $('token').placeholder = connected ? 'Connected — paste a new key to replace it' : 'lia_…';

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
  if (!token && !saved.token) return note($('connectOut'), 'Paste the extension key from DS AXIS > LinkedIn > Settings.', 'bad');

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
      note($('connectOut'), 'Connected to DS AXIS as ' + (d.account || 'your account') + '.\nOutreach: ' + (d.outreachEnabled ? 'on' : 'off')
        + ' · Comment replies: ' + (d.commentsEnabled ? 'on' : 'off') + ' · Active hours ' + (d.activeHours || ''), 'ok');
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
  btn.textContent = 'Working…';
  const answer = await send({ cmd: 'tick' });
  btn.textContent = 'Run a step now';
  btn.disabled = false;
  if (answer && answer.skipped === 'busy') note($('testOut'), 'A step is already running.', '');
  render();
});

$('testLi').addEventListener('click', async () => {
  const btn = $('testLi');
  btn.disabled = true;
  note($('testOut'), 'Asking LinkedIn who is signed in…', '');
  const answer = await send({ cmd: 'test-linkedin' });
  btn.disabled = false;
  if (answer && answer.ok && answer.result) {
    const r = answer.result;
    note($('testOut'), 'LinkedIn answers: signed in as ' + [r.firstName, r.lastName].filter(Boolean).join(' ') + (r.publicId ? ' (linkedin.com/in/' + r.publicId + ')' : '') + '.', 'ok');
  } else {
    note($('testOut'), 'LinkedIn did not answer: ' + ((answer && answer.error && answer.error.message) || 'open linkedin.com in a tab and sign in.'), 'bad');
  }
});

chrome.storage.onChanged.addListener(render);
render();
