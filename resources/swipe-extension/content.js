/*
 * DS AXIS Swipe File — the Save button on posts (2026-12-16).
 *
 * Point at a post on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit,
 * Pinterest or Threads and a round Save button shows on it. Press it: a small
 * panel asks for the category (or a new one) and a note; Save reads the post
 * (its address, author, words, picture, date and counts, as this page shows
 * them; "See more" is opened first), takes a picture of it, and sends both to
 * DS AXIS through background.js. Shift + click saves straight into the last
 * category. A post saved before shows a tick and opens with its category and
 * note, to change them.
 *
 * On any other site (the right-click menu, Alt+Shift+S, the toolbar button)
 * the page, the link, the picture or the words picked are saved instead.
 *
 * Everything on the page lives in one closed shadow root, so the site's styles
 * never touch it and it never touches the site's; typing in the panel never
 * reaches the site's keyboard shortcuts. It reads the page and presses only
 * "See more"; it never posts, likes or follows anything.
 */
(() => {
  'use strict';

  const alive = () => { try { return !!(chrome.runtime && chrome.runtime.id); } catch (e) { return false; } };
  if (typeof window.__axisSwipeAlive === 'function' && window.__axisSwipeAlive()) return;
  window.__axisSwipeAlive = alive;
  // a copy left from before the extension was updated: its button goes
  document.querySelectorAll('axis-swipe-root').forEach((n) => n.remove());

  // ---------------------------------------------------------------- helpers

  const ICON_SAVE = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6.5 3h11a1.5 1.5 0 0 1 1.5 1.5V21l-7-4.4L5 21V4.5A1.5 1.5 0 0 1 6.5 3z"/><path d="M12 7.5v6M9 10.5h6"/></svg>';
  const ICON_DONE = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
  const ICON_DONE_SMALL = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
  const ICON_X = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';

  const norm =(s) => String(s == null ? '' : s).replace(/\s+/g, ' ').trim();
  const lines = (s) => String(s == null ? '' : s).replace(/\r/g, '').replace(/[ \t ]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
  const textIn = (el) => (el ? lines(el.innerText || el.textContent || '') : '');
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const frame = () => new Promise((r) => requestAnimationFrame(() => r()));
  const abs = (href) => {
    if (!href) return null;
    try {
      const u = new URL(href, location.href);
      return /^https?:$/.test(u.protocol) ? u.href : null;
    } catch (e) {
      return null;
    }
  };
  const big = (el, w, h) => {
    const r = el.getBoundingClientRect();
    return r.width >= (w || 240) && r.height >= (h || 90);
  };
  /** Inside another `nest` (a comment, a quoted post) within `root`. */
  const nestedIn = (el, root, nest) => {
    const n = el.closest(nest);
    return !!n && n !== root && root.contains(n);
  };
  const first = (root, sel, nest) => {
    for (const el of root.querySelectorAll(sel)) if (!nest || !nestedIn(el, root, nest)) return el;
    return null;
  };
  /** The first of `sels` found in `root`, tried in this order (a list in one querySelector goes by the page's order); `named`: only one with words. */
  const pick = (root, sels, named) => {
    for (const s of sels) {
      for (const el of root.querySelectorAll(s)) {
        if (!named || norm(el.textContent)) return el;
      }
    }
    return null;
  };
  const attr = (el, name) => (el ? el.getAttribute(name) || '' : '');
  const safe = (fn, fallback) => {
    try {
      const v = fn();
      return v === undefined ? fallback : v;
    } catch (e) {
      return fallback;
    }
  };

  /** The longest text among `sel` in `root` (not in a nested `nest`, not in `skip`). */
  function longest(root, sel, nest, skip) {
    let best = '';
    for (const el of root.querySelectorAll(sel)) {
      if (nest && nestedIn(el, root, nest)) continue;
      if (skip && el.closest(skip)) continue;
      const t = textIn(el);
      if (t.length > best.length && t.length < 20000) best = t;
    }
    return best;
  }

  /** The biggest picture shown in `root` (a profile picture is never big enough). */
  function bigImage(root, o) {
    o = o || {};
    let best = null;
    let area = 0;
    let n = 0;
    for (const img of root.querySelectorAll('img')) {
      if (o.nest && nestedIn(img, root, o.nest)) continue;
      if (o.skip && o.skip(img)) continue;
      const r = img.getBoundingClientRect();
      if (r.width < (o.min || 130) || r.height < (o.min || 100)) continue;
      const src = img.currentSrc || img.src || '';
      if (!/^https:\/\//.test(src)) continue;
      n++;
      if (r.width * r.height > area) {
        area = r.width * r.height;
        best = src;
      }
    }
    return { src: best, count: n };
  }

  const hasVideo = (root, nest) => Array.from(root.querySelectorAll('video')).some((v) => !nest || !nestedIn(v, root, nest));

  /** Presses the "See more" of the post's words (buttons only, never a link), then waits for the words. */
  async function expand(root, re, nest) {
    let pressed = false;
    for (const el of root.querySelectorAll('[role="button"], button')) {
      if (nest && nestedIn(el, root, nest)) continue;
      if (el.closest('a[href]')) continue;
      const t = norm(el.innerText || el.textContent);
      if (!t || t.length > 30 || !re.test(t)) continue;
      try {
        el.click();
        pressed = true;
      } catch (e) { /* the next one */ }
    }
    if (pressed) await sleep(450);
  }

  /** Mouse over an element (Facebook fills a post's time link in only then). */
  function hoverOver(el) {
    const r = el.getBoundingClientRect();
    const at = { bubbles: true, cancelable: true, composed: true, view: window, clientX: r.left + r.width / 2, clientY: r.top + r.height / 2 };
    el.dispatchEvent(new PointerEvent('pointerover', Object.assign({ pointerType: 'mouse' }, at)));
    el.dispatchEvent(new MouseEvent('mouseover', at));
    el.dispatchEvent(new MouseEvent('mousemove', at));
    el.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
  }

  const NUM = '(\\d[\\d.,]*\\s?[KkMmBb]?)';
  const STAT_WORDS = {
    likes: new RegExp(NUM + '\\s+(?:likes?|reactions?)\\b', 'i'),
    comments: new RegExp(NUM + '\\s+(?:comments?|komento)\\b', 'i'),
    shares: new RegExp(NUM + '\\s+shares?\\b', 'i'),
    reposts: new RegExp(NUM + '\\s+reposts?\\b', 'i'),
    views: new RegExp(NUM + '\\s+(?:views?|plays?)\\b', 'i'),
  };
  function statsIn(text, only) {
    const out = {};
    for (const k of Object.keys(STAT_WORDS)) {
      if (only && !only.includes(k)) continue;
      const m = String(text || '').match(STAT_WORDS[k]);
      if (m) out[k] = m[1].replace(/\s/g, '');
    }
    return out;
  }

  /** The page's own description (any site). */
  const meta = (name) => attr(document.querySelector('meta[property="' + name + '"], meta[name="' + name + '"]'), 'content');

  function platformOfUrl(u) {
    let host = '';
    try { host = new URL(u).hostname; } catch (e) { return 'web'; }
    for (const s of SITES) if (s.hosts.test(host)) return s.id;
    return 'web';
  }

  // ---------------------------------------------------------------- the sites

  const TIME_TEXT = /^(\d+\s*[smhdwy]|\d+\s*(min|mins|hr|hrs|minutes?|hours?|days?|weeks?|araw|oras|minuto)( ago)?|just now|ngayon lang|yesterday|kahapon|.*\bat \d{1,2}:\d{2}.*|.*\d{1,2}:\d{2}\s*(am|pm).*|(january|february|march|april|may|june|july|august|september|october|november|december) \d{1,2}.*)$/i;

  const facebook = {
    id: 'facebook', hosts: /(^|\.)facebook\.com$/, top: 56,
    post(el) {
      // the outermost article that is not a comment (a shared post's own box is inside its sharer's)
      let best = null;
      for (let a = el.closest('[role="article"]'); a; a = a.parentElement && a.parentElement.closest('[role="article"]')) {
        if (!/^(comment|reply|komento|tugon|sagot)\b/i.test(attr(a, 'aria-label'))) best = a;
      }
      if (!best) best = el.closest('[aria-posinset], [data-pagelet^="FeedUnit"]');
      if (!best) {
        const feed = el.closest('[role="feed"]');
        if (feed) for (let c = el; c && c !== feed; c = c.parentElement) if (c.parentElement === feed) best = c;
      }
      return best && big(best) ? best : null;
    },
    urlOf(post) {
      const links = Array.from(post.querySelectorAll('a[href]')).filter((a) => !nestedIn(a, post, '[role="article"]') && !/comment_id=/.test(a.href));
      const strong = links.find((a) => /\/(posts|permalink|videos|reel)\/|story_fbid=|\/groups\/[^/]+\/(posts|permalink)\/|\/watch\/?\?v=|\/share\/[prv]\//.test(a.href));
      if (strong) return strong.href;
      const photo = links.find((a) => /\/photo(\.php)?\/?\?fbid=|\/photos\//.test(a.href));
      if (photo) return photo.href;
      return /\/(posts|permalink|videos|reel)\/|story_fbid=/.test(location.href) ? location.href : null;
    },
    async read(post) {
      const nest = '[role="article"]';
      await expand(post, /^(…\s*)?(see more|tingnan ang higit pa|higit pa)$/i, nest);
      let url = this.urlOf(post);
      if (!url) {
        // its time link gets its address when the mouse comes over it
        const anchors = Array.from(post.querySelectorAll('a')).filter((a) => !nestedIn(a, post, nest));
        const timeish = anchors.filter((a) => !a.getAttribute('href') || a.getAttribute('href') === '#' || TIME_TEXT.test(norm(attr(a, 'aria-label'))) || TIME_TEXT.test(norm(a.textContent)));
        for (const a of (timeish.length ? timeish : anchors).slice(0, 8)) {
          hoverOver(a);
          await sleep(120);
        }
        await sleep(350);
        url = this.urlOf(post);
      }
      const msg = first(post, '[data-ad-rendering-role="story_message"], [data-ad-preview="message"], [data-ad-comet-preview="message"]', nest);
      const text = msg ? textIn(msg) : longest(post, 'div[dir="auto"]', nest, 'h2, h3, h4, [role="button"]');
      const who = first(post, '[data-ad-rendering-role="profile_name"] a[href], h2 a[href], h3 a[href], h4 a[href], strong a[href]', nest);
      let authorUrl = who ? abs(who.href) : null;
      if (authorUrl) {
        const u = new URL(authorUrl);
        authorUrl = u.origin + u.pathname + (u.pathname === '/profile.php' && u.searchParams.get('id') ? '?id=' + u.searchParams.get('id') : '');
      }
      const img = bigImage(post, { nest });
      const isLink = !!first(post, 'a[href*="l.facebook.com/l.php"]', nest);
      return {
        url, authorName: who ? norm(who.textContent) : null, authorUrl, text,
        mediaType: hasVideo(post, nest) ? 'video' : img.count > 1 ? 'photos' : img.count ? 'image' : isLink ? 'link' : 'text',
        mediaUrl: img.src, stats: statsIn(textIn(post).slice(-600), ['comments', 'shares', 'views']),
      };
    },
  };

  const instagram = {
    id: 'instagram', hosts: /(^|\.)instagram\.com$/, top: 0,
    post(el) {
      const a = el.closest('article');
      return a && big(a, 240, 200) ? a : null;
    },
    urlOf(post) {
      const one = (h) => {
        const m = String(h || '').match(/\/(p|reel)\/([A-Za-z0-9_-]+)/);
        return m ? 'https://www.instagram.com/' + m[1] + '/' + m[2] + '/' : null;
      };
      for (const a of post.querySelectorAll('a[href*="/p/"], a[href*="/reel/"]')) {
        const u = one(a.getAttribute('href'));
        if (u) return u;
      }
      return one(location.pathname);
    },
    async read(post) {
      await expand(post, /^(…\s*|\.\.\.\s*)?more$/i);
      const header = post.querySelector('header') || post;
      const who = Array.from(header.querySelectorAll('a[href^="/"]')).find((a) => norm(a.textContent) && !/\/(p|reel|reels|explore|stories)\//.test(attr(a, 'href')));
      const cap = post.querySelector('h1');
      const text = cap ? textIn(cap) : longest(post, 'span[dir="auto"], div[dir="auto"]', null, 'header, ul ul, time');
      const img = bigImage(post, { skip: (i) => /profile picture|larawan sa profile/i.test(attr(i, 'alt')) });
      const carousel = !!post.querySelector('button[aria-label="Next"], button[aria-label="Go back"]') || img.count > 1;
      const t = post.querySelector('time[datetime]');
      return {
        url: this.urlOf(post), authorName: who ? norm(who.textContent) : null, authorUrl: who ? abs(who.getAttribute('href')) : null, text,
        mediaType: hasVideo(post) ? 'video' : carousel ? 'photos' : img.count ? 'image' : 'text', mediaUrl: img.src,
        postedAt: attr(t, 'datetime') || null, stats: statsIn(textIn(post), ['likes', 'views', 'comments']),
      };
    },
  };

  // LinkedIn's classic feed marks each post with its id (data-urn). The newer feed (rolled out account by
  // account since 2026-09) has no id, no role="article" and no readable class names on a post: a post is a
  // list item (componentkey="update-card…") holding one "Open control menu for post by <name>" button, its
  // words are in [data-testid="expandable-text-box"], and its id, when the page shows it at all, is in a link
  // to the post or its analytics, or in its comments' keys ("replaceableComment_urn:li:comment:(activity:1,2)").
  const LI_POST = '[data-urn^="urn:li:activity:"], [data-id^="urn:li:activity:"], [data-urn^="urn:li:ugcPost:"], [data-urn^="urn:li:share:"], [data-id^="urn:li:aggregate:"]';
  const LI_MENU = 'button[aria-label^="Open control menu for post"]';
  // a comment inside a post (not "commentary": that is the post's own words)
  const LI_COMMENT = '[componentkey^="replaceableComment_"], [componentkey*="urn:li:comment:"], article.comments-comment-entity, .comments-comments-list';
  const liKind = (t) => (String(t).toLowerCase() === 'ugcpost' ? 'ugcPost' : String(t).toLowerCase());
  const LI_URN = /urn(?::|%3A)li(?::|%3A)(activity|ugcPost|share)(?::|%3A)(\d{15,})/i;
  const liFound = new WeakMap();
  const linkedin = {
    id: 'linkedin', hosts: /(^|\.)linkedin\.com$/, top: 52,
    post(el) {
      const p = el.closest(LI_POST) || el.closest('.feed-shared-update-v2');
      if (p && big(p, 240, 80)) return p;
      // the newer feed
      const card = el.closest('[componentkey^="update-card"]');
      if (card && big(card, 240, 80)) return card;
      for (let li = el.closest('[role="listitem"]'); li; li = li.parentElement && li.parentElement.closest('[role="listitem"]')) {
        if (li.querySelector(LI_MENU) && big(li, 240, 80)) return li;
      }
      // else the highest box over the mouse that holds one post's menu button (worked out once a second per element)
      const kept = liFound.get(el);
      if (kept && Date.now() - kept.at < 1000) return kept.post;
      let best = null;
      if (document.querySelector(LI_MENU)) {
        for (let c = el; c && c !== document.body && c !== document.documentElement; c = c.parentElement) {
          const n = c.querySelectorAll(LI_MENU).length;
          if (n > 1) break;
          if (n === 1) best = c;
        }
      }
      const post = best && big(best, 240, 80) ? best : null;
      liFound.set(el, { at: Date.now(), post });
      return post;
    },
    classic(post) {
      return post.matches(LI_POST) || post.matches('.feed-shared-update-v2') || !!post.querySelector('.update-components-actor, .feed-shared-actor');
    },
    urnOf(post) {
      const own = (attr(post, 'data-urn') + ' ' + attr(post, 'data-id')).match(/urn:li:(activity|ugcPost|share):\d+/);
      if (own) return own[0];
      const inner = post.querySelector('[data-urn^="urn:li:activity:"], [data-id^="urn:li:activity:"]');
      const m = inner && (attr(inner, 'data-urn') + ' ' + attr(inner, 'data-id')).match(/urn:li:activity:\d+/);
      if (m) return m[0];
      // the newer feed: a link to the post or to its analytics (not one inside a comment)
      const one = (v) => {
        const x = String(v || '').match(LI_URN);
        if (x) return 'urn:li:' + liKind(x[1]) + ':' + x[2];
        const y = String(v || '').match(/\/posts\/[^/?#]*?activity-(\d{15,})/);
        return y ? 'urn:li:activity:' + y[1] : null;
      };
      for (const a of post.querySelectorAll('a[href]')) {
        const h = attr(a, 'href');
        if (!/\/feed\/update\/|\/posts\/|post-summary/.test(h) || nestedIn(a, post, LI_COMMENT)) continue;
        const u = one(h);
        if (u) return u;
      }
      // the card's own key, then its comments' keys: "urn:li:comment:(activity:123,456)" is a comment on post 123
      const key = one(attr(post, 'componentkey'));
      if (key) return key;
      for (const c of post.querySelectorAll('[componentkey*="urn:li:comment:("]')) {
        const k = attr(c, 'componentkey').match(/urn:li:comment:\((activity|ugcPost|share):(\d{15,}),/i);
        if (k) return 'urn:li:' + liKind(k[1]) + ':' + k[2];
      }
      for (const c of post.querySelectorAll('[componentkey*="urn:li:"]')) {
        const u = one(attr(c, 'componentkey'));
        if (u) return u;
      }
      return null;
    },
    urlOf(post) {
      const urn = this.urnOf(post);
      if (urn) return 'https://www.linkedin.com/feed/update/' + urn + '/';
      return /^\/(feed\/update|posts)\//.test(location.pathname) ? location.origin + location.pathname : null;
    },
    async read(post) {
      const classic = this.classic(post);
      const toggle = classic && post.querySelector('.feed-shared-inline-show-more-text__see-more-less-toggle, button[aria-label*="see more" i]');
      if (toggle && /more/i.test(norm(toggle.textContent))) {
        try { toggle.click(); } catch (e) { /* the words as they are */ }
        await sleep(400);
      } else {
        await expand(post, /^(…\s*|\.\.\.\s*)?(see )?more$/i, LI_COMMENT);
      }
      const urn = this.urnOf(post);
      let postedAt = null;
      const id = urn && urn.match(/(\d{15,})$/);
      if (id && typeof BigInt === 'function') postedAt = safe(() => Number(BigInt(id[1]) >> 22n), null);
      const cleanText = (el) => (el ? textIn(el).replace(/(…|\.\.\.)?\s*(see\s+)?(more|less)\s*$/i, '').trim() : '');
      const profileLinks = 'a[href*="/in/"], a[href*="/company/"], a[href*="/school/"], a[href*="/showcase/"]';
      const authorLink = (a) => {
        const u = a ? abs(a.getAttribute('href')) : null;
        return u ? u.split('?')[0] : null;
      };

      if (classic) {
        const actor = post.querySelector('.update-components-actor, .feed-shared-actor') || post;
        // the name without the words only a screen reader hears ("View Maria's profile")
        const nameEl = pick(actor, ['.update-components-actor__title span[aria-hidden="true"]', '.update-components-actor__name span[aria-hidden="true"]', '.update-components-actor__title', '.feed-shared-actor__name'], true);
        const link = actor.querySelector(profileLinks);
        const textEl = pick(post, ['.update-components-text', '.feed-shared-update-v2__description', '.feed-shared-inline-show-more-text', '.feed-shared-text'], true);
        const doc = post.querySelector('.update-components-document__container, .document-s-container');
        const img = bigImage(post, { skip: (i) => !!i.closest('.update-components-actor, .feed-shared-actor, .comments-comments-list') });
        const counts = post.querySelector('.social-details-social-counts');
        const reactions = post.querySelector('.social-details-social-counts__reactions-count, .social-details-social-counts__social-proof-fallback-number');
        const stats = statsIn(counts ? textIn(counts) : '', ['comments', 'reposts']);
        if (reactions && /\d/.test(reactions.textContent)) stats.likes = norm(reactions.textContent);
        return {
          url: this.urlOf(post), authorName: nameEl ? norm(nameEl.textContent) : null, authorUrl: authorLink(link), text: cleanText(textEl), postedAt,
          mediaType: doc ? 'photos' : post.querySelector('video, .update-components-linkedin-video') ? 'video' : post.querySelector('.update-components-article') ? 'link' : img.count ? 'image' : 'text',
          mediaUrl: img.src, stats,
        };
      }

      // the newer feed: the author's name is on the post's menu button ("Open control menu for post by Maria Santos")
      const menu = first(post, LI_MENU, LI_COMMENT);
      const name = menu ? norm(attr(menu, 'aria-label').replace(/^Open control menu for post\s*(by\s*)?/i, '')) : '';
      const links = Array.from(post.querySelectorAll(profileLinks)).filter((a) => !nestedIn(a, post, LI_COMMENT));
      // not the first profile link when it is someone who liked or commented on it ("Juan likes this")
      const who = (name && links.find((a) => norm(a.textContent).includes(name) || attr(a, 'aria-label').includes(name))) || (name ? null : links.find((a) => norm(a.textContent)));
      const textEl = first(post, '[data-testid="expandable-text-box"]', LI_COMMENT);
      const all = textIn(post);
      const stats = statsIn(all, ['likes', 'comments', 'reposts']);
      if (!stats.likes) {
        for (const el of post.querySelectorAll('[aria-label]')) {
          if (nestedIn(el, post, LI_COMMENT)) continue;
          const m = attr(el, 'aria-label').match(/(\d[\d,.]*\s?[KkMm]?)\s+reactions?\b/i);
          if (m) { stats.likes = m[1].replace(/\s/g, ''); break; }
        }
      }
      const img = bigImage(post, { nest: LI_COMMENT });
      return {
        url: this.urlOf(post), authorName: name || (who ? norm(textIn(who).split('\n')[0]) : null) || null, authorUrl: authorLink(who), text: cleanText(textEl), postedAt,
        mediaType: hasVideo(post, LI_COMMENT) ? 'video' : img.count > 1 ? 'photos' : img.count ? 'image' : 'text',
        mediaUrl: img.src, stats,
      };
    },
  };

  const x = {
    id: 'x', hosts: /(^|\.)(x|twitter)\.com$/, top: 53,
    post(el) {
      const a = el.closest('article[data-testid="tweet"], article[role="article"]');
      return a && big(a, 240, 60) ? a : null;
    },
    urlOf(post) {
      const links = Array.from(post.querySelectorAll('a[href*="/status/"]'));
      const a = links.find((l) => l.querySelector('time')) || links[0];
      const m = a && a.href.match(/^https:\/\/(?:x|twitter)\.com\/([^/]+)\/status\/(\d+)/);
      if (m) return 'https://x.com/' + m[1] + '/status/' + m[2];
      const here = location.href.match(/^https:\/\/(?:x|twitter)\.com\/([^/]+)\/status\/(\d+)/);
      return here ? 'https://x.com/' + here[1] + '/status/' + here[2] : null;
    },
    async read(post) {
      const un = post.querySelector('[data-testid="User-Name"]');
      const parts = un ? textIn(un).split('\n').map(norm).filter(Boolean) : [];
      const handle = parts.find((p) => /^@\w+/.test(p));
      const textEl = post.querySelector('[data-testid="tweetText"]');
      const photos = Array.from(post.querySelectorAll('[data-testid="tweetPhoto"] img')).map((i) => i.currentSrc || i.src).filter(Boolean);
      const video = post.querySelector('[data-testid="videoPlayer"] video, video');
      const t = post.querySelector('a[href*="/status/"] time[datetime], time[datetime]');
      const stats = {};
      const group = post.querySelector('[role="group"][aria-label]');
      if (group) {
        const label = attr(group, 'aria-label');
        const pick = (re) => {
          const m = label.match(re);
          return m ? m[1] : null;
        };
        const map = { comments: /(\d[\d,.]*)\s+repl/i, reposts: /(\d[\d,.]*)\s+repost/i, likes: /(\d[\d,.]*)\s+like/i, saves: /(\d[\d,.]*)\s+bookmark/i, views: /(\d[\d,.]*)\s+view/i };
        for (const k of Object.keys(map)) {
          const v = pick(map[k]);
          if (v) stats[k] = v;
        }
      }
      return {
        url: this.urlOf(post), authorName: parts[0] ? parts[0] + (handle ? ' (' + handle.match(/^@\w+/)[0] + ')' : '') : handle || null,
        authorUrl: handle ? 'https://x.com/' + handle.match(/^@(\w+)/)[1] : null, text: textIn(textEl),
        mediaType: video ? 'video' : photos.length > 1 ? 'photos' : photos.length ? 'image' : post.querySelector('[data-testid="card.wrapper"]') ? 'link' : 'text',
        mediaUrl: photos.length ? photos[0].replace(/([?&]name=)\w+/, '$1large') : video ? abs(attr(video, 'poster')) : null,
        postedAt: attr(t, 'datetime') || null, stats,
      };
    },
  };

  const TT_ITEM = '[data-e2e="recommend-list-item-container"], [data-e2e="user-post-item"], [data-e2e="explore-item"], [data-e2e="search_top-item"], [data-e2e="search_video-item"], [data-e2e="favorites-item"], [data-e2e="user-liked-item"], [data-e2e="challenge-item"], [data-e2e="music-item"]';
  const tiktok = {
    id: 'tiktok', hosts: /(^|\.)tiktok\.com$/, top: 60, place: 'inside',
    post(el) {
      const p = el.closest(TT_ITEM) || el.closest('article');
      if (p && big(p, 120, 150)) return p;
      if (/\/(video|photo)\/\d+/.test(location.pathname)) {
        const d = el.closest('[data-e2e="detail-video"], [class*="DivVideoContainer"], [class*="DivBrowserModeContainer"], [class*="DivVideoDetailContainer"]');
        if (d && big(d, 200, 200)) return d;
      }
      return null;
    },
    urlOf(post) {
      const a = post.querySelector('a[href*="/video/"], a[href*="/photo/"]');
      const one = (h) => {
        const m = String(h || '').match(/\/(@[^/?#]+)\/(video|photo)\/(\d+)/);
        return m ? 'https://www.tiktok.com/' + m[1] + '/' + m[2] + '/' + m[3] : null;
      };
      if (a && one(a.getAttribute('href'))) return one(a.getAttribute('href'));
      const wrap = post.querySelector('[id^="xgwrapper-"]');
      const id = wrap && wrap.id.match(/(\d{15,})/);
      const user = this.userOf(post);
      if (id && user) return 'https://www.tiktok.com/@' + user + '/video/' + id[1];
      return one(location.pathname);
    },
    userOf(post) {
      const u = post.querySelector('[data-e2e="video-author-uniqueid"], [data-e2e="browse-username"], [data-e2e="search-card-user-unique-id"]');
      if (u && norm(u.textContent)) return norm(u.textContent).replace(/^@/, '');
      const a = post.querySelector('a[href^="/@"]');
      const m = a && attr(a, 'href').match(/^\/@([^/?#]+)/);
      if (m) return decodeURIComponent(m[1]);
      const here = location.pathname.match(/^\/@([^/]+)\/(video|photo)\//);
      return here ? decodeURIComponent(here[1]) : null;
    },
    async read(post) {
      const detail = /\/(video|photo)\/\d+/.test(location.pathname) && !post.closest(TT_ITEM);
      const scope = detail ? document : post;
      await expand(post, /^more$/i);
      const desc = scope.querySelector('[data-e2e="video-desc"], [data-e2e="browse-video-desc"], [data-e2e="search-card-video-caption"], [data-e2e="search-card-desc"]');
      const user = this.userOf(post) || (detail ? this.userOf(document) : null);
      const n = (sel) => {
        const el = scope.querySelector(sel);
        return el && /\d/.test(el.textContent) ? norm(el.textContent) : null;
      };
      const stats = {};
      const pairs = { likes: '[data-e2e="like-count"], [data-e2e="browse-like-count"]', comments: '[data-e2e="comment-count"], [data-e2e="browse-comment-count"]', shares: '[data-e2e="share-count"]', saves: '[data-e2e="undefined-count"], [data-e2e="favorite-count"]', views: '[data-e2e="video-views"]' };
      for (const k of Object.keys(pairs)) {
        const v = n(pairs[k]);
        if (v) stats[k] = v;
      }
      const video = post.querySelector('video');
      const img = bigImage(post, { min: 90 });
      const url = this.urlOf(post) || (detail ? this.urlOf(document) : null);
      return {
        url, authorName: user ? '@' + user : null, authorUrl: user ? 'https://www.tiktok.com/@' + user : null, text: textIn(desc),
        mediaType: url && /\/photo\//.test(url) ? 'photos' : 'video', mediaUrl: (video && abs(attr(video, 'poster'))) || img.src, stats,
      };
    },
  };

  const YT_ITEM = 'ytd-rich-item-renderer, ytd-video-renderer, ytd-grid-video-renderer, ytd-compact-video-renderer, ytd-playlist-video-renderer, ytd-reel-item-renderer, ytm-shorts-lockup-view-model, ytm-shorts-lockup-view-model-v2, yt-lockup-view-model, ytd-reel-video-renderer, ytd-playlist-panel-video-renderer';
  const youtube = {
    id: 'youtube', hosts: /(^|\.)youtube\.com$/, top: 56, place: 'inside',
    post(el) {
      const p = el.closest(YT_ITEM);
      if (p && big(p, 140, 70)) return p;
      if (location.pathname === '/watch') {
        const player = el.closest('#movie_player, ytd-watch-metadata');
        if (player) return document.querySelector('#movie_player') || player;
      }
      return null;
    },
    idOf(post) {
      if (post.id === 'movie_player' || post.tagName === 'YTD-WATCH-METADATA') return { id: new URLSearchParams(location.search).get('v'), short: false };
      if (post.tagName === 'YTD-REEL-VIDEO-RENDERER' && /^\/shorts\//.test(location.pathname) && post.hasAttribute('is-active')) {
        return { id: location.pathname.split('/')[2], short: true };
      }
      for (const a of post.querySelectorAll('a[href*="/watch?v="], a[href*="/shorts/"]')) {
        const h = attr(a, 'href');
        const s = h.match(/\/shorts\/([A-Za-z0-9_-]{6,})/);
        if (s) return { id: s[1], short: true };
        const w = abs(h) && new URL(abs(h)).searchParams.get('v');
        if (w) return { id: w, short: false };
      }
      if (/^\/shorts\//.test(location.pathname) && post.tagName === 'YTD-REEL-VIDEO-RENDERER') return { id: location.pathname.split('/')[2], short: true };
      return { id: null, short: false };
    },
    urlOf(post) {
      const v = this.idOf(post);
      return v.id ? (v.short ? 'https://www.youtube.com/shorts/' + v.id : 'https://www.youtube.com/watch?v=' + v.id) : null;
    },
    async read(post) {
      const v = this.idOf(post);
      const watch = post.id === 'movie_player' || post.tagName === 'YTD-WATCH-METADATA';
      let title;
      let channel;
      let text = '';
      let views = null;
      let postedAt = null;
      if (watch) {
        const md = document.querySelector('ytd-watch-metadata') || document;
        title = norm(textIn(md.querySelector('h1')));
        channel = md.querySelector('ytd-channel-name a, #owner #channel-name a');
        const more = md.querySelector('#description-inline-expander #expand, tp-yt-paper-button#expand');
        if (more) {
          try { more.click(); } catch (e) { /* the short words */ }
          await sleep(350);
        }
        // the opened description starts with its "451,474,056 views  Apr 24, 2005" line
        text = textIn(md.querySelector('#description-inline-expander, ytd-text-inline-expander, #description')).replace(/^[^\n]*\bviews\b[^\n]*\n+/i, '').slice(0, 5000);
        const info = textIn(md.querySelector('#info-container, #info'));
        views = (info.match(/([\d.,]+\s?[KMB]?)\s+views/i) || [])[1] || null;
        // the upload date: the page's own data about this video (the one kept from the first video opened is another's)
        for (const s of document.querySelectorAll('ytd-player-microformat-renderer script[type="application/ld+json"], #microformat script[type="application/ld+json"]')) {
          const j = safe(() => JSON.parse(s.textContent), null);
          if (j && v.id && JSON.stringify([j.embedUrl, j.url, j.thumbnailUrl]).includes(v.id)) {
            postedAt = j.uploadDate || j.datePublished || null;
            break;
          }
        }
      } else {
        title = norm(textIn(pick(post, ['#video-title', '.yt-lockup-metadata-view-model__title', '.shortsLockupViewModelHostMetadataTitle', 'h3', 'h2'], true)));
        // the channel's name (its round picture links there too, with no words)
        channel = pick(post, ['ytd-channel-name a', '#channel-name a', '.yt-content-metadata-view-model__metadata-row a[href^="/@"]', 'a[href^="/@"]:not(#thumbnail)', '.yt-content-metadata-view-model__metadata-row a'], true);
        // "925K views", or in search results a bare "925K" over "1y ago"
        const metaLine = textIn(pick(post, ['#metadata-line', '.yt-content-metadata-view-model'], true));
        views = (textIn(post).match(/([\d.,]+\s?[KMB]?)\s+views/i) || [])[1]
          || metaLine.split('\n').map(norm).find((l) => /^[\d.,]+\s?[KMB]?$/i.test(l)) || null;
        // a search result's few lines of its description
        text = textIn(pick(post, ['.metadata-snippet-text', '#description-text'], true)).slice(0, 2000);
      }
      if (!title && v.short) title = norm(document.title.replace(/\s*-\s*YouTube\s*$/, ''));
      return {
        url: this.urlOf(post), title: title || null, text, postedAt,
        authorName: channel ? norm(channel.textContent) : null, authorUrl: channel ? abs(attr(channel, 'href')) : null,
        mediaType: 'video', mediaUrl: v.id ? 'https://i.ytimg.com/vi/' + v.id + '/hqdefault.jpg' : null, stats: views ? { views } : {},
      };
    },
  };

  const reddit = {
    id: 'reddit', hosts: /(^|\.)reddit\.com$/, top: 56,
    post(el) {
      const p = el.closest('shreddit-post, .thing.link');
      return p && big(p, 200, 50) ? p : null;
    },
    urlOf(post) {
      const h = post.tagName === 'SHREDDIT-POST' ? attr(post, 'permalink') : attr(post, 'data-permalink');
      if (h) return abs(h);
      return /\/comments\//.test(location.pathname) ? location.origin + location.pathname : null;
    },
    async read(post) {
      if (post.tagName === 'SHREDDIT-POST') {
        const g = (n) => attr(post, n);
        const author = g('author');
        const sub = g('subreddit-prefixed-name');
        const type = g('post-type');
        const img = bigImage(post, { min: 90 });
        return {
          url: this.urlOf(post), title: g('post-title') || null, text: textIn(post.querySelector('[slot="text-body"]')),
          authorName: author ? 'u/' + author + (sub ? ' in ' + sub : '') : sub || null, authorUrl: author ? 'https://www.reddit.com/user/' + author + '/' : null,
          mediaType: /video/.test(type) ? 'video' : /gallery|multi/.test(type) ? 'photos' : /image/.test(type) ? 'image' : /link/.test(type) ? 'link' : 'text',
          mediaUrl: img.src || (/image/.test(type) && /^https:/.test(g('content-href')) ? g('content-href') : null),
          postedAt: g('created-timestamp') || null, stats: Object.assign({}, g('score') ? { score: g('score') } : {}, g('comment-count') ? { comments: g('comment-count') } : {}),
        };
      }
      const g = (n) => attr(post, n);
      const author = g('data-author');
      const ts = Number(g('data-timestamp'));
      return {
        url: this.urlOf(post), title: norm(textIn(post.querySelector('a.title'))) || null, text: textIn(post.querySelector('.usertext-body .md')),
        authorName: author ? 'u/' + author + (g('data-subreddit-prefixed') ? ' in ' + g('data-subreddit-prefixed') : '') : null,
        authorUrl: author ? 'https://www.reddit.com/user/' + author + '/' : null,
        mediaType: g('data-domain') && !/^self\./.test(g('data-domain')) ? 'link' : 'text', mediaUrl: null,
        postedAt: ts > 0 ? ts : null, stats: Object.assign({}, g('data-score') ? { score: g('data-score') } : {}, g('data-comments-count') ? { comments: g('data-comments-count') } : {}),
      };
    },
  };

  const pinterest = {
    id: 'pinterest', hosts: /(^|\.)pinterest\.[a-z.]+$/, top: 80, place: 'inside',
    post(el) {
      const p = el.closest('[data-test-id="pin"], [data-grid-item="true"], [data-test-id="pinWrapper"]');
      if (p && p.querySelector('a[href*="/pin/"]') && big(p, 100, 100)) return p;
      if (/^\/pin\/\d+/.test(location.pathname)) {
        const c = el.closest('[data-test-id="closeup-body"], [data-test-id="pin-closeup"], [data-test-id="closeup-image"], [data-test-id="visual-content-container"]');
        if (c && big(c, 200, 200)) return c;
      }
      return null;
    },
    urlOf(post) {
      const a = post.querySelector('a[href*="/pin/"]');
      const m = String((a && attr(a, 'href')) || location.pathname).match(/\/pin\/([A-Za-z0-9_-]+)/);
      return m ? 'https://www.pinterest.com/pin/' + m[1] + '/' : null;
    },
    async read(post) {
      const img = bigImage(post, { min: 80 });
      const main = Array.from(post.querySelectorAll('img')).find((i) => (i.currentSrc || i.src) === img.src);
      const who = pick(post, ['[data-test-id="creator-profile-name"]', '[data-test-id="pinner-name"]', '[data-test-id="official-user-attribution"] a', '[data-test-id="creator-avatar-link"]'], true);
      const title = norm(textIn(pick(post, ['[data-test-id="pinTitle"]', '[data-test-id="pin-title"]', 'h1'], true))) || (main ? norm(attr(main, 'alt')) : '');
      const desc = post.querySelector('[data-test-id="truncated-description"], [data-test-id="pin-description"]');
      return {
        url: this.urlOf(post), title: title || null, text: textIn(desc),
        authorName: who ? norm(who.textContent) || null : null, authorUrl: who ? abs(attr(who.closest('a') || who, 'href')) : null,
        mediaType: hasVideo(post) ? 'video' : 'image', mediaUrl: img.src ? img.src.replace(/\/(\d+x|\d+x\d+)\//, '/736x/') : null,
      };
    },
  };

  const threads = {
    id: 'threads', hosts: /(^|\.)threads\.(net|com)$/, top: 60,
    post(el) {
      const p = el.closest('div[data-pressable-container="true"]');
      return p && big(p, 240, 60) ? p : null;
    },
    urlOf(post) {
      const links = Array.from(post.querySelectorAll('a[href*="/post/"]'));
      const a = links.find((l) => l.querySelector('time')) || links[0];
      const m = String((a && attr(a, 'href')) || '').match(/\/(@[^/]+)\/post\/([A-Za-z0-9_-]+)/);
      return m ? 'https://www.threads.net/' + m[1] + '/post/' + m[2] : null;
    },
    async read(post) {
      await expand(post, /^more$/i);
      const who = post.querySelector('a[href^="/@"]');
      const user = who ? (attr(who, 'href').match(/^\/@([^/?#]+)/) || [])[1] : null;
      const t = post.querySelector('time[datetime]');
      const img = bigImage(post, { skip: (i) => /profile picture/i.test(attr(i, 'alt')) });
      return {
        url: this.urlOf(post), authorName: user ? '@' + user : null, authorUrl: user ? 'https://www.threads.net/@' + user : null,
        text: longest(post, 'div[dir="auto"], span[dir="auto"]', null, 'a, time'), postedAt: attr(t, 'datetime') || null,
        mediaType: hasVideo(post) ? 'video' : img.count > 1 ? 'photos' : img.count ? 'image' : 'text', mediaUrl: img.src,
        stats: statsIn(textIn(post), ['likes', 'comments', 'reposts']),
      };
    },
  };

  const SITES = [facebook, instagram, linkedin, x, tiktok, youtube, reddit, pinterest, threads];
  const site = SITES.find((s) => s.hosts.test(location.hostname)) || null;

  /** The post at an element on this page, or null. */
  const postAt = (el) => (site && el && el.nodeType === 1 ? safe(() => site.post(el), null) : null);

  /** Whatever this page is, for a save that is not of one post (any site). */
  function pageData(info) {
    info = info || {};
    const link = info.linkUrl && /^https?:/.test(info.linkUrl) ? info.linkUrl : null;
    const canonical = abs(attr(document.querySelector('link[rel="canonical"]'), 'href'));
    const url = link || canonical || location.href;
    const linkText = link && ctx.el ? norm((ctx.el.closest('a') || {}).textContent || '') : '';
    return {
      platform: platformOfUrl(url) !== 'web' ? platformOfUrl(url) : site ? site.id : 'web',
      url, pageUrl: location.href,
      title: (link ? linkText : '') || norm(meta('og:title') || document.title) || null,
      text: lines(info.selectionText || '') || (link ? '' : meta('og:description') || meta('description')) || null,
      authorName: link ? null : norm(meta('og:site_name') || meta('author')) || location.hostname.replace(/^www\./, ''),
      mediaType: info.srcUrl ? (info.mediaType === 'video' ? 'video' : 'image') : 'link',
      // a link's picture is not this page's
      mediaUrl: abs(info.srcUrl || (link ? '' : meta('og:image'))) || null,
    };
  }

  // ---------------------------------------------------------------- talking to the worker

  async function send(msg) {
    if (!alive()) return { ok: false, error: 'The extension was updated. Reload this page to use it.', code: 'reload' };
    try {
      return (await chrome.runtime.sendMessage(msg)) || { ok: false, error: 'No answer from the extension.' };
    } catch (e) {
      return { ok: false, error: /context invalidated/i.test(String(e && e.message)) ? 'The extension was updated. Reload this page to use it.' : String((e && e.message) || e) };
    }
  }
  const store = (keys) => (alive() ? chrome.storage.local.get(keys) : Promise.resolve({}));

  // the ticks: which posts are saved already, asked in small batches
  const saved = new Map();
  let ask = new Set();
  let askTimer = null;
  function savedOf(url, cb) {
    if (!url) return cb(null);
    if (saved.has(url)) return cb(saved.get(url));
    ask.add(url);
    clearTimeout(askTimer);
    askTimer = setTimeout(async () => {
      const urls = Array.from(ask);
      ask = new Set();
      const s = await store(['token']);
      if (!s.token) return;
      const res = await send({ cmd: 'check', urls });
      if (!res.ok) return;
      for (const u of urls) saved.set(u, (res.saved && res.saved[u]) || null);
      if (hover.post && hover.url && urls.includes(hover.url)) paintButton();
    }, 500);
    return cb(undefined);
  }

  // ---------------------------------------------------------------- what is shown on the page

  const host = document.createElement('axis-swipe-root');
  host.style.cssText = 'all:initial;position:fixed;inset:0 auto auto 0;width:0;height:0;z-index:2147483646;';
  const root = host.attachShadow({ mode: 'closed' });
  root.innerHTML = '<style>' + CSS() + '</style>'
    + '<button class="sv" type="button" hidden aria-label="Save to swipe file"><span class="ic">' + ICON_SAVE + '</span><span class="lb">Save</span></button>'
    + '<div class="panel" role="dialog" aria-modal="false" aria-label="Save to swipe file" hidden></div>'
    + '<div class="toast" role="status" aria-live="polite" hidden></div>';
  document.documentElement.appendChild(host);
  const btn = root.querySelector('.sv');
  const panel = root.querySelector('.panel');
  const toastEl = root.querySelector('.toast');

  // typing in the panel never reaches the site (its own shortcuts: j/k, l, space...)
  for (const type of ['keydown', 'keyup', 'keypress', 'input', 'beforeinput', 'paste', 'copy', 'cut']) {
    root.addEventListener(type, (e) => e.stopPropagation());
  }
  // nor do clicks (a click on the panel is not a click on the post)
  for (const type of ['click', 'mousedown', 'mouseup', 'pointerdown', 'pointerup', 'dblclick', 'contextmenu', 'wheel']) {
    host.addEventListener(type, (e) => e.stopPropagation());
  }

  let enabled = true;
  store(['buttonOn']).then((s) => { enabled = s.buttonOn !== false; });
  if (alive()) {
    chrome.storage.onChanged.addListener((ch) => {
      if (ch.buttonOn) {
        enabled = ch.buttonOn.newValue !== false;
        if (!enabled) hideButton();
      }
    });
  }

  const hover = { post: null, url: null, hideTimer: null, raf: 0 };
  const open = { post: null, info: null, from: 'button', saved: null, cat: null, busy: false, anchor: null };
  const ctx = { el: null, at: 0, x: 0, y: 0 };
  const mouse = { x: -1, y: -1 };

  function placeFor(post) {
    const r = post.getBoundingClientRect();
    const top = (site && site.top) || 0;
    if (r.bottom < top + 60 || r.top > innerHeight - 40 || r.right < 0 || r.left > innerWidth) return null;
    let x;
    let y;
    if (site && site.place === 'inside') {
      x = r.left + 10;
      y = Math.min(Math.max(r.top + 10, top + 8), r.bottom - 48);
    } else {
      // on the post's right edge, under its top row (its own menu buttons)
      x = r.right - 19;
      y = Math.min(Math.max(r.top + 58, top + 10), r.bottom - 48);
    }
    x = Math.min(Math.max(x, 4), innerWidth - 44);
    y = Math.min(Math.max(y, 4), innerHeight - 44);
    return { x, y };
  }

  function showButton(post) {
    if (!enabled || open.post || panel.hidden === false) return;
    const at = placeFor(post);
    if (!at) return hideButton();
    hover.post = post;
    btn.style.transform = 'translate(' + Math.round(at.x) + 'px,' + Math.round(at.y) + 'px)';
    btn.hidden = false;
    const url = safe(() => site.urlOf(post), null);
    hover.url = url;
    savedOf(url, () => paintButton());
    paintButton();
  }
  function paintButton() {
    const s = hover.url ? saved.get(hover.url) : null;
    btn.classList.toggle('done', !!s);
    btn.querySelector('.ic').innerHTML = s ? ICON_DONE : ICON_SAVE;
    btn.querySelector('.lb').textContent = s ? 'Saved' + (s.category ? ' · ' + s.category : '') : 'Save';
    btn.title = s ? 'Saved to your swipe file. Press to change its category or note.' : 'Save to your swipe file (Shift + click: straight into the last category)';
  }
  function hideButton() {
    clearTimeout(hover.hideTimer);
    btn.hidden = true;
    hover.post = null;
    hover.url = null;
  }
  function hideSoon() {
    clearTimeout(hover.hideTimer);
    hover.hideTimer = setTimeout(() => { if (!btn.matches(':hover')) hideButton(); }, 350);
  }

  function onOver(e) {
    if (!alive()) return teardown();
    if (!enabled || !site || !panel.hidden) return;
    const t = e.composedPath ? e.composedPath()[0] : e.target;
    if (t === host || (t && t.nodeType === 1 && host.contains(t))) return;
    const post = postAt(t && t.nodeType === 1 ? t : t && t.parentElement);
    if (post) {
      clearTimeout(hover.hideTimer);
      if (post !== hover.post || btn.hidden) showButton(post);
    } else if (hover.post) {
      hideSoon();
    }
  }
  function onMove(e) {
    mouse.x = e.clientX;
    mouse.y = e.clientY;
  }
  function onScroll() {
    if (hover.raf) return;
    hover.raf = requestAnimationFrame(() => {
      hover.raf = 0;
      if (hover.post && !btn.hidden) {
        if (!hover.post.isConnected) return hideButton();
        const at = placeFor(hover.post);
        if (!at) return hideButton();
        btn.style.transform = 'translate(' + Math.round(at.x) + 'px,' + Math.round(at.y) + 'px)';
      }
    });
  }
  function onContext(e) {
    const t = e.composedPath ? e.composedPath()[0] : e.target;
    ctx.el = t && t.nodeType === 1 ? t : t && t.parentElement;
    ctx.at = Date.now();
    ctx.x = e.clientX;
    ctx.y = e.clientY;
  }
  function onDown(e) {
    if (panel.hidden || open.busy) return;
    const path = e.composedPath ? e.composedPath() : [];
    if (!path.includes(host)) closePanel();
  }
  function onKey(e) {
    if (e.key === 'Escape' && !panel.hidden && !open.busy) closePanel();
  }
  document.addEventListener('mouseover', onOver, true);
  document.addEventListener('pointermove', onMove, { capture: true, passive: true });
  document.addEventListener('contextmenu', onContext, true);
  document.addEventListener('pointerdown', onDown, true);
  document.addEventListener('keydown', onKey, true);
  window.addEventListener('scroll', onScroll, { capture: true, passive: true });
  window.addEventListener('resize', onScroll, { passive: true });
  function teardown() {
    document.removeEventListener('mouseover', onOver, true);
    document.removeEventListener('pointermove', onMove, true);
    document.removeEventListener('contextmenu', onContext, true);
    document.removeEventListener('pointerdown', onDown, true);
    document.removeEventListener('keydown', onKey, true);
    window.removeEventListener('scroll', onScroll, true);
    window.removeEventListener('resize', onScroll);
    host.remove();
  }

  btn.addEventListener('mouseenter', () => clearTimeout(hover.hideTimer));
  btn.addEventListener('mouseleave', hideSoon);
  btn.addEventListener('click', (e) => {
    e.preventDefault();
    if (!hover.post) return;
    if (e.shiftKey) return quickSave(hover.post);
    openPanel(hover.post, { from: 'button' });
  });

  // ---------------------------------------------------------------- the panel

  /** A post's save, asked now when its tick has not come yet (at most 1.5 s): a post saved before opens with its own category and note. */
  async function savedNow(url) {
    if (!url) return null;
    if (!saved.has(url)) {
      const res = await Promise.race([send({ cmd: 'check', urls: [url] }), sleep(1500).then(() => null)]);
      if (res && res.ok) saved.set(url, (res.saved && res.saved[url]) || null);
    }
    return saved.get(url) || null;
  }

  async function openPanel(post, o) {
    o = o || {};
    if (open.busy) return;
    const url = post ? safe(() => site.urlOf(post), null) : null;
    const before = await savedNow(url);
    open.post = post || null;
    open.info = o.info || null;
    open.from = o.from || 'button';
    open.url = url;
    open.saved = before;
    const s = await store(['categories', 'lastCategoryId', 'token']);
    const cats = Array.isArray(s.categories) ? s.categories : [];
    open.cat = open.saved ? open.saved.categoryId : (cats.some((c) => c.id === s.lastCategoryId) ? s.lastCategoryId : null);
    open.connected = !!s.token;

    let anchor;
    if (post && !btn.hidden && hover.post === post) {
      const r = btn.getBoundingClientRect();
      anchor = { x: r.left, y: r.top, w: r.width };
    } else if (post) {
      const at = placeFor(post) || { x: innerWidth - 60, y: 80 };
      anchor = { x: at.x, y: at.y, w: 38 };
    } else if (o.from === 'menu' && Date.now() - ctx.at < 15000) {
      anchor = { x: ctx.x, y: ctx.y, w: 0 };
    } else {
      anchor = { x: innerWidth - 24, y: 70, w: 0 };
    }
    open.anchor = anchor;
    btn.hidden = true;
    renderPanel(cats);
    panel.hidden = false;
    placePanel();
    const focus = panel.querySelector('.save') || panel.querySelector('.close');
    if (focus) focus.focus({ preventScroll: true });

    // the categories again (another computer may have added one)
    if (open.connected) {
      send({ cmd: 'categories' }).then((res) => {
        if (res.ok && !panel.hidden && JSON.stringify(res.categories) !== JSON.stringify(cats)) {
          const note = panel.querySelector('textarea');
          const kept = note ? note.value : '';
          const typing = root.activeElement === note;
          const newcat = panel.querySelector('.newcat');
          if (newcat && !newcat.hidden) return; // a new category being typed: left as it is
          renderPanel(res.categories);
          const n2 = panel.querySelector('textarea');
          if (n2) n2.value = kept;
          placePanel();
          const f = typing ? n2 : panel.querySelector('.save');
          if (f) f.focus({ preventScroll: true });
        }
      });
    }
  }

  function preview() {
    if (open.post) {
      // (LinkedIn's newer feed starts each post with a hidden "Feed post" heading)
      const t = norm(open.post.innerText || '').replace(/^Feed post\s*/i, '').slice(0, 140);
      return t || 'This post';
    }
    const d = pageData(open.info);
    return norm((d.title || '') + (d.text ? ' · ' + d.text : '')).slice(0, 140) || location.hostname;
  }

  function renderPanel(cats) {
    const label = site && open.post ? site.id : 'web';
    const name = { facebook: 'Facebook', instagram: 'Instagram', linkedin: 'LinkedIn', x: 'X', tiktok: 'TikTok', youtube: 'YouTube', reddit: 'Reddit', pinterest: 'Pinterest', threads: 'Threads', web: open.info && open.info.srcUrl ? 'Picture' : open.info && open.info.linkUrl ? 'Link' : 'This page' }[label];
    const chips = [{ id: null, name: 'No category', color: null }].concat(cats || []).map((c) => '<button type="button" class="chip' + ((c.id || null) === (open.cat || null) ? ' on' : '') + '" data-cat="' + (c.id || '') + '"'
      + (c.color ? ' style="--c:' + esc(c.color) + '"' : '') + '>' + (c.color ? '<i></i>' : '') + esc(c.name) + '</button>').join('');
    panel.innerHTML = '<div class="hd"><span class="pl">' + esc(name) + '</span><b>' + (open.saved ? 'Saved already' : 'Save to swipe file') + '</b>'
      + '<button type="button" class="close" aria-label="Close">' + ICON_X + '</button></div>'
      + '<p class="pv">' + esc(preview()) + '</p>'
      + (open.connected ? '' : '<p class="warn">Not connected yet: click the puzzle icon &gt; DS AXIS Swipe File, paste your key from DS AXIS &gt; Studio &gt; Swipe file, and press Connect.</p>')
      + '<div class="lbl">Category</div><div class="chips">' + chips
      + '<button type="button" class="chip add" data-new>+ New</button></div>'
      + '<input class="newcat" type="text" maxlength="60" placeholder="New category, then Enter" hidden>'
      + '<div class="lbl">Note <span>(optional)</span></div>'
      + '<textarea rows="2" maxlength="5000" placeholder="Why keep it? The hook, the format, the offer…">' + esc(open.saved && open.saved.note ? open.saved.note : '') + '</textarea>'
      + '<div class="ft"><span class="msg" role="alert"></span><button type="button" class="ghost cancel">Cancel</button><button type="button" class="save">' + (open.saved ? 'Update' : 'Save') + '</button></div>'
      + '<p class="tip">Ctrl + Enter saves · Esc closes</p>';
  }

  function placePanel() {
    const a = open.anchor || { x: innerWidth - 24, y: 70, w: 0 };
    const w = panel.offsetWidth || 320;
    const h = panel.offsetHeight || 300;
    let left = a.x - w - 10;
    if (left < 8) left = a.x + (a.w || 0) + 10;
    left = Math.min(Math.max(left, 8), innerWidth - w - 8);
    const top = Math.min(Math.max(a.y - 12, 8), innerHeight - h - 8);
    panel.style.transform = 'translate(' + Math.round(left) + 'px,' + Math.round(top) + 'px)';
  }

  function closePanel() {
    panel.hidden = true;
    panel.innerHTML = '';
    open.post = null;
    open.info = null;
  }

  panel.addEventListener('click', async (e) => {
    const t = e.target.closest('button');
    if (!t) return;
    if (t.classList.contains('close') || t.classList.contains('cancel')) return closePanel();
    if (t.hasAttribute('data-new')) {
      const inp = panel.querySelector('.newcat');
      inp.hidden = false;
      inp.focus();
      placePanel();
      return;
    }
    if (t.hasAttribute('data-cat')) {
      open.cat = t.getAttribute('data-cat') ? Number(t.getAttribute('data-cat')) : null;
      panel.querySelectorAll('.chip[data-cat]').forEach((c) => c.classList.toggle('on', c === t));
      return;
    }
    if (t.classList.contains('save')) return saveOpen();
  });
  panel.addEventListener('keydown', async (e) => {
    if (e.key === 'Enter' && e.target.classList.contains('newcat')) {
      e.preventDefault();
      const name = norm(e.target.value);
      if (!name) return;
      e.target.disabled = true;
      const res = await send({ cmd: 'addCategory', name });
      e.target.disabled = false;
      if (!res.ok) return say(res.error, true);
      open.cat = res.category.id;
      const kept = (panel.querySelector('textarea') || {}).value || '';
      renderPanel(res.categories);
      const note = panel.querySelector('textarea');
      note.value = kept;
      placePanel();
      note.focus({ preventScroll: true });
      return;
    }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
      e.preventDefault();
      saveOpen();
    }
  });

  function say(text, bad) {
    const m = panel.querySelector('.msg');
    if (!m) return;
    m.textContent = text || '';
    m.className = 'msg' + (bad ? ' bad' : '');
    placePanel();
  }

  async function saveOpen() {
    if (open.busy) return;
    const note = (panel.querySelector('textarea') || {}).value || '';
    const job = { post: open.post, info: open.info, from: open.from, categoryId: open.cat, note, url: open.url };
    closePanel();
    await run(job);
  }

  async function quickSave(post) {
    const s = await store(['categories', 'lastCategoryId']);
    const url = safe(() => site.urlOf(post), null);
    const before = await savedNow(url);
    const cats = Array.isArray(s.categories) ? s.categories : [];
    const cat = before ? before.categoryId : (cats.some((c) => c.id === s.lastCategoryId) ? s.lastCategoryId : null);
    // no note typed: a post saved before keeps its own
    await run({ post, info: null, from: 'button', categoryId: cat, note: undefined, url });
  }

  /** Reads the post, takes its picture, sends both. */
  async function run(job) {
    open.busy = true;
    hideButton();
    toast('<span class="spin"></span>Saving…', 'busy', 0);
    try {
      let data;
      if (job.post) {
        data = Object.assign({}, await site.read(job.post).catch(() => null), { platform: site.id, pageUrl: location.href });
        // nothing read: the post's words as they show
        if (!data.text && !data.title) data.text = textIn(job.post).replace(/^Feed post\s*/i, '').slice(0, 5000);
        if (!data.url) data.url = job.url || null;
      } else {
        data = pageData(job.info);
      }

      // the picture: the post's top in view, nothing of ours on it
      let rect;
      if (job.post && job.post.isConnected) {
        const top = (site && site.top) || 0;
        let r = job.post.getBoundingClientRect();
        if (r.top < top || r.top > innerHeight * 0.7) {
          // whatever scrolls it (the window, or a box of the site's own), with room for the site's top bar
          const margin = job.post.style.scrollMarginTop;
          job.post.style.scrollMarginTop = (top + 8) + 'px';
          job.post.scrollIntoView({ block: 'start', inline: 'nearest', behavior: 'instant' });
          job.post.style.scrollMarginTop = margin;
          await sleep(260);
          r = job.post.getBoundingClientRect();
        }
        const y1 = Math.max(r.top, top);
        const y2 = Math.min(r.bottom, innerHeight);
        const x1 = Math.max(r.left, 0);
        const x2 = Math.min(r.right, innerWidth);
        rect = { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
      } else {
        const el = job.info && job.info.srcUrl && ctx.el && /^(IMG|VIDEO|PICTURE|CANVAS)$/.test(ctx.el.tagName) ? ctx.el : null;
        const r = el ? el.getBoundingClientRect() : null;
        rect = r && r.width > 40 && r.height > 40
          ? { x: Math.max(0, r.left), y: Math.max(0, r.top), w: Math.min(r.right, innerWidth) - Math.max(0, r.left), h: Math.min(r.bottom, innerHeight) - Math.max(0, r.top) }
          : { x: 0, y: 0, w: innerWidth, h: innerHeight };
      }
      host.style.visibility = 'hidden';
      await frame();
      await frame();
      await sleep(60);
      let shot = null;
      try {
        const res = await send({ cmd: 'capture', rect, vw: innerWidth, vh: innerHeight });
        if (res.ok) shot = res.shot;
      } finally {
        host.style.visibility = '';
      }

      const res = await send({ cmd: 'save', post: data, shot, categoryId: job.categoryId || null, note: job.note, from: job.from });
      if (!res.ok) throw new Error(res.error || 'It could not be saved.');
      const mark = { id: res.id, categoryId: res.category ? res.category.id : null, category: res.category ? res.category.name : null, note: typeof job.note === 'string' ? job.note : (saved.get(job.url) || {}).note || '' };
      for (const u of [job.url, data.url, res.url].filter(Boolean)) saved.set(u, mark);
      // the mouse came back over the post while it was saving: its button shows the tick now
      if (!btn.hidden) paintButton();
      toast(ICON_DONE_SMALL + '<span>' + (res.updated ? 'Updated' : 'Saved') + (res.category ? ' in <b>' + esc(res.category.name) + '</b>' : '') + '</span>'
        + (res.openUrl ? '<a href="' + esc(res.openUrl) + '" target="_blank" rel="noopener">Open</a>' : ''), 'ok', 4500);
    } catch (e) {
      toast('<span>' + esc(e.message || String(e)) + '</span>', 'bad', 8000);
    } finally {
      open.busy = false;
    }
  }

  let toastTimer = null;
  function toast(html, kind, ms) {
    clearTimeout(toastTimer);
    toastEl.innerHTML = html + '<button type="button" class="tx" aria-label="Close">' + ICON_X + '</button>';
    toastEl.className = 'toast ' + (kind || '');
    toastEl.hidden = false;
    if (ms) toastTimer = setTimeout(() => { toastEl.hidden = true; }, ms);
  }
  toastEl.addEventListener('click', (e) => { if (e.target.closest('.tx')) toastEl.hidden = true; });

  // ---------------------------------------------------------------- the worker's asks

  if (alive()) {
    chrome.runtime.onMessage.addListener((msg, sender, reply) => {
      if (!msg || !msg.cmd) return;
      if (msg.cmd === 'hello') {
        reply({ ok: true, site: site ? site.id : 'web' });
        return;
      }
      if (msg.cmd === 'menu') {
        const fresh = Date.now() - ctx.at < 15000 ? ctx.el : null;
        // on a post (and not on a picture or link of another site inside it): that post
        const post = fresh ? postAt(fresh) : null;
        const external = msg.info && msg.info.linkUrl && platformOfUrl(msg.info.linkUrl) !== (site ? site.id : 'web');
        if (post && !external) openPanel(post, { from: 'menu' });
        else openPanel(null, { from: 'menu', info: msg.info });
        reply({ ok: true });
        return;
      }
      if (msg.cmd === 'shortcut') {
        const under = mouse.x >= 0 ? document.elementFromPoint(mouse.x, mouse.y) : null;
        const post = (hover.post && hover.post.isConnected ? hover.post : null) || postAt(under);
        if (post && msg.from !== 'popup') openPanel(post, { from: 'shortcut' });
        else openPanel(null, { from: msg.from === 'popup' ? 'popup' : 'shortcut', info: {} });
        reply({ ok: true });
      }
    });
  }

  // ---------------------------------------------------------------- looks

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  function CSS() {
    return `
:host { all: initial; }
* { box-sizing: border-box; }
button { font: inherit; }
.sv, .panel, .toast { position: fixed; top: 0; left: 0; font: 13px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2430; }
.sv { display: flex; align-items: center; gap: 0; height: 38px; min-width: 38px; padding: 0 9px; border-radius: 19px; border: 2px solid #fff; background: #0d9488; color: #fff; cursor: pointer;
  box-shadow: 0 4px 14px rgba(15, 23, 42, .28); transition: background .15s, box-shadow .15s, gap .15s; }
.sv[hidden], .panel[hidden], .toast[hidden] { display: none !important; }
.sv .ic { display: grid; place-items: center; width: 16px; height: 16px; flex: none; }
.sv .lb { max-width: 0; overflow: hidden; white-space: nowrap; font-weight: 700; font-size: 12.5px; transition: max-width .2s; }
.sv:hover, .sv:focus-visible { gap: 6px; box-shadow: 0 6px 18px rgba(15, 23, 42, .35); outline: none; }
.sv:hover .lb, .sv:focus-visible .lb { max-width: 180px; }
.sv.done { background: #16a34a; }
.panel { width: 320px; max-width: calc(100vw - 16px); background: #fff; border: 1px solid #e3e5ec; border-radius: 12px; padding: 12px; box-shadow: 0 14px 40px rgba(15, 23, 42, .28); }
.hd { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
.hd b { font-size: 14px; flex: 1 1 auto; }
.pl { font-size: 11px; font-weight: 700; color: #0d9488; background: rgba(13, 148, 136, .1); border-radius: 6px; padding: 2px 7px; }
.close, .tx { border: 0; background: none; color: #5b6275; cursor: pointer; padding: 4px; border-radius: 6px; display: grid; place-items: center; }
.close:hover, .tx:hover { background: #f1f2f6; color: #1f2430; }
.pv { margin: 0 0 10px; color: #5b6275; font-size: 12px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.warn { margin: 0 0 10px; padding: 7px 9px; border-radius: 8px; background: #fff7e6; color: #7a4f01; font-size: 12px; }
.lbl { font-weight: 700; font-size: 12px; margin: 8px 0 5px; }
.lbl span { font-weight: 400; color: #5b6275; }
.chips { display: flex; flex-wrap: wrap; gap: 5px; max-height: 132px; overflow: auto; }
.chip { --c: #5b6275; display: inline-flex; align-items: center; gap: 5px; border: 1px solid #dfe2ea; background: #fff; color: #1f2430; border-radius: 999px; padding: 4px 10px; font-size: 12px; cursor: pointer; }
.chip i { width: 8px; height: 8px; border-radius: 50%; background: var(--c); flex: none; }
.chip:hover { border-color: #0d9488; }
.chip.on { background: #0d9488; border-color: #0d9488; color: #fff; }
.chip.on i { background: #fff; }
.chip.add { color: #0d9488; border-style: dashed; }
.newcat, textarea { width: 100%; border: 1px solid #dfe2ea; border-radius: 8px; padding: 7px 9px; font: inherit; color: #1f2430; background: #fff; }
.newcat { margin-top: 6px; }
textarea { resize: vertical; min-height: 54px; }
.newcat:focus, textarea:focus { outline: 2px solid #0d9488; outline-offset: -1px; border-color: transparent; }
.ft { display: flex; align-items: center; gap: 6px; margin-top: 10px; }
.msg { flex: 1 1 auto; font-size: 12px; color: #5b6275; }
.msg.bad { color: #d6455a; }
.ft button { border: 1px solid #0d9488; background: #0d9488; color: #fff; border-radius: 8px; padding: 6px 14px; font-weight: 700; cursor: pointer; }
.ft button.ghost { background: transparent; color: #0d9488; }
.ft button:focus-visible, .chip:focus-visible, .close:focus-visible { outline: 2px solid #0d9488; outline-offset: 2px; }
.tip { margin: 8px 0 0; font-size: 11px; color: #8a90a2; }
.toast { top: auto; left: auto; right: 18px; bottom: 18px; display: flex; align-items: center; gap: 9px; max-width: min(420px, calc(100vw - 36px)); background: #1f2430; color: #fff; border-radius: 10px; padding: 10px 10px 10px 14px; box-shadow: 0 10px 30px rgba(15, 23, 42, .35); }
.toast.ok { background: #15803d; }
.toast.bad { background: #b42335; }
.toast a { color: #fff; font-weight: 700; text-decoration: underline; white-space: nowrap; }
.toast .tx { color: #fff; }
.toast .tx:hover { background: rgba(255, 255, 255, .15); color: #fff; }
.toast span { flex: 1 1 auto; }
.spin { flex: none !important; width: 14px; height: 14px; border: 2px solid rgba(255, 255, 255, .35); border-top-color: #fff; border-radius: 50%; animation: sp .7s linear infinite; }
@keyframes sp { to { transform: rotate(360deg); } }
@media (prefers-color-scheme: dark) {
  .panel { background: #262b3c; border-color: #363c52; color: #e8eaf2; }
  .pv, .msg, .lbl span, .close { color: #a4aac0; }
  .close:hover { background: #363c52; color: #fff; }
  .chip { background: #1d2130; border-color: #363c52; color: #e8eaf2; }
  .newcat, textarea { background: #1d2130; border-color: #363c52; color: #e8eaf2; }
  .warn { background: #3a2f12; color: #ffd98a; }
}
@media (prefers-reduced-motion: reduce) { .sv, .sv .lb { transition: none; } .spin { animation-duration: 2s; } }
`;
  }
})();
