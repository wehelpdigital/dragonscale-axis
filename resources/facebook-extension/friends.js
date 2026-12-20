/*
 * DS AXIS Facebook Sharer — the friend finder's steps inside the Facebook tab (1.8.0,
 * 2026-12-17). Injected after facebook.js, whose helpers it uses (__axisFacebook.kit):
 * the same way of reading what Facebook shows (by its words, English and common
 * Filipino), of waiting and of pressing like a person.
 *
 *  friend_scan    a group's newest posts: who wrote them and who commented under them
 *                 (name, profile address, how many posts and comments, a few words),
 *                 read while scrolling down like a person. Nothing is pressed.
 *  friend_look    a person's profile: name, followers, friends, mutual friends, whether it
 *                 is a professional account ("Profile · Digital creator", or followers and
 *                 following under the name), the Intro (bio, work, where), their latest posts
 *                 and how they did, when they posted over the last weeks (1.10.0), and
 *                 whether you are friends already / a request waits either way / only
 *                 "Follow" shows. Only the profile's "..." menu may be opened.
 *  friend_add     the profile's own "Add friend" button (the one by their name, never a
 *                 suggestion's); then it watches for "Cancel request" (sent) or Facebook's
 *                 limit message ("You can't use this feature right now": code fb_limit).
 *  friend_check   the profile again: friends now, still waiting, or neither.
 *  friend_cancel  the profile's "Cancel request" (or "Requested" > "Cancel request"), and
 *                 Facebook's own "Cancel request?" confirmation.
 *  friend_self    your own profile (/me): your name, address, followers and friends.
 *  friend_mine    (1.10.0, 2026-12-20) your own friends list: names, profile addresses and
 *                 the line under each name. Nothing is pressed.
 *  friend_list    (1.10.0) one friend's friends list, read the same way, with the mutual
 *                 friends; a list they keep hidden is said to be hidden.
 *
 * (1.10.0) Professional accounts often show only "Follow", with "Add friend" in the "..."
 * menu beside it: the menu is opened and used like the buttons by the name.
 *
 * Facebook can still restrict an account that sends friend requests; DS AXIS keeps the
 * pace low (a few a day, hours apart, days off) and stops for days at any limit message.
 */
(() => {
  const V = 2;
  if (globalThis.__axisFriends && globalThis.__axisFriends.v >= V) return;
  const fb = globalThis.__axisFacebook;
  if (!fb || !fb.kit) return;
  const {
    FbError, pause, randInt, waitFor, norm, visible, shown, ariaOf, textOf, said, says, disabled, clickables, hover,
    mainEl, dialogs, humanPress, glide, lookAround, backToTop, gate, pageReady, parseCount, readCounts, isCommentArticle, notices, NUM,
  } = fb.kit;

  // ---- what Facebook's buttons say ----

  const ADD_FRIEND = /^(add friend|add as friend|magdagdag ng kaibigan|i-?add bilang kaibigan|idagdag bilang kaibigan|mag-?add ng kaibigan|i-?add ang kaibigan)$/i;
  const FRIENDS = /^(friends|friend|kaibigan|mga kaibigan|magkaibigan)$/i;
  const CANCEL_REQ = /^(cancel request|cancel friend request|kanselahin ang (request|kahilingan)|ikansela ang (request|kahilingan))$/i;
  const SENT = /^(request sent|requested|friend request sent|naipadala na ang (request|kahilingan)|naipadala ang (request|kahilingan))$/i;
  const RESPOND = /^(respond|confirm request|tumugon|kumpirmahin ang (request|kahilingan))$/i;
  const FOLLOW = /^(follow|sundan|i-?follow|subaybayan)$/i;
  const FOLLOWING = /^(following|sinusundan|sinusubaybayan|naka-?follow)$/i;
  const UNFRIEND = /^(unfriend|i-?unfriend|alisin (sa|bilang) (mga )?kaibigan)$/i;
  /** The "..." beside the profile's buttons. */
  const MORE = /^(more|options|more options|see options|(profile settings,? )?see more( options)?|higit pa|iba pa|mga opsyon|iba pang opsyon|tingnan ang (mga|iba pang) opsyon)$/i;
  const MESSAGE = /^(message|send message|mensahe|magpadala ng mensahe)$/i;
  const EDIT_PROFILE = /^(edit profile|i-?edit ang profile|baguhin ang profile)$/i;
  const CONFIRM_ADD = /^(confirm|send (friend )?request|yes|ok|kumpirmahin|oo|ipadala ang (request|kahilingan))$/i;
  const CONFIRM = /^(confirm|cancel request|yes|ok|kumpirmahin|oo|kanselahin ang (request|kahilingan))$/i;

  /** Facebook saying it will not let you do this now: the whole finder stops for days. */
  const LIMIT = /(you can.t use this feature (right )?now|you.?re temporarily (blocked|restricted)|temporarily blocked|this feature is temporarily|we limit how often|slow down|you.?ve reached the limit|you have reached the limit|reached the (friend request )?limit|misusing this feature|going too fast|you can.t send (a |any more |more )?friend requests?|can.t send friend requests|you.?ve sent too many|too many friend requests|pansamantalang na-?(block|limitahan)|hindi mo (pa )?magagamit ang feature na ito|naabot mo na ang limitasyon)/i;

  const MISSING = /this content isn.t available|this page isn.t available|content not found|this profile isn.t available|hindi available ang (content|page|profile)/i;

  const FOLLOWERS = new RegExp(NUM + '\\s+(?:followers?|(?:na |mga )?(?:tagasubaybay|tagasunod|follower))\\b', 'i');
  const FOLLOWING_COUNT = new RegExp(NUM + '\\s+(?:following|(?:na |ang )?(?:sinusundan|sinusubaybayan))\\b', 'i');
  /** A personal profile with followers: "Followed by 1,234 people" in the Intro. */
  const FOLLOWED_BY = new RegExp('(?:followed by|sinusundan ng|sinusubaybayan ng)\\s+' + NUM + '\\s+(?:people|(?:na )?(?:tao|katao))\\b', 'i');
  const MUTUAL = new RegExp(NUM + '\\s+(?:mutual(?: friends?)?|(?:na )?(?:mutual|(?:mag)?kapareho(?:ng)?)(?: na)? (?:kaibigan|friends?))\\b', 'i');
  const FRIENDS_COUNT = new RegExp(NUM + '\\s+(?:friends?|(?:na |mga )?kaibigan)\\b', 'i');
  const CREATOR = /\b(digital creator|content creator|video creator|gaming video creator|public figure|blogger|personal blog|influencer|creator|artist|musician|athlete|entrepreneur|journalist|author|coach|youtuber|vlogger|gamer|tagalikha(?: ng (?:digital )?content)?)\b/i;
  /** "Profile · Digital creator", Facebook's own line on a professional account (a Page says "Page · ..."). */
  const CATEGORY_LINE = /^(?:profile|page|pahina)\s*[·•∙]\s*(.{2,100})$/i;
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

  const ACTION = (el) => [ADD_FRIEND, FRIENDS, CANCEL_REQ, SENT, RESPOND, FOLLOW, FOLLOWING, MESSAGE, EDIT_PROFILE].some((re) => says(el, re));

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
    if (has(FOLLOW) || has(FOLLOWING)) return 'follow_only';
    return 'unknown';
  }

  // ---- the "..." menu beside the profile's buttons (1.10.0) ----

  const lineSays = (el, re) => says(el, re) || re.test(norm(String(el.innerText || '').split('\n')[0]));
  const menuItems = () => Array.from(document.querySelectorAll('[role="menu"] [role="menuitem"], [role="menuitem"], [role="menu"] [role="button"], [role="listbox"] [role="option"]')).filter(shown);

  function moreButton() {
    const h = header();
    if (!h) return null;
    const b = buttonsIn(h).filter((el) => !ACTION(el));
    return b.find((el) => says(el, MORE)) || b.find((el) => el.getAttribute('aria-haspopup') === 'menu' && !textOf(el)) || null;
  }

  /** Opens the "..." menu; its items, or null when there is none or it did not open. */
  async function openMenu() {
    const btn = moreButton();
    if (!btn) return null;
    const before = new Set(menuItems());
    await humanPress(btn);
    const open = await waitFor(() => { const now = menuItems().filter((el) => !before.has(el)); return now.length ? now : null; }, 5000, 300);
    if (!open) return null;
    await pause(500, 1200); // (its items come one after another)
    return menuItems().filter((el) => !before.has(el));
  }

  async function closeMenu() {
    if (!menuItems().length) return;
    const at = document.activeElement || document.body;
    ['keydown', 'keyup'].forEach((t) => at.dispatchEvent(new KeyboardEvent(t, { key: 'Escape', code: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true })));
    if (await waitFor(() => !menuItems().length, 1500, 250)) return;
    const btn = moreButton();
    if (btn) await humanPress(btn);
    await waitFor(() => !menuItems().length, 1500, 250);
  }

  /** What the menu's items say about the two of you: pending | incoming | none | friends, or null. */
  function relationIn(items) {
    const has = (re) => items.some((el) => lineSays(el, re));
    if (has(CANCEL_REQ) || has(SENT)) return 'pending';
    if (has(RESPOND)) return 'incoming';
    if (has(UNFRIEND)) return 'friends';
    if (has(ADD_FRIEND)) return 'none';
    return null;
  }

  /** The relation by the name, or else in the "..." menu when only "Follow" shows. {relation, menu} */
  async function relationDeep(steps) {
    const relation = relationOf();
    if (relation !== 'follow_only') return { relation, menu: false };
    await backToTop();
    const items = await openMenu();
    if (!items) return { relation, menu: false };
    const inMenu = relationIn(items);
    await closeMenu();
    steps.push(inMenu ? 'Only "Follow" shows by the name; the "..." menu has the friend request' : 'Only "Follow" shows, also in the "..." menu');
    return inMenu ? { relation: inMenu, menu: true } : { relation, menu: false };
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
        // (1.10.0: "1.2K friends · 12 mutual" is 1,200 friends; "12 friends in common" is not a count of theirs)
        const m = t.match(FRIENDS_COUNT);
        if (m && !/^\s*(in common|mutual)/i.test(t.slice((m.index || 0) + m[0].length))) friends = parseCount(m[1]);
      }
    }
    return { followers, friends };
  }

  /** Mutual friends, from the words under the name ("12 mutual", "Juan, Ana and 5 other mutual friends" is left out). */
  function mutualOf() {
    const m = headerText().match(MUTUAL);
    return m ? parseCount(m[1]) : null;
  }

  /** The lines a person reads outside the posts: under the name and in the Intro. */
  function profileLines() {
    const out = [];
    const name = (nameOf() || '').toLowerCase();
    const h = header();
    const intro = introCard();
    [h, intro].forEach((el) => {
      if (el) String(el.innerText || '').slice(0, 4000).split('\n').map(norm).forEach((l) => { if (l && l.toLowerCase() !== name) out.push(l); });
    });
    // "Profile · Digital creator" also stands on its own in newer layouts
    Array.from(mainEl().querySelectorAll('span, div')).slice(0, 2500).forEach((el) => {
      const t = el.textContent || '';
      if (t.length < 120 && /[·•∙]/.test(t) && !el.closest('[role="article"]') && CATEGORY_LINE.test(norm(t)) && visible(el)) out.push(norm(t));
    });
    return out;
  }

  /**
   * A professional account or not: {pro, category}. Facebook writes "Profile · <category>" in
   * the Intro of one (or the category alone), and "15K followers · 320 following" under its name;
   * a personal profile shows its friends there, and at most "Followed by ... people" in the Intro.
   */
  function professionalOf() {
    const lines = profileLines();
    const named = lines.map((l) => l.match(CATEGORY_LINE)).find(Boolean);
    const alone = lines.find((l) => l.length <= 60 && CREATOR.test(l) && norm(l.replace(CREATOR, '')) === '');
    const head = headerText();
    const counts = FOLLOWERS.test(head) && FOLLOWING_COUNT.test(head);
    return { pro: !!(named || alone || counts), category: named ? named[1].slice(0, 120) : alone ? alone.slice(0, 120) : null };
  }

  function nameOf() {
    const h1 = nameHeading();
    // a verified badge or a nickname in brackets may follow the name
    return h1 ? norm(h1.innerText).split('\n')[0].replace(/\s*\(.*\)\s*$/, '').slice(0, 190) : null;
  }

  function introCard() {
    const title = Array.from(mainEl().querySelectorAll('h2, h3, span')).find((el) => /^(intro|pagpapakilala)$/i.test(norm(el.innerText)) && visible(el));
    if (!title) return null;
    let card = title;
    for (let i = 0; i < 6 && card.parentElement; i++) {
      card = card.parentElement;
      if (norm(card.innerText).length > 40) break;
    }
    return card;
  }

  /** The Intro card: bio lines, work, where they live, and how many follow a personal profile. */
  function introOf() {
    const card = introCard();
    if (!card) return { bio: null, work: null, location: null, followedBy: null };
    const lines = String(card.innerText || '').split('\n').map(norm).filter((l) => l && !/^(intro|pagpapakilala|edit bio|edit details|add hobbies|add featured|see all|tingnan lahat)$/i.test(l));
    const work = lines.find((l) => /^(works? at|worked at|founder|co-?founder|ceo|owner|president|manager|nagtatrabaho sa|nagtrabaho sa)\b/i.test(l) || /\bat\b.+/i.test(l) && /^(\w+\s){0,4}at\b/i.test(l)) || null;
    const where = lines.find((l) => /^(lives in|from|nakatira sa|mula sa|taga)\b/i.test(l)) || null;
    const followed = lines.map((l) => l.match(FOLLOWED_BY)).find(Boolean);
    const bio = lines.filter((l) => l !== work && l !== where && !CATEGORY_LINE.test(l) && !/^(studied|studies|went to|nag-?aral|followed by|sinusubaybayan ng|joined|sumali|\d)/i.test(l)).slice(0, 3).join(' · ');
    return { bio: bio ? bio.slice(0, 600) : null, work: work ? work.slice(0, 300) : null, location: where ? where.replace(/^(lives in|from|nakatira sa|mula sa|taga)\s*/i, '').slice(0, 190) : null,
      followedBy: followed ? parseCount(followed[1]) : null };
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

  // ---- when a post was made (1.10.0) ----

  const MONTHS = { jan: 0, ene: 0, feb: 1, peb: 1, mar: 2, apr: 3, abr: 3, may: 4, jun: 5, hun: 5, jul: 6, hul: 6, aug: 7, ago: 7, sep: 8, set: 8, oct: 9, okt: 9, nov: 10, nob: 10, dec: 11, dis: 11 };
  const MONTH = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch|so)?|apr(?:il)?|may(?:o)?|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?'
    + '|ene(?:ro)?|peb(?:rero)?|abr(?:il)?|hun(?:yo)?|hul(?:yo)?|ago(?:sto)?|set(?:yembre)?|okt(?:ubre)?|nob(?:yembre)?|dis(?:yembre)?)\\.?';
  const WEEKDAY = '(?:(?:sun|mon|tues?|wed(?:nes)?|thu(?:rs)?|fri|sat(?:ur)?)(?:day)?|linggo|lunes|martes|miy[ei]rkules|huwebes|biyernes|sabado)';
  const CLOCK = '(?:,?\\s*(?:at|nang|ng|alas|sa|·|,)?\\s*(\\d{1,2}):(\\d{2})(?::\\d{2})?\\s*(am|pm|n\\.?u\\.?|n\\.?h\\.?|n\\.?g\\.?)?)?';
  const DAY_FIRST = new RegExp('^(?:' + WEEKDAY + ',?\\s+)?(?:ika-?)?(\\d{1,2})\\s+(?:ng\\s+)?' + MONTH + '(?:,?\\s+(\\d{4}))?' + CLOCK + '$', 'i');
  const MONTH_FIRST = new RegExp('^(?:' + WEEKDAY + ',?\\s+)?' + MONTH + '\\s+(\\d{1,2})(?:,?\\s+(\\d{4}))?' + CLOCK + '$', 'i');
  const YESTERDAY = new RegExp('^(?:yesterday|kahapon)' + CLOCK + '$', 'i');
  const ON_WEEKDAY = new RegExp('^(' + WEEKDAY + ')' + CLOCK + '$', 'i');
  const AGO = /^(\d{1,3}|an?|isang)\s*(s|secs?|seconds?|segundo|m|mins?|minutes?|minuto|h|hrs?|hours?|oras|d|days?|araw|w|wks?|weeks?|linggo|mos?|months?|buwan|y|yrs?|years?|taon)\.?(?:\s+(?:ago|(?:na )?(?:ang )?nakalipas|na ang nakararaan))?$/i;
  const DAY_ORDER = [/^(sun|linggo)/i, /^(mon|lunes)/i, /^(tue|martes)/i, /^(wed|miy)/i, /^(thu|huwebes)/i, /^(fri|biyernes)/i, /^(sat|sabado)/i];

  /** A post's time as Facebook words it ("3d", "December 5 at 10:12 AM", "Monday, December 15, 2025 at 3:04 PM") → unix seconds, or null. */
  function parseWhen(text, nowMs) {
    const t = norm(text);
    if (!t || t.length > 70) return null;
    const now = nowMs || Date.now();
    const secs = (ms) => Math.floor(ms / 1000);
    if (/^(just now|now|ngayon lang|ngayon)$/i.test(t)) return secs(now);
    let m = t.match(AGO);
    if (m) {
      const n = /^\d/.test(m[1]) ? Number(m[1]) : 1;
      const u = m[2].toLowerCase();
      const unit = /^s/.test(u) ? 1 : /^(mo|buwan)/.test(u) ? 30 * 86400 : /^m/.test(u) ? 60 : /^(h|oras)/.test(u) ? 3600 : /^(d|araw)/.test(u) ? 86400 : /^(w|linggo)/.test(u) ? 7 * 86400 : 365 * 86400;
      return secs(now) - n * unit;
    }
    const today = new Date(now);
    const at = (y, mo, d, hh, mm, half) => {
      let h = hh === undefined ? 12 : Number(hh);
      if (/^p|^n\.?[hg]/i.test(half || '') && h < 12) h += 12;
      if (/^a|^n\.?u/i.test(half || '') && h === 12) h = 0;
      const x = new Date(y, mo, d, h, Number(mm || 0));
      return x.getMonth() === mo && x.getDate() === d ? x.getTime() : NaN;
    };
    m = t.match(YESTERDAY);
    if (m) { const y = new Date(now - 86400000); return secs(at(y.getFullYear(), y.getMonth(), y.getDate(), m[1], m[2], m[3])); }
    m = t.match(ON_WEEKDAY);
    if (m) {
      const day = DAY_ORDER.findIndex((re) => re.test(m[1]));
      const y = new Date(now - (((today.getDay() - day + 7) % 7) || 7) * 86400000);
      return secs(at(y.getFullYear(), y.getMonth(), y.getDate(), m[2], m[3], m[4]));
    }
    let y; let mo; let d; let clock;
    if ((m = t.match(MONTH_FIRST))) { mo = m[1]; d = m[2]; y = m[3]; clock = [m[4], m[5], m[6]]; } else if ((m = t.match(DAY_FIRST))) { d = m[1]; mo = m[2]; y = m[3]; clock = [m[4], m[5], m[6]]; } else return null;
    const month = MONTHS[mo.slice(0, 3).toLowerCase()];
    let ms = at(y ? Number(y) : today.getFullYear(), month, Number(d), ...clock);
    // no year: the latest such day
    if (!y && ms > now + 86400000) ms = at(today.getFullYear() - 1, month, Number(d), ...clock);
    return Number.isFinite(ms) && ms <= now + 2 * 86400000 ? secs(ms) : null;
  }

  /**
   * What a time link shows, every way Facebook writes one: its label, the hidden element it
   * names, the drawn text it uses (svg <use>), its own text, and that text as seen on screen
   * (Facebook mixes in letters nobody sees).
   */
  function timeTexts(a) {
    const out = [];
    const add = (s) => { const t = norm(s); if (t && t.length <= 70) out.push(t); };
    [a].concat(Array.from(a.querySelectorAll('[aria-label], [aria-labelledby], time, abbr'))).slice(0, 12).forEach((el) => {
      add(el.getAttribute('aria-label'));
      String(el.getAttribute('aria-labelledby') || '').split(/\s+/).filter(Boolean).forEach((id) => { const by = document.getElementById(id); if (by) add(by.textContent); });
      if (el.tagName === 'ABBR') add(el.getAttribute('title'));
    });
    Array.from(a.querySelectorAll('use')).slice(0, 3).forEach((u) => {
      const id = (u.getAttribute('href') || u.getAttribute('xlink:href') || '').replace(/^#/, '');
      const by = id && document.getElementById(id);
      if (by) add(by.textContent);
    });
    add(textOf(a));
    const box = a.getBoundingClientRect();
    const seen = Array.from(a.querySelectorAll('span, b, i')).filter((el) => !el.children.length && el.textContent).map((el) => ({ el, r: el.getBoundingClientRect() }))
      .filter(({ el, r }) => r.width > 0 && r.height > 0 && r.top < box.bottom && r.bottom > box.top && getComputedStyle(el).position !== 'absolute')
      .sort((x, y) => x.r.left - y.r.left);
    if (seen.length > 1) add(seen.map(({ el }) => el.textContent).join(''));
    return out;
  }

  const within = (el, article) => el.closest('[role="article"]') === article || !el.closest('[role="article"]');

  /** The small links under a post's author that can be its time (the author, photos and the words are not). */
  function timeLinks(article) {
    return Array.from(article.querySelectorAll('a')).filter((a) => {
      if (!within(a, article) || a.closest('h1, h2, h3, h4, strong, [data-ad-preview="message"], [data-ad-comet-preview="message"]') || a.querySelector('img, image, video, strong')) return false;
      const r = a.getBoundingClientRect();
      return r.width > 0 && r.height > 0 && r.height <= 40 && r.width <= 320 && !/\/(hashtag|followers|following|friends)\b|[?&]comment_id=/i.test(a.getAttribute('href') || '');
    }).slice(0, 8);
  }

  /** When a post was made: from its time link, or from the full date Facebook shows when the mouse is on it ($hovers left). */
  async function timeOfPost(article, hovers) {
    const stamp = Array.from(article.querySelectorAll('[data-utime], time[datetime]')).find((el) => within(el, article));
    if (stamp) {
      const n = Number(stamp.getAttribute('data-utime')) || Math.floor(Date.parse(stamp.getAttribute('datetime') || '') / 1000);
      if (n > 1e9) return n;
    }
    const links = timeLinks(article);
    for (const a of links) {
      for (const t of timeTexts(a)) { const when = parseWhen(t); if (when) return when; }
    }
    for (const a of links.slice(0, 3)) {
      if (hovers.left <= 0) return null;
      // (before the mouse is on it, a time link names the page it is on; any other person's link is a name)
      const whose = personKey(a.href);
      if ((whose && whose !== personKey(location.href)) || textOf(a) === nameOf() || textOf(a).length > 120) continue;
      hovers.left--;
      hover(a);
      a.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
      const when = await waitFor(() => {
        for (const tip of document.querySelectorAll('[role="tooltip"]')) { const w = parseWhen(textOf(tip)); if (w) return w; }
        return null;
      }, 1800, 250);
      ['mouseout', 'mouseleave'].forEach((t) => a.dispatchEvent(new MouseEvent(t, { bubbles: t === 'mouseout', cancelable: true, view: window })));
      a.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
      await pause(200, 600);
      if (when) return when;
    }
    return null;
  }

  // ---- friend_look ----

  const PINNED = /^(pinned post|featured|naka-?pin(?: na post)?|itinatampok)\b/i;
  const NO_POSTS = /no posts (available|to show|yet)|walang (mga )?(available na )?post/i;
  const WEEK = 7 * 86400;

  /** Their posts on the page (some layouts leave out role="article"). */
  const profilePosts = () => {
    const a = topArticles();
    return a.length ? a : Array.from(mainEl().querySelectorAll('[aria-posinset]')).filter((el) => !el.parentElement.closest('[aria-posinset]') && textOf(el).length > 10);
  };

  /**
   * Reads their posts while scrolling down: when each was made, and the first few with their
   * words and numbers. It ends when `want` posts of the last `weeks` weeks are dated, when the
   * posts reached are older than that (then the weeks were read through: `complete`), at the
   * last post, or when it has scrolled enough for one visit.
   */
  async function readPosts(want, weeks, steps) {
    const since = Math.floor(Date.now() / 1000) - weeks * WEEK;
    const until = Date.now() + 140000;
    const hovers = { left: 30 };
    const tries = new Map(); // post → times looked at without a date
    const done = new Set();
    const dates = [];
    const posts = [];
    let older = 0;
    let still = 0;
    let ended = false;
    let grew = false;
    const read = async () => {
      let fresh = 0;
      for (const a of profilePosts()) {
        if (done.has(a) || (tries.get(a) || 0) >= 2 || textOf(a).length < 3) continue; // (an empty one is still loading)
        if (!tries.has(a)) fresh++;
        const when = await timeOfPost(a, hovers);
        if (when) done.add(a); else tries.set(a, (tries.get(a) || 0) + 1);
        if (posts.length < 6 && (when || tries.get(a) === 1)) {
          const n = readCounts(a);
          posts.push({ text: postWords(a), reactions: n.reactions, comments: n.comments, shares: n.shares });
        }
        if (!when) continue;
        dates.push(when);
        if (when >= since) older = 0;
        else if (!PINNED.test(textOf(a).slice(0, 40))) older++;
        if (dates.filter((t) => t >= since).length >= want || older >= 2) break;
      }
      return fresh;
    };
    const enough = () => dates.filter((t) => t >= since).length >= want || older >= 2;

    await waitFor(() => profilePosts().length || NO_POSTS.test(textOf(mainEl()).slice(-3000)), 6000, 500);
    await read();
    const scrolls = Math.min(50, want * 2 + 8);
    for (let i = 0; i < scrolls && !enough() && Date.now() < until; i++) {
      await glide(randInt(450, 1000));
      await pause(900, 2300);
      const fresh = await read();
      if (fresh) grew = true;
      const page = document.scrollingElement || document.documentElement;
      const bottom = page.scrollTop + window.innerHeight >= page.scrollHeight - 80;
      still = fresh || !bottom ? 0 : still + 1;
      if (still >= 4) { ended = true; break; }
      if (bottom && !fresh) await pause(1200, 2600); // (more posts are loading)
      if (i % 5 === 4) checkLimit(false);
    }
    const undated = Array.from(tries.keys()).filter((a) => !done.has(a)).length;
    // older posts reached, or the last one (scrolling did bring more before it stopped: a page that
    // loads nothing more is not a quiet account), or a profile that says it has none
    const through = older >= 2 || (ended && ((dates.length > 0 && grew) || NO_POSTS.test(textOf(mainEl()).slice(-3000))));
    const inside = dates.filter((t) => t >= since).length;
    steps.push('Dated ' + dates.length + ' post(s), ' + inside + ' in the last ' + weeks + ' weeks' + (undated ? ', ' + undated + ' without a date' : ''));
    return { posts, activity: { dates, complete: through && undated * 4 <= dates.length, weeks, undated } };
  }

  async function friendLook(task, steps) {
    await profileReady(steps);
    let { followers } = countsOf();
    const { friends } = countsOf();
    const mutual = mutualOf();
    const { pro, category } = professionalOf();
    const intro = introOf();
    if (followers === null) followers = intro.followedBy;
    const want = Math.max(0, Math.min(40, Number(task.posts) || 0));
    const weeks = Math.max(1, Math.min(12, Number(task.weeks) || 8));
    const read = want > 0 ? await readPosts(want, weeks, steps) : { posts: [], activity: { dates: [], complete: false, weeks, undated: 0 } };
    await backToTop();
    const { relation, menu } = await relationDeep(steps);
    checkLimit(false);
    steps.push('Read the profile: ' + (pro ? 'professional account, ' : 'personal account, ') + (followers !== null ? followers + ' followers, ' : '') + (friends !== null ? friends + ' friends, ' : '') + read.posts.length + ' post(s)');
    return {
      ok: true,
      result: {
        name: nameOf(), url: location.href, followers, friends, mutual, relation: relation === 'unknown' ? 'none' : relation === 'self' ? 'friends' : relation, inMenu: menu,
        self: relation === 'self', creator: pro, category, bio: intro.bio, work: intro.work, location: intro.location, posts: read.posts, activity: read.activity, steps,
      },
    };
  }

  // ---- friend_mine, friend_list (1.10.0) ----

  const NOBODY = /no friends to show|no mutual friends|walang (mga )?(kaibigan(g)?|friends?)( na)? (maipapakita|ipapakita|na ipapakita)/i;
  const CARD_NOISE = /^(add friend|friends?|message|follow|following|more|options|cancel request|confirm|delete|remove|respond|requested|request sent|unfriend|[·•∙]|magdagdag ng kaibigan|mensahe|sundan|kaibigan)$/i;

  /** The "Friends" block of a profile's friends page: the biggest one that holds no other section's heading. */
  function friendsBlock() {
    const main = mainEl();
    const head = Array.from(main.querySelectorAll('h2, h3')).find((h) => /^(friends|mga kaibigan|kaibigan)\b/i.test(textOf(h)) && visible(h));
    if (!head) return null;
    let el = head;
    while (el.parentElement && el.parentElement !== main && main.contains(el.parentElement)
      && !el.parentElement.querySelector('h1') && el.parentElement.querySelectorAll('h2').length <= 1) el = el.parentElement;
    return el;
  }

  /** The people on the page now into `people` (key → person), each card read once. */
  function readFriendCards(people, skip) {
    const block = friendsBlock();
    if (!block) return;
    const links = Array.from(block.querySelectorAll('a[href]')).filter((a) => !a.closest('[role="tablist"]') && a.getAttribute('role') !== 'tab');
    const keys = new Map(links.map((a) => [a, personKey(a.href)]));
    for (const a of links) {
      const k = keys.get(a);
      if (!k || skip.has(k) || people.has(k)) continue;
      const mine = links.filter((l) => keys.get(l) === k);
      // the card: the biggest block that holds this person's links only
      let card = a;
      while (card.parentElement && card.parentElement !== block && !Array.from(card.parentElement.querySelectorAll('a[href]')).some((l) => { const o = keys.get(l); return o && o !== k; })) card = card.parentElement;
      const named = mine.map((l) => norm(String(l.innerText || '').split('\n')[0])).find((t) => t && t.length <= 80 && !MUTUAL.test(t));
      const name = named || mine.map(ariaOf).find((t) => t && t.length <= 80) || '';
      if (!name) continue;
      const lines = String(card.innerText || '').split('\n').map(norm).filter((l) => l && l !== name && !CARD_NOISE.test(l));
      const m = lines.map((l) => l.match(MUTUAL)).find(Boolean);
      people.set(k, {
        url: profileUrlOf(k), name: name.slice(0, 190), text: lines.filter((l) => !MUTUAL.test(l)).slice(0, 3).join(' · ').slice(0, 300),
        mutual: m ? parseCount(m[1]) : null, friend: buttonsIn(card).some((el) => says(el, FRIENDS)),
      });
    }
  }

  async function friendsOf(task, steps, mine) {
    gate();
    await pageReady();
    await waitFor(() => friendsBlock() || NOBODY.test(textOf(mainEl())) || MISSING.test(textOf(mainEl()).slice(0, 2000)), 12000, 500);
    profileGate();
    checkLimit(false);
    steps.push(mine ? 'Opened your friends list' : 'Opened the friends list');
    const max = Math.max(10, Math.min(mine ? 600 : 200, Number(task.max) || (mine ? 500 : 120)));
    const scrolls = Math.max(3, Math.min(80, Number(task.scrolls) || (mine ? 50 : 14)));
    const people = new Map();
    const own = personKey(location.href);
    const skip = new Set(own ? [own] : []);
    await waitFor(() => { readFriendCards(people, skip); return people.size || NOBODY.test(textOf(friendsBlock() || mainEl())); }, 9000, 600);
    const until = Date.now() + (mine ? 270000 : 150000);
    let still = 0;
    for (let i = 0; i < scrolls && people.size > 0 && people.size < max && still < 4 && Date.now() < until; i++) {
      const before = people.size;
      await glide(randInt(500, 1100));
      await pause(mine ? 700 : 1200, mine ? 1900 : 3200);
      readFriendCards(people, skip);
      still = people.size > before ? 0 : still + 1;
      if (still) await pause(700, 1600);
      if (i > 1 && Math.random() < 0.12) {
        await glide(-randInt(150, 400));
        await pause(700, 1600);
      }
      if (i % 6 === 5) checkLimit(false);
    }
    const hidden = people.size === 0;
    if (hidden && !NOBODY.test(textOf(friendsBlock() || mainEl()))) throw new FbError('page_not_loaded', 'The friends list did not show (is Facebook set to English or Filipino?).');
    steps.push(hidden ? 'The list shows nobody' : 'Read ' + people.size + ' people');
    return { ok: true, result: { people: Array.from(people.values()).slice(0, max), hidden, steps } };
  }

  const friendMine = (task, steps) => friendsOf(task, steps, true);
  const friendList = (task, steps) => friendsOf(task, steps, false);

  // ---- friend_add ----

  async function friendAdd(task, steps) {
    await profileReady(steps);
    // a look around first, like a person deciding
    await lookAround(1, 3);
    await backToTop();
    const { relation, menu } = await relationDeep(steps);
    if (relation === 'friends' || relation === 'self') return { ok: true, result: { state: 'already_friends', steps } };
    if (relation === 'pending') return { ok: true, result: { state: 'already_pending', steps } };
    if (relation === 'incoming') return { ok: true, result: { state: 'incoming', steps } };
    if (relation === 'follow_only') return { ok: true, result: { state: 'follow_only', steps } };
    // (1.10.0: in the "..." menu where only "Follow" shows by the name)
    const btn = menu ? ((await openMenu()) || []).find((el) => lineSays(el, ADD_FRIEND)) : headerButton(ADD_FRIEND);
    if (!btn) throw new FbError('no_button', 'The profile has no "Add friend" button by the name (is Facebook set to English or Filipino?).');

    const had = new Set(dialogs());
    const asking = () => dialogs().filter((d) => !had.has(d)).pop() || null;
    // from here on the step is never retried: Facebook may have taken the request
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    await humanPress(btn);
    steps.push('Pressed "' + said(btn).slice(0, 30) + '"');
    let confirmed = false;
    const outcome = await waitFor(() => {
      if (limitText()) return 'limit';
      if (headerButton(CANCEL_REQ) || headerButton(SENT) || (btn.isConnected && (says(btn, CANCEL_REQ) || says(btn, SENT)))) return 'sent';
      return menu && asking() ? 'asked' : null;
    }, menu ? 6000 : 12000, 600);
    if (outcome === 'limit') checkLimit(true);
    if (menu && outcome !== 'sent' && !asking()) {
      // pressed in the menu: the menu says now whether the request is there
      await pause(1000, 2200);
      const after = relationIn((await openMenu()) || []);
      await closeMenu();
      checkLimit(true);
      if (after === 'pending') {
        steps.push('The "..." menu shows the request as sent');
        return { ok: true, result: { state: 'requested', pressed: true, steps } };
      }
    }
    if (outcome !== 'sent') {
      // some profiles ask first ("Do you know them?" / "Send request?"): Confirm, once
      const box = asking();
      const ok = box ? buttonsIn(box).find((el) => says(el, CONFIRM_ADD)) : null;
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
    const { relation } = await relationDeep(steps);
    const { followers } = countsOf();
    steps.push('Read the buttons: ' + relation);
    return { ok: true, result: { relation: relation === 'self' ? 'friends' : relation === 'unknown' ? 'none' : relation, followers, steps } };
  }

  // ---- friend_cancel ----

  async function friendCancel(task, steps) {
    await profileReady(steps);
    await lookAround(0, 2);
    await backToTop();
    const { relation, menu } = await relationDeep(steps);
    if (relation === 'friends') return { ok: true, result: { state: 'friends', steps } };
    if (relation !== 'pending') return { ok: true, result: { state: 'not_pending', steps } };
    let btn = menu ? ((await openMenu()) || []).find((el) => lineSays(el, CANCEL_REQ)) : headerButton(CANCEL_REQ);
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
    let done = await waitFor(() => (limitText() ? 'limit' : (headerButton(ADD_FRIEND) ? 'cancelled' : null)), menu ? 4000 : 10000, 600);
    if (done === 'limit') checkLimit(true);
    if (menu && !done) {
      const after = relationIn((await openMenu()) || []);
      await closeMenu();
      if (after === 'none') done = 'cancelled';
    }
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

  const STEPS = { friend_scan: friendScan, friend_look: friendLook, friend_add: friendAdd, friend_check: friendCheck, friend_cancel: friendCancel, friend_self: friendSelf,
    friend_mine: friendMine, friend_list: friendList };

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

  globalThis.__axisFriends = { v: V, run, personKey, parseWhen, LIMIT };
})();
