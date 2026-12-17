/*
 * DS AXIS SEO Helper - runs inside Ubersuggest's own page (world MAIN, before its scripts).
 *
 * Ubersuggest's web app loads its numbers as JSON from its own servers. This wraps fetch and
 * XMLHttpRequest, and for each JSON answer from a neilpatel.com / ubersuggest.com address it
 * hands a copy to content.js (window.postMessage), which passes it to the extension. Nothing
 * on the page changes; requests are never altered or repeated. Sign-in, account, billing
 * and similar answers are left out here (and again by DS AXIS).
 */
(function () {
  'use strict';
  if (window.__axisSeoHooked) return;
  window.__axisSeoHooked = true;

  var MAX = 6 * 1024 * 1024;
  var PRIVATE = /\/(auth|login|logout|signin|signup|register|account|accounts|user|users|me|profile|billing|subscriptions?|payments?|checkout|invoices?|notifications?|translations?|i18n|locales?|settings|tokens?|sessions?|intercom)(\/|$)/i;

  function wanted(url) {
    try {
      var u = new URL(url, location.href);
      var host = u.hostname.toLowerCase();
      if (!(host === 'neilpatel.com' || /\.neilpatel\.com$/.test(host) || /(^|\.)ubersuggest\.com$/.test(host))) return false;
      return !PRIVATE.test(u.pathname);
    } catch (e) { return false; }
  }

  function hand(url, text, type) {
    try {
      if (!text || text.length < 60 || text.length > MAX) return;
      if (type && !/json/i.test(type)) return;
      var c = text.charAt(0) === '﻿' ? text.charAt(1) : text.charAt(0);
      if (c !== '{' && c !== '[') return;
      window.postMessage({ source: 'axis-seo-helper', type: 'capture', apiUrl: String(new URL(url, location.href)), body: text, pageUrl: location.href }, location.origin);
    } catch (e) { /* never break the page */ }
  }

  var origFetch = window.fetch;
  if (typeof origFetch === 'function') {
    window.fetch = function (input, init) {
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var p = origFetch.apply(this, arguments);
      if (wanted(url)) {
        p.then(function (res) {
          try {
            var type = res.headers.get('content-type') || '';
            if (!res.ok || !/json/i.test(type)) return;
            res.clone().text().then(function (t) { hand(res.url || url, t, type); }, function () {});
          } catch (e) { /* ignore */ }
        }, function () {});
      }
      return p;
    };
  }

  var XO = XMLHttpRequest.prototype.open;
  var XS = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (method, url) {
    this.__axisUrl = url;
    return XO.apply(this, arguments);
  };
  XMLHttpRequest.prototype.send = function () {
    var xhr = this;
    if (wanted(xhr.__axisUrl || '')) {
      xhr.addEventListener('load', function () {
        try {
          if (xhr.status < 200 || xhr.status >= 300) return;
          var type = xhr.getResponseHeader('content-type') || '';
          var text = null;
          if (xhr.responseType === '' || xhr.responseType === 'text') text = xhr.responseText;
          else if (xhr.responseType === 'json' && xhr.response) text = JSON.stringify(xhr.response);
          if (text) hand(xhr.responseURL || xhr.__axisUrl, text, type || 'application/json');
        } catch (e) { /* ignore */ }
      });
    }
    return XS.apply(this, arguments);
  };
})();
