/*
 * DS AXIS LinkedIn Assistant — learns how LinkedIn's own comment box posts.
 *
 * Runs in LinkedIn's page (the "main world", so it can see the page's own
 * requests) and only watches: every request still goes out exactly as LinkedIn
 * made it. When the admin posts a comment by hand, the request that carried
 * it (whatever address LinkedIn uses: /voyager/api, a GraphQL call or the
 * newer page actions) is handed to relay.js, and from there to the extension:
 *   - "sample": a copy the extension can send itself, when the body is JSON
 *     with the words and the post's id in it: the address, the headers without
 *     the session token (csrf-token) or cookies, and the body with the words as
 *     {{TEXT}}, the post id as {{THREAD}}, one-time ids as {{RANDOM:...}},
 *     mentions emptied and "comment as a company page" left out;
 *   - "seen": what the request looked like (address, LinkedIn's answer, the
 *     body's shape with every sentence replaced), shown in DS AXIS so the
 *     extension can be fixed when it could not copy the request.
 * The comment's own words never leave the page.
 */
(() => {
  if (window.__axisObserve) return;
  window.__axisObserve = 2;

  const THREAD = /^urn:li:(activity|ugcPost|share|groupPost):[\w-]+$/;
  const DROP_HEADERS = /^(csrf-token|cookie|authorization|content-length)$/i;
  const RANDOM_KEY = /tracking|token|nonce|dedupe|uuid/i;
  const ACTOR_KEY = /nonMemberActor|^actor(Urn)?$|companyActor/i;

  // What the admin last typed in a comment box (to find the request that carried it).
  let typed = '';
  let typedAt = 0;
  document.addEventListener('input', (e) => {
    try {
      const el = e.target;
      if (!el || !(el.isContentEditable || el.tagName === 'TEXTAREA')) return;
      const text = String(el.isContentEditable ? el.innerText : el.value || '').trim();
      if (text) { typed = text; typedAt = Date.now(); }
    } catch (err) { /* never disturb LinkedIn */ }
  }, true);
  const fresh = () => typed && Date.now() - typedAt < 10 * 60 * 1000;
  /** True when the body carries what was just typed (as typed, or as it looks inside JSON). */
  function carriesTyped(raw) {
    if (!fresh() || !raw) return false;
    const first = typed.split('\n')[0].slice(0, 40);
    return raw.indexOf(first) !== -1 || raw.indexOf(JSON.stringify(first).slice(1, -1)) !== -1;
  }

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

  /** The request's JSON body as a template; null when it is not a comment on a post. */
  function template(raw) {
    // an answer under a comment (it names the comment it goes under) is not how a comment on a post is sent
    if (/urn:li:(fsd_)?comment:/.test(String(raw || ''))) return null;
    let body;
    try { body = JSON.parse(raw); } catch (e) { return null; }
    if (!body || typeof body !== 'object') return null;
    let thread = null;
    let threadKey = null;
    let commentaryPath = null;
    let typedPath = null;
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
          if (fresh() && v.trim() === typed) typedPath = here;
          if (!m && !/^urn:/.test(v) && v.length > longest.length && !RANDOM_KEY.test(k) && k !== 'queryId' && k !== '$type') { longest = v; longestPath = here; }
        } else {
          visit(v, here);
        }
      }
    };
    visit(body, []);
    // the words: what was typed, else commentary.text, else the longest plain string
    const textPath = typedPath || commentaryPath || longestPath;
    if (!thread || !textPath) return null;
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
    return { body: JSON.stringify(fill(body, [])), threadKind: thread.split(':')[2], threadKey };
  }

  /** The body's shape for "seen": ids and short codes kept, every sentence (and what was typed) replaced. */
  function shape(raw) {
    let out = String(raw || '');
    if (fresh()) out = out.split(typed).join('{{TEXT}}').split(JSON.stringify(typed).slice(1, -1)).join('{{TEXT}}');
    try {
      const json = JSON.parse(out);
      const hide = (v) => {
        if (Array.isArray(v)) return v.map(hide);
        if (v && typeof v === 'object') { const o = {}; Object.keys(v).forEach((k) => { o[k] = hide(v[k]); }); return o; }
        if (typeof v === 'string' && v !== '{{TEXT}}' && !/^urn:/.test(v) && (/\s/.test(v) || v.length > 60)) return '<text, ' + v.length + ' characters>';
        return v;
      };
      out = JSON.stringify(hide(json));
    } catch (e) {
      // not JSON (a form or a page action): sentences hidden all the same
      out = out.replace(/[^"&=\n{}[\],:]{60,}/g, (m) => (/\s/.test(m) ? '<text, ' + m.length + ' characters>' : m));
    }
    return out.slice(0, 4000);
  }

  /** A body as text, whatever LinkedIn sent it as. */
  async function bodyText(body) {
    try {
      if (body == null) return null;
      if (typeof body === 'string') return body;
      if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) return body.toString();
      if (typeof FormData !== 'undefined' && body instanceof FormData) {
        const parts = [];
        body.forEach((v, k) => parts.push(encodeURIComponent(k) + '=' + (typeof v === 'string' ? encodeURIComponent(v) : '<file>')));
        return parts.join('&');
      }
      if (typeof Blob !== 'undefined' && body instanceof Blob) return body.size < 200000 ? await body.text() : null;
      if (body instanceof ArrayBuffer || ArrayBuffer.isView(body)) return new TextDecoder().decode(body);
    } catch (e) { /* unreadable */ }
    return null;
  }

  function looksLikeComment(url, raw) {
    return /comment/i.test(url) || carriesTyped(raw) || (/comment/i.test(raw || '') && /urn:li:(activity|ugcPost|share|groupPost)/.test(raw || ''));
  }

  function learn(method, url, headers, raw, status, contentType) {
    try {
      if (method !== 'POST' && method !== 'PUT') return;
      const u = new URL(url, location.origin);
      if (u.origin !== location.origin || typeof raw !== 'string' || raw.length > 200000) return;
      if (!looksLikeComment(u.pathname + u.search, raw)) return;
      const path = u.pathname + u.search;
      const ok = status >= 200 && status < 300;
      const t = ok ? template(raw) : null;
      const sample = t ? { path, headers: plainHeaders(headers), body: t.body, threadKind: t.threadKind, threadKey: t.threadKey, page: location.pathname, at: Date.now() } : null;
      const seen = { path: path.slice(0, 400), method, status, contentType: String(contentType || '').slice(0, 120), headerNames: Object.keys(plainHeaders(headers)).slice(0, 30),
        body: shape(raw), typed: carriesTyped(raw), copied: !!sample, page: location.pathname.slice(0, 200), at: Date.now() };
      window.postMessage({ __axisLearn: 2, sample, seen }, location.origin);
    } catch (e) { /* watching must never disturb LinkedIn */ }
  }

  /** Only while a comment is being written (or the address says comment): nothing else is read. */
  const worthReading = (url) => fresh() || /comment/i.test(url);

  const realFetch = window.fetch;
  window.fetch = function (input, init) {
    let watch = null;
    try {
      const isRequest = typeof Request !== 'undefined' && input instanceof Request;
      const url = typeof input === 'string' ? input : (input && input.url) || String(input || '');
      const method = String((init && init.method) || (isRequest && input.method) || 'GET').toUpperCase();
      if ((method === 'POST' || method === 'PUT') && worthReading(url)) {
        const headers = (init && init.headers) || (isRequest ? input.headers : null);
        // a copy of the body before LinkedIn's request uses it up
        const body = init && init.body != null ? bodyText(init.body) : isRequest ? input.clone().text().catch(() => null) : Promise.resolve(null);
        watch = { url, method, headers, body };
      }
    } catch (e) { watch = null; }
    const answer = realFetch.apply(this, arguments);
    if (watch) {
      Promise.all([watch.body, answer]).then(([raw, res]) => {
        if (raw) learn(watch.method, watch.url, watch.headers, raw, res.status, plainHeaders(watch.headers)['content-type'] || '');
      }).catch(() => {});
    }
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
      if (a && (a.method === 'POST' || a.method === 'PUT') && body != null && worthReading(a.url)) {
        const read = bodyText(body);
        this.addEventListener('load', () => { read.then((raw) => { if (raw) learn(a.method, a.url, a.headers, raw, this.status, a.headers['content-type']); }); });
      }
    } catch (e) { /* ignore */ }
    return realSend.apply(this, arguments);
  };
})();
