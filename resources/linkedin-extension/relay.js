/*
 * DS AXIS LinkedIn Assistant — passes what observe.js saw (how LinkedIn's
 * comment box posts) from LinkedIn's page to the extension. The page itself
 * cannot reach the extension; this script, in the extension's own world, can.
 */
(() => {
  if (globalThis.__axisRelay) return;
  globalThis.__axisRelay = 1;
  window.addEventListener('message', (e) => {
    if (e.source !== window || e.origin !== location.origin) return;
    const d = e.data;
    if (!d || d.__axisLearn !== 2 || !d.seen || typeof d.seen !== 'object') return;
    try { chrome.runtime.sendMessage({ cmd: 'learned-comment', sample: d.sample || null, seen: d.seen }); } catch (err) { /* the extension was reloaded: the next page load picks it up */ }
  });
})();
