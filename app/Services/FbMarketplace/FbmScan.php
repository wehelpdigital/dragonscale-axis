<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmListing;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use Carbon\Carbon;

/**
 * Marketplace manager > the AI's check of Facebook's pages (2026-12-24, the user: "have a regular interval once a month
 * let's say or if issues come up to recheck the structure of marketplace so that everything will always be fixed when
 * pulling data ... at somewhat random to avoid suspicion").
 *
 * Every Settings > scanDays (30 by default, give or take 5 days, at a random minute inside the working hours), or sooner
 * when reads go wrong (issue(): twice in a day, no check in the last 3 days: within 20 to 120 minutes), the Sharer
 * extension (1.15.0, mp_scan, mk-<userId>) opens Your listings, the inbox, one chat, one listing's page and the new
 * listing form, only looking, and sends what each showed: its lines, buttons, headings and what its own readers found
 * there. fb:marketplace hands that to the AI (think()), which says whether the readers still find what the pages show and,
 * when Facebook's words changed (a button renamed, a new notice, Filipino words), which words the readers should know.
 * Those are learned per admin (values.hints.lists) and sent with every Marketplace step (hints()), where marketplace.js
 * adds them to its own words; the server's checks use them too (learned()).
 *
 * A learned word is a pattern: "Renew" (the whole line or button), "Listed on*" (lines starting with it), "*is waiting for
 * your response" (lines ending with it) or "*sold out*" (inside lines). It must be on one of the pages as it is, it can never
 * match one of your listings' titles or a buyer's name, and at most 10 are learned a list at a time (40 a list are kept).
 * One exception, for Facebook's own lines: a "listing" brought in from a card only (no address of its own, no other listing
 * with that title) may be one of them read as a title (as "Promote now" was): its words are learned as notTitle when they
 * are a button or link on the pages, and that "listing" is taken out.
 */
class FbmScan
{
    /** The word lists the readers use, with what each is for (the AI is told). */
    public const LISTS = [
        'notTitle' => 'Facebook\'s own lines and buttons on a listing card on Your listings, never a listing\'s title (e.g. "Promote now", "Renew listing", "Listed on ...")',
        'sellerControl' => 'Buttons only on the seller\'s own listing cards (e.g. "Mark as sold", "Mark as available", "Edit listing")',
        'statusWord' => 'A listing\'s status as a card writes it (e.g. "Active", "Sold", "Pending", "Out of stock")',
        'expiredLine' => 'A line on a card that says the listing expired or must be renewed to be seen again',
        'renewButton' => 'The button on a card that renews or relists an expired listing',
        'confirmButton' => 'The button that confirms in Facebook\'s small window after renew or mark as sold',
        'soldButton' => 'The button that marks a listing sold',
        'availableButton' => 'The button that marks a sold listing available again',
        'chatSystemLine' => 'Facebook\'s own lines inside a Marketplace chat that are not messages (notices, "... is waiting for your response", quick answers)',
        'sendButton' => 'The button that sends a chat message',
        'profileLink' => 'The link in a chat to the buyer\'s profile (e.g. "View buyer\'s profile")',
        'sellingTab' => 'The inbox tab with the chats about what you sell (e.g. "Selling")',
        'notChat' => 'The name on a box of the inbox page that is not a Marketplace chat, such as Facebook\'s notification pop-up (e.g. "New notification", "Meta Business Suite")',
        'nextButton' => 'The Next button of the new listing form',
        'publishButton' => 'The Publish button of the new listing form',
    ];

    public const PER_LIST = 40;

    public const PER_RUN = 10;

    /** A check handed out and never reported is given back after this (the extension opens five pages). */
    public const STEP_MINUTES = 25;

    private static array $cache = [];

    public static function forget(): void
    {
        self::$cache = [];
    }

    // ==================== the learned words ====================

    /** Lower case, letters and digits only, single spaces (marketplace.js does the same). */
    public static function norm(string $s): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)));
    }

    /** Does a line match a learned pattern ("x" the whole line, "x*" starting, "*x" ending, "*x*" inside, by whole words)? */
    public static function matches(string $pattern, string $text): bool
    {
        $pattern = trim($pattern);
        $pre = str_starts_with($pattern, '*');
        $suf = str_ends_with($pattern, '*');
        $core = self::norm(trim($pattern, "* \t"));
        $t = self::norm($text);
        if ($core === '' || $t === '') {
            return false;
        }

        return match (true) {
            $pre && $suf => str_contains(' ' . $t . ' ', ' ' . $core . ' '),
            $suf => str_starts_with($t . ' ', $core . ' '),
            $pre => str_ends_with(' ' . $t, ' ' . $core),
            default => $t === $core,
        };
    }

    /** list => [patterns] learned for this admin. */
    public static function lists(int $uid): array
    {
        if (! array_key_exists($uid, self::$cache)) {
            $row = FbmSetting::where('usersId', $uid)->first();
            $lists = (array) (((array) (((array) ($row->values ?? []))['hints'] ?? []))['lists'] ?? []);
            $clean = [];
            foreach (self::LISTS as $name => $_) {
                $clean[$name] = array_values(array_filter(array_map('strval', (array) ($lists[$name] ?? [])), fn ($p) => trim($p, "* \t") !== ''));
            }
            self::$cache[$uid] = $clean;
        }

        return self::$cache[$uid];
    }

    /** One of the words learned for this list matches the line. */
    public static function learned(int $uid, string $list, string $text): bool
    {
        foreach (self::lists($uid)[$list] ?? [] as $p) {
            if (self::matches($p, $text)) {
                return true;
            }
        }

        return false;
    }

    /** What every Marketplace step carries for marketplace.js: the lists with something learned. */
    public static function hints(int $uid): array
    {
        return array_filter(self::lists($uid), fn ($l) => $l !== []);
    }

    // ==================== when ====================

    /** Something did not read as expected: twice in a day (and no check in the last 3 days) brings the next check close. */
    public static function issue(int $uid, string $kind, string $note, Carbon $now): void
    {
        try {
            $row = FbMarketplace::row($uid);
            $v = (array) $row->values;
            $week = $now->copy()->subDays(7);
            $issues = array_values(array_filter((array) ($v['scanIssues'] ?? []), fn ($i) => is_array($i) && ! empty($i['at']) && Carbon::parse($i['at'], 'Asia/Manila')->gt($week)));
            $issues[] = ['at' => $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s'), 'kind' => mb_substr($kind, 0, 20), 'note' => mb_substr($note, 0, 200)];
            $issues = array_slice($issues, -20);
            $v['scanIssues'] = $issues;
            $c = FbMarketplace::settings($uid);
            $day = $now->copy()->subDay();
            $recent = count(array_filter($issues, fn ($i) => Carbon::parse($i['at'], 'Asia/Manila')->gt($day)));
            $last = ! empty($v['scanAt']) ? Carbon::parse($v['scanAt'], 'Asia/Manila') : null;
            $next = ! empty($v['nextScanAt']) ? Carbon::parse($v['nextScanAt'], 'Asia/Manila') : null;
            $soon = false;
            if ($c['scan'] && $recent >= 2 && ($last === null || $last->lt($now->copy()->subDays(3))) && ($next === null || $next->gt($now->copy()->addHours(3)))) {
                $at = FbmUpkeep::inHoursAt($now->copy()->addMinutes(random_int(20, 120)), $c);
                $v['nextScanAt'] = $at->format('Y-m-d H:i:s');
                $v['scanWhy'] = 'issues';
                $soon = true;
            }
            $row->values = $v;
            $row->save();
            if ($soon) {
                FbMarketplace::log($uid, 'scan', mb_substr('Reads of Facebook did not go as expected (' . $note . '): the AI checks how Facebook draws its Marketplace pages at '
                    . $at->format('M j, g:i A') . '.', 0, 500));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Settings > "Check now": within a few minutes. */
    public static function now(int $uid, Carbon $now): Carbon
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $at = $now->copy()->addMinutes(random_int(1, 4));
        $v['nextScanAt'] = $at->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        $v['scanWhy'] = 'you';
        $row->values = $v;
        $row->save();
        FbMarketplace::log($uid, 'scan', 'You asked the AI to check Facebook\'s Marketplace pages: at the extension\'s next step.');

        return $at;
    }

    /** The extension's step: the pages to look at, when the check is due. */
    public static function task(StudioShareSetting $ss, int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        $none = ['task' => null, 'wait' => 900, 'message' => null];
        if (! $c['scan'] || FbmImport::pending($row)) {
            return $none;
        }
        $v = (array) $row->values;
        if (is_array($v['scanAi'] ?? null) || ! empty($v['scanStepAt'])) {
            return $none;
        }
        if (empty($v['nextScanAt'])) {
            // the first check: within the next day, at a random minute in the hours
            $v['nextScanAt'] = FbmUpkeep::inHoursAt($now->copy()->addMinutes(random_int(120, 1200)), $c)->format('Y-m-d H:i:s');
            $row->values = $v;
            $row->save();

            return $none;
        }
        if (Carbon::parse($v['nextScanAt'], 'Asia/Manila')->gt($now)) {
            return $none;
        }
        if (! FbmUpkeep::agentNew($ss)) {
            return ['task' => null, 'wait' => 900, 'held' => true,
                'message' => 'Download the Sharer extension again (Studio > Settings): version ' . FbmUpkeep::NEW_AGENT . ' lets the AI check Facebook\'s Marketplace pages.'];
        }
        $uidListings = FbmListing::active()->forUser($uid)->needed();
        $pages = [['kind' => 'mine', 'url' => FbmImport::MINE_URL], ['kind' => 'inbox', 'url' => FbMarketplace::INBOX_URL]];
        $t = FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->whereNotNull('threadUrl')->where('threadUrl', '!=', '')
            ->orderByDesc('lastMessageAt')->first();
        if ($t) {
            $pages[] = ['kind' => 'chat', 'url' => (string) $t->threadUrl];
        }
        $l = (clone $uidListings)->where('status', 'listed')->whereNotNull('fbListingId')->inRandomOrder()->first();
        if ($l) {
            $pages[] = ['kind' => 'item', 'url' => FbmImport::itemUrl((string) $l->fbListingId)];
        }
        $pages[] = ['kind' => 'create', 'url' => FbMarketplace::CREATE_URL];
        $v['scanStepAt'] = $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        $row->values = $v;
        $row->save();

        return ['task' => ['id' => 'mk-' . $uid, 'type' => 'mp_scan', 'url' => FbmImport::MINE_URL, 'pages' => $pages],
            'wait' => 60, 'message' => 'Checking how Facebook draws its Marketplace pages'];
    }

    // ==================== what the pages showed ====================

    /** The extension's pages, kept small: [{kind, path, ok, why, lines, controls, heads, found}]. */
    public static function pagesOf(array $in): array
    {
        $one = fn ($x, int $n) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $x)), 0, $n);
        $out = [];
        foreach (array_slice($in, 0, 6) as $p) {
            if (! is_array($p)) {
                continue;
            }
            $lines = [];
            $budget = 9000;
            foreach (array_slice((array) ($p['lines'] ?? []), 0, 220) as $x) {
                $x = $one($x, 140);
                if ($x === '' || $budget <= 0) {
                    continue;
                }
                $budget -= mb_strlen($x);
                $lines[] = $x;
            }
            $found = [];
            foreach (array_slice((array) ($p['found'] ?? []), 0, 20, true) as $k => $x) {
                if (is_scalar($x) && preg_match('/^[A-Za-z]{1,20}$/', (string) $k)) {
                    $found[$k] = is_bool($x) || is_int($x) ? $x : $one($x, 80);
                }
            }
            $out[] = [
                'kind' => in_array($p['kind'] ?? '', ['mine', 'inbox', 'chat', 'item', 'create'], true) ? $p['kind'] : 'page',
                'path' => $one($p['path'] ?? '', 120), 'ok' => ! empty($p['ok']), 'why' => $one($p['why'] ?? '', 200),
                'lines' => $lines,
                'controls' => array_values(array_filter(array_map(fn ($x) => $one($x, 60), array_slice((array) ($p['controls'] ?? []), 0, 140)))),
                'heads' => array_values(array_filter(array_map(fn ($x) => $one($x, 80), array_slice((array) ($p['heads'] ?? []), 0, 12)))),
                'found' => $found,
            ];
        }

        return $out;
    }

    /** mk-<uid>: the pages were looked at; the AI reads them next (fb:marketplace), and the next check is planned. */
    public static function report(int $uid, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $c = FbMarketplace::settings($uid);
        $at = $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        unset($v['scanStepAt'], $v['scanWhy']);
        $v['scanAt'] = $at;
        $v['nextScanAt'] = FbmUpkeep::nextRound($now, $c['scanDays'], 5, $c)->format('Y-m-d H:i:s');
        $v['scanIssues'] = [];
        if (! $ok) {
            $v['scan'] = ['at' => $at, 'error' => mb_substr($said ?: $code ?: 'The pages could not be opened.', 0, 300), 'pages' => [], 'added' => []];
            $row->values = $v;
            $row->save();
            FbMarketplace::log($uid, 'error', mb_substr('The check of Facebook\'s Marketplace pages did not work: ' . ($said ?: $code), 0, 500));

            return 'The pages could not be checked: ' . ($said ?: $code);
        }
        $pages = self::pagesOf((array) ($result['pages'] ?? []));
        $summary = array_map(fn ($p) => ['kind' => $p['kind'], 'ok' => $p['ok'], 'why' => $p['why'], 'lines' => count($p['lines']), 'found' => $p['found']], $pages);
        if ($pages !== [] && FbmAi::available()) {
            $v['scanAi'] = ['at' => $at, 'pages' => $pages];
            $msg = 'Facebook\'s Marketplace pages were looked at (' . count($pages) . '): the AI reads them next.';
        } else {
            $v['scan'] = ['at' => $at, 'healthy' => null, 'pages' => $summary, 'added' => [],
                'findings' => [$pages === [] ? 'The extension sent no page.' : 'No AI key is set (Studio > Settings): what the pages showed is kept, nothing was learned.']];
            $msg = 'Facebook\'s Marketplace pages were looked at' . ($pages === [] ? ', but none came back.' : ' (no AI key: nothing learned).');
        }
        $row->values = $v;
        $row->save();
        FbMarketplace::log($uid, 'scan', $msg);

        return $msg;
    }

    /** fb:marketplace: the AI reads the pages waiting for it. */
    public static function aiRun(Carbon $now): int
    {
        $n = 0;
        foreach (FbmSetting::whereNotNull('values')->get(['id', 'usersId', 'values']) as $row) {
            if (! is_array(((array) $row->values)['scanAi'] ?? null)) {
                continue;
            }
            try {
                self::think((int) $row->usersId, $now);
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /** The AI reads what the pages showed: is all well, what looks wrong, which words to learn. */
    public static function think(int $uid, Carbon $now): ?string
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $wait = $v['scanAi'] ?? null;
        if (! is_array($wait)) {
            return null;
        }
        unset($v['scanAi']);
        $row->values = $v;
        $row->save();
        $pages = (array) ($wait['pages'] ?? []);
        $summary = array_map(fn ($p) => ['kind' => $p['kind'] ?? 'page', 'ok' => ! empty($p['ok']), 'why' => (string) ($p['why'] ?? ''),
            'lines' => count((array) ($p['lines'] ?? [])), 'found' => (array) ($p['found'] ?? [])], $pages);
        $known = self::known($uid);
        // (a "listing" read from a card only may be one of Facebook's own lines: the AI may name it)
        $loose = self::looseTitles($uid);
        $forAi = array_values(array_filter($known, fn ($k) => ! isset($loose[self::norm($k)])));
        $at = $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        try {
            $answer = FbmAi::scan($pages, self::lists($uid), array_slice($forAi, 0, 80));
        } catch (\Throwable $e) {
            $v = (array) $row->fresh()->values;
            $v['scan'] = ['at' => $at, 'error' => 'The AI could not read the pages: ' . mb_substr($e->getMessage(), 0, 200), 'pages' => $summary, 'added' => []];
            $row->values = $v;
            $row->save();
            FbMarketplace::log($uid, 'error', mb_substr('The AI could not read Facebook\'s Marketplace pages (' . $e->getMessage() . ').', 0, 500));

            return null;
        }
        $added = self::learn($uid, (array) ($answer['add'] ?? []), $pages, $known, $now);
        $v = (array) $row->fresh()->values;
        $v['scan'] = ['at' => $at, 'healthy' => $answer['healthy'], 'findings' => $answer['findings'], 'added' => $added, 'pages' => $summary];
        $row->values = $v;
        $row->save();
        // a "listing" that was one of the words now known as Facebook's own: taken out
        $out = 0;
        if (! empty($added['notTitle'])) {
            foreach (FbmListing::active()->forUser($uid)->whereNotNull('importedAt')->whereNull('fbListingId')->get() as $l) {
                if (self::learned($uid, 'notTitle', (string) $l->title)) {
                    FbmImport::takeOut($uid, $l, 'the AI\'s check of Facebook\'s pages found it is one of Facebook\'s own lines, not a listing');
                    $out++;
                }
            }
        }
        $n = array_sum(array_map('count', $added));
        $msg = 'The AI checked Facebook\'s Marketplace pages: ' . ($answer['healthy'] === false ? 'something looks different. ' : 'they read as expected. ')
            . ($n ? $n . ' new word(s) learned (' . implode(', ', array_map(fn ($k, $x) => $k . ': "' . implode('", "', $x) . '"', array_keys($added), $added)) . ').' : 'Nothing new to learn.')
            . ($out ? ' ' . $out . ' "listing(s)" that were Facebook\'s own lines were taken out.' : '');
        FbMarketplace::log($uid, $answer['healthy'] === false ? 'error' : 'scan', mb_substr($msg, 0, 500));

        return $msg;
    }

    /** Your listings' titles and your buyers' names: never learned as Facebook's words. */
    public static function known(int $uid): array
    {
        $titles = FbmListing::where('usersId', $uid)->orderByDesc('id')->limit(400)->pluck('title')->all();
        $names = FbmThread::where('usersId', $uid)->whereNotNull('buyerName')->orderByDesc('id')->limit(400)->pluck('buyerName')->all();

        return array_values(array_unique(array_filter(array_map(fn ($x) => trim((string) $x), array_merge($titles, $names)), fn ($x) => $x !== '')));
    }

    /**
     * The titles of the listings brought in from a card only (no address of their own) that no other listing has: such a
     * "listing" may be one of Facebook's own lines read as a title. normalized title => true.
     */
    public static function looseTitles(int $uid): array
    {
        $all = FbmListing::active()->forUser($uid)->get(['title', 'importedAt', 'fbListingId']);
        $firm = [];
        $loose = [];
        foreach ($all as $l) {
            $n = self::norm((string) $l->title);
            if ($n === '') {
                continue;
            }
            if ($l->importedAt !== null && $l->fbListingId === null) {
                $loose[$n] = true;
            } else {
                $firm[$n] = true;
            }
        }

        return array_diff_key($loose, $firm);
    }

    /**
     * The AI's words, checked: on one of the pages as they are (a line or a button the pattern matches), 2 to 60 letters,
     * no price or long number, never matching a listing's title or a buyer's name, not known already; at most PER_RUN new
     * a list, PER_LIST kept (the oldest go). Saved. (notTitle: the title of a "listing" read from a card only may be
     * learned when those words are a button or link on the pages: looseTitles().) @return array list => [learned now]
     */
    public static function learn(int $uid, array $add, array $pages, array $known, Carbon $now): array
    {
        $texts = [];
        $controls = [];
        foreach ($pages as $p) {
            foreach (array_merge((array) ($p['lines'] ?? []), (array) ($p['controls'] ?? []), (array) ($p['heads'] ?? [])) as $x) {
                $texts[] = (string) $x;
            }
            foreach ((array) ($p['controls'] ?? []) as $x) {
                $controls[] = (string) $x;
            }
        }
        $loose = self::looseTitles($uid);
        $isControl = function (string $p) use ($controls): bool {
            foreach ($controls as $x) {
                if (self::matches($p, $x)) {
                    return true;
                }
            }

            return false;
        };
        $lists = self::lists($uid);
        $added = [];
        foreach (self::LISTS as $name => $_) {
            $have = $lists[$name];
            $new = [];
            foreach (array_slice((array) ($add[$name] ?? []), 0, 30) as $p) {
                $p = trim((string) preg_replace('/\s+/u', ' ', (string) $p));
                $core = trim($p, "* \t");
                $n = self::norm($core);
                $wild = str_starts_with($p, '*');
                if (mb_strlen($core) < 2 || mb_strlen($core) > 60 || $n === '' || ($wild && mb_strlen($n) < 4)) {
                    continue;
                }
                if (preg_match('/₱|\bphp\s?\d|\d{3,}|\d+[.,]\d+/iu', $core)) {
                    continue;   // a price, a number, a time
                }
                if (in_array($p, $have, true) || in_array($p, $new, true)) {
                    continue;
                }
                $onPage = false;
                foreach ($texts as $x) {
                    if (self::matches($p, $x)) {
                        $onPage = true;
                        break;
                    }
                }
                if (! $onPage) {
                    continue;
                }
                foreach ($known as $k) {
                    if (self::matches($p, $k) || self::norm($k) === $n) {
                        // (a "listing" read from a card only, whose words are a button on the pages: Facebook's own)
                        if ($name === 'notTitle' && isset($loose[self::norm($k)]) && $isControl($p)) {
                            continue;
                        }
                        continue 2;
                    }
                }
                $new[] = $p;
                if (count($new) >= self::PER_RUN) {
                    break;
                }
            }
            if ($new !== []) {
                $lists[$name] = array_slice(array_merge($have, $new), -self::PER_LIST);
                $added[$name] = $new;
            }
        }
        if ($added !== []) {
            $row = FbMarketplace::row($uid);
            $v = (array) $row->values;
            $v['hints'] = ['lists' => array_filter($lists, fn ($l) => $l !== []), 'at' => $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s')];
            $row->values = $v;
            $row->save();
            self::$cache[$uid] = $lists;
        }

        return $added;
    }

    /** Settings > a learned word taken away. */
    public static function unlearn(int $uid, string $list, string $pattern): bool
    {
        $lists = self::lists($uid);
        if (! isset($lists[$list]) || ! in_array($pattern, $lists[$list], true)) {
            return false;
        }
        $lists[$list] = array_values(array_filter($lists[$list], fn ($p) => $p !== $pattern));
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $v['hints'] = array_merge((array) ($v['hints'] ?? []), ['lists' => array_filter($lists, fn ($l) => $l !== [])]);
        $row->values = $v;
        $row->save();
        self::$cache[$uid] = $lists;

        return true;
    }

    /** For Settings and the Overview: the last check, the next one, why, and the words learned. */
    public static function state(int $uid): array
    {
        $row = FbmSetting::where('usersId', $uid)->first();
        $v = (array) ($row->values ?? []);
        $fmt = fn ($x) => ! empty($x) ? Carbon::parse($x, 'Asia/Manila')->format('M j, g:i A') : null;
        $scan = is_array($v['scan'] ?? null) ? $v['scan'] : null;

        return [
            'last' => $fmt($v['scanAt'] ?? null), 'next' => $fmt($v['nextScanAt'] ?? null), 'why' => $v['scanWhy'] ?? null,
            'going' => ! empty($v['scanStepAt']), 'aiReading' => is_array($v['scanAi'] ?? null),
            'result' => $scan ? array_merge($scan, ['when' => $fmt($scan['at'] ?? null)]) : null,
            'issues' => array_map(fn ($i) => ['at' => $fmt($i['at'] ?? null), 'note' => (string) ($i['note'] ?? '')], array_slice((array) ($v['scanIssues'] ?? []), -5)),
            'learned' => self::hints($uid), 'lists' => self::LISTS,
        ];
    }
}
