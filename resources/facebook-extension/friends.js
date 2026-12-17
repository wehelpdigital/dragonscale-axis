/*
 * DS AXIS Facebook Sharer — the friend finder's steps inside the Facebook tab (1.8.0,
 * 2026-12-17). Injected after facebook.js, whose helpers it uses (__axisFacebook.kit):
 * the same way of reading what Facebook shows (by its words, English and common
 * Filipino), of waiting and of pressing like a person.
 *
 *  friend_scan    a group's newest posts: who wrote them and who commented under them
 *                 (name, profile address, how many posts and comments, a few words),
 *                 read while scrolling down like a person. Nothing is pressed.
 *  friend_look    a person's profile: name, followers, friends, a creator category, the
 *                 Intro (bio, work, where), their latest posts and how they did, and
 *                 whether you are friends already / a request waits either way / only
 *                 "Follow" shows. Nothing is pressed.
 *  friend_add     the profile's own "Add friend" button (the one by their name, never a
 *                 suggestion's); then it watches for "Cancel request" (sent) or Facebook's
 *                 limit message ("You can't use this feature right now": code fb_limit).
 *  friend_check   the profile again: friends now, still waiting, or neither.
 *  friend_cancel  the profile's "Cancel request" (or "Requested" > "Cancel request"), and
 *                 Facebook's own "Cancel request?" confirmation.
 *  friend_self    your own profile (/me): your name, address, followers and friends.
 *
 * Facebook can still restrict an account that sends friend requests; DS AXIS keeps the
 * pace low (a few a day, hours apart, days off) and stops for days at any limit message.
 */
(() => {
  const V = 1;
  if (globalThis.__axisFriends && globalThis.__axisFriends.v >= V) return;
  const fb = globalThis.__axisFacebook;
  if (!fb || !fb.kit) return;
  const {
    FbError, pause, randInt, waitFor, norm, visible, ariaOf, textOf, said, says, disabled, clickables,
    mainEl, dialogs, humanPress, glide, lookAround, backToTop, gate, pageReady, parseCount, readCounts, isCommentArticle, notices, NUM,
  } = fb.kit;

  // ---- what Facebook's buttons say ----

  const ADD_FRIEND = /^(add friend|add as friend|magdagdag ng kaibigan|i-?add bilang kaibigan|idagdag bilang kaibigan|mag-?add ng kaibigan|i-?add ang kaibigan)$/i;
  const FRIENDS = /^(friends|friend|kaibigan|mga kaibigan|magkaibigan)$/i;
  const CANCEL_REQ = /^(cancel request|cancel friend request|kanselahin ang (request|kahilingan)|ikansela ang (request|kahilingan))$/i;
  const SENT = /^(request sent|requested|friend request sent|naipadala na ang (request|kahilingan)|naipadala ang (request|kahilingan))$/i;
  const RESPOND = /^(respond|confirm request|tumugon|kumpirmahin ang (request|kahilingan))$/i;
  const FOLLOW = /^(follow|sundan|i-?follow)$/i;
  const MESSAGE = /^(message|send message|mensahe|magpadala ng mensahe)$/i;
  const EDIT_PROFILE = /^(edit profile|i-?edit ang profile|baguhin ang profile)$/i;
  const CONFIRM = /^(confirm|cancel request|yes|ok|kumpirmahin|oo|kanselahin ang (request|kahilingan))$/i;

  /** Facebook saying it will not let you do this now: the whole finder stops for days. */
  const LIMIT = /(you can.t use this feature (right )?now|you.?re temporarily (blocked|restricted)|temporarily blocked|this feature is temporarily|we limit how often|slow down|you.?ve reached the limit|you have reached the limit|reached the (friend request )?limit|misusing this feature|going too fast|you can.t send (a |any more |more )?friend requests?|can.t send friend requests|you.?ve sent too many|too many friend requests|pansamantalang na-?(block|limitahan)|hindi mo (pa )?magagamit ang feature na ito|naabot mo na ang limitasyon)/i;

  const MISSING = /this content isn.t available|this page isn.t available|content not found|this profile isn.t available|hindi available ang (content|page|profile)/i;

  const FOLLOWERS = new RegExp(NUM + '\\s+(?:followers?|(?:na |mga )?(?:tagasubaybay|tagasunod|follower))\\b', 'i');
  const FRIENDS_COUNT = new RegExp(NUM + '\\s+(?:friends?|(?:na |mga )?kaibigan)\\b', 'i');
  const CREATOR = /\b(digital creator|content creator|video creator|gaming video creator|public figure|blogger|personal blog|influencer|creator|artist|musician|athlete|entrepreneur|journalist|author|coach|youtuber|vlogger|gamer|tagalikha(?: ng (?:digital )?content)?)\b/i;
  const ANONYMOUS = /anonymous (member|participant)|anonimong (miyembro|kalahok)/i;

  const NOT_PEOPLE = new Set(['groups', 'pages', 'page', 'pg', 'events', 'watch', 'reel', 'reels', 'photo', 'photos', 'photo.php', 'hashtag', 'stories',
    'story.php', 'marketplace', 'gaming', 'help', 'settings', 'notifications', 'messages', 'friends', 'bookmarks', 'search', 'login', 'policies',
    'privacy', 'ads', 'business', 'me', 'sharer', 'sharer.php', 'share', 'permalink.php', 'l.php', 'home.php', 'video', 'videos', 'live',
    'fundraisers', 'saved', 'memories', 'plugins', 'dialog', 'about', 'careers', 'legal', 'terms', 'recover', 'checkpoint', 'composer', 'media',
    'public', 'places', 'offers', 'jobs', 'games', 'lite', 'mobile', 'latest', 'feeds', 'story', 'notes', 'apps', 'developers', 'campaign',
    'watchparty', 'commerce', 'shops', 'instantgames', 'messenger', 'onthisday', 'privacy_center', 'reg', 'r.php']);

  /** The person's key from a link (numeric id or username), null when the link is not to a person's own page. */
  function personKey(href) {
    let u;
    try { u = new URL(String(href || ''), location.origin); } catch (e) { return null; }
    if (!/(^|\.)facebook\.com$/i.test(u.hostname)) return null;
    const path = u.pathname.replace(/^\/+|\/+$/g, '');
    let m = path.match(/^groups\/[^/]+\/user\/(\d{5,20})/);
    if (m) return m[1];
    if (/^profile\.php$/i.test(path)) {
      const id = u.searchParams.get('id') || '';
      return /^\d{5,20}$/.test(id) ? id : null;
    }
    m = path.match(/^people\/[^/]+\/(\d{5,20})/);
    if (m) return m[1];
    const parts = path.split('/');
    const first = (parts[0] || '').toLowerCase();
    if (parts.length !== 1 || !first || NOT_PEOPLE.has(first) || !/^[a-z0-9.]{5,50}$/.test(first) || !/[a-z]/.test(first)) return null;
    return first;
  }

  const profileUrlOf = (k) => (/^\d+$/.test(k) ? 'https://www.facebook.com/profile.php?id=' + k : 'https://www.facebook.com/' + k);

  /** Facebook's limit message anywhere on the page (dialogs, notices, the main column's top). */
  function limitText() {
    const texts = dialogs().map(textOf).concat(notices().map(textOf));
    const hit = texts.find((t) => LIMIT.test(t));
    if (hit) return hit.slice(0, 200);
    const top = textOf(mainEl()).slice(0, 1500);
    return LIMIT.test(top) ? (top.match(LIMIT) || [''])[0] : null;
  }

  function checkLimit(pressed) {
    const t = limitText();
    if (t) throw Object.assign(new FbError('fb_limit', 'Facebook said: ' + t), { pressed: !!pressed });
  }

  // ---- the profile's header ----

  const nameHeading = () => Array.from(mainEl().querySelectorAll('h1')).filter(visible).find((h) => norm(h.innerText).length > 1) || null;

  /** Buttons only (never tabs, never real links), with words a person sees. */
  const buttonsIn = (scope) => clickables(scope).filter((el) => el.getAttribute('role') !== 'tab' && !el.closest('[role="tablist"]')
    && !(el.tagName === 'A' && /^https?:/i.test(el.getAttribute('href') || '')) && !disabled(el));

  const ACTION = (el) => [ADD_FRIEND, FRIENDS, CANCEL_REQ, SENT, RESPOND, FOLLOW, MESSAGE, EDIT_PROFILE].some((re) => says(el, re));

  /** The smallest block around the name that holds the profile's own action buttons (suggestions below it are left out). */
  function header() {
    const h1 = nameHeading();
    if (!h1) return null;
    let el = h1;
    for (let i = 0; i < 14 && el.parentElement && el.parentElement !== document.body; i++) {
      el = el.parentElement;
      if (el.querySelector('[role="article"], [role="feed"]')) break;
      if (buttonsIn(el).some(ACTION)) return el;
    }
    return null;
  }

  const headerButton = (re) => {
    const h = header();
    return h ? buttonsIn(h).find((el) => says(el, re)) || null : null;
  };

  /** friends | pending | incoming | none | follow_only | self | unknown */
  function relationOf() {
    const h = header();
    if (!h) return 'unknown';
    const b = buttonsIn(h);
    const has = (re) => b.some((el) => says(el, re));
    if (has(EDIT_PROFILE)) return 'self';
    if (has(CANCEL_REQ) || has(SENT)) return 'pending';
    if (has(RESPOND)) return 'incoming';
    if (has(ADD_FRIEND)) return 'none';
    if (has(FRIENDS)) return 'friends';
    if (has(FOLLOW)) return 'follow_only';
    return 'unknown';
  }

  /** The words just under the name: counts, category. */
  function headerText() {
    const h = header();
    const h1 = nameHeading();
    return h ? textOf(h).slice(0, 1500) : h1 && h1.parentElement ? textOf(h1.parentElement.parentElement || h1.parentElement).slice(0, 1500) : '';
  }

  function countsOf() {
    const sources = [headerText()];
    Array.from(mainEl().querySelectorAll('a[href*="followers"], a[href*="/friends"], a[href*="sk=friends"]')).slice(0, 8).forEach((a) => sources.push(textOf(a)));
    let followers = null;
    let friends = null;
    for (const t of sources) {
      if (followers === null) { const m = t.match(FOLLOWERS); if (m) followers = parseCount(m[1]); }
      if (friends === null) {
        const m = t.match(FRIENDS_COUNT);
        if (m && !/mutual|kapareho/i.test(t.slice(Math.max(0, (m.index || 0) - 2), (m.index || 0) + m[0].length + 12))) friends = parseCount(m[1]);
      }
    }
    return { followers, friends };
  }

  function nameOf() {
    const h1 = nameHeading();
    // a verified badge or a nickname in brackets may follow the name
    return h1 ? norm(h1.innerText).split('\n')[0].replace(/\s*\(.*\)\s*$/, '').slice(0, 190) : null;
  }

  /** The Intro card: bio lines, work, where they live. */
  function introOf() {
    const title = Array.from(mainEl().querySelectorAll('h2, h3, span')).find((el) => /^(intro|pagpapakilala)$/i.test(norm(el.innerText)) && visible(el));
    if (!title) return { bio: null, work: null, location: null };
    let card = title;
    for (let i = 0; i < 6 && card.parentElement; i++) {
      card = card.parentElement;
      if (norm(card.innerText).length > 40) break;
    }
    const lines = String(card.innerText || '').split('\n').map(norm).filter((l) => l && !/^(intro|pagpapakilala|edit bio|edit details|add hobbies|add featured|see all|tingnan lahat)$/i.test(l));
    const work = lines.find((l) => /^(works? at|worked at|founder|co-?founder|ceo|owner|president|manager|nagtatrabaho sa|nagtrabaho sa)\b/i.test(l) || /\bat\b.+/i.test(l) && /^(\w+\s){0,4}at\b/i.test(l)) || null;
    const where = lines.find((l) => /^(lives in|from|nakatira sa|mula sa|taga)\b/i.test(l)) || null;
    const bio = lines.filter((l) => l !== work && l !== where && !/^(studied|studies|went to|nag-?aral|followed by|sinusubaybayan ng|joined|sumali|\d)/i.test(l)).slice(0, 3).join(' · ');
    return { bio: bio ? bio.slice(0, 600) : null, work: work ? work.slice(0, 300) : null, location: where ? where.replace(/^(lives in|from|nakatira sa|mula sa|taga)\s*/i, '').slice(0, 190) : null };
  }

  const topArticles = () => Array.from(mainEl().querySelectorAll('[role="article"]')).filter((a) => !isCommentArticle(a) && !a.parentElement.closest('[role="article"]'));

  function postWords(article) {
    const msg = article.querySelector('[data-ad-preview="message"], [data-ad-comet-preview="message"]');
    if (msg) return norm(msg.innerText).slice(0, 300);
    const parts = Array.from(article.querySelectorAll('div[dir="auto"], span[dir="auto"]')).map((el) => norm(el.innerText)).filter((t) => t.length > 20);
    return (parts.sort((a, b) => b.length - a.length)[0] || '').slice(0, 300);
  }

  function profileGate() {
    gate();
    if (!nameHeading() && MISSING.test(textOf(mainEl()).slice(0, 2000))) throw new FbError('profile_missing', 'The profile is not available.');
  }

  async function profileReady(steps) {
    gate();
    await pageReady();
    await waitFor(() => header() || MISSING.test(textOf(mainEl()).slice(0, 2000)), 12000, 500);
    profileGate();
    checkLimit(false);
    if (!header()) throw new FbError('page_not_loaded', 'The profile’s buttons did not show (is Facebook set to English or Filipino?).');
    steps.push('Opened the profile');
  }

  // ---- friend_scan ----

  /** Reads the posts and comments on the page now into `people` (key → person). */
  function readActive(people, seen, counts) {
    for (const a of Array.from(mainEl().querySelectorAll('[role="article"]'))) {
      if (seen.has(a)) continue;
      const comment = isCommentArticle(a) || !!a.parentElement.closest('[role="article"]');
      const links = Array.from(a.querySelectorAll('a[href]')).filter((l) => !l.closest('[role="article"]') || l.closest('[role="article"]') === a);
      const strong = links.filter((l) => l.closest('h2, h3, h4, strong'));
      const link = (strong.concat(links)).find((l) => personKey(l.href));
      if (!link) continue;
      seen.add(a);
      const k = personKey(link.href);
      let name = norm(link.innerText || ariaOf(link));
      if (!name || name.length > 80) {
        const m = ariaOf(a).match(/^(?:comment|reply|komento|tugon) (?:by|ni|mula kay) (.{2,80}?)(?: \d| [a-z]+ ago|$)/i);
        name = m ? m[1] : '';
      }
      if (!name || ANONYMOUS.test(name)) continue;
      const p = people.get(k) || { key: k, url: profileUrlOf(k), name: name.slice(0, 190), posts: 0, comments: 0, text: '' };
      if (comment) { p.comments++; counts.comments++; } else { p.posts++; counts.posts++; }
      if (!p.text) {
        const words = comment ? norm(Array.from(a.querySelectorAll('div[dir="auto"]')).map((el) => el.innerText).join(' ')).slice(0, 160) : postWords(a).slice(0, 160);
        p.text = words;
      }
      people.set(k, p);
    }
  }

  async function friendScan(task, steps) {
    gate();
    await pageReady();
    checkLimit(false);
    if (MISSING.test(textOf(mainEl()).slice(0, 1500)) && !mainEl().querySelector('[role="article"]')) throw new FbError('group_missing', 'The group is not available.');
    steps.push('Opened the group');
    const max = Math.max(10, Math.min(150, Number(task.max) || 80));
    const scrolls = Math.max(3, Math.min(16, Number(task.scrolls) || 8));
    const people = new Map();
    const seen = new WeakSet();
    const counts = { posts: 0, comments: 0 };
    await waitFor(() => mainEl().querySelector('[role="article"]'), 12000, 600);
    readActive(people, seen, counts);
    let still = 0;
    for (let i = 0; i < scrolls && people.size < max && still < 4; i++) {
      const before = people.size;
      await glide(randInt(450, 1000));
      await pause(1500, 3800);
      readActive(people, seen, counts);
      still = people.size > before ? 0 : still + 1;
      if (i > 1 && Math.random() < 0.2) {
        await glide(-randInt(150, 400));
        await pause(800, 1800);
      }
      checkLimit(false);
    }
    steps.push('Read ' + counts.posts + ' post(s) and ' + counts.comments + ' comment(s): ' + people.size + ' people');
    return { ok: true, result: { people: Array.from(people.values()).slice(0, max), posts: counts.posts, comments: counts.comments, steps } };
  }

  // ---- friend_look ----

  async function friendLook(task, steps) {
    await profileReady(steps);
    const relation = relationOf();
    const { followers, friends } = countsOf();
    const head = headerText();
    const cat = head.match(CREATOR);
    const intro = introOf();
    const want = Math.max(0, Math.min(6, Number(task.posts) || 5));
    const posts = [];
    if (want > 0) {
      // their latest posts load further down, as a person scrolls to read them
      await lookAround(3, 6, () => (topArticles().length >= want ? true : null));
      for (const a of topArticles().slice(0, want)) {
        const n = readCounts(a);
        posts.push({ text: postWords(a), reactions: n.reactions, comments: n.comments, shares: n.shares });
      }
      await backToTop();
    }
    steps.push('Read the profile: ' + (followers !== null ? followers + ' followers, ' : '') + posts.length + ' post(s)');
    return {
      ok: true,
      result: {
        name: nameOf(), url: location.href, followers, friends, relation: relation === 'unknown' || relation === 'self' ? (relation === 'self' ? 'friends' : 'none') : relation,
        self: relation === 'self', creator: !!cat, category: cat ? cat[1] : null, bio: intro.bio, work: intro.work, location: intro.location, posts, steps,
      },
    };
  }

  // ---- friend_add ----

  async function friendAdd(task, steps) {
    await profileReady(steps);
    // a look around first, like a person deciding
    await lookAround(1, 3);
    await backToTop();
    const relation = relationOf();
    if (relation === 'friends' || relation === 'self') return { ok: true, result: { state: 'already_friends', steps } };
    if (relation === 'pending') return { ok: true, result: { state: 'already_pending', steps } };
    if (relation === 'incoming') return { ok: true, result: { state: 'incoming', steps } };
    if (relation === 'follow_only') return { ok: true, result: { state: 'follow_only', steps } };
    const btn = headerButton(ADD_FRIEND);
    if (!btn) throw new FbError('no_button', 'The profile has no "Add friend" button by the name (is Facebook set to English or Filipino?).');

    // from here on the step is never retried: Facebook may have taken the request
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    await humanPress(btn);
    steps.push('Pressed "' + said(btn).slice(0, 30) + '"');
    let confirmed = false;
    const outcome = await waitFor(() => {
      if (limitText()) return 'limit';
      if (headerButton(CANCEL_REQ) || headerButton(SENT) || (btn.isConnected && (says(btn, CANCEL_REQ) || says(btn, SENT)))) return 'sent';
      return null;
    }, 12000, 600);
    if (outcome === 'limit') checkLimit(true);
    if (outcome !== 'sent') {
      // some profiles ask first ("Do you know them?" / "Send request?"): Confirm, once
      const box = dialogs().pop();
      const ok = box ? buttonsIn(box).find((el) => says(el, CONFIRM)) : null;
      if (ok && !confirmed) {
        confirmed = true;
        await humanPress(ok);
        steps.push('Pressed "' + said(ok).slice(0, 30) + '" in Facebook’s question');
        const again = await waitFor(() => (limitText() ? 'limit' : (headerButton(CANCEL_REQ) || headerButton(SENT) ? 'sent' : null)), 10000, 600);
        if (again === 'limit') checkLimit(true);
        if (again === 'sent') return { ok: true, result: { state: 'requested', pressed: true, steps } };
      }
      return { ok: false, error: { code: 'unsure', message: '"Add friend" was pressed but Facebook did not show "Cancel request"; the profile is checked later.' }, result: { pressed: true, steps } };
    }
    steps.push('Facebook shows the request as sent');
    return { ok: true, result: { state: 'requested', pressed: true, steps } };
  }

  // ---- friend_check ----

  async function friendCheck(task, steps) {
    await profileReady(steps);
    await lookAround(0, 2);
    const relation = relationOf();
    const { followers } = countsOf();
    steps.push('Read the buttons: ' + relation);
    return { ok: true, result: { relation: relation === 'self' ? 'friends' : relation === 'unknown' ? 'none' : relation, followers, steps } };
  }

  // ---- friend_cancel ----

  async function friendCancel(task, steps) {
    await profileReady(steps);
    await lookAround(0, 2);
    await backToTop();
    const relation = relationOf();
    if (relation === 'friends') return { ok: true, result: { state: 'friends', steps } };
    if (relation !== 'pending') return { ok: true, result: { state: 'not_pending', steps } };
    let btn = headerButton(CANCEL_REQ);
    if (!btn) {
      // newer profiles: "Requested" opens a small menu with "Cancel request"
      const opener = headerButton(SENT);
      if (!opener) throw new FbError('no_button', 'The profile has no "Cancel request" button.');
      await humanPress(opener);
      steps.push('Opened "' + said(opener).slice(0, 30) + '"');
      btn = await waitFor(() => Array.from(document.querySelectorAll('[role="menuitem"], [role="button"], [role="option"]')).filter(visible).find((el) => says(el, CANCEL_REQ)) || null, 6000, 400);
      if (!btn) throw new FbError('no_button', 'The "Cancel request" choice did not show.');
    }
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    const before = new Set(dialogs());
    await humanPress(btn);
    steps.push('Pressed "' + said(btn).slice(0, 30) + '"');
    // Facebook may ask "Cancel request?": Confirm
    const box = await waitFor(() => dialogs().find((d) => !before.has(d)) || null, 3000, 400);
    if (box) {
      const ok = buttonsIn(box).find((el) => says(el, CONFIRM));
      if (ok) {
        await humanPress(ok);
        steps.push('Confirmed');
      }
    }
    const done = await waitFor(() => (limitText() ? 'limit' : (headerButton(ADD_FRIEND) ? 'cancelled' : null)), 10000, 600);
    if (done === 'limit') checkLimit(true);
    if (done !== 'cancelled') return { ok: false, error: { code: 'unsure', message: '"Cancel request" was pressed but "Add friend" did not come back.' }, result: { pressed: true, steps } };
    return { ok: true, result: { state: 'cancelled', steps } };
  }

  // ---- friend_self ----

  async function friendSelf(task, steps) {
    await profileReady(steps);
    const { followers, friends } = countsOf();
    steps.push('Read your profile');
    return { ok: true, result: { name: nameOf(), url: location.href, followers, friends, steps } };
  }

  const STEPS = { friend_scan: friendScan, friend_look: friendLook, friend_add: friendAdd, friend_check: friendCheck, friend_cancel: friendCancel, friend_self: friendSelf };

  async function run(task) {
    const steps = [];
    try {
      const fn = task && STEPS[task.type];
      if (!fn) throw new FbError('bad_task', 'Unknown step.');
      return await fn(task, steps);
    } catch (e) {
      const code = e instanceof FbError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: { steps, pressed: !!(e && e.pressed) } };
    }
  }

  globalThis.__axisFriends = { v: V, run, personKey, LIMIT };
})();
