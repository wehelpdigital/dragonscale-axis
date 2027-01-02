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
 * 1.14.0: the inbox however Facebook shows it. A row that links to its chat (anywhere on the page
 *          now, not only in its main part), a row that is only pressed (no address: sent with
 *          `open` {name, title}; mp_thread / mp_send with task.open find that row again, press it
 *          and read or answer the chat that opens: on its own page, beside the list or in a small
 *          box, which is closed again after), and Messenger's own "Marketplace" chats
 *          (facebook.com/messages: its "Marketplace" is pressed first; nothing is read before it
 *          is open, so no personal chat is ever taken). Chat boxes left open are closed first.
 *          The step says what the page showed (`seen`) and, when no row was found or the whole
 *          inbox is brought in, sends the page's words (`text`) for the AI on DS AXIS.
 * 1.14.1: a row's time is its last message's ("Is this still available? · 2w"), never the "19m" on the
 *          person's picture (when they were last active: 1.14.0 took that one, so old chats looked new);
 *          a row's picture name (`alt`) is sent for DS AXIS to find the item by; a chat that is read
 *          says which listing it is about (`item`: the link to the listing Facebook shows at its top,
 *          and `top`: its first lines), what the read saw (`seen`), and when no message could be picked
 *          out of it, the chat's words (`text`) for the AI on DS AXIS to read; the listing card at the
 *          top of a chat is never taken for a message.
 * 1.14.2 (2026-12-24): Facebook labels each message for screen readers ("Enter, Message sent 9 December
 *          2026, 04:27 by Lito: Is this still available?"); 1.14.1 sent those lines as the messages,
 *          all of them "yours", with Facebook's own lines among them. When a chat has them they are
 *          its messages: who wrote each one ("by You" or the buyer: `by`), when (`at`, Facebook's words)
 *          and its words only; Facebook's lines (the scam notice, its quick replies, "Sent 7h ago")
 *          are left out. So a reply's check that the buyer did not write again, and that the reply
 *          went, work again. A line behind a dot or a sign ("· Listed on 20/11/2025") is never a
 *          listing's title.
 *
 * 1.15.0 (2026-12-24): the manager keeps things right by itself.
 *  mp_card    on Your listings, each listing DS AXIS names (task.items: its id on Facebook, title, price
 *             and what to do): Renew where Facebook offers it (on the card or in its "..." menu; nothing
 *             is pressed when it does not: "not_offered"), and Mark as sold / Mark as available for the
 *             inventory, Facebook's small window after it answered (its "who bought it" skipped). Each
 *             says how it went: done, not_offered, not_found, unsure or failed. Never "Relist" (on a
 *             sold item it makes a new listing).
 *  mp_buyer   a buyer's Marketplace profile, only looking: the name, rating, number of ratings and the
 *             profile's lines (joined, where they live, how fast they answer, badges) for DS AXIS.
 *  mp_scan    one page as it is drawn (the worker opens Your listings, the inbox, a chat, a listing and
 *             the new listing form in turn), only looking: its lines, buttons, headings and what this
 *             file's readers find on it, for the AI on DS AXIS to see whether they still read it right.
 *  Every step carries the words that AI learned (task.hints): each word list here takes them too
 *  ("Renew" the whole line, "Listed on*" its start, "*waiting for your response" its end, "*sold out*"
 *  inside, by whole words, as DS AXIS's FbmScan::matches). A card says whether Facebook says it
 *  expired or offers its Renew (`expired`), and a chat read gives the buyer's profile (`profile`).
 *
 * 1.16.0 (2026-12-24): mp_send with photos (task.media, downloaded by the worker as mp_list's and handed over
 *          in pieces): they are put into the chat's own photo input (the one beside its message box, never
 *          another on the page), Facebook's previews are waited for (a picture in the box or its "Remove"
 *          button per photo), then the words (when there are any) and Send; it went once the box is empty and
 *          the previews left it (and the words show in the chat). A reply may be photos only. The step says how
 *          many photos Facebook took (`photos`). A chat that does not take photos answers no_photo_box, and
 *          previews that never show photos_not_shown: nothing is sent either way.
 *
 * 1.17.1 (2026-12-24): only the inbox's own chats. Facebook's "New notification" box (bottom left, "Your ad for
 *          ... is scheduled or running", "1m") looked like a chat row to 1.14.0-1.17.0 and came into DS AXIS as a
 *          chat: rows in a notification, a dialog, an alert or a live box are never chats, and when the page's main
 *          part has chat rows, rows outside it (that box, chat heads, the right column) are not read; a row named
 *          like one of Facebook's own (`notChat`: "New notification", "Meta Business Suite"...) is not a chat
 *          either. And an unread chat (the new ones!) starts with Facebook's hidden "Unread" line, which 1.14.0-
 *          1.17.0 took for a menu's word and left the row out: such lines ("Unread", "Active now") are skipped and
 *          make the row unread.
 *
 * 1.21.0 (2027-01-01): only Marketplace chats, never your own. Messenger lists your own chats too, and 1.14.0-1.20.0
 *          at times read them as Marketplace chats: a "Marketplace" heading on the page was taken for its folder being
 *          open, and the list was read right after "Marketplace" was pressed, before Messenger had put its Marketplace
 *          chats in it. Now "Marketplace" is pressed and the list beside it is waited for until it changed, and in
 *          Messenger only a chat named "Buyer · Item" (how Messenger names a Marketplace chat) is read; each row says
 *          whether it was (`dot`). A chat opened from its row must be the one asked for: the row with its item first
 *          (in Messenger never a row without one, which is your own chat with that person), and once open, in Messenger
 *          the chat has to show a Marketplace item (its "Buyer · Item" name, the listing's link, "View buyer's profile"
 *          or Facebook's Marketplace lines), and anywhere no other item in its name; else nothing is read or sent
 *          (wrong_chat). A chat read says whether its name showed the item (`titleSeen`).
 *
 * Facebook's limit messages ("You can't use this feature right now"...) answer fb_limit:
 * DS AXIS stops the Marketplace manager for 12 hours.
 */
(() => {
  const V = 12;
  if (globalThis.__axisMarketplace && globalThis.__axisMarketplace.v >= V) return;
  const fb = globalThis.__axisFacebook;
  if (!fb || !fb.kit) return;
  const {
    FbError, pause, randInt, waitFor, norm, key, letters, visible, shown, ariaOf, textOf, said, says, disabled, clickables, mainEl, dialogs,
    deepest, press, humanPress, glide, gate, notices, caretAtEnd, clearBox, putWords, setValue, fillText, filesFromWorker, fileInput, setFiles,
  } = fb.kit;

  // ---- 1.15.0: the words the AI's check of the pages learned (task.hints, DS AXIS's FbmScan) ----

  let HINTS = {};
  /** As FbmScan::norm on DS AXIS: lower case, letters and digits only, single spaces. */
  const hintNorm = (s) => String(s || '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
  /** As FbmScan::matches: "x" the whole line, "x*" its start, "*x" its end, "*x*" inside, by whole words. */
  function hintMatch(pattern, text) {
    const p = String(pattern || '').trim();
    const pre = p.startsWith('*');
    const suf = p.endsWith('*');
    const core = hintNorm(p.replace(/^[*\s]+|[*\s]+$/g, ''));
    const t = hintNorm(text);
    if (!core || !t) return false;
    if (pre && suf) return (' ' + t + ' ').includes(' ' + core + ' ');
    if (suf) return (t + ' ').startsWith(core + ' ');
    if (pre) return (' ' + t).endsWith(' ' + core);
    return t === core;
  }
  const learned = (list, text) => Array.isArray(HINTS[list]) && HINTS[list].some((p) => hintMatch(p, text));
  /** A word list: the words this file knows (re) and those learned for it on DS AXIS. Only ever used with .test(). */
  const H = (list, re) => ({ test: (s) => re.test(String(s == null ? '' : s)) || learned(list, s), list, re });

  // ---- what Facebook's words say ----

  const LIMIT = /(you can.t use this feature (right )?now|you.?re temporarily (blocked|restricted)|temporarily (blocked|restricted)|this feature is temporarily|we limit how often|you.?ve reached (the |your )?(limit|maximum)|reached the (daily )?limit|limited access to marketplace|your access to marketplace|you can.t (sell|buy|post|list|message) on marketplace|you can.t send messages|restricted from (selling|messaging|marketplace)|misusing this feature|pansamantalang na-?(block|limitahan)|hindi mo (pa )?magagamit ang feature na ito|naabot mo na ang limitasyon)/i;
  const BLOCKED = /(you can.t (reply to|message|send messages to) (this|the) (conversation|person|account)|this person (isn.t|is not) available|can.t receive messages|this account can.t receive|no longer available on messenger|hindi (ka )?(maaaring|puwedeng) (sumagot|magpadala))/i;
  const SELLING = /^(selling|nagbebenta|pagbebenta|benta|ibinebenta)$/i;
  const SEND = H('sendButton', /^(press enter to send|send|ipadala|pindutin ang enter para ipadala|send message)$/i);
  const NEXT = H('nextButton', /^(next|susunod|sunod)$/i);
  const PUBLISH = H('publishButton', /^(publish|i-?publish|ilathala|post|i-?post)$/i);
  const MORE_DETAILS = /^(more details|higit pang (mga )?detalye|iba pang detalye)$/i;
  const YOU_SENT = /^(you sent|you replied|you:|ikaw ay nagpadala|nagpadala ka|ipinadala mo)\b/i;
  /** Facebook's own lines in a chat (never a message). */
  const SYSTEM = H('chatSystemLine', /(started this chat|sinimulan ang (chat|usapan)|view (buyer|seller)('s)? profile|tingnan ang profile|you can now (message|chat)|marked (this|the) (item|listing) as|minarkahan|rate (the )?(buyer|seller)|i-?rate ang|sent a photo|nagpadala ng (larawan|litrato)|this message was (removed|unsent)|unsent a message|binawi|is typing|nagta-?type|^seen|^nakita|^delivered|^sent$|^naipadala$|^active now$|^aktibo ngayon$)/i);
  const TIME_LINE = /^(\d+\s?(s|m|min|mins|h|hr|hrs|d|w|wk|y|yr|mo)s?|just now|now|ngayon|ngayon lang|yesterday|kahapon|\d{1,2}:\d{2}\s?(am|pm|n\.?u\.?|n\.?h\.?)?|(mon|tue|wed|thu|fri|sat|sun)[a-z]*|(lun|mar|miy|huw|biy|sab|lin)[a-z]*|(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2}(,\s*\d{4})?|\d{1,2}\/\d{1,2}(\/\d{2,4})?)$/i;
  const DAY_LINE = /^(today|yesterday|ngayong araw|kahapon|(mon|tue|wed|thu|fri|sat|sun)[a-z]*|(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2}(,\s*\d{4})?)(\s+(at|nang|ng)\s+\d{1,2}:\d{2}\s?(am|pm)?)?$|^\d{1,2}:\d{2}\s?(am|pm)?$/i;
  const THREAD = /\/(?:messages\/(?:e2ee\/)?t|marketplace\/t)\/([A-Za-z0-9._-]+)/;
  const ITEM = /\/marketplace\/item\/(\d+)/;
  /** A listing's id in its links: its page, or "Edit listing" / a seller tool with ?listing_id= (1.13.0). */
  const ITEM_ANY = /\/marketplace\/item\/(\d{5,20})|[?&](?:listing_id|listingID|product_id)=(\d{5,20})/;
  const PRICE = /^(₱|php|p|\$)\s?\d[\d,.]*\s?(k|m)?$|^\d[\d,.]*\s?(₱|php)$|^(free|libre|walang bayad)$/i;
  const MINE_STATUS = H('statusWord', /^(active|available|unavailable|sold|sold out|pending|out of stock|in stock|draft|expired|renew(ed)?|hidden|declined|rejected|not approved|under review|in review|being reviewed|pending review|removed|scheduled|naibenta|nabenta|aktibo|available pa|ibinebenta|nakabinbin|ubos na)$/i);
  const SOLD_BTN = H('soldButton', /^(mark as sold|mark sold|mark out of stock|mark as out of stock|markahan (bilang )?(na )?(naibenta|nabenta)|markahang naibenta)$/i);
  const AVAIL_BTN = H('availableButton', /^(mark as available|mark as in stock|mark available|relist( this item)?|list again|markahan (bilang )?available)$/i);
  /** 1.15.0: the button that only puts a sold listing back on sale (never "Relist": on a sold item it makes a new listing). */
  const AVAIL_ONLY = H('availableButton', /^(mark as available|mark as in stock|mark available|markahan (bilang )?available)$/i);
  /** 1.15.0: a card's line saying the listing expired (Facebook shows it to nobody until it is renewed). */
  const EXPIRED = H('expiredLine', /^(expired|this listing (has )?expired|your listing (has )?expired|listing expired|expired listing|nag-?expire( na)?|expired na)\b|\b(has|have) expired\b|\b(listing|item) (is )?expired\b/i);
  /** 1.15.0: the button that renews a listing (on the card or in its "..." menu). */
  const RENEW_BTN = H('renewButton', /^(renew|renew listing|renew now|renew this listing|i-?renew( ang listing)?)$/i);
  /** 1.15.0: the button that confirms in Facebook's small window after a press. */
  const CONFIRM_BTN = H('confirmButton', /^(renew|renew listing|confirm|ok|okay|done|yes|mark as sold|mark as available|mark sold|mark available|continue|update|kumpirmahin|oo|sige|tapos na|ituloy)$/i);
  /** 1.15.0: the window's "who bought it" left unanswered. */
  const SKIP_BTN = /^(skip|not now|someone else|someone not on facebook|i sold it somewhere else|sold (it )?elsewhere|not on facebook|i.d rather not say|laktawan|hindi ngayon|ibang tao)$/i;
  /** 1.15.0: a card's "..." menu. */
  const MORE_BTN = /^(more|more options|see more options|more options for .+|more actions|actions for .+|higit pa|iba pang (mga )?opsyon( para sa .+)?)$/i;
  const RENEWED = /(listing (has been |was )?renewed|renewed your listing|your listing is (active|live|visible) again|na-?renew na)/i;
  /** 1.15.0: the link in a chat to the buyer's profile. */
  const PROFILE_LINK = H('profileLink', /^(view (buyer|seller)('s)? profile|view (marketplace )?profile|see profile|visit profile|tingnan ang profile( ng (mamimili|nagbebenta))?)$/i);
  const CARD_WORDS = /^(mark as sold|mark as available|mark as in stock|mark out of stock|share|boost listing|boost|promote|renew( listing)?|edit( listing)?|more|see more|delete( listing)?|relist|list again|view listing|i-?share|i-?boost|i-?edit|i-?renew|tingnan|higit pa|mark as pending|mark as unavailable|list in more places|share listing|more options|manage listing|see (listing )?insights|boost listing|promote listing|clicks on listing|\d[\d,.]*\s*k?\s+(clicks?|views?|saves?|messages?|people)( on (your )?listing)?|listing (insights|performance))$/i;
  const LISTED = /^(listed|posted|nai-?lista|ipinost)\b/i;
  /** Facebook's own lines on a card of Your listings, never its title (1.13.4: "Tip: Renew your listing?"). */
  // 1.15.0: also a card's "Promote now" / "Promote again" button (taken for a title on DS AXIS), and the words learned there
  const NOT_TITLE = H('notTitle', /^(tip\b|ⓘ|renew your listing|keep your listings up to date|marking items as sold|promotion (completed|ended|running|active)|promoted\b|boosted\b|(listed|posted|nai-?lista|ipinost)\b|this listing (is|was|will)|your listing (is|was|will|has)|we (removed|limited)|needs attention|i-?renew|(promote|boost|i-?promote|i-?boost)( (now|again|it|listing|this listing|ngayon|ulit))?$|renew( listing| now)?$|relist( this item)?$|mark as (sold|available|pending|in stock|out of stock)$|share$|edit listing$|more options\b)/i);
  // 1.14.2: also behind a dot or a sign ("· Listed on 20/11/2025")
  const notTitle = (l) => NOT_TITLE.test(String(l || '').replace(/^[^\p{L}\p{N}ⓘ]+/u, ''));
  /** 1.13.2: a seller's own controls, on a card of "Your listings" or on the listing's page (never on someone else's listing). */
  const SELLER_BTN = H('sellerControl', /^(mark as (sold|available|pending|in stock|out of stock|unavailable)|mark (sold|available)|edit( listing)?|boost( listing)?|promote( listing)?|renew( listing)?|relist( this item)?|list again|delete( listing)?|(see )?(listing )?insights|manage listing|more options for .+|i-?edit( ang listing)?|i-?boost|i-?renew|i-?delete|burahin( ang listing)?|markahan(g)? .+)$/i);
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

  /*
   * 1.14.0: Facebook shows the Marketplace chats in more than one way, and each is read: rows that
   * link to their chat (its address), rows that are only pressed (no address: the chat opens beside
   * the list or in a small chat box at the bottom), and Messenger's own "Marketplace" chats
   * (facebook.com/messages). 1.13.x only knew the first, inside the page's main part.
   */
  const isMessenger = () => /^\/messages(\/|$)/i.test(location.pathname);
  /** The part of a chat with its messages (Facebook names it so for screen readers). */
  const MSG_BOX = '[aria-label^="Messages in conversation" i], [aria-label^="Mga mensahe sa pag-uusap" i]';
  const inChat = (el) => !!el.closest(MSG_BOX);
  const SELLING_TAB = H('sellingTab', /^(selling|nagbebenta|pagbebenta|benta|ibinebenta)(\s*\(?\d+\)?)?$/i);
  /** A menu's or a tab's words (never a chat's row). */
  const MENU_WORD = /^(browse all|notifications|inbox|marketplace access|buying|selling|create new listing|seller dashboard|your listings|your account|marketplace|chats|messages|message requests|requests|archived( chats)?|archive|unread|all|groups|communities|see all|settings|filters|categories|today.s picks|mga chat|mga mensahe|mga kahilingan|lahat|hindi pa nababasa)$/i;
  /** 1.17.1: a row's lines that are its state, not its words (Facebook's hidden "Unread" comes first on an unread chat's row). */
  const ROW_NOISE = /^(unread|unread message|unread messages|new message|hindi pa nababasa|hindi pa nabasa|bagong mensahe|active now|aktibo ngayon|marketplace)$/i;
  const UNREAD_LINE = /^(unread|unread messages?|new message|hindi pa nababasa|hindi pa nabasa|bagong mensahe)$/i;
  /** 1.17.1: a "row" named like one of Facebook's own boxes (its notifications, its business tools), never a buyer. */
  const NOT_CHAT = H('notChat', /^((\d+\s+)?(new|unread|bagong)\s+)?(notifications?|abiso|mga abiso)$|^(facebook|meta|messenger|facebook marketplace|marketplace|meta business suite|business suite|meta for business|ads manager|meta ads|facebook ads|meta verified|facebook pay|meta pay|facebook security|security alert)$/i);
  /** 1.17.1: boxes on the page that are never the chat list (Facebook's notifications pop up in one at the bottom left). */
  const NOT_LIST = '[role="banner"], [role="navigation"], [role="dialog"], [role="alertdialog"], [role="alert"], [role="status"], [aria-live="polite"], [aria-live="assertive"], '
    + '[aria-label*="notification" i], [aria-label*="abiso" i]';
  const CLOSE_CHAT = /^(close chat|close conversation|isara ang chat|isara ang usapan)$/i;
  const MP_ENTRY = /^marketplace$/i;
  const NO_CHATS = /(no (messages|chats|conversations)( yet)?|you don.t have any (messages|chats|conversations)|walang (mga )?(mensahe|chat|usapan))/i;

  const threadLinks = (scope) => Array.from((scope || document).querySelectorAll('a[href*="/t/"]'))
    .filter((a) => THREAD.test(String(a.getAttribute('href') || '')) && visible(a) && !a.closest('[role="banner"]') && !inChat(a));

  function threadUrl(a) {
    let u;
    try { u = new URL(a.getAttribute('href'), location.origin); } catch (e) { return null; }
    const m = u.pathname.match(THREAD);
    if (!m) return null;
    return { key: m[1], url: 'https://www.facebook.com' + u.pathname.replace(/\/?$/, '/') };
  }

  /** The page's own address when it is a chat's (the chat opened on its own page). */
  function pageThread() {
    const m = location.pathname.match(THREAD);
    return m ? { key: m[1], url: 'https://www.facebook.com' + location.pathname.replace(/\/?$/, '/') } : null;
  }

  /** A short fixed name for a chat with no address of its own, from its buyer and item. */
  const hashOf = (s) => {
    let a = 5381;
    let b = 52711;
    for (let i = 0; i < s.length; i++) { const c = s.charCodeAt(i); a = Math.imul(a, 33) ^ c; b = Math.imul(b, 31) ^ c; }
    return (a >>> 0).toString(36) + (b >>> 0).toString(36);
  };

  /** The words of a chat row, line by line, without its time ("2h", "Yesterday"). */
  function rowLines(a) {
    return String(a.innerText || '').split(/\n+/).map(norm).filter((l) => l && !TIME_LINE.test(l) && l !== '·' && !ROW_NOISE.test(l));
  }

  /** Is the row's last line in bold (Facebook's unread chats), or does it say "unread"? */
  function rowUnread(a, last) {
    if (/unread|hindi pa nababasa|bagong mensahe/i.test(ariaOf(a) + ' ' + Array.from(a.querySelectorAll('[aria-label]')).map(ariaOf).join(' '))) return true;
    // (1.17.1) Facebook's hidden "Unread" line on the row
    if (String(a.innerText || '').split(/\n+/).map(norm).some((l) => UNREAD_LINE.test(l))) return true;
    if (!last) return false;
    const el = deepest(Array.from(a.querySelectorAll('span, div')).filter((x) => norm(x.innerText).startsWith(last.slice(0, 20))));
    return el.some((x) => Number(getComputedStyle(x).fontWeight) >= 600);
  }

  /**
   * The row's time ("2h", "Dec 5"): the one after a "·" at the end of a line (its last message's,
   * "Is this still available? · 2w"), else the last line of its own after the row's first words.
   * 1.14.1: never a time before them: "19m" on the person's picture is when they were last active.
   */
  function rowWhen(a) {
    const all = String(a.innerText || '').split(/\n+/).map(norm).filter((l) => l && !ROW_NOISE.test(l));
    for (let i = all.length - 1; i >= 0; i--) {
      const m = all[i].match(/\s+·\s+([^·]{1,16})$/);
      if (m && TIME_LINE.test(norm(m[1]))) return norm(m[1]);
    }
    const first = all.findIndex((l) => !TIME_LINE.test(l));
    const own = first < 0 ? [] : all.filter((l, i) => i > first && TIME_LINE.test(l));
    return own.length ? own[own.length - 1] : '';
  }

  /** 1.14.1: the name of a row's picture (Facebook names an item's photo by the item, at times): one that is not the buyer's name. */
  function rowAlt(el, name) {
    for (const img of el.querySelectorAll('img[alt]')) {
      const a = norm(img.getAttribute('alt'));
      if (a.length >= 3 && a.length <= 200 && !sameName(a, name) && !/^(profile picture|larawan|photo|image|picture|may be an image|maaaring larawan)/i.test(a)) return a;
    }
    return '';
  }

  /** A row's buyer, item, last line, time and unread mark ({name, title, snippet, when, unread}), or null. */
  function parseRow(el) {
    const when = rowWhen(el);
    const lines = rowLines(el);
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
    // (1.21.0) dot: the first line is "Buyer · Item", the way Messenger names a Marketplace chat (never your own chats)
    return { name: name.slice(0, 160), title: title.slice(0, 200), snippet: snippet.slice(0, 300), unread: rowUnread(el, snippet), when: when.slice(0, 40), alt: rowAlt(el, name).slice(0, 200),
      dot: parts.length >= 2 && letters(parts.slice(1).join(' ')).length >= 2 };
  }

  /** (1.13.x's way, kept for DS AXIS's tests) a row that links to its chat. */
  function readRow(a, role) {
    const t = threadUrl(a);
    const p = t ? parseRow(a) : null;
    return p ? Object.assign(p, { key: t.key, url: t.url, role }) : null;
  }

  /**
   * Does this look like one chat in a list (1.14.0)? Two to eight lines, a time ("2h", "Dec 5",
   * "12/03"), a picture (the buyer's or the item's), and not a menu's words. Its lines, or null.
   */
  function rowShape(el) {
    const raw = String(el.innerText || '');
    if (raw.length < 3 || raw.length > 600) return null;
    // (1.17.1) without its state lines: an unread chat's row starts with Facebook's hidden "Unread"
    const all = raw.split(/\n+/).map(norm).filter((l) => l && !ROW_NOISE.test(l));
    if (all.length < 2 || all.length > 8 || MENU_WORD.test(all[0]) || SELLING_TAB.test(all[0]) || NOT_CHAT.test(all[0].split(/\s+·\s+/)[0])) return null;
    const timed = all.some((l) => TIME_LINE.test(l)) || all.some((l) => { const m = l.match(/\s·\s+([^·]{1,16})$/); return m && TIME_LINE.test(norm(m[1])); });
    if (!timed) return null;
    const pic = Array.from(el.querySelectorAll('img, svg image, [style*="background-image"]')).some((p) => { const r = p.getBoundingClientRect(); return r.width >= 20 && r.height >= 20; });
    return pic ? all : null;
  }

  const ROW_SEL = '[role="row"], [role="listitem"], [role="gridcell"], [role="link"], [role="button"], [role="option"], [role="menuitem"], [role="article"], a[href], li';

  /**
   * The chat rows that look like one (the innermost of rows in rows), outside the top bar, the side menu,
   * any open chat and (1.17.1) Facebook's notification boxes, dialogs and alerts.
   */
  function rowCandidates(root) {
    const out = [];
    for (const el of root.querySelectorAll(ROW_SEL)) {
      if (!visible(el) || el.closest(NOT_LIST) || inChat(el)) continue;
      if (rowShape(el)) out.push(el);
    }
    return deepest(out);
  }

  /** 1.17.1: the chat rows of the inbox: those in the page's main part when it has any (never a box that pops up over the page). */
  function listCandidates() {
    const main = document.querySelector('[role="main"]');
    const inMain = main ? rowCandidates(main) : [];
    return inMain.length ? inMain : rowCandidates(document.body);
  }

  const linkIn = (el) => {
    const hrefOk = (a) => a && THREAD.test(String(a.getAttribute('href') || ''));
    if (el.matches('a[href]') && hrefOk(el)) return el;
    const inner = Array.from(el.querySelectorAll('a[href*="/t/"]')).find(hrefOk);
    if (inner) return inner;
    const up = el.closest('a[href]');
    return hrefOk(up) ? up : null;
  };

  /**
   * The chats on the page: [{el, link}] (link: the chat's address, or null for a row that is only
   * pressed). Messenger: the list beside the open chat (only once its "Marketplace" chats are open);
   * else the inbox's rows, with or without their address.
   */
  function inboxRows(kind) {
    if (kind === 'messenger') {
      // a chat's row: a person's name (never the side bar's "Chats" or "Marketplace" buttons, which link to a chat too)
      return threadLinks(document).filter((a) => {
        if (a.closest('[role="main"], [role="complementary"]') || MENU_WORD.test(norm(ariaOf(a)))) return false;
        const p = parseRow(a);
        return !!p && letters(p.name).replace(/\d+/g, '').length >= 2 && !MENU_WORD.test(p.name);
      }).map((a) => ({ el: a, link: a }));
    }
    const rows = [];
    const used = new Set();
    const cands = listCandidates();
    for (const el of cands) {
      const link = linkIn(el);
      if (link) used.add(link);
      rows.push({ el, link });
    }
    // (1.17.1) links to chats: in the main part when the rows are there, never in a notification box or a dialog
    const main = document.querySelector('[role="main"]');
    const inMain = !!main && cands.some((el) => main.contains(el));
    for (const a of threadLinks(document).filter((x) => !x.closest('[role="navigation"], [role="complementary"]') && !x.closest(NOT_LIST) && (!inMain || main.contains(x)))) {
      if (!used.has(a) && !rows.some((r) => r.el.contains(a) || a.contains(r.el))) rows.push({ el: a, link: a });
    }
    return rows;
  }

  /** One chat from its row: its address and key, or (no address) a key from its buyer and item and how to find its row again. */
  function readAny(row, role) {
    const p = parseRow(row.el);
    if (!p || NOT_CHAT.test(p.name)) return null;
    if (row.link) {
      const t = threadUrl(row.link);
      return t ? Object.assign(p, { key: t.key, url: t.url, role }) : null;
    }
    if (!p.name) return null;
    return Object.assign(p, { key: 'p-' + hashOf(letters(p.name) + '|' + letters(p.title)), url: '', role, open: { name: p.name, title: p.title } });
  }

  const selected = (el) => ['aria-selected', 'aria-pressed', 'aria-current'].some((k) => /^(true|page)$/.test(String(el.getAttribute(k) || '')));

  /** The inbox's "Selling" tab (never the side menu's "Selling", which opens Your listings). */
  function sellingTab() {
    const pool = Array.from(document.querySelectorAll('[role="tab"]')).filter(visible).concat(clickables(mainEl()));
    return pool.find((el) => !el.closest('[role="banner"], [role="navigation"]') && !/\/marketplace\/you/i.test(String(el.getAttribute('href') || '')) && SELLING_TAB.test(norm(said(el)))) || null;
  }

  async function openSelling(steps) {
    const tab = sellingTab();
    if (!tab) return '';
    if (!selected(tab)) {
      await humanPress(tab);
      await pause(1500, 3000);
      steps.push('Opened "Selling"');
    }
    return 'selling';
  }

  /** Chat boxes left open at the bottom of the page: closed first (they hold other chats). */
  async function closeChats(steps, only) {
    const buttons = Array.from((only || document).querySelectorAll('[aria-label]'))
      .filter((el) => CLOSE_CHAT.test(ariaOf(el)) && visible(el) && !el.closest('[role="banner"]')).slice(0, 6);
    for (const b of buttons) {
      await humanPress(b.closest('[role="button"], button') || b);
      await pause(300, 800);
    }
    if (buttons.length && steps) steps.push('Closed ' + buttons.length + ' chat box(es)');
  }

  /** 1.21.0: the "Marketplace" headings shown now (outside the top bar and the open chat). */
  const mpHeads = () => Array.from(document.querySelectorAll('h1, h2, h3, [role="heading"]')).filter((h) => visible(h) && !h.closest('[role="banner"], [role="main"]') && MP_ENTRY.test(textOf(h)));
  /** 1.21.0: the chats Messenger lists beside the open chat now (their addresses). */
  const listedChats = () => new Set(threadLinks(document).filter((a) => !a.closest('[role="main"], [role="complementary"]')).map((a) => String(a.getAttribute('href') || '')));

  /**
   * Messenger's "Marketplace" chats are open: its address, the entry pressed, or (1.21.0) a "Marketplace" heading
   * that was not there before it was pressed (1.14.0-1.20.0 took any such heading, there before the press too).
   */
  function folderOpen(entry, headsBefore) {
    if (/marketplace/i.test(location.pathname)) return true;
    if (entry && entry.isConnected && selected(entry)) return true;
    return !!headsBefore && mpHeads().some((h) => !headsBefore.has(h));
  }

  /** Messenger's "Marketplace" (beside or above its chats), never the top bar's Marketplace. */
  function folderEntry() {
    return Array.from(document.querySelectorAll('a[href], [role="link"], [role="button"], [role="tab"], [role="menuitem"], [role="option"], [role="row"]'))
      .filter((el) => visible(el) && !el.closest('[role="banner"], [role="main"]'))
      .find((el) => {
        const h = String(el.getAttribute('href') || '');
        if (h && /^(https:\/\/(www\.|web\.)?facebook\.com)?\/marketplace\/?(\?|#|$)/i.test(h)) return false;
        return MP_ENTRY.test(ariaOf(el)) || MP_ENTRY.test((linesOf(el)[0] || ''));
      }) || null;
  }

  /**
   * Messenger's "Marketplace" pressed, and (1.21.0) its chats waited for: the list beside it changed (a chat that was
   * not there, most of them gone, or none left). 1.14.0-1.20.0 read the list right after the press, which at times was
   * still all your own chats.
   */
  async function messengerFolder(steps) {
    if (/marketplace/i.test(location.pathname)) return true;
    const entry = folderEntry();
    if (!entry) return false;
    if (selected(entry)) return true;
    const headsBefore = new Set(mpHeads());
    const before = listedChats();
    await humanPress(entry);
    const ok = await waitFor(() => folderOpen(entry, headsBefore), 10000, 500);
    if (!ok) return false;
    const changed = await waitFor(() => {
      const now = listedChats();
      if (!before.size || !now.size) return true;
      let kept = 0;
      for (const h of now) if (before.has(h)) kept++;
      return kept < now.size || kept <= before.size / 2;
    }, 9000, 500);
    steps.push(changed ? 'Opened Messenger\'s "Marketplace" chats' : 'Opened Messenger\'s "Marketplace" (its list looked as before: only Marketplace chats are read)');
    await pause(1200, 2400);
    return true;
  }

  /** What the inbox page showed, for DS AXIS to say when no chat was found. */
  function inboxSeen(kind, extra) {
    const main = document.querySelector('[role="main"]');
    return Object.assign({
      kind,
      path: location.pathname.slice(0, 120),
      links: threadLinks(document).length,
      rows: kind === 'messenger' ? 0 : listCandidates().length,
      tabs: Array.from(document.querySelectorAll('[role="tab"]')).filter(visible).map(textOf).filter(Boolean).slice(0, 8).map((t) => t.slice(0, 30)),
      heads: Array.from(document.querySelectorAll('h1, h2, [role="heading"]')).filter((h) => shown(h) && !h.closest('[role="banner"]')).map(textOf).filter(Boolean).slice(0, 6).map((t) => t.slice(0, 60)),
      words: norm(textOf(main || document.body)).slice(0, 300),
    }, extra || {});
  }

  async function pageLoaded(what) {
    const ok = await waitFor(() => { gate(); return norm((document.body && document.body.innerText) || '').length > 40; }, 20000, 500);
    if (!ok) {
      gate();
      throw new FbError('page_not_loaded', 'The ' + what + ' did not show anything to read.');
    }
    checkLimit();
    await pause(1200, 2500);
  }

  /** The scrolling box of the chat list (or null: the page itself scrolls). */
  function listScroller(rows) {
    for (let el = rows[0] && rows[0].el; el && el !== document.body; el = el.parentElement) {
      if (el.scrollHeight > el.clientHeight + 40 && /(auto|scroll)/.test(getComputedStyle(el).overflowY)) return el;
    }
    return null;
  }

  async function scrollRows(scroller) {
    if (scroller) {
      const dy = randInt(500, 900);
      const n = randInt(6, 12);
      for (let i = 0; i < n; i++) { scroller.scrollBy(0, dy / n); await pause(16, 40); }
    } else {
      await glide(randInt(500, 900));
    }
    await pause(1200, 2400);
  }

  async function inbox(task, steps) {
    await pageLoaded('Marketplace inbox');
    await closeChats(steps);
    const kind = isMessenger() ? 'messenger' : 'inbox';
    let folder = null;
    if (kind === 'messenger') {
      folder = await messengerFolder(steps);
      if (!folder) {
        steps.push('Messenger\'s "Marketplace" chats did not open: nothing read');
        return { ok: true, result: { threads: [], source: kind, seen: inboxSeen(kind, { folder: false }), text: '', steps } };
      }
    }
    // Selling: the chats about what you sell (Messenger's Marketplace chats may have the tab too)
    const role = await openSelling(steps);
    await waitFor(() => inboxRows(kind).length > 0 || NO_CHATS.test(pageText()), 15000, 700);
    checkLimit();
    // (1.13.0) the whole inbox when DS AXIS brings in what is there already
    const max = Math.max(1, Math.min(task.import ? 300 : 80, Number(task.max) || 40));
    const scrolls = task.import ? 45 : 4;
    const found = new Map();
    // (1.21.0) Messenger's chats that are not Marketplace ones (no "Buyer · Item"): your own, never read
    const own = new Set();
    const collect = () => {
      for (const row of inboxRows(kind)) {
        const r = readAny(row, role);
        if (!r || found.has(r.key)) continue;
        if (kind === 'messenger' && !r.dot) { own.add(r.key); continue; }
        found.set(r.key, r);
      }
    };
    collect();
    const scroller = listScroller(inboxRows(kind));
    let still = 0;
    let words = kind === 'inbox' ? shownLines() : [];
    for (let i = 0; i < scrolls && found.size < max; i++) {
      const before = found.size;
      const had = words.length;
      await scrollRows(scroller);
      collect();
      if (kind === 'inbox' && words.join('\n').length < 30000) words = mergeLines(words, shownLines());
      // (the whole inbox: Facebook may take a moment to add the next chats)
      if (found.size === before && words.length === had && (!task.import || ++still >= 2)) break;
      if (found.size > before || words.length > had) still = 0;
    }
    const threads = Array.from(found.values()).slice(0, max);
    const bare = threads.filter((t) => !t.url).length;
    steps.push('Read ' + threads.length + ' chat(s)' + (bare ? ' (' + bare + ' without an address: each is opened from its row)' : '') + (own.size ? '; left out ' + own.size + ' of your own chat(s) (no Marketplace item)' : ''));
    // the page's words for the AI on DS AXIS, when bringing everything in or when no row was found
    const text = kind === 'inbox' && (task.import || !threads.length) ? words.join('\n').slice(0, 30000) : '';
    return { ok: true, result: { threads, source: kind, seen: inboxSeen(kind, { folder, role, found: threads.length, bare, own: own.size }), text, steps } };
  }

  // ---- one chat ----

  /** 1.14.0: the chat opened by pressing its row (beside the list, or a small box): null when the chat is the page itself. */
  let chatBox = null;
  const chatRoot = () => (chatBox && chatBox.isConnected ? chatBox : mainEl());
  const msgBoxes = () => Array.from(document.querySelectorAll(MSG_BOX)).filter(visible);
  const editors = () => Array.from(document.querySelectorAll('[contenteditable="true"]')).filter((el) => shown(el) && !el.closest('[role="banner"]'));

  /** The box around a chat's messages and its message box (from either). */
  function boxAround(start) {
    // (the smallest box with both: a small chat box may sit right in the page's body)
    for (let el = start, i = 0; el && el !== document.body && i < 16; el = el.parentElement, i++) {
      const editor = el.matches('[contenteditable="true"]') || el.querySelector('[contenteditable="true"]');
      const msgs = el.matches(MSG_BOX) || el.querySelector(MSG_BOX) || el.querySelector('[role="row"]') || el.querySelectorAll('[dir="auto"]').length >= 4;
      if (editor && msgs) return el;
    }
    return start.closest(MSG_BOX) || start;
  }

  /** Two names for the same: the same letters, or one the start of the other (a row cut it short). */
  function sameName(a, b) {
    const x = letters(a);
    const y = letters(b);
    return !!x && !!y && (x === y || (Math.min(x.length, y.length) >= 6 && (x.startsWith(y) || y.startsWith(x))));
  }

  /**
   * The row of the chat with this buyer (about this item): by its words, else the smallest thing to press that shows them.
   * 1.21.0: the row with its item first; one that shows no item only on the inbox page, never in Messenger (there it is
   * your own chat with the same person).
   */
  function findRow(want, kind) {
    const same = inboxRows(kind).map((row) => ({ row, p: parseRow(row.el) })).filter((x) => x.p && sameName(x.p.name, want.name));
    const hit = same.find((x) => (want.title ? !!x.p.title && sameName(x.p.title, want.title) : (kind !== 'messenger' || x.p.dot)))
      || (kind !== 'messenger' ? same.find((x) => !want.title || !x.p.title) : null);
    if (hit) return hit.row;
    const name = letters(want.name);
    const title = letters(want.title).slice(0, 24);
    if (kind === 'messenger' && !title) return null;
    const hits = clickables(document.body).concat(Array.from(document.querySelectorAll('[role="row"], [role="listitem"], a[href]')).filter(visible))
      .filter((el) => !el.closest('[role="banner"], [role="navigation"]') && !inChat(el) && String(el.innerText || '').length < 600)
      .filter((el) => { const t = letters(el.innerText); return t.includes(name) && (!title || t.includes(title)); });
    const d = deepest(hits);
    return d.length ? { el: d[0], link: linkIn(d[0]) } : null;
  }

  const pressTarget = (el) => (el.matches('a[href], [role="link"], [role="button"], [role="row"], [role="option"], [role="menuitem"], button') ? el : clickables(el)[0] || el);

  /**
   * 1.14.0: a chat with no address of its own (task.open {name, title}): the inbox is open in the
   * tab; its row is found (scrolling down for it) and pressed like a person, and the chat that
   * opens (its own page, beside the list, or a small box) is the one read or answered. Its address
   * when Facebook shows one then, else ''.
   */
  async function openRow(task, steps) {
    const want = { name: norm(task.open && task.open.name), title: norm(task.open && task.open.title) };
    if (!want.name) throw new FbError('bad_task', 'The chat to open has no buyer\'s name.');
    await pageLoaded('Marketplace inbox');
    await closeChats(steps);
    const kind = isMessenger() ? 'messenger' : 'inbox';
    if (kind === 'messenger' && !await messengerFolder(steps)) throw new FbError('page_not_loaded', 'Messenger\'s "Marketplace" chats did not open.');
    if (task.open.role !== 'buying') await openSelling(steps);
    await waitFor(() => inboxRows(kind).length > 0 || findRow(want, kind), 15000, 700);
    let row = findRow(want, kind);
    const scroller = listScroller(inboxRows(kind));
    for (let i = 0; i < 25 && !row; i++) {
      await scrollRows(scroller);
      row = findRow(want, kind);
    }
    checkLimit();
    if (!row) throw new FbError('not_found', 'The chat with ' + want.name + ' is not in your Marketplace inbox any more.');
    const before = { path: location.pathname, boxes: new Set(msgBoxes()), editors: new Set(editors()) };
    const fresh = () => msgBoxes().find((x) => !before.boxes.has(x)) || editors().find((x) => !before.editors.has(x)) || null;
    let got = null;
    for (let attempt = 0; attempt < 2 && row && !got; attempt++) {
      // into view first: a long list is drawn again as it scrolls, so the row is found again as it is then
      (row.link || pressTarget(row.el)).scrollIntoView({ block: 'center', inline: 'nearest' });
      await pause(900, 1700);
      row = findRow(want, kind) || row;
      const target = row.link || pressTarget(row.el);
      if (!target.isConnected) { row = findRow(want, kind); continue; }
      await humanPress(target);
      if (!attempt) steps.push('Opened the chat with ' + want.name.slice(0, 60));
      got = await waitFor(() => (location.pathname !== before.path && THREAD.test(location.pathname) ? 'page' : fresh()), attempt ? 12000 : 8000, 500);
      if (!got) row = findRow(want, kind);
    }
    if (!got) throw new FbError('page_not_loaded', 'The chat with ' + want.name + ' did not open when its row was pressed.');
    // its own page: the chat is there (beside the list when the list stays)
    const el = got === 'page' ? await waitFor(fresh, 4000, 400) : got;
    chatBox = el ? boxAround(el) : null;
    // 1.21.0: the chat that opened is the one asked for (never your own chat with the same person): nothing read or sent in another
    await pause(600, 1200);
    const wrong = otherChat(want, kind);
    if (wrong) {
      await closeBox();
      throw new FbError('wrong_chat', wrong);
    }
    const own = pageThread() || (chatBox ? (Array.from(chatBox.querySelectorAll('a[href*="/t/"]')).map(threadUrl).find(Boolean) || null) : null) || (row.link ? threadUrl(row.link) : null);
    await pause(1200, 2400);
    return own ? own.url : '';
  }

  /** The chat's small box at the bottom of the page is closed again once done (never the page itself). */
  async function closeBox() {
    if (!chatBox || !chatBox.isConnected || chatBox.closest('[role="main"]')) return;
    for (let el = chatBox, i = 0; el && el !== document.body && i < 4; el = el.parentElement, i++) {
      const b = Array.from(el.querySelectorAll('[aria-label]')).find((x) => CLOSE_CHAT.test(ariaOf(x)) && visible(x));
      if (b) { await humanPress(b.closest('[role="button"], button') || b); await pause(400, 900); return; }
    }
  }

  /** The column with the chat's messages. */
  function chatScope() {
    if (chatBox && chatBox.isConnected) {
      return chatBox.matches(MSG_BOX) ? chatBox : (chatBox.querySelector(MSG_BOX) || chatBox.querySelector('[role="grid"]') || chatBox);
    }
    return mainEl().querySelector(MSG_BOX) || document.querySelector(MSG_BOX) || document.querySelector('[role="main"] [role="grid"]') || mainEl();
  }

  /** The buyer's name and the item, from the chat's header ("Maria Santos · Rice thresher"). */
  function header(task) {
    const heads = Array.from(chatRoot().querySelectorAll('h1, h2, h3, [role="heading"]')).filter(visible).map(textOf)
      .filter((t) => t && t.length < 200 && !/^(chats|marketplace|messages|mga chat|mga mensahe|inbox)$/i.test(t));
    const top = heads[0] || '';
    const parts = top.split(/\s+·\s+/);
    const known = String(task.buyerName || (task.open && task.open.name) || '');
    // (1.21.0) seen: the item is in the chat's own name, not the one DS AXIS gave
    return parts.length >= 2 ? { name: parts[0], title: parts.slice(1).join(' · '), seen: true } : { name: top || known, title: String((task.open && task.open.title) || ''), seen: false };
  }

  /**
   * 1.21.0: the chat open now shows it is a Marketplace chat: the item in its name ("Buyer · Item"), the link to the
   * listing, a "View buyer's profile", or one of Facebook's Marketplace lines (its scam notice, "... started this chat").
   */
  function marketplaceChat(h) {
    if (h.seen || chatItem()) return true;
    const pane = chatPane();
    if (Array.from(pane.querySelectorAll('a[href], [role="link"], [role="button"]')).some((a) => PROFILE_LINK.test(norm(ariaOf(a) || textOf(a))))) return true;
    return linesOf(pane).slice(0, 80).some((l) => FB_LINE.test(l));
  }

  /** 1.21.0: the open chat's name as its own part of the page shows it (a "Buyer · Item" heading first): {name, title, seen}. */
  function paneHead() {
    const heads = Array.from(chatPane().querySelectorAll('h1, h2, h3, [role="heading"]')).filter(visible).map(textOf)
      .filter((t) => t && t.length < 200 && !/^(chats|marketplace|messages|mga chat|mga mensahe|inbox)$/i.test(t));
    const dotted = heads.find((t) => /\s·\s/.test(t));
    if (!dotted) return { name: heads[0] || '', title: '', seen: false };
    const parts = dotted.split(/\s+·\s+/);
    return { name: parts[0], title: parts.slice(1).join(' · '), seen: true };
  }

  /**
   * 1.21.0: why the chat open now is not the one asked for ({name, title}), or '' when it is (or it cannot be told).
   * In Messenger, where your own chats are too (the inbox page holds Marketplace chats only, and a row's second line
   * there is not always its item).
   */
  function otherChat(want, kind) {
    if (kind !== 'messenger') return '';
    const h = paneHead();
    if (h.seen && want.title && !sameName(h.title, want.title) && !letters(h.title).includes(letters(want.title).slice(0, 24))) {
      return 'Another chat opened (' + (h.name + ' · ' + h.title).slice(0, 120) + '), not the one about ' + want.title.slice(0, 80) + ': nothing was read or sent.';
    }
    if (!marketplaceChat(h)) {
      return 'The chat that opened (' + (h.name || 'no name').slice(0, 80) + ') shows no Marketplace item: it may be your own chat with ' + want.name.slice(0, 60) + '. Nothing was read or sent.';
    }
    return '';
  }

  /** The link to the listing a Marketplace chat shows at its top (1.14.1: never a message). */
  const ITEM_LINK = 'a[href*="/marketplace/item/"]';

  /** The text of a message row: its last outermost dir="auto" block, without Facebook's own lines. */
  function bubbleOf(row) {
    if (row.closest(ITEM_LINK)) return null;
    const blocks = Array.from(row.querySelectorAll('[dir="auto"]')).filter((el) => !el.parentElement || !el.parentElement.closest('[dir="auto"]'))
      .filter((el) => norm(el.innerText).length > 0 && visible(el) && !el.closest('[contenteditable="true"]') && !el.closest(ITEM_LINK));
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

  /** 1.14.2: Facebook's screen-reader line for one message, and the lines in a chat that are Facebook's own. */
  const SPOKEN = /^(?:enter\s*,\s*)?message sent\s+(.+?)\s+by\s+(.+?):\s*([\s\S]*)$/i;
  const YOU_NAME = /^(you|ikaw|ikaw mismo|ako)$/i;
  const FB_LINE = H('chatSystemLine', /^(one rich content attachment attached|to help identify and reduce scams|beware of (common )?scams|.{1,120}\bis waiting for your response\b|you marked (the|this|your) listing as\b|.{1,120}\bmarked (the|this) listing as\b|.{1,120} (started|created) this chat\b)/i);

  /** 1.14.2: when the chat has Facebook's screen-reader lines, they are its messages: {from, text, at, by}; else as read. */
  function spokenOnly(messages) {
    const said = messages.map((m) => String(m.text || '').match(SPOKEN));
    if (!said.some(Boolean)) return messages;
    const out = [];
    for (const s of said) {
      if (!s) continue;
      const text = s[3].trim();
      if (!text || FB_LINE.test(text)) continue;
      const you = YOU_NAME.test(s[2].trim());
      const m = { from: you ? 'me' : 'them', text: text.slice(0, 4000), at: s[1].trim().slice(0, 60), by: you ? 'You' : s[2].trim().slice(0, 160) };
      const last = out[out.length - 1];
      if (last && last.from === m.from && last.text === m.text && last.at === m.at) continue;
      out.push(m);
    }
    return out;
  }

  /** The messages in these rows (or blocks of words), oldest first. */
  function messagesIn(list, box) {
    const messages = [];
    for (const row of list) {
      const b = bubbleOf(row);
      if (!b) continue;
      const text = String(b.innerText || '').replace(/\u00a0/g, ' ').trim();
      if (!text || SYSTEM.test(norm(text)) || DAY_LINE.test(norm(text))) continue;
      // (1.14.2: Facebook's line for the message says who wrote it)
      const spoken = text.match(SPOKEN);
      const from = spoken ? (YOU_NAME.test(spoken[2].trim()) ? 'me' : 'them') : sideOf(row, b, box);
      if (!from) continue;
      const last = messages[messages.length - 1];
      if (last && last.from === from && last.text === text) continue;
      messages.push({ from, text: text.slice(0, 4000) });
    }
    return messages;
  }

  /**
   * 1.14.1: the part of the page that is the chat: its small box (or the chat beside the list), else
   * the page when the page is the chat (its own address, Messenger); null on the inbox page itself.
   */
  function chatArea() {
    if (chatBox && chatBox.isConnected) return chatBox;
    return pageThread() || isMessenger() ? mainEl() : null;
  }

  /** 1.14.1: the listing the chat is about: the link to its page at the chat's top ({id, title}), or null. */
  function chatItem() {
    const area = chatArea();
    if (!area) return null;
    const found = new Map();
    for (const a of area.querySelectorAll(ITEM_LINK)) {
      const m = String(a.getAttribute('href') || '').match(ITEM);
      if (!m || !visible(a)) continue;
      const words = linesOf(a).concat(norm(ariaOf(a)) ? [norm(ariaOf(a))] : [])
        .filter((l) => l.length >= 2 && !PRICE.test(l) && !MENU_WORD.test(l) && !MINE_STATUS.test(l) && !/^(view listing|see listing|tingnan( ang listing)?|mark as sold|mark as available)$/i.test(l));
      const was = found.get(m[1]);
      if (!was || (!was.title && words[0])) found.set(m[1], { id: m[1], title: (words[0] || '').slice(0, 200) });
    }
    // (a buyer may paste the link to another one: the chat's own is the first, at its top)
    return found.size ? Array.from(found.values())[0] : null;
  }

  /** 1.15.0: a link as a Facebook profile ({url, id}), or null (never a listing, a chat, a group, a page of Facebook's own). */
  const NOT_PROFILE = /^(marketplace|messages|groups|watch|events|pages|gaming|friends|notifications|settings|help|policies|privacy|login|bookmarks|saved|reel|reels|stories|photo|photos|search|hashtag|me|home\.php|permalink\.php|story\.php|share|sharer|l\.php|ads|business|legal|terms|about|careers|fundraisers|live|videos|feed|feeds)$/i;
  function profileOf(href) {
    let u;
    try { u = new URL(String(href || ''), location.origin); } catch (e) { return null; }
    if (!/(^|\.)facebook\.com$/i.test(u.hostname)) return null;
    const mp = u.pathname.match(/^\/marketplace\/profile\/(\d{5,20})/);
    if (mp) return { url: 'https://www.facebook.com/marketplace/profile/' + mp[1] + '/', id: mp[1] };
    const pid = u.searchParams.get('id') || '';
    if (/^\/profile\.php$/i.test(u.pathname) && /^\d{5,20}$/.test(pid)) return { url: 'https://www.facebook.com/profile.php?id=' + pid, id: pid };
    const nm = u.pathname.match(/^\/([A-Za-z0-9.]{3,80})\/?$/);
    return nm && !NOT_PROFILE.test(nm[1]) ? { url: 'https://www.facebook.com/' + nm[1], id: '' } : null;
  }

  /**
   * 1.15.0: the buyer's profile in the chat: Facebook's "View buyer's profile", a link to a Marketplace
   * profile, or a link with the buyer's name. Never yours, never an address someone wrote in a message.
   */
  /** 1.15.0: the chat's own part of the page (its messages, header and top card), never the list of the other chats beside it. */
  function chatPane() {
    let el = chatScope();
    for (let i = 0; i < 8 && el.parentElement && el.parentElement !== document.body; i++) {
      const up = el.parentElement;
      if (threadLinks(up).length > 0 || rowCandidates(up).length > 0) break;
      el = up;
    }
    return el;
  }

  function chatProfile(name) {
    const area = chatPane();
    const me = myId();
    const pool = (root) => Array.from(root.querySelectorAll('a[href]')).filter((a) => visible(a) && !a.closest('[role="banner"], [role="navigation"], [contenteditable="true"]'))
      .filter((a) => !/https?:|www\.|facebook\.com/i.test(textOf(a)));
    const links = pool(area);
    const side = Array.from(document.querySelectorAll('[role="complementary"]')).flatMap(pool);
    const good = (p) => !!p && (!p.id || p.id !== me);
    const words = (a) => norm(ariaOf(a) || textOf(a));
    for (const a of links.concat(side)) {
      if (!PROFILE_LINK.test(words(a)) && !PROFILE_LINK.test(norm(textOf(a)))) continue;
      const p = profileOf(a.getAttribute('href'));
      if (good(p)) return p;
    }
    for (const a of links) {
      const p = profileOf(a.getAttribute('href'));
      if (good(p) && p.id && /\/marketplace\/profile\//.test(p.url)) return p;
    }
    if (name) {
      for (const a of links) {
        if (!sameName(words(a), name) && !sameName(norm(textOf(a)), name)) continue;
        const p = profileOf(a.getAttribute('href'));
        if (good(p)) return p;
      }
    }
    return null;
  }

  function readChat(task) {
    const box = chatScope();
    const rows = Array.from(box.querySelectorAll('[role="row"]')).filter(visible);
    const blocks = () => deepest(Array.from(box.querySelectorAll('[dir="auto"]')).filter((el) => visible(el) && !el.closest('[contenteditable="true"]') && !el.closest(ITEM_LINK)))
      .map((el) => el.parentElement || el);
    let messages = messagesIn(rows.length ? rows : blocks(), box);
    // 1.14.1: rows with no message picked out of them (Facebook's own rows around the chat): its blocks of words
    if (!messages.length && rows.length) messages = messagesIn(blocks(), box);
    messages = spokenOnly(messages);
    const h = header(task);
    const area = chatArea();
    const out = {
      name: h.name.slice(0, 160), title: h.title.slice(0, 200), titleSeen: !!h.seen, messages: messages.slice(-40),
      item: chatItem(),
      // 1.15.0: the buyer's profile ({url, id}), for DS AXIS to link and to read once (mp_buyer)
      profile: chatProfile(h.name),
      top: area ? linesOf(area).slice(0, 30).map((l) => l.slice(0, 200)) : [],
      seen: { where: chatBox && chatBox.isConnected ? (chatBox.closest('[role="main"]') ? 'beside' : 'box') : pageThread() ? 'page' : isMessenger() ? 'messenger' : 'inbox',
        list: !!(box.matches(MSG_BOX) || box.querySelector(MSG_BOX)), rows: rows.length, blocks: box.querySelectorAll('[dir="auto"]').length, path: location.pathname.slice(0, 120) },
    };
    // no message picked out: the chat's words, for the AI on DS AXIS to read (only the chat's own: never the inbox page's other chats)
    const own = area || (box.matches(MSG_BOX) ? box : null);
    if (!messages.length && own) out.text = linesOf(own).filter((l) => !/^(aa|write a message|sumulat ng mensahe)$/i.test(l)).join('\n').slice(0, 12000);
    return out;
  }

  async function chatReady(task) {
    await ready('Marketplace chat');
    const ok = await waitFor(() => {
      const box = chatScope();
      return box.querySelector('[role="row"] [dir="auto"], [dir="auto"]') || composer() || BLOCKED.test(pageText());
    }, 20000, 600);
    if (!ok) throw new FbError('page_not_loaded', 'The chat did not show its messages.');
    if (/this content isn.t available|this conversation (is|was) (no longer|not) available|hindi available/i.test(textOf(chatRoot()).slice(0, 2000)) && !composer()) {
      throw new FbError('not_found', 'Facebook says the chat is not available any more.');
    }
    await pause(1500, 3000);
  }

  async function thread(task, steps) {
    const url = task.open ? await openRow(task, steps) : '';
    await chatReady(task);
    const r = readChat(task);
    steps.push('Read ' + r.messages.length + ' message(s)');
    await closeBox();
    return { ok: true, result: Object.assign(r, { url, steps }) };
  }

  // ---- a reply ----

  function composer() {
    const boxes = Array.from(chatRoot().querySelectorAll('[contenteditable="true"][role="textbox"], [contenteditable="true"]')).filter(shown);
    return boxes.find((el) => /message|mensahe|aa|write|sumulat/i.test(ariaOf(el) + ' ' + (el.getAttribute('aria-placeholder') || ''))) || boxes[boxes.length - 1] || null;
  }

  const sameWords = (a, b) => {
    const x = letters(a);
    const y = letters(b);
    return x === y || (x.length >= 12 && y.length >= 12 && (x.startsWith(y.slice(0, 40)) || y.startsWith(x.slice(0, 40))));
  };

  // ---- 1.16.0: a reply's photos ----

  /**
   * The part of the page around the chat's message box that holds its own photo input (the box's toolbar): the
   * nearest one up from the box, never outside the chat (its small box, or the page's main part), or null.
   */
  function composerArea(box) {
    const root = chatRoot();
    for (let el = box && box.parentElement, i = 0; el && el !== document.body && root.contains(el) && i < 12; el = el.parentElement, i++) {
      if (photoInputIn(el)) return el;
    }
    return null;
  }

  /** A file input that takes photos: one for images (Facebook's photo / video one), else one for any file. */
  function photoInputIn(scope) {
    const all = Array.from(scope.querySelectorAll('input[type="file"]')).filter((el) => !el.disabled);
    return all.find((el) => /image/i.test(el.getAttribute('accept') || '')) || all.find((el) => /^\s*(\*|\*\/\*)?\s*$/.test(el.getAttribute('accept') || '')) || null;
  }

  /** The chat's photo input: the file input beside its message box. */
  function chatPhotoInput(box) {
    const area = composerArea(box);
    return area ? photoInputIn(area) : null;
  }

  /**
   * Where the photos' previews show: the message box's whole bottom part, up from its toolbar to just below the
   * messages (the previews sit in a row of their own above the toolbar), never outside the chat.
   */
  function photoArea(box) {
    const area = composerArea(box);
    if (!area) return null;
    const root = chatRoot();
    let best = area;
    for (let el = area.parentElement, i = 0; el && el !== document.body && root.contains(el) && i < 8; el = el.parentElement, i++) {
      if (el.matches(MSG_BOX) || el.querySelector(MSG_BOX)) break;
      best = el;
    }
    return best;
  }

  const REMOVE_ATTACHMENT = H('removeAttachment', /^(remove|delete|alisin|tanggalin)( (the )?(attachment|photo|image|file|picture|larawan|ang (larawan|attachment|file)))?s?$/i);
  /** The photos in the message box now: their previews (blob: pictures) and their "Remove" buttons. */
  function attachState(area) {
    if (!area || !area.isConnected) return { blobs: 0, ctl: 0 };
    const blobs = area.querySelectorAll('img[src^="blob:"], img[src^="data:image"], [style*="blob:"]').length;
    const ctl = clickables(area).filter((el) => REMOVE_ATTACHMENT.test(ariaOf(el))).length;
    return { blobs, ctl };
  }
  const attachedCount = (area, base) => { const n = attachState(area); return Math.max(n.blobs - base.blobs, n.ctl - base.ctl, 0); };

  /** Photos left in the message box (an earlier try that stopped): taken out, so they are never sent with this reply. */
  async function clearPhotos(box) {
    const area = photoArea(box);
    let n = 0;
    for (let i = 0; area && i < 12; i++) {
      const b = clickables(area).find((el) => REMOVE_ATTACHMENT.test(ariaOf(el)) && !disabled(el) && visible(el));
      if (!b) break;
      await humanPress(b);
      n++;
      await pause(300, 700);
    }
    return n;
  }

  /** The photos put into the chat's box, their previews waited for. How many Facebook took. */
  async function attachPhotos(task, box, steps) {
    const files = await filesFromWorker(task);
    const input = chatPhotoInput(box);
    if (!input) throw new FbError('no_photo_box', 'The chat\'s photo button was not found beside its message box, so the photos could not be added. Nothing was sent.');
    const area = photoArea(box);
    const base = attachState(area);
    setFiles(input, files);
    steps.push('Added ' + files.length + ' photo(s) to the message box');
    // every photo's preview; at least one after a while (Facebook may draw them as one)
    let took = await waitFor(() => { checkLimit(); return attachedCount(photoArea(composer() || box) || area, base) >= files.length || null; }, 20000, 600);
    if (!took) took = await waitFor(() => attachedCount(photoArea(composer() || box) || area, base) > 0 || null, 15000, 800);
    if (!took) {
      await clearPhotos(composer() || box);   // (one that shows late is never sent with a later reply)
      throw new FbError('photos_not_shown', 'The photos did not show in the chat\'s message box. Nothing was sent.');
    }
    const shown = Math.min(files.length, attachedCount(photoArea(composer() || box) || area, base));
    if (shown < files.length) steps.push('Facebook shows ' + shown + ' of the ' + files.length + ' photos');
    await pause(1500, 3000);
    return { count: shown || files.length, base, area };
  }

  async function send(task, steps) {
    const text = String(task.text || '').trim();
    // 1.16.0: photos with it, or photos only
    const pics = Array.isArray(task.media) ? task.media.length : 0;
    if (!text && !pics) throw new FbError('bad_task', 'There are no words or photos to send.');
    const url = task.open ? await openRow(task, steps) : '';
    await chatReady(task);
    checkLimit();
    const before = readChat(task);
    const theirs = before.messages.filter((m) => m.from === 'them');
    const lastIn = theirs.length ? theirs[theirs.length - 1].text : '';
    // the buyer wrote again since DS AXIS read the chat: nothing is typed, the flow answers the newer words
    if (!task.force && lastIn && !sameWords(lastIn, String(task.lastIn || ''))) {
      steps.push('The buyer wrote again since the chat was read: nothing sent');
      await closeBox();
      return { ok: true, result: Object.assign(before, { state: 'stale', url, steps }) };
    }
    // sent already by an earlier try that never reported
    const mine = before.messages.filter((m) => m.from === 'me');
    if (task.again && text && mine.length && sameWords(mine[mine.length - 1].text, text)) {
      steps.push('It was in the chat already from an earlier try');
      await closeBox();
      return { ok: true, result: Object.assign(before, { state: 'sent', already: true, url, steps }) };
    }
    let box = composer();
    if (!box) {
      if (BLOCKED.test(textOf(chatRoot()).slice(0, 4000) + ' ' + pageText())) throw new FbError('no_composer_blocked', 'Facebook does not let you write in this chat any more.');
      throw new FbError('no_composer', 'The chat\'s message box did not show.');
    }
    await humanPress(box);
    await pause(400, 900);
    if (norm(box.innerText)) clearBox(box);
    // 1.16.0: photos an earlier try left in the box go first, then this reply's photos (Facebook may draw the box
    // again once they are in)
    const left = await clearPhotos(box);
    if (left) {
      steps.push('Took out ' + left + ' photo(s) an earlier try left in the message box');
      box = composer() || box;
    }
    let att = null;
    if (pics) {
      att = await attachPhotos(task, box, steps);
      box = composer() || box;
    }
    if (text) {
      caretAtEnd(box);
      if (!await putWords(box, text, text)) throw new FbError('needs_you', 'The words could not be typed into the chat\'s message box.');
      steps.push('Typed the reply');
    } else {
      caretAtEnd(box);
    }
    await pause(700, 1600);
    const sendBtn = clickables(chatRoot()).filter((el) => !disabled(el)).find((el) => SEND.test(ariaOf(el)) || SEND.test(textOf(el)));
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
      // 1.16.0: the photos left the box (they are being sent)
      if (att && attachedCount(photoArea(composer() || box) || att.area, att.base) > 0) return null;
      if (!text) return true;
      const now = readChat(task).messages.filter((m) => m.from === 'me');
      return now.length && sameWords(now[now.length - 1].text, text) ? true : null;
    }, pics ? 45000 : 15000, 700);
    if (!went) {
      if (limitShown()) throw new FbError('fb_limit', 'Facebook showed a limit after Send.');
      throw new FbError('unsure', 'Send was pressed but the ' + (text ? 'message' : 'photos') + ' did not show in the chat. DS AXIS reads the chat again to see.');
    }
    steps.push(att ? 'The reply and its ' + att.count + ' photo(s) went' : 'The reply is in the chat');
    // (photos take a moment to upload into the chat)
    await pause(att ? 4000 : 1500, att ? 7000 : 3000);
    const after = readChat(task);
    await closeBox();
    return { ok: true, result: Object.assign(after, { state: 'sent', url, steps }, att ? { photos: att.count } : {}) };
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
    let title = lines.find((l) => l !== price && !notTitle(l) && !MINE_STATUS.test(l) && !CARD_WORDS.test(l) && !LISTED.test(l) && !OWN_LINE.test(l) && !TIME_LINE.test(l) && !PRICE.test(l)
      && !/^[\d\s,.·]+$/.test(l) && l.length >= 2 && l !== note && !buttons.includes(l) && !MINE_STATUS.test(l.split(/\s+·\s+/)[0])) || '';
    const imgs = Array.from(card.querySelectorAll('img')).filter(isPhoto).sort((x, y) => (y.width * y.height) - (x.width * x.height));
    // a card whose words are only its price and buttons: the photo's own description
    if (!title && imgs[0]) title = norm(imgs[0].getAttribute('alt')).replace(/\s+in\s+[^,]+(,\s*[^,]+)?$/i, '');
    const when = lines.find((l) => LISTED.test(l) || /·\s*(listed|nai-?lista)\b/i.test(l)) || '';
    // 1.13.5: a photo drawn in an svg or as a background counts too
    let image = imgs[0] ? photoSrc(imgs[0]) : '';
    if (!image) for (const el of card.querySelectorAll('svg image, [style*="background-image"]')) { image = drawnSrc(el); if (image) break; }
    // 1.15.0: Facebook says it expired, or offers its Renew on the card (the day's read brings DS AXIS's renewing closer)
    const expired = lines.some((l) => EXPIRED.test(l) || l.split(/\s+·\s+/).some((x) => EXPIRED.test(x))) || /^expired/i.test(status) || buttons.some((b) => RENEW_BTN.test(b));
    return { id: id || '', title: title.slice(0, 150), price: firstPrice(price).slice(0, 40), status: status.slice(0, 60), image: image.slice(0, 2000), when: when.slice(0, 80), expired };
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
  function readListings(found, mode, each) {
    const pc = photoCounts();
    const pr = priceCounts();
    const one = (el) => pr.n(el) <= 1 && pc.n(el) <= 1 && idsIn(el).size <= 1;
    const take = (card, id) => {
      if (mode === 'own' && !ownCard(card)) return;
      if (mode === 'profile' && !id) return;
      const r = readCard(card, id);
      if (mode === 'all') { r.why = ownSign(card); r.lines = linesOf(card).slice(0, 6).map((l) => l.slice(0, 50)); }
      addListing(found, r);
      // (1.15.0) mp_card: each card with what it says
      if (each) each(card, r);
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

  // ---- 1.15.0: presses on Your listings (mp_card) ----

  /** A price as a number ("PHP21,000", "₱21k"), or null ("Free"). */
  function priceNum(v) {
    const m = String(v || '').replace(/\s+/g, '').match(/(\d[\d,]*(?:\.\d+)?)(k|m)?/i);
    if (!m) return null;
    const n = parseFloat(m[1].replace(/,/g, ''));
    if (!Number.isFinite(n)) return null;
    return n * (/^k$/i.test(m[2] || '') ? 1000 : /^m$/i.test(m[2] || '') ? 1000000 : 1);
  }

  /** Your own cards on the page now: [{card, r}] (r as readCard reads it). */
  function ownCards() {
    const out = [];
    readListings(new Map(), 'own', (card, r) => { if (!out.some((x) => x.card === card)) out.push({ card, r }); });
    return out;
  }

  /** The card of one listing DS AXIS named: by its id on Facebook, else by its title (and price when two share it). Never a guess. */
  function cardFor(it) {
    const cards = ownCards();
    const id = String(it.fbId || '');
    if (id) {
      const hit = cards.find((c) => c.r.id === id);
      if (hit) return hit;
    }
    // (a card with another id is another listing, whatever its title)
    const title = String(it.title || '');
    const free = cards.filter((c) => !id || !c.r.id || c.r.id === id);
    let named = free.filter((c) => c.r.title && sameName(c.r.title, title));
    // its title on one of the card's lines (another line was read as its title)
    if (!named.length && title) named = free.filter((c) => linesOf(c.card).some((l) => sameName(l, title)));
    if (named.length <= 1) return named[0] || null;
    const want = priceNum(it.price);
    const priced = named.filter((c) => priceNum(c.r.price) === want);
    return priced.length === 1 ? priced[0] : null;
  }

  /** Back to the top of the list (the page, and the list's own scrolling box). */
  async function toTop() {
    window.scrollTo({ top: 0 });
    for (let el = lastCard; el && el !== document.body; el = el.parentElement) {
      if (/(auto|scroll)/.test(getComputedStyle(el).overflowY) && el.scrollHeight > el.clientHeight + 20) { el.scrollTop = 0; break; }
    }
    await pause(900, 1800);
  }

  /** The listing's card: where the page is, else down the list from its top until no new card shows. */
  async function findCard(it) {
    let hit = cardFor(it);
    if (hit) return hit;
    await toTop();
    hit = cardFor(it);
    const seen = new Set();
    let still = 0;
    for (let i = 0; i < 40 && !hit; i++) {
      const before = seen.size;
      ownCards().forEach((c) => seen.add(c.r.id || letters(c.r.title) + '|' + letters(c.r.price)));
      if (seen.size === before && i > 0) { if (++still >= 3) break; } else { still = 0; }
      await scrollList(randInt(600, 1000));
      await pause(1100, 2200);
      checkLimit();
      hit = cardFor(it);
    }
    return hit;
  }

  /** What to press on an element: the button around it (never the card's own link, which opens the listing). */
  const pressable = (el) => el.closest('[role="button"], button, [role="menuitem"], [role="menuitemradio"], [role="option"]') || el;
  const wordsOf = (el) => [norm(ariaOf(el)), norm(textOf(el))];
  const saysAny = (el, re) => wordsOf(el).some((w) => w && w.length <= 80 && re.test(w));

  /** A control on the card whose words match, shown and not greyed out (never a link to a listing). */
  function controlOn(card, re) {
    return controlsIn(card).filter((el) => el !== card && !disabled(el) && !ITEM.test(String(el.getAttribute('href') || ''))).find((el) => saysAny(el, re)) || null;
  }

  const menuItems = () => Array.from(document.querySelectorAll('[role="menu"] [role="menuitem"], [role="menu"] [role="menuitemradio"], [role="menu"] [role="button"], [role="listbox"] [role="option"]')).filter(visible);

  async function escape() {
    const k = { key: 'Escape', code: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true };
    (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', k));
    document.dispatchEvent(new KeyboardEvent('keyup', k));
    await pause(400, 900);
  }

  /** The card's "..." menu opened: its items ([] when it has none). */
  async function openMenu(card, steps) {
    const more = controlOn(card, MORE_BTN) || controlsIn(card).find((el) => el !== card && /^(menu|true)$/i.test(String(el.getAttribute('aria-haspopup') || '')) && !disabled(el));
    if (!more) return [];
    await humanPress(pressable(more));
    const items = await waitFor(() => { const m = menuItems(); return m.length ? m : null; }, 5000, 400);
    if (items) steps.push('Opened the listing\'s "..." menu');
    return items || [];
  }

  /**
   * Facebook's small windows after a press, answered: the same words first ("Renew" in a renew window),
   * else its "who bought it" skipped, else the button that confirms. Never Cancel. How many were answered.
   */
  async function answerWindows(want, before, steps) {
    let n = 0;
    for (let i = 0; i < 3; i++) {
      const box = await waitFor(() => dialogs().find((d) => !before.has(d)) || null, i ? 2500 : 4500, 400);
      if (!box) break;
      checkLimit();
      const buttons = clickables(box).filter((b) => !disabled(b));
      const pick = buttons.find((b) => saysAny(b, want)) || buttons.find((b) => saysAny(b, SKIP_BTN)) || buttons.find((b) => saysAny(b, CONFIRM_BTN));
      if (!pick) break;
      await humanPress(pick);
      steps.push('Pressed "' + (norm(said(pick)) || 'OK').slice(0, 30) + '" in Facebook\'s window');
      n++;
      await pause(1300, 2600);
    }
    return n;
  }

  /** One listing: its card found, its button pressed (or nothing, when there is nothing to do). {state, said}. */
  async function pressCard(task, it, steps, mark) {
    const action = String(it.action || '');
    const want = action === 'renew' ? RENEW_BTN : action === 'sold' ? SOLD_BTN : action === 'available' ? AVAIL_ONLY : null;
    if (!want) return { state: 'failed', said: 'Unknown press "' + action.slice(0, 20) + '".' };
    const hit = await findCard(it);
    if (!hit) return { state: 'not_found', said: 'It is not on Your listings.' };
    const name = '"' + String(it.title || hit.r.title).slice(0, 50) + '"';
    hit.card.scrollIntoView({ block: 'center', inline: 'nearest' });
    await pause(900, 1800);
    // as wanted already: nothing to press
    const sold = /^(sold|naibenta|nabenta)/i.test(hit.r.status) || !!controlOn(hit.card, AVAIL_ONLY);
    const onSale = !!controlOn(hit.card, SOLD_BTN) || /^(active|available|aktibo)/i.test(hit.r.status);
    let target = controlOn(hit.card, want);
    if (!target && action === 'sold' && sold && !onSale) return { state: 'not_offered', said: 'It is marked sold on Facebook already.' };
    if (!target && action === 'available' && onSale && !sold) return { state: 'not_offered', said: 'It is on sale on Facebook already.' };
    let fromMenu = false;
    if (!target) {
      const items = await openMenu(hit.card, steps);
      target = items.find((el) => saysAny(el, want)) || null;
      fromMenu = !!target;
      if (!target && items.length) await escape();
    }
    if (!target) {
      if (action === 'renew') return { state: 'not_offered', said: 'Facebook offers no Renew for it now.' };
      return { state: 'failed', said: 'No "' + (action === 'sold' ? 'Mark as sold' : 'Mark as available') + '" on its card or in its menu.' };
    }
    checkLimit();
    const before = new Set(dialogs());
    // from here a press cannot be taken back: the worker says "unsure" (never tries again) if the step breaks
    if (!mark.told) {
      mark.told = true;
      try { await chrome.runtime.sendMessage({ cmd: 'pressed', taskId: task.id }); } catch (e) { /* the step still reports */ }
    }
    await humanPress(pressable(target));
    steps.push('Pressed "' + (norm(said(target)) || action).slice(0, 30) + '" for ' + name);
    await pause(1200, 2400);
    await answerWindows(want, before, steps);
    checkLimit();
    if (dialogs().some((d) => !before.has(d))) await escape();
    await pause(1500, 3000);
    checkLimit();
    // how its card looks now (a card that left the list went where Facebook keeps sold ones)
    const now = cardFor(it);
    if (action === 'renew') {
      const still = now && !fromMenu && controlOn(now.card, RENEW_BTN) && !notices().some((el) => RENEWED.test(textOf(el)));
      return still ? { state: 'unsure', said: 'Renew was pressed but the card still offers it.' } : { state: 'done', said: '' };
    }
    const left = action === 'sold' ? now && controlOn(now.card, SOLD_BTN) : now && controlOn(now.card, AVAIL_ONLY);
    return left ? { state: 'unsure', said: 'It was pressed but the card still shows "' + (action === 'sold' ? 'Mark as sold' : 'Mark as available') + '".' } : { state: 'done', said: '' };
  }

  async function cards(task, steps) {
    const loaded = await waitFor(() => { gate(); return norm((document.body && document.body.innerText) || '').length > 40; }, 20000, 500);
    if (!loaded) {
      gate();
      throw new FbError('page_not_loaded', 'Your listings did not show anything to read.');
    }
    checkLimit();
    if (!/^\/marketplace\/you(\/|$)/i.test(location.pathname)) {
      throw new FbError('wrong_page', 'Facebook opened ' + location.pathname.slice(0, 80) + ' instead of Your listings: nothing was pressed.');
    }
    await waitFor(() => ownCards().length > 0 || NO_LISTINGS.test(pageText().slice(0, 4000)), 20000, 800);
    await pause(1500, 3000);
    const items = (Array.isArray(task.items) ? task.items : []).filter((x) => x && x.id).slice(0, 12);
    const out = [];
    const mark = { told: false };
    for (const it of items) {
      try {
        out.push(Object.assign({ id: it.id }, await pressCard(task, it, steps, mark)));
      } catch (e) {
        // Facebook's limit, a security check, signed out: stop here, with what was done so far
        if (e instanceof FbError && ['fb_limit', 'challenge', 'logged_out'].includes(e.code)) {
          return { ok: false, error: { code: e.code, message: String(e.message) }, result: { items: out, steps } };
        }
        out.push({ id: it.id, state: mark.told ? 'unsure' : 'failed', said: String((e && e.message) || e).slice(0, 200) });
      }
      await pause(2500, 6000);
    }
    steps.push(out.filter((x) => x.state === 'done').length + ' of ' + items.length + ' pressed');
    return { ok: true, result: { items: out, steps } };
  }

  // ---- 1.15.0: a buyer's Marketplace profile (mp_buyer), only looking ----

  const RATING_WORDS = /([1-5](?:[.,]\d)?)\s*(?:out of|of|sa|\/)\s*5\b/i;

  async function buyer(task, steps) {
    const loaded = await waitFor(() => { gate(); return norm((document.body && document.body.innerText) || '').length > 40; }, 20000, 500);
    if (!loaded) {
      gate();
      throw new FbError('page_not_loaded', 'The buyer\'s profile did not show anything to read.');
    }
    checkLimit();
    if (/this content isn.t available|this page isn.t available|the link you followed may be broken|hindi available/i.test(textOf(mainEl()).slice(0, 2000))) {
      throw new FbError('not_found', 'Facebook says the profile is not there any more.');
    }
    await waitFor(() => mainEl().querySelector('h1, h2, [role="heading"]'), 10000, 500);
    await pause(1500, 3000);
    // a little down, like a person looking (the ratings and badges may be under the header)
    await glide(randInt(250, 500));
    await pause(1200, 2400);
    const root = mainEl();
    const lines = linesOf(root).filter((l) => l.length <= 160).slice(0, 120);
    // the stars are drawn: their label says the rating ("4.8 out of 5 stars")
    let rating = null;
    for (const el of root.querySelectorAll('[aria-label], [title], img[alt]')) {
      const t = norm(el.getAttribute('aria-label') || el.getAttribute('title') || el.getAttribute('alt') || '');
      const m = t.length <= 120 ? t.match(RATING_WORDS) : null;
      if (m && /star|rating|rated|bituin|marka/i.test(t)) {
        rating = parseFloat(m[1].replace(',', '.'));
        lines.push(t);
        break;
      }
    }
    let ratings = null;
    for (const l of lines) {
      const m = l.match(/^\(?\s*(\d{1,6})\s*\)?\s+(?:ratings?|reviews?|marka)\b/i);
      if (m) { ratings = parseInt(m[1], 10); break; }
    }
    if (ratings === null && rating !== null) {
      const n = lines.map((l) => l.match(/^\((\d{1,6})\)$/)).find(Boolean);
      if (n) ratings = parseInt(n[1], 10);
    }
    const heads = Array.from(root.querySelectorAll('h1, h2, [role="heading"]')).filter(visible).map(textOf).filter((t) => t && t.length < 120 && !MENU_WORD.test(t));
    const name = heads.find((t) => sameName(t, String(task.buyerName || ''))) || heads[0] || '';
    const id = (location.pathname.match(/\/marketplace\/profile\/(\d{5,20})/) || [])[1] || (location.search.match(/[?&]id=(\d{5,20})/) || [])[1] || '';
    steps.push('Read the profile' + (rating !== null ? ': rated ' + rating : '') + (ratings !== null ? ' (' + ratings + ' ratings)' : ''));
    return { ok: true, result: { lines, rating, ratings, name: name.slice(0, 160), url: location.href.slice(0, 500), id, steps } };
  }

  // ---- 1.15.0: one page as it is drawn, for the AI's check on DS AXIS (mp_scan), only looking ----

  /** The buttons, links and tabs with words on the page (outside the top bar), each once. */
  function controlWords() {
    const out = [];
    const all = clickables(document.body).concat(Array.from(document.querySelectorAll('a[href], [role="tab"], [role="menuitem"]')).filter(visible));
    for (const el of all) {
      if (el.closest('[role="banner"]')) continue;
      const w = norm(ariaOf(el) || textOf(el));
      if (w && w.length <= 60 && !out.includes(w)) out.push(w);
      if (out.length >= 140) break;
    }
    return out;
  }

  const ABC = 'ABCDEFGH';

  async function scan(task, steps) {
    const page = task.page || {};
    const kind = ['mine', 'inbox', 'chat', 'item', 'create'].includes(page.kind) ? page.kind : 'page';
    formPage = kind === 'create';
    const loaded = await waitFor(() => { gate(); return norm((document.body && document.body.innerText) || '').length > 40; }, 20000, 500);
    checkLimit();
    await pause(2500, 5000);
    let ok = !!loaded;
    let why = loaded ? '' : 'The page showed nothing.';
    const found = {};
    try {
      if (kind === 'mine') {
        await waitFor(() => ownCards().length > 0 || NO_LISTINGS.test(pageText().slice(0, 4000)), 15000, 800);
        const own = new Map();
        readListings(own, 'own');
        const s = seenNow();
        const list = Array.from(own.values());
        const onPage = /^\/marketplace\/you(\/|$)/i.test(location.pathname);
        Object.assign(found, { onPage, yours: own.size, cards: s.cardCount, links: s.links, photos: s.photos, prices: s.prices, soldButtons: s.buttons,
          expired: list.filter((r) => r.expired).length, noTitle: list.filter((r) => !r.title).length, noListings: NO_LISTINGS.test(pageText().slice(0, 4000)) });
        list.slice(0, 8).forEach((r, i) => { found['card' + ABC[i]] = [r.title, r.price, r.status, r.expired ? 'expired' : ''].filter(Boolean).join(' | ').slice(0, 80); });
        ok = onPage && (own.size > 0 || found.noListings);
        if (!onPage) why = 'Facebook opened ' + location.pathname.slice(0, 80) + ' instead.';
        else if (!own.size && !found.noListings) why = s.cardCount ? s.cardCount + ' card(s) on the page, none read as yours' : 'No listing card was read';
      } else if (kind === 'inbox') {
        const k = isMessenger() ? 'messenger' : 'inbox';
        await waitFor(() => inboxRows(k).length > 0 || NO_CHATS.test(pageText()), 15000, 700);
        const rows = inboxRows(k);
        const read = rows.map((r) => readAny(r, 'selling')).filter(Boolean);
        const none = NO_CHATS.test(pageText());
        Object.assign(found, { rows: rows.length, chats: read.length, withAddress: read.filter((t) => t.url).length, withTime: read.filter((t) => t.when).length,
          sellingTab: !!sellingTab(), noChats: none });
        read.slice(0, 5).forEach((t, i) => { found['row' + ABC[i]] = [t.title, t.when, t.unread ? 'unread' : ''].filter(Boolean).join(' | ').slice(0, 80); });
        ok = read.length > 0 || none;
        if (!ok) why = rows.length ? rows.length + ' row(s), none read as a chat' : 'No chat row was found';
      } else if (kind === 'chat') {
        await chatReady(task);
        const r = readChat(task);
        Object.assign(found, { messages: r.messages.length, fromBuyer: r.messages.filter((m) => m.from === 'them').length, fromYou: r.messages.filter((m) => m.from === 'me').length,
          withTime: r.messages.filter((m) => m.at).length, item: !!r.item, profile: !!r.profile, messageBox: !!composer(), where: r.seen.where,
          // 1.16.0: the photo input beside the message box (a reply's photos go through it)
          photoInput: !!(composer() && chatPhotoInput(composer())) });
        ok = r.messages.length > 0;
        if (!ok) why = 'No message was picked out of the chat';
      } else if (kind === 'item') {
        await waitFor(() => mainEl().querySelector('h1, [role="heading"]'), 10000, 500);
        const main = mainEl();
        const heads = Array.from(main.querySelectorAll('h1, [role="heading"][aria-level="1"]')).filter(visible).map(textOf).filter(Boolean);
        const controls = clickables(main).concat(Array.from(main.querySelectorAll('a[href]'))).filter(shown);
        const seller = controls.some((el) => saysAny(el, SELLER_BTN));
        const photos = Array.from(main.querySelectorAll('img')).filter((img) => isPhoto(img) && visible(img)).length;
        Object.assign(found, { title: (heads[0] || '').slice(0, 80), price: priceLine(linesOf(main).slice(0, 60)).slice(0, 40), sellerControls: seller, photos,
          gone: GONE.test(textOf(main).slice(0, 2000)) });
        ok = !!heads[0] && seller;
        if (!heads[0]) why = 'No title was read';
        else if (!seller) why = 'No seller\'s control (Mark as sold, Edit...) was read on your own listing';
      } else if (kind === 'create') {
        await waitFor(() => field(/^(title|pamagat)$/i), 15000, 600);
        Object.assign(found, { title: !!field(/^(title|pamagat)$/i), price: !!field(/^(price|presyo|halaga)$/i), photoInput: !!(fileInput(mainEl()) || fileInput(document)),
          category: !!dropdown(/^(category|kategorya)$/i), condition: !!dropdown(/^(condition|kondisyon|kalagayan)$/i),
          description: !!field(/^(description|paglalarawan|deskripsyon)$/i), moreDetails: !!buttonSaying(MORE_DETAILS), next: !!buttonSaying(NEXT), publish: !!buttonSaying(PUBLISH) });
        ok = found.title && found.price && found.photoInput;
        if (!ok) why = 'The form\'s ' + ['title', 'price', 'photoInput'].filter((x) => !found[x]).join(', ') + ' did not show';
      } else {
        why = 'Not one of the pages the check knows.';
        ok = false;
      }
    } catch (e) {
      if (e instanceof FbError && ['fb_limit', 'challenge', 'logged_out'].includes(e.code)) throw e;
      ok = false;
      why = String((e && e.message) || e).slice(0, 200);
    }
    const heads = Array.from(document.querySelectorAll('h1, h2, h3, [role="heading"]')).filter((h) => shown(h) && !h.closest('[role="banner"]')).map(textOf).filter(Boolean)
      .filter((t, i, a) => a.indexOf(t) === i).slice(0, 12).map((t) => t.slice(0, 80));
    const pageOut = { kind, path: location.pathname.slice(0, 120), ok, why, lines: shownLines().slice(0, 220).map((l) => l.slice(0, 140)), controls: controlWords(), heads, found };
    steps.push('Looked at the ' + ({ mine: 'Your listings', inbox: 'inbox', chat: 'chat', item: 'listing', create: 'new listing form' }[kind] || 'page') + ' page' + (ok ? '' : ': ' + why));
    return { ok: true, result: { page: pageOut, steps } };
  }

  // ---- the step ----

  const STEPS = { mp_inbox: inbox, mp_thread: thread, mp_send: send, mp_list: list, mp_mine: mine, mp_item: item, mp_card: cards, mp_buyer: buyer, mp_scan: scan };

  async function run(task) {
    const steps = [];
    chatBox = null;
    // 1.15.0: the words the AI's check learned for this account
    HINTS = task && task.hints && typeof task.hints === 'object' && !Array.isArray(task.hints) ? task.hints : {};
    try {
      const fn = task && STEPS[task.type];
      if (!fn) throw new FbError('bad_task', 'Unknown step.');
      return await fn(task, steps);
    } catch (e) {
      const code = e instanceof FbError ? e.code : 'extension_error';
      return { ok: false, error: { code, message: String((e && e.message) || e) }, result: { steps } };
    }
  }

  globalThis.__axisMarketplace = { v: V, run, readChat, readRow, parseRow };
})();
