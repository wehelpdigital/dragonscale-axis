<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmListing;
use App\Models\FbmThread;
use App\Services\MailFlows\MailFlowAi;
use App\Services\Studio\StudioText;
use RuntimeException;

/**
 * Marketplace manager: what the AI does in a reply flow (Studio's AI key, StudioText):
 *  - reply():  answers the buyer's newest messages as the seller would, from the listing, the
 *              seller's notes (Settings) and the step's instruction; says when it cannot answer
 *              from what it knows (the flow then hands the chat over instead of guessing)
 *  - decide(): reads the chat and picks one of the step's choices
 *  - readListings(): reads the words of the seller's "Your listings" page (Sharer 1.13.4) and
 *              lists the seller's own listings on it, with their price and status
 *  - readInbox(): the chats on the words of the inbox (1.14.0); readChat(): the messages on the
 *              words of one chat (1.14.1), when the extension could not pick them out itself
 */
class FbmAi
{
    public static function available(): bool
    {
        return MailFlowAi::available();
    }

    /** The chat as lines for the AI: "Buyer: ..." / "You: ...", oldest first. */
    public static function transcript(array $messages): string
    {
        $lines = [];
        foreach (array_slice($messages, -24) as $m) {
            $lines[] = ($m['direction'] === 'in' ? 'Buyer' : 'You (the seller)') . ': ' . mb_substr(preg_replace('/\s+/', ' ', (string) $m['body']), 0, 600);
        }

        return implode("\n", $lines);
    }

    /** What the AI may say about the item. */
    public static function facts(?FbmListing $l, FbmThread $t): string
    {
        if (! $l) {
            return 'The item: ' . ($t->listingTitle ?: 'not known (the chat does not say which listing).');
        }
        $bits = [
            'Item: ' . $l->title,
            'Price: ' . $l->priceText(),
            $l->condition ? 'Condition: ' . (FbmListing::CONDITIONS[$l->condition] ?? $l->condition) : null,
            $l->category ? 'Category: ' . $l->category : null,
            $l->location ? 'Location: ' . $l->location : null,
            // (2026-12-24) the inventory
            $l->soldOut() ? 'IT IS ALREADY SOLD: NONE LEFT. Say it is sold out.' : ($l->stock !== null ? 'Stock: ' . $l->left() . ' left' : null),
            trim((string) $l->description) !== '' ? "Description:\n" . mb_substr(trim((string) $l->description), 0, 2500) : null,
            trim((string) $l->aiNotes) !== '' ? "Seller's notes for answering buyers (prices, meet-ups, stock):\n" . mb_substr(trim((string) $l->aiNotes), 0, 2000) : null,
        ];

        return implode("\n", array_filter($bits));
    }

    /**
     * The seller's reply to the buyer's newest messages.
     * @return array{text: string, unsure: bool, why: string}
     */
    public static function reply(FbmThread $t, ?FbmListing $l, array $messages, string $instruction, array $settings, int $photos = 0): array
    {
        $about = trim((string) ($settings['about'] ?? ''));
        // (2026-12-24) the step may send the item's photos with the reply when the buyer asks for pictures
        $pics = $photos > 0
            ? 'You can send the item\'s photos with your message (' . $photos . ' photo' . ($photos === 1 ? '' : 's') . '). Set "photos" to true ONLY when the buyer asks to see the item '
                . 'or for (more, actual or real) pictures, e.g. "pics po?", "actual pic?", "may picture ka?", "send more photos"; then your text says the photos are coming '
                . '(e.g. "Eto po ang pictures"). Otherwise set it to false. Never promise a video or a photo of something the listing does not show. '
            : '';
        $system = 'You are the seller on Facebook Marketplace, answering a buyer in the Marketplace chat. You write ONE chat message as the seller. '
            . 'Like a real Filipino seller: friendly, short (1 to 3 sentences, at most 300 characters), no greeting card language, no emojis unless the buyer uses them. '
            . 'Answer in the language the buyer uses (English, Filipino or Taglish). '
            . 'Use ONLY the facts given about the item and the seller. Never invent a price, a discount, stock, a meet-up place, a delivery option or a time that is not given. '
            . 'If the buyer asks something the facts do not answer, or wants something only the seller can decide (a lower price than the notes allow, a reservation, a time that is not given), '
            . 'do not guess: set "unsure" to true and write a short holding reply (e.g. that you will check and get back to them). '
            . 'Never share a phone number, address or payment account that is not in the facts. '
            . $pics
            . 'Answer ONLY with JSON: {"text": "...", "unsure": false, "why": "a few words on why unsure, or empty"' . ($photos > 0 ? ', "photos": false' : '') . '}.';
        $user = self::facts($l, $t) . "\n\n"
            . ($about !== '' ? "About the seller (meet-ups, payment, delivery, hours):\n" . mb_substr($about, 0, 2500) . "\n\n" : '')
            . 'The buyer: ' . ($t->buyerName ?: 'not known') . "\n\n"
            . "The chat so far (oldest first):\n" . self::transcript($messages) . "\n\n"
            . 'How to answer this time: ' . (trim($instruction) !== '' ? trim($instruction) : 'Answer their newest message helpfully.') . "\n\n"
            . 'Write the seller\'s next message now.';
        $answer = StudioText::complete($system, $user, 600, 0.5, [], 45, 'low');
        $json = MailFlowAi::object($answer);
        $text = trim((string) ($json['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('The AI did not write a reply.');
        }

        return ['text' => mb_substr($text, 0, FbmGraph::MAX_MESSAGE), 'unsure' => ! empty($json['unsure']), 'why' => mb_substr(trim((string) ($json['why'] ?? '')), 0, 200),
            'photos' => $photos > 0 && filter_var($json['photos'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    /**
     * Which path the chat goes down: one of the step's choices, or "other".
     * @param array $choices [{key, label, description}]
     * @return array{key: string, why: string}
     */
    public static function decide(FbmThread $t, ?FbmListing $l, array $messages, array $choices, string $instruction): array
    {
        $list = [];
        foreach ($choices as $c) {
            $list[] = '- ' . $c['key'] . ': ' . $c['label'] . ($c['description'] !== '' ? ' (' . $c['description'] . ')' : '');
        }
        $list[] = '- other: anything that fits none of the above';
        $system = 'You sort Facebook Marketplace chats for a seller. Read the chat and pick the ONE choice that fits the buyer\'s newest messages best. '
            . 'Answer ONLY with JSON: {"choice": "<key>", "why": "a few words"}.';
        $user = self::facts($l, $t) . "\n\nThe chat (oldest first):\n" . self::transcript($messages) . "\n\nChoices:\n" . implode("\n", $list)
            . (trim($instruction) !== '' ? "\n\nAlso: " . trim($instruction) : '');
        $answer = StudioText::complete($system, $user, 200, 0.0, [], 30, 'low');
        $json = MailFlowAi::object($answer);
        $key = strtolower(trim((string) ($json['choice'] ?? '')));
        $keys = array_column($choices, 'key');

        return ['key' => in_array($key, $keys, true) ? $key : 'other', 'why' => mb_substr(trim((string) ($json['why'] ?? '')), 0, 200)];
    }

    /**
     * The seller's own listings on the words of their "Your listings" page, as the Sharer extension
     * sent them (1.13.4: line by line as shown, a crossed-out old price as ~~PHP23,000~~), in the
     * order shown. Only what the words show: the caller checks each title is on the page.
     * @return list<array{title: string, price: string, status: string, listed: string}>
     */
    public static function readListings(string $words): array
    {
        $words = trim($words);
        if ($words === '') {
            return [];
        }
        $system = 'You read the words of a seller\'s own Facebook Marketplace page "Your listings" (facebook.com/marketplace/you/selling), line by line as the page shows them. '
            . 'Words between ~~ and ~~ are crossed out on the page: the old price of a listing whose price was lowered. '
            . 'List EVERY listing of the seller on it, in the order shown, each once: its title exactly as written; its current price exactly as written '
            . '(never a crossed-out one: when two prices stand together, the first is the current one); its status as Facebook writes it on the card '
            . '(Active, Sold, Pending, Draft, Out of stock, Expired... or "" when none is shown); and when it was listed as written ("" when not shown). '
            . 'Leave out: Facebook\'s tips and notices (such as "Tip: Renew your listing?", "Keep your listings up to date", "Promotion completed on ..."), '
            . 'lines such as "Listed on Marketplace · 57 clicks on listing", buttons (Mark as sold, Mark as available, Promote now, Share), the menus and filters, '
            . 'the "Marketplace profile" box, the "Promote your listings" preview (it shows one of the listings again: never list one twice), '
            . 'and anything that is not the seller\'s own listing (Today\'s picks, suggestions, other sellers\' items). Never invent one: only what the words show. '
            . 'Answer ONLY with JSON: {"listings": [{"title": "...", "price": "...", "status": "...", "listed": "..."}]}, or {"listings": []} when the words show none.';
        $json = MailFlowAi::object(StudioText::complete($system, "The page's words:\n" . mb_substr($words, 0, 40000), 8000, 0.0, [], 90, 'low'));
        if (! isset($json['listings']) || ! is_array($json['listings'])) {
            throw new RuntimeException('The AI did not answer with a list.');
        }
        $out = [];
        foreach (array_slice($json['listings'], 0, 400) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $one = fn ($k, $n) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($r[$k] ?? ''))), 0, $n);
            $out[] = ['title' => $one('title', 150), 'price' => $one('price', 40), 'status' => $one('status', 60), 'listed' => $one('listed', 60)];
        }

        return $out;
    }

    /**
     * The chats on the words of a seller's Marketplace inbox (1.14.0: when the Sharer extension could not pick
     * one row out of the page), in the order shown. Only what the words show: the caller checks each name is there.
     * @return list<array{name: string, title: string, last: string, when: string, unread: bool}>
     */
    public static function readInbox(string $words): array
    {
        $words = trim($words);
        if ($words === '') {
            return [];
        }
        $system = 'You read the words of a seller\'s Facebook Marketplace inbox (facebook.com/marketplace/inbox, the "Selling" chats, or Messenger\'s "Marketplace" chats), '
            . 'line by line as the page shows them. Each chat shows the other person\'s name, often with the item after a "·" ("Maria Santos · Rice thresher"), '
            . 'its last message ("You: ..." when the seller wrote it) and when ("2h", "Yesterday", "Dec 5": the time after the last message, as in "Is this still available? · 2w"; '
            . 'a short time on its own before the name, such as "19m", is when the person was last active on Facebook, never the time of the chat). '
            . 'List EVERY chat on it, in the order shown, each once: name exactly as written; title: the item exactly as written ("" when not shown); '
            . 'last: the last message exactly as written, with its "You: " when shown; when: as written ("" when not shown); unread: true only when the words mark it unread. '
            . 'Leave out: the menus and tabs (Selling, Buying, Inbox, Chats, Marketplace, Notifications), headings, buttons, Facebook\'s notices and tips, '
            . 'Facebook\'s notifications (a "New notification" box, "Your ad for ... is scheduled or running", someone reacted to / commented on / mentioned you), '
            . 'the people in the top bar, and anything that is not a chat. Never invent one: only what the words show. '
            . 'Answer ONLY with JSON: {"chats": [{"name": "...", "title": "...", "last": "...", "when": "...", "unread": false}]}, or {"chats": []} when the words show none.';
        $json = MailFlowAi::object(StudioText::complete($system, "The page's words:\n" . mb_substr($words, 0, 30000), 8000, 0.0, [], 90, 'low'));
        if (! isset($json['chats']) || ! is_array($json['chats'])) {
            throw new RuntimeException('The AI did not answer with a list.');
        }
        $out = [];
        foreach (array_slice($json['chats'], 0, 300) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $one = fn ($k, $n) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($r[$k] ?? ''))), 0, $n);
            $out[] = ['name' => $one('name', 160), 'title' => $one('title', 200), 'last' => $one('last', 300), 'when' => $one('when', 40), 'unread' => ! empty($r['unread'])];
        }

        return $out;
    }

    /**
     * The messages on the words of one Marketplace chat (1.14.1: when the Sharer extension could not pick them
     * out of the chat itself), oldest first, each the buyer's ("them") or the seller's ("me"), and the item the
     * chat names. Only what the words show: the caller checks each message is in them.
     * @return array{messages: list<array{from: string, text: string}>, item: string}
     */
    public static function readChat(string $words, string $buyer, string $title): array
    {
        $words = trim($words);
        if ($words === '') {
            return ['messages' => [], 'item' => ''];
        }
        $system = 'You read the words of ONE Facebook Marketplace chat between a seller (the user: "You") and a buyer, line by line as the page shows them. '
            . 'Facebook may write "You sent" before the seller\'s messages and "<name> sent" (or the name) before the buyer\'s; the seller\'s own lines may also start with "You:". '
            . 'At the top there may be the chat\'s header (the buyer\'s name, often with the item after a "·") and the listing card (the item\'s title and price): neither is a message. '
            . 'List EVERY message in the chat, oldest first, each once: from: "them" for the buyer\'s, "me" for the seller\'s; text: exactly as written. '
            . 'Leave out: Facebook\'s own lines (times and dates, "Seen", "Delivered", "Sent", "<name> started this chat", "View buyer\'s profile", "You can now message...", '
            . '"Marked as sold", ratings), buttons and menus, the listing card, the message box ("Aa") and anything that is not a message. When you cannot tell who wrote a message, leave it out. '
            . 'item: the item the chat is about, exactly as written ("" when the words do not show it). Never invent a message: only what the words show. '
            . 'Answer ONLY with JSON: {"messages": [{"from": "them", "text": "..."}], "item": "..."}.';
        $user = 'The buyer: ' . ($buyer !== '' ? $buyer : 'not known') . ($title !== '' ? "\nThe item, as the inbox showed it: " . $title : '') . "\n\nThe chat's words:\n" . mb_substr($words, 0, 12000);
        $json = MailFlowAi::object(StudioText::complete($system, $user, 4000, 0.0, [], 60, 'low'));
        if (! isset($json['messages']) || ! is_array($json['messages'])) {
            throw new RuntimeException('The AI did not answer with the messages.');
        }
        $out = [];
        foreach (array_slice($json['messages'], -40) as $m) {
            if (! is_array($m) || ! in_array($m['from'] ?? '', ['them', 'me'], true)) {
                continue;
            }
            $text = trim(mb_substr((string) ($m['text'] ?? ''), 0, 4000));
            if ($text !== '') {
                $out[] = ['from' => $m['from'], 'text' => $text];
            }
        }

        return ['messages' => $out, 'item' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($json['item'] ?? ''))), 0, 200)];
    }

    /**
     * 2026-12-24: the AI's check of how Facebook draws its Marketplace pages (FbmScan): whether the readers still find what
     * the pages show, what looks different, and the words the readers should learn, copied from the pages.
     * @param array $pages [{kind, path, ok, why, lines, controls, heads, found}]
     * @return array{healthy: ?bool, findings: list<string>, add: array<string, list<string>>}
     */
    public static function scan(array $pages, array $learned, array $known): array
    {
        $lists = [];
        foreach (FbmScan::LISTS as $name => $what) {
            $lists[] = '- ' . $name . ': ' . $what . (($learned[$name] ?? []) ? ' (learned already: "' . implode('", "', array_slice($learned[$name], 0, 40)) . '")' : '');
        }
        $system = 'You check, for a tool that reads a seller\'s Facebook Marketplace pages in their browser, whether it still understands how Facebook draws them. '
            . 'For each page the tool opened (Your listings, the Marketplace inbox, one chat, one listing\'s own page, the new listing form) you get its visible lines in order, '
            . 'its buttons and links ("controls"), its headings, and what the tool\'s readers found on it (for example how many listing cards, how many of them it took as the seller\'s own, '
            . 'how many chat rows or messages, whether it found the message box). Facebook changes its words and layout from time to time, in English or Filipino. '
            . 'Your job: (1) healthy: true when the readers found what the pages show, false when they clearly missed or misread something; '
            . '(2) findings: at most 6 short plain sentences on what looks different or wrong (e.g. "Your listings shows 4 listings but the reader took 2 as yours", '
            . '"The Renew button is now called Relist"), or one sentence saying all reads well; '
            . '(3) add: words for the tool\'s word lists, ONLY when a reader missed or misread something because of a word it does not know. Copy each word exactly from the lines or controls. '
            . 'Write it as it is for a whole line or button; end it with * for lines that start with it and go on; start it with * for lines that end with it; both for words inside lines. '
            . 'Never add a listing\'s title, a person\'s name, a price, a date or time, a number, or words that would also match ordinary listing titles or messages. Most checks need nothing added. '
            . 'Answer ONLY with JSON: {"healthy": true, "findings": ["..."], "add": {"<list name>": ["..."]}}.';
        $user = "The word lists:\n" . implode("\n", $lists)
            . ($known ? "\n\nNever add any of these (the seller's listings and buyers): " . implode(' | ', array_map(fn ($k) => mb_substr((string) $k, 0, 60), $known)) : '')
            . "\n\nThe pages:\n" . mb_substr(json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 70000);
        $json = MailFlowAi::object(StudioText::complete($system, $user, 3000, 0.0, [], 120, 'low'));
        if (! is_array($json) || (! array_key_exists('healthy', $json) && ! array_key_exists('add', $json))) {
            throw new RuntimeException('The AI did not answer as asked.');
        }
        $findings = [];
        foreach (array_slice((array) ($json['findings'] ?? []), 0, 6) as $f) {
            $f = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $f)), 0, 240);
            if ($f !== '') {
                $findings[] = $f;
            }
        }
        $add = [];
        foreach ((array) ($json['add'] ?? []) as $k => $words) {
            if (isset(FbmScan::LISTS[$k]) && is_array($words)) {
                $add[$k] = array_values(array_filter(array_map(fn ($w) => is_scalar($w) ? (string) $w : '', array_slice($words, 0, 30))));
            }
        }

        return ['healthy' => array_key_exists('healthy', $json) && $json['healthy'] !== null ? (bool) $json['healthy'] : null, 'findings' => $findings, 'add' => $add];
    }

    /**
     * A listing's title and description from what the admin typed about the item (Listings >
     * "Write it with AI"). Only what is given: no invented specs, brands or guarantees.
     * @return array{title: string, description: string}
     */
    public static function writeListing(array $in): array
    {
        $bits = array_filter([
            trim((string) ($in['title'] ?? '')) !== '' ? 'What it is: ' . trim((string) $in['title']) : null,
            trim((string) ($in['price'] ?? '')) !== '' ? 'Price: PHP ' . trim((string) $in['price']) : null,
            trim((string) ($in['condition'] ?? '')) !== '' ? 'Condition: ' . (FbmListing::CONDITIONS[$in['condition']] ?? $in['condition']) : null,
            trim((string) ($in['category'] ?? '')) !== '' ? 'Category: ' . trim((string) $in['category']) : null,
            trim((string) ($in['location'] ?? '')) !== '' ? 'Where: ' . trim((string) $in['location']) : null,
            trim((string) ($in['description'] ?? '')) !== '' ? "What the seller wrote so far:\n" . mb_substr(trim((string) $in['description']), 0, 3000) : null,
            trim((string) ($in['notes'] ?? '')) !== '' ? "The seller's notes (meet-ups, payment; do not put a lowest price in the listing):\n" . mb_substr(trim((string) $in['notes']), 0, 1500) : null,
        ]);
        if ($bits === []) {
            throw new RuntimeException('Type what the item is first.');
        }
        $system = 'You write Facebook Marketplace listings for a seller in the Philippines. '
            . 'A title buyers search for (at most 80 characters: what it is, the brand or size only when given). '
            . 'A description of 3 to 8 short lines: what it is, its condition, what comes with it, then how to get it (meet-up or delivery, only when given). '
            . 'Plain words, Taglish is fine when the seller wrote in Filipino. Use ONLY what is given: never invent a brand, a size, specs, a warranty or a reason for selling. '
            . 'No hashtags, no ALL CAPS, at most one emoji. Never write a phone number. '
            . 'Answer ONLY with JSON: {"title": "...", "description": "..."}.';
        $json = MailFlowAi::object(StudioText::complete($system, implode("\n", $bits), 700, 0.6, [], 45, 'low'));
        $title = trim((string) ($json['title'] ?? ''));
        $description = trim((string) ($json['description'] ?? ''));
        if ($title === '' && $description === '') {
            throw new RuntimeException('The AI did not write the listing.');
        }

        return ['title' => mb_substr($title, 0, 100), 'description' => mb_substr($description, 0, 5000)];
    }
}
