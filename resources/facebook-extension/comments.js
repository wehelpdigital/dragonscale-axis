/*
 * DS AXIS Facebook Sharer — the Comments manager's and Invite people's steps inside the Facebook
 * tab (1.19.0, 2026-12-29). Injected after facebook.js, whose helpers it uses (__axisFacebook.kit):
 * the same way of reading what Facebook shows (by its words, English and common Filipino), of
 * waiting and of pressing and typing like a person.
 *
 *  fc_list    your professional dashboard's Comments manager: the comments people left on your
 *             posts (who, the words, when, the comment's and the post's links, whether you
 *             answered), read while scrolling a little; and the page's words, which DS AXIS's AI
 *             reads when no comment could be picked out of them. Nothing is pressed.
 *  fc_thread  a comment's post (its own link): the post's words and who posted it, the comments
 *             under it (a few "View more comments" pressed), and whether you answered the comment
 *             already. Nothing is written.
 *  fc_reply   the reply you approved in DS AXIS, under its comment: the comment found by its link
 *             or its words, its Reply pressed, the words typed a few letters at a time, read over,
 *             then sent; DS AXIS is told before it is sent, so it is never sent twice. A reply that
 *             is on the page already (an earlier try that went through) is not written again.
 *             (task.via 'manager': the same from the Comments manager page itself.)
 *  fi_invite  your professional dashboard's Invite people page: Invite for a few people shown
 *             there (task.max) and Add friend for fewer (task.friends), a person's pause between
 *             each; never "Invite all"; people in task.skip are left alone.
 *
 * 1.21.0 (2027-01-01): a comment's id is its own however Facebook writes it ("1234", "987_1234" or the newer
 * links' base64 of "comment:987_1234": cidOf), so a comment drawn twice on the page (as a comment and as the
 * dashboard's row) is read once, and DS AXIS, which keeps each comment once by that id, never takes one the
 * admin left aside or answered for a new one.
 *
 * Facebook's limit messages ("You can't use this feature right now"...) answer fb_limit: DS AXIS
 * then stops the Comments manager and Invite people for days. Facebook can still restrict an
 * account that does these things; DS AXIS keeps the pace of one person (the day's plan).
 */
(() => {
  const V = 2;
  if (globalThis.__axisComments && globalThis.__axisComments.v >= V) return;
  const fb = globalThis.__axisFacebook;
  if (!fb || !fb.kit || !fb.kit.readComment) return;
  const {
    FbError, pause, randInt, waitFor, norm, key, letters, visible, ariaOf, textOf, said, says, disabled, clickables, mainEl, dialogs,
    humanPress, glide, lookAround, backToTop, gate, postMissing, isCommentArticle, notices, caretAtEnd, typeHuman, clearBox, typeInto,
    pasteInto, personOf, readComment, openComments, TIME_TEXT, SEE_MORE, deepestWith,
  } = fb.kit;

  // ---- what Facebook's buttons and notices say ----

  const REPLY = /^(reply|reply to .{1,80}|tumugon|sumagot|sagutin|mag-?reply|i-?reply)$/i;
  /** The send button of Facebook's newer comment box (by its label only: the comments' own "Reply" is never one). */
  const SEND = /^(comment|post comment|post your comment|post|send|submit|submit your comment|i-?post|ipadala|magkomento|i-?publish)$/i;
  const INVITE = /^(invite|send invite|invite to (follow|like)( (page|profile))?|imbitahan|anyayahan|i-?invite|mag-?imbita)$/i;
  const INVITED = /^(invited|invite sent|invitation sent|na-?imbitahan|naimbitahan|naanyayahan|naipadala ang (imbitasyon|paanyaya)|cancel invite|cancel invitation)$/i;
  const ADD_FRIEND = /^(add friend|add as friend|magdagdag ng kaibigan|i-?add bilang kaibigan|idagdag bilang kaibigan|mag-?add ng kaibigan)$/i;
  const SENT = /^(cancel request|cancel friend request|request sent|requested|friend request sent|kanselahin ang (request|kahilingan)|naipadala na ang (request|kahilingan))$/i;
  /** Never pressed: one press for everyone shown. */
  const EVERYONE = /\b(invite all|select all|invite everyone|imbitahan (ang )?lahat|piliin (ang )?lahat)\b/i;
  const REPLIED = /^(you replied|replied|answered|nasagot mo|sinagot mo|tinugunan mo|sumagot ka)\b/i;
  /** Facebook's badge beside the post's own author in the comments. */
  const AUTHOR = /^(author|may-?akda|awtor)$/i;
  const CONFIRM = /^(send|confirm|invite|ok|yes|ipadala|kumpirmahin|oo|imbitahan)$/i;
  const LIMIT = /(you can.t use this feature (right )?now|you.?re temporarily (blocked|restricted)|temporarily (blocked|restricted)|this feature is temporarily|we limit how often|you.?ve reached (the |your )?limit|you have reached (the |your )?limit|reached the (daily |invite )?limit|misusing this feature|you can.t (comment|reply|invite|send (more )?invit)|commenting (is )?(temporarily )?(blocked|limited|restricted)|your comment (couldn.t|could not|can.t) be posted|pansamantalang na-?(block|limitahan)|hindi mo (pa )?magagamit ang feature na ito|naabot mo na ang limitasyon)/i;
  /** A link to a post (or a reel, video, photo) rather than a person. */
  const POST_LINK = /\/(posts|permalink|videos|reel|reels|photos?|story\.php|permalink\.php|photo\.php|watch)\b|[?&](story_fbid|fbid|v)=/i;
  const BUTTON_WORDS = /^(like|reply|hide|unhide|delete|remove|more|see more|share|react|edit|report|mark as read|mark as unread|gusto|tumugon|itago|tanggalin|burahin|higit pa|tingnan pa|\d+|·)$/i;

  /** Facebook's limit message in a dialog or a notice (never the comments' own words). */
  function limitText() {
    const texts = dialogs().map(textOf).filter((t) => t.length < 900).concat(notices().map(textOf));
    const hit = texts.find((t) => LIMIT.test(t));
    return hit ? hit.slice(0, 200) : null;
  }

  function checkLimit(pressed) {
    const t = limitText();
    if (t) throw Object.assign(new FbError('fb_limit', 'Facebook said: ' + t), { pressed: !!pressed });
  }

  /** The professional dashboard draws late and may have no main column: some words to read is enough. */
  async function dashboardReady() {
    const ready = await waitFor(() => {
      gate();
      return norm(mainEl().innerText).length > 120;
    }, 20000, 500);
    if (!ready) {
      gate();
      throw new FbError('page_not_loaded', 'Facebook\'s professional dashboard did not show anything to read (is this profile in professional mode?).');
    }
    await pause(1200, 2600);
  }

  /** Facebook drew the post's page (or its "not available" page). */
  async function postReady() {
    const ready = await waitFor(() => {
      gate();
      const scope = mainEl();
      return scope.querySelector('[role="article"]') || dialogs().some((d) => d.querySelector('[role="article"]')) || postMissing() || norm(scope.innerText).length > 300;
    }, 18000, 500);
    if (!ready) {
      gate();
      throw new FbError('page_not_loaded', 'The Facebook post did not show anything to read.');
    }
    if (postMissing() && !document.querySelector('[role="article"]')) throw new FbError('post_gone', 'Facebook says the post is not available (deleted or not visible).');
    await pause(1000, 2200);
  }

  /**
   * 1.21.0: a comment's own id however Facebook writes it: "1234", "987_1234" (its post's id and its own) or the newer
   * links' base64 of "comment:987_1234" all give "1234" (as DS AXIS's FbComments::commentIdOf); null for none.
   */
  function cidOf(raw) {
    let s = String(raw == null ? '' : raw).trim();
    if (!s || s.length > 200) return null;
    if (!/^(\d{1,30}_)*\d{3,30}$/.test(s)) {
      try {
        // (url-safe letters, and a "+" the address's query read as a space)
        const b = s.replace(/[ -]/g, '+').replace(/_/g, '/');
        const m = atob(b + '==='.slice((b.length + 3) % 4)).match(/^comment:((?:\d{1,30}_)*\d{3,30})$/);
        if (!m) return null;
        s = m[1];
      } catch (e) {
        return null;
      }
    }
    return s.split('_').pop();
  }

  // ---- who is who ----

  const me = (task) => ({ key: String((task.me && task.me.key) || '').toLowerCase(), name: key((task.me && task.me.name) || '') });

  /** Your own comment or reply: your address, your exact name, or Facebook's "Author" badge on your own post. */
  function isMine(c, art, my) {
    if (my.key && c.key && String(c.key).toLowerCase() === my.key) return true;
    if (my.name && key(c.name) === my.name) return true;
    if (!art) return false;
    return Array.from(art.querySelectorAll('span, div')).some((el) => el.closest('[role="article"]') === art && el.children.length === 0 && AUTHOR.test(norm(el.textContent)));
  }

  /** The comment articles in a scope, each read (its element kept for pressing). */
  function commentArticles(scope, my) {
    const out = [];
    for (const a of scope.querySelectorAll('[role="article"]')) {
      if (!isCommentArticle(a) || !a.getClientRects().length) continue;
      const c = readComment(a);
      if (!c || (!c.text && !c.media)) continue;
      c.id = cidOf(c.id);
      c.mine = isMine(c, a, my);
      out.push({ c, art: a });
    }
    return out;
  }

  // ---- fc_list: the Comments manager ----

  const ownButton = (row, re) => clickables(row).find((el) => !disabled(el) && says(el, re)) || null;

  /** The smallest block around a Reply button that holds a person's link, without a second Reply button. */
  function rowOf(btn, root) {
    let row = null;
    for (let cur = btn.parentElement, i = 0; cur && cur !== root && i < 10; cur = cur.parentElement, i++) {
      const replies = clickables(cur).filter((el) => says(el, REPLY));
      if (replies.length > 1) break;
      if (Array.from(cur.querySelectorAll('a[href]')).some((l) => personOf(l.href) && norm(l.innerText).length > 1)) row = cur;
      if (row && norm(cur.innerText).length > 40) break;
    }
    return row;
  }

  /** A row of the Comments manager read: {id, name, key, url, text, when, link, postUrl, postText, answered, mine}. */
  function readRow(row, my) {
    const links = Array.from(row.querySelectorAll('a[href]'));
    let who = null;
    let name = '';
    for (const l of links) {
      const p = personOf(l.href);
      const t = norm(l.innerText || ariaOf(l));
      if (p && t && t.length <= 80 && !TIME_TEXT.test(t)) { who = p; name = t; break; }
    }
    if (!name) return null;
    let id = null;
    let link = null;
    let when = '';
    let postUrl = null;
    let postText = '';
    for (const l of links) {
      let u;
      try { u = new URL(l.href, location.origin); } catch (e) { continue; }
      if (!/(^|\.)facebook\.com$/i.test(u.hostname)) continue;
      const cid = u.searchParams.get('reply_comment_id') || u.searchParams.get('comment_id');
      if (cid && !link) {
        id = cidOf(cid);
        link = u.href;
        const t = norm(l.innerText || ariaOf(l));
        if (TIME_TEXT.test(t)) when = t;
      } else if (POST_LINK.test(u.pathname + u.search) && !postUrl) {
        postUrl = u.origin + u.pathname + u.search;
        const t = norm(l.innerText || ariaOf(l));
        if (t.length > 3 && !TIME_TEXT.test(t)) postText = t.slice(0, 600);
      }
    }
    const lines = String(row.innerText || '').split(/\n+/).map((s) => s.trim()).filter(Boolean);
    if (!when) when = (lines.find((l) => TIME_TEXT.test(l)) || '').slice(0, 40);
    const answered = lines.some((l) => REPLIED.test(l));
    // the comment's words: the longest block that is not the name, a time, a button, the post's title or a badge
    const skip = new Set([name, when, postText].filter(Boolean));
    const blocks = Array.from(row.querySelectorAll('div[dir="auto"], span[dir="auto"]'))
      .filter((el) => !Array.from(el.querySelectorAll('div[dir="auto"], span[dir="auto"]')).length)
      .map((el) => ({ el, t: String(el.innerText || '').trim() }))
      .filter(({ el, t }) => t && !skip.has(t) && !TIME_TEXT.test(t) && !BUTTON_WORDS.test(t) && !REPLIED.test(t) && !SEE_MORE.test(t) && !(el.closest('a[href]') && personOf(el.closest('a[href]').href)));
    blocks.sort((a, b) => b.t.length - a.t.length);
    let text = blocks.length ? blocks[0].t : '';
    if (!text) {
      text = lines.filter((l) => !skip.has(l) && !TIME_TEXT.test(l) && !BUTTON_WORDS.test(l) && !REPLIED.test(l)).sort((a, b) => b.length - a.length)[0] || '';
    }
    const media = Array.from(row.querySelectorAll('img')).some((i) => i.getBoundingClientRect().width > 60 && !(i.closest('a[href]') && POST_LINK.test(i.closest('a[href]').href)));
    if (!text && !media) return null;
    const c = { id, name: name.slice(0, 190), key: who ? who.key : null, url: who ? who.url : null, text: text.slice(0, 3000), when, link, postUrl, postText, answered, media };
    c.mine = isMine(c, null, my);
    return c;
  }

  function managerRows(my) {
    const root = mainEl();
    const out = [];
    // comments drawn like the ones under a post
    for (const { c, art } of commentArticles(root, my)) {
      const p = Array.from(art.querySelectorAll('a[href]')).map((l) => l.href).find((h) => POST_LINK.test(h));
      out.push(Object.assign(c, { postUrl: p || null }));
    }
    // the dashboard's own rows: around each Reply button
    const seen = new Set();
    for (const btn of clickables(root).filter((el) => says(el, REPLY) && !el.closest('[role="article"]'))) {
      const row = rowOf(btn, root);
      if (!row || seen.has(row)) continue;
      seen.add(row);
      const c = readRow(row, my);
      if (c) out.push(c);
    }
    return out;
  }

  async function listStep(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await dashboardReady();
    const my = me(task);
    const max = Math.max(5, Math.min(120, Number(task.max) || 60));
    const rows = new Map();
    const collect = () => {
      for (const r of managerRows(my)) {
        const k = r.id || r.link || key(r.name + ' ' + r.text);
        if (!rows.has(k)) rows.set(k, r);
      }
    };
    collect();
    const rounds = randInt(3, 6);
    for (let i = 0; i < rounds && rows.size < max; i++) {
      await glide(randInt(400, 900));
      await pause(900, 2400);
      collect();
    }
    await backToTop();
    const comments = Array.from(rows.values()).slice(0, max);
    step('Read ' + comments.length + ' comment(s) on the page');
    return { ok: true, result: { comments, words: String(mainEl().innerText || '').slice(0, 40000), url: location.href, steps } };
  }

  // ---- fc_thread: a comment's post ----

  /** Where the post is drawn: a dialog that shows it (a photo or a comment link), else the page. */
  function postScope() {
    return dialogs().reverse().find((d) => d.querySelector('[role="article"]')) || mainEl();
  }

  /** The post itself: the first top-level article that is not a comment. */
  function topPost(scope) {
    return Array.from(scope.querySelectorAll('[role="article"]')).find((a) => visible(a) && !isCommentArticle(a) && !(a.parentElement && a.parentElement.closest('[role="article"]'))) || null;
  }

  /** The post's words and who posted it (a "See more" in the post pressed first). */
  async function readPost(scope) {
    const post = topPost(scope);
    const root = post || scope;
    const more = clickables(root).find((el) => SEE_MORE.test(textOf(el)) && !(el.closest('[role="article"]') && isCommentArticle(el.closest('[role="article"]'))));
    if (more) {
      await humanPress(more);
      await pause(700, 1500);
    }
    const msg = root.querySelector('[data-ad-preview="message"], [data-ad-comet-preview="message"]');
    let text = msg ? String(msg.innerText || '').trim() : '';
    const head = root.querySelector('h2 a, h3 a, h4 a, strong a, h2 span, h3 span');
    const author = head ? norm(head.innerText).slice(0, 190) : '';
    if (!text) {
      const firstComment = Array.from(root.querySelectorAll('[role="article"]')).find(isCommentArticle);
      const parts = [];
      for (const el of root.querySelectorAll('div[dir="auto"]')) {
        if (firstComment && (firstComment.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING)) break;
        const art = el.closest('[role="article"]');
        if (art && isCommentArticle(art)) continue;
        if (el.querySelector('div[dir="auto"]')) continue;
        const t = String(el.innerText || '').trim();
        if (t && t !== author && !parts.includes(t) && !TIME_TEXT.test(t) && !SEE_MORE.test(t)) parts.push(t);
      }
      text = parts.join('\n');
    }
    return { text: text.slice(0, 6000), author, url: location.href };
  }

  /** The comment asked for: by its id, else by who wrote it and its first words. */
  function findTarget(list, task) {
    const id = cidOf(task.commentId) || String(task.commentId || '');
    if (id) {
      const hit = list.find((x) => x.c.id && (x.c.id === id || x.c.id.endsWith('_' + id) || id.endsWith('_' + x.c.id)));
      if (hit) return hit;
    }
    const want = key(task.words || '').slice(0, 80);
    const name = key(task.name || '');
    if (!want && !name) return null;
    const same = list.filter((x) => (!want || key(x.c.text).includes(want) || (want.length > 20 && want.includes(key(x.c.text).slice(0, 40)) && key(x.c.text).length > 10))
      && (!name || key(x.c.name) === name || key(x.c.name).includes(name) || name.includes(key(x.c.name))));
    return same[0] || null;
  }

  /** The comment and its replies: up from its article while no other top-level comment comes in. */
  function threadOf(art) {
    let cur = art;
    for (let i = 0; i < 8 && cur.parentElement; i++) {
      const p = cur.parentElement;
      const tops = Array.from(p.querySelectorAll('[role="article"]')).filter((a) => a !== art && isCommentArticle(a) && !/^(reply|tugon|sagot)\b/i.test(ariaOf(a)));
      if (tops.length) break;
      cur = p;
    }
    return cur;
  }

  async function threadStep(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await postReady();
    await lookAround(1, 2);
    await backToTop();
    const my = me(task);
    const scope = postScope();
    const post = await readPost(scope);
    step(post.text ? 'Read the post (' + post.text.length + ' letters)' : 'The post\'s words did not show');
    try {
      await openComments(scope, step);
    } catch (e) {
      step('Could not open more comments: ' + String((e && e.message) || e).slice(0, 100));
    }
    let list = commentArticles(scope, my);
    let target = findTarget(list, task);
    let answered = false;
    if (target) {
      const wrap = threadOf(target.art);
      try {
        await openComments(wrap, step);
      } catch (e) { /* the replies shown are enough */ }
      list = commentArticles(scope, my);
      target = findTarget(list, task) || target;
      answered = commentArticles(threadOf(target.art), my).some((x) => x.art !== target.art && x.c.mine);
      step(answered ? 'You answered this comment already' : 'Found the comment');
    } else {
      step('The comment itself was not found on the page');
    }
    const comments = list.slice(0, 40).map(({ c }) => ({ id: c.id, name: c.name, text: c.text, reply: c.reply, mine: c.mine }));
    return { ok: true, result: { post, comments, found: !!target, answered, steps } };
  }

  // ---- fc_reply ----

  const textboxes = () => Array.from(document.querySelectorAll('[contenteditable="true"][role="textbox"], [contenteditable="true"]')).filter(visible);
  const holds = (box, want) => !!box && box.isConnected && letters(box.innerText).includes(letters(want).slice(0, 60));

  /** The reply box Reply opened: the focused one, else a new one, else the nearest after the comment. */
  function replyBox(before, art) {
    const active = document.activeElement;
    const editable = active && (active.isContentEditable ? active.closest('[contenteditable="true"]') || active : null);
    if (editable && visible(editable)) return editable;
    const all = textboxes().filter((b) => !b.closest('[aria-hidden="true"]'));
    const fresh = all.filter((b) => !before.has(b));
    if (fresh.length) return fresh[0];
    const after = all.filter((b) => art.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
    return after.find((b) => /reply|tugon|sagot|sumagot|comment|komento/i.test(ariaOf(b) + ' ' + (b.getAttribute('aria-placeholder') || ''))) || null;
  }

  /** The send button beside the box (Facebook's newer comment box has one), else null: Enter sends. */
  function sendButton(box) {
    let scope = box;
    for (let i = 0; i < 5 && scope.parentElement; i++) {
      scope = scope.parentElement;
      const btn = clickables(scope).find((el) => !disabled(el) && SEND.test(ariaOf(el)) && !el.contains(box) && el.closest('[role="article"]') === box.closest('[role="article"]'));
      if (btn) return btn;
      if (scope.matches('form')) break;
    }
    return null;
  }

  function pressEnter(box) {
    const target = document.activeElement && box.contains(document.activeElement) ? document.activeElement : box;
    target.focus();
    const k = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true, composed: true };
    target.dispatchEvent(new KeyboardEvent('keydown', k));
    target.dispatchEvent(new KeyboardEvent('keypress', k));
    target.dispatchEvent(new KeyboardEvent('keyup', k));
  }

  /** Your reply on the page (its words in one of your comments, or in any comment when they are long enough). */
  function oursOnPage(want, my) {
    const w = letters(want).slice(0, 60);
    if (w.length < 6) return null;
    const hit = commentArticles(document, my).find((x) => letters(x.c.text).includes(w) && (x.c.mine || w.length >= 20));
    return hit ? hit.c : null;
  }

  async function replyStep(task, steps) {
    const step = (t) => steps.push(t);
    const want = String(task.reply || '').trim();
    if (letters(want).length < 1) throw new FbError('bad_task', 'There are no words to reply with.');
    gate();
    step('Signed in to Facebook');
    const viaManager = task.via === 'manager';
    if (viaManager) await dashboardReady();
    else await postReady();
    const my = me(task);
    // an earlier try that went through: never twice
    if (oursOnPage(want, my)) {
      step('Your reply is there already');
      return { ok: true, result: { state: 'already', steps } };
    }
    await lookAround(0, 2);
    let target = null;
    let art = null;
    if (viaManager) {
      const want2 = key(task.words || '').slice(0, 60);
      const rowsWith = clickables(mainEl()).filter((el) => says(el, REPLY)).map((b) => ({ b, row: rowOf(b, mainEl()) })).filter((x) => x.row);
      const hit = rowsWith.find((x) => (!want2 || key(x.row.innerText).includes(want2)) && (!task.name || key(x.row.innerText).includes(key(task.name))));
      if (hit) {
        target = { btn: hit.b };
        art = hit.row;
      }
    } else {
      const scope = postScope();
      let list = commentArticles(scope, my);
      let t = findTarget(list, task);
      if (!t) {
        await openComments(scope, step);
        list = commentArticles(scope, my);
        t = findTarget(list, task);
      }
      if (!t) {
        // the words anywhere on the page, up to the block with its own Reply
        const w = key(task.words || '').slice(0, 60);
        const el = w.length >= 8 ? deepestWith(scope, w) : null;
        for (let cur = el, i = 0; cur && i < 12 && !t; cur = cur.parentElement, i++) {
          const b = clickables(cur).find((x) => says(x, REPLY));
          if (b) t = { c: null, art: cur, btn: b };
        }
      }
      if (t) {
        art = t.art;
        target = { btn: t.btn || clickables(t.art).find((el) => says(el, REPLY) && el.closest('[role="article"]') === t.art) || clickables(t.art).find((el) => says(el, REPLY)) };
      }
    }
    if (!art) throw new FbError('not_found', 'The comment was not found ' + (viaManager ? 'on the Comments manager.' : 'under its post (it may be deleted, hidden or a reply Facebook folds away).'));
    if (!target.btn) throw new FbError('no_reply_box', 'The comment has no Reply button.');
    step('Found the comment');
    checkLimit(false);
    const before = new Set(textboxes());
    await humanPress(target.btn);
    step('Pressed Reply');
    const box = await waitFor(() => replyBox(before, art), 9000, 300);
    if (!box) throw new FbError('no_reply_box', 'Reply was pressed but no reply box opened.');
    await pause(500, 1200);
    caretAtEnd(box);
    await typeHuman(box, want);
    await pause(600, 1300);
    if (!holds(box, want)) {
      clearBox(box);
      await pause(300, 700);
      typeInto(box, want);
      await pause(500, 1000);
    }
    if (!holds(box, want)) {
      clearBox(box);
      await pause(300, 700);
      pasteInto(box, want);
      await pause(700, 1300);
    }
    if (!holds(box, want)) throw new FbError('type_failed', 'The words did not go into the reply box (nothing was sent).');
    step('Typed the reply');
    checkLimit(false);
    // reads it over, like a person
    await pause(1200, 3200);
    // from here on the reply may go out: never tried again
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    const btn = sendButton(box);
    if (btn) await humanPress(btn);
    else pressEnter(box);
    step(btn ? 'Pressed "' + said(btn).slice(0, 20) + '"' : 'Pressed Enter');
    const gone = () => (limitText() ? 'limit' : (!holds(box, want) ? 'left' : null));
    let out = await waitFor(gone, 10000, 500);
    if (!out) {
      // the first press did nothing (the words are still in the box): the other way, once
      if (btn) pressEnter(box);
      else {
        const b2 = sendButton(box);
        if (b2) await humanPress(b2);
      }
      out = await waitFor(gone, 8000, 500);
    }
    if (out === 'limit') checkLimit(true);
    if (!out) return { ok: false, error: { code: 'unsure', message: 'Send was pressed but the words stayed in the reply box. Look under the comment on Facebook.' }, result: { pressed: true, steps } };
    const seen = await waitFor(() => oursOnPage(want, my), 9000, 600);
    checkLimit(true);
    step(seen ? 'Your reply shows under the comment' : 'The box emptied (the reply did not show yet)');
    return { ok: true, result: { state: 'replied', seen: !!seen, replyUrl: seen && seen.link ? seen.link : null, pressed: true, steps } };
  }

  // ---- fi_invite ----

  /** The people shown with an Invite or Add friend button: {btn, kind, name, key, url, row}. */
  function inviteCandidates(skip) {
    const scopes = dialogs().filter((d) => clickables(d).some((el) => says(el, INVITE))).concat([mainEl()]);
    const out = [];
    const seen = new Set();
    for (const scope of scopes) {
      for (const btn of clickables(scope)) {
        if (disabled(btn) || EVERYONE.test(said(btn))) continue;
        const kind = says(btn, INVITE) ? 'invite' : says(btn, ADD_FRIEND) ? 'friend' : null;
        if (!kind || seen.has(btn)) continue;
        seen.add(btn);
        let row = null;
        let who = null;
        let name = '';
        for (let cur = btn.parentElement, i = 0; cur && i < 8; cur = cur.parentElement, i++) {
          const buttons = clickables(cur).filter((el) => says(el, INVITE) || says(el, ADD_FRIEND));
          if (buttons.length > 2) break;
          const link = Array.from(cur.querySelectorAll('a[href]')).find((l) => personOf(l.href) && norm(l.innerText).length > 1);
          if (link) {
            row = cur;
            who = personOf(link.href);
            name = norm(link.innerText).slice(0, 190);
            break;
          }
          const line = String(cur.innerText || '').split(/\n+/).map((s) => s.trim()).find((s) => s.length > 1 && !INVITE.test(s) && !ADD_FRIEND.test(s) && !BUTTON_WORDS.test(s));
          if (line && !row && norm(cur.innerText).length < 200) {
            row = cur;
            name = line.slice(0, 190);
          }
        }
        if (!row || !name) continue;
        const k = who ? who.key : 'n:' + key(name);
        if (skip.has(k) || skip.has(String(who && who.key))) continue;
        out.push({ btn, kind, name, key: who ? who.key : null, url: who ? who.url : null, row });
      }
    }
    return out;
  }

  async function inviteStep(task, steps) {
    const step = (t) => steps.push(t);
    gate();
    step('Signed in to Facebook');
    await dashboardReady();
    checkLimit(false);
    await lookAround(1, 2);
    await backToTop();
    const skip = new Set((Array.isArray(task.skip) ? task.skip : []).map(String));
    const maxInvites = Math.max(0, Math.min(10, Number(task.max) || 0));
    const maxFriends = Math.max(0, Math.min(3, Number(task.friends) || 0));
    const items = [];
    let invites = 0;
    let friends = 0;
    let sawAny = false;
    let told = false;
    const result = () => ({ items, nobody: !sawAny, steps });
    try {
      for (let round = 0; round < 14 && (invites < maxInvites || friends < maxFriends); round++) {
        checkLimit(told);
        const all = inviteCandidates(skip);
        if (all.length) sawAny = true;
        const pick = all.find((x) => (x.kind === 'invite' && invites < maxInvites) || (x.kind === 'friend' && friends < maxFriends));
        if (!pick) {
          if (round >= 5) break;
          await glide(randInt(300, 800));
          await pause(1200, 2800);
          continue;
        }
        skip.add(pick.key || 'n:' + key(pick.name));
        // looks at the person first
        pick.row.scrollIntoView({ block: 'center' });
        await pause(1500, 4500);
        if (!told) {
          told = true;
          try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
        }
        const had = new Set(dialogs());
        await humanPress(pick.btn);
        let state = await waitFor(() => {
          if (limitText()) return 'limit';
          if (!pick.btn.isConnected || disabled(pick.btn) || says(pick.btn, INVITED) || says(pick.btn, SENT)) return 'done';
          if (clickables(pick.row).some((el) => says(el, INVITED) || says(el, SENT))) return 'done';
          return dialogs().some((d) => !had.has(d)) ? 'asked' : null;
        }, 8000, 400);
        if (state === 'asked') {
          // Facebook asks first ("Send invite?"): its own Send / Confirm, once
          const box = dialogs().filter((d) => !had.has(d)).pop();
          const ok = box ? clickables(box).find((el) => !disabled(el) && CONFIRM.test(said(el))) : null;
          if (ok) {
            await humanPress(ok);
            state = await waitFor(() => (limitText() ? 'limit' : (!pick.btn.isConnected || disabled(pick.btn) || says(pick.btn, INVITED) || says(pick.btn, SENT) ? 'done' : null)), 8000, 400) || 'done';
          }
        }
        if (state === 'limit') {
          items.push({ key: pick.key, name: pick.name, url: pick.url, kind: pick.kind, state: 'failed' });
          checkLimit(true);
        }
        items.push({ key: pick.key, name: pick.name, url: pick.url, kind: pick.kind, state: state === 'done' ? 'done' : 'failed' });
        if (state === 'done') {
          if (pick.kind === 'invite') invites++;
          else friends++;
        }
        step((pick.kind === 'invite' ? 'Invited ' : 'Friend request to ') + pick.name + (state === 'done' ? '' : ' (not confirmed)'));
        // a person's pause before the next one
        await pause(randInt(6, 22) * 1000, randInt(23, 40) * 1000);
      }
    } catch (e) {
      if (e instanceof FbError) {
        return { ok: false, error: { code: e.code, message: String(e.message) }, result: Object.assign(result(), { pressed: told }) };
      }
      throw e;
    }
    step(invites + ' invited, ' + friends + ' friend request(s)');
    return { ok: true, result: result() };
  }

  // ---- the step ----

  const STEPS = { fc_list: listStep, fc_thread: threadStep, fc_reply: replyStep, fi_invite: inviteStep };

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

  globalThis.__axisComments = { v: V, run, LIMIT, REPLY, INVITE };
})();
