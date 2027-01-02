/*
 * DS AXIS Facebook Sharer — the worker.
 *
 * Every minute (chrome.alarms) it asks DS AXIS for the next step
 * (POST {server}/api/studio-share/v1/next). DS AXIS decides everything: what to
 * share where, the words, when (your hours and daily caps are kept there), and
 * which groups or posts to look at. One step at a time, each in its own
 * background tab of your own signed-in Chrome, closed afterwards:
 *
 *   share         a company Page post → your profile (presses Share, types, Post)
 *   group_verify  a group's page: joined or not, public/private, members
 *   group_share   a company Page post → a group: Facebook's own Share on the Page post >
 *                 Group > the group, so it comes with its photo (1.3.0; before: the
 *                 group's "Write something..." box with the post's address)
 *   group_check   your group post: published, waiting for the admins, or declined
 *   post_metrics  a post's reactions, comments, shares and views, and (1.11.0) who is
 *                 behind them: the comments' words, who reacted, who shared
 *                 (1.11.1: only the post itself, found by its words or address; no
 *                 numbers by its buttons is 0, never another post's numbers)
 *   group_search  Facebook's group search for some words: the groups it shows (1.2.0)
 *   group_join    a group's page: Join, and the group's questions answered with
 *                 the words DS AXIS's AI writes for them (POST /answers) (1.2.0)
 *   profile_post  a scheduled Studio post on your own Facebook profile: the photo or
 *                 video (downloaded here, from DS AXIS), "What's on your mind?", the
 *                 caption, Post (1.4.0)
 *   reddit_post   a scheduled Studio post to a subreddit (or your Reddit profile), on
 *                 old.reddit.com's submit form, as the Reddit account DS AXIS names;
 *                 a picture post's words go in its first comment (reddit.js, 1.4.0)
 *   (1.6.0, 2026-12-14) profile_post with words only (textOnly) or several photos
 *                 (task.media: each file downloaded here, handed over by index), and
 *                 reddit_post kind "gallery": several pictures on www.reddit.com's submit
 *                 page (old.reddit has no galleries), the words then as the first comment
 *   (1.7.0, 2026-12-15) reddit_post all on www.reddit.com: Reddit closed old.reddit.com
 *                 (sign-in only from about July 2026, then only for accounts that used it
 *                 in the six months before: "forbidden"). Text, picture and gallery posts on
 *                 its submit page, a picture post's words in its "Body text" box or else the
 *                 first comment on the new post's www page. old.reddit (task.fallbackUrl) is
 *                 tried once only when the new page could not be used before anything was
 *                 pressed, and not for 30 days once it answered "closed" (oldRedditClosed).
 *   (1.7.1, 2026-12-17) profile_post: a video in Facebook's newer post box (/post/create),
 *                 shown as a still with "Edit video" / "Remove video", counts as added.
 *   (1.8.0, 2026-12-17) the friend finder (friends.js, on top of facebook.js's helpers):
 *     friend_scan    a group's newest posts and comments: who is active there
 *     friend_look    a person's profile: followers, friends, creator, Intro, latest posts
 *     friend_add     the profile's own "Add friend" (Facebook's limit message: fb_limit)
 *     friend_check   a sent request: friends now, still waiting, or neither
 *     friend_cancel  "Cancel request" on a request with no answer in time
 *     friend_self    your own profile's followers and friends (once a day)
 *     DS AXIS keeps the pace low (a few requests a day, hours apart, days off) and
 *     stops it all for days at any limit message; the tab never stays open for these.
 *     (1.10.0, 2026-12-20) friend_look also reads whether the account is a professional one, its
 *                    mutual friends and when it posted over the last weeks; the "..." menu is used
 *                    where only "Follow" shows; and two steps for the friends of friends:
 *     friend_mine    your own friends list: whose lists can be read
 *     friend_list    one friend's friends list: who is in it (or that it is hidden)
 *   (1.9.0, 2026-12-18) link posts (task.link, no file): profile_post pastes the address at
 *                 the bottom and waits for Facebook's link card; reddit_post kind "link" on the
 *                 submit page's "Link" tab (old.reddit's link form as the fallback).
 *   (1.9.1, 2026-12-18) every step's tab is kept awake (keepAwake): Chrome does not draw a tab
 *                 that was never on screen and loads no video in it, so Facebook's video and
 *                 share boxes never finished opening there.
 *   (1.12.0, 2026-12-23) the Marketplace manager (marketplace.js, on top of facebook.js's helpers):
 *     mp_inbox    the Marketplace inbox (Selling): each chat, its buyer, item, last line, unread
 *     mp_thread   one chat's messages, the buyer's and yours
 *     mp_send     a reply typed into a chat and sent; nothing is typed when the buyer wrote
 *                 again since DS AXIS read the chat ("stale": the flow answers the newer words)
 *     mp_list     a new Marketplace item: photos (downloaded here), title, price, category,
 *                 condition, description, place, then Publish (or left for you to press it)
 *     Facebook's limit messages stop the Marketplace manager for 12 hours (DS AXIS). Only a
 *     listing's form is ever left open for you; the chats' tabs always close.
 *   (1.13.0, 2026-12-23) what is on Marketplace already, brought into DS AXIS (only reading):
 *     mp_mine     "Your listings": each listing, its price, what Facebook says (Active, Sold)
 *     mp_item     one listing's page: its words, condition, category, place, photos
 *     mp_inbox    with import: the whole inbox, each chat with its time ("2h", "Dec 5")
 *   (1.13.1, 2026-12-23) mp_mine finds each listing by its photo and price too, says what the
 *     page showed, and (task.source "profile") reads your Marketplace profile when "Your
 *     listings" showed none
 *   (1.13.2, 2026-12-23) only your own listings: a card of Your listings counts with a seller's
 *     control on it (Mark as sold, Edit, Boost...), a page Facebook opened instead (its feed) is not
 *     read, the profile only gives addresses, and a listing's page says whether it is yours
 *   (1.13.3, 2026-12-23) a card of Your listings also found by its price (its photo loaded or
 *     not), a seller's control counted before it fades in; every card seen is reported (yours or not)
 *   (1.13.4, 2026-12-23) a card with its old price crossed out beside the new one ("PHP21,000
 *     PHP23,000") is read (1.13.3 took it for two cards and left it out); Facebook's "Tip: Renew
 *     your listing?" line is never a title; the price sent is the first one in its line; the
 *     page's words are sent too, and the AI on DS AXIS reads them for any listing of yours missed
 *   (1.13.5, 2026-12-23) every listing photo on Your listings is sent with the words after it, so
 *     a listing the AI found gets its photo; a card's photo drawn in an svg or as a background counts
 *   (1.14.0, 2026-12-23) the Marketplace inbox is read however Facebook shows it: rows that link
 *     to their chat, rows that are only pressed (the chat opens beside the list or in a small box:
 *     DS AXIS then opens each chat from its row to read or answer it), and, when the inbox page
 *     shows no chat, Messenger's own "Marketplace" chats in the same tab (task.alsoUrl); what the
 *     page showed and its words are sent, and the AI on DS AXIS reads them when no row was found
 *   (1.14.1, 2026-12-23) a chat's time is its last message's, never the "19m" on the person's
 *     picture; a chat read says which listing it is about (the link at its top) and, when no
 *     message could be picked out of it, sends its words for the AI on DS AXIS
 *   (1.14.2, 2026-12-24) a chat's messages are read from Facebook's own line for each one ("Message
 *     sent ... by ...: ..."): who wrote it, when and its words, without Facebook's other lines; so a
 *     reply's checks (the buyer did not write again, the reply went) work again
 *   (1.15.0, 2026-12-24) the manager keeps things right by itself: mp_card renews your listings where
 *     Facebook offers it and marks them sold / available for the inventory (on Your listings, never
 *     "Relist"); mp_buyer reads a buyer's Marketplace profile (rating, ratings, badges), only looking;
 *     mp_scan opens Your listings, the inbox, a chat, a listing and the new listing form in turn, only
 *     looking, for the AI on DS AXIS to check the readers still read Facebook right; every Marketplace
 *     step carries the words that AI learned (task.hints)
 *   (1.16.0, 2026-12-24) mp_send with photos (task.media, as mp_list's: downloaded here, handed over by
 *     index): attached through the chat's own photo input, then the words (if any), then Send; a reply
 *     may be photos only
 *   (1.17.0, 2026-12-24) profile_post with photos and videos together (task.media of both kinds): each
 *     file downloaded here within its own kind's limit (task.maxBytes is the biggest of them)
 *   (1.17.1, 2026-12-24) mp_inbox reads only the inbox's own chat rows: never Facebook's notification
 *     pop-up ("New notification"), a dialog or an alert, and an unread chat's row (Facebook's hidden
 *     "Unread" first line) is read like any other (see marketplace.js)
 *   (1.18.0, 2026-12-26) tiktok_post: a scheduled Studio video on TikTok (tiktok.js), on TikTok Studio's
 *     upload page as the TikTok account DS AXIS names: the video (downloaded here), the caption, who can
 *     watch, Comment / Duet / Stitch and the AI-generated label, then Post; once TikTok took it, the new
 *     video's address is read from TikTok Studio's content page (or DS AXIS links your profile)
 *   (1.19.0, 2026-12-29) Facebook > Comments manager and Invite people (comments.js, on top of
 *     facebook.js's helpers): fc_list reads your professional dashboard's Comments manager (only
 *     looking); fc_thread reads a comment's post and the comments under it (only looking); fc_reply
 *     writes the reply you approved in DS AXIS under its comment (Reply, the words, Send; never twice:
 *     a reply already on the page is not written again); fi_invite presses Invite (and a few Add
 *     friend) on your professional dashboard's Invite people page, never "Invite all"
 *   (1.20.0, 2026-12-31) post_metrics with task.find: a post or share whose own address was never
 *     read (your profile, or the group's "your posts" list, is opened) is looked for down the page by
 *     its words, read there, and its own link sent back when it shows; it may take 6 minutes
 *   (1.21.0, 2027-01-01) the Marketplace inbox reads only Marketplace chats, never your own: Messenger's
 *     "Marketplace" is waited for until its list is there, only a chat named "Buyer · Item" is read in
 *     Messenger, and a chat opened from its row must be the one asked for (else nothing is read or sent:
 *     wrong_chat); the Comments manager reads a comment's id the same however Facebook writes it, so a
 *     comment is never taken twice (see marketplace.js and comments.js)
 *   (1.22.0, 2027-01-02) group_post: a scheduled Studio post written in a Facebook group's own "Write
 *     something..." box (Veterinary Dentistry's Group Poster), like profile_post: words, photos, a video
 *     or a link; the profile signed in must be a member; a group that holds new posts for its admins
 *     says so (posted, pending). A lost try is never looked for in the group: you look, then Retry
 *
 * facebook.js does the reading and pressing inside the tab, like a person: it
 * looks around first, waits a little before each press and types a few letters
 * at a time. Then the tab stays a few seconds more and is closed, and the result
 * is reported (POST /report).
 *
 * A share (or a join) is never done twice: a report that cannot be delivered waits
 * in an outbox and goes first next time, and once Post (or Join) has been pressed a
 * step that runs out of time (or breaks) is reported as "unsure" (check Facebook),
 * not retried.
 */
importScripts('config.js');

const VERSION = chrome.runtime.getManifest().version;
const TICK = 'axis-share-tick';
const SOON = 'axis-share-soon';
const MINUTE = 60 * 1000;
/** How long one step may take, by type: the shares type their words like a person; the others only read. */
const TIMEOUTS = {
  share: 4 * MINUTE,
  group_share: 4 * MINUTE,
  group_verify: 2 * MINUTE,
  group_check: 2 * MINUTE,
  // (1.11.0: it also opens the comments and the lists of who reacted / shared)
  post_metrics: 3 * MINUTE,
  group_search: 3 * MINUTE,
  // the group's questions: DS AXIS's AI writes the answers, then they are typed
  group_join: 5 * MINUTE,
  // the file is downloaded first, and Facebook may take a while with a video (its reel editor: 1.5.0)
  // (1.9.1: and it goes on uploading after Post; DS AXIS waits 20 minutes for the report)
  profile_post: 18 * MINUTE,
  // (1.22.0) the same post box, in a group
  group_post: 18 * MINUTE,
  // a gallery uploads several pictures first (1.6.0)
  reddit_post: 8 * MINUTE,
  // (1.18.0) a video of up to 200 MB downloaded, then uploaded to TikTok, which checks it before Post turns on
  tiktok_post: 16 * MINUTE,
  // the friend finder (1.8.0): reading a group scrolls a while; the others open one profile
  friend_scan: 4 * MINUTE,
  // (1.10.0: it scrolls back through some weeks of their posts; your own friends list is long)
  friend_look: 5 * MINUTE,
  friend_add: 3 * MINUTE,
  friend_check: 2 * MINUTE,
  friend_cancel: 3 * MINUTE,
  friend_self: 2 * MINUTE,
  friend_mine: 7 * MINUTE,
  friend_list: 5 * MINUTE,
  // the Marketplace manager (1.12.0): a listing uploads its photos and fills a long form
  // (1.13.0: the whole inbox when DS AXIS brings in what is there already)
  // (1.14.0: then Messenger's Marketplace chats when the inbox page shows none; a chat with no
  // address of its own is opened from its row, scrolling the list for it)
  mp_inbox: 9 * MINUTE,
  mp_thread: 4 * MINUTE,
  mp_send: 5 * MINUTE,
  mp_list: 8 * MINUTE,
  // (1.13.0) "Your listings" scrolls through them all; a listing's page looks at each photo
  mp_mine: 6 * MINUTE,
  mp_item: 3 * MINUTE,
  // (1.15.0) up to 12 cards found on Your listings (scrolling for each) and pressed, a person's pause between them
  mp_card: 9 * MINUTE,
  mp_buyer: 3 * MINUTE,
  // five pages one after another, only looking
  mp_scan: 12 * MINUTE,
  // (1.19.0) the Comments manager scrolls a little; a post opens its comments; a reply is typed like a person;
  // Invite people waits half a minute or so between people
  fc_list: 5 * MINUTE,
  fc_thread: 4 * MINUTE,
  fc_reply: 5 * MINUTE,
  fi_invite: 10 * MINUTE,
};
/** The friend finder's steps (1.8.0): friends.js, and never a tab left open for the admin. */
const FRIEND_STEPS = ['friend_scan', 'friend_look', 'friend_add', 'friend_check', 'friend_cancel', 'friend_self', 'friend_mine', 'friend_list'];
/** The Marketplace manager's steps (1.12.0; mp_mine and mp_item 1.13.0; mp_card, mp_buyer and mp_scan 1.15.0): marketplace.js. */
const MARKET_STEPS = ['mp_inbox', 'mp_thread', 'mp_send', 'mp_list', 'mp_mine', 'mp_item', 'mp_card', 'mp_buyer', 'mp_scan'];
/** The Comments manager's and Invite people's steps (1.19.0): comments.js, and never a tab left open. */
const COMMENT_STEPS = ['fc_list', 'fc_thread', 'fc_reply', 'fi_invite'];
/** Steps that press something that cannot be taken back (Post, Join): a time-out before it is safe to retry, after it is "unsure". */
const SHARES = ['share', 'group_share', 'group_join', 'profile_post', 'group_post', 'reddit_post', 'tiktok_post', 'friend_add', 'friend_cancel', 'mp_send', 'mp_list', 'mp_card', 'fc_reply', 'fi_invite'];
const PRESS_WORD = { group_join: 'Join', friend_add: 'Add friend', friend_cancel: 'Cancel request', mp_send: 'Send', mp_list: 'Publish', mp_card: 'A button on Your listings',
  fc_reply: 'Send (the reply)', fi_invite: 'Invite' };
const LOG_SIZE = 40;
const FACEBOOK = /^https:\/\/(www|web|m)\.facebook\.com\//;
const FACEBOOK_URL = /^https:\/\/(www\.|web\.|m\.)?facebook\.com\//;
const GROUP_URL = /^https:\/\/(www\.|web\.|m\.)?facebook\.com\/groups\/[^/?#]+/;
const REDDIT = /^https:\/\/(old|www)\.reddit\.com\//;
/** The new Reddit post's address in the tab once Reddit took it (Reddit opens it after Post). */
const REDDIT_POST = /^https:\/\/(old|www)\.reddit\.com\/(r|user|u)\/[^/]+\/comments\/[a-z0-9]+/i;
/** TikTok (1.18.0): its upload page, and the pages it opens once it took a video. */
const TIKTOK = /^https:\/\/(www\.)?tiktok\.com\//;
const TIKTOK_UPLOAD = /^https:\/\/(www\.)?tiktok\.com\/(tiktokstudio\/upload|upload|creator)/i;
const TIKTOK_CONTENT = 'https://www.tiktok.com/tiktokstudio/content';
/** old.reddit.com, only as the fallback of a Reddit post (1.7.0: Reddit closed it to most accounts). */
const OLD_REDDIT = /^https:\/\/old\.reddit\.com\//;
/** What www.reddit.com's submit page answered that old.reddit may still get past (nothing pressed yet). */
const OLD_FALLBACK = ['no_form', 'no_file_input'];
/** A picture post whose words went in its own text box (from reddit.js with "pressed"): no comment then. */
const wordsInPost = {};
/** Largest files the worker downloads and hands to the tab. */
const MAX_BYTES = { video: 200 * 1024 * 1024, image: 20 * 1024 * 1024 };
/** All the photos of one post together (1.6.0). */
const MAX_TOTAL = 200 * 1024 * 1024;
/** Most files in one post (Facebook's post box 10, a Reddit gallery 20). */
const MAX_FILES = 20;
/** A file goes to the tab in pieces this big (as base64: messages carry text). */
const FILE_PART = 2 * 1024 * 1024;
const WHAT = {
  share: 'Sharing a Page post to your profile',
  group_share: 'Sharing a Page post to a group',
  group_verify: 'Checking a group',
  group_check: 'Checking a group post',
  post_metrics: 'Reading a post’s numbers',
  group_search: 'Searching Facebook for groups',
  group_join: 'Joining a group',
  profile_post: 'Posting on your Facebook profile',
  group_post: 'Posting in a Facebook group',
  reddit_post: 'Posting to Reddit',
  tiktok_post: 'Posting a video on TikTok',
  friend_scan: 'Looking for active people in a group',
  friend_look: 'Reading a profile',
  friend_add: 'Sending a friend request',
  friend_check: 'Checking a friend request',
  friend_cancel: 'Cancelling a friend request',
  friend_self: 'Reading your own profile',
  friend_mine: 'Reading your friends list',
  friend_list: 'Reading a friend’s friends list',
  mp_inbox: 'Reading your Marketplace inbox',
  mp_thread: 'Reading a Marketplace chat',
  mp_send: 'Answering a buyer on Marketplace',
  mp_list: 'Listing an item on Marketplace',
  mp_mine: 'Reading your Marketplace listings',
  mp_item: 'Reading one of your Marketplace listings',
  mp_card: 'Renewing or marking your Marketplace listings',
  mp_buyer: 'Reading a buyer’s Marketplace profile',
  mp_scan: 'Checking how Facebook draws its Marketplace pages',
  fc_list: 'Reading your Comments manager',
  fc_thread: 'Reading the post a comment is on',
  fc_reply: 'Replying to a comment',
  fi_invite: 'Inviting people from your professional dashboard',
};

// ---------------------------------------------------------------------------
// Settings and log (chrome.storage.local)
// ---------------------------------------------------------------------------

async function getState() {
  const s = await chrome.storage.local.get(['serverUrl', 'token', 'enabled', 'log', 'outbox', 'running', 'last']);
  return {
    serverUrl: (s.serverUrl || (self.AXIS_DEFAULTS && self.AXIS_DEFAULTS.serverUrl) || '').replace(/\/+$/, ''),
    token: s.token || '',
    enabled: s.enabled !== false && !!s.token,
    log: Array.isArray(s.log) ? s.log : [],
    outbox: Array.isArray(s.outbox) ? s.outbox : [],
    running: s.running || 0,
    last: s.last || null,
  };
}

async function addLog(kind, text) {
  const { log } = await getState();
  log.unshift({ at: Date.now(), kind, text: String(text).slice(0, 300) });
  await chrome.storage.local.set({ log: log.slice(0, LOG_SIZE), last: { at: Date.now(), kind, text: String(text).slice(0, 300) } });
}

// ---------------------------------------------------------------------------
// DS AXIS
// ---------------------------------------------------------------------------

async function axis(state, method, path, body) {
  if (!state.serverUrl || !state.token) {
    throw new Error('Not connected to DS AXIS yet. Open the extension and press Connect.');
  }
  const res = await fetch(state.serverUrl + '/api/studio-share/v1' + path, {
    method,
    headers: { 'Authorization': 'Bearer ' + state.token, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Agent-Version': VERSION },
    body: body ? JSON.stringify(body) : undefined,
    cache: 'no-store',
  });
  let json = null;
  try { json = await res.json(); } catch (e) { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error && json.error.message) || ('DS AXIS answered ' + res.status));
    err.status = res.status;
    err.code = json && json.error && json.error.code;
    throw err;
  }
  return json.data;
}

async function flushOutbox(state) {
  const left = [];
  let wait = null;
  for (const report of state.outbox.slice()) {
    try {
      const data = await axis(state, 'POST', '/report', report);
      wait = data && typeof data.wait === 'number' ? data.wait : wait;
    } catch (e) {
      // 404: DS AXIS no longer has the step; anything else is kept for later.
      if (e.status !== 404 && (report.tries || 0) < 50) left.push(Object.assign({}, report, { tries: (report.tries || 0) + 1 }));
    }
  }
  await chrome.storage.local.set({ outbox: left });
  return { wait, left: left.length };
}

// ---------------------------------------------------------------------------
// The Facebook tab
// ---------------------------------------------------------------------------

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const rand = (a, b) => a + Math.random() * (b - a);
const fail = (code, message, extra) => Object.assign(new Error(message), { code }, extra || {});

/**
 * Waits until the tab has loaded a Facebook page (it may redirect, e.g. to /photo/ or
 * /login), then stays a moment like a person reading (Facebook also draws after "load").
 * After a navigation (`fromUrl`) it first waits for the tab to move on.
 */
async function waitLoaded(tabId, opts = {}) {
  const started = Date.now();
  let moved = !opts.fromUrl;
  const site = opts.site || FACEBOOK;
  const name = site === REDDIT ? 'Reddit' : site === TIKTOK ? 'TikTok' : 'Facebook';
  while (Date.now() - started < 45 * 1000) {
    await sleep(500);
    const t = await chrome.tabs.get(tabId).catch(() => null);
    if (!t) throw fail('no_tab', 'The ' + name + ' tab was closed.');
    if (t.status === 'loading' || (opts.fromUrl && t.url !== opts.fromUrl) || Date.now() - started > 5000) moved = true;
    if (moved && t.status === 'complete' && site.test(String(t.url || ''))) {
      const [a, b] = opts.dwell || [3000, 8000];
      await sleep(rand(a, b));
      return t;
    }
  }
  throw fail('page_not_loaded', 'The ' + name + ' page did not finish loading.', { tabId });
}

/**
 * (1.9.1, 2026-12-18) The step's tab, kept awake. Chrome does not draw a tab that was never on
 * screen: videos do not load in it at all, boxes that fade in stay at opacity 0, and "is this on
 * screen" checks never answer (measured in Chrome 159). Facebook's post box waits for the video,
 * and its share box for the rest, so posts failed there again and again. Focus emulation makes
 * Chrome treat the tab as one being looked at, while it stays in the background (Chrome minimized
 * or covered too). It needs the "debugger" permission, used only here: on the tab this extension
 * opened itself, for this one command, until the step ends. Chrome shows its "started debugging
 * this browser" bar meanwhile; when it is refused or cancelled, the tab gets a window of its own.
 */
let awakeTab = null;

async function keepAwake(tabId) {
  try {
    await chrome.debugger.attach({ tabId }, '1.3');
    awakeTab = tabId;
    await chrome.debugger.sendCommand({ tabId }, 'Emulation.setFocusEmulationEnabled', { enabled: true });
  } catch (e) {
    await letSleep(tabId);
    await ownWindow(tabId);
  }
}

/** The tab is an ordinary one again (left open for the admin, or about to close). */
async function letSleep(tabId) {
  if (awakeTab !== tabId) return;
  awakeTab = null;
  try { await chrome.debugger.detach({ tabId }); } catch (e) { /* closed, or let go already */ }
}

/** The second way: a window of its own is drawn as long as it is not minimized or fully covered. Never takes the focus. */
async function ownWindow(tabId) {
  try { await chrome.windows.create({ tabId, focused: false, width: 1200, height: 900 }); } catch (e) { /* the step still runs where it is */ }
}

if (chrome.debugger) {
  chrome.debugger.onDetach.addListener((source, reason) => {
    if (!source || source.tabId !== awakeTab) return;
    awakeTab = null;
    // "Cancel" pressed on Chrome's bar in the middle of a step
    if (reason !== 'target_closed') ownWindow(source.tabId);
  });
}

/** The address opened in a new background tab (awake before it loads), once Facebook (or Reddit: `site`) has drawn it. */
async function openTab(url, onTab, site) {
  const tab = await chrome.tabs.create({ url: 'about:blank', active: false });
  onTab(tab.id);
  await keepAwake(tab.id);
  await chrome.tabs.update(tab.id, { url });
  return waitLoaded(tab.id, { site });
}

/** The same tab moved on to another address (the next list of a group check). */
async function navigate(tabId, url, site) {
  const now = await chrome.tabs.get(tabId).catch(() => null);
  if (!now) throw fail('no_tab', 'The tab was closed.');
  await chrome.tabs.update(tabId, { url });
  return waitLoaded(tabId, { fromUrl: now.url, dwell: [2000, 4000], site });
}

/**
 * Runs in the page itself (this tab only): Facebook waits for animation frames to close
 * its boxes and draw some buttons, and a background tab gets none. While the tab is
 * hidden, frames come from a timer instead; once it is shown, Chrome's own again.
 */
function frameShim() {
  if (window.__axisFrames) return;
  window.__axisFrames = true;
  const nativeRaf = window.requestAnimationFrame.bind(window);
  const nativeCancel = window.cancelAnimationFrame.bind(window);
  const timers = new Map();
  let next = 1000000000;
  window.requestAnimationFrame = function (cb) {
    if (document.visibilityState === 'visible') return nativeRaf(cb);
    const id = next++;
    timers.set(id, setTimeout(() => {
      timers.delete(id);
      cb(performance.now());
    }, 16));
    return id;
  };
  window.cancelAnimationFrame = function (id) {
    if (timers.has(id)) {
      clearTimeout(timers.get(id));
      timers.delete(id);
      return undefined;
    }
    return nativeCancel(id);
  };
}

async function runInTab(tabId, task) {
  try {
    await chrome.scripting.executeScript({ target: { tabId }, world: 'MAIN', func: frameShim });
  } catch (e) { /* the step still runs */ }
  // Reddit's steps live in reddit.js (1.7.0: www.reddit.com), Facebook's in facebook.js,
  // the friend finder's in friends.js on top of facebook.js's helpers (1.8.0),
  // the Marketplace manager's in marketplace.js, also on top of them (1.12.0), TikTok's in tiktok.js (1.18.0)
  const reddit = task.type === 'reddit_post';
  const tiktok = task.type === 'tiktok_post';
  const friends = FRIEND_STEPS.includes(String(task.type));
  const market = MARKET_STEPS.includes(String(task.type));
  // (1.19.0) the Comments manager's and Invite people's in comments.js, on top of facebook.js's helpers
  const comments = COMMENT_STEPS.includes(String(task.type));
  await chrome.scripting.executeScript({ target: { tabId }, files: reddit ? ['reddit.js'] : tiktok ? ['tiktok.js'] : friends ? ['facebook.js', 'friends.js'] : market ? ['facebook.js', 'marketplace.js']
    : comments ? ['facebook.js', 'comments.js'] : ['facebook.js'] });
  const [injection] = await chrome.scripting.executeScript({
    target: { tabId },
    func: (t, r, k, f, m, c) => (r ? globalThis.__axisReddit : k ? globalThis.__axisTiktok : f ? globalThis.__axisFriends : m ? globalThis.__axisMarketplace : c ? globalThis.__axisComments : globalThis.__axisFacebook).run(t),
    args: [task, reddit, tiktok, friends, market, comments],
  });
  return injection ? injection.result : null;
}

/** One step in the tab; once more if Facebook's page moved on while it ran (a redirect), never after Post was pressed. */
async function runStep(tabId, task) {
  let answer = null;
  for (let attempt = 0; attempt < 2 && !answer; attempt++) {
    try {
      answer = await runInTab(tabId, task);
    } catch (e) {
      if (pressed[String(task.id)] || attempt > 0) throw e;
      await sleep(3000);
      for (let i = 0; i < 30; i++) {
        const t = await chrome.tabs.get(tabId).catch(() => null);
        if (!t) throw fail('no_tab', 'The Facebook tab was closed.');
        if (t.status === 'complete') break;
        await sleep(500);
      }
    }
  }
  return answer && typeof answer === 'object' ? answer : { ok: false, error: { code: 'page_not_loaded', message: 'The Facebook tab did not answer.' } };
}

/** The group's "my declined content" list, next to its "my posted content" one. */
function declinedUrl(url) {
  const m = String(url || '').match(/^(https:\/\/(?:www\.|web\.|m\.)?facebook\.com\/groups\/[^/?#]+)/);
  return m ? m[1] + '/my_declined_content' : null;
}

/** group_check: the published list, then the pending one, then the declined one, in the same tab. */
async function groupCheck(tabId, task, deadline) {
  const pages = [{ url: task.url, phase: 'posted' }];
  if (task.pendingUrl && FACEBOOK_URL.test(task.pendingUrl)) pages.push({ url: task.pendingUrl, phase: 'pending' });
  const declined = declinedUrl(task.url || task.pendingUrl);
  if (declined) pages.push({ url: declined, phase: 'declined' });
  const steps = [];
  let answer = null;
  for (let i = 0; i < pages.length; i++) {
    if (i > 0) {
      // the pending list matters more than the declined one: no new page without time to read it
      if (deadline - Date.now() < (pages[i].phase === 'declined' ? 45000 : 30000)) break;
      await navigate(tabId, pages[i].url);
    }
    answer = await runStep(tabId, Object.assign({}, task, { url: pages[i].url, phase: pages[i].phase, first: i === 0 }));
    steps.push(...((answer && answer.result && answer.result.steps) || []));
    if (!answer || !answer.ok || !answer.result || answer.result.state !== 'not_found') break;
  }
  if (answer && answer.result) answer.result.steps = steps;
  return answer;
}

/**
 * mp_inbox (1.14.0): the inbox page, then (task.alsoUrl) Messenger's "Marketplace" chats in the same
 * tab when the page showed no chat with its address. The page with the chats is the answer; what
 * each page showed goes with it (seenAll).
 */
async function inboxStep(tabId, task, deadline) {
  const first = await runStep(tabId, task);
  const fr = (first && first.result) || {};
  const linked = (fr.threads || []).filter((t) => t && t.url).length;
  if (!first || (first.ok && linked > 0) || !task.alsoUrl || !FACEBOOK_URL.test(String(task.alsoUrl)) || deadline - Date.now() < 90000) {
    if (first && first.result) first.result.seenAll = [fr.seen].filter(Boolean);
    return first;
  }
  await navigate(tabId, task.alsoUrl);
  const second = await runStep(tabId, Object.assign({}, task, { url: task.alsoUrl }));
  const sr = (second && second.result) || {};
  const seenAll = [fr.seen, sr.seen].filter(Boolean);
  const steps = (fr.steps || []).concat(sr.steps || []);
  // Messenger's chats (each with its address) when they are at least as many, else what the inbox page gave
  const firstN = (fr.threads || []).length;
  const secondN = second && second.ok ? (sr.threads || []).length : 0;
  const pick = (second && second.ok && !first.ok) || (secondN > 0 && secondN >= firstN) ? second : first;
  pick.result = Object.assign({}, pick === second ? sr : fr, { seenAll, steps, text: fr.text || '' });
  return pick;
}

/**
 * mp_scan (1.15.0): the pages DS AXIS names (task.pages: Your listings, the inbox, a chat, a listing, the new
 * listing form), one after another in the same tab, with a person's pause between them; only looking. What each
 * page showed is the answer (pages); a page that did not open says so and the next one is looked at.
 */
async function scanStep(tabId, task, deadline) {
  const pages = (Array.isArray(task.pages) ? task.pages : []).filter((p) => p && FACEBOOK_URL.test(String(p.url || ''))).slice(0, 6);
  const out = [];
  const steps = [];
  for (let i = 0; i < pages.length; i++) {
    const page = pages[i];
    if (deadline - Date.now() < 75000) { steps.push('Out of time before the ' + String(page.kind) + ' page'); break; }
    if (i > 0 || String(page.url) !== String(task.url)) {
      await sleep(3000 + Math.floor(Math.random() * 6000));
      try {
        await navigate(tabId, page.url);
      } catch (e) {
        if (e && e.code === 'no_tab') throw e;
        out.push({ kind: page.kind, path: '', ok: false, why: 'It did not open: ' + String((e && e.message) || e).slice(0, 150), lines: [], controls: [], heads: [], found: {} });
        continue;
      }
    }
    const answer = await runStep(tabId, Object.assign({}, task, { url: page.url, page }));
    const r = (answer && answer.result) || {};
    steps.push(...(r.steps || []));
    // Facebook's limit or a security check: stop here, with what was seen so far
    if (answer && !answer.ok && answer.error && ['fb_limit', 'challenge', 'logged_out'].includes(answer.error.code)) {
      return { ok: false, error: answer.error, result: { pages: out, steps } };
    }
    out.push(r.page || { kind: page.kind, path: '', ok: false, why: String((answer && answer.error && answer.error.message) || 'The page did not answer.').slice(0, 200), lines: [], controls: [], heads: [], found: {} });
  }
  if (!out.length) return { ok: false, error: { code: 'page_not_loaded', message: 'No Marketplace page could be looked at.' }, result: { pages: out, steps } };
  return { ok: true, result: { pages: out, steps } };
}

/** A task DS AXIS sent that this extension cannot do: the error to report, or null. */
function badTask(task) {
  const type = String(task.type || '');
  const url = String(task.url || '');
  if (!TIMEOUTS[type]) {
    return { code: 'bad_task', message: 'This extension (version ' + VERSION + ') does not know the step "' + type + '". Download the new one from DS AXIS > Studio > Settings.' };
  }
  if (type === 'share' || type === 'post_metrics') {
    return FACEBOOK_URL.test(url) ? null : { code: 'post_missing', message: 'The post address is not a Facebook one.' };
  }
  if (type === 'friend_scan') {
    return GROUP_URL.test(url) ? null : { code: 'bad_task', message: 'The group address is not a Facebook group one.' };
  }
  if (FRIEND_STEPS.includes(type)) {
    return FACEBOOK_URL.test(url) ? null : { code: 'bad_task', message: 'The profile address is not a Facebook one.' };
  }
  // (1.19.0)
  if (COMMENT_STEPS.includes(type)) {
    if (!FACEBOOK_URL.test(url)) return { code: 'bad_task', message: 'The address is not a Facebook one.' };
    if (type === 'fc_reply' && !String(task.reply || '').trim()) return { code: 'bad_task', message: 'There are no words to reply with.' };
    return null;
  }
  if (MARKET_STEPS.includes(type)) {
    if (!FACEBOOK_URL.test(url)) return { code: 'bad_task', message: 'The Marketplace address is not a Facebook one.' };
    // (1.16.0) a reply may be photos only (task.media: 1 to 10 links)
    if (type === 'mp_send') {
      const pics = mediaList(task);
      if (!String(task.text || '').trim() && !pics.length) return { code: 'bad_task', message: 'There are no words or photos to send.' };
      if (pics.length > 10 || !pics.every((m) => /^https?:\/\//i.test(String(m.mediaUrl || '')))) return { code: 'bad_task', message: 'The reply\'s photos are not 1 to 10 links to download.' };
    }
    // (1.15.0)
    if (type === 'mp_card' && !(Array.isArray(task.items) && task.items.length && task.items.every((x) => x && x.id && ['renew', 'sold', 'available'].includes(String(x.action))))) {
      return { code: 'bad_task', message: 'There is no listing to press, or a press this extension does not know.' };
    }
    if (type === 'mp_scan' && !(Array.isArray(task.pages) && task.pages.some((p) => p && FACEBOOK_URL.test(String(p.url || ''))))) {
      return { code: 'bad_task', message: 'There is no Facebook page to look at.' };
    }
    if (type === 'mp_list') {
      const list = mediaList(task);
      if (!String(task.title || '').trim()) return { code: 'bad_task', message: 'The listing has no title.' };
      if (!list.length || list.length > 10 || !list.every((m) => /^https?:\/\//i.test(String(m.mediaUrl || '')))) return { code: 'bad_task', message: 'The listing needs 1 to 10 photos to download.' };
    }
    return null;
  }
  if (type === 'group_search') {
    return FACEBOOK_URL.test(url) && String(task.term || '').trim() ? null : { code: 'bad_task', message: 'The search address is not a Facebook one.' };
  }
  const linksOk = () => mediaList(task).length > 0 && mediaList(task).length <= MAX_FILES && mediaList(task).every((m) => /^https?:\/\//i.test(String(m.mediaUrl || '')));
  if (type === 'profile_post') {
    if (!FACEBOOK_URL.test(url)) return { code: 'bad_task', message: 'The profile address is not a Facebook one.' };
    // 1.6.0: words only (1.9.0: a link post, whose link alone may be the post)
    if (task.link && !/^https?:\/\//i.test(String(task.link))) return { code: 'bad_task', message: 'The post’s link is not a web address.' };
    if (task.textOnly) return String(task.caption || '').trim() || task.link ? null : { code: 'bad_task', message: 'The post has no words and no photo.' };
    return linksOk() ? null : { code: 'bad_task', message: 'The post has no photo or video to download.' };
  }
  // (1.22.0) a post in a group: the same, on the group's own page
  if (type === 'group_post') {
    if (!GROUP_URL.test(url)) return { code: 'bad_task', message: 'The group address is not a Facebook group one.' };
    if (task.link && !/^https?:\/\//i.test(String(task.link))) return { code: 'bad_task', message: 'The post’s link is not a web address.' };
    if (task.textOnly) return String(task.caption || '').trim() || task.link ? null : { code: 'bad_task', message: 'The post has no words and no photo.' };
    return linksOk() ? null : { code: 'bad_task', message: 'The post has no photo or video to download.' };
  }
  if (type === 'reddit_post') {
    if (!REDDIT.test(url)) return { code: 'bad_task', message: 'The submit address is not a Reddit one.' };
    if (!String(task.title || '').trim() || !String(task.username || '').trim()) return { code: 'bad_task', message: 'The Reddit post needs a title and the Reddit account to post as.' };
    if ((task.kind === 'image' || task.kind === 'gallery') && !linksOk()) return { code: 'bad_task', message: 'The Reddit picture post has no picture to download.' };
    // 1.9.0: a link post
    if (task.kind === 'link' && !/^https?:\/\//i.test(String(task.link || ''))) return { code: 'bad_task', message: 'The Reddit link post has no web address.' };
    if (task.fallbackUrl && !OLD_REDDIT.test(String(task.fallbackUrl))) return { code: 'bad_task', message: 'The old.reddit address is not an old.reddit.com one.' };
    return null;
  }
  if (type === 'tiktok_post') {
    if (!TIKTOK_UPLOAD.test(url)) return { code: 'bad_task', message: 'The upload address is not a TikTok one.' };
    if (!String(task.username || '').trim()) return { code: 'bad_task', message: 'The TikTok post needs the TikTok account to post as.' };
    const list = mediaList(task);
    if (list.length !== 1 || list[0].mediaKind !== 'video' || !/^https?:\/\//i.test(String(list[0].mediaUrl || ''))) return { code: 'bad_task', message: 'A TikTok post needs one video to download.' };
    return null;
  }
  if (!GROUP_URL.test(url)) return { code: 'bad_task', message: 'The group address is not a Facebook group one.' };
  if (type === 'group_share' && !String(task.text || '').trim()) return { code: 'bad_task', message: 'There are no words to post.' };
  if (type === 'group_share' && task.mode === 'share' && (!FACEBOOK_URL.test(String(task.postUrl || '')) || !String(task.groupName || '').trim())) {
    return { code: 'bad_task', message: 'Sharing from the Page post needs the post’s Facebook address and the group’s name.' };
  }
  return null;
}

// ---------------------------------------------------------------------------
// Scheduled posts (1.4.0): the file, and a post left half-way by a worker that died
// ---------------------------------------------------------------------------

/** The file of the post running now, by task id; the tab asks for it in pieces (cmd "file"). */
const files = {};
const POSTS = ['profile_post', 'group_post', 'reddit_post', 'tiktok_post'];
const mb = (n) => (Number(n) / 1048576).toFixed(Number(n) < 10485760 ? 1 : 0) + ' MB';

/** The post's files, in order: task.media (1.6.0), else the one file at the top of the task. */
function mediaList(task) {
  if (Array.isArray(task.media) && task.media.length) return task.media;
  return task.mediaUrl ? [{ mediaUrl: task.mediaUrl, mediaKind: task.mediaKind, mime: task.mime, fileName: task.fileName, sizeBytes: task.sizeBytes }] : [];
}

/**
 * Downloads the post's photos or video from DS AXIS here, in the worker: the tab's own
 * requests count as facebook.com / reddit.com ones, which DS AXIS's file links do not
 * answer. Kept in memory for the step only (files[taskId], one entry per file).
 */
async function download(task) {
  const list = mediaList(task);
  const out = [];
  let total = 0;
  for (const m of list) {
    const one = await downloadOne(Object.assign({}, m, { maxBytes: task.maxBytes }));
    total += one.buf.byteLength;
    if (total > MAX_TOTAL) throw fail('media_too_big', 'The files are ' + mb(total) + ' together; the extension posts up to ' + mb(MAX_TOTAL) + ' at once. Use fewer or smaller photos or videos, then press Retry.');
    out.push(one);
  }
  files[String(task.id)] = out;
  return total;
}

/** One file of the post. */
async function downloadOne(task) {
  const url = String(task.mediaUrl || '');
  const kind = task.mediaKind === 'video' ? 'video' : 'image';
  const word = kind === 'video' ? 'video' : 'picture';
  const max = Math.min(Number(task.maxBytes) || MAX_BYTES[kind], MAX_BYTES[kind]);
  const tooBig = (n) => fail('media_too_big', 'The ' + word + ' is ' + mb(n) + '; the extension posts ' + word + 's of up to ' + mb(max) + '. Export a smaller one in Studio, then press Retry.');
  if (Number(task.sizeBytes) > max) throw tooBig(task.sizeBytes);
  let origin = '';
  try { origin = new URL(url).origin; } catch (e) { throw fail('bad_task', 'The file address is not valid.'); }
  let allowed = true;
  try { allowed = !chrome.permissions || await chrome.permissions.contains({ origins: [origin + '/*'] }); } catch (e) { allowed = true; }
  if (!allowed) throw fail('no_media', 'The extension may not download from ' + origin + ' yet: open the extension, press Connect again and allow it to reach DS AXIS.');
  let res;
  try {
    res = await fetch(url, { cache: 'no-store', credentials: 'omit' });
  } catch (e) {
    throw fail('no_media', 'The ' + word + ' could not be downloaded from DS AXIS (' + String((e && e.message) || e).slice(0, 80) + ').');
  }
  if (!res.ok) throw fail('no_media', 'DS AXIS answered ' + res.status + ' for the ' + word + ' (its link may have run out).');
  if (Number(res.headers.get('content-length') || 0) > max) throw tooBig(res.headers.get('content-length'));
  const buf = await res.arrayBuffer();
  if (!buf.byteLength) throw fail('no_media', 'The ' + word + ' downloaded from DS AXIS was empty.');
  if (buf.byteLength > max) throw tooBig(buf.byteLength);
  const mime = String(task.mime || res.headers.get('content-type') || 'application/octet-stream').split(';')[0].trim();
  return { buf, mime, name: String(task.fileName || (kind === 'video' ? 'post.mp4' : 'post.jpg')) };
}

function base64(bytes) {
  let out = '';
  for (let i = 0; i < bytes.length; i += 0x8000) out += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
  return btoa(out);
}

/**
 * A scheduled post left by a worker that died mid-step (Chrome closed): its report goes in
 * the outbox now, so DS AXIS never hands it out blind again ("unsure" once Post was pressed).
 * Called only between runs.
 */
async function recoverPostTask() {
  const { postTask } = await chrome.storage.local.get('postTask');
  if (!postTask || !postTask.taskId) return;
  const reddit = postTask.type === 'reddit_post';
  const tiktok = postTask.type === 'tiktok_post';
  const error = postTask.pressed
    ? { code: 'unsure', message: 'Post was pressed, then Chrome or the extension stopped. Look at ' + (reddit ? 'the subreddit on Reddit.' : tiktok ? 'your TikTok profile.'
      : postTask.type === 'group_post' ? 'the Facebook group (and its posts waiting for the admins).' : 'your Facebook profile.') }
    : { code: 'no_tab', message: 'Chrome or the extension stopped before anything was posted.' };
  const { outbox } = await getState();
  await chrome.storage.local.set({ outbox: outbox.concat([{ taskId: postTask.taskId, ok: false, result: {}, error }]) });
  await chrome.storage.local.remove('postTask');
}

/** Where the tab is once Reddit took the post (Reddit opens the new post), or null after `ms`. */
async function landed(tabId, ms) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const t = await chrome.tabs.get(tabId).catch(() => null);
    if (!t) return null;
    if (REDDIT_POST.test(String(t.url || ''))) return String(t.url);
    await sleep(500);
  }
  return null;
}

/**
 * reddit.js in the tab until it answers or the tab moves on (Reddit opens the new post
 * after Post): Chrome never settles a script whose page went away, so waiting for it alone
 * would run into the step's time limit. null when the tab moved on.
 */
async function runUntilMoved(tabId, task, posted = REDDIT_POST) {
  const id = String(task.id);
  const name = task.type === 'tiktok_post' ? 'TikTok' : 'Reddit';
  // (the address without its query: Reddit's own submit page rewrites ?type=IMAGE as it opens)
  const page = (t) => String((t && t.url) || '').split(/[?#]/)[0].replace(/\/+$/, '');
  const from = page(await chrome.tabs.get(tabId).catch(() => null));
  let settled = false;
  const run = runInTab(tabId, task).then((answer) => ({ answer }), (error) => ({ error }));
  run.then(() => { settled = true; });
  const watch = (async () => {
    while (!settled) {
      await sleep(1000);
      if (settled) break;
      const t = await chrome.tabs.get(tabId).catch(() => null);
      if (!t) return { error: fail('no_tab', 'The ' + name + ' tab was closed.') };
      // (before submit too: a redirect, e.g. to Reddit's sign-in, is run once more by redditRun)
      if ((pressed[id] && posted.test(String(t.url || ''))) || (from && page(t) !== from)) return { moved: true };
    }
    return null;
  })();
  const out = await Promise.race([run, watch.then((w) => w || run)]);
  if (out.error) throw out.error;
  return out.moved ? null : out.answer;
}

/**
 * mp_list: marketplace.js in the tab until it answers. After Publish Facebook may open another
 * page (its "Your listings"); Chrome never settles a script whose page went away, so once Publish
 * was pressed and the tab left the form, the step counts as listed (its address read later).
 */
async function listingStep(tabId, task) {
  const id = String(task.id);
  let settled = false;
  const run = runStep(tabId, task).then((answer) => ({ answer }), (error) => ({ error }));
  run.then(() => { settled = true; });
  const watch = (async () => {
    let movedAt = 0;
    while (!settled) {
      await sleep(1000);
      if (settled) break;
      const t = await chrome.tabs.get(tabId).catch(() => null);
      if (!t) return pressed[id] ? { error: fail('unsure', 'Publish was pressed, then the Facebook tab was closed. Look at your Marketplace listings.') } : { error: fail('no_tab', 'The Facebook tab was closed.') };
      const away = pressed[id] && !/\/marketplace\/create/i.test(String(t.url || ''));
      if (!away) { movedAt = 0; continue; }
      // the script may still be reading the new page (Facebook changes pages without reloading): a little time
      if (!movedAt) movedAt = Date.now();
      if (Date.now() - movedAt > 15000) {
        return { answer: { ok: true, result: { state: 'listed', listingUrl: null, steps: ['Pressed Publish', 'Facebook opened ' + String(t.url || '').slice(0, 80)] } } };
      }
    }
    return null;
  })();
  const out = await Promise.race([run, watch.then((w) => w || run)]);
  if (out.error) throw out.error;
  return out.answer;
}

/** reddit.js in the tab; once more if the page moved on before anything was pressed (a redirect), never after. */
async function redditRun(tabId, task) {
  const id = String(task.id);
  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      const answer = await runUntilMoved(tabId, task);
      if (answer || pressed[id]) return answer;
    } catch (e) {
      if (pressed[id] || attempt > 0) throw e;
    }
    await sleep(3000);
    for (let i = 0; i < 30; i++) {
      const t = await chrome.tabs.get(tabId).catch(() => null);
      if (!t) throw fail('no_tab', 'The Reddit tab was closed.');
      if (t.status === 'complete') break;
      await sleep(500);
    }
  }
  return null;
}

/**
 * old.reddit.com instead, once, when www.reddit.com's submit page could not be used and nothing
 * was pressed (task.fallbackUrl; never for a gallery). Not for 30 days after old.reddit answered
 * that it is closed to the account ("forbidden", or its sign-in page): reddit.js says old_closed.
 * The new page's own answer is kept then, with a note.
 */
async function oldRedditFallback(tabId, task, answer) {
  // the note goes before reddit.js's "Open … press Retry" advice, so the message still ends with what to do
  const said = (note) => {
    const m = String(answer.error.message || '');
    const at = m.indexOf(' Open ');
    return Object.assign({}, answer, { error: Object.assign({}, answer.error, { message: at > 0 ? m.slice(0, at) + ' ' + note + m.slice(at) : m + ' ' + note }) });
  };
  const { oldRedditClosed } = await chrome.storage.local.get('oldRedditClosed');
  if (oldRedditClosed && Date.now() - Number(oldRedditClosed) < 30 * 24 * 60 * MINUTE) {
    return said('(old.reddit.com, the old way in, is closed to this account, so it was not tried.)');
  }
  const steps = ((answer.result && answer.result.steps) || []).concat(['www.reddit.com: ' + String(answer.error.message || '').slice(0, 160), 'Tried old.reddit.com instead']);
  try {
    await navigate(tabId, String(task.fallbackUrl), REDDIT);
    const old = await redditRun(tabId, Object.assign({}, task, { url: String(task.fallbackUrl), oldReddit: true }));
    if (old && old.error && old.error.code === 'old_closed') {
      await chrome.storage.local.set({ oldRedditClosed: Date.now() });
      return said('(old.reddit.com, tried instead, is closed to this account too.)');
    }
    // old.reddit's form did not show either: the new page's own words, which say what to do
    if (old && old.ok === false && old.error && OLD_FALLBACK.concat(['page_not_loaded', 'extension_error']).includes(old.error.code) && !pressed[String(task.id)]) {
      return said('(old.reddit.com, tried instead, did not work either.)');
    }
    if (old && typeof old === 'object') {
      old.result = Object.assign({}, old.result || {});
      old.result.steps = steps.concat(old.result.steps || []);
      return old;
    }
    // submit was pressed there and the tab moved on: "unsure" until redditStep reads the new post from the tab
    if (pressed[String(task.id)]) {
      return { ok: false, error: { code: 'unsure', message: 'Submit was pressed on old.reddit.com but Reddit did not open the new post. Look at the subreddit before pressing Retry.' }, result: { steps } };
    }
  } catch (e) {
    // after Post was pressed there, whatever broke goes up ("unsure")
    if (pressed[String(task.id)]) throw e;
  }
  return said('(old.reddit.com was tried instead and did not answer either.)');
}

/**
 * reddit_post: www.reddit.com's submit page (reddit.js). When Reddit takes the post it opens
 * it, which may end the script there: the post's address is then read from the tab. A picture
 * post's words go in its own text box when the page has one, else in its first comment
 * (reddit.js again, on the new post's www page); a comment that fails never makes the post
 * itself fail.
 */
async function redditStep(tabId, task, deadline) {
  const id = String(task.id);
  delete wordsInPost[id];
  let answer = null;
  let broke = null;
  try { answer = await redditRun(tabId, task); } catch (e) { broke = e; }
  if (!broke && !pressed[id] && answer && answer.ok === false && answer.error && OLD_FALLBACK.includes(answer.error.code)
    && task.fallbackUrl && task.kind !== 'gallery') {
    try { answer = await oldRedditFallback(tabId, task, answer); } catch (e) { broke = e; answer = null; }
  }
  const code = answer && answer.error && answer.error.code;
  let result = null;
  if (answer && typeof answer === 'object' && answer.ok) {
    // found from an earlier try, or a test run: nothing more to do; otherwise the new post (comment below)
    if (!answer.result || !answer.result.posted || answer.result.already) return answer;
    result = answer.result;
  } else if (answer && typeof answer === 'object' && !['unsure', 'page_not_loaded', 'extension_error'].includes(code)) {
    return answer;
  } else if (pressed[id]) {
    const url = await landed(tabId, 20000);
    if (url) {
      const steps = ((answer && answer.result && answer.result.steps) || []).concat(['Reddit opened the new post']);
      result = { posted: true, permalink: url.replace(/^https:\/\/old\./, 'https://www.').split(/[?#]/)[0], steps };
    }
  }
  if (result) {
    const steps = result.steps = result.steps || [];
    if (wordsInPost[id]) result.bodyInPost = true;
    if (task.bodyAsComment && String(task.body || '').trim() && result.bodyInPost) {
      steps.push('The words are in the post itself (no comment needed)');
    } else if (task.bodyAsComment && String(task.body || '').trim()) {
      if (deadline - Date.now() < 45000) {
        result.commentError = 'There was no time left to add the words as a comment.';
      } else {
        try {
          const now = await chrome.tabs.get(tabId).catch(() => null);
          if (result.permalink && !REDDIT_POST.test(String((now && now.url) || ''))) {
            // the new post's own page (www.reddit.com): its comment box
            await navigate(tabId, String(result.permalink), REDDIT);
          }
          await waitLoaded(tabId, { site: REDDIT, dwell: [2000, 4000] });
          const c = await runInTab(tabId, Object.assign({}, task, { phase: 'comment' }));
          if (c && c.ok) steps.push('Added the words as the first comment');
          else result.commentError = (c && c.error && c.error.message) || 'The comment box did not answer.';
        } catch (e) {
          result.commentError = String((e && e.message) || e).slice(0, 160);
        }
      }
    }
    return { ok: true, result };
  }
  if (broke) throw broke;
  return answer && typeof answer === 'object' ? answer : {
    ok: false,
    error: pressed[id]
      ? { code: 'unsure', message: 'Post was pressed but Reddit did not open the new post. Look at the subreddit before pressing Retry.' }
      : { code: 'page_not_loaded', message: 'The Reddit tab did not answer.' },
  };
}

/** tiktok.js in the tab; once more if the page moved on before Post was pressed (a redirect), never after. */
async function tiktokRun(tabId, task) {
  const id = String(task.id);
  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      const answer = await runUntilMoved(tabId, task, /^https:\/\/(www\.)?tiktok\.com\/(tiktokstudio\/content|@)/i);
      if (answer || pressed[id]) return answer;
    } catch (e) {
      if (pressed[id] || attempt > 0) throw e;
    }
    await sleep(3000);
    for (let i = 0; i < 30; i++) {
      const t = await chrome.tabs.get(tabId).catch(() => null);
      if (!t) throw fail('no_tab', 'The TikTok tab was closed.');
      if (t.status === 'complete') break;
      await sleep(500);
    }
  }
  return null;
}

/**
 * tiktok_post (1.18.0): TikTok Studio's upload page (tiktok.js). Once TikTok took the video it may
 * open another page (its content list), which can end the script there: a tab that left the upload
 * page after Post counts as posted. The new video's address is then read from TikTok Studio's
 * content page (tiktok.js, phase "link"); none found there is no failure (DS AXIS links the profile).
 */
async function tiktokStep(tabId, task, deadline) {
  const id = String(task.id);
  let answer = null;
  let broke = null;
  try { answer = await tiktokRun(tabId, task); } catch (e) { broke = e; }
  const code = answer && answer.error && answer.error.code;
  let result = null;
  if (answer && typeof answer === 'object' && answer.ok) {
    // a test run: nothing more to do
    if (!answer.result || !answer.result.posted) return answer;
    result = answer.result;
  } else if (answer && typeof answer === 'object' && !['unsure', 'page_not_loaded', 'extension_error'].includes(code)) {
    return answer;
  } else if (pressed[id]) {
    const t = await chrome.tabs.get(tabId).catch(() => null);
    const url = String((t && t.url) || '');
    if (TIKTOK.test(url) && !TIKTOK_UPLOAD.test(url)) {
      const steps = ((answer && answer.result && answer.result.steps) || []).concat(['TikTok moved on to ' + url.replace(/^https:\/\/(www\.)?tiktok\.com/, '').split(/[?#]/)[0].slice(0, 60)]);
      result = { posted: true, permalink: null, steps };
    }
  }
  if (result) {
    if (!result.permalink && deadline - Date.now() > 75000) {
      try {
        // TikTok lists a new video a little after it took it
        await sleep(rand(8000, 15000));
        await navigate(tabId, TIKTOK_CONTENT, TIKTOK);
        const link = await runInTab(tabId, Object.assign({}, task, { phase: 'link' }));
        if (link && link.ok && link.result) {
          if (link.result.permalink) result.permalink = String(link.result.permalink);
          result.steps = (result.steps || []).concat(link.result.steps || []);
        }
      } catch (e) {
        result.steps = (result.steps || []).concat(['Could not read the new video\'s address (' + String((e && e.message) || e).slice(0, 100) + ')']);
      }
    }
    return { ok: true, result };
  }
  if (broke) throw broke;
  return answer && typeof answer === 'object' ? answer : {
    ok: false,
    error: pressed[id]
      ? { code: 'unsure', message: 'Post was pressed but TikTok did not say whether it took the video. Look at your TikTok profile before pressing Retry.' }
      : { code: 'page_not_loaded', message: 'The TikTok tab did not answer.' },
  };
}

async function closeTab(tabId, now) {
  if (!tabId) return;
  // a few seconds first, like a person, and so Facebook's page finishes what it was sending
  if (!now) await sleep(rand(4000, 10000));
  await letSleep(tabId);
  try { await chrome.tabs.remove(tabId); } catch (e) { /* already closed */ }
}

/** The tab a step has open, so one left behind by a worker that died is closed later. */
async function rememberTab(tabId, task) {
  await chrome.storage.local.set({ taskTab: { tabId, taskId: String(task.id), at: Date.now() } });
}

/** Called only between runs: a tab still remembered then was left by a worker that died mid-step. */
async function closeStaleTab() {
  const { taskTab } = await chrome.storage.local.get('taskTab');
  if (taskTab) {
    try { await chrome.tabs.remove(taskTab.tabId); } catch (e) { /* already closed */ }
    await chrome.storage.local.remove('taskTab');
  }
}

/** Chrome stops an idle worker after 30 s; an extension call every 20 s keeps it going while a step runs. */
function keepAlive() {
  const timer = setInterval(() => {
    try { chrome.runtime.getPlatformInfo(() => void chrome.runtime.lastError); } catch (e) { /* ignore */ }
  }, 20 * 1000);
  return () => clearInterval(timer);
}

/** A notification that brings the left-open tab forward when clicked. */
async function notify(tabId, title, message) {
  const id = 'axis-share-' + Date.now();
  const { notes } = await chrome.storage.local.get('notes');
  await chrome.storage.local.set({ notes: Object.assign({}, notes || {}, { [id]: tabId }) });
  try {
    chrome.notifications.create(id, { type: 'basic', iconUrl: 'icons/icon128.png', title, message: String(message).slice(0, 300), priority: 1 });
  } catch (e) { /* notifications off */ }
}

chrome.notifications.onClicked.addListener(async (id) => {
  const { notes } = await chrome.storage.local.get('notes');
  const tabId = notes && notes[id];
  if (tabId) {
    try {
      const tab = await chrome.tabs.update(tabId, { active: true });
      await chrome.windows.update(tab.windowId, { focused: true });
    } catch (e) { /* the tab was closed */ }
  }
  chrome.notifications.clear(id);
});

// From facebook.js: "Post was pressed" (a time-out after it is never retried), its
// waits ("sleep": a background tab's own timers wake at most once a second, this worker's do not),
// and a group's join questions ("answers": DS AXIS's AI answers them, for the join running now only).
let pressed = {};
let runningTask = null;
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (!msg || !sender || sender.id !== chrome.runtime.id) return undefined;
  if (msg.cmd === 'pressed') {
    pressed[String(msg.taskId)] = true;
    // (reddit.js, 1.7.0: a picture post's words went in the post's own text box, so no comment)
    if (msg.bodyInPost) wordsInPost[String(msg.taskId)] = true;
    // a scheduled post: kept in storage too, so a worker that dies now reports "unsure" later (recoverPostTask)
    chrome.storage.local.get('postTask')
      .then(({ postTask }) => (postTask && postTask.taskId === String(msg.taskId) ? chrome.storage.local.set({ postTask: Object.assign({}, postTask, { pressed: true }) }) : null))
      .catch(() => null)
      .finally(() => { try { reply(true); } catch (e) { /* the tab is gone */ } });
    return true;
  }
  if (msg.cmd === 'file') {
    // the post's photo or video (1.6.0: file number msg.index of several), a piece at a time, for the step running now only
    const taskId = String(msg.taskId || '');
    const list = files[taskId];
    const index = Math.max(0, Number(msg.index) || 0);
    const f = Array.isArray(list) ? list[index] : null;
    if (!f || runningTask !== taskId) {
      reply({ ok: false, error: 'No file for this step.' });
      return false;
    }
    const parts = Math.max(1, Math.ceil(f.buf.byteLength / FILE_PART));
    const part = Math.max(0, Math.min(parts - 1, Number(msg.part) || 0));
    const start = part * FILE_PART;
    const bytes = new Uint8Array(f.buf, start, Math.min(FILE_PART, f.buf.byteLength - start));
    reply({ ok: true, part, parts, index, count: list.length, size: f.buf.byteLength, mime: f.mime, name: f.name, data: base64(bytes) });
    return false;
  }
  if (msg.cmd === 'answers') {
    const taskId = String(msg.taskId || '');
    if (!runningTask || runningTask !== taskId || !/^gj-\d+$/.test(taskId) || !Array.isArray(msg.questions)) {
      reply({ ok: false, error: 'No group join is running.' });
      return false;
    }
    (async () => {
      try {
        const data = await axis(await getState(), 'POST', '/answers', { taskId, questions: msg.questions.slice(0, 12) });
        reply({ ok: true, data });
      } catch (e) {
        reply({ ok: false, error: String((e && e.message) || e) });
      }
    })();
    return true;
  }
  if (msg.cmd === 'sleep') {
    const ms = Math.max(0, Math.min(30000, Number(msg.ms) || 0));
    setTimeout(() => { try { reply(true); } catch (e) { /* the tab is gone */ } }, ms);
    return true;
  }
  return undefined;
});

/** Runs one step; always answers {ok, result, error}. Leaves the tab open for a test and when the admin has to finish. */
async function runTask(task) {
  const id = String(task.id);
  const type = String(task.type || '');
  const reddit = type === 'reddit_post';
  const tiktok = type === 'tiktok_post';
  pressed[id] = false;
  runningTask = id;
  let tabId = null;
  let keepOpen = !!task.dryRun;
  // (1.20.0) a post looked for down your profile or a group's list scrolls a while first
  const limit = (type === 'post_metrics' && task.find ? 6 * MINUTE : TIMEOUTS[type]) || 2 * MINUTE;
  const deadline = Date.now() + limit;
  const stopKeepAlive = keepAlive();
  const work = (async () => {
    try {
      const bad = badTask(task);
      if (bad) return { ok: false, error: bad };
      if (POSTS.includes(type)) {
        await chrome.storage.local.set({ postTask: { taskId: id, type, pressed: false, at: Date.now() } });
        if (type === 'profile_post' || type === 'group_post' ? !task.textOnly : !['text', 'link'].includes(task.kind)) await download(task);
      }
      // a Marketplace listing's photos (1.12.0); DS AXIS itself knows a listing that was left half-way
      if (type === 'mp_list') await download(task);
      // a reply's photos (1.16.0)
      if (type === 'mp_send' && mediaList(task).length) await download(task);
      // a group share from the Page post itself (Share > Group) starts on the post
      const first = type === 'group_share' && task.mode === 'share' ? task.postUrl : task.url;
      await openTab(first, (t) => { tabId = t; rememberTab(t, task); }, reddit ? REDDIT : tiktok ? TIKTOK : FACEBOOK);
      if (type === 'group_check') return await groupCheck(tabId, task, deadline);
      if (reddit) return await redditStep(tabId, task, deadline);
      if (tiktok) return await tiktokStep(tabId, task, deadline);
      if (type === 'mp_list') return await listingStep(tabId, task);
      if (type === 'mp_inbox') return await inboxStep(tabId, task, deadline);
      if (type === 'mp_scan') return await scanStep(tabId, task, deadline);
      return await runStep(tabId, task);
    } catch (e) {
      const message = String((e && e.message) || e);
      if (e && e.tabId) tabId = e.tabId;
      // after Post was pressed nothing may be tried again: whatever broke, look at Facebook
      if (pressed[id]) return { ok: false, error: { code: 'unsure', message: (PRESS_WORD[type] || 'Post') + ' was pressed, then the step broke (' + message.slice(0, 120) + '). Look at ' + (reddit ? 'the subreddit on Reddit.' : tiktok ? 'your TikTok profile.' : 'Facebook.') } };
      const code = (e && e.code) || (/Cannot access|cannot be scripted|No tab/i.test(message) ? 'no_tab' : 'extension_error');
      return { ok: false, error: { code, message } };
    }
  })();
  let timer = null;
  const timeout = new Promise((resolve) => { timer = setTimeout(() => resolve(null), limit); });
  let outcome = await Promise.race([work, timeout]);
  clearTimeout(timer);
  const timedOut = !outcome;
  if (!outcome) {
    if (pressed[id]) {
      const lookAt = { share: 'your Facebook profile.', profile_post: 'your Facebook profile.', group_post: 'the Facebook group (and its posts waiting for the admins).', reddit_post: 'the subreddit on Reddit.', tiktok_post: 'your TikTok profile.', friend_add: 'their Facebook profile.', friend_cancel: 'their Facebook profile.',
        mp_send: 'the chat on Facebook (DS AXIS reads it again).', mp_list: 'your Marketplace listings.', mp_card: 'Your listings on Marketplace.',
        fc_reply: 'the comment on Facebook.', fi_invite: 'your Invite people page.' }[type] || 'the Facebook group.';
      outcome = { ok: false, error: { code: 'unsure', message: (PRESS_WORD[type] || 'Post') + ' was pressed, then the step ran out of time. Look at ' + lookAt } };
    } else if (SHARES.includes(type)) {
      outcome = { ok: false, error: { code: 'timeout_before_post', message: PRESS_WORD[type] ? 'The step took too long (' + PRESS_WORD[type] + ' was not pressed).' : 'The step took too long (nothing was posted).' } };
    } else {
      outcome = { ok: false, error: { code: 'timeout', message: 'The step took too long.' } };
    }
  }
  const code = outcome.error && outcome.error.code;
  // the admin finishes (or checks) it in the tab: the box is left open there
  // (a join only when its questions are filled in and wait for Submit; the membership check follows the rest)
  if (type === 'group_join' ? code === 'needs_you' : ['needs_you', 'unsure', 'fb_refused'].includes(code)) keepOpen = true;
  // the friend finder's tabs always close: DS AXIS looks at the profile again later itself (1.8.0)
  // (1.19.0) and the Comments manager's: DS AXIS asks you to check a reply that may have gone
  if (FRIEND_STEPS.includes(type) || COMMENT_STEPS.includes(type)) keepOpen = false;
  // Marketplace (1.12.0): only a listing's form is left open (filled in for you to press Publish, or
  // stuck on something only you can pick); a chat is read again by DS AXIS itself
  if (MARKET_STEPS.includes(type)) {
    keepOpen = type === 'mp_list' && ((outcome.ok && outcome.result && outcome.result.state === 'review') || code === 'needs_you' || (code === 'unsure' && !timedOut));
  }
  const where = type === 'group_share' || type === 'group_post' ? 'group' : 'profile';
  if (keepOpen && tabId) {
    await letSleep(tabId);
    if (task.dryRun) {
      await notify(tabId, outcome.ok ? 'Test done: nothing was posted' : 'Test stopped', outcome.ok
        ? 'The ' + (where === 'group' ? 'group’s post' : 'share') + ' box is filled in, in the Facebook tab. Close it, or press Post yourself if you want it posted.'
        : (outcome.error && outcome.error.message) || 'See DS AXIS.');
    } else if (type === 'group_join') {
      await notify(tabId, 'Facebook group join needs you', (outcome.error && outcome.error.message) || 'Finish it in the Facebook tab.');
    } else if (type === 'mp_list') {
      await notify(tabId, outcome.ok ? 'Marketplace listing ready for you' : code === 'unsure' ? 'Check your Marketplace listings' : 'Marketplace listing needs you', outcome.ok
        ? 'The form is filled in, in the Facebook tab: look it over and press Publish.'
        : (outcome.error && outcome.error.message) || 'Finish it in the Facebook tab.');
    } else if (reddit) {
      await notify(tabId, code === 'unsure' ? 'Check Reddit' : 'Reddit post needs you', (outcome.error && outcome.error.message) || 'Finish it in the Reddit tab.');
    } else if (tiktok) {
      await notify(tabId, code === 'unsure' ? 'Check your TikTok profile' : 'TikTok post needs you', (outcome.error && outcome.error.message) || 'Finish it in the TikTok tab.');
    } else if (type === 'profile_post') {
      await notify(tabId, code === 'unsure' ? 'Check your Facebook profile' : 'Facebook post needs you', (outcome.error && outcome.error.message) || 'Finish it in the Facebook tab.');
    } else if (type === 'group_post') {
      await notify(tabId, code === 'unsure' ? 'Check the Facebook group' : 'Facebook group post needs you', (outcome.error && outcome.error.message) || 'Finish it in the Facebook tab.');
    } else {
      await notify(tabId, code === 'unsure' ? (where === 'group' ? 'Check the Facebook group' : 'Check your Facebook profile') : (where === 'group' ? 'Facebook group post needs you' : 'Facebook share needs you'),
        (outcome.error && outcome.error.message) || 'Finish it in the Facebook tab.');
    }
  } else if (tabId) {
    // after a time-out the tab goes at once, so the step cannot carry on and press Post later
    await closeTab(tabId, timedOut);
  }
  stopKeepAlive();
  await chrome.storage.local.remove('taskTab');
  delete pressed[id];
  delete files[id];
  runningTask = null;
  return outcome;
}

// ---------------------------------------------------------------------------
// The loop
// ---------------------------------------------------------------------------

/** One line for the popup's log once a step went well. */
function doneText(task, outcome, label) {
  const r = (outcome && outcome.result) || {};
  if (task.dryRun) return 'Test: every step worked; nothing was posted (the tab is left open).';
  switch (task.type) {
    case 'group_share':
      return label + ' — posted' + (r.pending ? '; it waits for the group’s admins' : '');
    case 'group_verify':
      return label + ' — ' + (r.member ? 'you are a member' : r.requested ? 'your request to join is waiting' : 'not a member') + (r.name ? ': ' + r.name : '');
    case 'group_check':
      return label + ' — ' + ({ published: 'published', pending: 'still waiting for the admins', declined: 'declined by the admins', not_found: 'not found' }[r.state] || String(r.state));
    case 'group_search':
      return label + ' — ' + ((r.groups || []).length) + ' group(s) in the results';
    case 'profile_post':
      return label + ' — ' + (r.already ? 'it was already there from an earlier try' : 'posted') + (task.textOnly ? ' (words only)' : mediaList(task).length > 1 ? ' (' + mediaList(task).length + ' photos)' : '');
    case 'group_post':
      return label + ' — posted' + (r.pending ? '; it waits for the group’s admins' : '') + (task.textOnly ? ' (words only)' : mediaList(task).length > 1 ? ' (' + mediaList(task).length + ' photos)' : '');
    case 'reddit_post':
      return label + ' — ' + (r.already ? 'it was already there from an earlier try' : 'posted') + (r.commentError ? ' (its words could not be added as a comment)' : '');
    case 'tiktok_post':
      return label + ' — posted' + (r.permalink ? '' : ' (TikTok had not listed it yet; DS AXIS links your profile)');
    case 'group_join':
      return label + ' — ' + (r.joined ? 'joined' : r.requested ? 'asked to join; it waits for the group’s admins' : 'Join pressed') + (r.answered ? ' (' + r.answered + ' question(s) answered)' : '');
    case 'friend_scan':
      return label + ' — ' + ((r.people || []).length) + ' active people read';
    case 'friend_look':
      return label + ' — ' + (typeof r.followers === 'number' ? r.followers + ' followers' : typeof r.friends === 'number' ? r.friends + ' friends' : 'followers not shown')
        + (r.creator ? ', professional' : '') + (r.activity && r.activity.dates ? ', ' + r.activity.dates.length + ' post date(s) read' : '');
    case 'friend_add':
      return label + ' — ' + ({ requested: 'request sent', already_friends: 'already friends', already_pending: 'a request already waits', incoming: 'they sent you one', follow_only: 'only Follow shows' }[r.state] || 'done');
    case 'friend_check':
      return label + ' — ' + ({ friends: 'accepted', pending: 'still waiting', none: 'no request any more' }[r.relation] || String(r.relation || 'read'));
    case 'friend_cancel':
      return label + ' — ' + ({ cancelled: 'cancelled', friends: 'they had accepted', not_pending: 'nothing to cancel' }[r.state] || 'done');
    case 'friend_mine':
    case 'friend_list':
      return label + ' — ' + (r.hidden ? 'the list is hidden' : (r.people || []).length + ' people read');
    case 'friend_self':
      return label + ' — ' + (typeof r.followers === 'number' ? r.followers + ' followers' : 'read');
    case 'mp_inbox':
      return label + ' — ' + ((r.threads || []).length) + ' chat(s) read' + (r.source === 'messenger' ? ' (in Messenger)' : '');
    case 'mp_thread':
      return label + ' — ' + ((r.messages || []).length) + ' message(s) read';
    case 'mp_send':
      return label + ' — ' + (r.state === 'stale' ? 'not sent: the buyer wrote again (DS AXIS answers the newer words)' : r.already ? 'it was in the chat already from an earlier try'
        : 'sent' + (r.photos ? ' with ' + r.photos + ' photo' + (r.photos === 1 ? '' : 's') : ''));
    case 'mp_list':
      return label + ' — ' + (r.state === 'review' ? 'filled in; the tab waits for you to press Publish' : 'listed');
    case 'mp_mine':
      return label + ' — ' + ((r.listings || []).length) + ' listing(s) read';
    case 'mp_item':
      return label + ' — ' + (r.description ? 'its words and ' : '') + ((r.photos || []).length) + ' photo(s) read';
    case 'mp_card': {
      const items = r.items || [];
      const n = (st) => items.filter((x) => x.state === st).length;
      return label + ' — ' + n('done') + ' pressed' + (n('not_offered') ? ', ' + n('not_offered') + ' with nothing to press' : '') + (n('not_found') ? ', ' + n('not_found') + ' not found' : '');
    }
    case 'mp_buyer':
      return label + ' — ' + (typeof r.rating === 'number' ? 'rated ' + r.rating + (typeof r.ratings === 'number' ? ' (' + r.ratings + ')' : '') : 'no rating shown');
    case 'mp_scan':
      return label + ' — ' + ((r.pages || []).length) + ' page(s) looked at' + ((r.pages || []).some((p) => !p.ok) ? ' (' + (r.pages || []).filter((p) => !p.ok).length + ' did not read as expected)' : '');
    case 'fc_list':
      return label + ' — ' + ((r.comments || []).length) + ' comment(s) read' + (!(r.comments || []).length && r.words ? ' (DS AXIS\'s AI reads the page\'s words)' : '');
    case 'fc_thread':
      return label + ' — ' + (r.post && r.post.text ? 'the post and ' : '') + ((r.comments || []).length) + ' comment(s) read' + (r.answered ? '; you had answered it' : '');
    case 'fc_reply':
      return label + ' — ' + (r.state === 'already' ? 'your reply was there already from an earlier try' : 'replied' + (r.seen ? '' : ' (it did not show yet)'));
    case 'fi_invite': {
      const done = (r.items || []).filter((x) => x.state === 'done');
      const f = done.filter((x) => x.kind === 'friend').length;
      return label + ' — ' + (r.nobody ? 'nobody to invite was shown' : (done.length - f) + ' invited' + (f ? ', ' + f + ' friend request(s)' : ''));
    }
    case 'post_metrics': {
      const parts = [['reactions', 'reactions'], ['comments', 'comments'], ['shares', 'shares'], ['views', 'views']]
        .filter(([k]) => typeof r[k] === 'number').map(([k, w]) => r[k] + ' ' + w);
      const who = Array.isArray(r.commentList) ? ' (' + r.commentList.length + ' comment' + (r.commentList.length === 1 ? '' : 's') + ' read)' : '';
      return label + ' — ' + (parts.length ? parts.join(', ') : 'no numbers shown') + who + (r.permalink ? ' (found by its words, with its link)' : '');
    }
    default:
      return label + ' — done';
  }
}

/**
 * One run at a time. The flag lives in this worker: a worker that died took its run
 * with it, so a run left in storage by it is over (its tab is closed below).
 */
let busy = false;

async function tick(reason) {
  if (busy) return { skipped: 'busy' };
  busy = true;
  try {
    return await tickOnce(reason);
  } finally {
    busy = false;
  }
}

async function tickOnce(reason) {
  let state = await getState();
  if (!state.enabled) return { skipped: 'paused' };
  await chrome.storage.local.set({ running: Date.now() });

  try {
    await closeStaleTab();
    await recoverPostTask();
    const flushed = await flushOutbox(await getState());
    if (flushed.left > 0) {
      await addLog('warn', 'Could not reach DS AXIS; will try again.');
      return { skipped: 'offline' };
    }
    state = await getState();

    const next = await axis(state, 'POST', '/next', { version: VERSION, reason });
    if (!next || !next.task) {
      await chrome.storage.local.set({ last: { at: Date.now(), kind: 'wait', text: (next && next.message) || 'Waiting.' } });
      scheduleSoon(next && next.wait);
      return { waited: next && next.wait };
    }

    const task = next.task;
    const label = next.message || ((WHAT[task.type] || 'Working') + (task.groupName ? ': ' + task.groupName : ''));
    await addLog('run', label);
    const outcome = await runTask(task);
    const report = { taskId: task.id, ok: !!outcome.ok, result: outcome.result || {}, error: outcome.ok ? undefined : (outcome.error || { code: 'error', message: 'Failed.' }) };
    await chrome.storage.local.set({ outbox: (await getState()).outbox.concat([report]) });
    await chrome.storage.local.remove('postTask');
    await flushOutbox(await getState());

    if (outcome.ok) {
      await addLog('ok', doneText(task, outcome, label));
    } else {
      await addLog('error', (task.dryRun ? 'Test' : label) + ': ' + ((outcome.error && outcome.error.message) || 'failed'));
      // (Facebook's sign-in only: a Reddit or TikTok step signed out there says nothing about Facebook)
      if (outcome.error && ['logged_out', 'challenge'].includes(outcome.error.code) && !['reddit_post', 'tiktok_post'].includes(task.type)) {
        try { await axis(await getState(), 'POST', '/state', { state: outcome.error.code, message: outcome.error.message }); } catch (e) { /* reported with the step anyway */ }
      }
    }
    return { ran: true, ok: outcome.ok };
  } catch (e) {
    await addLog('error', (e && e.message) || String(e));
    if (e && e.status === 401) {
      await chrome.storage.local.set({ enabled: false });
      await addLog('error', 'The key was refused. Make a new key in DS AXIS > Studio > Settings and paste it here.');
    }
    return { error: (e && e.message) || String(e) };
  } finally {
    await chrome.storage.local.set({ running: 0 });
  }
}

/** A short wait gets its own alarm (Chrome allows 30 seconds and up); longer ones ride the every-minute tick. */
function scheduleSoon(wait) {
  if (typeof wait === 'number' && wait >= 30 && wait < 60) chrome.alarms.create(SOON, { when: Date.now() + wait * 1000 });
}

function ensureAlarm() {
  chrome.alarms.get(TICK, (alarm) => {
    if (!alarm) chrome.alarms.create(TICK, { periodInMinutes: 1, delayInMinutes: 0.5 });
  });
}

// A tab id from before a restart may belong to another tab now: forget it, never close it.
chrome.runtime.onInstalled.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); chrome.storage.local.remove('taskTab'); });
chrome.runtime.onStartup.addListener(() => { ensureAlarm(); chrome.storage.local.set({ running: 0 }); chrome.storage.local.remove('taskTab'); });
chrome.alarms.onAlarm.addListener((alarm) => { if (alarm.name === TICK || alarm.name === SOON) tick('alarm'); });

// The popup's buttons.
chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (!msg || (msg.cmd !== 'tick' && msg.cmd !== 'ping')) return undefined;
  (async () => {
    if (msg.cmd === 'tick') {
      reply(await tick('button'));
    } else {
      const state = await getState();
      try { reply({ ok: true, data: await axis(state, 'GET', '/ping') }); } catch (e) { reply({ ok: false, error: e.message }); }
    }
  })();
  return true;
});

ensureAlarm();
