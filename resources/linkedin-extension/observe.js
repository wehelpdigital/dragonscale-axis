/*
 * DS AXIS LinkedIn Assistant — learns how LinkedIn's own comment box posts.
 *
 * Runs in LinkedIn's page (the "main world", so it can see the page's own
 * requests) and only watches: every request still goes out exactly as LinkedIn
 * made it. When the admin posts a comment on a post by hand and LinkedIn takes
 * it, the request's shape is handed to relay.js (and from there to the
 * extension), so the extension's comments can go out the same way:
 *   - the address (always LinkedIn's own /voyager/api),
 *   - the headers, without the session token (csrf-token) or cookies,
 *   - the body, with the words replaced by {{TEXT}}, the post's id by
 *     {{THREAD}}, one-time ids by {{RANDOM:...}}, and mentions or "comment as
 *     a company page" left out.
 * The comment's own words never leave the page.
 */
(() => {
  if (window.__axisObserve) return;
  window.__axisObserve = 1;

  const THREAD = /^urn:li:(activity|ugcPost|share|groupPost):[\w-]+$/;
  const DROP_HEADERS = /^(csrf-token|cookie|authorization|content-length)$/i;
  const RANDOM_KEY = /tracking|token|nonce|dedupe|uuid/i;
  const ACTOR_KEY = /nonMemberActor|^actor(Urn)?$|companyActor/i;

  function plainHeaders(h) {
    const out = {};
    if (!h) return out;
    try {
      if (typeof Headers !== 'undefined' && h instanceof Headers) h.forEach((v, k) => { out[k.toLowerCase()] = String(v); });
      else if (Array.isArray(h)) h.forEach(([k, v]) => { out[String(k).toLowerCase()] = String(v); });
      else Object.keys(h).forEach((k) => { out[k.toLowerCase()] = String(h[k]); });
    } catch (e) { /* unreadable headers: none */ }
    Object.keys(out).forEach((k) => { if (DROP_HEADERS.test(k)) delete out[k]; });
    return out;
  }

  /** The request's body as a template; null when it is not a comment on a post. */
  function template(raw) {
    let body;
    try { body = JSON.parse(raw); } catch (e) { return null; }
    if (!body || typeof body !== 'object') return null;
    let thread = null;
    let threadKey = null;
    let commentaryPath = null;
    let longestPath = null;
    let longest = '';
    const visit = (node, path) => {
      if (Array.isArray(node)) { node.forEach((v, i) => visit(v, path.concat(i))); return; }
      if (!node || typeof node !== 'object') return;
      for (const k of Object.keys(node)) {
        const v = node[k];
        const here = path.concat(k);
        if (ACTOR_KEY.test(k)) { delete node[k]; continue; }
        if (/^attributes(V2)?$/.test(k) && Array.isArray(v)) { node[k] = []; continue; }
        if (typeof v === 'string') {
          const m = v.match(THREAD);
          if (m && (!thread || k === 'threadUrn')) { thread = v; threadKey = k; }
          if (k === 'text' && path[path.length - 1] === 'commentary') commentaryPath = here;
          if (!m && !/^urn:/.test(v) && v.length > longest.length && !RANDOM_KEY.test(k) && k !== 'queryId' && k !== '$type') { longest = v; longestPath = here; }
        } else {
          visit(v, here);
        }
      }
    };
    visit(body, []);
    // the words: commentary.text when LinkedIn names it so, else the longest plain string
    const textPath = commentaryPath || longestPath;
    if (!thread || !textPath) return null;
    const kind = thread.split(':')[2];
    const fill = (node, path) => {
      if (Array.isArray(node)) { node.forEach((v, i) => { node[i] = fill(v, path.concat(i)); }); return node; }
      if (node && typeof node === 'object') { Object.keys(node).forEach((k) => { node[k] = fill(node[k], path.concat(k)); }); return node; }
      if (typeof node !== 'string') return node;
      if (path.join('.') === textPath.join('.')) return '{{TEXT}}';
      if (node === thread) return '{{THREAD}}';
      const key = String(path[path.length - 1]);
      if (RANDOM_KEY.test(key)) return /^[0-9a-f]{8}-[0-9a-f]{4}-/i.test(node) ? '{{RANDOM:uuid}}' : '{{RANDOM:' + node.length + '}}';
      return node;
    };
    return { body: JSON.stringify(fill(body, [])), threadKind: kind, threadKey };
  }

  function learn(method, url, headers, raw, status) {
    try {
      if (method !== 'POST' || !(status >= 200 && status < 300) || typeof raw !== 'string' || raw.length > 20000) return;
      const u = new URL(url, location.origin);
      if (u.origin !== location.origin || !u.pathname.startsWith('/voyager/api/')) return;
      if (!/comment/i.test(u.pathname + u.search) && !/"commentary"/.test(raw)) return;
      const t = template(raw);
      if (!t) return;
      const sample = { path: u.pathname.slice('/voyager/api'.length) + u.search, headers: plainHeaders(headers), body: t.body, threadKind: t.threadKind, threadKey: t.threadKey, page: location.pathname, at: Date.now() };
      window.postMessage({ __axisLearn: 1, sample }, location.origin);
    } catch (e) { /* watching must never disturb LinkedIn */ }
  }

  const realFetch = window.fetch;
  window.fetch = function (input, init) {
    const answer = realFetch.apply(this, arguments);
    try {
      const url = typeof input === 'string' ? input : (input && input.url) || String(input || '');
      const method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
      const raw = init && typeof init.body === 'string' ? init.body : null;
      if (method === 'POST' && raw && /\/voyager\/api\//.test(url)) {
        const headers = (init && init.headers) || (input && input.headers);
        answer.then((res) => learn(method, url, headers, raw, res.status)).catch(() => {});
      }
    } catch (e) { /* never disturb LinkedIn */ }
    return answer;
  };

  const xhr = XMLHttpRequest.prototype;
  const realOpen = xhr.open;
  const realSetHeader = xhr.setRequestHeader;
  const realSend = xhr.send;
  xhr.open = function (method, url) {
    try { this.__axis = { method: String(method || 'GET').toUpperCase(), url: String(url || ''), headers: {} }; } catch (e) { /* ignore */ }
    return realOpen.apply(this, arguments);
  };
  xhr.setRequestHeader = function (k, v) {
    try { if (this.__axis) this.__axis.headers[String(k).toLowerCase()] = String(v); } catch (e) { /* ignore */ }
    return realSetHeader.apply(this, arguments);
  };
  xhr.send = function (body) {
    try {
      const a = this.__axis;
      if (a && a.method === 'POST' && typeof body === 'string' && /\/voyager\/api\//.test(a.url)) {
        this.addEventListener('load', () => learn(a.method, a.url, a.headers, body, this.status));
      }
    } catch (e) { /* ignore */ }
    return realSend.apply(this, arguments);
  };
})();
