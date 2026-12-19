/*
 * DS AXIS SEO Helper - runs inside Ubersuggest's own page (world MAIN, before its scripts).
 *
 * Ubersuggest's web app loads its numbers as JSON from its own address (ubersuggest.com/api/...;
 * before 2026 neilpatel.com). This wraps fetch and XMLHttpRequest, and for each answer about
 * keywords, domains, pages, backlinks or competitors it hands a copy to content.js
 * (window.postMessage) with what the page asked (the keyword or domain, when it was posted),
 * which passes it to the extension. Nothing on the page changes; requests are never altered or
 * repeated. Sign-in, account, billing and everything else is left out here (and again by DS AXIS).
 */
(function () {
  'use strict';
  if (window.__axisSeoHooked) return;
  window.__axisSeoHooked = true;

  var MAX = 6 * 1024 * 1024;
  var SEO = /(keyword|domain|top_?pages|page_|backlink|competitor|suggest|match|traffic|overview|site_?audit)/i;
  var PRIVATE = /\/(auth|login|logout|signin|signup|register|account|accounts|user|users|me|profile|billing|subscriptions?|payments?|checkout|invoices?|notifications?|translations?|i18n|locales?|settings|tokens?|get_token|user_action|search_history|geolocation|projects?|sessions?|intercom)(\/|$)/i;

  function wanted(url) {
    try {
      var u = new URL(url, location.href);
      var host = u.hostname.toLowerCase();
      if (!(host === 'neilpatel.com' || /\.neilpatel\.com$/.test(host) || /(^|\.)ubersuggest\.com$/.test(host))) return false;
      return SEO.test(u.pathname) && !PRIVATE.test(u.pathname);
    } catch (e) { return false; }
  }

  /* What the page posted, when it is a short text (the keyword or domain it asks about). */
  function asked(body) {
    return typeof body === 'string' && body.length > 1 && body.length <= 4096 && body.charAt(0) === '{' ? body : null;
  }

  function hand(url, text, type, request) {
    try {
      if (!text || text.length < 60 || text.length > MAX) return;
      if (type && !/json/i.test(type)) return;
      var c = text.charAt(0) === '﻿' ? text.charAt(1) : text.charAt(0);
      if (c !== '{' && c !== '[') return;
      window.postMessage({ source: 'axis-seo-helper', type: 'capture', apiUrl: String(new URL(url, location.href)), body: text, request: request || null, pageUrl: location.href }, location.origin);
    } catch (e) { /* never break the page */ }
  }

  var origFetch = window.fetch;
  if (typeof origFetch === 'function') {
    window.fetch = function (input, init) {
      var url = typeof input === 'string' ? input : (input && (input.url || input.href)) || '';
      var p = origFetch.apply(this, arguments);
      if (wanted(url)) {
        var request = asked(init && init.body);
        p.then(function (res) {
          try {
            var type = res.headers.get('content-type') || '';
            if (!res.ok || !/json/i.test(type)) return;
            res.clone().text().then(function (t) { hand(res.url || url, t, type, request); }, function () {});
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
  XMLHttpRequest.prototype.send = function (body) {
    var xhr = this;
    if (wanted(xhr.__axisUrl || '')) {
      var request = asked(body);
      xhr.addEventListener('load', function () {
        try {
          if (xhr.status < 200 || xhr.status >= 300) return;
          var type = xhr.getResponseHeader('content-type') || '';
          var text = null;
          if (xhr.responseType === '' || xhr.responseType === 'text') text = xhr.responseText;
          else if (xhr.responseType === 'json' && xhr.response) text = JSON.stringify(xhr.response);
          if (text) hand(xhr.responseURL || xhr.__axisUrl, text, type || 'application/json', request);
        } catch (e) { /* ignore */ }
      });
    }
    return XS.apply(this, arguments);
  };
})();
