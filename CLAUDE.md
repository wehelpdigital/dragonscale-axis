# CLAUDE.md - DS AXIS Development Guide

This file provides guidance to Claude Code when working with the DS AXIS codebase. It integrates the PACT (Project Architecture & Code Toolkit) agent system for harmonious, consistent development.

---

## 1. Project Identity

| Property | Value |
|----------|-------|
| **Project Name** | DS AXIS (Dragon Scale Axis) |
| **Company** | Dragon Scale Web Company |
| **Purpose** | Centralized Admin Dashboard / Parent System |
| **Framework** | Laravel 12 on PHP 8.2+ |
| **UI Template** | Skote Admin Template v4.3.0 (Bootstrap 5) |
| **Database** | MySQL (Remote: `onmartph_axis` / Local: XAMPP) |
| **Build Tool** | Vite with laravel-vite-plugin |
| **Timezone** | Asia/Manila (Philippines) |

### What is DS AXIS?

DS AXIS is the **main centralized admin system** for Dragon Scale Web Company. It serves as the **parent system** that manages all sub-business ventures under the Dragon Scale umbrella:

| Sub-Venture | Module | Purpose |
|-------------|--------|---------|
| Dragon Scale Crypto | Crypto Checker (removed 2026-12-15) | Was price tracking, thresholds, income logging. The pages, the sidebar group, the `/api/check-process` price checker, the controllers and models were removed on 2026-12-15; its tables were kept with their data and nothing reads them |
| Dragon Scale Store(s) | E-commerce | Products, orders, shipping, discounts |
| anee.io | anee.io | The farm app's back office: Schedule Manager, clients, AI, orders, landing page, website pages and blog, newsletter, mail, community moderation (the app was called Ani-Senso: its code, URLs, routes and `as_` tables keep that name; the Course and old anisenso.com website pages were removed 2026-12-14, their tables kept) |
| Cross-Venture | Access | Client management, access tags, triggers (the CRM module, leads / business contacts / forms, was removed 2026-12-17; its `crm_` tables were kept with their data and nothing reads them; the new CRM below has tables of other names) |
| Cross-Venture | CRM | (2027-01-02, sidebar Marketing, `app/Modules/Crm`, views `crm::`, pages `/crm-*`) The people we can email, by company of ours: Lead Finder's live emails come in by themselves (`crm:collect` every 5 minutes, `CrmCollector`): a lead who replied, opened a flow email or got one that did not bounce for 3 days ("with or without results"; optional: passed the email check), never a bounce, the do-not-email list marked "Do not email"; each tagged with the companies its emails were for (the main mailbox's = `noCompanyBusiness`, default John Tugare) and "Lead"; one contact per address. Add by hand or from a CSV, export; custom fields; tags; filters (companies, tags any / all / none, statuses, live, sources, can be emailed, in a flow, dates, conditions on any field), saved views, ticks and "all that match" for bulk actions; a contact's timeline with notes and every email with them. One email from the company's own Lead Finder mailbox through the Mailbox (`CrmMail`, `MailboxInbox::compose` module `crm`); "Email them" and Email flows per company (`crm_{key}` audiences, a key longer than 16 cut to fit the 20-character column; `/crm-email-{key}-*`; triggers put in from the CRM, a new contact, a tag, a group; daily limit 60 to start); nobody the CRM may not email gets one (`CrmContacts::whyNot`). Not the CRM removed 2026-12-17; see codebase-architect §10.24 |
| Cross-Venture | Affiliates | Affiliate tracking (expanding) |
| Cross-Venture | Mailbox | The one Inbox and the mailboxes every module uses, its own sidebar entry (Sales) since 2026-12-23, out of Lead Finder: Inbox (`/mailbox`) and Settings (`/mailbox-settings`: the main mailbox's sending and reading, the company mailboxes, DNS & DMARC, the webhook); a module hands a conversation over with `MailboxInbox::handOver` (Lead Finder's flows do); a lead who replied can be moved by hand to another step of its Lead Finder flow and goes on from there (2026-12-25: Move to another step in the lead's timeline and on each reply in a flow's Replied list; a run the AI's path, a hand-over or the reply itself ended comes back into the flow, its newest reply the one the step works with, its Inbox conversation marked Moved; never past the do-not-email list or into a second live flow; `FlowEngine::moveToStep` / `whyNotMove`, `runAction` move, event `moved`, `partials/_flow-move`); the code and the `outreach_` tables stay in the OutreachEngine module; the old `/outreach-inbox` and Lead Finder's mailbox tabs send a 302 there; see codebase-architect §10.11b; each mailbox's Sender health (2026-12-24) is a tab of Lead Finder > Flows (`/outreach-ai-flows?tab=health`): a score out of 100 a day from its inbox tests (its real first email sent to the owner's own test inboxes a few times a week by itself), its setup (SPF, DKIM, DMARC, MX, reverse DNS), the public blocklists (an optional encrypted Spamhaus key), its bounces / spam complaints / unsubscribes / replies, the receivers' DMARC reports (read from the report emails, no longer trashed unread) and SpamAssassin on its flow emails; the flows slow a mailbox down (3/4, half) or pause it (replies still go) when it drops and speed up one step a day, `outreach:sender-health` every 10 minutes, `Services/Health/*`, `outreach_sender_health` / `outreach_dmarc_reports`; no fake engagement; see codebase-architect §10.11c |
| Dragon Scale Games | Games | Salpakan Generals (called Salpakan Tactics! until 2026-12-23; the game's own website entry is still "Salpak Generals!"): players, play, sales, analytics codes (synced from the game server), and Email flows (`/games-salpakan-email-*`, 2026-12-23: emails by flows for new players, players who stopped playing for N days, buyers and newsletters; the shared Email flows engine, see codebase-architect §10.16); and Tupad Run (game key `tupad`, Android, 2026-12-30; `/games-tupad-*`: Players, Rankings, Usage & Runs, Settings & Ads): its app reports to AXIS itself through `/api/tupad/v1` (`TupadApiController`, `TupadGame`, bearer token per player via `TupadPlayerToken`; runs HMAC-signed once `TUPAD_API_KEY` is set; Google sign-in checked against `TUPAD_GOOGLE_CLIENT_IDS`), so nothing is synced; ads (AdMob placements app open, run start, caught, next level; min gap) are set on its Settings page and read by the app at each start; see codebase-architect §10.5 |
| TouristGuide.ph | TouristGuide (`resortGuruAdmin`, rg_* tables) | The tourism site's back office; Email flows (`/resort-guru-email-*`, 2026-12-23): emails by flows for business inquiries, travelers who sign up and business owners (confirm we have them, welcome, newsletters), started by the inquiries and by the site's events (POST `/api/resort-guru/events`, key `X-RG-Inquiry-Key`); Clients (`/resort-guru-owners*`, 2026-12-23) are the site's own member accounts, read and changed on the site through its `/axis/api/accounts` (the Visitor behavior key and address), with each client's account type: Regular client (the default), Store owner or Admin (the site's /admin too); see codebase-architect §10.17. Business inquiries > Email (2026-12-29): the email address and "Email {name}" on an inquiry (and Email on the list) open a window that writes from TouristGuide.ph's own mailbox (its company in Mailbox > Settings > Company mailboxes, or the main one when it uses that) through the Mailbox (`MailboxInbox::compose`, module `touristguide`: kept in Mailbox > Inbox, their answer read into it), turns a New inquiry into Contacted, and lists every email with the person (what was written, their answers, the Email flows' and Lead Finder's emails), also on the inquiry page; `RgInquiryEmailController`, `InquiryMail`, see codebase-architect §10.18. The site itself (resortguruph repo) has free business accounts since 2026-12-23: sign-up (or Google sign-in), the business's details, products and photos, placed by the AI on its keyword pages and in the trip builder, with impressions, clicks and contacts on its Insights page |
| Streamr | Streamr (removed 2026-12-22) | Was the livestream-selling SaaS (its own app; Meetly is the SaaS we keep). Its pages, the sidebar group, the `/api/streamr/v1` API Streamr called, the order hook on /ecom-orders, the controllers, models and services were removed on 2026-12-22; its `streamr_` tables were kept with their data and nothing reads them; its old `STR-` orders stay in /ecom-orders (the dashboard counts them nowhere) |
| Cross-Venture | Studio | Record / upload / AI-make social videos and photos, edit them in the browser (platform sizes, cuts, layers (a photo or video put on top of the video, moved up or down, or back into the main video), sound, brand-themed trivia texts, effects, letter animations, stickers, animated frames, Philippine occasion packs), export MP4, schedule to each company's own platforms (companies: Facebook Page, Instagram, YouTube, TikTok, Pinterest, Reddit, and LinkedIn on the admin's own profile, one sign-in for every company (each admin's own since 2026-12-31: a company's LinkedIn post goes on the profile of the admin who made it); John Tugare: his own Facebook profile, Instagram and LinkedIn profile; company LinkedIn Pages turned off; the Facebook profile and Reddit through the Sharer Chrome extension; X turned off); an Exports page (every finished video and photo, to download or schedule one by one); a Media library (every file with where it is used, a "Not used" view, bulk delete into a 30-day "Recently deleted", files a waiting post uses kept); a Post library of ready-made posts per company and pillar (a file + caption per platform; easy Taglish; a PH celebrations pillar with one post per holiday, festival and season); John Tugare's look is "facets" since 2026-12-24 (his facets-dark backgrounds: deep navy with bright faceted triangles; Playfair Display + Inter; theme `style.card = facets` for his trivia cards, speech bubbles and lower thirds in the editor and every Post designer template, `R.facets` / `makeKit`, migration `2026_12_24_700000`), his ready-made posts written again as words-only posts on AI for marketing, building with AI, SEO, GEO and digital marketing (plus quotes and PH celebrations; keys `johntugare-v2-*`, templates `libw*` from `library.brand_templates`; untouched copies of the old ones taken away by `StudioPostLibrary::retireStarter`), no invented clients or testimonials in his samples; an AI post maker (a photo, the company and a prompt → designs in the company's look and captions per platform to pick, rewrite and edit → a post in the library, ready to schedule); reels made in the browser from a post's design (Facebook / Instagram Reels, YouTube Shorts, TikTok); Page growth: each connected page's followers, likes and daily views / engagements kept a day at a time (one profile connected for several companies counts once in its totals, 2026-12-30; John Tugare's Facebook profile there too since 2026-12-31: its followers read on the profile once a day by the Sharer extension's `friend_self` step, with the friend finder off too, `StudioProfileFollowers`); Results' numbers (2026-12-30): John Tugare's Facebook profile posts read on Facebook by the Sharer extension (`StudioProfilePostReads`, its `post_metrics` step as task `pm-tN`: 3 hours after, then the metrics days), the Page's photo and words posts read without `pages_read_user_content` (reactions and comments from their insights); a post or share whose own link was never read is looked for by its words (2026-12-31, Sharer 1.20.0, `task.find`, `StudioGroupShares::FIND_AGENT`: down the profile, or the group's "your posts" list `my_posted_content`, at most `depth` screens; read there, its link kept when it shows, never the Page post's; not found: `not_found_here`, looked for again on its next read day); Group campaigns: one company's Facebook Page posts shared more often into a few groups (ticked, or the best by their results), the regular group sharing off while one is running or paused, each campaign day one item in the Scheduler (whose "Show" menu hides done, greyed-out and failed items by default), and its Results (charts of what its shares got; every number opens what is behind it: the comments with their words, who reacted, who shared, each share's numbers, with Read again; read by the Sharer extension 1.11.1, which reads only the shared post itself (1.11.0 and older could take another post's numbers and comments when the post had none: those were put aside and are read again), `studio_share_engagements`); a Swipe file: a Save button on posts on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit, Pinterest and Threads (its own downloadable Chrome extension, "DS AXIS Swipe File") keeps the post with a picture of it in a category, to look through, note and turn into an AI-maker post; link posts (a web page or YouTube video shared with its preview card on each platform that shows one; Sharer extension 1.9.0 for the profile and Reddit), Text only posts, YayText-style styled letters and an emoji picker on every caption, an emoji choice for the AI (a few, lots, none); Custom posts (tagged in the Scheduler or the Post library) kept in Studio > My writing (`/studio-writing`, `studio_voice_samples`), which the AI writer learns the admin's way of writing from; Write with AI can look at the post's photo or video first (2026-12-24: a checkbox; the browser takes a few frames and the video's sound, the server writes the sound down with OpenAI's transcription or Gemini and the AI looks at the frames with it, `StudioLook`, `/studio-ai-hear`, `/studio-ai-look`; the caption is written from that with the admin's words as the instructions); the words of a share to the John Tugare profile are, per post, the AI's (with an optional note for it), the post's own caption or the admin's own (2026-12-24, target options `profileWords` / `profileCaption` / `profileNote`); Drafts: a Save to drafts button on every step of a new post keeps it as it is, finished or not, and Studio > Drafts (`/studio-drafts`) lists them with what each still needs, to continue in the composer or delete; one platform of a post that failed or still waits can be canceled on its own (2026-12-24: Cancel beside Retry in the Scheduler's post window, Flows and Logs, `action=cancelTarget`; the post's other platforms go on); the Post designer can start from blank (2026-12-24: the start step's Start from blank, the "Empty page" template, a white page with nothing on it, first in the gallery beside the "Blank brand page"); the Post designer's colour rows (background, text, shapes) have, after the company's colours, the colours used, Any colour (a colour picker), a hex field and a dropper (2026-12-24); a design can have up to 20 pages (2026-12-24: the page strip under the picture, Add page, move, delete; Export makes one image a page and Schedule this post takes them all as one post, `doc.pages` with page 1 on top); a post can have photos and videos together (2026-12-24: step 3 takes any mix; Instagram (a carousel, videos 3 to 60 s) and the John Tugare Facebook profile (Sharer 1.17.0, `StudioExtensionPosts::MIXED_AGENT`) post them all as one post, config `mixed` / `mixVideoSeconds`; every other platform gets its own pick in step 4, picked by itself and changeable with ticks (the Facebook Page: photos only, its API; LinkedIn, Pinterest: photos or one video; Reddit: photos; YouTube, TikTok: one video), kept as the target's own `mediaIds`); TikTok can also be posted through the Sharer extension (2026-12-26: Settings > "My TikTok (through the extension)" for a company with TikTok ticked, account meta `app: extension`; TikTok Studio's upload page in the signed-in Chrome, `tiktok_post` / `tp-<id>`, Sharer 1.18.0 `tiktok.js`, `StudioExtensionPosts::TIKTOK_AGENT`; who can watch, comments / Duet / Stitch, AI label; TikTok API accounts unchanged); reels in parts (2026-12-26: 2+ videos in one composer become one post each, "Part 1" / "Part 1 of 8" / "1/8" at the end or start of the first line of the words and titles, Part 1 at the time picked and each next part a chosen gap later, all saved at once or none; `studio_posts.series`, `StudioPost::withPart`, `saveParts`); Facebook > Group manager > Group finder (`/studio-group-finder`, 2026-12-27; was the "Find and join groups" card on the Groups page): Facebook groups found and joined in batches, each for one company picked when it is made, with its own search words and settings (members, privacy, posts a week, skip words, joins and searches a day, minutes apart, search again every 7 / 14 / 30 days or once, the AI's answers to join questions); several run at once and take turns, all together at most 10 joins and 12 searches a day, 20 minutes apart; the groups go on that company's list; the earlier search words and settings became one anee.io batch "Earlier search words" (the groups already found stayed on their lists); a group queued by hand joins through its company's batch (`studio_group_finder_batches`, `StudioGroupFinder::nextTask`, migration `2026_12_27_100000`); Facebook > Friend finder (`/fb-friends`, `fbf_` tables): John Tugare's own profile sends friend requests, slowly and within daily limits, in two divisions: Influencers in groups (professional accounts with 15,000+ followers that post every week, found in the Facebook groups he joined) and Friends of friends (people in his friends' lists with many friends or followers whose work and posts match the topics picked); every number changeable in its Settings or per batch; batches (a name, a goal, groups in company tabs or topics, who to look for; one of each division runs at a time, each with its own animated flow and report), scored by the AI, one shared daily number and one shared cancelling of unanswered requests after 15 days, through the Sharer extension (1.10.0); Facebook > Marketplace manager (`/fb-marketplace*`, `fbm_` tables, 2026-12-23): new Marketplace listings (photos, title, price, category, condition, description, the AI can write them) put up by the Sharer extension 1.12.0 (`marketplace.js`), and the Marketplace inbox answered by reply flows the admin builds in the flow builder (AI replies, AI decisions, written messages, waits for a reply, follow-ups, hand over to me), its Inbox showing what needs the admin (approve / edit / cancel, answer from DS AXIS); what is on Facebook already is brought in once the manager is opened (Sharer 1.13.5, `FbmImport`): only the admin's own listings (on Your listings, a card with a seller's control or its own "Listed on" / status line on it, found by its link, photo or price, a crossed-out old price beside the new one no second price, Facebook's "Tip: Renew your listing?" never a title; the extension also sends the page's words and the AI reads them (`fb:marketplace`, `FbmImport::readWithAi`) for any listing of yours it missed, only a title the words show, each with the photo shown right before its title (1.13.5); the Overview lists every card it saw there, yours or not and why, and what the AI read; never a page Facebook opened instead; the Marketplace profile only gives their addresses; a listing whose page is someone else's is taken out; 1.13.1 had also brought in other sellers' listings, all taken out on 2026-12-23), then each one's words and photos and every inbox chat (Sharer 1.14.0: also the inbox rows that open the chat in a small box without an address, pressed by the buyer's name, their address learned once open; Messenger's "Marketplace" chats when the inbox page shows none, "unsure" chats there about none of your listings never answered by a flow by itself; and the AI reads the inbox page's words when no chat could be picked out; the Overview's "What the extension saw in your inbox"; every import read the inbox again on 2026-12-23, and listings with only the small cover had their page read again for bigger photos; the Listings cards are compact; Sharer 1.14.1: each chat is opened and read (on MySQL no chat without an address had ever been read: its JSON keeps a space after each ":", so never LIKE on a json column), with the time Facebook shows for its last message (never the buyer's "active 19m ago" badge) in the inbox's own order, the item it is about shown above it with its photo, the last message as the inbox showed it while it waits to be read, and the AI reading a chat's words when no message could be picked out; every inbox and every chat with no message read again on 2026-12-23; Sharer 1.14.2 (2026-12-24): Facebook's screen-reader lines ("Message sent 9 December 2026, 04:27 by Lito: ...") are split into who wrote each message and when (`FbmChatLines`; "by You" is the admin; the account's days read day first or month first as its pages write them, `values.dateOrder`), Facebook's own lines (its scam notice, "is waiting for your response", quick answers) left out, what was kept before put right once by a migration (`FbmImport::tidyChats`, also a chat row read one place up and Facebook's "· Listed on" taken as a listing); the Inbox lists chats by their last message's time (Newest / Oldest first) with Unread (not opened here yet, `unseen`), Buyer wrote last (`lastFrom`) and By item, the messages searched too), read quietly (nothing from before is answered; chats ending with the buyer's message are listed as Not answered, to answer or give to a flow), and Your listings read again every day so a sale on Facebook shows here; Sharer 1.15.0 (2026-12-24, `FbmUpkeep`, `FbmScan`, migration `2026_12_24_300000_fb_marketplace_per_listing`): each listing has its own reply flow (`fbm_flows.listingId`; a listing without one is not answered by itself; Make one blank, ready-made or as a copy, Copy to listings; the old flows for every listing are under "Flows on no listing" with Use it for...), a listing can be set Not needed (hidden everywhere, never read from Facebook again, its chats out of their flow and the Inbox; Listings > Not needed brings it back), a listing can keep its chats out of the Inbox while the AI works them (`inboxAfterFlow`, until the flow's "Show in my inbox" step, a hand-over or you answering: `shownAt`; Inbox > Show them), the Inbox filters are Open / In a flow / All (Needs you, To approve, Done and Ignored removed), each buyer's Marketplace profile is linked from the chat and read once (rating, ratings, joined, where, badges; `mp_buyer`), an inventory per listing (how many, how many sold, Sold one; none left makes it sold and, with "Keep Facebook in step", marks it sold or available again on Facebook: `mp_card`) read by the flow's "If..." step (none left, N or fewer, at least N, sold, counted; `{stock_left}`), expired listings renewed only where Facebook offers Renew (never Relist) about every 3 days at a random minute in the hours and sooner when the day's read sees one expired, and the AI checks how Facebook draws its Marketplace pages about every 30 days at random (sooner after two read problems in a day: `mp_scan`), learning Facebook's new words per admin (`task.hints`; never a listing's title or a buyer's name), all switchable in Settings > Automatic upkeep; pictures shimmer while they load; `MIN_AGENT` stays 1.14.1, the new steps wait for 1.15.0; Sharer 1.16.0 (2026-12-24, migration `2026_12_24_400000_fb_marketplace_reply_photos`, `fbm_messages.photos`): replies with photos, from the Inbox (uploaded, pasted, dropped, or the chat's listing's own photos, 10 at most) and from flows (a "Send a message" step sends the listing's photos it ticks and photos uploaded to the step; an "AI reply" step sends the listing's photos with its answer when the buyer asks for pictures, the AI deciding), attached in the Facebook chat by `marketplace.js` (a reply with photos waits for 1.16.0, `FbMarketplace::PHOTO_AGENT`); Sharer 1.17.1 (2026-12-24, migration `2026_12_24_600000_fb_marketplace_notices_out`): only the inbox's own chats are read: Facebook's "New notification" pop-up ("Your ad for ... is scheduled or running") had come in as a chat, now refused by the extension (rows inside `[role="main"]`, never a notification box, dialog or alert) and by the server from any extension (`FbmImport::notChat`: Facebook's own names and notice texts, never one of your listings' titles; learned `notChat` words), the ones in taken out by the migration (`FbmImport::takeOutNotices`, never a chat we or a flow wrote in); an unread chat's row (Facebook's hidden "Unread" first line) had been skipped, so new chats were missed, and is read now (the Overview asks for 1.17.1, `FbMarketplace::INBOX_AGENT`); the Inbox has a Check the inbox now button (2026-12-25, `fb-marketplace.inbox-check`, `FbMarketplace::checkInboxNow`): the extension reads the inbox and its new chats at its next minute, before its time, outside the hours (for `CHECK_MINUTES` 20, sending nothing then) and with the manager switched off, never while it is paused; the chats waiting for an answer (2026-12-25, `FbmWaiting`: the buyer wrote last and no switched-on flow is answering, handed to you, or a reply for your OK; never one with a reply on its way, ignored, done, held or not needed) are a number on every page: the top bar's Marketplace icon (the newest few, how the inbox is read now, Check now; asked for every minute at `/fb-marketplace-waiting`, a toast when a new one starts waiting) and the sidebar's Facebook, Marketplace manager and Inbox badges; Inbox > Waiting for you shows them; a chat can be archived (2026-12-25, `fbm_threads.archivedAt`, migration `2026_12_25_100000_fb_marketplace_archive`, `FbMarketplace::archive` / `unarchive`; the Chat menu, or Inbox > Select for many, `fb-marketplace.threads-archive`): out of its flow, the Inbox, the counts and the waiting number, never read from Facebook again or answered (`inInbox` leaves it out), a new message from the buyer only noted (`context.archivedNew`); Inbox > Archived lists them, Bring back (or answering it) returns it, read again quietly when the buyer wrote meanwhile; answering a chat that needs you (your reply, one you approve or send again, or an answer on Facebook itself) takes it out of Needs you and the waiting number (2026-12-26, `FbmEngine::youAnswered`; before, it stayed Needs you): the chat is yours (`context.yours`), no flow answers it and the buyer's next message makes it need you again, until Back to the flow, a flow you put it in or Done; the chats answered before were put right by migration `2026_12_26_100000_fb_marketplace_answered_chats`; only Marketplace chats (2027-01-01, Sharer 1.21.0, `FbMarketplace::INBOX_AGENT`): the inbox read had at times brought in the admin's own Messenger chats (Messenger's list read before its Marketplace folder opened) and could open the personal chat with the same buyer; now the extension waits for the folder, takes only Messenger rows named "Buyer · Item" (`dot`) and closes a chat that is not the one asked for (`wrong_chat`), and the server (any extension) lets a new Messenger chat in only with an item or one of your listings on its row (`marketplaceRow`), never matched by the buyer's name alone, never bringing back one it took out; the own chats already in were taken out by migration `2027_01_01_100000_fb_comments_and_marketplace_repeats` (`FbmImport::takeOutPersonal`); Facebook > Comments manager (`/fb-comments`, `/fb-invites`, `/fb-comments-settings`, `fbc_` tables, 2026-12-29): the comments on John Tugare's posts read from Facebook's professional dashboard Comments manager by the Sharer extension 1.19.0 (`comments.js`; untested on real Facebook), each comment's post (and the comments around it) read before the AI writes a short reply in easy Taglish in his own way of answering (`FbcAi`, the Settings' "What the AI should know"), To approve (Approve, change then approve, Write again with a note, Skip, Approve every reply shown) / Replying / Done / Skipped; a reply approved in his own words (or written with no AI words) goes into Studio > My writing as a `comment` sample with the post and comment it answered (`StudioVoice::addComment`, `studio_voice_samples.context`), from which the AI learns how he answers comments (`voice.commentNotes`, `learnComments`) for the next replies and his posts' writer (`commentBlock`, `block`); the extension writes the reply under the comment on its post, else from the Comments manager itself (`replyVia` manager), never twice (a pressed Send that may have gone is "Check Facebook": It is there / Try again); the pace: the AI plans each day once (`FbcPace::planWithAi`) from the last 7 days of everything the extension did on the account (replies, invites, group and profile shares, friend requests, Marketplace messages, limits), the rules until then, always inside the Settings and hard limits (60 replies, 10 an hour, 50 invites, 10 friend requests a day; 40% the first 3 days, 70% to day 7), in 2 to 4 spells of the day with random gaps and breaks; Facebook's limit or security message pauses everything 48 to 96 hours; Invite people (the professional dashboard's `invite_people`, a few a visit, never "Invite all") with a few friend requests, counted in the Friend finder's day (`FbFriendPace::sentToday`) and stopped while it is paused; `fb:comments` every minute; each comment kept once (2027-01-01: comments left aside as old or skipped had come back as new, because Facebook's newer links write the comment's id in base64 and its words change between reads): `FbComments::commentIdOf` / `comments.js` `cidOf` read the id however it is written, `findIn` matches by the id, else the same person and words ("See more" left out), an old comment is also left aside on later reads (`oldHours`: the time since the last read + 24 h, 2 to 7 days), and the copies already kept were taken out and the old ones left aside by `FbComments::tidy` in the same migration; tests `FbCommentsTest` in the Studio suite; the sidebar's Facebook group is in four: Group manager, Friend finder, Marketplace manager, Comments manager; a Personal account per admin (2026-12-31, `studio_brands.ownerId`, `StudioBrand::visibleTo` / `personalFor`, migration `2026_12_31_300000`): every admin connects their own Facebook profile, Instagram and LinkedIn in Studio > Settings > Personal account (the first admin, admin@themesbrand.com, keeps John Tugare's; the others get `personal-{id}`), the companies are shared by every admin, each admin's LinkedIn profile is copied on every company as their own (later 2026-12-31: "make company LinkedIn posts go to each admin's own profile"; `StudioAccount::usableBy`, migration `2026_12_31_400000`), another admin's accounts and LinkedIn are out of reach, and My writing is learned per admin (`voice.{name}.u{id}`); LinkedIn > Comments is a comments manager (2026-12-31, migration `2026_12_31_200000`): the AI writes a reply for each comment from its post and thread, the admin approves it (one by one, ticked, or after Write again with a note), and a reply approved in their own words goes into My writing as a LinkedIn comment reply; TouristGuide.ph is a Studio company (2027-01-02, brandKey `touristguideph`, theme `touristguide`: white cards with a sunset gold to orange highlight, deep navy text, Plus Jakarta Sans + Inter, its logos `public/studio-app/brands/tg-*.png`; Facebook Page, Instagram, YouTube, TikTok, Pinterest, LinkedIn; migration `2027_01_02_500000_studio_touristguide_and_vetdentistry`) with ready-made posts in English for international travellers built on touristguide.ph's own pages (`database/data/studio-library/touristguideph`, more trivia than the others) and its editor trivia cards (`database/data/studio-trivia/touristguideph.json`), and a new pillar **Trivia** for every company (`trivia`, key code `tri`; Post designer templates `libttri` / `libttri2`); Veterinary Dentistry is one too (`vetdentistry`, see its row); a **Facebook group** is a platform of its own (2027-01-02, `fbgroup`): each group a destination of its company (Settings > "Add a Facebook group": its address and name; one `StudioAccount`, externalId `g_<group id>`), posted by the Sharer extension 1.22.0 as the signed-in profile (task `group_post`, `gp-<targetId>`, `StudioExtensionPosts::GROUP_POST_AGENT`; words, a link, photos and videos like the profile; a group that holds new posts for its admins gives Posted with a note, a group the profile is not in fails saying so, a lost try is never looked for and fails as unsure); see codebase-architect §10.7 and §10.8 |
| Meetly | Meetly | The video-meeting SaaS (its own app): client registry with live usage, plan / hour-pack checkouts priced here (GCash receipt read by the AI, or PayPal), payment reviews, events back to Meetly, support desk — linked by a signed API both ways; PayPal can be tested with fake money (2026-12-29: Settings' "Test with PayPal's Sandbox" switch, `MEETLY_PAYPAL_CLIENT_ID_SANDBOX` / `_SECRET_SANDBOX`; a payment the Sandbox took is `isTest`: marked Test, never an /ecom-orders sale, in no money total; each order is finished on the account it was made on, `paypalMode`); how its buyers pay is set in Settings > Payments since 2026-12-29 (the payment part of its Settings moved there): several GCash and bank accounts, each with its QR, the buyer picking one (`method` gcash / bank, `accountId`) and uploading a screenshot of the GCash or bank transfer receipt for the AI, the account kept on the payment (`payAccountId`, `payAccount`) |
| Veterinary Dentistry | Veterinary Dentistry (`app/Modules/VetDentistry`, `vd_` tables, pages `/vd-*`, views `vd::`, 2027-01-02) | The veterinary dentistry business's own module (sidebar Businesses), in parts a sub account can be given one by one (see Admin Users below): Dashboard (`/vd-home`); **Group Poster** (`/vd-poster`): Studio for the company "Veterinary Dentistry" (brandKey `vetdentistry`, platforms Facebook group and Facebook Page; its look is a placeholder until the owner's earlier post images come), posting now or at a time to the Facebook groups the signed-in profile belongs to through the Sharer extension 1.22.0 (Studio's `fbgroup` platform, see Studio), with the Post designer, the editor, the Post library and the Scheduler; a sub account with only this part sees only this company in Studio, none of the Facebook module's group pages; **SEO Manager** (`/vd-seo`): the main WordPress website put into SEO Manager (business `vetdentistry`, `WpSites::linkSeo`) with the **DS AXIS SEO Connector** plugin, which puts DS AXIS's visitor snippet on its pages (`WpSites::pushSnippet`) and lets SEO Manager change its SEO titles and descriptions after a person's Approve (see SEO Manager); **Email support** (`/vd-support*`, `vd_support_*`): the support mailbox read every minute (IMAP and SMTP through Lead Finder's `ImapClientService` / `SmtpMailerService`), each new email a ticket `VD-000123` (`config('vetdentistry.ticket_prefix')`; replies threaded by the number in the subject, then In-Reply-To / References, then the same sender and subject within a few days; new / open / waiting / solved / closed, priority, assignee, tags, internal notes, a timeline), templates with merge fields (`{customer.first_name}`, `{ticket.number}`, `{keap.tags}`, `{course.list}`, `{password_link}` made only when the reply goes, ...; an unknown field is warned about before sending), Teach the AI (prompts: when it applies, what to look up where, what to do, plus About us / tone), the AI writer in two steps (the read-only lookups in Keap and the course site it picks, run by DS AXIS and shown as "What the AI looked at"; then the reply and actions from a fixed list, every tag, course and sequence id checked against what the lookups returned; `SupportAi`, the shared AI key of Studio > Settings), nothing sent to a customer and nothing changed in Keap or WordPress before a person's Approve (the reply and each action; never sent twice: an unknown outcome is "check before sending again"), the Keap explorer (contacts, tags, orders, subscriptions, notes; apply or remove a tag, add to a campaign sequence, add a note, the password link; each behind a confirm modal and logged) and the Course access checker (the course site's `user_lookup`; Give access by the course's Keap tag then `sync_tags`, or enrol directly); **Keap through its official REST API with a Service Account Key** (Email support > Settings, header `X-Keap-API-Key`, `KeapClient`), not through an extension: it works without Chrome open and does not break when Keap changes its screens; the course site (LearnDash, linked to Keap) through the **DS AXIS Course Connector** plugin; **AI Event Creator** (`/vd-events*`, `vd_events`): prepared only, the owner sends the details later: an event's date, time zone and what it is; the AI writes the texts of its four steps (the event page, Zoom, the Keap flow, the numbers and the replay), each step waiting / drafted / ready / done / skipped; done by itself once its time is over (`EventPlanner`, `EventWorker`); **ClassMarker** (`/vd-classmarker*`, `vd_cm_*`): the old Course Report Generator (`C:\xampp\htdocs\classmarker`, scraper-canine.php) as a module: results read from ClassMarker's API by itself about once a day (`ClassmarkerWorker`), each course's monthly RACE CE roster (passed at 70% or more, a cleaned license, state, profession V / VT; `MonthReport`, `CmRules`), the admin's corrections per row, downloaded as .xlsx or written to the course's Google Sheet (a service account), 15 courses seeded; **WordPress sites** (`/vd-wordpress*`, `vd_wp_sites`): the main website and the course site, each with its connection code and its plugin's .zip (built from `resources/wordpress/dsaxis-seo-connector` / `dsaxis-course-connector`; HMAC-signed calls both ways, `resources/wordpress/CONTRACT.md`, `WpClient`, the plugin's hello at POST `/api/vd-wp/v1/hello`), Check connection; `vd:run` every minute (`VdWork`: Email support, ClassMarker, events, WordPress checks); see codebase-architect §10.22 |
| Cross-Venture | SEO Manager | Each business's websites (several per business) with Google Search Console and GA4 (one service account), tracked keywords (imported, positions by day) and Ubersuggest data (its official connection: the admin signs in once in Settings, then the server asks by itself, no Chrome needed; the "DS AXIS SEO Helper" Chrome extension is optional and only keeps what they browse there); a check reads the pages and the data, finds the problems, links searches to how their visitors behave, and Claude (key in its Settings) writes what to do and new titles / descriptions; Approve changes the page only where DS AXIS keeps it (TouristGuide.ph rg_* pages, anee.io website pages; read back, logged, Undo), everywhere else the action plan has the change to copy; deeper checks (structured data against Google's required fields, robots.txt, https / one address / soft 404s, Open Graph, viewport, language, canonicals, headings, redirect chains, the sitemap's bad addresses, mixed content, links, keywords missing from their page, speed on phones and what to fix first from Google's PageSpeed Insights, signed in with the Google service account or an API key, the steps in its Settings) with a Technical health list per site; the action plan, every open problem and Tracked keywords export to CSV with how to fix each and a brief for an AI (the action plan's CSV, 2026-12-29: only what is not done yet or everything, one company or every company, the open batches or Archived too; a batch's CSV: everything or only what is not done yet); automatic Ubersuggest research (nothing to pick: every site every few days, or Research now; the AI reads all of it together and writes a plan, its items go into the action plan and its keywords are tracked); Reports > Fix impact (did the fixes help: before / after with charts); Goals (what to change to get more sign-ups, leads and sales, from GA4 key events and, for TouristGuide.ph, its visitor behaviour reports; rules or Claude, each idea addable to the action plan); Action plan (`/seo-plans`): the one to-do list (the Problems page became part of it on 2026-12-21: what a check finds goes into the newest open batch by itself, Approve and Undo are there); Batches and Archived (2026-12-24): a batch whose things are all done (or skipped) is marked done and moves to Archived by itself within a minute (2026-12-29: no more waiting for DS AXIS's look at the website, an hour, or a day after the desktop app's last fix; its done things are still looked at from Archived, and a thing put back on the list, by "Not done after all", an undo or a fix taken back, brings a batch DS AXIS closed back to Batches), as does one marked done with the button; Open the batch again brings it back; per company, all the data read together and written as one batch of things to do per analysis, sorted into task groups; the admin can add their own things to a batch or make a batch of their own (an analysis never loses them); each thing can have the admin's own note for the AI, which every AI that works on it follows; what is marked done is checked again and again on the live website, and Reports > Batches keeps what changed 1 to 12 weeks after a batch was done; Desktop app (`resources/seo-desktop`, downloaded in Settings): a Windows app by the clock that twice a week (and, since 2026-12-31, about 10 minutes after a batch becomes ready: a new one or one switched on, Settings' "Also as soon as a batch is ready", `DesktopApp::readyNow`, no new .exe) takes the batches switched "Ready to be fixed" and fixes them with the local Claude Code: in each website's own git repository (a separate copy; checked, read by a second Claude, pushed, taken back when the site stops opening), and on anee.io in the page texts themselves (researched online, the facts checked, live at once with Undo in the action plan); each thing is marked done as soon as it is finished, then the sitemap goes to Google again; DS AXIS makes the complete analysis twice a week by itself; things in the admin's accounts (Google Analytics: key events, data retention, enhanced measurement, new events, custom dimensions; the tracked keywords in DS AXIS and in the Ubersuggest project) DS AXIS does itself on the server through Google's Analytics Admin API (the service account as Editor) and Ubersuggest's connection, Claude choosing from a fixed list, each change read back and logged with Undo, and what Google keeps to its own screens written as steps with an Open Google Analytics button (robot visits its looking finds are left out of DS AXIS's own numbers with Undo, and the steps for Google's Custom condition traffic filter are written with the same conditions; the admin's internet address is filled in by DS AXIS, never sent to the AI); what such a thing needs on the website itself (a tag on a page, a redirect) DS AXIS gives the desktop app as things of their own in the same batch ("Found by DS AXIS", 2026-12-24), never "ask your developer", and the things left to the admin before were asked again by the new rules; Content growth (`/seo-growth`): once a week per website, keyword research in rounds (Claude thinks of keywords, Ubersuggest's keyword ideas give the searches and difficulty, until enough good ones: enough searches, low competition), what people ask (Google suggestions, Search Console, AI assistants), then articles written to Yoast's SEO and readability rules and for answer engines and AI overviews (alt texts, titles, meta, Open Graph, schema), and what people ask answered (in an article, on a short answer page of its own (anee.io's Farmers' questions, `/question/...`; answer pages a week in its Settings), or as a section of answers added to a page the site has, for the desktop app, checked on the live page; each question says where on the page), one batch of "New article", "New answer" and "Answer what people ask on ..." things in the action plan: anee.io and TouristGuide.ph articles and answers published by DS AXIS with Undo (2026-12-24: what the site would refuse is put right first, `AneePages::fit` / `TgBlogPosts::fit`: blocks kept to what anee.io takes, pictures it does not have and links to missing pages left out, a free address, empty fields filled, texts cut to fit; an article on a search another anee.io page has already is skipped, its keyword off; one still refused is written again by itself, twice at most; TouristGuide.ph's read-back compares the JSON's content, never MySQL's rewritten text), the others through the desktop app; every article is a thing in the action plan from the moment it is chosen, before it is written (2026-12-23: every idea goes into the plan by itself, nothing waits on Content growth: the week makes only as many ideas as its articles and answer pages a week (Settings), the best first, and older ideas are added by the next minute's work), DS AXIS writes it there by itself and the desktop app waits until it is written; the articles are read and acted on in the Action plan only (Read the article, Publish, Take it down, Write again with a note, Skip on each one's thing; Content growth keeps the research, the ideas waiting and a count of what is in the plan per batch, and an old link to an article opens it in the Action plan); anee.io is the answer (2026-12-23): an article or answer on anee.io never hands the farmer a ready amount, rate, product or schedule, it says what the answer depends on and how it is worked out, names the anee.io tool that works it out for their own lot (anee.io's own list, its `GET /mother-api/pitch`) with its link and a call to action that names it, and every other site's articles lead to what the business offers with a call to action (a "Leads to ..." check); anee.io's existing posts (the blog and the Farmers' questions) are read one by one (Claude finds the ready answers) and the ones that do not lead to anee.io are rewritten by anee.io's writer and saved with Undo, up to 10 a day (Content growth > Settings), as "Recommend anee.io on ..." things (`seo_anee_refits`); Visitor behavior (`/seo-behavior`, moved from TouristGuidePh on 2026-12-23): how people use every website, TouristGuide.ph from its own recording, the others through DS AXIS's snippet, read by Goals and the action plan; Autopilot (2026-12-23): the dashboard's "What DS AXIS does by itself" lists every job SEO Manager runs on its own, when it ran and runs next, and what stops it (a key, the desktop app not seen); every check asks for each picture, style file, script, font and share picture the pages load (like a browser, trackers left out) and a broken one becomes a problem in the action plan, checked again after its fix, and on anee.io's pages DS AXIS puts in a working copy of a broken picture or takes it off by itself (with Undo); the AI's new titles and descriptions go on the pages DS AXIS keeps by themselves (Settings > Checks; a sound length, at most 10 a site a day, never a page field changed in the last 28 days or one whose change was undone; logged with Undo); new batches are ready for the desktop app by themselves, and anee.io / TouristGuide.ph articles go up without it; every page DS AXIS put up and each site's busiest pages are asked of Google's URL Inspection (`seo_index_checks`) until Google has them, one it still does not have after 10 days becoming a problem in the action plan; the analysis and the article planner are told what earlier changes, batches and articles did on Google; a WordPress website with the DS AXIS SEO Connector plugin connected on Veterinary Dentistry > WordPress sites is changed through the plugin (2027-01-02, `WordPressFixer`, fixer key `wordpress.<vd_wp_sites id>`, found by the site's host): its pages' SEO title and description in whichever SEO plugin it uses (Yoast, Rank Math, All in One SEO, SEOPress, else the connector's own), read back, logged, Undo writes the old value back (WordPress keeps a revision), and only after a person's Approve (the autopilot's titles and descriptions leave WordPress sites alone); reports and charts (`/seo-*`, `seo_` tables) |
| Cross-Venture | Sales & Orders | One list of every sale of every business (2026-12-29, sidebar Sales: `/sales-orders`, `/sales-order?id=`, `/sales-report`): LemonJuice's plans, hours and storage, anee.io's orders, TouristGuide.ph's Gold Points top-ups, Salpakan Generals on the web and in the app stores (Google Play) and the e-commerce stores, each with its company, product and item; a ledger (`sales_orders`, `SalesLedger`) read from each business's own tables (`app/Services/Sales/Sources/*`; `sales:sync` every 5 minutes, a page read again when the last read is older than 5 minutes, LemonJuice's and the web games' payments say when they change); a GCash or bank transfer sale the AI did not approve is "Needs a person": Approve / Reject here goes through that business's own code (`MeetlyPayments`, anee.io's mother-api through `AneeOrderActions`, `GoldPointTopups`, `GamePayments`), which gives what was bought (a LemonJuice storage pack, a plan, Gold Points, gems) and tells the buyer; e-commerce and app-store sales are shown and decided where they are; filters (when, ordered or paid, company, product, way of paying, account, status, channel, amount, search, tests), the Report (paid sales and orders over time, by company, best-selling items, way of paying, channel, status; each chart also a table) and CSV exports (every filtered sale, or the report by period and company); a sale that is not paid can be ignored (2026-12-29: Ignore on its page or ticked in the list, with a note; `ignoredAt` / `ignoredBy` / `ignoredStatus` / `ignoreNote`, `SalesLedger::ignore` / `unignore`): it moves to the Ignored tab and out of the lists, the counts, the report and the sales flows, and comes back by itself when it is paid, refunded or a new receipt comes in (`bringBack`); Email flows (2026-12-29, `/sales-flows`, the Email flows engine per company: `/sales-email-{lemonjuice,anee,touristguide,salpakan,store}-*`, audiences `sales_*`, `App\Services\Sales\SalesFlows`): unfinished checkout reminders (a pending or expired checkout N hours old, the buyer's newest, stopped when it is paid, a receipt comes in, another order is paid or it is ignored), receipt received, payment not accepted (with the reason) and thank you for your order, ready-made for every company and made switched off (`prefilled`) for the admin to check, `{pay_link}` from each business (`SaleSource::forBuyer`) or the flow Settings' pay link; see codebase-architect §10.19 |
| Cross-Venture | Settings | Settings > Payments (2026-12-29, sidebar Tools, `/settings-payments`): how buyers pay on the web, one place for every business (taken out of LemonJuice > Settings): several GCash and several bank accounts (`pay_accounts`: each with its QR code, switched on or off, in order; the first ready one of each kind is the main one), the AI receipt check (approve by itself, review hours, a guide), PayPal and its Sandbox test (`pay_settings`, `App\Services\Payments\PaySettings`; PayPal's keys stay in `MEETLY_PAYPAL_*`); LemonJuice reads them all (GET /site `accounts` / `bank`, each checkout); "Who uses these" copies the main accounts to anee.io's checkout (`as_site_settings` `pay.manual`) and TouristGuide.ph's Gold Points page (`rg_settings` gcash_payee_*), `PayMirror`; Salpakan Generals sells through Google Play; see codebase-architect §10.19 |
| Cross-Venture | Admin Users & sub accounts | (2027-01-02) An account is an **Admin** (`users.accountType` `admin`, every account made before: opens everything and manages the accounts) or a **Sub account** (`sub`), which opens only the modules ticked for it on Admin Users (`users.modules`, keys of `config/modules.php`: each module's label, sidebar section, page addresses and home; Veterinary Dentistry's parts one by one): the sidebar and the top bar show nothing else and `App\Http\Middleware\ModuleGate` (web group) answers 403 to every other page, deny by default (an address in no module is closed to sub accounts; `/` sends one to its first module's home, nothing ticked to `/no-access`; Admin Users is never a sub account's); `App\Support\ModuleAccess` (`can`, `pathAllowed`, `homeUrl`, `studioBrandKeys`: a Group Poster sub account sees only the `vetdentistry` Studio company; `sharedSettingsLocked`: Studio's shared settings are read-only for sub accounts); migration `2027_01_02_100000_users_account_type_and_modules`; the template's profile and password forms no longer change another account by its id. **A new page needs its address in a module of `config/modules.php`**, or sub accounts cannot open it; see codebase-architect §10.23 |
| Future | New Ventures | System designed for continuous growth |

**Key Understanding**: DS AXIS is the **ADMIN BACKEND**. Separate frontend systems will be built for customer-facing interfaces.

---

## 2. PACT Agent System

DS AXIS uses the PACT (Project Architecture & Code Toolkit) system for development. All agents work together using shared skill documentation.

### 2.1 Architect Skills (Knowledge Base)

These skill files document the system architecture. **Always consult before development:**

| Skill File | Purpose | Path |
|------------|---------|------|
| **codebase-architect** | System structure, patterns, conventions | `.claude/skills/codebase-architect.md` |
| **database-architect** | Database schema, relationships, types | `.claude/skills/database-architect.md` |
| **logic-architect** | Business logic, data flows, APIs | `.claude/skills/logic-architect.md` |
| **anisenso-course-architect** | anee.io frontend project architecture | `.claude/skills/anisenso-course-architect.md` |
| **ds-axis-agent-harmony** | Agent collaboration rules | `.claude/skills/ds-axis-agent-harmony.md` |
| **pact-skills-updater** | Skill synchronization guide | `.claude/skills/pact-skills-updater.md` |

### 2.2 PACT Agents

| Agent | When to Use |
|-------|-------------|
| **pact-preparation** | Research requirements, gather documentation before implementation |
| **pact-architect** | Design component structure, plan implementation strategy |
| **pact-database-engineer** | Create migrations, design database schema |
| **pact-backend-coder** | Implement controllers, models, services, API endpoints |
| **pact-frontend-coder** | Create Blade templates, JavaScript, CSS, DataTables |
| **pact-test-engineer** | Test, debug, and fix errors |
| **ui-ux-engineer** | Design and implement UI components |
| **performance-optimizer** | Optimize queries and code performance |
| **security-code-auditor** | Review code for security vulnerabilities |
| **code-consistency-analyzer** | Verify code follows established patterns |
| **library-scout** | Research libraries before implementation |

### 2.3 Development Workflow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    DS AXIS PACT DEVELOPMENT FLOW                        │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  1. UNDERSTAND REQUEST                                                 │
│     • Read relevant skill files (codebase, database, logic)           │
│     • Identify which module/venture this affects                       │
│                                                                         │
│  2. PREPARE (if complex)                                               │
│     • Use pact-preparation for research                                │
│     • Use library-scout if external libraries needed                   │
│                                                                         │
│  3. PLAN (if non-trivial)                                              │
│     • Use pact-architect to design solution                            │
│     • Follow existing patterns from codebase-architect                 │
│                                                                         │
│  4. IMPLEMENT                                                          │
│     • pact-database-engineer → Migrations (if needed)                  │
│     • pact-backend-coder → Controllers, Models, Logic                  │
│     • pact-frontend-coder → Views, JavaScript, CSS                     │
│     • ui-ux-engineer → Complex UI components                           │
│                                                                         │
│  5. VALIDATE                                                           │
│     • code-consistency-analyzer → Verify patterns                      │
│     • security-code-auditor → Check vulnerabilities                    │
│     • pact-test-engineer → Test and debug                              │
│     • performance-optimizer → Optimize if needed                       │
│                                                                         │
│  6. UPDATE DOCUMENTATION                                               │
│     • Invoke pact-skills-updater after significant changes             │
│     • Keep architect skills synchronized with codebase                 │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 3. Development Commands

```bash
# Install dependencies
composer install
npm install

# Build frontend assets
npm run build           # Production build (Vite)
npm run dev             # Development with HMR

# Run tests
php artisan test        # All tests (PHPUnit + Pest)
./vendor/bin/phpunit tests/Feature/ExampleTest.php  # Single test

# Database
php artisan migrate
php artisan tinker

# Development server (if not using XAMPP)
php artisan serve
```

---

## 4. Architecture Patterns

> **Reference**: For complete patterns, see `.claude/skills/codebase-architect.md`

### 4.1 Models

**All models MUST extend `App\Models\BaseModel`** which provides:
- Asia/Manila timezone for all timestamps
- Consistent datetime serialization (`Y-m-d H:i:s`)
- Fresh timestamps in Philippines timezone

```php
class ModelName extends BaseModel {
    protected $table = 'table_name';
    protected $fillable = ['usersId', 'fieldName', 'delete_status'];
    protected $casts = [
        'decimalField' => 'decimal:2',
        'cryptoValue' => 'decimal:8',
    ];

    // REQUIRED: Active scope for soft deletes
    public function scopeActive($query) {
        return $query->where('delete_status', 'active');
    }

    // REQUIRED: User scoping for multi-tenant data
    public function scopeForUser($query, $userId) {
        return $query->where('usersId', $userId);
    }
}
```

**Soft Delete Convention** - Uses `delete_status` column (NOT Laravel's SoftDeletes):
- Values: `'active'` or `'deleted'`
- Always filter: `->where('delete_status', 'active')` or `Model::active()`

**User Scoping** - All user-specific data uses `usersId` foreign key:
```php
$data = Model::active()->forUser(Auth::id())->get();
```

### 4.2 Controllers

**Standard CRUD Pattern:**
```php
// Index - List with filters
public function index(Request $request) {
    $query = Model::active()->forUser(Auth::id());

    if ($request->filled('start_date')) {
        $query->whereDate('created_at', '>=', $request->start_date);
    }

    $data = $query->orderBy('created_at', 'desc')->paginate(100);
    return view('page', compact('data'));
}

// Store - Create with validation
public function store(Request $request) {
    $validator = Validator::make($request->all(), [
        'field' => 'required|string|max:255',
    ], [
        'field.required' => 'Custom error message',
    ]);

    if ($validator->fails()) {
        return redirect()->back()->withErrors($validator)->withInput();
    }

    Model::create([
        'usersId' => Auth::id(),
        'field' => $request->field,
        'delete_status' => 'active',
    ]);

    return redirect()->route('index')->with('success', 'Created successfully');
}

// Destroy - Soft delete with ownership check
public function destroy($id) {
    $item = Model::where('id', $id)
        ->where('usersId', Auth::id())
        ->where('delete_status', 'active')
        ->first();

    if (!$item) {
        return response()->json(['success' => false, 'message' => 'Not found'], 404);
    }

    $item->update(['delete_status' => 'deleted']);
    return response()->json(['success' => true, 'message' => 'Deleted successfully']);
}
```

**JSON Response Format:**
```php
// Success
return response()->json(['success' => true, 'message' => 'Done', 'data' => $result]);

// Error
return response()->json(['success' => false, 'message' => 'Error', 'error' => $e->getMessage()], 500);
```

---

## 5. View/Template Patterns

> **Reference**: For complete patterns, see `.claude/skills/codebase-architect.md`

### 5.1 Layout Structure

**Master Layout:** `layouts/master.blade.php` (sidebar)

```blade
@extends('layouts.master')

@section('title') Page Title @endsection

@section('css')
    <!-- Page-specific CSS -->
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Category @endslot
        @slot('title') Page Title @endslot
    @endcomponent

    <!-- Flash Messages -->
    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <!-- Page content in cards -->
    <div class="card">
        <div class="card-body">
            <h4 class="card-title">Title</h4>
            <!-- Content -->
        </div>
    </div>
@endsection

@section('script')
    <!-- Page-specific JavaScript -->
@endsection
```

### 5.2 Form Pattern

```blade
<form method="POST" action="{{ route('store') }}">
    @csrf
    <div class="mb-3">
        <label for="field" class="form-label">Label <span class="text-danger">*</span></label>
        <input type="text"
               class="form-control @error('field') is-invalid @enderror"
               id="field" name="field" value="{{ old('field') }}">
        <div class="invalid-feedback">@error('field'){{ $message }}@enderror</div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
</form>
```

### 5.3 Delete Modal Pattern

```blade
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bx bx-trash text-danger me-2"></i>Confirm Delete</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to delete <strong id="deleteItemName"></strong>?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
            </div>
        </div>
    </div>
</div>
```

---

## 6. JavaScript Patterns

### 6.1 AJAX with CSRF Token

```javascript
$.ajax({
    url: '/api/endpoint/' + id,
    type: 'DELETE',
    data: { _token: '{{ csrf_token() }}' },
    success: function(response) {
        if (response.success) {
            toastr.success(response.message, 'Success!');
            location.reload();
        }
    },
    error: function(xhr) {
        toastr.error(xhr.responseJSON?.message || 'Error occurred', 'Error!');
    }
});
```

### 6.2 Delete Modal Handler

```javascript
let itemToDelete = null;

$('.delete-btn').on('click', function() {
    itemToDelete = {
        id: $(this).data('item-id'),
        name: $(this).data('item-name'),
        row: $(this).closest('tr')
    };
    $('#deleteItemName').text(itemToDelete.name);
    $('#deleteModal').modal('show');
});

$('#confirmDelete').on('click', function() {
    if (!itemToDelete) return;

    const $btn = $(this);
    $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');

    $.ajax({
        url: '/api/delete/' + itemToDelete.id,
        type: 'DELETE',
        data: { _token: '{{ csrf_token() }}' },
        success: function(response) {
            if (response.success) {
                $('#deleteModal').modal('hide');
                toastr.success('Deleted successfully!');
                itemToDelete.row.fadeOut(400, function() { $(this).remove(); });
            }
        },
        complete: function() {
            $btn.prop('disabled', false).html('Delete');
            itemToDelete = null;
        }
    });
});
```

### 6.3 Toastr Configuration

```javascript
toastr.options = {
    closeButton: true,
    progressBar: true,
    positionClass: "toast-top-right",
    timeOut: 3000
};
```

---

## 7. Database Conventions

> **Reference**: For complete schema, see `.claude/skills/database-architect.md`

| Convention | Format | Example |
|------------|--------|---------|
| Table names | snake_case with prefix | `ecom_products`, `as_courses` |
| Column names | camelCase | `usersId`, `taskCoin`, `originalPhpValue` |
| Primary key | `id` | bigint unsigned, auto-increment |
| Foreign keys | `{model}Id` | `usersId`, `taskId`, `productId` |
| Soft delete | `delete_status` | enum('active', 'deleted') |
| Ordering | `{item}Order` | `chapterOrder`, `topicsOrder` |
| Currency (PHP) | decimal(15,2) | `originalPhpValue` |
| Crypto values | decimal(20,8) | `currentCoinValue` |

### Module Table Prefixes

| Module | Prefix | Example |
|--------|--------|---------|
| Core | (none) | `users` |
| Crypto (removed 2026-12-15; its tables were kept with their data, nothing reads them) | `historical_`, `income_`, and the unprefixed `task`, `threshold_task`, `difference_history`, `notification_history`, `notification_email`, `notification_receiver`, `access-token` | `historical_price`, `income_logger` |
| E-commerce | `ecom_` | `ecom_products`, `ecom_orders` |
| anee.io | `as_` | `as_courses`, `as_topics` |
| Access/Tags | `axis_`, `clients_` | `axis_tags`, `clients_all_database` |
| Games | `games_` (rows keyed by `gameKey`) | `games_players`, `games_orders`, `games_runs`, `games_ad_daily` |
| Streamr (removed 2026-12-22; its tables were kept with their data, nothing reads them) | `streamr_` | `streamr_clients`, `streamr_orders` |
| Studio | `studio_` (camelCase columns, `delete_status`) | `studio_projects`, `studio_post_targets` |
| Facebook friend finder | `fbf_` (camelCase columns, `delete_status`; tests in the Studio suite) | `fbf_people`, `fbf_settings` |
| Facebook Marketplace manager | `fbm_` (camelCase columns, `delete_status`; tests in the Studio suite) | `fbm_listings`, `fbm_threads`, `fbm_messages`, `fbm_flows` |
| Facebook Comments manager | `fbc_` (camelCase columns, `delete_status`; tests in the Studio suite) | `fbc_comments`, `fbc_invites`, `fbc_settings`, `fbc_log` |
| Email flows (TouristGuide.ph, Salpakan Generals) | `mailflow_` (camelCase columns, `delete_status`; rows keyed by `audience`) | `mailflow_flows`, `mailflow_contacts`, `mailflow_runs`, `mailflow_sends` |
| Meet (removed 2026-12-14; its tables were kept with their data, nothing reads them) | `meet_` | `meet_rooms`, `meet_recordings`, `meet_clips` |
| Meetly | `meetly_` (camelCase columns, `delete_status`) | `meetly_clients`, `meetly_payments`, `meetly_events` |
| Settings > Payments | `pay_` (camelCase columns, `delete_status`) | `pay_accounts`, `pay_settings` |
| Sales & Orders | `sales_` (camelCase columns, `delete_status`; rows keyed by `source` + `sourceId`) | `sales_orders`, `sales_sources` |
| SEO Manager | `seo_` (camelCase columns, `delete_status`) | `seo_sites`, `seo_issues`, `seo_fix_log` |
| Veterinary Dentistry | `vd_` (camelCase columns, `delete_status`; migrations in `app/Modules/VetDentistry/Database/Migrations`; shared by the team, `usersId` / `createdBy` / `approvedBy` say who) | `vd_support_tickets`, `vd_wp_sites`, `vd_cm_results`, `vd_events` |
| CRM (removed 2026-12-17; its tables were kept with their data, nothing reads them) | `crm_` | `crm_leads`, `crm_forms` |
| CRM (2027-01-02; other table names than the removed one's) | `crm_` (camelCase columns, `delete_status`; migrations in `app/Modules/Crm/Database/Migrations`; shared by the team, `usersId` / `createdBy` say who) | `crm_contacts`, `crm_contact_companies`, `crm_tags`, `crm_contact_tags`, `crm_fields`, `crm_activities`, `crm_contact_leads`, `crm_views`, `crm_settings` |

**Resort Guru tables (rg_*)** live on the `resortguru` connection, not the main one: the Resort Guru screens (`resortGuruAdmin` controllers, `Rg*` models, `SeoAnalyzer`, `RgFrontend`, the Resort Guru views and the sidebar inquiries badge) go through `App\Support\RgDb` (`RgDb::table()`, `RgDb::schema()`, `RgDb::transaction()`, `RgDb::ref('rg_x')` in exists/unique rules, the `OnRgConnection` trait on models). Set `RG_DB_HOST`, `RG_DB_PORT`, `RG_DB_DATABASE`, `RG_DB_USERNAME`, `RG_DB_PASSWORD` (optional `RG_DB_SSL_CA`) to the shared database the Resort Guru site reads its content from (`onmartph_axis`, published to the live site with the frontend's `php artisan rg:cloud-sync-db`). Without `RG_DB_HOST` they fall back to the main connection, whose rg_* tables are an old copy (Aug 2026). Never write `DB::table('rg_...')` in new code. **Resort Guru uploads** (block builder, media library, tourist spot photos, author photos, page editor images) go through `App\Support\RgFiles::store()`: into the site's own Laravel Cloud bucket when `RG_BUCKET_CONFIG` (the site environment's `LARAVEL_CLOUD_DISK_CONFIG`, pasted as it is) or `RG_BUCKET_NAME` / `_KEY` / `_SECRET` / `_ENDPOINT` / `_URL` are set (`services.resort_guru`), else into the site's `storage/app/public` folder (`RG_FRONTEND_STORAGE_PATH`, default the XAMPP install). Content stores the root-relative `/storage/{path}`; a bucket file's `rg_media` row gets `meta_json` `{"disk": "bucket"}`, which the site reads to show it and to send `/storage/{path}` to the bucket. One copy of each file: never copy the site's library into a bucket of this app. In Blade, write JSON-LD keys as `"@@context"` (Blade reads `@context` as a directive).

**TouristGuidePh > Store traffic** (2026-12-30, `/resort-guru-store-traffic*`, `RgStoreTrafficController`): each store owner's business pages on the site, who visits them (country, device, source, first time or back, signed in or not; never names), when, what they tap, heatmaps of the page and of the guides it is shown on, and each visit step by step; read from the site's `/bh/api/stores` and `/bh/api/store` (resortguruph `StoreTraffic`) through `RgInsights`, so the site must run that code; linked from each client's page; see codebase-architect §10.21.

**SEO Manager > Visitor behavior** (moved from TouristGuidePh > Visitor Behavior on 2026-12-23: `App\Modules\SeoManager\Http\Controllers\BehaviorController`, routes `seo.behavior*` at `/seo-behavior*`, views `seo::behavior.*`; the old `/resort-guru-behavior*` addresses send a 302 there) shows how people use each website. Every site but TouristGuide.ph records through DS AXIS's snippet `public/seo-app/dsbh.js` into `seo_bh_*` tables (see codebase-architect §10.14). For TouristGuide.ph, the live site records it in its own Cloud database (tables `rg_bh_*`, never copied by `rg:cloud-sync-db`), so this admin does not query those tables: `App\Support\RgInsights::get()` reads the site's `GET /bh/api/{report}` over HTTP (key header `X-RG-Insights-Key` = `RG_INSIGHTS_KEY`, else `RG_INQUIRY_KEY`; site address `RG_INSIGHTS_URL`, else the frontend URL, and in production a .test/localhost URL falls back to `RG_INSIGHTS_LIVE_URL`, default https://touristguide.ph; 60 s cache; a Local / Live switch off production). Heatmaps iframe the real page with `?_hm=1` and post the click data into it; the site allows the frame only for this admin's origin (its `RG_ADMIN_ORIGINS`, else the origin of its `RG_MOTHER_INQUIRY_URL`). The Search Console tab uses `App\Support\GoogleSearchConsole` (service account JSON in `RG_GSC_CREDENTIALS`, optional `RG_GSC_PROPERTY`). Locally this app's Cloud DB needs TLS: set `MYSQL_ATTR_SSL_CA` (e.g. `C:/xampp/apache/bin/curl-ca-bundle.crt`) or every page returns 500.

**Testing warning**: `.env` points at the PRODUCTION database and `phpunit.xml` does not override it, so never run the default test suite. The Games module's tests have their own config on in-memory SQLite: `vendor/bin/phpunit -c phpunit.games.xml`.
The Studio module's tests likewise: `vendor/bin/phpunit -c phpunit.studio.xml` (see codebase-architect §10.8).
The Lead Finder (OutreachEngine) module's tests likewise, the Mailbox's with them (`LeadFinderMailboxTest`): `vendor/bin/phpunit -c phpunit.outreach.xml` (Google Places API (New) Text Search, faked).
The Meetly module's tests likewise: `vendor/bin/phpunit -c phpunit.meetly.xml` (Meetly, PayPal's sandbox and the receipt AI faked; see codebase-architect §10.10).
The main dashboard's Reports tab tests likewise: `vendor/bin/phpunit -c phpunit.dashboard.xml` (RG_DB_HOST emptied so the rg_ tables are in-memory too; see codebase-architect §6.1).
The SEO Manager module's tests likewise: `vendor/bin/phpunit -c phpunit.seo.xml` (RG_DB_HOST and RG_GSC_CREDENTIALS emptied; Google, Claude, the crawled pages and Ubersuggest faked; see codebase-architect §10.14).
The Email flows' tests likewise: `vendor/bin/phpunit -c phpunit.mailflows.xml` (RG_DB_HOST emptied; Resend, the mailboxes and Claude faked; see codebase-architect §10.16).
TouristGuidePh > Clients' tests likewise: `vendor/bin/phpunit -c phpunit.touristguide.xml` (RG_DB_HOST emptied; the site's accounts connection faked; see codebase-architect §10.17). The Marketplace manager's tests are in the Studio suite (`FbMarketplaceTest`).
Veterinary Dentistry's tests likewise, the sub accounts' with them (`ModuleAccessTest`): `vendor/bin/phpunit -c phpunit.vetdentistry.xml` (Keap, the WordPress plugins, ClassMarker, Google Sheets and the AI faked; mail fed through its own reader and sender; see codebase-architect §10.22). The two WordPress plugins' own tests run without WordPress: `php resources/wordpress/tests/run.php`.
The CRM's tests likewise: `vendor/bin/phpunit -c phpunit.crm.xml` (on Lead Finder's test base; SMTP, DNS and Resend faked; see codebase-architect §10.24).
Sales & Orders' and Settings > Payments' tests likewise: `vendor/bin/phpunit -c phpunit.sales.xml` (RG_DB_HOST emptied; anee.io's mother-api and the game server faked; see codebase-architect §10.19). LemonJuice's bank transfer and its approval from Sales & Orders are in the Meetly suite (`MeetlyBankTransferTest`, `MeetlySalesOrdersTest`).

---

## 8. Route Patterns

**Standard CRUD Routes:**
```php
Route::get('/resource', [Controller::class, 'index'])->name('resource')->middleware('auth');
Route::get('/resource-add', [Controller::class, 'create'])->name('resource.create')->middleware('auth');
Route::post('/resource-add', [Controller::class, 'store'])->name('resource.store')->middleware('auth');
Route::get('/resource-edit', [Controller::class, 'edit'])->name('resource.edit')->middleware('auth');
Route::put('/resource-update', [Controller::class, 'update'])->name('resource.update')->middleware('auth');
Route::delete('/resource-delete', [Controller::class, 'destroy'])->name('resource.destroy')->middleware('auth');
```

**DataTables Data Endpoint:**
```php
Route::get('/resource-data', [Controller::class, 'getData'])->name('resource.data')->middleware('auth');
```

**Addresses are ONE part, never nested, never with a slash at the end** (nested addresses break the pages' layout): `/resource-edit?id=5`, never `/resource/5/edit`, `/resource/data`, `{id}` in the path, a `Route::prefix()` group of sub-pages or `/resource/`. Pass ids as `route('resource.edit', ['id' => $id])` (a bare `route('x', $id)` gives `?5`), read them with `$request->query('id')` (or a `$id` argument, which `QueryRouteParams` fills from the query). Never name a `public/` folder like a page address. Only `/api/...` addresses other servers call may have more parts. Older modules (E-commerce, users, password, RSS feeds) still have nested addresses; TouristGuide was flattened on 2026-12-22, where `NoTrailingSlash` also sends `/resort-guru-x/` to `/resort-guru-x` (302; not app-wide, because some browsers remember old `/studio` → `/studio/` and `/seo-manager` → `/seo-manager/` 301s and would loop).

---

## 9. File Structure

```
ds-axis/
├── app/
│   ├── Http/Controllers/
│   │   ├── Auth/                    # Authentication
│   │   ├── Api/                     # API endpoints
│   │   ├── Ecommerce/               # E-commerce module
│   │   └── aniSensoAdmin/           # anee.io module
│   └── Models/
│       ├── BaseModel.php            # EXTEND THIS for all models
│       └── [Models by module]
├── resources/views/
│   ├── layouts/
│   │   ├── master.blade.php         # Primary sidebar layout
│   │   └── sidebar.blade.php        # Navigation menu
│   ├── components/
│   │   └── breadcrumb.blade.php     # Reusable breadcrumb
│   ├── ecommerce/                   # E-commerce views
│   └── aniSensoAdmin/               # anee.io views
├── routes/
│   ├── web.php                      # Web routes
│   └── api.php                      # API routes
└── .claude/skills/                  # PACT skill files
    ├── codebase-architect.md
    ├── database-architect.md
    ├── logic-architect.md
    ├── ds-axis-agent-harmony.md
    └── pact-skills-updater.md
```

---

## 10. Key Libraries

- **Backend:** Laravel 12, Laravel Sanctum, Yajra DataTables
- **Frontend:** Bootstrap 5 (Skote v4.3.0), jQuery, DataTables, Select2, Toastr, SweetAlert2, TinyMCE, Dragula
- **Build:** Vite with laravel-vite-plugin

---

## 11. Quick Reference Checklist

### Before Creating a New Feature:
- [ ] Read relevant skill files (codebase, database, logic)
- [ ] Identify which module/venture this belongs to
- [ ] Check existing patterns for similar features

### When Creating Models:
- [ ] Extend `BaseModel`
- [ ] Include `usersId` for user-scoped data
- [ ] Include `delete_status` with default `'active'`
- [ ] Add `scopeActive()` and `scopeForUser()` methods

### When Creating Controllers:
- [ ] Check user ownership before modify/delete
- [ ] Return JSON for AJAX with `success` boolean
- [ ] Use `Validator::make()` with custom messages

### When Creating Views:
- [ ] Extend `layouts.master`
- [ ] Include breadcrumb component
- [ ] Use Toastr for notifications
- [ ] Include CSRF token in AJAX calls

### When Creating Migrations:
- [ ] Use appropriate table prefix
- [ ] Use camelCase for column names
- [ ] Include `delete_status` enum column
- [ ] Include proper indexes

### After Significant Changes:
- [ ] Invoke pact-skills-updater to sync documentation
- [ ] Run code-consistency-analyzer to verify patterns
- [ ] Consider security-code-auditor for sensitive features

### UI/UX Text Visibility Checklist:
- [ ] Use `text-dark` for primary text on light backgrounds
- [ ] Use `text-secondary` for secondary/muted text (NOT `text-muted`)
- [ ] Use `text-body-secondary` for Bootstrap 5 helper text
- [ ] Ensure badge text is visible: `bg-info text-white`, `bg-warning text-dark`
- [ ] Verify table cell text uses adequate contrast
- [ ] Check dynamically generated HTML for proper text classes

---

## 12. UI/UX Visibility Guidelines

All PACT agents (especially `ui-ux-engineer`, `pact-frontend-coder`, `code-consistency-analyzer`) MUST verify text visibility and contrast when creating or reviewing UI components.

### 12.1 Text Color Classes (Bootstrap 5 + Skote)

| Context | Recommended Class | Avoid |
|---------|------------------|-------|
| Primary body text | `text-dark` | `text-muted`, unclassed text |
| Secondary text | `text-secondary` | `text-muted` (too light) |
| Helper/hint text | `text-body-secondary` | `text-muted` |
| Links | `text-primary` | Default browser blue |
| Success text | `text-success` | - |
| Warning text | `text-warning` + dark bg | `text-warning` alone |
| Error text | `text-danger` | - |
| On dark backgrounds | `text-white` | - |

### 12.2 Badge Visibility Rules

```html
<!-- CORRECT - Ensure text is visible -->
<span class="badge bg-info text-white">Info</span>
<span class="badge bg-warning text-dark">Warning</span>
<span class="badge bg-light text-dark">Light</span>
<span class="badge bg-success">Success</span>
<span class="badge bg-danger">Danger</span>
<span class="badge bg-primary">Primary</span>

<!-- INCORRECT - May have visibility issues -->
<span class="badge bg-info">Info</span>  <!-- Add text-white -->
<span class="badge bg-warning">Warning</span>  <!-- Add text-dark -->
```

### 12.3 Table Text Visibility

When rendering table content dynamically (JavaScript):
```javascript
// CORRECT - Explicit text color
html += `<td class="text-dark">${data.name}</td>`;
html += `<td class="text-secondary">${data.description}</td>`;

// INCORRECT - May inherit wrong color
html += `<td>${data.name}</td>`;
```

### 12.4 Dynamic Content Patterns

```javascript
// For dynamically generated content, always specify text colors:
const html = `
    <tr>
        <td><strong class="text-dark">${escapeHtml(item.name)}</strong></td>
        <td class="text-dark">${escapeHtml(item.value)}</td>
        <td><small class="text-secondary">${escapeHtml(item.note)}</small></td>
    </tr>
`;
```

### 12.5 Card Content

```html
<!-- Card with proper text visibility -->
<div class="card">
    <div class="card-header bg-primary text-white">
        <h6 class="mb-0">Title</h6>
    </div>
    <div class="card-body">
        <p class="text-dark mb-2">Main content here.</p>
        <small class="text-secondary">Helper text here.</small>
    </div>
</div>
```

### 12.6 Empty State Messages

```html
<!-- CORRECT -->
<div class="text-center py-4">
    <i class="mdi mdi-folder-open text-secondary" style="font-size: 2.5rem;"></i>
    <p class="text-dark mt-2 mb-1">No items found.</p>
    <small class="text-secondary">Add items to see them here.</small>
</div>

<!-- INCORRECT - Low visibility -->
<div class="text-center py-4">
    <i class="mdi mdi-folder-open text-muted" style="font-size: 2.5rem;"></i>
    <p class="text-muted mt-2 mb-0">No items found.</p>
</div>
```

### 12.7 Agent Verification Steps

When `ui-ux-engineer`, `pact-frontend-coder`, or `code-consistency-analyzer` reviews UI:

1. **Check static HTML** for proper text color classes
2. **Check JavaScript** that generates HTML for `text-dark`, `text-secondary` usage
3. **Verify badges** have appropriate text contrast
4. **Test empty states** for visibility
5. **Review tables** for cell text visibility
6. **Check modals** for content visibility

---

## 13. Common Commands for Agents

```
# Research before implementation
"Use pact-preparation to research [feature requirements]"

# Design a feature
"Use pact-architect to plan [feature implementation]"

# Database work
"Use pact-database-engineer to create migration for [table]"

# Backend implementation
"Use pact-backend-coder to create [controller/model/service]"

# Frontend implementation
"Use pact-frontend-coder to create [view/JavaScript]"

# UI/UX work
"Use ui-ux-engineer to design [component/page]"

# Verify patterns
"Use code-consistency-analyzer to verify [feature]"

# Security review
"Use security-code-auditor to review [feature]"

# UI visibility check
"Use code-consistency-analyzer to verify text visibility in [component]"

# Update documentation
"Use pact-skills-updater to sync architect skills"
```

---

## 14. Legacy Warnings

### Soft Delete Inconsistencies (Existing Code)
| Module | Pattern | New Code Should Use |
|--------|---------|---------------------|
| Users (and the Crypto tables, kept with their data after the feature was removed on 2026-12-15; nothing reads them) | `delete_status = 'active'/'deleted'` | **This one (preferred)** |
| E-commerce | `deleteStatus = 1/0` | Match existing for this module |
| anee.io (Ani-Senso code) | Mixed boolean/string | Match existing for this module |

### Tables to Avoid Modifying
- `access-token` (hyphenated name - legacy)
- `main-account` (hyphenated name - legacy)
- `customers` (Skote demo table)

---

*For detailed patterns and flows, consult the skill files in `.claude/skills/`. For multi-agent collaboration, see `ds-axis-agent-harmony.md`.*
