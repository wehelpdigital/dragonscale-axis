<?php

namespace App\Modules\OutreachEngine\Services\Health;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSenderDomain;
use App\Modules\OutreachEngine\Models\OutreachSenderHealth;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SenderDns;
use App\Modules\OutreachEngine\Services\SpamScore;
use App\Modules\OutreachEngine\Services\TemplateRenderService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Sender health (Lead Finder > Flows > Sender health, 2026-12-24; the user: "a report of the
 * strength of the email or spam score of our email address like its trust rating and so? like a
 * dynamic report on it similar to the warmup softwares?").
 *
 * Gmail and Outlook never say what they think of an address; what warm-up tools show is their own
 * estimate. This is the same kind of estimate, from real signals, a score 0-100 per mailbox made of:
 *
 *  - placement (30): where its real first email landed in the owner's own test inboxes (InboxTests,
 *    twice a week by itself; it only looks, see SeedCheckService);
 *  - setup (20): SPF, DKIM, DMARC, MX (SenderDns) and the sending server's reverse DNS;
 *  - blocklists (20): its servers and its domain on the public DNS blocklists (Blocklists);
 *  - results (15): its bounces, unsubscribes, spam complaints and replies over 30 days;
 *  - receivers (10): what Google, Microsoft and Yahoo reported in their DMARC reports (DmarcReader);
 *  - content (5): SpamAssassin's score of the emails its flows send (SpamScore).
 *
 * A part with nothing to go on yet counts for nothing (its weight is shared by the others); with
 * too little in all, there is no score yet. Some findings cap the score whatever the rest says (a
 * major blocklist, many bounces, half the test emails in spam, SPF or DKIM failing).
 *
 * And the flows act on it, like warm-up tools (switch "Slow down by itself", on by default): a
 * mailbox that drops sends at 3/4 of its daily limit, at half, or is paused (first emails and
 * follow-ups wait; replies to people who wrote still go), and comes back one step a day as it
 * recovers. "Send at full pace anyway" lifts it for 24 hours. The sending rules ask limitFor().
 */
class SenderHealth
{
    const WEIGHTS = ['placement' => 30, 'setup' => 20, 'blocklists' => 20, 'results' => 15, 'receivers' => 10, 'content' => 5];

    const NAMES = [
        'placement' => 'Inbox placement', 'setup' => 'Setup', 'blocklists' => 'Blocklists',
        'results' => 'Your results', 'receivers' => 'What Gmail, Outlook and Yahoo report', 'content' => 'The emails\' words',
    ];

    /** The share of a mailbox's daily limit each action leaves. */
    const FACTORS = ['none' => 1.0, 'slow' => 0.75, 'half' => 0.5, 'pause' => 0.0];

    const ACTION_RANK = ['none' => 0, 'slow' => 1, 'half' => 2, 'pause' => 3];

    const GRADES = ['good' => 'Healthy', 'watch' => 'Watch it', 'risk' => 'At risk', 'bad' => 'Stop and fix', 'unknown' => 'Not enough to go on yet'];

    /** The days of results counted. */
    const RESULTS_DAYS = 30;

    /** Emails before the rates count. */
    const MIN_SENDS = 20;

    /** The slow parts (DNS, blocklists, the words) are read again after this many hours. */
    const RECHECK_HOURS = 20;

    /** Below this much weight with something to go on, there is no score yet. */
    const MIN_WEIGHT = 35;

    /** "Send at full pace anyway" lasts this long. */
    const RESUME_HOURS = 24;

    /** @var array<string, array> the limits read in this request / run */
    protected static array $limits = [];

    /** When $limits was started: kept a minute at most, so a long-lived process never runs on an old reading. */
    protected static ?int $limitsAt = null;

    protected OutreachSetting $base;

    protected int $userId;

    protected DnsAuthService $dns;

    public function __construct(OutreachSetting $settings, ?DnsAuthService $dns = null)
    {
        $this->base = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->base->usersId;
        $this->dns = $dns ?? app(DnsAuthService::class);
    }

    // ==================== WHAT THE SENDING RULES ASK ====================

    /**
     * What Sender health does to a mailbox now: ['action' => none|slow|half|pause, 'factor' => 0-1,
     * 'why' => ?string, 'resumed' => bool (the owner lifted it for now)].
     */
    public static function limitFor(int $userId, string $mailbox): array
    {
        $key = $userId . ':' . $mailbox;

        if (self::$limitsAt === null || time() - self::$limitsAt > 60) {
            self::$limits = [];
            self::$limitsAt = time();
        }

        if (isset(self::$limits[$key])) {
            return self::$limits[$key];
        }

        $none = ['action' => 'none', 'factor' => 1.0, 'why' => null, 'resumed' => false];

        if ($userId <= 0 || $mailbox === '' || !OutreachSenderHealth::tableExists()) {
            return self::$limits[$key] = $none;
        }

        try {
            $row = OutreachSenderHealth::query()->active()->forUser($userId)->where('mailbox', $mailbox)
                ->orderByDesc('day')->first(['action', 'actionWhy', 'resumeUntil']);
        } catch (\Throwable $e) {
            return self::$limits[$key] = $none;
        }

        if (!$row || !isset(self::FACTORS[$row->action]) || $row->action === 'none') {
            return self::$limits[$key] = $none;
        }

        if ($row->resumeUntil && Carbon::parse($row->resumeUntil)->gt(Carbon::now('Asia/Manila'))) {
            return self::$limits[$key] = ['action' => 'none', 'factor' => 1.0, 'why' => $row->actionWhy, 'resumed' => true];
        }

        return self::$limits[$key] = ['action' => (string) $row->action, 'factor' => self::FACTORS[$row->action],
            'why' => $row->actionWhy, 'resumed' => false];
    }

    /**
     * A mailbox's daily limit with Sender health's slow-down: 3/4 or half of it (at least 1); 0 when
     * paused, unless $pausedKeepsCap (the send gate, which says "paused" itself and lets replies go).
     */
    public static function cap(int $userId, string $mailbox, int $cap, bool $pausedKeepsCap = false): int
    {
        $limit = self::limitFor($userId, $mailbox);

        if ($limit['action'] === 'pause') {
            return $pausedKeepsCap ? $cap : 0;
        }

        return $limit['factor'] >= 1.0 ? $cap : max(1, (int) floor($cap * $limit['factor']));
    }

    /** Forget the limits read so far (after a new reading, a resume, or between tests). */
    public static function forget(): void
    {
        self::$limits = [];
        self::$limitsAt = null;
    }

    /** The words for an action. */
    public static function actionLabel(string $action): string
    {
        return [
            'none' => 'Sending at its normal pace',
            'slow' => 'Slowed down to 3/4 of its daily limit',
            'half' => 'Slowed down to half of its daily limit',
            'pause' => 'Paused: only replies to people who wrote go out',
        ][$action] ?? 'Sending at its normal pace';
    }

    // ==================== READING ====================

    /** Read every set-up mailbox of the account again. */
    public function refreshAll(bool $force = false): array
    {
        $rows = [];

        foreach ((new Mailboxes($this->base))->all() as $key => $mailbox) {
            if ($mailbox->address() === '') {
                continue;
            }

            try {
                $rows[$key] = $this->refresh($mailbox, $force);
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Sender health of ' . $key . ' (user #' . $this->userId . ') failed: ' . $e->getMessage());
            }
        }

        return $rows;
    }

    /** Read one mailbox's health now and keep it as today's reading. */
    public function refresh(Mailbox $mailbox, bool $force = false): OutreachSenderHealth
    {
        $now = Carbon::now('Asia/Manila');
        $today = $now->toDateString();
        $latest = OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)
            ->orderByDesc('day')->first();
        $before = is_array($latest?->parts) ? $latest->parts : [];
        $domain = $this->dns->domainFromEmail($mailbox->address());

        $reuse = function (string $key) use ($before, $force, $now) {
            $part = $before[$key] ?? null;
            if ($force || !is_array($part) || empty($part['at'])) {
                return null;
            }

            return Carbon::parse($part['at'], 'Asia/Manila')->gt($now->copy()->subHours(self::RECHECK_HOURS)) ? $part : null;
        };

        $receivers = $this->receivers($domain);
        $blocklists = $reuse('blocklists') ?? $this->blocklists($mailbox, $domain, $receivers['data']['ourIps'] ?? []);
        $parts = [
            'placement' => $this->placement($mailbox),
            'setup' => $reuse('setup') ?? $this->setup($mailbox, $domain, $blocklists),
            'blocklists' => $blocklists,
            'results' => $this->results($mailbox),
            'receivers' => $receivers,
            'content' => $reuse('content') ?? $this->content($mailbox),
        ];

        [$score, $caps] = $this->score($parts);
        $grade = $score === null ? 'unknown' : ($score >= 80 ? 'good' : ($score >= 60 ? 'watch' : ($score >= 40 ? 'risk' : 'bad')));
        [$want, $why] = $this->wanted($score, $parts);
        $options = $this->base->healthOptions();
        $prevAction = $latest && isset(self::ACTION_RANK[$latest->action]) ? (string) $latest->action : 'none';
        $prevSince = $latest && $latest->actionSince ? Carbon::parse($latest->actionSince) : null;

        if (!$options['autoSlow']) {
            $action = 'none';
        } elseif (self::ACTION_RANK[$want] >= self::ACTION_RANK[$prevAction]) {
            $action = $want;   // stricter (or the same): at once
        } elseif ($prevSince && $prevSince->gt($now->copy()->subDay())) {
            $action = $prevAction;   // looser: not before a day has passed
        } else {
            $action = array_search(self::ACTION_RANK[$prevAction] - 1, self::ACTION_RANK, true) ?: 'none';   // one step a day
            if (self::ACTION_RANK[$action] < self::ACTION_RANK[$want]) {
                $action = $want;
            }
        }

        $since = $action === $prevAction && $prevSince ? $prevSince : ($action === 'none' ? null : $now);
        if ($action !== 'none' && $action !== $want) {
            $why = $latest->actionWhy ?? $why;   // still held from before: its reason stays
        }

        $yesterday = OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)
            ->where('day', '<', $today)->orderByDesc('day')->first();

        $row = OutreachSenderHealth::query()->firstOrNew(['usersId' => $this->userId, 'mailbox' => $mailbox->key, 'day' => $today]);
        $row->fill([
            'address' => $mailbox->address(),
            'score' => $score,
            'grade' => $grade,
            'action' => $action,
            'actionSince' => $since,
            'actionWhy' => $action === 'none' ? ($want !== 'none' ? $why : null) : $why,
            'parts' => $parts,
            'notes' => ['caps' => $caps, 'wanted' => $want, 'changes' => $this->changes($parts, $score, $yesterday)],
            'checkedAt' => $now,
            'resumeUntil' => $latest && $latest->resumeUntil && Carbon::parse($latest->resumeUntil)->gt($now) ? $latest->resumeUntil : null,
            'delete_status' => 'active',
        ]);
        $row->save();

        if ($action !== $prevAction) {
            Log::info('[OutreachEngine] Sender health: ' . $mailbox->label() . ' (user #' . $this->userId . ') ' . $prevAction . ' -> ' . $action
                . ($why ? ' (' . $why . ')' : '') . '.');
        }

        self::forget();

        return $row;
    }

    /** "Send at full pace anyway" for a day: the slow-down stops until then. */
    public function resume(Mailbox $mailbox): ?OutreachSenderHealth
    {
        $row = OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)->orderByDesc('day')->first();

        if (!$row) {
            return null;
        }

        $row->resumeUntil = Carbon::now('Asia/Manila')->addHours(self::RESUME_HOURS);
        $row->save();
        self::forget();

        return $row;
    }

    /** Back to what Sender health decides (the end of "full pace anyway"). */
    public function stopResume(Mailbox $mailbox): void
    {
        OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)
            ->whereNotNull('resumeUntil')->update(['resumeUntil' => null]);
        self::forget();
    }

    // ==================== THE SCORE ====================

    /** @return array{0: ?int, 1: array} the score and the caps that held it down */
    protected function score(array $parts): array
    {
        $sum = 0.0;
        $weight = 0;

        foreach (self::WEIGHTS as $key => $w) {
            $s = $parts[$key]['score'] ?? null;
            if ($s !== null) {
                $sum += $s * $w;
                $weight += $w;
            }
        }

        $caps = [];
        $flags = $this->flags($parts);

        if ($flags['majorListed']) {
            $caps[] = ['at' => 35, 'why' => 'On a major blocklist (' . implode(', ', $flags['majorListed']) . ')'];
        }
        if ($flags['bounce'] === 'pause') {
            $caps[] = ['at' => 35, 'why' => 'Too many bounces'];
        } elseif ($flags['bounce'] === 'half') {
            $caps[] = ['at' => 50, 'why' => 'Many bounces'];
        }
        if ($flags['spamShare'] !== null && $flags['spamShare'] >= 0.5) {
            $caps[] = ['at' => 55, 'why' => 'Half or more of the last test emails missed the inbox'];
        }
        if ($flags['authFail']) {
            $caps[] = ['at' => 65, 'why' => implode(' and ', $flags['authFail']) . ' failing'];
        }
        if ($flags['mxFail']) {
            $caps[] = ['at' => 70, 'why' => 'Email to the domain does not reach this mailbox (MX)'];
        }

        if ($weight < self::MIN_WEIGHT) {
            return [null, $caps];
        }

        $score = (int) round($sum / $weight);
        foreach ($caps as $cap) {
            $score = min($score, $cap['at']);
        }

        return [max(0, min(100, $score)), $caps];
    }

    /** The findings that cap the score and set the action. */
    protected function flags(array $parts): array
    {
        $majorListed = [];
        foreach ((array) ($parts['blocklists']['data']['listed'] ?? []) as $hit) {
            if (!empty($hit['major'])) {
                $majorListed[] = $hit['name'];
            }
        }

        $r = (array) ($parts['results']['data'] ?? []);
        $sent = (int) ($r['sent'] ?? 0);
        $bounced = (int) ($r['bounced'] ?? 0);
        $rate = $sent > 0 ? $bounced / $sent : 0.0;
        $bounce = null;
        if (($sent >= self::MIN_SENDS && $rate > 0.08) || ($bounced >= 4 && $rate > 0.15)) {
            $bounce = 'pause';
        } elseif ($sent >= self::MIN_SENDS && $rate > 0.05) {
            $bounce = 'half';
        }

        $auth = [];
        foreach (['spf' => 'SPF', 'dkim' => 'DKIM'] as $key => $name) {
            if (($parts['setup']['data']['records'][$key]['status'] ?? '') === DnsAuthService::STATUS_FAIL) {
                $auth[] = $name;
            }
        }

        return [
            'majorListed' => array_values(array_unique($majorListed)),
            'bounce' => $bounce,
            'bounceRate' => $rate,
            'spamShare' => $parts['placement']['data']['lastMissed'] ?? null,
            'authFail' => $auth,
            'mxFail' => ($parts['setup']['data']['records']['mx']['status'] ?? '') === DnsAuthService::STATUS_FAIL,
        ];
    }

    /** @return array{0: string, 1: ?string} the action the findings ask for, and why */
    protected function wanted(?int $score, array $parts): array
    {
        $f = $this->flags($parts);
        $r = (array) ($parts['results']['data'] ?? []);
        $bounceWords = 'Bounces are ' . self::pct($f['bounceRate']) . ' (' . (int) ($r['bounced'] ?? 0) . ' of ' . (int) ($r['sent'] ?? 0) . ' emails in ' . self::RESULTS_DAYS . ' days)';

        if ($f['majorListed']) {
            return ['pause', 'On ' . implode(', ', $f['majorListed']) . ': receivers refuse or bin its email until it is off the list'];
        }
        if ($f['bounce'] === 'pause') {
            return ['pause', $bounceWords . ': more than 8% hurts the address fast'];
        }
        if ($score !== null && $score < 40) {
            return ['pause', 'Its score is ' . $score . ' of 100'];
        }
        if ($f['bounce'] === 'half') {
            return ['half', $bounceWords . ': keep it under 2%'];
        }
        if ($f['spamShare'] !== null && $f['spamShare'] >= 0.5) {
            return ['half', 'In the last inbox test, ' . self::pct($f['spamShare']) . ' of the test emails missed the inbox'];
        }
        if ($score !== null && $score < 60) {
            return ['half', 'Its score is ' . $score . ' of 100'];
        }
        if ($score !== null && $score < 70) {
            return ['slow', 'Its score is ' . $score . ' of 100'];
        }

        return ['none', null];
    }

    /** What moved since the reading before today. */
    protected function changes(array $parts, ?int $score, ?OutreachSenderHealth $before): array
    {
        if (!$before) {
            return [];
        }

        $out = [];
        $old = is_array($before->parts) ? $before->parts : [];

        if ($score !== null && $before->score !== null && abs($score - (int) $before->score) >= 3) {
            $out[] = ['tone' => $score > $before->score ? 'up' : 'down',
                'text' => 'Score ' . ($score > $before->score ? 'up' : 'down') . ' from ' . $before->score . ' to ' . $score . ' since ' . Carbon::parse($before->day)->format('M j') . '.'];
        }

        foreach (self::WEIGHTS as $key => $w) {
            $now = $parts[$key]['score'] ?? null;
            $was = $old[$key]['score'] ?? null;
            if ($now !== null && $was !== null && abs($now - $was) >= 5) {
                $out[] = ['tone' => $now > $was ? 'up' : 'down', 'text' => self::NAMES[$key] . ': ' . $was . ' → ' . $now . '. ' . ($parts[$key]['summary'] ?? '')];
            }
        }

        return $out;
    }

    // ==================== THE PARTS ====================

    protected function part(string $key, ?int $score, string $summary, array $items, ?string $fix, array $data = []): array
    {
        $state = $score === null ? 'none' : ($score >= 80 ? 'good' : ($score >= 60 ? 'watch' : ($score >= 40 ? 'risk' : 'bad')));

        return [
            'key' => $key, 'name' => self::NAMES[$key], 'weight' => self::WEIGHTS[$key], 'score' => $score === null ? null : max(0, min(100, $score)),
            'state' => $state, 'summary' => $summary, 'items' => $items, 'fix' => $fix, 'data' => $data,
            'at' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s'),
        ];
    }

    /** Where the mailbox's test emails landed (its last tests in 30 days, the newest counting twice). */
    protected function placement(Mailbox $mailbox): array
    {
        $tests = OutreachSeedTest::query()->active()->forUser($this->userId)->where('status', OutreachSeedTest::STATUS_DONE)
            ->where(function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox->key);
                if ($mailbox->isMain()) {
                    $q->orWhereNull('mailbox');
                }
            })
            ->where('sentAt', '>=', Carbon::now('Asia/Manila')->subDays(30))
            ->orderByDesc('sentAt')->orderByDesc('id')->limit(4)->get();

        $items = [];
        $sum = 0.0;
        $weights = 0;
        $lastMissed = null;

        foreach ($tests as $i => $test) {
            $counted = array_values(array_filter((array) $test->results, function ($r) {
                return in_array($r['result'] ?? '', [OutreachSeedTest::RESULT_INBOX, OutreachSeedTest::RESULT_SPAM, OutreachSeedTest::RESULT_MISSING], true);
            }));

            if (!$counted) {
                continue;
            }

            $inbox = count(array_filter($counted, function ($r) {
                return $r['result'] === OutreachSeedTest::RESULT_INBOX;
            }));
            $share = $inbox / count($counted);
            $w = $weights === 0 ? 2 : 1;
            $sum += $share * $w;
            $weights += $w;
            $lastMissed = $lastMissed ?? (1 - $share);

            $items[] = [
                'label' => ($test->sentAt ? $test->sentAt->format('M j, g:i A') : '') . ($test->auto ? ' (by itself)' : ''),
                'value' => $inbox . ' of ' . count($counted) . ' in the inbox',
                'tone' => $share >= 0.99 ? 'good' : ($share >= 0.5 ? 'watch' : 'bad'),
                'detail' => implode(', ', array_map(function ($r) {
                    return self::seedName((string) ($r['email'] ?? '')) . ': ' . ['inbox' => 'inbox', 'spam' => 'spam', 'missing' => 'not arrived'][$r['result']];
                }, $counted)),
            ];
        }

        $seeds = $this->base->seedInboxList();

        if ($weights === 0) {
            $fix = !$seeds ? 'Add a test inbox or two on the Flows tab (Spam check): a Gmail and a Yahoo address you own, with an app password.'
                : ($this->base->healthOptions()['autoTests'] ? 'The first test goes by itself on a sending day, in your sending hours. Or press Test now.'
                    : 'Press Test now, or switch on "Test inbox placement by itself".');

            return $this->part('placement', null, 'No inbox test in the last 30 days yet.', [], $fix, ['lastMissed' => null, 'tests' => 0]);
        }

        $score = (int) round(100 * $sum / $weights);
        $last = $items[0];
        $fix = $lastMissed > 0
            ? 'Some test emails missed the inbox. Check "The emails\' words" and "Setup" below, keep the pace slow, and test again in a few days.'
            : null;

        return $this->part('placement', $score, 'Last test: ' . $last['value'] . '.', $items, $fix, ['lastMissed' => round($lastMissed, 3), 'tests' => count($items)]);
    }

    /** SPF, DKIM, DMARC and MX (SenderDns, read again when old) and the sending servers' reverse DNS. */
    protected function setup(Mailbox $mailbox, string $domain, array $blocklists): array
    {
        if ($domain === '') {
            return $this->part('setup', null, 'This mailbox has no address yet.', [], null);
        }

        $dns = new SenderDns($this->dns);
        $row = $dns->row($this->userId, $domain, $mailbox->address());
        if (!$row->checkedAt || Carbon::parse($row->checkedAt)->lt(Carbon::now('Asia/Manila')->subHours(self::RECHECK_HOURS))) {
            $row = $dns->check($row, (string) $mailbox->settings->imapHost);
        }

        $check = is_array($row->checkResult) ? $row->checkResult : [];
        $summary = $dns->summary($row);
        $pts = ['pass' => 1.0, 'warn' => 0.5, 'fail' => 0.0];
        $records = [];
        $score = 0.0;
        $items = [];
        $fixes = [];

        foreach (['spf' => ['SPF', 25], 'dkim' => ['DKIM', 30], 'mx' => ['MX (where email to the domain goes)', 10]] as $key => [$name, $max]) {
            $status = (string) ($check[$key]['status'] ?? DnsAuthService::STATUS_WARN);
            $records[$key] = ['status' => $status];
            $score += $max * ($pts[$status] ?? 0.5);
            $items[] = ['label' => $name, 'value' => ['pass' => 'Passes', 'warn' => 'Check it', 'fail' => 'Fails'][$status] ?? 'Check it',
                'tone' => $status === 'pass' ? 'good' : ($status === 'fail' ? 'bad' : 'watch'), 'detail' => (string) ($check[$key]['message'] ?? '')];
            if ($status !== 'pass') {
                $fixes[] = $name . ': ' . (string) ($check[$key]['message'] ?? 'check it.');
            }
        }

        $dmarcPts = ['enforcing' => 20, 'partial' => 20, 'monitoring' => 15, 'missing' => 0, 'duplicates' => 0][$summary['state']] ?? 10;
        $score += $dmarcPts;
        $records['dmarc'] = ['status' => $dmarcPts >= 15 ? 'pass' : ($dmarcPts > 0 ? 'warn' : 'fail'), 'state' => $summary['state']];
        $items[] = ['label' => 'DMARC', 'value' => $summary['label'], 'tone' => $dmarcPts >= 20 ? 'good' : ($dmarcPts >= 10 ? 'watch' : 'bad'),
            'detail' => $summary['state'] === 'monitoring' ? 'Monitor only is right for the first weeks; move it up step by step in Mailbox > Settings > DNS & DMARC.' : ''];
        if ($dmarcPts < 15) {
            $fixes[] = 'DMARC: ' . $summary['label'] . '.';
        }

        // reverse DNS of the sending servers (their provider's, when it is one)
        $provider = (string) ($blocklists['data']['provider'] ?? '');
        if ($provider !== '') {
            $score += 15;
            $items[] = ['label' => 'Reverse DNS', 'value' => 'Kept by ' . $provider, 'tone' => 'good', 'detail' => 'Its email goes out through ' . $provider . '\'s servers.'];
        } else {
            $ips = (array) ($blocklists['data']['ips'] ?? []);
            $known = array_filter($ips, function ($ip) {
                return $ip['ptrOk'] !== null;
            });
            $ok = array_filter($ips, function ($ip) {
                return $ip['ptrOk'] === true;
            });

            if (!$known) {
                $score += 7.5;
                $items[] = ['label' => 'Reverse DNS', 'value' => 'Not read', 'tone' => 'watch', 'detail' => 'The sending server\'s address could not be looked up from here.'];
            } else {
                $share = count($ok) / count($known);
                $score += 15 * $share;
                $names = array_filter(array_map(function ($ip) {
                    return $ip['ip'] . ($ip['ptr'] ? ' → ' . $ip['ptr'][0] : ' → none');
                }, $ips));
                $items[] = ['label' => 'Reverse DNS', 'value' => $share >= 1 ? 'Passes' : 'Missing', 'tone' => $share >= 1 ? 'good' : 'bad',
                    'detail' => implode('; ', $names)];
                if ($share < 1) {
                    $fixes[] = 'Reverse DNS: the sending server has no name that points back at it. Ask your hosting company to set its PTR record to the server\'s own name.';
                }
            }
        }

        return $this->part('setup', (int) round($score), $fixes ? count($fixes) . ' thing' . (count($fixes) === 1 ? '' : 's') . ' to fix.' : 'SPF, DKIM, DMARC and MX are in place.',
            $items, $fixes ? implode(' ', array_slice($fixes, 0, 3)) . ' The exact records are in Mailbox > Settings > DNS & DMARC.' : null,
            ['records' => $records, 'domain' => $domain]);
    }

    /** The sending servers and the domain on the public blocklists. */
    protected function blocklists(Mailbox $mailbox, string $domain, array $dmarcIps): array
    {
        $smtpHost = strtolower(trim((string) $mailbox->settings->smtpHost));
        $provider = Blocklists::provider($smtpHost);
        $ips = [];

        if ($provider === '') {
            $ips = array_merge((array) ($smtpHost !== '' ? ($this->dns->addresses($smtpHost) ?? []) : []), $dmarcIps);
        }

        $found = (new Blocklists($this->dns))->check($ips, $domain, $this->base->spamhausKey());
        $items = [];

        foreach ($found['ips'] as $ip) {
            $listed = array_filter($ip['lists'], function ($l) {
                return $l['state'] === 'listed';
            });
            $unknown = array_filter($ip['lists'], function ($l) {
                return $l['state'] === 'unknown';
            });
            $items[] = ['label' => 'Server ' . $ip['ip'] . (!empty($ip['ptr']) ? ' (' . $ip['ptr'][0] . ')' : ''),
                'value' => $listed ? 'On ' . implode(', ', array_column($listed, 'name')) : 'On none of ' . (count($ip['lists']) - count($unknown)) . ' lists',
                'tone' => $listed ? 'bad' : 'good',
                'detail' => $unknown ? implode(', ', array_column($unknown, 'name')) . ' would not answer this server.' : ''];
        }

        if ($domain !== '') {
            $lists = $found['domain']['lists'];
            $listed = array_filter($lists, function ($l) {
                return $l['state'] === 'listed';
            });
            $unknown = array_filter($lists, function ($l) {
                return $l['state'] === 'unknown';
            });
            $items[] = ['label' => 'Domain ' . $domain, 'value' => $listed ? 'On ' . implode(', ', array_column($listed, 'name')) : 'On none of ' . (count($lists) - count($unknown)) . ' lists',
                'tone' => $listed ? 'bad' : 'good',
                'detail' => $unknown ? implode(', ', array_column($unknown, 'name')) . ' would not answer this server.' : ''];
        }

        if ($provider !== '') {
            array_unshift($items, ['label' => 'Servers', 'value' => 'Kept by ' . $provider, 'tone' => 'good',
                'detail' => 'Its email goes out through ' . $provider . '\'s shared servers, which ' . $provider . ' keeps off the lists. Only the domain is looked up.']);
        }

        $data = ['provider' => $provider, 'ips' => $found['ips'], 'listed' => $found['listed'], 'unknown' => $found['unknown'], 'checked' => $found['checked']];

        if ($found['checked'] === 0) {
            return $this->part('blocklists', null, 'The lists would not answer this server.', $items,
                'Spamhaus and the other lists do not answer questions from big shared DNS servers. Add a free Spamhaus key (Settings on this tab) so they can be asked.', $data);
        }

        $major = array_filter($found['listed'], function ($l) {
            return $l['major'];
        });
        $score = $major ? 0 : max(0, 100 - 25 * count($found['listed']));
        $fix = null;
        if ($found['listed']) {
            $hit = $found['listed'][0];
            $fix = $hit['what'] . ' is on ' . $hit['name'] . '. Look it up at ' . $hit['lookup'] . ' to see why and ask for it to be taken off'
                . (filter_var($hit['what'], FILTER_VALIDATE_IP) ? ' (on a shared hosting server, ask your hosting company: they can move you or get it off).' : '.');
        } elseif ($found['unknown'] > 0 && $this->base->spamhausKey() === '') {
            $fix = 'Some lists would not answer this server. A free Spamhaus key (Settings on this tab) lets Spamhaus be asked too.';
        }

        return $this->part('blocklists', $score, $found['listed'] ? 'On ' . count($found['listed']) . ' list' . (count($found['listed']) === 1 ? '' : 's') . '.'
            : 'On none of the ' . $found['checked'] . ' lists checked.', $items, $fix, $data);
    }

    /** The mailbox's bounces, unsubscribes, spam complaints, replies and opens over 30 days. */
    protected function results(Mailbox $mailbox): array
    {
        $since = Carbon::now('Asia/Manila')->subDays(self::RESULTS_DAYS);
        $logs = OutreachEmailLog::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
            ->whereNotNull('sentAt')->where('sentAt', '>=', $since);

        $sent = (clone $logs)->count();
        $bounced = (clone $logs)->where('status', OutreachEmailLog::STATUS_BOUNCED)->count();
        $complained = (clone $logs)->whereNotNull('complainedAt')->count();
        $tracked = (clone $logs)->where('openTracked', true)->count();
        $opened = (clone $logs)->where('openTracked', true)->whereNotNull('openedAt')->count();
        $leadIds = (clone $logs)->whereNotNull('leadId')->distinct()->pluck('leadId')->all();
        $emailedLeads = count($leadIds);

        $unsubs = $spam = $replied = 0;
        if ($leadIds) {
            foreach (array_chunk($leadIds, 500) as $chunk) {
                $unsubs += OutreachSuppression::query()->forUser($this->userId)->where('reason', OutreachSuppression::REASON_UNSUBSCRIBED)
                    ->whereIn('leadId', $chunk)->where('created_at', '>=', $since)->count();
                $spam += OutreachSuppression::query()->forUser($this->userId)->where('reason', OutreachSuppression::REASON_SPAM)
                    ->whereIn('leadId', $chunk)->where('created_at', '>=', $since)->count();
                $replied += OutreachInboundMessage::query()->active()->forUser($this->userId)->inbound()->fromPeople($this->userId)
                    ->where('mailbox', $mailbox->key)->whereIn('leadId', $chunk)->where('receivedAt', '>=', $since)
                    ->distinct()->count('leadId');
            }
        }
        $spam = max($spam, $complained);

        $rate = function (int $n, int $of) {
            return $of > 0 ? $n / $of : 0.0;
        };
        $bounceRate = $rate($bounced, $sent);
        $data = ['sent' => $sent, 'bounced' => $bounced, 'unsubscribed' => $unsubs, 'spam' => $spam, 'replied' => $replied,
            'emailedLeads' => $emailedLeads, 'tracked' => $tracked, 'opened' => $opened];

        $items = [
            ['label' => 'Emails sent', 'value' => (string) $sent, 'tone' => 'none', 'detail' => 'In the last ' . self::RESULTS_DAYS . ' days.'],
            ['label' => 'Bounced', 'value' => $bounced . ' (' . self::pct($bounceRate) . ')', 'tone' => $bounceRate <= 0.02 ? 'good' : ($bounceRate <= 0.05 ? 'watch' : 'bad'),
                'detail' => 'Keep it under 2%: the email check (Reoon) before the first email does most of it.'],
            ['label' => 'Unsubscribed', 'value' => $unsubs . ' (' . self::pct($rate($unsubs, max(1, $emailedLeads))) . ')',
                'tone' => $rate($unsubs, max(1, $emailedLeads)) <= 0.02 ? 'good' : 'watch', 'detail' => ''],
            ['label' => 'Marked as spam', 'value' => (string) $spam, 'tone' => $spam === 0 ? 'good' : 'bad',
                'detail' => 'People who said so in a reply, or reported it. Gmail\'s line is 0.3%.'],
            ['label' => 'Replied', 'value' => $replied . ' (' . self::pct($rate($replied, max(1, $emailedLeads))) . ' of the businesses)',
                'tone' => $replied > 0 ? 'good' : 'none', 'detail' => 'Replies are the strongest sign to Gmail and Outlook that people want this email.'],
            ['label' => 'Opened', 'value' => $tracked > 0 ? $opened . ' of ' . $tracked . ' (' . self::pct($rate($opened, $tracked)) . ')' : 'Not tracked',
                'tone' => 'none', 'detail' => 'A trend only: Apple Mail and Gmail open pictures by themselves, so it never counts in the score.'],
        ];

        if ($sent < self::MIN_SENDS) {
            return $this->part('results', null, $sent . ' email' . ($sent === 1 ? '' : 's') . ' in ' . self::RESULTS_DAYS . ' days: the rates count from ' . self::MIN_SENDS . '.',
                $items, null, $data);
        }

        $penalty = 0;
        $penalty += $bounceRate <= 0.02 ? 0 : ($bounceRate <= 0.03 ? 10 : ($bounceRate <= 0.05 ? 30 : ($bounceRate <= 0.08 ? 55 : 80)));
        $spamRate = $rate($spam, $sent);
        $penalty += $spamRate > 0.003 ? 40 : ($spam > 0 ? 15 : 0);
        $unsubRate = $rate($unsubs, max(1, $emailedLeads));
        $penalty += $unsubRate > 0.05 ? 25 : ($unsubRate > 0.02 ? 10 : 0);
        $penalty += ($sent >= 100 && $replied === 0) ? 10 : 0;

        $fix = null;
        if ($bounceRate > 0.02) {
            $fix = 'Bounces are ' . self::pct($bounceRate) . '. Keep "Check the email" (Reoon) on and only verified addresses in the flows\' Start step.';
        } elseif ($spam > 0) {
            $fix = $spam . ' ' . ($spam === 1 ? 'person' : 'people') . ' called it spam. Make the first email shorter and plainer, and say why you write to them.';
        } elseif ($sent >= 100 && $replied === 0) {
            $fix = 'No replies in ' . $sent . ' emails: replies tell Gmail and Outlook the email is wanted. Try a shorter email that asks one easy question.';
        }

        return $this->part('results', 100 - min(100, $penalty), 'Bounces ' . self::pct($bounceRate) . ', ' . $replied . ' repl' . ($replied === 1 ? 'y' : 'ies') . ' from ' . $sent . ' emails.',
            $items, $fix, $data);
    }

    /** What the receivers' DMARC reports said about the domain over 14 days. */
    protected function receivers(string $domain): array
    {
        $sum = DmarcReader::summary($this->userId, $domain, 14);

        if ($sum['ours'] <= 0) {
            $row = $domain !== '' && OutreachSenderDomain::tableExists()
                ? OutreachSenderDomain::query()->active()->forUser($this->userId)->where('domain', $domain)->first() : null;
            $live = $row && is_array($row->checkResult) ? (string) (($row->checkResult['dmarcRecords'] ?? [])[0] ?? '') : '';
            $rua = SenderDns::tags($live)['rua'] ?? '';
            $fix = $rua === ''
                ? 'Add a reports address (rua=) to the domain\'s DMARC record, one of your mailboxes: Mailbox > Settings > DNS & DMARC writes the record for you. The reports come here by themselves.'
                : 'Reports go to ' . str_replace('mailto:', '', $rua) . '. They come here when that is one of the mailboxes DS AXIS reads, about a day after emails reach Gmail, Outlook and Yahoo.';

            return $this->part('receivers', null, 'No DMARC reports in the last 14 days.', [], $fix, $sum);
        }

        $rate = (float) $sum['rate'];
        $score = (int) round(max(0, 100 - (100 - $rate) * 3));
        $items = [];

        foreach ($sum['reporters'] as $r) {
            $items[] = ['label' => $r['name'], 'value' => $r['messages'] . ' email' . ($r['messages'] === 1 ? '' : 's') . ', ' . self::pct($r['messages'] ? $r['passed'] / $r['messages'] : 0) . ' passed',
                'tone' => $r['messages'] && $r['passed'] / $r['messages'] >= 0.98 ? 'good' : 'watch', 'detail' => ''];
        }
        $items[] = ['label' => 'DKIM lined up', 'value' => self::pct(($sum['dkimRate'] ?? 0) / 100), 'tone' => ($sum['dkimRate'] ?? 0) >= 98 ? 'good' : 'watch', 'detail' => ''];
        $items[] = ['label' => 'SPF lined up', 'value' => self::pct(($sum['spfRate'] ?? 0) / 100), 'tone' => ($sum['spfRate'] ?? 0) >= 98 ? 'good' : 'watch',
            'detail' => 'One of DKIM and SPF passing is enough for DMARC.'];

        $strangers = array_sum(array_column($sum['strangers'], 'count'));
        if ($strangers > 0) {
            $items[] = ['label' => 'Not from your servers', 'value' => $strangers . ' email' . ($strangers === 1 ? '' : 's') . ' from ' . count($sum['strangers']) . ' address' . (count($sum['strangers']) === 1 ? '' : 'es'),
                'tone' => 'watch', 'detail' => 'Someone else sending as ' . $domain . ', or a service you use (a newsletter, a booking system) that is not set up for it: '
                    . implode(', ', array_column($sum['strangers'], 'ip')) . '. Not counted in the score; a stricter DMARC policy stops them.'];
        }

        $fix = $rate < 98 ? 'Some of your own email failed DMARC. Check that DKIM signs every email (Setup above).' : null;

        return $this->part('receivers', $score, self::pct($rate / 100) . ' of ' . $sum['ours'] . ' emails passed (' . $sum['reports'] . ' report' . ($sum['reports'] === 1 ? '' : 's') . ').',
            $items, $fix, $sum);
    }

    /** SpamAssassin's score of the emails the mailbox's flows send. */
    protected function content(Mailbox $mailbox): array
    {
        $emails = $this->flowEmails($mailbox, 6);
        $items = [];
        $scores = [];

        foreach ($emails as $email) {
            $verdict = SpamScore::assassin($mailbox->fromName(), $mailbox->address(), $email['subject'], $email['text']);
            if (empty($verdict['available'])) {
                continue;
            }

            $points = (float) $verdict['score'];
            $scores[] = $points <= 1 ? 100 : ($points <= 2.5 ? 85 : ($points <= 4 ? 60 : ($points < SpamScore::SPAM_AT ? 40 : 10)));
            $top = $verdict['rules'][0] ?? null;
            $items[] = ['label' => $email['label'], 'value' => $points . ' point' . ($points == 1 ? '' : 's'),
                'tone' => $points < SpamScore::CHECK_AT ? 'good' : ($points < SpamScore::SPAM_AT ? 'watch' : 'bad'),
                'detail' => $top && $top['points'] > 0.4 ? ($top['plain'] ?? $top['says']) . ($top['fix'] ? ' ' . $top['fix'] : '') : ''];
        }

        if (!$scores) {
            return $this->part('content', null, $emails ? 'SpamAssassin could not be reached just now.' : 'No flow email to check yet.', $items, null);
        }

        $score = (int) round((array_sum($scores) / count($scores) + min($scores)) / 2);
        $worst = max(array_map(function ($i) {
            return (float) $i['value'];
        }, $items));

        return $this->part('content', $score, 'The highest is ' . $worst . ' points (5 is spam to SpamAssassin).', $items,
            $worst >= SpamScore::CHECK_AT ? 'One email scores ' . $worst . ' points. Fewer links and capitals, no money words, and plain text read better to spam filters.' : null);
    }

    /**
     * The emails the mailbox's flows send (switched-on flows first; their main path's Send steps
     * written out or from a template; AI-written ones cannot be known before), filled in for a sample
     * business: [{label, subject, html, text, templateId}].
     */
    public function flowEmails(Mailbox $mailbox, int $max = 6, bool $firstOnly = false): array
    {
        if (!OutreachFlow::tablesExist()) {
            return [];
        }

        $mailboxes = new Mailboxes($this->base);
        $flows = OutreachFlow::query()->active()->forUser($this->userId)
            ->orderByRaw("CASE WHEN status = 'on' THEN 0 ELSE 1 END")->orderBy('id')->get()
            ->filter(function (OutreachFlow $flow) use ($mailboxes, $mailbox) {
                return $mailboxes->forFlow($flow)->key === $mailbox->key;
            });

        $renderer = new TemplateRenderService($mailbox->settings);
        $sample = $renderer->sampleLead();
        $out = [];

        foreach ($flows as $flow) {
            $graph = FlowGraph::from($flow->graph);

            foreach ($graph->mainSends() as $n => $send) {
                if (count($out) >= $max || ($firstOnly && $n > 0)) {
                    break;
                }

                $data = (array) ($graph->node($send['id'])['data'] ?? []);
                $subject = $html = '';
                $templateId = null;

                if (($data['mode'] ?? '') === 'template' && !empty($data['templateId'])) {
                    $t = OutreachEmailTemplate::query()->active()->forUser($this->userId)->where('id', (int) $data['templateId'])->first();
                    if ($t) {
                        $subject = (string) $t->subjectTemplate;
                        $html = (string) $t->bodyTemplate;
                        $templateId = (int) $t->id;
                    }
                } elseif (($data['mode'] ?? '') === 'write') {
                    $subject = (string) ($data['subject'] ?? '');
                    $html = FlowText::toHtml((string) ($data['body'] ?? ''));
                }

                if (trim($subject) === '' && $n === 0) {
                    continue;
                }
                if (trim(strip_tags($html)) === '') {
                    continue;
                }

                try {
                    $rendered = $renderer->render($html, $sample);
                    $subjectOut = $renderer->renderSubject($subject !== '' ? $subject : 'Re: ' . ($out[0]['subject'] ?? ''), $sample);
                } catch (\Throwable $e) {
                    continue;
                }

                $out[] = ['label' => 'Email ' . ($n + 1) . ' of "' . $flow->name . '"', 'subject' => mb_substr($subjectOut, 0, 300),
                    'html' => $rendered, 'text' => FlowText::toPlain($rendered), 'templateId' => $templateId, 'rawSubject' => $subject, 'rawBody' => $html];
            }

            if (count($out) >= $max || ($firstOnly && $out)) {
                break;
            }
        }

        return $out;
    }

    // ==================== FOR THE PAGE ====================

    /** One mailbox's card on the Sender health tab. */
    public function present(Mailbox $mailbox, int $days = 30): array
    {
        $rows = OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)
            ->where('day', '>=', Carbon::now('Asia/Manila')->subDays($days - 1)->toDateString())->orderBy('day')->get();
        $latest = $rows->last() ?? OutreachSenderHealth::query()->active()->forUser($this->userId)->where('mailbox', $mailbox->key)->orderByDesc('day')->first();
        $limit = self::limitFor($this->userId, $mailbox->key);
        $byDay = $rows->keyBy(function ($r) {
            return Carbon::parse($r->day)->toDateString();
        });

        $history = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = Carbon::now('Asia/Manila')->subDays($i);
            $r = $byDay->get($d->toDateString());
            $history[] = ['label' => $d->format('M j'), 'title' => $d->format('D, M j'), 'score' => $r ? $r->score : null];
        }

        $parts = $latest && is_array($latest->parts) ? $latest->parts : [];
        $notes = $latest && is_array($latest->notes) ? $latest->notes : [];
        $fullCap = $mailbox->settings->effectiveDailyCap();

        return [
            'key' => $mailbox->key,
            'name' => $mailbox->company ? (string) $mailbox->company->name : 'Main mailbox',
            'color' => $mailbox->company ? $mailbox->company->badgeColor() : '#74788d',
            'address' => $mailbox->address(),
            'smtp' => $mailbox->smtpReady(),
            'imap' => $mailbox->imapReady(),
            'read' => (bool) $latest,
            'score' => $latest ? $latest->score : null,
            'grade' => $latest ? (string) $latest->grade : 'unknown',
            'gradeLabel' => self::GRADES[$latest ? (string) $latest->grade : 'unknown'] ?? self::GRADES['unknown'],
            'action' => $limit['action'],
            'actionLabel' => self::actionLabel($limit['action']),
            'actionWhy' => $latest ? $latest->actionWhy : null,
            'resumed' => $limit['resumed'],
            'resumeUntil' => $limit['resumed'] && $latest && $latest->resumeUntil ? Carbon::parse($latest->resumeUntil)->format('D g:i A') : null,
            'heldAction' => $latest ? (string) $latest->action : 'none',
            'wanted' => (string) ($notes['wanted'] ?? 'none'),
            'wantedLabel' => self::actionLabel((string) ($notes['wanted'] ?? 'none')),
            'capToday' => self::cap($this->userId, $mailbox->key, $fullCap),
            'fullCap' => $fullCap,
            'caps' => array_values((array) ($notes['caps'] ?? [])),
            'changes' => array_values((array) ($notes['changes'] ?? [])),
            'parts' => array_values(array_map(function ($key) use ($parts) {
                $p = $parts[$key] ?? ['key' => $key, 'name' => self::NAMES[$key], 'weight' => self::WEIGHTS[$key], 'score' => null, 'state' => 'none',
                    'summary' => 'Not read yet.', 'items' => [], 'fix' => null];
                unset($p['data']);

                return $p;
            }, array_keys(self::WEIGHTS))),
            'checkedAt' => $latest && $latest->checkedAt ? Carbon::parse($latest->checkedAt)->format('M j, g:i A') : null,
            'history' => $history,
        ];
    }

    // ==================== HELPERS ====================

    public static function pct(float $share): string
    {
        $v = round($share * 100, $share > 0 && $share < 0.1 ? 1 : 0);

        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . '%';
    }

    /** "Gmail", "Yahoo", ... from a test inbox's address. */
    public static function seedName(string $email): string
    {
        $host = strtolower(substr(strrchr($email, '@') ?: '', 1));
        $known = ['gmail.com' => 'Gmail', 'googlemail.com' => 'Gmail', 'yahoo.com' => 'Yahoo', 'ymail.com' => 'Yahoo', 'outlook.com' => 'Outlook',
            'hotmail.com' => 'Outlook', 'live.com' => 'Outlook', 'icloud.com' => 'iCloud', 'me.com' => 'iCloud', 'zoho.com' => 'Zoho', 'aol.com' => 'AOL'];

        return $known[$host] ?? ($host !== '' ? $host : $email);
    }
}
