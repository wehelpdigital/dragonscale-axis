/*
 * DS AXIS Facebook Sharer — the Marketplace manager's steps inside the Facebook tab (1.12.0,
 * 2026-12-23). Injected after facebook.js, whose helpers it uses (__axisFacebook.kit): the
 * same way of reading what Facebook shows (by its words, English and common Filipino), of
 * waiting, typing and pressing like a person.
 *
 *  mp_inbox   the Marketplace inbox (Selling): each chat's address, the buyer, the item,
 *             the last line and whether it is unread (scrolls a little for more). Nothing is
 *             pressed but the "Selling" tab.
 *  mp_thread  one chat: the buyer, the item and its messages, oldest first, each the buyer's
 *             ("them") or yours ("me"), told apart by Facebook's hidden "You sent" words or
 *             else by the side the bubble is on (centred lines are Facebook's own notes).
 *  mp_send    a reply in a chat. The chat is read first: when the buyer's newest message is
 *             not the one DS AXIS answered (task.lastIn), nothing is typed and the chat is
 *             given back ("stale") so the flow answers what they wrote. Then the words, the
 *             send button (or Enter), and the message looked for in the chat.
 *  mp_list    a new item on Marketplace (marketplace/create/item): the photos (downloaded by
 *             the worker from DS AXIS, handed over in pieces), title, price, category,
 *             condition, description, where; Next; Publish (task.publish), or the form left
 *             filled in for the admin to press Publish ("review").
 *
 * 1.13.0 (2026-12-23): what is on Facebook already, brought into DS AXIS. Only reading.
 *  mp_mine    "Your listings" (marketplace/you/selling): each listing's id, title, price, what
 *             Facebook says about it (Active, Sold...) and its cover photo, scrolling for more.
 *  mp_item    one listing's own page: its words, condition, category, place and photos (a
 *             thumbnail is pressed to see each photo large, like a person looking at them).
 *  mp_inbox   with task.import: the whole inbox (more scrolling), each chat with its time
 *             ("2h", "Dec 5") for DS AXIS to keep as when its last message was.
 *
 * 1.13.1: mp_mine finds each card by its photo and price too (not only its link or its "Mark as
 *          sold" button), on the whole page; it says what the page showed and your Facebook id,
 *          and with task.source "profile" reads your Marketplace profile the same way.
 * 1.13.2: only your own listings: on Your listings a card counts only with a seller's control
 *          (Mark as sold, Edit, Boost...), an edit link or its "Listed on" / clicks line; a page
 *          Facebook opened instead (its feed) is not read; the profile gives only addresses; a
 *          listing's page says whether it is yours (mp_item: mine).
 * 1.13.3: a card is also found by its price (one per card), its photo loaded or not; a seller's
 *          control counts before it fades in, "Active · Listed on ..." counts as your own line;
 *          `seen` lists every card on the page with whether it is yours and why.
 * 1.13.4: the old price beside a lower one ("PHP21,000 PHP23,000", struck through) is no second
 *          price (1.13.3 took such a card for two and left it out); Facebook's "Tip: Renew your
 *          listing?" line is never a title; the price sent is the first one in its line; the page's
 *          words are sent too (`text`, a crossed-out price as ~~PHP23,000~~), and the AI on DS AXIS
 *          reads which listings on it are yours, so one the cards here miss still comes in.
 * 1.13.5: photos: `photos` (every listing photo on Your listings with the words right after it) so
 *          DS AXIS gives a listing the AI found its photo; a card's photo drawn in an svg or as a
 *          background counts; a card seen again once its photo loaded gets it.
 *
 * Facebook's limit messages ("You can't use this feature right now"...) answer fb_limit:
 * DS AXIS stops the Marketplace manager for 12 hours.
 */
(() => {
  const V = 6;
  if (globalThis.__axisMarketplace && globalThis.__axisMarketplace.v >= V) return;
  const fb = globalThis.__axisFacebook;
  if (!fb || !fb.kit) return;
  const {
    FbError, pause, randInt, waitFor, norm, key, letters, visible, shown, ariaOf, textOf, said, says, disabled, clickables, mainEl, dialogs,
    deepest, press, humanPress, glide, gate, notices, caretAtEnd, clearBox, putWords, setValue, fillText, filesFromWorker, fileInput, setFiles,
  } = fb.kit;

  // ---- what Facebook's words say ----

  const LIMIT = /(you can.t use this feature (right )?now|you.?re temporarily (blocked|restricted)|temporarily (blocked|restricted)|this feature is temporarily|we limit how often|you.?ve reached (the |your )?(limit|maximum)|reached the (daily )?limit|limited access to marketplace|your access to marketplace|you can.t (sell|buy|post|list|message) on marketplace|you can.t send messages|restricted from (selling|messaging|marketplace)|misusing this feature|pansamantalang na-?(block|limitahan)|hindi mo (pa )?magagamit ang feature na ito|naabot mo na ang limitasyon)/i;
  const BLOCKED = /(you can.t (reply to|message|send messages to) (this|the) (conversation|person|account)|this person (isn.t|is not) available|can.t receive messages|this account can.t receive|no longer available on messenger|hindi (ka )?(maaaring|puwedeng) (sumagot|magpadala))/i;
  const SELLING = /^(selling|nagbebenta|pagbebenta|benta|ibinebenta)$/i;
  const SEND = /^(press enter to send|send|ipadala|pindutin ang enter para ipadala|send message)$/i;
  const NEXT = /^(next|susunod|sunod)$/i;
  const PUBLISH = /^(publish|i-?publish|ilathala|post|i-?post)$/i;
  const MORE_DETAILS = /^(more details|higit pang (mga )?detalye|iba pang detalye)$/i;
  const YOU_SENT = /^(you sent|you replied|you:|ikaw ay nagpadala|nagpadala ka|ipinadala mo)\b/i;
  /** Facebook's own lines in a chat (never a message). */
  const SYSTEM = /(started this chat|sinimulan ang (chat|usapan)|view (buyer|seller)('s)? profile|tingnan ang profile|you can now (message|chat)|marked (this|the) (item|listing) as|minarkahan|rate (the )?(buyer|seller)|i-?rate ang|sent a photo|nagpadala ng (larawan|litrato)|this message was (removed|unsent)|unsent a message|binawi|is typing|nagta-?type|^seen|^nakita|^delivered|^sent$|^naipadala$|^active now$|^aktibo ngayon$)/i;
  const TIME_LINE = /^(\d+\s?(s|m|min|mins|h|hr|hrs|d|w|wk|y|yr|mo)s?|just now|now|ngayon|ngayon lang|yesterday|kahapon|\d{1,2}:\d{2}\s?(am|pm|n\.?u\.?|n\.?h\.?)?|(mon|tue|wed|thu|fri|sat|sun)[a-z]*|(lun|mar|miy|huw|biy|sab|lin)[a-z]*|(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2}(,\s*\d{4})?)$/i;
  const DAY_LINE = /^(today|yesterday|ngayong araw|kahapon|(mon|tue|wed|thu|fri|sat|sun)[a-z]*|(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2}(,\s*\d{4})?)(\s+(at|nang|ng)\s+\d{1,2}:\d{2}\s?(am|pm)?)?$|^\d{1,2}:\d{2}\s?(am|pm)?$/i;
  const THREAD = /\/(?:messages\/(?:e2ee\/)?t|marketplace\/t)\/([A-Za-z0-9._-]+)/;
  const ITEM = /\/marketplace\/item\/(\d+)/;
  /** A listing's id in its links: its page, or "Edit listing" / a seller tool with ?listing_id= (1.13.0). */
  const ITEM_ANY = /\/marketplace\/item\/(\d{5,20})|[?&](?:listing_id|listingID|product_id)=(\d{5,20})/;
  const PRICE = /^(₱|php|p|\$)\s?\d[\d,.]*\s?(k|m)?$|^\d[\d,.]*\s?(₱|php)$|^(free|libre|walang bayad)$/i;
  const MINE_STATUS = /^(active|available|unavailable|sold|sold out|pending|out of stock|in stock|draft|expired|renew(ed)?|hidden|declined|rejected|not approved|under review|in review|being reviewed|pending review|removed|scheduled|naibenta|nabenta|aktibo|available pa|ibinebenta|nakabinbin|ubos na)$/i;
  const SOLD_BTN = /^(mark as sold|mark sold|mark out of stock|mark as out of stock|markahan (bilang )?(na )?(naibenta|nabenta)|markahang naibenta)$/i;
  const AVAIL_BTN = /^(mark as available|mark as in stock|mark available|relist( this item)?|list again|markahan (bilang )?available)$/i;
  const CARD_WORDS = /^(mark as sold|mark as available|mark as in stock|mark out of stock|share|boost listing|boost|promote|renew( listing)?|edit( listing)?|more|see more|delete( listing)?|relist|list again|view listing|i-?share|i-?boost|i-?edit|i-?renew|tingnan|higit pa|mark as pending|mark as unavailable|list in more places|share listing|more options|manage listing|see (listing )?insights|boost listing|promote listing|clicks on listing|\d[\d,.]*\s*k?\s+(clicks?|views?|saves?|messages?|people)( on (your )?listing)?|listing (insights|performance))$/i;
  const LISTED = /^(listed|posted|nai-?lista|ipinost)\b/i;
  /** Facebook's own lines on a card of Your listings, never its title (1.13.4: "Tip: Renew your listing?"). */
  const NOT_TITLE = /^(tip\b|ⓘ|renew your listing|keep your listings up to date|marking items as sold|promotion (completed|ended|running|active)|promoted\b|boosted\b|listed on marketplace|this listing (is|was|will)|your listing (is|was|will|has)|we (removed|limited)|needs attention|i-?renew)/i;
  /** 1.13.2: a seller's own controls, on a card of "Your listings" or on the listing's page (never on someone else's listing). */
  const SELLER_BTN = /^(mark as (sold|available|pending|in stock|out of stock|unavailable)|mark (sold|available)|edit( listing)?|boost( listing)?|promote( listing)?|renew( listing)?|relist( this item)?|list again|delete( listing)?|(see )?(listing )?insights|manage listing|more options for .+|i-?edit( ang listing)?|i-?boost|i-?renew|i-?delete|burahin( ang listing)?|markahan(g)? .+)$/i;
  /** The words only your own card says: when and where you listed it, its clicks and views. */
  const OWN_LINE = /^(listed|posted|nai-?lista|ipinost)\b|\bclicks? on (your )?listing\b|^\d[\d,.]*\s*k?\s+(clicks?|views?|saves?)\b/i;
  /** A buyer's way to reach the seller: shown on someone else's listing only. */
  const BUYER_BTN = /^(message|message seller|send|send message|send seller a message|magpadala ng mensahe|mensahe|i-?message ang nagbebenta)$/i;
  const GONE = /(this listing (is|was) (no longer|not) available|listing (isn.t|is not) available|this content isn.t available|the link you followed may be broken|hindi na available|wala na ang listing)/i;

  const pageText = () => norm((document.body && document.body.innerText) || '').slice(0, 6000);
  /**
   * Facebook's own words about a limit: its notices and boxes, and on the listing form the page
   * itself (it says so in the form). Never a chat's or the inbox's own words: a buyer may write
   * "slow down" without Facebook limiting anything.
   */
  let formPage = false;
  const limitTexts = () => notices().concat(dialogs()).map(textOf).concat(formPage ? [textOf(mainEl()).slice(0, 3000)] : []);
  const limitShown = () => limitTexts().some((t) => LIMIT.test(t));

  function checkLimit() {
    const hit = limitTexts().find((t) => LIMIT.test(t));
    if (hit) throw new FbError('fb_limit', 'Facebook says: ' + norm(hit).slice(0, 200));
  }

  async function ready(what) {
    const ok = await waitFor(() => {
      gate();
      return document.querySelector('[role="main"]') && norm(textOf(mainEl())).length > 20;
    }, 20000, 500);
    if (!ok) {
      gate();
      throw new FbError('page_not_loaded', 'The ' + what + ' did not show anything to read.');
    }
    checkLimit();
  }

  // ---- the inbox ----

  const threadLinks = (scope) => Array.from((scope || document).querySelectorAll('a[href*="/t/"]'))
    .filter((a) => THREAD.test(String(a.getAttribute('href') || '')) && visible(a));

  function threadUrl(a) {
    let u;
    try { u = new URL(a.getAttribute('href'), location.origin); } catch (e) { return null; }
    const m = u.pathname.match(THREAD);
    if (!m) return null;
    return { key: m[1], url: 'https://www.facebook.com' + u.pathname.replace(/\/?$/, '/') };
  }

  /** The words of a chat row, line by line, without its time ("2h", "Yesterday"). */
  function rowLines(a) {
    return String(a.innerText || '').split(/\n+/).map(norm).filter((l) => l && !TIME_LINE.test(l) && l !== '·' && !/^(unread|hindi pa nababasa|active now|marketplace)$/i.test(l));
  }

  /** Is the row's last line in bold (Facebook's unread chats), or does it say "unread"? */
  function rowUnread(a, last) {
    if (/unread|hindi pa nababasa|bagong mensahe/i.test(ariaOf(a) + ' ' + Array.from(a.querySelectorAll('[aria-label]')).map(ariaOf).join(' '))) return true;
    if (!last) return false;
    const el = deepest(Array.from(a.querySelectorAll('span, div')).filter((x) => norm(x.innerText).startsWith(last.slice(0, 20))));
    return el.some((x) => Number(getComputedStyle(x).fontWeight) >= 600);
  }

  /** The row's time ("2h", "Dec 5"): a line of its own, or after a "·" at the end of its last line (1.13.0). */
  function rowWhen(a) {
    const all = String(a.innerText || '').split(/\n+/).map(norm).filter(Boolean);
    const own = all.find((l) => TIME_LINE.test(l));
    if (own) return own;
    const last = all[all.length - 1] || '';
    const m = last.match(/\s+·\s+([^·]{1,16})$/);
    return m && TIME_LINE.test(norm(m[1])) ? norm(m[1]) : '';
  }

  function readRow(a, role) {
    const t = threadUrl(a);
    if (!t) return null;
    const when = rowWhen(a);
    const lines = rowLines(a);
    if (!lines.length) return null;
    let name = '';
    let title = '';
    let snippet = '';
    const parts = lines[0].split(/\s+·\s+/);
    if (parts.length >= 2) {
      name = parts[0];
      title = parts.slice(1).join(' · ');
      snippet = lines.length > 1 ? lines[lines.length - 1] : '';
    } else {
      name = lines[0];
      title = lines.length > 2 ? lines[1] : '';
      snippet = lines.length > 1 ? lines[lines.length - 1] : '';
    }
    // "Is this still available? · 2h": the time at the end goes
    snippet = snippet.replace(/\s+·\s+[^·]{1,16}$/, (m) => (TIME_LINE.test(norm(m.replace(/^\s+·\s+/, ''))) ? '' : m));
    return { key: t.key, url: t.url, name: name.slice(0, 160), title: title.slice(0, 200), snippet: snippet.slice(0, 300), unread: rowUnread(a, snippet), role, when: when.slice(0, 40) };
  }

  async function inbox(task, steps) {
    await ready('Marketplace inbox');
    let role = '';
    const tab = clickables(mainEl()).find((el) => SELLING.test(said(el)));
    if (tab) {
      role = 'selling';
      if (tab.getAttribute('aria-selected') !== 'true' && tab.getAttribute('aria-pressed') !== 'true' && tab.getAttribute('aria-current') !== 'page') {
        await humanPress(tab);
        await pause(1500, 3000);
        steps.push('Opened "Selling"');
      }
    }
    const scope = () => mainEl();
    await waitFor(() => threadLinks(scope()).length > 0, 15000, 700);
    checkLimit();
    // (1.13.0) the whole inbox when DS AXIS brings in what is there already
    const max = Math.max(1, Math.min(task.import ? 300 : 80, Number(task.max) || 40));
    const scrolls = task.import ? 45 : 4;
    const found = new Map();
    const collect = () => {
      for (const a of threadLinks(scope())) {
        const r = readRow(a, role);
        if (r && !found.has(r.key)) found.set(r.key, r);
      }
    };
    collect();
    // a few scrolls of the list for the chats further down
    const list = threadLinks(scope())[0];
    const scroller = list ? (function up(el) { while (el && el !== document.body) { if (el.scrollHeight > el.clientHeight + 40 && /(auto|scroll)/.test(getComputedStyle(el).overflowY)) return el; el = el.parentElement; } return null; })(list) : null;
    let still = 0;
    for (let i = 0; i < scrolls && found.size < max; i++) {
      const before = found.size;
      if (scroller) {
        scroller.scrollTop += randInt(500, 900);
        await pause(1200, 2400);
      } else {
        await glide(randInt(500, 900));
        await pause(1200, 2400);
      }
      collect();
      // (the whole inbox: Facebook may take a moment to add the next chats)
      if (found.size === before && (!task.import || ++still >= 2)) break;
      if (found.size > before) still = 0;
    }
    steps.push('Read ' + found.size + ' chat(s)');
    return { ok: true, result: { threads: Array.from(found.values()).slice(0, max), steps } };
  }

  // ---- one chat ----

  /** The column with the chat's messages. */
  function chatScope() {
    return document.querySelector('[aria-label^="Messages in conversation" i], [aria-label^="Mga mensahe sa pag-uusap" i]')
      || document.querySelector('[role="main"] [role="grid"]')
      || mainEl();
  }

  /** The buyer's name and the item, from the chat's header ("Maria Santos · Rice thresher"). */
  function header(task) {
    const heads = Array.from(mainEl().querySelectorAll('h1, h2, [role="heading"]')).filter(visible).map(textOf)
      .filter((t) => t && t.length < 200 && !/^(chats|marketplace|messages|mga chat|mga mensahe|inbox)$/i.test(t));
    const top = heads[0] || '';
    const parts = top.split(/\s+·\s+/);
    return parts.length >= 2 ? { name: parts[0], title: parts.slice(1).join(' · ') } : { name: top || String(task.buyerName || ''), title: '' };
  }

  /** The text of a message row: its last outermost dir="auto" block, without Facebook's own lines. */
  function bubbleOf(row) {
    const blocks = Array.from(row.querySelectorAll('[dir="auto"]')).filter((el) => !el.parentElement || !el.parentElement.closest('[dir="auto"]'))
      .filter((el) => norm(el.innerText).length > 0 && visible(el));
    const real = blocks.filter((el) => {
      const t = norm(el.innerText);
      return !YOU_SENT.test(t) && !DAY_LINE.test(t) && !/^(.{1,80}) (sent|replied|nagpadala)$/i.test(t);
    });
    return real.length ? real[real.length - 1] : null;
  }

  /** them / me / null (Facebook's note): its hidden "You sent", else the side of the chat its bubble is on. */
  function sideOf(row, bubble, box) {
    const hidden = Array.from(row.querySelectorAll('span, h4, h5, div')).map((el) => norm(el.textContent)).filter((t) => t.length < 60);
    if (hidden.some((t) => YOU_SENT.test(t))) return 'me';
    if (hidden.some((t) => /^(.{1,80}) (sent|replied|nagpadala)$/i.test(t) && !YOU_SENT.test(t))) return 'them';
    const r = bubble.getBoundingClientRect();
    const c = box.getBoundingClientRect();
    if (!r.width || !c.width) return null;
    const mid = (r.left + r.right) / 2;
    if (r.width > c.width * 0.8) return null;
    if (mid < c.left + c.width * 0.45) return 'them';
    if (mid > c.left + c.width * 0.55) return 'me';
    return null;
  }

  function readChat(task) {
    const box = chatScope();
    const rows = Array.from(box.querySelectorAll('[role="row"]')).filter(visible);
    const list = rows.length ? rows : deepest(Array.from(box.querySelectorAll('[dir="auto"]')).filter(visible)).map((el) => el.parentElement || el);
    const messages = [];
    for (const row of list) {
      const b = bubbleOf(row);
      if (!b) continue;
      const text = String(b.innerText || '').replace(/\u00a0/g, ' ').trim();
      if (!text || SYSTEM.test(norm(text)) || DAY_LINE.test(norm(text))) continue;
      const from = sideOf(row, b, box);
      if (!from) continue;
      const last = messages[messages.length - 1];
      if (last && last.from === from && last.text === text) continue;
      messages.push({ from, text: text.slice(0, 4000) });
    }
    const h = header(task);
    return { name: h.name.slice(0, 160), title: h.title.slice(0, 200), messages: messages.slice(-40) };
  }

  async function chatReady(task) {
    await ready('Marketplace chat');
    const ok = await waitFor(() => {
      const box = chatScope();
      return box.querySelector('[role="row"] [dir="auto"], [dir="auto"]') || composer() || BLOCKED.test(pageText());
    }, 20000, 600);
    if (!ok) throw new FbError('page_not_loaded', 'The chat did not show its messages.');
    if (/this content isn.t available|this conversation (is|was) (no longer|not) available|hindi available/i.test(textOf(mainEl()).slice(0, 2000)) && !composer()) {
      throw new FbError('not_found', 'Facebook says the chat is not available any more.');
    }
    await pause(1500, 3000);
  }

  async function thread(task, steps) {
    await chatReady(task);
    const r = readChat(task);
    steps.push('Read ' + r.messages.length + ' message(s)');
    return { ok: true, result: Object.assign(r, { steps }) };
  }

  // ---- a reply ----

  function composer() {
    const boxes = Array.from(mainEl().querySelectorAll('[contenteditable="true"][role="textbox"], [contenteditable="true"]')).filter(shown);
    return boxes.find((el) => /message|mensahe|aa|write|sumulat/i.test(ariaOf(el) + ' ' + (el.getAttribute('aria-placeholder') || ''))) || boxes[boxes.length - 1] || null;
  }

  const sameWords = (a, b) => {
    const x = letters(a);
    const y = letters(b);
    return x === y || (x.length >= 12 && y.length >= 12 && (x.startsWith(y.slice(0, 40)) || y.startsWith(x.slice(0, 40))));
  };

  async function send(task, steps) {
    const text = String(task.text || '').trim();
    if (!text) throw new FbError('bad_task', 'There are no words to send.');
    await chatReady(task);
    checkLimit();
    const before = readChat(task);
    const theirs = before.messages.filter((m) => m.from === 'them');
    const lastIn = theirs.length ? theirs[theirs.length - 1].text : '';
    // the buyer wrote again since DS AXIS read the chat: nothing is typed, the flow answers the newer words
    if (!task.force && lastIn && !sameWords(lastIn, String(task.lastIn || ''))) {
      steps.push('The buyer wrote again since the chat was read: nothing sent');
      return { ok: true, result: Object.assign(before, { state: 'stale', steps }) };
    }
    // sent already by an earlier try that never reported
    const mine = before.messages.filter((m) => m.from === 'me');
    if (task.again && mine.length && sameWords(mine[mine.length - 1].text, text)) {
      steps.push('It was in the chat already from an earlier try');
      return { ok: true, result: Object.assign(before, { state: 'sent', already: true, steps }) };
    }
    const box = composer();
    if (!box) {
      if (BLOCKED.test(pageText())) throw new FbError('no_composer_blocked', 'Facebook does not let you write in this chat any more.');
      throw new FbError('no_composer', 'The chat\'s message box did not show.');
    }
    await humanPress(box);
    await pause(400, 900);
    if (norm(box.innerText)) clearBox(box);
    caretAtEnd(box);
    if (!await putWords(box, text, text)) throw new FbError('needs_you', 'The words could not be typed into the chat\'s message box.');
    steps.push('Typed the reply');
    await pause(700, 1600);
    const sendBtn = clickables(mainEl()).filter((el) => !disabled(el)).find((el) => SEND.test(ariaOf(el)) || SEND.test(textOf(el)));
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    if (sendBtn) {
      await humanPress(sendBtn);
      steps.push('Pressed "' + (ariaOf(sendBtn) || textOf(sendBtn)).slice(0, 30) + '"');
    } else {
      const k = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true, composed: true };
      box.focus();
      box.dispatchEvent(new KeyboardEvent('keydown', k));
      box.dispatchEvent(new KeyboardEvent('keypress', k));
      box.dispatchEvent(new KeyboardEvent('keyup', k));
      steps.push('Pressed Enter');
    }
    const went = await waitFor(() => {
      checkLimit();
      if (letters(box.innerText).length > 0 && box.isConnected) return null;
      const now = readChat(task).messages.filter((m) => m.from === 'me');
      return now.length && sameWords(now[now.length - 1].text, text) ? true : null;
    }, 15000, 700);
    if (!went) {
      if (limitShown()) throw new FbError('fb_limit', 'Facebook showed a limit after Send.');
      throw new FbError('unsure', 'Send was pressed but the message did not show in the chat. DS AXIS reads the chat again to see.');
    }
    steps.push('The reply is in the chat');
    await pause(1500, 3000);
    return { ok: true, result: Object.assign(readChat(task), { state: 'sent', steps }) };
  }

  // ---- a new listing ----

  const CONTROLS = 'input:not([type="file"]):not([type="hidden"]):not([type="checkbox"]):not([type="radio"]), textarea';

  /** The words naming a box: its own label, the <label> around it, a label[for], aria-labelledby. */
  function namesOf(el) {
    const out = [ariaOf(el), el.getAttribute('placeholder') || ''];
    const lab = el.closest('label');
    if (lab) out.push(ariaOf(lab), norm(String(lab.innerText || '').split('\n')[0]));
    if (el.id) {
      const f = document.querySelector('label[for="' + CSS.escape(el.id) + '"]');
      if (f) out.push(textOf(f));
    }
    const by = el.getAttribute('aria-labelledby');
    if (by) by.split(/\s+/).forEach((id) => { const x = document.getElementById(id); if (x) out.push(textOf(x)); });
    return out.map(norm).filter(Boolean);
  }

  function field(re) {
    return Array.from(mainEl().querySelectorAll(CONTROLS)).filter(shown).find((el) => namesOf(el).some((n) => re.test(n))) || null;
  }

  /** A dropdown of the form (Category, Condition): Facebook's combobox, a label with a menu, or a button with the word. */
  function dropdown(re) {
    const all = Array.from(mainEl().querySelectorAll('[role="combobox"], label[aria-haspopup], [aria-haspopup="listbox"], [aria-haspopup="menu"], label[role="button"], [role="button"]')).filter(shown);
    return all.find((el) => re.test(ariaOf(el))) || all.find((el) => re.test(norm(String(el.innerText || '').split('\n')[0]))) || null;
  }

  const optionsNow = () => Array.from(document.querySelectorAll('[role="listbox"] [role="option"], [role="menu"] [role="menuitemradio"], [role="menu"] [role="menuitem"], [role="dialog"] [role="option"], [role="option"]')).filter(shown);

  async function choose(re, want, what, steps) {
    if (!want) return false;
    const dd = dropdown(re);
    if (!dd) throw new FbError('needs_you', 'The ' + what + ' box did not show on Facebook\'s form. Pick it in the Facebook tab, then press Publish.');
    if (key(textOf(dd)).includes(key(want))) {
      steps.push(what + ' is "' + want + '" already');
      return true;
    }
    await humanPress(dd);
    await pause(700, 1400);
    const wantKey = key(want);
    const pickIn = () => {
      const opts = optionsNow();
      return opts.find((o) => key(firstLine(o)) === wantKey) || opts.find((o) => key(firstLine(o)).startsWith(wantKey)) || opts.find((o) => key(textOf(o)).includes(wantKey)) || null;
    };
    let opt = await waitFor(pickIn, 6000, 400);
    // a long list (the categories): scroll it a little at a time
    for (let i = 0; !opt && i < 12; i++) {
      const list = document.querySelector('[role="listbox"], [role="menu"]');
      if (!list) break;
      list.scrollTop += 300;
      await pause(300, 600);
      opt = pickIn();
    }
    if (!opt) {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', code: 'Escape', keyCode: 27, bubbles: true }));
      throw new FbError('needs_you', 'Facebook\'s ' + what + ' list has no "' + want + '". Pick it in the Facebook tab, then press Publish.');
    }
    await humanPress(opt);
    await pause(600, 1200);
    steps.push('Picked ' + what + ': ' + firstLine(opt).slice(0, 40));
    return true;
  }

  const firstLine = (el) => norm(String(el.innerText || el.textContent || '').split('\n')[0]);

  async function type(el, text, what, steps) {
    if (!el) throw new FbError('needs_you', 'The ' + what + ' box did not show on Facebook\'s form. It is left open: finish it there.');
    if (el.value) setValue(el, '');
    if (!await fillText(el, text)) throw new FbError('needs_you', 'The ' + what + ' could not be typed into Facebook\'s form. It is left open: finish it there.');
    steps.push('Typed the ' + what);
    await pause(400, 1000);
  }

  function buttonSaying(re) {
    return clickables(mainEl()).concat(dialogs().flatMap((d) => clickables(d))).find((el) => re.test(ariaOf(el)) || re.test(textOf(el))) || null;
  }

  function photosShown() {
    return mainEl().querySelectorAll('img[src^="blob:"], img[src^="data:image"], img[src*="scontent"]').length;
  }

  async function list(task, steps) {
    formPage = true;
    await ready('Marketplace form');
    const form = await waitFor(() => field(/^(title|pamagat)$/i), 20000, 600);
    if (!form) {
      checkLimit();
      throw new FbError('page_not_loaded', 'Facebook\'s "Item for sale" form did not show.');
    }
    // the photos, all at once through the form's own file input
    const files = await filesFromWorker(task);
    const input = fileInput(mainEl()) || fileInput(document);
    if (!input) throw new FbError('needs_you', 'The form\'s "Add photos" did not take files. It is left open: add the photos there.');
    const base = photosShown();
    setFiles(input, files);
    steps.push('Added ' + files.length + ' photo(s)');
    const took = await waitFor(() => photosShown() >= base + Math.min(files.length, 1), 30000, 800);
    if (!took) steps.push('The photos did not show yet (Facebook may still be uploading them)');
    await pause(1500, 3000);
    checkLimit();

    await type(field(/^(title|pamagat)$/i), String(task.title || '').slice(0, 100), 'title', steps);
    await type(field(/^(price|presyo|halaga)$/i), String(task.price || '0'), 'price', steps);
    await choose(/^(category|kategorya)$/i, String(task.category || ''), 'Category', steps);
    await choose(/^(condition|kondisyon|kalagayan)$/i, String(task.condition || ''), 'Condition', steps);

    let desc = field(/^(description|paglalarawan|deskripsyon)$/i);
    if (!desc) {
      const more = buttonSaying(MORE_DETAILS);
      if (more) {
        await humanPress(more);
        await pause(800, 1500);
        desc = field(/^(description|paglalarawan|deskripsyon)$/i);
      }
    }
    if (String(task.description || '').trim()) await type(desc, String(task.description), 'description', steps);

    const where = String(task.location || '').trim();
    const loc = field(/^(location|lokasyon|lugar)$/i);
    if (where && loc && !key(loc.value).includes(key(where.split(',')[0]))) {
      await type(loc, where, 'location', steps);
      const opt = await waitFor(() => optionsNow().find((o) => key(textOf(o)).includes(key(where.split(',')[0]))) || optionsNow()[0], 8000, 500);
      if (opt) {
        await humanPress(opt);
        steps.push('Picked the place: ' + firstLine(opt).slice(0, 50));
      } else {
        steps.push('Facebook did not suggest a place for "' + where.slice(0, 40) + '" (its own place stays)');
      }
      await pause(600, 1200);
    }
    checkLimit();

    // Next (where to list it), then Publish
    let next = await waitFor(() => { const b = buttonSaying(NEXT); return b && !disabled(b) ? b : null; }, 6000, 600);
    if (next) {
      await humanPress(next);
      steps.push('Pressed Next');
      await pause(1500, 3000);
    }
    const publish = await waitFor(() => { const b = buttonSaying(PUBLISH); return b && !disabled(b) ? b : null; }, 15000, 800);
    if (!publish) {
      checkLimit();
      throw new FbError('needs_you', 'Facebook\'s ' + (next ? 'Publish' : 'Next') + ' button did not turn on: something on the form is still missing. It is left open: finish it there.');
    }
    if (!task.publish) {
      steps.push('Left for you to press Publish');
      return { ok: true, result: { state: 'review', steps } };
    }
    try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    const from = location.pathname;
    await humanPress(publish);
    steps.push('Pressed Publish');
    const done = await waitFor(() => {
      if (limitShown()) return 'limit';
      if (location.pathname !== from && !/\/marketplace\/create/i.test(location.pathname)) return 'moved';
      if (notices().some((el) => /(published|is now (live|listed)|listing is (being )?reviewed|pending review|nailathala|na-?publish)/i.test(textOf(el)))) return 'said';
      return null;
    }, 30000, 800);
    if (done === 'limit') throw new FbError('fb_limit', 'Facebook showed a limit after Publish.');
    if (!done) throw new FbError('unsure', 'Publish was pressed but Facebook did not say it was listed. Look at your Marketplace listings.');
    // its address, from the "Your listings" page Facebook opens
    const want = letters(task.title).slice(0, 30);
    const link = await waitFor(() => Array.from(document.querySelectorAll('a[href*="/marketplace/item/"]')).find((a) => letters(a.innerText).includes(want)) || null, 10000, 800);
    const m = link ? String(link.href).match(ITEM) : null;
    steps.push(m ? 'Found the new listing\'s address' : 'Facebook took it (its address did not show yet)');
    return { ok: true, result: { state: 'listed', listingUrl: m ? 'https://www.facebook.com/marketplace/item/' + m[1] + '/' : null, steps } };
  }

  // ---- what is on Facebook already (1.13.0): "Your listings" and one listing's page ----
  // 1.13.1: the cards are also found by their photo and their price (whatever the words and
  // buttons around them, and with no link of their own), on the whole page, not only its
  // first [role="main"]; the step says what the page showed, and your Facebook id for DS AXIS
  // to look at your Marketplace profile when "Your listings" shows none (task.source "profile").

  const photoSrc = (img) => String(img.currentSrc || img.src || '');
  /** A listing photo drawn in an svg or as a background (1.13.5): its address on Facebook's photo servers, else ''. */
  const drawnSrc = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 48 || r.height < 48) return '';
    const raw = el.tagName.toLowerCase() === 'image' ? String(el.getAttribute('href') || el.getAttribute('xlink:href') || '')
      : (String(el.getAttribute('style') || '').match(/background-image:\s*url\(["']?([^"')]+)/i) || [])[1] || '';
    const u = raw.replace(/&amp;/g, '&');
    return /^https:\/\/[^/]*fbcdn\.net\//i.test(u) && !/\/rsrc\.php\//i.test(u) ? u : '';
  };
  const isPhoto = (img) => /^https:\/\/[^/]*fbcdn\.net\//i.test(photoSrc(img));
  /** A listing's picture: on Facebook's photo servers (not its icons), drawn at least 48 px. */
  const isListingPhoto = (img) => {
    const s = photoSrc(img);
    if (!/^https:\/\/[^/]*fbcdn\.net\//i.test(s) || /\/rsrc\.php\//i.test(s) || /^https:\/\/static\./i.test(s)) return false;
    const r = img.getBoundingClientRect();
    return r.width >= 48 && r.height >= 48;
  };
  /** Not in the top bar, a side menu or a box over the page. */
  const inPage = (el) => !el.closest('[role="banner"], [role="navigation"], [role="complementary"], [role="dialog"]');
  const isSold = (x) => SOLD_BTN.test(norm(said(x))) || SOLD_BTN.test(norm(textOf(x)));
  const isAvail = (x) => AVAIL_BTN.test(norm(said(x))) || AVAIL_BTN.test(norm(textOf(x)));
  const linesOf = (el) => String(el.innerText || '').split(/\n+/).map(norm).filter(Boolean);

  /** The ids in a piece of the page (its links, the piece itself when it is one). */
  function idsIn(el) {
    const ids = new Set();
    const links = Array.from(el.querySelectorAll('a[href]'));
    if (el.matches && el.matches('a[href]')) links.push(el);
    for (const a of links) {
      const m = String(a.getAttribute('href') || '').match(ITEM_ANY);
      if (m) ids.add(m[1] || m[2]);
    }
    return ids;
  }

  /** A card's listing id: a link in it, or the link it is in. */
  function idOf(card) {
    const own = Array.from(idsIn(card))[0];
    if (own) return own;
    const up = card.parentElement && card.parentElement.closest('a[href]');
    const m = up ? String(up.getAttribute('href') || '').match(ITEM_ANY) : null;
    return m ? (m[1] || m[2]) : '';
  }

  const priceLine = (lines) => lines.find((l) => PRICE.test(l.replace(/\s+/g, ' '))) || lines.find((l) => /(₱|php)\s?\d/i.test(l) && l.length < 40) || '';
  /** The price itself from its line: the first one ("PHP21,000" of "PHP21,000PHP23,000"). */
  const firstPrice = (line) => { const m = String(line).match(/(₱|php|p|\$)\s?\d[\d,]*(\.\d+)?\s?(k|m)?(?![\d,])|\b(free|libre|walang bayad)\b/i); return m ? norm(m[0]) : line; };

  /**
   * The listing pictures on the page, and how many of them are inside each element (for telling one
   * card from a list of them). 1.13.3: a picture that has not loaded yet counts too (its place is
   * drawn), and one drawn as a background or in an svg: else a list whose other photos had not
   * loaded counted as one card.
   */
  function photoCounts() {
    const big = (el) => { const r = el.getBoundingClientRect(); return r.width >= 48 && r.height >= 48; };
    const photos = Array.from(document.images).filter((img) => {
      if (!inPage(img) || !big(img)) return false;
      const s = photoSrc(img);
      return s === '' || /^data:/i.test(s) || isListingPhoto(img);
    });
    for (const im of document.querySelectorAll('svg image')) {
      const h = String(im.getAttribute('href') || im.getAttribute('xlink:href') || '');
      if (/fbcdn\.net/i.test(h) && inPage(im) && big(im)) photos.push(im);
    }
    for (const el of document.querySelectorAll('[style*="background-image"]')) {
      if (/fbcdn\.net/i.test(String(el.getAttribute('style') || '')) && inPage(el) && big(el)) photos.push(el);
    }
    const inside = new Map();
    for (const img of photos) {
      for (let el = img.parentElement, i = 0; el && el !== document.body && i < 40; el = el.parentElement, i++) inside.set(el, (inside.get(el) || 0) + 1);
    }
    return { photos, n: (el) => inside.get(el) || 0 };
  }

  const isPriceText = (v) => v.length <= 40 && (PRICE.test(v) || /^(₱|php)\s?\d/i.test(v));

  /** A price struck through (the old one beside a lower price): on it or on what holds it in its line (1.13.4). */
  function struck(el) {
    for (let x = el, i = 0; x && x !== document.body && i < 6; x = x.parentElement, i++) {
      if (/^(S|DEL|STRIKE)$/.test(x.tagName)) return true;
      const st = getComputedStyle(x);
      if (/line-through/.test(st.textDecorationLine || st.textDecoration || '')) return true;
      if (i > 0 && !/^inline/.test(st.display)) break;
    }
    return false;
  }

  /**
   * The prices on the page (1.13.3), never a struck-through old one, and how many are inside each
   * element: a card has one price, so a piece with two is already a list of cards. 1.13.4: the old
   * price beside the new one ("PHP21,000 PHP23,000", the user's own listings) is no second price,
   * struck through by its style, its tag or the element around it, or right beside it in its line.
   */
  function priceCounts() {
    const els = [];
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let t = walker.nextNode(); t; t = walker.nextNode()) {
      let v = norm(t.nodeValue);
      if (!v) continue;
      let el = t.parentElement;
      // "₱" and "1,500" in pieces of their own
      if (/^(₱|php|p)$/i.test(v) && el) { v = norm(el.textContent); }
      if (!el || !isPriceText(v) || els.includes(el)) continue;
      if (!inPage(el) || !shown(el) || struck(el)) continue;
      // right after another price in the same line: the old price
      const r = el.getBoundingClientRect();
      if (els.some((k) => { const q = k.getBoundingClientRect(); return Math.abs(q.top - r.top) < 8 && r.left - q.right > -4 && r.left - q.right < 60; })) continue;
      els.push(el);
    }
    const inside = new Map();
    for (const p of els) {
      for (let el = p, i = 0; el && el !== document.body && i < 40; el = el.parentElement, i++) inside.set(el, (inside.get(el) || 0) + 1);
    }
    return { els, n: (el) => inside.get(el) || 0 };
  }

  /** A section's own heading: a card never holds one (its title is no page heading). */
  const holdsHeading = (el) => !!el.querySelector('h1, h2, [role="heading"][aria-level="1"], [role="heading"][aria-level="2"]');

  /** One card: the largest piece around `start` (itself too) that is about this listing only (sameCard) and has its price. */
  function cardOf(start, sameCard) {
    let el = start;
    let card = sameCard(start) && priceLine(linesOf(start)) ? start : null;
    for (let i = 0; i < 16 && el && el.parentElement && el.parentElement !== document.body; i++) {
      const up = el.parentElement;
      if (!sameCard(up) || holdsHeading(up)) break;
      el = up;
      if (priceLine(linesOf(el))) card = el;
    }
    return card;
  }

  function readCard(card, id) {
    const lines = linesOf(card);
    const buttons = clickables(card).map((b) => said(b) || textOf(b)).map(norm);
    const price = priceLine(lines);
    let status = lines.find((l) => MINE_STATUS.test(l)) || lines.map((l) => l.split(/\s+·\s+/)[0]).find((l) => MINE_STATUS.test(l)) || '';
    const note = lines.find((l) => /(doesn.t follow|commerce polic|not approved|declined|rejected|hindi naaprubahan)/i.test(l)) || '';
    if (note) status = note.slice(0, 60);
    if (!status) status = buttons.some((b) => AVAIL_BTN.test(b)) ? 'Sold' : buttons.some((b) => SOLD_BTN.test(b)) ? 'Active' : '';
    let title = lines.find((l) => l !== price && !NOT_TITLE.test(l) && !MINE_STATUS.test(l) && !CARD_WORDS.test(l) && !LISTED.test(l) && !OWN_LINE.test(l) && !TIME_LINE.test(l) && !PRICE.test(l)
      && !/^[\d\s,.·]+$/.test(l) && l.length >= 2 && l !== note && !buttons.includes(l) && !MINE_STATUS.test(l.split(/\s+·\s+/)[0])) || '';
    const imgs = Array.from(card.querySelectorAll('img')).filter(isPhoto).sort((x, y) => (y.width * y.height) - (x.width * x.height));
    // a card whose words are only its price and buttons: the photo's own description
    if (!title && imgs[0]) title = norm(imgs[0].getAttribute('alt')).replace(/\s+in\s+[^,]+(,\s*[^,]+)?$/i, '');
    const when = lines.find((l) => LISTED.test(l) || /·\s*(listed|nai-?lista)\b/i.test(l)) || '';
    // 1.13.5: a photo drawn in an svg or as a background counts too
    let image = imgs[0] ? photoSrc(imgs[0]) : '';
    if (!image) for (const el of card.querySelectorAll('svg image, [style*="background-image"]')) { image = drawnSrc(el); if (image) break; }
    return { id: id || '', title: title.slice(0, 150), price: firstPrice(price).slice(0, 40), status: status.slice(0, 60), image: image.slice(0, 2000), when: when.slice(0, 80) };
  }

  /** Into the list once: by its id, else by its title and price (and not again once one with an id has them). */
  function addListing(found, r) {
    if (!r || !r.title) return;
    const tk = 't:' + letters(r.title) + '|' + letters(r.price);
    if (r.id) {
      // 1.13.5: seen again with its photo loaded now
      if (found.has(r.id)) { const v = found.get(r.id); if (!v.image && r.image) v.image = r.image; return; }
      const had = found.get(tk);
      found.delete(tk);
      found.set(r.id, had ? Object.assign({}, had, r, { status: r.status || had.status, image: r.image || had.image }) : r);
      return;
    }
    for (const v of found.values()) if (v.id && letters(v.title) === letters(r.title) && letters(v.price) === letters(r.price)) { if (!v.image && r.image) v.image = r.image; return; }
    if (!found.has(tk)) found.set(tk, r);
    else if (!found.get(tk).image && r.image) found.get(tk).image = r.image;
  }

  let lastCard = null;

  /** Everything on a card that may be a control or say something: buttons, links, labelled icons (drawn, faded in or not). */
  const controlsIn = (card) => [card].concat(Array.from(card.querySelectorAll('[role="button"], button, [role="link"], a[href], [aria-label]')).filter(shown));
  /** What a status of your own says (never on someone else's card: "Sold" and "Pending" left out). */
  const OWN_STATUS = /^(active|available|unavailable|in stock|out of stock|draft|expired|renew(ed)?|hidden|declined|rejected|not approved|under review|in review|being reviewed|pending review|removed|scheduled|aktibo|ubos na)$/i;

  /**
   * A card of your own (1.13.2; 1.13.3 also a control not faded in yet and a labelled icon, "Active ·
   * Listed on ..." on one line, a status of your own): a seller's control on it, a link to edit it,
   * or the words only your own card says. Why, or '' when it is not yours.
   */
  function ownSign(card) {
    for (const el of controlsIn(card)) {
      const a = norm(ariaOf(el));
      if (SELLER_BTN.test(a)) return 'control "' + a.slice(0, 30) + '"';
      if (el !== card) {
        const t = norm(textOf(el));
        if (SELLER_BTN.test(t)) return 'control "' + t.slice(0, 30) + '"';
      }
    }
    for (const a of card.querySelectorAll('a[href]')) {
      if (/\/marketplace\/(edit|you)\b|[?&]listing_id=/i.test(String(a.getAttribute('href') || ''))) return 'an edit link';
    }
    for (const l of linesOf(card)) {
      if (/\bjust listed\b/i.test(l)) continue;
      const parts = l.split(/\s+·\s+/);
      if (OWN_LINE.test(l) || parts.some((p) => OWN_LINE.test(p) || OWN_STATUS.test(p) || /^(listed|nai-?lista)\b/i.test(p))) return 'line "' + l.slice(0, 40) + '"';
    }
    return '';
  }
  const ownCard = (card) => ownSign(card) !== '';

  /**
   * The listings on the page. mode own (Your listings): only cards of your own, never someone else's
   * that Facebook shows there too (suggestions). profile (the Marketplace profile): only cards with
   * their link (DS AXIS only matches them to ones it read on Your listings). all: every card, for
   * what the page showed ({own, why} on each).
   */
  function readListings(found, mode) {
    const pc = photoCounts();
    const pr = priceCounts();
    const one = (el) => pr.n(el) <= 1 && pc.n(el) <= 1 && idsIn(el).size <= 1;
    const take = (card, id) => {
      if (mode === 'own' && !ownCard(card)) return;
      if (mode === 'profile' && !id) return;
      const r = readCard(card, id);
      if (mode === 'all') { r.why = ownSign(card); r.lines = linesOf(card).slice(0, 6).map((l) => l.slice(0, 50)); }
      addListing(found, r);
      lastCard = card;
    };
    // by their links (each card links to its listing, or to "Edit listing")
    for (const a of Array.from(document.querySelectorAll('a[href]'))) {
      const m = String(a.getAttribute('href') || '').match(ITEM_ANY);
      if (!m || !shown(a) || !inPage(a)) continue;
      const id = m[1] || m[2];
      if (found.has(id)) continue;
      const card = cardOf(a, one);
      if (card) take(card, id);
    }
    // by their "Mark as sold" / "Mark as available" button
    for (const b of clickables(document.body).filter((x) => inPage(x) && (isSold(x) || isAvail(x)))) {
      const card = cardOf(b, (el) => one(el) && clickables(el).filter((x) => isSold(x) || isAvail(x)).length <= 1);
      if (card) take(card, idOf(card));
    }
    // by their photo: one picture and one price, whatever else the card says
    for (const img of pc.photos) {
      const card = cardOf(img, one);
      if (card) take(card, idOf(card));
    }
    // by their price (1.13.3): one price per card, its photo loaded or not
    for (const p of pr.els) {
      const card = cardOf(p, one);
      if (card) take(card, idOf(card));
    }
  }

  /** Down the list: the page, or the list's own scrolling box when the page itself does not move. */
  async function scrollList(dy) {
    const y = window.scrollY;
    await glide(dy);
    if (Math.abs(window.scrollY - y) > 4) return;
    for (let el = lastCard; el && el !== document.body; el = el.parentElement) {
      const st = getComputedStyle(el);
      if (/(auto|scroll)/.test(st.overflowY) && el.scrollHeight > el.clientHeight + 20) {
        const steps = randInt(6, 12);
        for (let i = 0; i < steps; i++) { el.scrollBy(0, dy / steps); await pause(16, 40); }
        return;
      }
    }
  }

  /** Your Facebook id (the account signed in here): for DS AXIS to open your Marketplace profile. */
  function myId() {
    const c = String(document.cookie || '').match(/(?:^|;\s*)c_user=(\d{5,20})/);
    if (c) return c[1];
    for (const s of document.querySelectorAll('script:not([src])')) {
      const m = String(s.textContent || '').match(/"(?:USER_ID|actorID)":"(\d{5,20})"/);
      if (m) return m[1];
    }
    const a = document.querySelector('a[href*="/marketplace/profile/"]');
    const p = a && String(a.getAttribute('href')).match(/\/marketplace\/profile\/(\d{5,20})/);
    return p ? p[1] : '';
  }

  /**
   * What the page showed, in numbers and its first words; 1.13.3: every card on it (yours or not, and
   * why), so DS AXIS can show what it saw when it took fewer than you have.
   */
  function seenNow() {
    const pc = photoCounts();
    let links = 0;
    for (const a of document.querySelectorAll('a[href]')) if (ITEM_ANY.test(String(a.getAttribute('href') || '')) && inPage(a)) links++;
    const lines = linesOf(document.body);
    const main = document.querySelector('[role="main"]');
    const all = new Map();
    readListings(all, 'all');
    const cards = Array.from(all.values());
    return {
      path: location.pathname.slice(0, 120),
      mains: document.querySelectorAll('[role="main"]').length,
      links,
      photos: pc.photos.length,
      prices: lines.filter((l) => PRICE.test(l) || (/(₱|php)\s?\d/i.test(l) && l.length < 40)).length,
      buttons: clickables(document.body).filter((x) => isSold(x) || isAvail(x)).length,
      heads: Array.from(document.querySelectorAll('h1, h2, [role="heading"]')).filter((h) => shown(h) && inPage(h)).map(textOf).filter(Boolean).slice(0, 6).map((t) => t.slice(0, 60)),
      words: norm(textOf(main || document.body)).slice(0, 400),
      cardCount: cards.length,
      ownCount: cards.filter((c) => c.why).length,
      cards: cards.slice(0, 12).map((c) => ({ title: c.title.slice(0, 60), price: c.price, own: !!c.why, why: String(c.why || '').slice(0, 60), lines: c.lines })),
    };
  }

  /**
   * 1.13.4: the page's words line by line as they are shown, a struck-through old price as
   * ~~PHP23,000~~, for the AI on DS AXIS (it reads which listings on it are yours, with their price
   * and status, so one this reader misses still comes in).
   */
  function shownLines() {
    const roots = Array.from(document.querySelectorAll('[role="main"]')).filter((m) => inPage(m) && norm(m.innerText).length > 40);
    const lines = [];
    const range = document.createRange();
    for (const root of (roots.length ? roots : [document.body])) {
      let line = '';
      let top = null;
      let right = 0;
      const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      for (let t = walker.nextNode(); t; t = walker.nextNode()) {
        const v = norm(t.nodeValue);
        const el = t.parentElement;
        if (!v || !el || /^(SCRIPT|STYLE|NOSCRIPT)$/.test(el.tagName) || !inPage(el)) continue;
        range.selectNodeContents(t);
        const r = range.getBoundingClientRect();
        if (!r.width || !r.height) continue;
        const word = struck(el) ? '~~' + v + '~~' : v;
        // the same line: the same height on the screen, just after what came before
        if (top !== null && Math.abs(r.top - top) <= 6 && r.left >= right - 2 && r.left - right <= 24) {
          line += ' ' + word;
        } else {
          if (line) lines.push(line);
          line = word;
        }
        top = r.top;
        right = r.right;
      }
      if (line) lines.push(line);
    }
    return lines;
  }

  /**
   * 1.13.5: every listing photo on Your listings with the words right after it, so DS AXIS gives a
   * listing the AI found (from the words only) its photo: {src, near: [up to 5 bits of words]}.
   */
  function photosNear(into) {
    const roots = Array.from(document.querySelectorAll('[role="main"]')).filter((m) => inPage(m) && norm(m.innerText).length > 40);
    const open = [];
    for (const root of (roots.length ? roots : [document.body])) {
      const walker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
      for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        if (n.nodeType === 1) {
          const tag = n.tagName.toLowerCase();
          let src = '';
          if (tag === 'img') src = isListingPhoto(n) ? photoSrc(n) : '';
          else if (tag === 'image' || (n.getAttribute && /background-image/i.test(String(n.getAttribute('style') || '')))) src = drawnSrc(n);
          if (src && inPage(n) && !into.has(src) && into.size < 200) {
            const p = { src: src.slice(0, 2000), near: [] };
            into.set(src, p);
            open.push(p);
          }
          continue;
        }
        const v = norm(n.nodeValue);
        if (v.length < 2 || !n.parentElement || /^(SCRIPT|STYLE|NOSCRIPT)$/.test(n.parentElement.tagName)) continue;
        for (let i = open.length - 1; i >= 0; i--) {
          open[i].near.push(v.slice(0, 160));
          if (open[i].near.length >= 5) open.splice(i, 1);
        }
      }
    }
    return into;
  }

  /** What was read before and what the page shows now, as one (a list Facebook trims while scrolling included). */
  function mergeLines(acc, next) {
    if (!acc.length) return next.slice();
    const have = new Set(acc);
    if (next.every((l) => have.has(l))) return acc; // nothing new on the page
    const key = (a, i) => a.slice(i, i + 8).join('\n');
    const head = key(next, 0);
    let at = -1;
    for (let i = 0; i < acc.length; i++) if (key(acc, i) === head) at = i;
    if (at >= 0) return next.length >= acc.length - at ? acc.slice(0, at).concat(next) : acc;
    return acc.concat(['…'], next);
  }

  const NO_LISTINGS = /(you have(n.t| no) (any )?listings|no listings|nothing (for sale|listed)|wala ka pang (listing|ibinebenta)|start selling|create new listing|walang listing)/i;

  async function mine(task, steps) {
    const source = task.source === 'profile' ? 'profile' : 'selling';
    const what = source === 'profile' ? 'Marketplace profile' : '"Your listings" page';
    const loaded = await waitFor(() => { gate(); return norm((document.body && document.body.innerText) || '').length > 40; }, 20000, 500);
    if (!loaded) {
      gate();
      throw new FbError('page_not_loaded', 'The ' + what + ' did not show anything to read.');
    }
    checkLimit();
    const own = source === 'selling';
    await waitFor(() => { const f = new Map(); readListings(f, own ? 'own' : 'profile'); return f.size > 0 || NO_LISTINGS.test(pageText().slice(0, 4000)); }, 20000, 800);
    checkLimit();
    // 1.13.2: only the page asked for (Facebook may open its Marketplace feed instead: nothing there is yours)
    const path = location.pathname;
    if (own ? !/^\/marketplace\/you(\/|$)/i.test(path) : !/^\/marketplace\/profile\/\d+/i.test(path)) {
      throw new FbError('wrong_page', 'Facebook opened ' + path.slice(0, 80) + ' instead of your ' + what + ': nothing was read there.');
    }
    const max = Math.max(1, Math.min(400, Number(task.max) || 300));
    const found = new Map();
    readListings(found, own ? 'own' : 'profile');
    let words = own ? shownLines() : [];
    const photos = own ? photosNear(new Map()) : new Map();
    let still = 0;
    let same = 0;
    for (let i = 0; i < 60 && found.size < max; i++) {
      const before = found.size;
      const had = words.length;
      await scrollList(randInt(600, 1000));
      await pause(1200, 2400);
      readListings(found, own ? 'own' : 'profile');
      if (own && words.join('\n').length < 40000) words = mergeLines(words, shownLines());
      if (own) photosNear(photos);
      // 1.13.4: on until neither the cards nor the page's words grow (the AI reads the words)
      same = words.length === had ? same + 1 : 0;
      if (found.size === before && (!own || same >= 2)) { if (++still >= 3) break; } else { still = 0; }
    }
    checkLimit();
    steps.push('Read ' + found.size + ' listing(s) on the ' + what + (own ? ' (and ' + words.length + ' lines of its words, for the AI)' : ''));
    return { ok: true, result: { listings: Array.from(found.values()).slice(0, max), source, fbUserId: myId(), seen: seenNow(), text: words.join('\n').slice(0, 40000), photos: Array.from(photos.values()), steps } };
  }

  /** The words under "Details" / the seller's description: the longest block that is not one of the page's own lines. */
  function description(title, skip) {
    const blocks = Array.from(mainEl().querySelectorAll('[dir="auto"]')).filter((el) => visible(el) && (!el.parentElement || !el.parentElement.closest('[dir="auto"]')));
    let best = '';
    for (const el of blocks) {
      const t = String(el.innerText || '').replace(/\u00a0/g, ' ').trim();
      const n = norm(t);
      if (n.length < 15 || n === norm(title) || skip.some((x) => x && n === norm(x)) || LISTED.test(n) || PRICE.test(n)
        || /^(send seller a message|is this (still )?available|seller information|seller details|location is approximate|today.s picks|sponsored|similar items)/i.test(n)) continue;
      if (t.length > best.length) best = t;
    }
    return best.replace(/\s*(see less|tingnan ang mas kaunti)$/i, '').slice(0, 5000);
  }

  async function item(task, steps) {
    await ready('listing page');
    if (GONE.test(textOf(mainEl()).slice(0, 2000)) && !mainEl().querySelector('h1')) throw new FbError('not_found', 'Facebook says the listing is not there any more.');
    await waitFor(() => mainEl().querySelector('h1, [role="heading"]'), 10000, 500);
    checkLimit();
    const main = mainEl();
    const heads = Array.from(main.querySelectorAll('h1, [role="heading"][aria-level="1"]')).filter(visible).map(textOf).filter(Boolean);
    const title = heads[0] || String(task.title || '');
    const lines = String(main.innerText || '').split(/\n+/).map(norm).filter(Boolean).slice(0, 400);
    const at = Math.max(0, lines.findIndex((l) => l === norm(title)));
    const price = priceLine(lines.slice(at, at + 6)) || priceLine(lines);
    let condition = '';
    const ci = lines.findIndex((l) => /^(condition|kondisyon|kalagayan)$/i.test(l));
    if (ci >= 0 && lines[ci + 1]) condition = lines[ci + 1];
    if (!condition) { const m = lines.map((l) => l.match(/^(condition|kondisyon|kalagayan)\s*[:·]\s*(.+)$/i)).find(Boolean); if (m) condition = m[2]; }
    let location = '';
    const li = lines.map((l) => l.match(/^(?:listed|posted)\b.*?\bin\s+(.+)$/i) || l.match(/^nai-?lista\b.*?\bsa\s+(.+)$/i)).find(Boolean);
    if (li) location = li[1];
    const catLink = Array.from(main.querySelectorAll('a[href*="/marketplace/category/"], a[href*="/marketplace/"][href*="/category"]')).filter(visible).map(textOf).find((t) => t && t.length < 60) || '';
    let category = catLink;
    if (!category) { const k = lines.findIndex((l) => /^(category|kategorya)$/i.test(l)); if (k >= 0 && lines[k + 1]) category = lines[k + 1]; }
    // "See more" on the words, like a person
    const more = clickables(main).find((el) => /^(see more|tingnan pa|higit pa)$/i.test(norm(textOf(el))) && visible(el));
    if (more) { await humanPress(more); await pause(600, 1200); steps.push('Opened "See more"'); }
    const desc = description(title, [price, condition, location, category]);
    // the photos: the large one, then each thumbnail pressed to see it large
    const photos = [];
    const add = (src) => { if (src && !photos.includes(src) && /^https:\/\/[^/]*fbcdn\.net\//i.test(src)) photos.push(src); };
    const big = () => Array.from(main.querySelectorAll('img')).filter((img) => isPhoto(img) && visible(img) && !img.closest('a[href*="/marketplace/item/"]'))
      .sort((x, y) => (y.width * y.height) - (x.width * x.height))[0] || null;
    const first = big();
    if (first) add(photoSrc(first));
    // (the gallery's thumbnails are at the top and are no links: a picture in a link is another item, a profile...)
    const thumbs = Array.from(main.querySelectorAll('img')).filter((img) => isPhoto(img) && visible(img) && img.width >= 30 && img.width <= 140 && img.height <= 140
      && !img.closest('a[href]') && img.getBoundingClientRect().top < Math.max(700, window.innerHeight)).slice(0, 10);
    for (const th of thumbs) {
      const target = th.closest('[role="button"], a, button') || th;
      await humanPress(target);
      await pause(500, 1100);
      const b = big();
      if (b && b !== th) add(photoSrc(b));
      if (photos.length >= 10) break;
    }
    if (!photos.length) thumbs.forEach((th) => add(photoSrc(th)));
    // 1.13.2: yours (a seller's controls) or someone else's (a way to message the seller)
    const controls = clickables(main).concat(Array.from(main.querySelectorAll('a[href]'))).filter(shown).map((el) => [norm(said(el)), norm(textOf(el))]);
    const seller = controls.some(([a, t]) => SELLER_BTN.test(a) || SELLER_BTN.test(t));
    const buyer = controls.some(([a, t]) => BUYER_BTN.test(a) || BUYER_BTN.test(t)) || /\b(send seller a message|message the seller|magpadala ng mensahe sa nagbebenta)\b/i.test(textOf(main).slice(0, 6000));
    const mine = seller ? true : buyer ? false : null;
    steps.push('Read the listing' + (desc ? ', its words' : '') + ', ' + photos.length + ' photo(s)' + (mine === false ? '; it is someone else\'s' : ''));
    return { ok: true, result: { title: title.slice(0, 150), price: price.slice(0, 40), condition: condition.slice(0, 60), category: category.slice(0, 80), location: location.slice(0, 120),
      description: desc, photos: photos.slice(0, 10), mine, steps } };
  }

  // ---- the step ----

  const STEPS = { mp_inbox: inbox, mp_thread: thread, mp_send: send, mp_list: list, mp_mine: mine, mp_item: item };

  async function run(task) {
    const steps = [];
    try {
      const fn = task && STEPS[task.type];
      if (!fn) throw new FbError('bad_task', 'Unknown step.');
      return await fn(task, steps);
    } catch (e) {
      const code = e instanceof FbError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: { steps } };
    }
  }

  globalThis.__axisMarketplace = { v: V, run, readChat, readRow };
})();
