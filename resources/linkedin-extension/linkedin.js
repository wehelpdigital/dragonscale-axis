/*
 * DS AXIS LinkedIn Assistant — every LinkedIn-specific detail lives in this file.
 *
 * Injected by background.js into a signed-in https://www.linkedin.com tab, in the
 * extension's isolated world (nothing is added to LinkedIn's own page), and run
 * as globalThis.__axisLinkedin.run(task). Calls go to LinkedIn's own web API
 * (/voyager/api) from that tab, with the tab's session, like LinkedIn's page does.
 *
 * LinkedIn changes these calls from time to time. The query ids below are tried
 * in order; when LinkedIn rotates them, update the lists (they are the only
 * thing that usually changes) and re-download the extension from DS AXIS.
 * Sources (checked 2026-11-28): open-source projects that verified each call
 * against live LinkedIn in 2026 (mautrix/linkedin, linkedin-relay, linkedin-go,
 * crouton-labs capture, devag7/linkedin-mcp, jay-reach, Bridgly).
 *
 * Every step answers {ok: true, result, summary} or {ok: false, error: {code, message}}.
 * Error codes DS AXIS understands: logged_out, challenge, rate_limited,
 * invite_limit, note_not_allowed, already_invited, already_connected, not_found,
 * cannot_invite, not_connected, cannot_comment, unsupported_search, search_unreadable, reply_check_failed,
 * reply_not_found, no_reply_box, replies_unreadable (engage_reply / engage_replies, from the post's page),
 * write_unknown (a write whose outcome LinkedIn left unclear: never repeated).
 * 1.8.0 (LinkedIn flows): cannot_follow, cannot_like, profile_unreadable (view_profile / follow,
 * on their profile page), stats_unreadable (read_my_stats).
 * page_unusable (invite_page only) and api_unreadable (engage_replies, read_my_stats) never reach
 * DS AXIS: background.js then tries the other way (the profile page; the post's page).
 */
(() => {
  if (globalThis.__axisLinkedin && globalThis.__axisLinkedin.version === 16) return;

  const API = 'https://www.linkedin.com/voyager/api';
  const NORMALIZED = 'application/vnd.linkedin.normalized+json+2.1';

  const IDS = {
    search: ['voyagerSearchDashClusters.b0928897b71bd00a5a7291755dcd64f0', 'voyagerSearchDashClusters.9a78a658089851e133c5b7bb2b4baee5', 'voyagerSearchDashClusters.7cdf88d3366ad02cc5a3862fb9a24085'],
    searchRestDecorations: ['com.linkedin.voyager.dash.deco.search.SearchClusterCollection-175', 'com.linkedin.voyager.dash.deco.search.SearchClusterCollection-185'],
    connectionsDecorations: ['com.linkedin.voyager.dash.deco.web.mynetwork.ConnectionListWithProfile-16', 'com.linkedin.voyager.dash.deco.web.mynetwork.ConnectionListWithProfile-15'],
    profileUpdates: ['voyagerFeedDashProfileUpdates.20c70fe0314184158516a7ec004c0408'],
    comments: ['voyagerSocialDashComments.afec6d88d7810d45548797a8dac4fb87'],
    reactionCreate: ['voyagerSocialDashReactions.b731222600772fd42464c0fe19bd722b'],
    conversations: [
      { id: 'messengerConversations.9501074288a12f3ae9e3c7ea243bccbf', vars: (mailbox) => `(query:(predicateUnions:List((conversationCategoryPredicate:(category:PRIMARY_INBOX)))),count:40,mailboxUrn:${enc(mailbox)})` },
      { id: 'messengerConversations.b7affb08320b28f0d8bf883fe8590337', vars: (mailbox) => `(mailboxUrn:${enc(mailbox)},count:20)` },
      { id: 'messengerConversations.0d5e6781bbee71c3e51c8843c6519f48', vars: (mailbox) => `(mailboxUrn:${enc(mailbox)})` },
    ],
    messages: [
      { id: 'messengerMessages.5846eeb71c981f11e0134cb6626cc314', vars: (conv) => `(conversationUrn:${enc(conv)})` },
      { id: 'messengerMessages.34c9888be71c8010fecfb575cb38308f', vars: (conv) => `(conversationUrn:${enc(conv)},count:20)` },
    ],
  };
  const INVITE_PATH = '/voyagerRelationshipsDashMemberRelationships?action=verifyQuotaAndCreateV2&decorationId=com.linkedin.voyager.dash.deco.relationships.InvitationCreationResultWithInvitee-2';
  const COMMENT_PATH = '/voyagerSocialDashNormComments?decorationId=com.linkedin.voyager.dash.deco.social.NormComment-43';
  const MESSAGE_PATH = '/voyagerMessagingDashMessengerMessages?action=createMessage';
  const STOPPERS = ['logged_out', 'challenge', 'rate_limited'];

  // -------------------------------------------------------------------------
  // Helpers
  // -------------------------------------------------------------------------

  class LiError extends Error {
    constructor(code, message, status, body) { super(message); this.code = code; this.status = status || 0; this.body = body || null; }
  }
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  /** A short human pause between two calls of one step. */
  const pause = (min = 1200, max = 3500) => sleep(min + Math.random() * (max - min));

  /** A value inside LinkedIn's (k:v,...) query syntax: reserved characters encoded, "=" kept (conversation ids end in ==). */
  function enc(v) {
    return encodeURIComponent(String(v)).replace(/[()!*']/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase()).replace(/%3D/g, '=');
  }
  const idOf = (urn) => { const m = String(urn || '').match(/(?:fsd_profile|fs_miniProfile|fs_profile|member):([A-Za-z0-9_-]{10,})/); return m ? m[1] : null; };
  function textOf(v) {
    if (v == null) return '';
    if (typeof v === 'string') return v;
    if (typeof v.text === 'string') return v.text;
    if (v.text && typeof v.text.text === 'string') return v.text.text;
    if (typeof v.accessibilityText === 'string') return v.accessibilityText;
    return '';
  }
  /** Calls fn(key, value) for every key (and array item, with its index) in a JSON tree. */
  function walk(node, fn, depth = 0) {
    if (!node || typeof node !== 'object' || depth > 40) return;
    if (Array.isArray(node)) { node.forEach((x, i) => { fn(i, x, node); walk(x, fn, depth + 1); }); return; }
    for (const [k, v] of Object.entries(node)) { fn(k, v, node); walk(v, fn, depth + 1); }
  }
  function findFirst(node, key) { let found; walk(node, (k, v) => { if (found === undefined && k === key) found = v; }); return found; }
  function index(json) { const map = new Map(); for (const e of (json && json.included) || []) { if (e && e.entityUrn) map.set(e.entityUrn, e); } return map; }
  function randomTrackingId() { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'; let s = ''; for (const b of crypto.getRandomValues(new Uint8Array(16))) s += a[b % a.length]; return s; }
  function csrf() { const m = document.cookie.match(/(?:^|;\s*)JSESSIONID="?([^";]+)"?/); return m ? m[1] : ''; }
  /** Epoch ms of a post, from its activity id. */
  function activityTime(urn) { const m = String(urn || '').match(/activity:(\d+)/); try { return m ? Number(BigInt(m[1]) >> 22n) : null; } catch (e) { return null; } }
  function vanityOf(url) { const m = String(url || '').match(/\/in\/([^/?#]+)/); return m ? decodeURIComponent(m[1]) : null; }
  /** "urn:li:comment:(urn:li:activity:1,2)" or "urn:li:fsd_comment:(2,urn:li:activity:1)" -> "urn:li:comment:(activity:1,2)". */
  function shortComment(urn) {
    const s = String(urn || '');
    let m = s.match(/fsd_comment:\((\d+),urn:li:(activity|ugcPost|share):(\d+)\)/);
    if (m) return `urn:li:comment:(${m[2]}:${m[3]},${m[1]})`;
    m = s.match(/comment:\((?:urn:li:)?(activity|ugcPost|share):(\d+),(\d+)\)/);
    return m ? `urn:li:comment:(${m[1]}:${m[2]},${m[3]})` : s;
  }
  function pictureOf(img) {
    try {
      const v = findFirst(img, 'vectorImage') || findFirst(img, 'com.linkedin.common.VectorImage');
      if (!v || !v.rootUrl || !v.artifacts || !v.artifacts.length) return null;
      const art = v.artifacts[v.artifacts.length - 1];
      return v.rootUrl + art.fileIdentifyingUrlPathSegment;
    } catch (e) { return null; }
  }

  // -------------------------------------------------------------------------
  // Talking to LinkedIn
  // -------------------------------------------------------------------------

  async function call(method, path, opts = {}) {
    const headers = Object.assign({ 'x-restli-protocol-version': '2.0.0', 'accept': opts.accept || NORMALIZED, 'x-li-lang': 'en_US' }, opts.headers || {}, { 'csrf-token': csrf() });
    if (opts.body !== undefined && !headers['content-type']) headers['content-type'] = 'application/json; charset=UTF-8';
    let res;
    try {
      // root: a path from the site's root (a request learned from LinkedIn's own page), else under /voyager/api
      res = await fetch((opts.root ? 'https://www.linkedin.com' : API) + path, { method, headers, credentials: 'include', body: opts.body !== undefined ? JSON.stringify(opts.body) : undefined });
    } catch (e) {
      throw new LiError(opts.write ? 'write_unknown' : 'network', 'LinkedIn could not be reached: ' + (e && e.message));
    }
    if (res.redirected && /\/(checkpoint|challenge)/i.test(res.url)) throw new LiError('challenge', 'LinkedIn asked for a security check.');
    if (res.redirected && /\/(login|uas\/login|authwall|signup)/i.test(res.url)) throw new LiError('logged_out', 'LinkedIn is signed out in this browser.');
    if (res.status === 999) throw new LiError('rate_limited', 'LinkedIn refused the request (999).', 999);
    if (res.status === 401) throw new LiError('logged_out', 'LinkedIn is signed out in this browser.', 401);
    const text = await res.text();
    let json = null;
    try { json = text ? JSON.parse(text) : {}; } catch (e) { json = null; }
    if (json === null && /checkpoint|challenge|captcha|security verification/i.test(text)) throw new LiError('challenge', 'LinkedIn asked for a security check.');
    if (res.status === 429) throw new LiError('rate_limited', 'LinkedIn says: too many requests.', 429, json);
    if (!res.ok) {
      const message = (json && (json.message || (json.data && json.data.message))) || ('LinkedIn answered ' + res.status);
      const code = res.status === 404 ? 'not_found' : (res.status >= 500 && opts.write ? 'write_unknown' : 'http_' + res.status);
      throw new LiError(code, String(message).slice(0, 300), res.status, json);
    }
    if (json === null && opts.anyBody) return { status: res.status, json: {}, headers: res.headers, text };
    if (json === null) {
      if (opts.write) throw new LiError('write_unknown', 'LinkedIn answered something unreadable.', res.status);
      throw new LiError('bad_answer', 'LinkedIn answered something unreadable.', res.status);
    }
    return { status: res.status, json, headers: res.headers };
  }

  function graphqlErrors(json) {
    const errs = (json && (json.errors || (json.data && json.data.errors))) || null;
    return Array.isArray(errs) && errs.length ? errs : null;
  }

  /** A GraphQL read, trying each known query id in turn. */
  async function graphql(path, candidates, opts = {}) {
    let last = null;
    for (const c of candidates) {
      const id = typeof c === 'string' ? c : c.id;
      const variables = typeof c === 'string' ? opts.variables : c.vars(opts.arg);
      try {
        const r = await call('GET', `${path}?${opts.webMetadata ? 'includeWebMetadata=true&' : ''}variables=${variables}&queryId=${id}`, { accept: opts.accept });
        if (!graphqlErrors(r.json)) return r.json;
        last = new LiError('bad_query', 'LinkedIn did not accept query ' + id);
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
        last = e;
      }
      await pause(600, 1500);
    }
    throw last || new LiError('bad_query', 'No query worked.');
  }

  async function me(task) {
    if (task && task.payload && task.payload.me) return task.payload.me;
    const who = await whoami();
    return who.profileId;
  }

  // -------------------------------------------------------------------------
  // Steps
  // -------------------------------------------------------------------------

  async function whoami() {
    const r = await call('GET', '/me');
    const idx = index(r.json);
    const ref = r.json.data && r.json.data['*miniProfile'];
    let mini = ref ? idx.get(ref) : null;
    if (!mini) mini = (r.json.included || []).find((e) => /MiniProfile/.test(e.$type || '')) || r.json.miniProfile || null;
    const profileId = idOf(mini && (mini.dashEntityUrn || mini.entityUrn)) || idOf(ref);
    if (!profileId) throw new LiError('logged_out', 'LinkedIn did not say who is signed in.');
    return { profileId, publicId: mini.publicIdentifier || null, firstName: mini.firstName || '', lastName: mini.lastName || '', headline: mini.occupation || '', pictureUrl: pictureOf(mini.picture) };
  }

  /** The campaign's search address, as GraphQL search parameters. */
  function parseSearchUrl(url) {
    const u = new URL(url);
    if (u.pathname.startsWith('/sales/')) throw new LiError('unsupported_search', 'Sales Navigator searches are not supported. Use a regular LinkedIn people search.');
    if (!u.pathname.startsWith('/search/results/people')) throw new LiError('unsupported_search', 'This is not a LinkedIn people search.');
    const p = u.searchParams;
    const out = { keywords: (p.get('keywords') || '').trim(), params: [] };
    const lists = ['network', 'geoUrn', 'currentCompany', 'pastCompany', 'industry', 'profileLanguage', 'serviceCategory', 'schoolFilter', 'connectionOf', 'followerOf'];
    for (const key of lists) {
      const raw = p.get(key);
      if (!raw) continue;
      let values;
      try { values = JSON.parse(raw); } catch (e) { values = raw.split(','); }
      values = [].concat(values).map((v) => String(v).trim()).filter(Boolean);
      if (values.length) out.params.push([key, values]);
    }
    const texts = { titleFreeText: 'title', firstName: 'firstName', lastName: 'lastName', company: 'company', schoolFreetext: 'schoolFreetext' };
    for (const [param, key] of Object.entries(texts)) {
      const v = (p.get(param) || '').trim();
      if (v) out.params.push([key, [v]]);
    }
    return out;
  }

  function personFromResult(e) {
    const profileId = idOf(e && e.entityUrn);
    const name = textOf(e && e.title).trim();
    if (!profileId || !name || /^LinkedIn Member$/i.test(name)) return null;
    const vanity = vanityOf(e.navigationUrl);
    return {
      profileId,
      publicId: vanity,
      profileUrl: vanity ? 'https://www.linkedin.com/in/' + encodeURIComponent(vanity) + '/' : null,
      name,
      headline: textOf(e.primarySubtitle),
      location: textOf(e.secondarySubtitle),
      distance: (e.entityCustomTrackingInfo && e.entityCustomTrackingInfo.memberDistance) || ((textOf(e.badgeText).match(/1st|2nd|3rd/) || [])[0]) || null,
      pictureUrl: pictureOf(e.image),
    };
  }

  function resultsOf(json) {
    const idx = index(json);
    const refs = [];
    walk(json.data, (k, v) => { if (k === '*entityResult' && typeof v === 'string') refs.push(v); });
    let entities = refs.map((r) => idx.get(r)).filter(Boolean);
    if (!entities.length) {
      walk(json.data, (k, v) => { if (k === 'entityResult' && v && typeof v === 'object') entities.push(v); });
    }
    if (!entities.length) entities = (json.included || []).filter((e) => /EntityResultViewModel/.test(e.$type || ''));
    const seen = new Set();
    const people = [];
    for (const e of entities) {
      const person = personFromResult(e);
      if (person && !seen.has(person.profileId)) { seen.add(person.profileId); people.push(person); }
    }
    let total = findFirst(json.data, 'totalResultCount');
    total = typeof total === 'number' ? total : null;
    return { people, total };
  }

  async function searchApi(q, start, count) {
    const params = q.params.map(([k, vals]) => `(key:${k},value:List(${vals.map(enc).join(',')}))`).concat(['(key:resultType,value:List(PEOPLE))']);
    const keywords = q.keywords ? `keywords:${enc(q.keywords)},` : '';
    const variables = `(start:${start},count:${count},origin:FACETED_SEARCH,query:(${keywords}flagshipSearchIntent:SEARCH_SRP,queryParameters:List(${params.join(',')}),includeFiltersInResponse:false))`;
    try {
      return resultsOf(await graphql('/graphql', IDS.search, { variables }));
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
    }
    // The REST form of the same search (no query id).
    const restParams = q.params.map(([k, vals]) => `${k}:List(${vals.map(enc).join(',')})`).concat(['resultType:List(PEOPLE)']);
    const query = `(${keywords}flagshipSearchIntent:SEARCH_SRP,queryParameters:(${restParams.join(',')}))`;
    let last = null;
    for (const deco of IDS.searchRestDecorations) {
      try {
        const r = await call('GET', `/search/dash/clusters?decorationId=${deco}&origin=FACETED_SEARCH&q=all&query=${query}&start=${start}&count=${count}`);
        return resultsOf(r.json);
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
        last = e;
      }
    }
    throw last || new LiError('bad_query', 'The search could not be read.');
  }

  /** The search page itself (opened by background.js in its own tab): the last resort when the API calls changed. */
  async function searchFromPage() {
    if (!/\/search\/results\/people/.test(location.pathname)) return null;
    for (let i = 0; i < 24 && !document.querySelector('main a[href*="/in/"]'); i++) await sleep(500);
    const blocks = Array.from(document.querySelectorAll('main [role="listitem"], main li')).filter((li) => li.querySelector('a[href*="/in/"]'));
    const found = [];
    const seen = new Set();
    for (const li of blocks) {
      const link = li.querySelector('a[href*="/in/"]');
      const vanity = vanityOf(link && link.getAttribute('href'));
      if (!vanity || vanity.length < 2 || seen.has(vanity)) continue;
      seen.add(vanity);
      const nameEl = li.querySelector('a[href*="/in/"] span[aria-hidden="true"]');
      const lines = (li.innerText || '').split('\n').map((s) => s.trim()).filter(Boolean);
      const name = (nameEl ? nameEl.textContent : lines[0] || '').trim();
      if (!name || /^LinkedIn Member$/i.test(name)) continue;
      const degree = (lines.find((s) => /^[•·\s]*(1st|2nd|3rd\+?)\s*$/.test(s)) || '').replace(/[^0-9a-z+]/gi, '') || null;
      const rest = lines.filter((s) => s !== name && !/^[•·\s]*(1st|2nd|3rd\+?)\s*$/.test(s) && !/^(View .+ profile|Connect|Message|Follow|Pending|Status is|Current:|Past:|Summary:)/i.test(s) && !s.startsWith(name));
      found.push({ vanity, name, distance: degree, headline: rest[0] || '', location: rest[1] || '' });
    }
    const people = [];
    for (const f of found.slice(0, 10)) {
      if (/^ACoAA[A-Za-z0-9_-]{10,}$/.test(f.vanity)) {
        // Out-of-network people are linked by their member id itself.
        people.push({ profileId: f.vanity, publicId: null, profileUrl: 'https://www.linkedin.com/in/' + f.vanity + '/', name: f.name, headline: f.headline, location: f.location, distance: f.distance });
        continue;
      }
      try {
        const profile = await profileByVanity(f.vanity);
        if (profile) people.push({ profileId: profile.profileId, publicId: f.vanity, profileUrl: 'https://www.linkedin.com/in/' + encodeURIComponent(f.vanity) + '/', name: f.name, headline: f.headline || profile.headline, location: f.location, distance: f.distance });
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
      }
      await pause(1500, 4000);
    }
    const next = document.querySelector('button[aria-label="Next"]:not([disabled]), button.artdeco-pagination__button--next:not([disabled])');
    return { people, hasMore: !!next || found.length >= 10 };
  }

  async function profileByVanity(vanity) {
    const tries = [`&decorationId=com.linkedin.voyager.dash.deco.identity.profile.WebTopCardCore-16`, ''];
    for (const deco of tries) {
      try {
        const r = await call('GET', `/identity/dash/profiles?q=memberIdentity&memberIdentity=${encodeURIComponent(vanity)}${deco}`);
        const profile = (r.json.included || []).find((e) => /identity\.profile\.Profile$/.test(e.$type || '') && String(e.publicIdentifier || '').toLowerCase() === vanity.toLowerCase());
        if (profile) return { profileId: idOf(profile.entityUrn), headline: profile.headline || '' };
        return null;
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
      }
    }
    return null;
  }

  async function search(task) {
    const { url, page } = task.payload;
    const q = parseSearchUrl(url);
    const count = 10;
    const start = (Math.max(1, page || 1) - 1) * count;
    let problem = null;
    try {
      const { people, total } = await searchApi(q, start, count);
      if (people.length > 0 || total === 0) {
        // Results, or LinkedIn itself saying there are none: both are real answers.
        const hasMore = people.length > 0 && (total === null ? people.length >= count : start + count < Math.min(total, 1000));
        return { ok: true, result: { items: people, hasMore, total }, summary: people.length + ' people on page ' + (page || 1) };
      }
      problem = 'LinkedIn answered but no people could be read from it' + (total ? ' (it says ' + total + ' results)' : '');
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
      problem = e.message;
    }
    // The API did not give a usable answer: read the search page itself.
    const fromPage = await searchFromPage();
    if (fromPage && fromPage.people.length) {
      return { ok: true, result: { items: fromPage.people, hasMore: fromPage.hasMore }, summary: fromPage.people.length + ' people (read from the page)' };
    }
    // Never "no results" for a search that could not be read: that would end the campaign with nobody found.
    throw new LiError('search_unreadable', 'LinkedIn\'s search could not be read (' + String(problem || 'no people on the page').slice(0, 200) + '). The extension may need an update.');
  }

  /** Where I stand with a person: connected, pending (sent or received), none, or self. */
  async function relationship(profileId) {
    let r;
    try {
      r = await call('GET', `/voyagerRelationshipsDashMemberRelationships/${encodeURIComponent('urn:li:fsd_memberRelationship:' + profileId)}`);
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
      return null;
    }
    const idx = index(r.json);
    let union = findFirst(r.json.data, 'memberRelationshipUnion');
    if (!union) for (const e of r.json.included || []) { if (e.memberRelationshipUnion) { union = e.memberRelationshipUnion; break; } }
    if (!union) return null;
    if (union['*connection'] || union.connection) return { state: 'connected' };
    if (union.self || union['*self']) return { state: 'self' };
    const none = union.noConnection || {};
    const invUnion = none.invitationUnion || {};
    const invRef = invUnion['*invitation'];
    const inv = invRef ? (idx.get(invRef) || { entityUrn: invRef }) : (invUnion.invitation || null);
    if (inv && (inv.invitationState || 'PENDING') === 'PENDING') {
      return { state: inv.invitationType === 'RECEIVED' ? 'pending_received' : 'pending_sent', invitation: inv, distance: none.memberDistance || null };
    }
    return { state: 'none', distance: none.memberDistance || null };
  }

  function inviteError(e, withNote) {
    // LinkedIn's own code first: the weekly limit can come as a 429, which must not pause everything.
    const s = JSON.stringify(e.body || {}) + ' ' + e.message;
    if (/PERSONALIZED_INVITATION_LIMIT_REACHED/i.test(s)) return new LiError('note_not_allowed', 'LinkedIn did not accept a note (the free-account allowance is used up).');
    if (/CANT_INVITE_CONNECTION_LIMIT_REACHED|WEEKLY_CONNECTIONS_LIMIT_REACHED|MAX_INVITATION_SENT|weekly invitation limit/i.test(s)) return new LiError('invite_limit', 'LinkedIn\'s connect-request limit is reached.');
    if (/CANT_RESEND_YET|CANNOT_RESEND_YET/i.test(s)) return new LiError('already_invited', 'A connect request is already pending (or was withdrawn recently).');
    if (STOPPERS.includes(e.code) || e.code === 'write_unknown') return e;
    if (e.status === 409) return new LiError('already_invited', 'A connect request is already pending (or was withdrawn recently).');
    if (e.status === 422) return /quota|limit|restrict/i.test(s) ? new LiError('invite_limit', 'LinkedIn is limiting connect requests: ' + e.message) : new LiError('cannot_invite', e.message);
    if (e.status === 400 && withNote && /note|message|custom/i.test(s)) return new LiError('note_not_allowed', 'LinkedIn did not accept the note.');
    return e;
  }

  async function invite(task) {
    const p = task.payload;
    const rel = await relationship(p.profileId);
    if (rel && rel.state === 'connected') throw new LiError('already_connected', 'Already a connection.');
    if (rel && rel.state === 'pending_sent') throw new LiError('already_invited', 'A connect request is already pending.');
    if (rel && rel.state === 'pending_received') throw new LiError('cannot_invite', 'They already sent you a connect request; accept it on LinkedIn.');
    if (rel && rel.state === 'self') throw new LiError('cannot_invite', 'That is your own profile.');
    await pause(1500, 4000);
    const body = { invitee: { inviteeUnion: { memberProfile: 'urn:li:fsd_profile:' + p.profileId } } };
    if (p.note) body.customMessage = String(p.note).slice(0, 300);
    let r;
    try {
      r = await call('POST', INVITE_PATH, { body, write: true });
    } catch (e) {
      throw inviteError(e, !!p.note);
    }
    const urn = findFirst(r.json, 'invitationUrn') || findFirst(r.json, '*invitation') || '';
    return { ok: true, result: { invitationId: String(urn).split(':').pop() || null }, summary: 'request sent to ' + (p.name || p.profileId) };
  }

  /** A page of my connections, newest first (check_connections reads the first; read_contacts pages through all). */
  async function checkConnections(task) {
    const count = Math.min(49, task.payload.count || 40);
    const start = Math.max(0, parseInt(task.payload.start, 10) || 0);
    let r = null;
    let last = null;
    for (const deco of IDS.connectionsDecorations) {
      try { r = await call('GET', `/relationships/dash/connections?decorationId=${deco}&count=${count}&q=search&sortType=RECENTLY_ADDED&start=${start}`); break; } catch (e) { if (STOPPERS.includes(e.code)) throw e; last = e; }
    }
    if (!r) throw last || new LiError('bad_query', 'Connections could not be read.');
    const idx = index(r.json);
    const items = [];
    for (const c of (r.json.included || []).filter((e) => /Connection$/.test(e.$type || '') || /fsd_connection/.test(e.entityUrn || ''))) {
      const ref = c.connectedMember || c['*connectedMember'] || c['*connectedMemberResolutionResult'] || '';
      const profile = idx.get(ref) || {};
      const profileId = idOf(ref) || idOf(profile.entityUrn);
      if (!profileId) continue;
      items.push({ profileId, publicId: profile.publicIdentifier || null, firstName: profile.firstName || '', lastName: profile.lastName || '', headline: profile.headline || '', connectedAt: c.createdAt || null });
    }
    return { ok: true, result: { items, start }, summary: items.length + (start ? ' connections read from ' + start : ' recent connections read') };
  }

  // ---- Messaging ----------------------------------------------------------

  function senderOf(m) {
    const s = m && (m.sender || m['*sender']);
    return idOf(typeof s === 'string' ? s : (s && (s.hostIdentityUrn || s.entityUrn || JSON.stringify(s))));
  }

  /** The newest conversations: [{urn, group, participants[], last: {sender, text, at}}]. */
  async function listConversations(mailbox) {
    const json = await graphql('/voyagerMessagingGraphQL/graphql', IDS.conversations, { arg: 'urn:li:fsd_profile:' + mailbox, accept: 'application/graphql' });
    const out = [];
    walk(json, (k, v) => {
      if (v && typeof v === 'object' && !Array.isArray(v) && typeof v.entityUrn === 'string' && v.entityUrn.startsWith('urn:li:msg_conversation:') && !out.some((c) => c.urn === v.entityUrn)) {
        const participants = new Set();
        walk(v.conversationParticipants || v['*conversationParticipants'] || [], (kk, vv) => { if (kk === 'hostIdentityUrn' && idOf(vv)) participants.add(idOf(vv)); });
        if (!participants.size) { for (const m of JSON.stringify(v.conversationParticipants || '').matchAll(/fsd_profile:([A-Za-z0-9_-]{10,})/g)) participants.add(m[1]); }
        participants.delete(mailbox);
        const last = (v.messages && v.messages.elements && v.messages.elements[0]) || null;
        out.push({
          urn: v.entityUrn,
          group: !!v.groupChat,
          participants: Array.from(participants),
          lastAt: v.lastActivityAt || (last && last.deliveredAt) || 0,
          last: last ? { sender: senderOf(last), text: textOf(last.body), at: last.deliveredAt || 0 } : null,
        });
      }
    });
    return out;
  }

  /** The messages of one conversation, newest first: [{sender, text, at}]. */
  async function conversationMessages(conversationUrn) {
    const json = await graphql('/voyagerMessagingGraphQL/graphql', IDS.messages, { arg: conversationUrn, accept: 'application/graphql' });
    const out = [];
    walk(json, (k, v) => {
      if (v && typeof v === 'object' && !Array.isArray(v) && v.body !== undefined && v.deliveredAt && (v.sender || v['*sender'])) {
        out.push({ sender: senderOf(v), text: textOf(v.body), at: v.deliveredAt });
      }
    });
    return out.sort((a, b) => b.at - a.at);
  }

  /** Their newest message after a moment, null when there is none, undefined when it could not be told. */
  async function replySince(mailbox, conversationUrn, profileId, sinceMs) {
    try {
      if (conversationUrn) {
        const msgs = await conversationMessages(conversationUrn);
        const theirs = msgs.find((m) => m.sender && m.sender !== mailbox && m.at > sinceMs);
        return theirs || null;
      }
      const conv = (await listConversations(mailbox)).find((c) => !c.group && c.participants.includes(profileId));
      if (!conv) return null;
      await pause(800, 2000);
      const msgs = await conversationMessages(conv.urn);
      return msgs.find((m) => m.sender && m.sender !== mailbox && m.at > sinceMs) || null;
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
      return undefined;
    }
  }

  async function message(task) {
    const p = task.payload;
    const mailbox = await me(task);
    if (p.onlyIfNoReplySince) {
      const since = Date.parse(p.onlyIfNoReplySince) || 0;
      const reply = await replySince(mailbox, p.conversationUrn, p.profileId, since);
      if (reply === undefined) throw new LiError('reply_check_failed', 'Could not check the conversation for a reply, so the follow-up was not sent.');
      if (reply) return { ok: true, result: { skipped: 'replied', replyText: reply.text, replyAt: reply.at, conversationUrn: p.conversationUrn }, summary: 'they had replied; no follow-up' };
      await pause(1000, 2500);
    }
    if (p.kind === 'comment') {
      // Comment messages go only to 1st-degree connections.
      const rel = await relationship(p.profileId);
      if (!rel || rel.state !== 'connected') throw new LiError('not_connected', 'Not a 1st-degree connection, so no message was sent.');
      await pause(1000, 2500);
    } else if (p.kind === 'flow') {
      // A flow's message (1.8.0): only to a 1st-degree connection. When LinkedIn does not say, it is
      // tried (LinkedIn itself refuses a message to anyone else: not_connected below).
      const rel = await relationship(p.profileId);
      if (rel && rel.state !== 'connected') throw new LiError('not_connected', 'Not a 1st-degree connection, so no message was sent.');
      await pause(1000, 2500);
    }
    const msg = { body: { attributes: [], text: String(p.text || '') }, renderContentUnions: [], originToken: crypto.randomUUID() };
    const body = { message: msg, mailboxUrn: 'urn:li:fsd_profile:' + mailbox, trackingId: randomTrackingId(), dedupeByClientGeneratedToken: false };
    if (p.conversationUrn) msg.conversationUrn = p.conversationUrn; else body.hostRecipientUrns = ['urn:li:fsd_profile:' + p.profileId];
    let r;
    try {
      r = await call('POST', MESSAGE_PATH, { body, accept: 'application/json', write: true });
    } catch (e) {
      if ((e.status === 403 || e.status === 422) && !STOPPERS.includes(e.code)) throw new LiError('not_connected', 'LinkedIn would not deliver the message (not a 1st-degree connection?).', e.status);
      throw e;
    }
    const conversationUrn = (r.json.value && r.json.value.conversationUrn) || findFirst(r.json, 'conversationUrn') || p.conversationUrn || null;
    return { ok: true, result: { conversationUrn }, summary: 'message sent to ' + (p.name || p.profileId) };
  }

  async function checkReplies(task) {
    const mailbox = await me(task);
    const people = task.payload.people || [];
    const convs = await listConversations(mailbox);
    const items = [];
    let deep = 0;
    for (const person of people) {
      const since = Date.parse(person.since) || 0;
      const conv = convs.find((c) => c.urn === person.conversationUrn) || convs.find((c) => !c.group && c.participants.includes(person.profileId));
      let reply = null;
      if (conv && conv.last && conv.last.sender && conv.last.sender !== mailbox && conv.last.at > since) {
        reply = conv.last;
      } else if ((conv && conv.lastAt > since) || (!conv && person.conversationUrn)) {
        // Something happened (or the conversation is older than the list): look inside, a few per check.
        if (deep < 8) {
          deep++;
          await pause(900, 2200);
          reply = await replySince(mailbox, (conv && conv.urn) || person.conversationUrn, person.profileId, since) || null;
        }
      }
      const item = { prospectId: person.prospectId, conversationUrn: (conv && conv.urn) || person.conversationUrn || null, replied: !!reply, text: reply ? reply.text : null, at: reply ? reply.at : null };
      // 1.8.0, a flow's check (all): every message they wrote since, oldest first, so the AI reads all of it.
      if (reply && task.payload.all && item.conversationUrn && deep < 12) {
        deep++;
        try {
          await pause(700, 1800);
          const theirs = (await conversationMessages(item.conversationUrn)).filter((m) => m.sender && m.sender !== mailbox && m.at > since && m.text);
          if (theirs.length) {
            item.texts = theirs.slice(0, 8).reverse().map((m) => m.text);
            item.at = Math.max(item.at || 0, theirs[0].at);
          }
        } catch (e) {
          if (STOPPERS.includes(e.code)) throw e;
        }
      }
      items.push(item);
    }
    return { ok: true, result: { items }, summary: items.filter((i) => i.replied).length + ' replies found' };
  }

  async function withdraw(task) {
    const p = task.payload;
    const rel = await relationship(p.profileId);
    if (!rel) throw new LiError('withdraw_failed', 'Could not read the connect request.');
    if (rel.state === 'connected') throw new LiError('already_connected', 'They accepted.');
    if (rel.state !== 'pending_sent') throw new LiError('not_found', 'No pending connect request.');
    const inv = rel.invitation || {};
    const id = inv.invitationId || String(inv.entityUrn || '').split(':').pop();
    await pause(1500, 3500);
    await call('POST', '/relationships/invitations?action=closeInvitations', {
      body: { inviteActionType: 'ACTOR_WITHDRAW', inviteActionData: [{ entityUrn: 'urn:li:fs_relInvitation:' + id, genericInvitation: false, genericInvitationType: 'CONNECTION' }] },
      write: true,
    });
    await pause(2000, 4000);
    const after = await relationship(p.profileId);
    if (after && after.state === 'pending_sent') throw new LiError('withdraw_failed', 'LinkedIn kept the request pending.');
    return { ok: true, result: {}, summary: 'request to ' + (p.name || p.profileId) + ' withdrawn' };
  }

  // ---- My feed -------------------------------------------------------------

  /**
   * Recent posts by my 1st-degree connections, read from my home feed (opened
   * by background.js in our pinned tab): the page itself, scrolled a few
   * times like a person would. Only original posts by a person I am connected
   * with; no ads, company pages, reposts or "X likes this" items.
   */
  async function readFeed(task) {
    const p = task.payload || {};
    const sinceMs = Date.now() - (p.lookbackDays || 7) * 86400000;
    const max = Math.min(10, p.max || 6);
    // The page may still be switching to the feed: give it a few seconds.
    for (let i = 0; i < 20 && !/^\/feed(\/|$)/.test(location.pathname); i++) await sleep(500);
    if (!/^\/feed(\/|$)/.test(location.pathname)) throw new LiError('feed_unreadable', 'The feed page did not open (the LinkedIn tab showed ' + location.pathname + ').');
    const updates = () => Array.from(document.querySelectorAll('[data-urn^="urn:li:activity:"], [data-id^="urn:li:activity:"]'));
    for (let i = 0; i < 30 && !updates().length; i++) await sleep(500);
    if (!updates().length) throw new LiError('feed_unreadable', 'No posts could be read from the feed. The extension may need an update.');
    for (let i = 0; i < Math.min(8, p.scrolls || 4); i++) {
      window.scrollBy(0, Math.round(window.innerHeight * (1.5 + Math.random())));
      await pause(1800, 3800);
    }

    const found = [];
    const seen = new Set();
    for (const el of updates()) {
      const urn = (String(el.getAttribute('data-urn') || el.getAttribute('data-id') || '').match(/urn:li:activity:\d+/) || [])[0];
      if (!urn || seen.has(urn)) continue;
      seen.add(urn);
      // "X likes this", "X reposted this", "Suggested", "Promoted": not an original post by a connection.
      if (el.querySelector('.update-components-header, .feed-shared-header')) continue;
      const actor = el.querySelector('.update-components-actor, .feed-shared-actor') || el;
      const link = actor.querySelector('a[href*="/in/"]');
      if (!link) continue; // a company page or an ad
      const actorText = (actor.innerText || '').split('\n').map((x) => x.trim()).filter(Boolean);
      if (actorText.some((x) => /^Promoted$/i.test(x))) continue;
      if (!actorText.some((x) => /(^|[•·\s])1st\b/.test(x))) continue; // only my connections
      const href = link.getAttribute('href') || '';
      const mini = decodeURIComponent((href.match(/miniProfileUrn=([^&]+)/) || [])[1] || '');
      const vanity = vanityOf(href);
      const nameEl = actor.querySelector('.update-components-actor__title span[aria-hidden="true"], .update-components-actor__name span[aria-hidden="true"], .feed-shared-actor__name');
      const name = ((nameEl && nameEl.textContent) || actorText[0] || '').trim();
      const descEl = actor.querySelector('.update-components-actor__description, .feed-shared-actor__description');
      const headline = ((descEl && descEl.innerText) || '').split('\n')[0].trim();
      const textEl = el.querySelector('.update-components-text, .feed-shared-update-v2__description, .feed-shared-inline-show-more-text, .feed-shared-text');
      const text = ((textEl && textEl.innerText) || '').replace(/…\s*(see )?more\s*$/i, '').trim();
      const postedAt = activityTime(urn);
      if (!name || text.length < 40 || (postedAt && postedAt < sinceMs)) continue;
      found.push({ activityUrn: urn, text, postedAt, url: 'https://www.linkedin.com/feed/update/' + urn + '/', authorName: name, authorHeadline: headline,
        publicId: vanity && !/^ACoAA/.test(vanity) ? vanity : null, profileId: idOf(mini) || (vanity && /^ACoAA/.test(vanity) ? vanity : null), distance: '1st' });
    }

    // One post per person, newest first; the member id looked up when the page did not show it.
    const items = [];
    const people = new Set();
    for (const f of found.sort((a, b) => (b.postedAt || 0) - (a.postedAt || 0))) {
      if (items.length >= max) break;
      const who = f.profileId || f.publicId;
      if (!who || people.has(who)) continue;
      people.add(who);
      if (!f.profileId && f.publicId) {
        try {
          const profile = await profileByVanity(f.publicId);
          if (profile) f.profileId = profile.profileId;
        } catch (e) {
          if (STOPPERS.includes(e.code)) throw e;
        }
        await pause(1200, 3000);
      }
      if (f.profileId) items.push(f);
    }
    return { ok: true, result: { items, seen: seen.size }, summary: items.length + ' posts by connections (of ' + seen.size + ' in the feed)' };
  }

  // ---- Posts and comments -------------------------------------------------

  function postsFrom(json, sinceMs) {
    const idx = index(json);
    const out = [];
    const seen = new Set();
    for (const e of json.included || []) {
      if (!/feed\.(render\.)?Update(V2)?$/.test(e.$type || '') && !/feed\.Update$/.test(e.$type || '')) continue;
      const activity = (String((e.updateMetadata && e.updateMetadata.urn) || e.entityUrn || '').match(/urn:li:activity:\d+/) || [])[0];
      if (!activity || seen.has(activity)) continue;
      const text = textOf(e.commentary && e.commentary.text) || textOf(e.commentary);
      if (!text && (e.resharedUpdate || e['*resharedUpdate'])) continue; // a plain repost of someone else's post
      const postedAt = activityTime(activity);
      if (sinceMs && postedAt && postedAt < sinceMs) continue;
      seen.add(activity);
      const sdRef = e['*socialDetail'] || '';
      const sd = idx.get(sdRef) || {};
      const counts = idx.get(sd['*totalSocialActivityCounts']) || sd.totalSocialActivityCounts || {};
      const thread = String(sd.urn || (e.metadata && e.metadata.shareUrn) || (e.updateMetadata && e.updateMetadata.shareUrn) || '');
      out.push({
        activityUrn: activity,
        shareUrn: /urn:li:share:/.test(thread) ? thread : ((e.metadata && e.metadata.shareUrn) || null),
        ugcPostUrn: /urn:li:ugcPost:/.test(thread) ? thread : null,
        socialDetailUrn: /fsd_socialDetail/.test(sdRef) ? sdRef : null,
        text,
        postedAt,
        url: 'https://www.linkedin.com/feed/update/' + activity + '/',
        reactions: counts.numLikes || 0,
        comments: counts.numComments || 0,
        reposts: counts.numShares || 0,
      });
    }
    return out;
  }

  /** A member's recent posts (mine, or a target customer's). */
  async function profilePosts(profileId, vanity, count, sinceMs) {
    try {
      const json = await graphql('/graphql', IDS.profileUpdates, { webMetadata: true, variables: `(count:${count},start:0,profileUrn:${enc('urn:li:fsd_profile:' + profileId)})` });
      return postsFrom(json, sinceMs);
    } catch (e) {
      if (STOPPERS.includes(e.code) || !vanity) throw e;
      const r = await call('GET', `/feed/updates?q=memberShareFeed&profileId=${encodeURIComponent(vanity)}&moduleKey=member-share&start=0&count=${count}`);
      return postsFrom(r.json, sinceMs);
    }
  }

  async function syncPosts(task) {
    const mailbox = await me(task);
    const since = Date.now() - (task.payload.lookbackDays || 14) * 86400000;
    const items = await profilePosts(mailbox, task.payload.mePublicId, Math.min(50, task.payload.count || 20), since);
    return { ok: true, result: { items }, summary: items.length + ' recent posts read' };
  }

  async function fetchProfilePosts(task) {
    const p = task.payload;
    const since = Date.now() - (p.lookbackDays || 7) * 86400000;
    const items = await profilePosts(p.profileId, p.publicId, Math.min(20, p.count || 10), since);
    return { ok: true, result: { items }, summary: items.length + ' recent posts by ' + (p.name || 'a prospect') };
  }

  /**
   * The threads a comment on this post can go on, best first. Most posts are a
   * "ugcPost" (or "share") behind the activity id shown in the feed, and
   * LinkedIn refuses a comment on the activity id itself ("Couldn't comment on
   * this post"). The post's own page names it: fsd_socialDetail:(activity,ugcPost).
   */
  async function threadsFor(activityUrn, known) {
    const out = [];
    const add = (u) => { if (u && /^urn:li:(ugcPost|share|activity|groupPost):[\w-]+$/.test(u) && !out.includes(u)) out.push(u); };
    add(known);
    if (!known) {
      const id = String(activityUrn).split(':').pop();
      try {
        const res = await fetch('/feed/update/' + activityUrn + '/', { credentials: 'include' });
        const page = (await res.text()).replace(/%3A/gi, ':').replace(/%28/gi, '(').replace(/%29/gi, ')').replace(/%2C/gi, ',');
        const m = page.match(new RegExp('socialDetail:\\(urn:li:activity:' + id + ',(urn:li:(?:ugcPost|share):\\d+)'))
          || page.match(new RegExp('urn:li:activity:' + id + '[^]{0,400}?(urn:li:(?:ugcPost|share):\\d+)'));
        if (m) add(m[1]);
      } catch (e) { /* the activity id is still tried */ }
    }
    add(activityUrn);
    return out;
  }

  /**
   * The way LinkedIn's own comment box posts (learned by observe.js from the
   * admin's own comment): its address, headers and body, with this comment's
   * words, post id and fresh one-time ids put in.
   */
  function fromLearned(learned, threadUrn, text) {
    const body = JSON.parse(learned.body, (k, v) => {
      if (v === '{{TEXT}}') return text;
      if (v === '{{THREAD}}') return threadUrn;
      const m = typeof v === 'string' && v.match(/^\{\{RANDOM:(uuid|\d+)\}\}$/);
      if (m) return m[1] === 'uuid' ? crypto.randomUUID() : randomTrackingId().repeat(4).slice(0, Math.max(8, Math.min(64, Number(m[1]))));
      return v;
    });
    return { path: learned.path, body, headers: learned.headers || {} };
  }

  /** What LinkedIn said, in a few words: its message and codes. */
  function refusalText(e) {
    if (!e) return 'no answer';
    const b = e.body || {};
    const codes = [e.status, b.serviceErrorCode && 'code ' + b.serviceErrorCode, b.code].filter(Boolean).join(', ');
    return e.message + (codes ? ' [' + codes + ']' : '');
  }

  /** A post id LinkedIn names in its refusal ("actual threadUrn: urn:li:groupPost:...") that was not tried yet. */
  function threadFromRefusal(e, tried) {
    const said = String((e && e.message) || '') + ' ' + JSON.stringify((e && e.body) || {});
    for (const u of said.match(/urn:li:(?:groupPost|ugcPost|share|activity):[\w-]+/g) || []) {
      if (!tried.includes(u)) return u;
    }
    return null;
  }

  // ---- Commenting the way a person does: LinkedIn's own comment box ----

  const visible = (el) => !!el && el.isConnected && !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
  const labelOf = (el) => [el.getAttribute('aria-label'), el.getAttribute('aria-placeholder'), el.getAttribute('data-placeholder'), el.getAttribute('placeholder'), el.textContent]
    .filter(Boolean).join(' ').replace(/\s+/g, ' ').trim();

  /** The post on its own page (the open tab shows /feed/update/<activity>/). */
  function postBox(activityUrn) {
    const id = String(activityUrn).split(':').pop();
    return document.querySelector('[data-urn="' + activityUrn + '"], [data-id="' + activityUrn + '"], [data-urn*="' + id + '"], [data-id*="' + id + '"]') || document.querySelector('main') || document.body;
  }

  /** LinkedIn's comment editor for the post, when it is on screen. */
  function commentEditor(scope) {
    const all = Array.from((scope || document).querySelectorAll('[contenteditable="true"], textarea')).filter(visible);
    return all.find((el) => el.closest('.comments-comment-box, .comments-comment-texteditor, form[class*="comment"]'))
      || all.find((el) => /comment/i.test(labelOf(el)) && !/repl(y|ies)/i.test(labelOf(el)))
      || null;
  }

  /** The "Comment" button under the post (opens the editor). */
  function commentButton(scope) {
    return Array.from((scope || document).querySelectorAll('button, [role="button"]')).filter(visible)
      .find((b) => /^comment$/i.test((b.getAttribute('aria-label') || b.textContent || '').replace(/\s+/g, ' ').trim()) || /comment-button/i.test(b.className || '')) || null;
  }

  /** The editor's own "Post" / "Comment" button, once LinkedIn enables it. */
  function submitButton(editor) {
    let node = editor;
    for (let up = 0; up < 8 && node; up++, node = node.parentElement) {
      const found = Array.from(node.querySelectorAll('button')).filter(visible).find((b) => !b.disabled && b.getAttribute('aria-disabled') !== 'true'
        && (/submit-button/i.test(b.className || '') || b.type === 'submit' || /^(post|comment)$/i.test((b.textContent || b.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim())));
      if (found) return found;
    }
    return null;
  }

  /** Puts the words in the editor the way typing does, so LinkedIn's page sees them. */
  function typeInto(editor, text) {
    editor.focus();
    if (editor.tagName === 'TEXTAREA') {
      // Typed as the keyboard would (LinkedIn's box then turns its Send button on); otherwise set, and
      // announced past a shadow root's edge (composed) to whatever listens on LinkedIn's page.
      let typed = false;
      try { editor.select(); typed = document.execCommand('insertText', false, text) && editor.value === text; } catch (e) { typed = false; }
      if (!typed) {
        const set = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set;
        set.call(editor, text);
        editor.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertText', data: text }));
        editor.dispatchEvent(new Event('change', { bubbles: true, composed: true }));
      }
      return;
    }
    const range = document.createRange();
    range.selectNodeContents(editor);
    range.collapse(false);
    const sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
    if (!document.execCommand('insertText', false, text)) {
      editor.textContent = text;
      editor.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertText', data: text }));
    }
  }

  /**
   * The comment typed into LinkedIn's own comment box on the post's page and
   * posted with its own button: LinkedIn's page then sends it its own way, to
   * the right thread. observe.js reports LinkedIn's answer to it. Throws
   * no_comment_box when there is no box to type in (nothing was sent then).
   */
  async function commentViaPage(p, text) {
    const id = String(p.activityUrn).split(':').pop();
    if (location.pathname.indexOf(id) === -1) throw new LiError('no_comment_box', 'The post page is not open.');
    let scope = null;
    let editor = null;
    for (let i = 0; i < 20 && !editor; i++) {
      scope = postBox(p.activityUrn);
      editor = commentEditor(scope) || commentEditor(document);
      if (!editor) {
        const open = commentButton(scope) || commentButton(document);
        if (open && i % 4 === 0) open.click();
        await sleep(600);
      }
    }
    if (!editor) throw new LiError('no_comment_box', 'LinkedIn\u2019s comment box was not found on the post page.');
    editor.scrollIntoView({ block: 'center' });
    await pause(800, 1800);
    typeInto(editor, text);
    await pause(1200, 2600);
    let button = null;
    for (let i = 0; i < 12 && !button; i++) { button = submitButton(editor); if (!button) await sleep(500); }
    if (!button) throw new LiError('no_comment_box', 'LinkedIn\u2019s Post button did not turn on after typing.');

    // LinkedIn's answer to its own request, as observe.js saw it; else the comment showing on the page.
    const answer = await new Promise((resolve) => {
      const done = (v) => { clearTimeout(timer); window.removeEventListener('message', on); resolve(v); };
      const on = (e) => {
        const d = e.data;
        if (e.source === window && d && d.__axisLearn === 2 && d.seen && d.seen.typed && /^(POST|PUT)$/.test(d.seen.method || '')) done(d.seen);
      };
      const timer = setTimeout(() => done(null), 20000);
      window.addEventListener('message', on);
      button.click();
    });
    if (answer && answer.status >= 200 && answer.status < 300) return { via: 'page', status: answer.status };
    if (answer) {
      throw new LiError('cannot_comment', 'LinkedIn refused the comment even from its own comment box (' + answer.status + '). It may not accept these words: change the comment, then press Comment now.', answer.status);
    }
    const snippet = text.split('\n')[0].slice(0, 40);
    for (let i = 0; i < 10; i++) {
      const shown = Array.from(document.querySelectorAll('article, .comments-comment-item, [class*="comment"]')).some((el) => (el.textContent || '').indexOf(snippet) !== -1 && !el.querySelector('[contenteditable="true"]'));
      if (shown) return { via: 'page', status: 0 };
      await sleep(800);
    }
    throw new LiError('write_unknown', 'Post was pressed in LinkedIn\u2019s own comment box, but it was not clear whether LinkedIn took the comment. Check the post.');
  }

  /** A comment on a target customer's post (and a like first, when asked). */
  async function commentPost(task) {
    const p = task.payload;
    if (!/^urn:li:activity:\d+$/.test(String(p.activityUrn || ''))) throw new LiError('not_found', 'The post id is not usable.');
    const text = String(p.text || '');
    const threads = await threadsFor(p.activityUrn, p.threadUrn);
    let liked = false;
    if (p.like) {
      for (const t of threads) { if (await react(t)) { liked = true; break; } }
      await pause(3000, 8000);
    }
    // 1.5.0: first as a person does it, in LinkedIn's own comment box on the post's page (the tab
    // shows it). Only when there is no box to type in (nothing sent) do the request-based ways follow.
    try {
      const page = await commentViaPage(p, text);
      return { ok: true, result: { commentUrn: null, liked, via: 'page' }, summary: 'commented on ' + (p.authorName || 'a prospect') + '\'s post (in LinkedIn\'s comment box' + (page.status ? ', ' + page.status : '') + ')' };
    } catch (e) {
      if (e.code !== 'no_comment_box') throw e;
      await pause(1000, 2500);
    }
    // First the way LinkedIn's own comment box does it (when the extension has seen one), on the
    // kind of post id that box used; then the extension's own way, on each id the post has.
    const learned = task.learned && typeof task.learned.body === 'string' ? task.learned : null;
    const attempts = [];
    if (learned) {
      const kind = learned.threadKind;
      threads.filter((t) => t.split(':')[2] === kind).concat(threads.filter((t) => t.split(':')[2] !== kind)).forEach((t) => attempts.push({ how: 'learned', thread: t }));
    }
    threads.forEach((t) => attempts.push({ how: 'plain', thread: t }));
    const tried = [];
    let r = null;
    let used = null;
    let refused = null;
    for (let i = 0; i < attempts.length && tried.length < 6; i++) {
      const a = attempts[i];
      try {
        if (a.how === 'learned') {
          const req = fromLearned(learned, a.thread, text);
          // LinkedIn's page may answer its own requests with something other than JSON: a 2xx is enough
          r = await call('POST', req.path, { body: req.body, headers: req.headers, write: true, root: !!learned.root, anyBody: true });
          // a page answer that is not JSON can still carry a refusal
          if (r.text && /couldn.?t (post|comment)|something went wrong|"error(Code|Message)?"\s*:/i.test(r.text)) {
            r = null;
            throw new LiError('http_400', 'LinkedIn answered with an error inside its page answer', 400);
          }
        } else {
          const body = { commentary: { text, attributesV2: [], $type: 'com.linkedin.voyager.dash.common.text.TextViewModel' }, threadUrn: a.thread };
          r = await call('POST', COMMENT_PATH, { body, write: true });
        }
        used = a;
        break;
      } catch (e) {
        // Only a clear refusal is tried on the next post id: anything else may have gone through, and is never repeated.
        if (STOPPERS.includes(e.code) || ![400, 403, 422].includes(e.status)) throw e;
        refused = e;
        tried.push(a.thread.replace('urn:li:', '') + (a.how === 'learned' ? ' (LinkedIn\'s way)' : ''));
        // LinkedIn may name the post id it wants (group posts): that one next, both ways.
        const named = threadFromRefusal(e, threads);
        if (named) {
          threads.push(named);
          attempts.splice(i + 1, 0, ...(learned ? [{ how: 'learned', thread: named }] : []), { how: 'plain', thread: named });
        }
        await pause(1500, 3500);
      }
    }
    if (!r) {
      throw new LiError('cannot_comment', 'LinkedIn would not take a comment on this post (' + refusalText(refused) + '; tried ' + tried.join(', ') + ').'
        + (learned ? '' : ' Reload your LinkedIn tab and post one comment by hand: the extension learns from it how LinkedIn sends comments (LinkedIn > Engage shows what it saw), then try again.'), refused ? refused.status : 0);
    }
    const raw = String((r.json.data && r.json.data.entityUrn) || findFirst(r.json, 'entityUrn') || r.headers.get('x-restli-id') || '');
    // LinkedIn names the new comment "urn:li:fsd_normComment:urn:li:fsd_comment:(id,post)" (or the older "urn:li:comment:(post,id)")
    const found = raw.match(/urn:li:(?:fsd_)?comment:\([^)]*\)/);
    return { ok: true, result: { commentUrn: found ? shortComment(found[0]) : (raw || null), liked }, summary: 'commented on ' + (p.authorName || 'a prospect') + '\'s post' + (used && used.how === 'learned' ? ' (LinkedIn\'s way)' : '') };
  }

  function commentFrom(e, idx) {
    const urn = shortComment(e.urn || e.entityUrn);
    if (!/^urn:li:comment:\(/.test(urn)) return null;
    const commenter = e.commenter || e.commenterForDashConversion || {};
    const ref = (commenter.actor && commenter.actor['*profileUrn']) || commenter['*profileUrn'] || commenter.commenterProfileId || commenter.urn || '';
    let profileId = idOf(ref) || (/^ACoAA/.test(String(ref)) ? String(ref) : null);
    if (!profileId) { const m = JSON.stringify(commenter).match(/fsd_profile:([A-Za-z0-9_-]{10,})/); profileId = m ? m[1] : null; }
    const degree = (JSON.stringify(commenter.supplementaryActorInfo || commenter.subtitle || '').match(/\b(1st|2nd|3rd)\b/) || [])[1] || null;
    return {
      commentUrn: urn,
      parentUrn: e.parentCommentUrn ? shortComment(e.parentCommentUrn) : null,
      authorProfileId: profileId,
      authorPublicId: vanityOf(commenter.navigationUrl),
      authorName: textOf(commenter.title) || textOf(commenter.name),
      authorHeadline: textOf(commenter.subtitle) || textOf(commenter.description),
      authorDistance: degree,
      text: textOf(e.commentary) || textOf(e.commentV2) || textOf(e.comment && e.comment.values && e.comment.values[0]),
      createdAt: e.createdAt || e.createdTime || null,
      socialDetail: idx.get(e['*socialDetail']) || null,
    };
  }

  async function fetchComments(task) {
    const p = task.payload;
    const mailbox = await me(task);
    const count = Math.min(50, p.count || 50);
    const sd = p.socialDetailUrn || `urn:li:fsd_socialDetail:(${p.activityUrn},${p.activityUrn},urn:li:highlightedReply:-)`;
    let json = null;
    let items = [];
    try {
      json = await graphql('/graphql', IDS.comments, { webMetadata: true, variables: `(count:${count},numReplies:1,socialDetailUrn:${enc(sd)},sortOrder:REVERSE_CHRONOLOGICAL,start:0)` });
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
    }
    if (json) {
      const idx = index(json);
      const tops = [];
      walk(json.data, (k, v) => { if (k === '*elements' && Array.isArray(v) && v.some((x) => /fsd_comment/.test(String(x)))) tops.push(...v); });
      const top = (tops.length ? tops.map((r) => idx.get(r)) : (json.included || []).filter((e) => /social\.Comment$/.test(e.$type || ''))).filter(Boolean);
      const seen = new Set();
      for (const e of top) {
        const c = commentFrom(e, idx);
        if (!c || seen.has(c.commentUrn)) continue;
        seen.add(c.commentUrn);
        // Its replies (as many as LinkedIn sent with it): mark whether I answered, and keep the others' replies too.
        const replyRefs = (c.socialDetail && c.socialDetail.comments && (c.socialDetail.comments['*elements'] || c.socialDetail.comments.elements)) || [];
        let repliedByMe = false;
        for (const rr of replyRefs) {
          const re = typeof rr === 'string' ? idx.get(rr) : rr;
          const r = re && commentFrom(re, idx);
          if (!r || seen.has(r.commentUrn)) continue;
          seen.add(r.commentUrn);
          if (r.authorProfileId === mailbox) { repliedByMe = true; continue; }
          items.push(Object.assign(r, { parentUrn: c.commentUrn, isMine: false, socialDetail: undefined }));
        }
        items.push(Object.assign(c, { isMine: c.authorProfileId === mailbox, repliedByMe, socialDetail: undefined }));
      }
    } else {
      // The older REST list: replies come in the same list with their parent's urn.
      const r = await call('GET', `/feed/comments?count=${count}&q=comments&sortOrder=REVERSE_CHRONOLOGICAL&start=0&updateId=${encodeURIComponent(p.activityUrn)}`);
      const idx = index(r.json);
      const all = (r.json.included || []).filter((e) => /feed\.Comment$/.test(e.$type || '')).map((e) => commentFrom(e, idx)).filter(Boolean);
      const mine = new Set(all.filter((c) => c.authorProfileId === mailbox && c.parentUrn).map((c) => c.parentUrn));
      items = all.filter((c) => c.authorProfileId !== mailbox).map((c) => Object.assign(c, { isMine: false, repliedByMe: mine.has(c.commentUrn), socialDetail: undefined }));
    }
    return { ok: true, result: { items }, summary: items.length + ' comments read' };
  }

  /** A Like. strict (a flow's like_post): an answer lost on the way (write_unknown) is passed on, never tried again. */
  async function react(threadUrn, strict) {
    for (const id of IDS.reactionCreate) {
      try {
        await call('POST', `/graphql?action=execute&queryId=${id}`, { body: { variables: { entity: { reactionType: 'LIKE' }, threadUrn }, queryId: id, includeWebMetadata: true }, write: true });
        return true;
      } catch (e) {
        if (STOPPERS.includes(e.code) || (strict && e.code === 'write_unknown')) throw e;
      }
    }
    return false;
  }

  async function replyComment(task) {
    const p = task.payload;
    let liked = false;
    if (p.like) {
      liked = await react(shortComment(p.commentUrn));
      await pause(2000, 5000);
    }
    const body = {
      commentary: { text: String(p.text || ''), attributesV2: [], $type: 'com.linkedin.voyager.dash.common.text.TextViewModel' },
      // A reply to a reply goes under the same top-level comment (LinkedIn threads one level deep).
      threadUrn: shortComment(p.parentUrn || p.commentUrn),
    };
    const r = await call('POST', COMMENT_PATH, { body, write: true });
    const raw = String((r.json.data && r.json.data.entityUrn) || findFirst(r.json, 'entityUrn') || r.headers.get('x-restli-id') || '');
    const found = raw.match(/urn:li:(?:fsd_)?comment:\([^)]*\)/);
    const replyUrn = found ? shortComment(found[0]) : (raw || null);
    return { ok: true, result: { replyUrn, liked }, summary: 'replied to ' + (p.authorName || 'a comment') };
  }

  // ---- A connect request from the person's profile page (the second way) ----
  // background.js opens their profile in the extension's own tab when LinkedIn answered its
  // request with "too many requests"; LinkedIn's own Connect button is pressed there.

  // LinkedIn's newer pages draw its older boxes (the invite box among them) inside a shadow root
  // (#interop-outlet), or a frame of its own, where document.querySelectorAll does not reach.
  // Everything the second way looks for is looked for there too.
  const closedRoot = (typeof chrome !== 'undefined' && chrome.dom && chrome.dom.openOrClosedShadowRoot) ? chrome.dom.openOrClosedShadowRoot : null;
  function rootsIn(start) {
    const out = [];
    const walk = (root, depth) => {
      out.push(root);
      if (depth > 4) return;
      const all = root.querySelectorAll('*');
      for (let i = 0; i < all.length; i++) {
        const el = all[i];
        let inner = el.shadowRoot || null;
        if (!inner && closedRoot && (el.id === 'interop-outlet' || el.tagName.indexOf('-') !== -1 || /shadow/i.test(el.getAttribute('data-testid') || ''))) {
          try { inner = closedRoot(el) || null; } catch (e) { inner = null; }
        }
        if (inner) { walk(inner, depth + 1); continue; }
        if (el.tagName === 'IFRAME' && visible(el)) {
          let doc = null;
          try { doc = el.contentDocument; } catch (e) { doc = null; }
          if (doc && doc.documentElement) walk(doc, depth + 1);
        }
      }
    };
    walk(start || document, 0);
    return out;
  }
  const deepAll = (selector, start) => rootsIn(start).flatMap((r) => Array.from(r.querySelectorAll(selector)));

  const ariaOf = (el) => String(el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim();
  const wordsOf = (el) => String((el && (el.innerText || el.textContent)) || '').replace(/\s+/g, ' ').trim();
  const clickables = (scope) => deepAll('button, a, [role="button"], [role="menuitem"]', scope || document).filter(visible);
  const says = (el, re) => re.test(ariaOf(el)) || re.test(wordsOf(el));
  const isConnect = (el) => /^invite .+ to connect$/i.test(ariaOf(el)) || /^connect$/i.test(wordsOf(el));
  const isPending = (el) => /^pending\b|withdraw invitation/i.test(ariaOf(el)) || /^pending$/i.test(wordsOf(el));
  const isAccept = (el) => /^accept\b/i.test(ariaOf(el)) || /^accept$/i.test(wordsOf(el));
  const isFollow = (el) => /^follow\b/i.test(ariaOf(el)) || /^\+?\s*follow$/i.test(wordsOf(el));
  const isMore = (el) => /^more actions?$/i.test(ariaOf(el)) || (el.tagName === 'BUTTON' && /^more$/i.test(wordsOf(el)));
  const isMessage = (el) => /^message$/i.test(wordsOf(el));
  const enabled = (b) => (b && !b.disabled && b.getAttribute('aria-disabled') !== 'true' ? b : null);
  const LIMIT_WORDS = /weekly (invitation )?limit|invitation limit|reached the (weekly )?limit|too many invitations|no more invitations/i;
  const FAILED_WORDS = /not sent|unable to send|couldn.t send|could not send|try again later|something went wrong/i;
  const SENT_WORDS = /invitation\b.{0,80}\bsent\b|\bsent\b.{0,40}\binvitation|request sent/i;

  /** The person's own card at the top of their profile: their name and LinkedIn's buttons for them (not "People also viewed"). */
  function profileCard(name) {
    const first = String(name || '').trim().split(/\s+/)[0].toLowerCase();
    const named = (h) => first.length > 1 && wordsOf(h).toLowerCase().indexOf(first) !== -1;
    const h1s = Array.from(document.querySelectorAll('main h1, h1')).filter(visible);
    const head = h1s.find(named) || h1s[0] || Array.from(document.querySelectorAll('main h2')).filter(visible).find(named);
    if (!head) return null;
    for (let node = head.parentElement, up = 0; node && up < 14; node = node.parentElement, up++) {
      if (clickables(node).some((b) => isConnect(b) || isPending(b) || isAccept(b) || isFollow(b) || isMore(b) || isMessage(b))) return node;
      if (node.tagName === 'MAIN' || node === document.body) break;
    }
    return null;
  }

  /** The dialog on top (LinkedIn's invite box, its limit notice...), not the chat windows. */
  const DIALOGS = '[role="dialog"], [role="alertdialog"], .artdeco-modal, dialog[open]';
  function topDialog() {
    const all = deepAll(DIALOGS).filter(visible)
      .filter((d) => !d.closest('#msg-overlay, [class*="msg-overlay"]') && wordsOf(d) !== '');
    return all.length ? all[all.length - 1] : null;
  }
  /** LinkedIn's invite box, when it is the dialog on top. */
  const inviteBox = () => { const d = topDialog(); return d && /note|invitation|connect/i.test(wordsOf(d)) ? d : null; };

  /** A short account of what the page shows, for the message when the second way cannot go on. */
  function whatShows(box) {
    const label = (b) => (ariaOf(b) || wordsOf(b)).slice(0, 30) + (b.disabled || b.getAttribute('aria-disabled') === 'true' ? ' (greyed out)' : '');
    if (box) {
      const head = wordsOf(box.querySelector('h1, h2, h3, header') || box).slice(0, 50);
      const buttons = clickables(box).map(label).filter((t) => t.trim() !== '').slice(0, 6);
      return 'its box says "' + head + '"' + (buttons.length ? ', buttons: ' + buttons.join(', ') : ', no buttons');
    }
    const found = rootsIn().length - 1;
    const boxes = deepAll(DIALOGS).length;
    return 'no box seen (' + boxes + ' hidden, ' + found + ' shadow root' + (found === 1 ? '' : 's') + '/frames, ' + location.pathname.slice(0, 40) + ')';
  }

  /** The menu LinkedIn opened under a "More" button. */
  function menuOf(trigger) {
    const id = trigger.getAttribute('aria-controls');
    const home = trigger.getRootNode();
    const byId = id ? ((home && home.getElementById && home.getElementById(id)) || document.getElementById(id)) : null;
    if (byId && visible(byId)) return byId;
    const dd = trigger.closest('.artdeco-dropdown, [class*="dropdown"]');
    const content = dd ? dd.querySelector('.artdeco-dropdown__content, [role="menu"]') : null;
    if (content && visible(content)) return content;
    const menus = deepAll('[role="menu"]').filter(visible);
    return menus.length ? menus[menus.length - 1] : null;
  }

  const toastWords = () => deepAll('[role="alert"], .artdeco-toast-item, [data-test-artdeco-toast-item-type]').filter(visible).map(wordsOf).join(' ');
  const escape = () => (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true }));
  function dismiss(box) {
    const b = box ? clickables(box).find((el) => /^(dismiss|close)\b/i.test(ariaOf(el)) || /^(got it|cancel|close|no thanks|not now)$/i.test(wordsOf(el))) : null;
    if (b) b.click(); else escape();
  }
  const pendingOn = (card) => !!card && (clickables(card).some(isPending) || /(^|\s)pending(\s|$)/i.test(wordsOf(card)));

  async function invitePage(task) {
    const p = task.payload || {};
    const who = p.name || 'them';
    // When LinkedIn's box asks for a note, it is always "Send without a note" here (2026-12-02, the
    // admin's call: "when asking for a note, it should not send a note"); the task's note is left out.
    const sent = (how) => ({ ok: true, result: { invitationId: null, via: 'page', withoutNote: true },
      summary: 'request sent to ' + who + ' from their profile page, without a note' + (how ? ' (' + how + ')' : '') });

    // LinkedIn's invite box may already be open (its page moved on to it): carry on in it.
    let box = inviteBox();
    let card = null;
    if (!box) {
      for (let i = 0; i < 25 && !card && !box; i++) {
        box = inviteBox();
        if (box) break;
        if (/this page doesn.t exist|page not found|profile (is )?(not available|unavailable)/i.test(document.title + ' ' + wordsOf(document.querySelector('main') || document.body).slice(0, 600))) {
          throw new LiError('not_found', 'Their profile page says it does not exist.');
        }
        card = profileCard(p.name);
        if (!card) await sleep(600);
      }
    }
    if (!box) {
      if (!card) throw new LiError('page_unusable', 'their name and LinkedIn’s buttons did not show on it (' + location.pathname.slice(0, 60) + ')');
      await pause(900, 2200);
      const own = clickables(card);
      if (own.some(isPending)) throw new LiError('already_invited', 'Their profile shows a connect request already pending.');
      if (own.some(isAccept)) throw new LiError('cannot_invite', 'They already sent you a connect request; accept it on LinkedIn.');
      let connect = own.find(isConnect) || null;
      if (!connect) {
        const more = own.find(isMore);
        if (more) {
          more.click();
          await pause(900, 1700);
          const menu = menuOf(more);
          const items = clickables(menu || document);
          const first = String(p.name || '').trim().split(/\s+/)[0].toLowerCase();
          if (menu && items.some((el) => says(el, /remove (your )?connection/i))) { escape(); throw new LiError('already_connected', 'Their profile shows them as a connection.'); }
          if (menu && items.some(isPending)) { escape(); throw new LiError('already_invited', 'Their profile shows a connect request already pending.'); }
          // without the menu found, only an item that names them (never someone under "People also viewed")
          connect = items.find((el) => isConnect(el) && (menu || (first.length > 1 && ariaOf(el).toLowerCase().indexOf(first) !== -1))) || null;
        }
      }
      if (!connect) {
        escape();
        if (/(^|\W)1st(\W|$)/.test(wordsOf(card))) throw new LiError('already_connected', 'Their profile shows them as a 1st-degree connection.');
        if (own.some(isFollow)) throw new LiError('cannot_invite', 'Their profile offers only Follow: LinkedIn shows no Connect button for them.');
        throw new LiError('page_unusable', 'no Connect button was found on it');
      }
      connect.scrollIntoView({ block: 'center' });
      await pause(700, 1500);
      connect.click();
      for (let i = 0; i < 20 && !box; i++) {
        await sleep(500);
        box = topDialog();
        if (!box && (pendingOn(profileCard(p.name)) || SENT_WORDS.test(toastWords()))) return sent('LinkedIn sent it straight away');
      }
      if (!box) {
        const said = toastWords();
        if (LIMIT_WORDS.test(said)) throw new LiError('invite_limit', 'LinkedIn’s connect-request limit is reached.');
        if (FAILED_WORDS.test(said)) throw new LiError('rate_limited', 'LinkedIn’s own Connect button was refused too: "' + said.slice(0, 120) + '"');
        throw new LiError('page_unusable', 'LinkedIn’s invite box did not open after Connect was pressed: ' + whatShows(null));
      }
    }

    // LinkedIn's invite box.
    await pause(800, 1800);
    const inBox = wordsOf(box);
    if (LIMIT_WORDS.test(inBox)) { dismiss(box); throw new LiError('invite_limit', 'LinkedIn’s connect-request limit is reached.'); }
    if (box.querySelector('input[type="email"]') || /enter (their|the|an) email|email address to connect|verify (that )?(this member|you know)/i.test(inBox)) {
      dismiss(box);
      throw new LiError('cannot_invite', 'LinkedIn asks for their email address before a connect request.');
    }
    if (/how do you know/i.test(inBox)) { dismiss(box); throw new LiError('cannot_invite', 'LinkedIn asks how you know them before a connect request.'); }
    const button = (re) => clickables(box).find((b) => says(b, re)) || null;
    // "Send without a note"; never "Add a note"
    const send = enabled(button(/^send without (a )?note$/i)) || enabled(button(/^send( now| invitation)?$/i));
    if (!send) { const shows = whatShows(box); dismiss(box); throw new LiError('page_unusable', 'the Send button in LinkedIn’s invite box could not be pressed: ' + shows); }
    const opened = box;
    send.click();

    // LinkedIn's answer: its box closes and the profile shows Pending, or a notice says why not.
    for (let i = 0; i < 24; i++) {
      await sleep(500);
      const d = topDialog();
      const said = (d && d !== opened ? wordsOf(d) : '') + ' ' + toastWords();
      if (LIMIT_WORDS.test(said)) { if (d) dismiss(d); throw new LiError('invite_limit', 'LinkedIn’s connect-request limit is reached.'); }
      if (FAILED_WORDS.test(said)) { if (d) dismiss(d); throw new LiError('rate_limited', 'LinkedIn’s own Connect button was refused too: "' + said.trim().slice(0, 120) + '"'); }
      if (SENT_WORDS.test(said)) return sent();
      if (d !== opened && pendingOn(card || profileCard(p.name))) return sent();
    }
    throw new LiError('write_unknown', 'Send was pressed in LinkedIn’s invite box on their profile, but it was not clear whether LinkedIn took it. Check their profile.');
  }

  // ---- Replies under my comments on others' posts (Engage) ----------------
  // DS AXIS looks at each post the admin commented on again for a week. engage_replies reads the
  // replies under the admin's comment: LinkedIn's comments API first (from any LinkedIn tab);
  // when that cannot be read, or does not show the comment, background.js opens the post's page
  // and the page itself is read. engage_reply likes one reply and answers it in LinkedIn's own
  // reply box on the post's page, as a person does.

  const squash = (s) => String(s || '').replace(/\s+/g, ' ').trim();
  /** Letters and digits only, lower case: how two copies of the same words are compared. */
  const lettersOf = (s) => String(s || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
  const sameComment = (a, b) => !!a && !!b && shortComment(a) === shortComment(b);
  /** Whether words start by naming someone (LinkedIn tags the person a reply answers at its start). */
  function addressedTo(text, name) {
    const words = lettersOf(text).slice(0, 60);
    const full = lettersOf(name);
    const first = lettersOf(String(name || '').trim().split(/\s+/)[0]);
    return !!words && ((full.length > 2 && words.startsWith(full)) || (first.length > 2 && words.startsWith(first)));
  }

  function replyItem(c, mailbox) {
    return { commentUrn: c.commentUrn, authorProfileId: c.authorProfileId, authorPublicId: c.authorPublicId, authorName: c.authorName,
      authorHeadline: c.authorHeadline, text: c.text, createdAt: c.createdAt, isMine: !!mailbox && c.authorProfileId === mailbox };
  }

  /** My comment (by its id, else by its words) in a comments answer, with the replies LinkedIn sent under it. */
  function myThreadIn(json, mailbox, p) {
    const want = lettersOf(p.myText).slice(0, 40);
    const idx = index(json);
    for (const e of (json.included || []).filter((x) => /social\.Comment$/.test(x.$type || ''))) {
      const c = commentFrom(e, idx);
      if (!c || c.authorProfileId !== mailbox) continue;
      if (!(p.myCommentUrn && sameComment(c.commentUrn, p.myCommentUrn)) && !(want.length >= 6 && lettersOf(c.text).indexOf(want) !== -1)) continue;
      const sd = c.socialDetail || {};
      const refs = (sd.comments && (sd.comments['*elements'] || sd.comments.elements)) || [];
      const replies = refs.map((r) => (typeof r === 'string' ? idx.get(r) : r)).filter(Boolean).map((x) => commentFrom(x, idx))
        .filter((x) => x && x.commentUrn !== c.commentUrn);
      const counts = idx.get(sd['*totalSocialActivityCounts']) || sd.totalSocialActivityCounts || {};
      return { mine: c, replies, total: Number(counts.numComments) || 0, sd: sd.entityUrn || sd.urn || e['*socialDetail'] || null };
    }
    return null;
  }

  /** My comment and the replies under it, through LinkedIn's comments API; null when the API could not be read. */
  async function repliesFromApi(p, mailbox) {
    const threads = await threadsFor(p.activityUrn, p.threadUrn);
    let read = false;
    for (const t of threads) {
      const sd = 'urn:li:fsd_socialDetail:(' + p.activityUrn + ',' + t + ',urn:li:highlightedReply:-)';
      let json = null;
      try {
        json = await graphql('/graphql', IDS.comments, { webMetadata: true, variables: `(count:50,numReplies:10,socialDetailUrn:${enc(sd)},sortOrder:REVERSE_CHRONOLOGICAL,start:0)` });
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
        continue;
      }
      read = true;
      const got = myThreadIn(json, mailbox, p);
      if (!got) { await pause(800, 2000); continue; }
      // More replies than LinkedIn sent with the comment: the comment's own list of replies.
      if (got.total > got.replies.length && got.sd) {
        try {
          await pause(800, 2000);
          const more = await graphql('/graphql', IDS.comments, { webMetadata: true, variables: `(count:30,numReplies:0,socialDetailUrn:${enc(got.sd)},sortOrder:REVERSE_CHRONOLOGICAL,start:0)` });
          const idx = index(more);
          for (const e of (more.included || []).filter((x) => /social\.Comment$/.test(x.$type || ''))) {
            const c = commentFrom(e, idx);
            if (c && c.commentUrn !== got.mine.commentUrn && !got.replies.some((r) => r.commentUrn === c.commentUrn)) got.replies.push(c);
          }
        } catch (e) {
          if (STOPPERS.includes(e.code)) throw e;
        }
        // still short of what LinkedIn counts: its page shows them all
        if (got.total > got.replies.length) throw new LiError('api_unreadable', 'LinkedIn’s API sent ' + got.replies.length + ' of the ' + got.total + ' replies');
      }
      got.replies.sort((a, b) => (Number(a.createdAt) || 0) - (Number(b.createdAt) || 0));
      return { found: true, commentUrn: got.mine.commentUrn, items: got.replies.map((c) => replyItem(c, mailbox)) };
    }
    return read ? { found: false } : null;
  }

  // -- the post's page --

  const mainArea = () => document.querySelector('main') || document.body;
  /** A comment's own "Reply" button (never the one that posts from LinkedIn's reply box). */
  function isReplyAction(b) {
    const a = ariaOf(b);
    if (!(/^reply to\b/i.test(a) || /^reply$/i.test(a) || (!a && /^reply$/i.test(wordsOf(b))))) return false;
    if (/submit/i.test(String(b.className || '')) || b.getAttribute('type') === 'submit' || b.closest('form')) return false;
    for (let n = b.parentElement, up = 0; n && up < 3; n = n.parentElement, up++) {
      if (n.querySelector('[contenteditable="true"], textarea')) return false;
    }
    return true;
  }
  const replyActions = () => clickables(mainArea()).filter(isReplyAction);
  const leftOf = (el) => el.getBoundingClientRect().left;
  const follows = (a, b) => !!(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);

  /** The comment a Reply button belongs to: the largest part of the page around it with no other comment's Reply button. */
  function unitOf(btn, actions) {
    let best = btn.parentElement || btn;
    for (let node = btn.parentElement, up = 0; node && up < 14; node = node.parentElement, up++) {
      if (node.tagName === 'MAIN' || node === document.body) break;
      if (actions.some((b) => b !== btn && node.contains(b))) break;
      best = node;
    }
    return best;
  }

  /** LinkedIn's id of a comment, from its data-id (classic pages), when the page carries one. */
  function urnIn(el) {
    for (const x of [el].concat(Array.from(el.querySelectorAll('[data-id*="comment"], [data-urn*="comment"]')))) {
      const v = String(x.getAttribute('data-id') || x.getAttribute('data-urn') || '');
      const m = v.match(/urn:li:(?:fsd_)?comment:\(.+?\)\)?/);
      if (m && /comment/.test(v)) { const s = shortComment(m[0].replace(/\)\)$/, ')')); if (/^urn:li:comment:\(/.test(s)) return s; }
    }
    return null;
  }

  /** "2h", "3d", "1w", "2mo", "1yr": when that was, in ms. */
  function agoOf(word) {
    const m = String(word || '').replace(/[•·]/g, '').trim().match(/^(\d+)\s*(s|sec|m|min|h|hr|d|w|mo|y|yr)s?\.?$/i);
    if (!m) return null;
    const per = { s: 1e3, sec: 1e3, m: 6e4, min: 6e4, h: 36e5, hr: 36e5, d: 864e5, w: 6048e5, mo: 2592e6, y: 31536e6, yr: 31536e6 }[m[2].toLowerCase()];
    return Date.now() - Number(m[1]) * per;
  }
  const JUNK_LINE = /^(like|reply|repl(y|ies)|\d+\s+repl(y|ies)|\d+\s+reactions?|\d+|[•·|]|author|edited|\(edited\)|see translation|see more|…\s*more|more|load (previous|more) repl(y|ies)|open options|view .+ profile|[•·]?\s*(1st|2nd|3rd\+?)|follow|following|premium|verified|top (voice|commenter)s?|like\s*[•·|]\s*reply)$/i;

  /** Who wrote a comment on the page and what (a reply under mine). */
  function readUnit(btn, unit, p, mailbox) {
    const aria = ariaOf(btn);
    let name = squash((aria.match(/^reply to (.+?)['’]s? comment\b/i) || aria.match(/^reply to (.+?)$/i) || [])[1] || '');
    const links = Array.from(unit.querySelectorAll('a[href*="/in/"]'));
    const link = links.find((x) => squash(x.innerText || x.textContent)) || links[0] || null;
    const vanity = link ? vanityOf(link.getAttribute('href')) : null;
    if (!name && link) name = squash(String(link.innerText || link.textContent || '').split('\n')[0]);
    const textEl = unit.querySelector('.comments-comment-item__main-content, .comments-comment-item-content-body, .comments-comment-entity__content .update-components-text, [class*="comment-item__main-content"], [class*="comment-item-content-body"]');
    const headEl = unit.querySelector('.comments-comment-meta__description-subtitle, .comments-post-meta__headline, [class*="description-subtitle"]');
    let text = textEl ? String(textEl.innerText || textEl.textContent || '').trim() : '';
    let headline = headEl ? squash(headEl.innerText || headEl.textContent) : '';
    let at = null;
    const lines = String(unit.innerText || unit.textContent || '').split('\n').map(squash).filter(Boolean);
    const rest = [];
    for (const l of lines) {
      const when = agoOf(l);
      if (when) { at = at || when; continue; }
      if (name && (l === name || l.startsWith(name + ' ') && l.length < name.length + 12)) continue;
      if (JUNK_LINE.test(l) || (headline && l === headline)) continue;
      rest.push(l);
    }
    if (!text) {
      // the line after the name is their headline, when more than one is left
      if (!headline && rest.length > 1) headline = rest.shift();
      text = rest.join('\n');
    }
    const mine = (vanity && p.mePublicId && vanity.toLowerCase() === String(p.mePublicId).toLowerCase()) || (vanity && vanity === mailbox)
      || (!!name && !!p.myName && squash(name).toLowerCase() === squash(p.myName).toLowerCase());
    return { commentUrn: urnIn(unit), authorProfileId: vanity && /^ACoAA/.test(vanity) ? vanity : null, authorPublicId: vanity && !/^ACoAA/.test(vanity) ? vanity : null,
      authorName: name || null, authorHeadline: headline || null, text: String(text || '').slice(0, 3000), createdAt: at, isMine: !!mine };
  }

  /** The element whose words hold the start of my comment, else null. */
  function elementWithWords(want) {
    if (want.length < 6) return null;
    const head = want.slice(0, 12);
    const walker = document.createTreeWalker(mainArea(), NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      if (lettersOf(node.nodeValue).indexOf(head) === -1 || (node.parentElement && node.parentElement.closest('[contenteditable="true"], textarea'))) continue;
      for (let el = node.parentElement, up = 0; el && up < 8; el = el.parentElement, up++) {
        if (lettersOf(el.textContent).indexOf(want) !== -1) return el;
      }
    }
    return null;
  }

  /** My comment's own Reply button: the comment with my comment's id, else the first Reply button after my words. */
  function myCommentButton(p, actions) {
    if (p.myCommentUrn) {
      const short = shortComment(p.myCommentUrn);
      const box = Array.from(document.querySelectorAll('[data-id*="comment"], [data-urn*="comment"]'))
        .find((x) => shortComment(x.getAttribute('data-id') || x.getAttribute('data-urn')) === short);
      const own = box ? actions.find((b) => box.contains(b)) : null;
      if (own) return own;
    }
    const el = elementWithWords(lettersOf(p.myText).slice(0, 40));
    if (!el) return null;
    return actions.find((b) => el.contains(b) || follows(el, b)) || null;
  }

  /** The Reply buttons of the replies under mine: after it, and further right (replies are indented), until the next comment. */
  function threadAfter(mineBtn, actions) {
    const base = leftOf(mineBtn);
    const out = [];
    for (const b of actions.slice(actions.indexOf(mineBtn) + 1)) {
      if (leftOf(b) > base + 8) out.push(b); else break;
    }
    return out;
  }

  /** "Load previous replies" and the like under my comment, pressed until all show (a few rounds at most). */
  async function openReplies(p) {
    for (let round = 0; round < 4; round++) {
      const actions = replyActions();
      const mine = myCommentButton(p, actions);
      if (!mine) return;
      const base = leftOf(mine);
      const next = actions.slice(actions.indexOf(mine) + 1).find((b) => leftOf(b) <= base + 8) || null;
      const more = clickables(mainArea()).filter((b) => !isReplyAction(b) && says(b, /^(load|see|show|view)\b.{0,30}\brepl(y|ies)\b|^\d+\s+repl(y|ies)$/i)
        && follows(mine, b) && (!next || follows(b, next)));
      if (!more.length) return;
      more[0].click();
      await pause(1500, 3000);
    }
  }

  async function onPostPage(p) {
    const id = String(p.activityUrn).split(':').pop();
    for (let i = 0; i < 20 && location.pathname.indexOf(id) === -1; i++) await sleep(500);
    if (location.pathname.indexOf(id) === -1) throw new LiError('replies_unreadable', 'The post page did not open (the tab showed ' + location.pathname.slice(0, 60) + ').');
  }

  /** My comment on the post page (more comments loaded when it is not in sight yet); null when it is not there. */
  async function findMyComment(p) {
    for (let i = 0; i < 24 && !replyActions().length; i++) {
      if (/this (post|content) (cannot be displayed|isn.t available|is no longer available)|page not found/i.test(document.title + ' ' + wordsOf(mainArea()).slice(0, 500))) {
        throw new LiError('not_found', 'The post is gone from LinkedIn.');
      }
      if (i === 6) {
        // the comments may be folded away under the post: its comment count opens them
        const count = clickables(mainArea()).find((b) => says(b, /^\d[\d,.]*\s+comments?$/i));
        if (count) count.click();
      }
      await sleep(500);
    }
    let mine = myCommentButton(p, replyActions());
    for (let i = 0; i < 5 && !mine; i++) {
      const more = clickables(mainArea()).find((b) => says(b, /^(load|show|see) (more|previous) comments?$|^load more$/i));
      if (!more) break;
      more.click();
      await pause(1500, 3000);
      mine = myCommentButton(p, replyActions());
    }
    return mine;
  }

  /** The replies under my comment, read from the post's page. */
  async function repliesFromPage(p, mailbox) {
    await onPostPage(p);
    const first = await findMyComment(p);
    if (!first) return { ok: true, result: { found: false, via: 'page' }, summary: 'your comment was not found on the post page' };
    await openReplies(p);
    const actions = replyActions();
    const mine = myCommentButton(p, actions) || first;
    const items = threadAfter(mine, actions).map((b) => readUnit(b, unitOf(b, actions), p, mailbox)).filter((x) => x.text);
    const box = mine.closest('[data-id*="comment"], [data-urn*="comment"]');
    const commentUrn = box ? urnIn(box) : null;
    return { ok: true, result: { found: true, via: 'page', commentUrn, items },
      summary: items.length + ' ' + (items.length === 1 ? 'reply' : 'replies') + ' under your comment (read from the post page)' };
  }

  async function engageReplies(task) {
    const p = task.payload || {};
    const mailbox = await me(task);
    if (p.fromPage) return repliesFromPage(p, mailbox);
    let problem = null;
    try {
      const got = await repliesFromApi(p, mailbox);
      if (got && got.found) {
        return { ok: true, result: { found: true, via: 'api', commentUrn: got.commentUrn, items: got.items }, summary: got.items.length + ' ' + (got.items.length === 1 ? 'reply' : 'replies') + ' under your comment' };
      }
      problem = got ? 'your comment was not in what LinkedIn’s API sent' : 'LinkedIn’s comments API could not be read';
    } catch (e) {
      if (STOPPERS.includes(e.code)) throw e;
      problem = e.message;
    }
    // background.js reads the post's page next
    throw new LiError('api_unreadable', String(problem).slice(0, 200));
  }

  const editors = () => deepAll('[contenteditable="true"], textarea').filter(visible);

  /** The button that posts from LinkedIn's reply box: its submit button, else a Reply/Post button after the box. */
  function replySubmit(editor) {
    const usable = (b) => visible(b) && !b.disabled && b.getAttribute('aria-disabled') !== 'true' && !/^reply to\b/i.test(ariaOf(b));
    let node = editor;
    for (let up = 0; up < 8 && node; up++, node = node.parentElement) {
      const found = Array.from(node.querySelectorAll('button')).filter(usable).find((b) => /submit-button/i.test(b.className || '') || b.getAttribute('type') === 'submit');
      if (found) return found;
    }
    node = editor;
    for (let up = 0; up < 6 && node; up++, node = node.parentElement) {
      const found = Array.from(node.querySelectorAll('button')).filter(usable).find((b) => follows(editor, b) && /^(reply|post|comment)$/i.test(wordsOf(b) || ariaOf(b)));
      if (found) return found;
    }
    return null;
  }

  /** The words typed at the end of what the box already holds (LinkedIn puts the person's name there). */
  function typeAtEnd(editor, text) {
    editor.focus();
    if (editor.tagName === 'TEXTAREA') {
      const at = editor.value.length;
      editor.setSelectionRange(at, at);
      let typed = false;
      try { typed = document.execCommand('insertText', false, text); } catch (e) { typed = false; }
      if (!typed) {
        Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(editor, editor.value + text);
        editor.dispatchEvent(new InputEvent('input', { bubbles: true, composed: true, inputType: 'insertText', data: text }));
      }
      return;
    }
    typeInto(editor, text);
  }

  /** One reply under my comment: liked, then answered in LinkedIn's own reply box under it. */
  async function engageReply(task) {
    const p = task.payload || {};
    const mailbox = await me(task);
    const who = p.replyAuthor || 'them';
    await onPostPage(p);
    if (!(await findMyComment(p))) throw new LiError('reply_not_found', 'Your comment was not found on the post page.');
    await openReplies(p);
    let actions = replyActions();
    const mine = myCommentButton(p, actions);
    const thread = mine ? threadAfter(mine, actions) : [];
    // Their reply: by its id, else by who wrote it and its words.
    const want = lettersOf(p.replyText).slice(0, 30);
    let target = null;
    for (const b of thread) {
      const unit = unitOf(b, actions);
      if (p.replyUrn && urnIn(unit) === shortComment(p.replyUrn)) { target = { b, unit, info: readUnit(b, unit, p, mailbox) }; break; }
    }
    if (!target) {
      for (const b of thread) {
        const unit = unitOf(b, actions);
        const info = readUnit(b, unit, p, mailbox);
        if (!info.isMine && want.length >= 2 && lettersOf(info.text).indexOf(want) !== -1) { target = { b, unit, info }; break; }
      }
    }
    if (!target) throw new LiError('reply_not_found', 'Their reply was not found under your comment on the post page (' + thread.length + ' ' + (thread.length === 1 ? 'reply' : 'replies') + ' there).');

    // Answered on LinkedIn since (by hand): an answer of mine after theirs that names them.
    const after = thread.slice(thread.indexOf(target.b) + 1).map((b) => readUnit(b, unitOf(b, actions), p, mailbox));
    const answered = String(p.text || '').trim() && after.some((x) => x.isMine && addressedTo(x.text, target.info.authorName || who));

    let liked = false;
    if (p.like) {
      const like = clickables(target.unit).find((b) => /^(react )?like\b/i.test(ariaOf(b)) || /^like$/i.test(wordsOf(b)));
      if (like) {
        const pressed = like.getAttribute('aria-pressed') === 'true' || /unlike|remove .{0,20}reaction|reacted/i.test(ariaOf(like));
        if (!pressed) {
          like.scrollIntoView({ block: 'center' });
          await pause(700, 1500);
          like.click();
          await pause(1500, 3000);
        }
        liked = true;
      } else if (p.replyUrn) {
        liked = await react(shortComment(p.replyUrn));
        await pause(1500, 3000);
      }
    }
    if (answered) return { ok: true, result: { liked, skipped: 'answered', via: 'page' }, summary: 'you had already answered ' + who + ' on LinkedIn' + (liked ? '; liked their reply' : '') };
    const text = String(p.text || '').trim();
    if (!text) return { ok: true, result: { liked, replyUrn: null, via: 'page' }, summary: (liked ? 'liked ' : 'could not like ') + who + '’s reply' };

    // LinkedIn's reply box under their reply (with their name already in it).
    const before = new Set(editors());
    target.b.scrollIntoView({ block: 'center' });
    await pause(700, 1500);
    target.b.click();
    let editor = null;
    for (let i = 0; i < 16 && !editor; i++) {
      await sleep(500);
      const now = editors();
      const active = document.activeElement;
      editor = now.find((el) => !before.has(el)) || (active && now.includes(active) && !/^add a comment/i.test(labelOf(active)) ? active : null);
    }
    if (!editor) throw new LiError('no_reply_box', 'LinkedIn’s reply box did not open under ' + who + '’s reply.');
    editor.scrollIntoView({ block: 'center' });
    await pause(800, 1600);
    const had = String(editor.isContentEditable ? editor.innerText : editor.value || '');
    typeAtEnd(editor, (had.trim() && !/\s$/.test(had.replace(/\n$/, '')) ? ' ' : '') + text);
    await pause(1200, 2600);
    let button = null;
    for (let i = 0; i < 12 && !button; i++) { button = replySubmit(editor); if (!button) await sleep(500); }
    if (!button) throw new LiError('no_reply_box', 'LinkedIn’s Reply button did not turn on after typing.');

    // LinkedIn's answer to its own request, as observe.js saw it; else the answer showing on the page.
    const answer = await new Promise((resolve) => {
      const done = (v) => { clearTimeout(timer); window.removeEventListener('message', on); resolve(v); };
      const on = (e) => {
        const d = e.data;
        if (e.source === window && d && d.__axisLearn === 2 && d.seen && d.seen.typed && /^(POST|PUT)$/.test(d.seen.method || '')) done(d.seen);
      };
      const timer = setTimeout(() => done(null), 20000);
      window.addEventListener('message', on);
      button.click();
    });
    const sent = { ok: true, result: { liked, replyUrn: null, via: 'page' }, summary: 'answered ' + who + ' under your comment' + (liked ? ' and liked their reply' : '') };
    if (answer && answer.status >= 200 && answer.status < 300) return sent;
    if (answer) throw new LiError('cannot_comment', 'LinkedIn refused the answer even from its own reply box (' + answer.status + '). It may not accept these words: change them, then press Reply now.', answer.status);
    const mineWords = lettersOf(text).slice(0, 30);
    for (let i = 0; i < 10; i++) {
      actions = replyActions();
      const shown = actions.some((b) => { const u = unitOf(b, actions); return lettersOf(u.textContent).indexOf(mineWords) !== -1 && !u.querySelector('[contenteditable="true"]'); });
      if (shown) return sent;
      await sleep(800);
    }
    throw new LiError('write_unknown', 'Reply was pressed in LinkedIn’s own reply box, but it was not clear whether LinkedIn took it. Check the post.');
  }

  // ---- LinkedIn flows (1.8.0): view a profile, follow, like a post; my own counts ----
  // view_profile and follow run on the person's profile page, which background.js opens in the
  // extension's own tab (and closes afterwards). like_post uses LinkedIn's own reaction call (as a
  // comment's Like does). read_my_stats asks LinkedIn's API first, then reads my own profile page.

  const pageGone = () => /this page doesn.t exist|page not found|profile (is )?(not available|unavailable)/i
    .test(document.title + ' ' + wordsOf(document.querySelector('main') || document.body).slice(0, 600));
  const isFollowing = (el) => /^(following|unfollow)\b/i.test(ariaOf(el)) || /^(✓\s*)?following$/i.test(wordsOf(el));

  /** The tab shows a profile page (a security check or the sign-in page is said as such). */
  function onTheirPage() {
    if (/^\/checkpoint/.test(location.pathname)) throw new LiError('challenge', 'LinkedIn asked for a security check (the tab showed ' + location.pathname.slice(0, 60) + ').');
    if (/^\/(login|uas|authwall)/.test(location.pathname)) throw new LiError('logged_out', 'LinkedIn is signed out in this browser.');
    if (!/^\/in\//.test(location.pathname)) throw new LiError('profile_unreadable', 'Their profile page did not open (the tab showed ' + location.pathname.slice(0, 60) + ').');
  }

  /** Their card on their profile page, once LinkedIn has drawn it (null when it never shows). */
  async function theirCard(p) {
    let card = null;
    for (let i = 0; i < 25 && !card; i++) {
      if (/^\/checkpoint/.test(location.pathname)) throw new LiError('challenge', 'LinkedIn asked for a security check.');
      if (/^\/(login|uas|authwall)/.test(location.pathname)) throw new LiError('logged_out', 'LinkedIn is signed out in this browser.');
      if (pageGone()) throw new LiError('not_found', 'Their profile page says it does not exist.');
      card = profileCard(p.name);
      if (!card) await sleep(600);
    }
    return card;
  }

  async function viewProfile(task) {
    const p = task.payload || {};
    onTheirPage();
    const card = await theirCard(p);
    // A person looks for a few seconds and scrolls a little.
    await pause(2500, 6000);
    try { window.scrollBy(0, Math.round(300 + Math.random() * 500)); } catch (e) { /* a tab in the background may not scroll */ }
    await pause(2000, 5000);
    const rel = p.profileId ? await relationship(p.profileId) : null;
    const connected = rel ? rel.state === 'connected' : (!!card && /(^|\W)1st(\W|$)/.test(wordsOf(card)));
    return { ok: true, result: { connected, state: rel ? rel.state : null, card: !!card }, summary: 'viewed ' + (p.name ? p.name + '\'s' : 'their') + ' profile' };
  }

  async function followProfile(task) {
    const p = task.payload || {};
    const who = p.name || 'them';
    const already = { ok: true, result: { skipped: 'already' }, summary: 'you already follow ' + who };
    onTheirPage();
    const card = await theirCard(p);
    if (!card) throw new LiError('profile_unreadable', 'Their name and LinkedIn’s buttons did not show on their profile page (' + location.pathname.slice(0, 60) + ').');
    await pause(1500, 3500);
    const own = clickables(card);
    if (own.some(isFollowing)) return already;
    let button = own.find((b) => isFollow(b) && !isFollowing(b)) || null;
    let more = null;
    const first = String(p.name || '').trim().split(/\s+/)[0].toLowerCase();
    const inMenu = async () => {
      more.click();
      await pause(900, 1700);
      const menu = menuOf(more);
      return { menu, items: clickables(menu || document) };
    };
    if (!button) {
      more = own.find(isMore) || null;
      if (more) {
        const { menu, items } = await inMenu();
        if (menu && items.some((el) => says(el, /^unfollow\b/i))) { escape(); return already; }
        // without the menu found, only an item that names them (never someone under "People also viewed")
        button = items.find((el) => says(el, /^follow\b/i) && !isFollowing(el) && (menu || (first.length > 1 && ariaOf(el).toLowerCase().indexOf(first) !== -1))) || null;
        if (!button) escape();
      }
    }
    if (!button) throw new LiError('cannot_follow', 'LinkedIn shows no Follow button for ' + who + ' (their profile may not take followers).');
    if (!more) { button.scrollIntoView({ block: 'center' }); await pause(600, 1400); }
    button.click();
    // LinkedIn's answer: the button turns into "Following", or a notice says so (or why not).
    for (let i = 0; i < 16; i++) {
      await sleep(500);
      const said = toastWords();
      if (clickables(profileCard(p.name) || card).some(isFollowing) || /now following|you.re following|you are following/i.test(said)) {
        return { ok: true, result: {}, summary: 'followed ' + who };
      }
      if (FAILED_WORDS.test(said)) throw new LiError('cannot_follow', 'LinkedIn did not take the follow: "' + said.slice(0, 120) + '"');
    }
    // From the More menu, Follow leaves no sign on the card: the menu says "Unfollow" now.
    if (more) {
      const { menu, items } = await inMenu();
      const done = !!menu && items.some((el) => says(el, /^unfollow\b/i));
      escape();
      if (done) return { ok: true, result: {}, summary: 'followed ' + who + ' (from the More menu)' };
    }
    throw new LiError('write_unknown', 'Follow was pressed on their profile, but it was not clear whether LinkedIn took it. Check their profile.');
  }

  async function likePost(task) {
    const p = task.payload || {};
    if (!/^urn:li:activity:\d+$/.test(String(p.activityUrn || ''))) throw new LiError('not_found', 'The post id is not usable.');
    const threads = await threadsFor(p.activityUrn, p.threadUrn);
    await pause(1500, 4000);
    for (const t of threads) {
      if (await react(t, true)) return { ok: true, result: { threadUrn: t }, summary: 'liked ' + (p.authorName ? p.authorName + '\'s' : 'their') + ' post' };
    }
    throw new LiError('cannot_like', 'LinkedIn would not take a Like on this post.');
  }

  /** A count as LinkedIn writes it: "1,234", "1.2K" (about), "500+" (only a floor: null). */
  function countOf(s) {
    const m = String(s || '').replace(/\s+/g, '').match(/^([\d.,]+)([KkMm])?(\+)?$/);
    if (!m || m[3]) return null;
    const n = m[2] ? parseFloat(m[1].replace(/,/g, '')) * (/k/i.test(m[2]) ? 1000 : 1000000) : parseInt(m[1].replace(/[.,]/g, ''), 10);
    return Number.isFinite(n) ? Math.round(n) : null;
  }

  async function readMyStats(task) {
    const p = task.payload || {};
    const num = (v) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 ? Math.round(v) : null);
    const said = (r) => [r.followers !== null ? r.followers + ' followers' : '', r.connections !== null ? r.connections + ' connections' : ''].filter(Boolean).join(', ');
    if (!p.fromPage) {
      let problem = '';
      try {
        const pub = p.mePublicId || (await whoami()).publicId;
        if (!pub) throw new LiError('bad_answer', 'LinkedIn did not say your public profile name');
        const r = await call('GET', '/identity/profiles/' + encodeURIComponent(pub) + '/networkinfo');
        const out = { followers: num(findFirst(r.json, 'followersCount')), connections: num(findFirst(r.json, 'connectionsCount')), via: 'api' };
        if (out.followers !== null || out.connections !== null) return { ok: true, result: out, summary: said(out) };
        problem = 'its answer had no counts';
      } catch (e) {
        if (STOPPERS.includes(e.code)) throw e;
        problem = e.message;
      }
      throw new LiError('api_unreadable', 'LinkedIn’s API did not give the counts (' + String(problem).slice(0, 160) + ')');
    }
    // My own profile page (background.js opened it): "1,234 followers", "500+ connections".
    let text = '';
    for (let i = 0; i < 25; i++) {
      if (/^\/checkpoint/.test(location.pathname)) throw new LiError('challenge', 'LinkedIn asked for a security check.');
      if (/^\/(login|uas|authwall)/.test(location.pathname)) throw new LiError('logged_out', 'LinkedIn is signed out in this browser.');
      text = wordsOf(document.querySelector('main') || document.body);
      if (/\bfollowers?\b/i.test(text) && /\bconnections?\b/i.test(text)) break;
      await sleep(600);
    }
    const f = text.match(/([\d.,]+\s?[KkMm]?\+?)\s+followers?\b/i);
    const c = text.match(/([\d.,]+\s?[KkMm]?\+?)\s+connections?\b/i);
    const out = { followers: f ? countOf(f[1]) : null, connections: c ? countOf(c[1]) : null, via: 'page' };
    if (out.followers === null && out.connections === null) {
      throw new LiError('stats_unreadable', 'No follower or connection count was found on your profile page (' + location.pathname.slice(0, 60) + ').');
    }
    return { ok: true, result: out, summary: said(out) + ' (from your profile page)' };
  }

  // -------------------------------------------------------------------------

  const STEPS = {
    whoami: async () => { const who = await whoami(); return { ok: true, result: who, summary: [who.firstName, who.lastName].join(' ') }; },
    search,
    invite,
    invite_page: invitePage,
    check_connections: checkConnections,
    read_contacts: checkConnections,
    read_feed: readFeed,
    message,
    check_replies: checkReplies,
    withdraw,
    sync_posts: syncPosts,
    fetch_comments: fetchComments,
    reply_comment: replyComment,
    fetch_profile_posts: fetchProfilePosts,
    comment_post: commentPost,
    engage_replies: engageReplies,
    engage_reply: engageReply,
    view_profile: viewProfile,
    follow: followProfile,
    like_post: likePost,
    read_my_stats: readMyStats,
  };

  async function run(task) {
    const step = STEPS[task && task.type];
    if (!step) return { ok: false, error: { code: 'unknown_step', message: 'This version of the extension does not know "' + (task && task.type) + '". Download the latest from DS AXIS.' } };
    if (!csrf()) return { ok: false, error: { code: 'logged_out', message: 'LinkedIn is signed out in this browser.' } };
    try {
      return await step(task);
    } catch (e) {
      return { ok: false, error: { code: (e && e.code) || 'error', message: String((e && e.message) || e).slice(0, 400) } };
    }
  }

  globalThis.__axisLinkedin = { version: 16, run };
})();
