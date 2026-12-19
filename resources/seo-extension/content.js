/*
 * DS AXIS SEO Helper - the bridge on Ubersuggest's pages (isolated world). inject.js posts
 * each JSON answer Ubersuggest loads; this passes it to the extension's worker, which sends
 * it to DS AXIS, and shows a small note in the corner when DS AXIS kept something.
 */
(function () {
  'use strict';
  let box = null;
  let hideAt = 0;

  function note(text, bad) {
    if (!document.body) return;
    if (!box) {
      box = document.createElement('div');
      box.setAttribute('role', 'status');
      box.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:2147483646;max-width:320px;padding:9px 12px;border-radius:9px;'
        + 'font:13px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.18);pointer-events:none;transition:opacity .2s';
      document.body.appendChild(box);
    }
    box.style.background = bad ? '#fff1f0' : '#1f2430';
    box.style.color = bad ? '#b42318' : '#ffffff';
    box.textContent = text;
    box.style.opacity = '1';
    hideAt = Date.now() + 4000;
    setTimeout(() => { if (Date.now() >= hideAt && box) box.style.opacity = '0'; }, 4100);
  }

  window.addEventListener('message', (e) => {
    if (e.source !== window || !e.data || e.data.source !== 'axis-seo-helper' || e.data.type !== 'capture') return;
    const d = e.data;
    try {
      chrome.runtime.sendMessage({ cmd: 'capture', apiUrl: String(d.apiUrl || ''), pageUrl: String(d.pageUrl || location.href), body: String(d.body || ''), request: d.request ? String(d.request) : null }, (answer) => {
        if (chrome.runtime.lastError || !answer) return;
        if (answer.ok && answer.kept) note('DS AXIS kept: ' + answer.kept);
        else if (!answer.ok && answer.error && answer.loud) note('DS AXIS SEO Helper: ' + answer.error, true);
      });
    } catch (err) { /* the extension was reloaded: this page needs a refresh */ }
  });
})();
